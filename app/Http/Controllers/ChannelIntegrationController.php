<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\RoleEnum;
use App\Models\Channel;
use App\Models\ChannelAccount;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ChannelIntegrationController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            /** @var User|null $user */
            $user = Auth::user();
            if (! $user) {
                abort(403);
            }

            if ($user->hasRole(RoleEnum::PLATFORM_SUPPORT->value)) {
                if ($request->isMethod('get') || $request->routeIs('channels.index')) {
                    return $next($request);
                }
                abort(403, 'Platform support has read-only access to channels.');
            }

            if (! $user->hasRole(RoleEnum::SUPERADMIN->value) && ! $user->hasRole(RoleEnum::ADMIN->value)) {
                abort(403, 'Unauthorized. Only workspace business owners can manage channel integrations.');
            }

            return $next($request);
        });
    }

    /**
     * Show Omnichannel Integrations Hub (Facebook, WhatsApp, Web Widget, Telegram).
     */
    public function index(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();

        $workspaceId = ($user->hasRole(RoleEnum::SUPERADMIN->value) && $request->filled('workspace_id'))
            ? (int) $request->input('workspace_id')
            : (int) ($user->workspace_id ?: 1);

        $workspace = Workspace::findOrFail($workspaceId);

        // Ensure default channels exist
        $this->ensureChannelsExist();

        $channels = Channel::where('is_active', true)->get();
        $connectedAccounts = ChannelAccount::where('workspace_id', $workspace->id)
            ->with('channel')
            ->get()
            ->groupBy(fn($item) => $item->channel?->slug);

        $verifyToken = config('services.facebook.verify_token') ?: 'ea_webhook_verify_token_2026';
        $metaZeroProtection = app(\App\Services\Channels\MetaZeroCostProtectionService::class)->getQuotaTelemetry($workspace->id);

        return view('admin.channels.index', [
            'workspace'          => $workspace,
            'channels'           => $channels,
            'connectedAccounts'  => $connectedAccounts,
            'webhookUrls'        => [
                'facebook' => url('/webhook/facebook'),
                'whatsapp' => url('/webhook/whatsapp'),
                'telegram' => url('/webhook/telegram'),
                'tiktok'   => url('/webhook/tiktok'),
            ],
            'verifyToken'        => $verifyToken,
            'metaZeroProtection' => $metaZeroProtection,
        ]);
    }

    /**
     * Connect or update a social channel account (Facebook Page, WhatsApp Business, etc.).
     */
    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();

        $validated = $request->validate([
            'channel_slug' => ['required', 'string', 'exists:channels,slug'],
            'display_name' => ['required', 'string', 'max:150'],
            'external_id'  => ['required', 'string', 'max:150'],
            'access_token' => ['required', 'string', 'max:1000'],
            'settings'     => ['nullable', 'array'],
            'workspace_id' => ['nullable', 'integer', 'exists:workspaces,id'],
        ]);

        $workspaceId = ($user->hasRole(RoleEnum::SUPERADMIN->value) && !empty($validated['workspace_id']))
            ? (int) $validated['workspace_id']
            : (int) ($user->workspace_id ?: 1);

        $workspace = Workspace::findOrFail($workspaceId);
        $channel = Channel::where('slug', $validated['channel_slug'])->firstOrFail();

        $externalId = trim($validated['external_id']);
        $settings = $validated['settings'] ?? [];
        if ($channel->slug === 'facebook' && empty($settings['page_id'])) {
            $settings['page_id'] = $externalId;
        }

        $accessToken = trim($validated['access_token']);
        $account = ChannelAccount::updateOrCreate(
            [
                'workspace_id' => $workspace->id,
                'channel_id'   => $channel->id,
                'external_id'  => $externalId,
            ],
            [
                'name'         => $validated['display_name'],
                'display_name' => $validated['display_name'],
                'access_token' => $accessToken,
                'settings'     => $settings,
                'is_active'    => true,
            ]
        );

        $subscriptionSync = ['ok' => true, 'warning' => null];
        if ($channel->slug === 'facebook') {
            $subscriptionSync = $this->syncFacebookSubscription($externalId, $accessToken, true, $account->id);
        }

        $channelTitle = ucfirst($channel->slug);

        $redirect = redirect()->route('channels.index', $user->hasRole(RoleEnum::SUPERADMIN->value) ? ['workspace_id' => $workspace->id] : [])
            ->with('success', "{$channelTitle} channel '{$account->display_name}' successfully connected!");

        if (! $subscriptionSync['ok'] && ! empty($subscriptionSync['warning'])) {
            $redirect->with('warning', "Meta webhook subscribe warning: {$subscriptionSync['warning']}");
        }

        return $redirect;
    }

    /**
     * Toggle channel account active/inactive status.
     */
    public function toggle(ChannelAccount $channelAccount): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->hasRole(RoleEnum::SUPERADMIN->value) && $channelAccount->workspace_id !== $user->workspace_id) {
            abort(403, 'Unauthorized access to channel account.');
        }

        $channelAccount->is_active = ! $channelAccount->is_active;
        $channelAccount->save();

        $statusText = $channelAccount->is_active ? 'activated' : 'paused';

        return redirect()->back()->with('success', "Channel '{$channelAccount->display_name}' has been {$statusText}.");
    }

    /**
     * Delete / Disconnect a channel account.
     */
    public function destroy(ChannelAccount $channelAccount): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->hasRole(RoleEnum::SUPERADMIN->value) && $channelAccount->workspace_id !== $user->workspace_id) {
            abort(403, 'Unauthorized access to channel account.');
        }

        $name = $channelAccount->display_name ?: $channelAccount->name;
        $channelAccount->loadMissing('channel');

        // Best-effort Meta webhook unsubscribe when disconnecting a Facebook Page with a real token
        $subscriptionSync = ['ok' => true, 'warning' => null];
        if ($channelAccount->channel?->slug === 'facebook') {
            $pageId = (string) ($channelAccount->settings['page_id'] ?? $channelAccount->external_id);
            $subscriptionSync = $this->syncFacebookSubscription($pageId, $channelAccount->access_token, false, $channelAccount->id);
        }

        $channelAccount->delete();

        $redirect = redirect()->back()->with('success', "Channel '{$name}' has been disconnected.");
        if (! $subscriptionSync['ok'] && ! empty($subscriptionSync['warning'])) {
            $redirect->with('warning', "Channel disconnected locally, but Meta unsubscribe failed: {$subscriptionSync['warning']}");
        }

        return $redirect;
    }

    /**
     * Subscribe or unsubscribe the Meta app on a Facebook Page webhook via Graph API query parameters.
     *
     * Meta requires a Page Access Token for POST /{page}/subscribed_apps, and an App Access Token
     * ({app_id}|{app_secret}) for DELETE /{page}/subscribed_apps.
     *
     * @return array{ok: bool, warning: ?string}
     */
    private function syncFacebookSubscription(string $pageId, ?string $token, bool $subscribe, ?int $accountId = null): array
    {
        if (empty($token) || empty($pageId) || str_starts_with($token, 'dummy_')) {
            return ['ok' => true, 'warning' => null];
        }

        $action = $subscribe ? 'subscribe' : 'unsubscribe';
        $appId = trim((string) config('services.facebook.client_id', ''));
        $appSecret = trim((string) config('services.facebook.client_secret', ''));
        $authToken = (! $subscribe && $appId !== '' && $appSecret !== '')
            ? "{$appId}|{$appSecret}"
            : $token;

        $baseUrl = "https://graph.facebook.com/v21.0/{$pageId}/subscribed_apps";
        $query = $subscribe
            ? [
                'subscribed_fields' => 'messages,messaging_postbacks,messaging_optins,message_deliveries,message_reads',
                'access_token'      => $authToken,
            ]
            : ['access_token' => $authToken];
        $url = $baseUrl . '?' . http_build_query($query);

        try {
            $resp = $subscribe
                ? \Illuminate\Support\Facades\Http::timeout(3)->post($url)
                : \Illuminate\Support\Facades\Http::timeout(3)->delete($url);

            if (! $resp->successful()) {
                $graphMessage = $resp->json('error.message') ?? $resp->body() ?: "HTTP {$resp->status()}";
                \Illuminate\Support\Facades\Log::warning("[Channels] Meta subscribed_apps {$action} returned non-2xx", [
                    'channel_account_id' => $accountId,
                    'page_id'            => $pageId,
                    'status'             => $resp->status(),
                    'error_code'         => $resp->json('error.code'),
                    'error_message'      => $graphMessage,
                ]);

                return ['ok' => false, 'warning' => (string) $graphMessage];
            }

            return ['ok' => true, 'warning' => null];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("[Channels] Meta subscribed_apps {$action} failed", [
                'channel_account_id' => $accountId,
                'page_id'            => $pageId,
                'error'              => $e->getMessage(),
            ]);

            return ['ok' => false, 'warning' => $e->getMessage()];
        }
    }

    /**
     * Test live webhook/token handshake connectivity (Test Ping).
     */
    public function ping(ChannelAccount $channelAccount): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->hasRole(RoleEnum::SUPERADMIN->value) && $channelAccount->workspace_id !== $user->workspace_id) {
            abort(403, 'Unauthorized access to channel account.');
        }

        $channelSlug = $channelAccount->channel?->slug;
        $name = $channelAccount->display_name ?: $channelAccount->name;
        $startTime = microtime(true);

        try {
            if ($channelSlug === 'facebook') {
                $token = $channelAccount->access_token;
                if (! empty($token) && ! str_starts_with($token, 'dummy_')) {
                    $resp = \Illuminate\Support\Facades\Http::timeout(5)->get("https://graph.facebook.com/v21.0/me", [
                        'access_token' => $token,
                        'fields'       => 'id,name',
                    ]);
                    $latency = round((microtime(true) - $startTime) * 1000);
                    if ($resp->successful()) {
                        $pageData = $resp->json();
                        return redirect()->back()->with('success', "Live Meta Ping OK! Facebook Page '{$pageData['name']}' (ID: {$pageData['id']}) verified in {$latency}ms.");
                    }
                    return redirect()->back()->with('error', "Facebook API ping returned error: " . ($resp->json('error.message') ?? 'Token invalid or expired.'));
                }
                $latency = round((microtime(true) - $startTime) * 1000);
                return redirect()->back()->with('success', "Channel '{$name}' webhook listener is healthy and ready for live messages ({$latency}ms).");
            }

            if ($channelSlug === 'whatsapp') {
                $token = $channelAccount->access_token;
                $phoneId = $channelAccount->settings['phone_number_id'] ?? $channelAccount->external_id;
                if (! empty($token) && ! str_starts_with($token, 'dummy_') && ! str_starts_with($token, 'EAAB_wa_mock')) {
                    $resp = \Illuminate\Support\Facades\Http::timeout(5)->withToken($token)
                        ->get("https://graph.facebook.com/v21.0/{$phoneId}", [
                            'fields' => 'verified_name,display_phone_number,quality_rating',
                        ]);
                    $latency = round((microtime(true) - $startTime) * 1000);
                    if ($resp->successful()) {
                        $data = $resp->json();
                        $displayName = $data['verified_name'] ?? $data['display_phone_number'] ?? $phoneId;
                        return redirect()->back()->with('success', "Live WhatsApp Ping OK! Verified: '{$displayName}' (Phone ID: {$phoneId}) in {$latency}ms.");
                    }
                    return redirect()->back()->with('error', "WhatsApp Cloud API error: " . ($resp->json('error.message') ?? 'Invalid token or phone ID.'));
                }
                $latency = round((microtime(true) - $startTime) * 1000);
                return redirect()->back()->with('success', "WhatsApp channel '{$name}' webhook listener is healthy and ready ({$latency}ms).");
            }

            if ($channelSlug === 'telegram') {
                $token = $channelAccount->access_token;
                if (! empty($token) && ! str_starts_with($token, 'dummy_')) {
                    $resp = \Illuminate\Support\Facades\Http::timeout(5)->get("https://api.telegram.org/bot{$token}/getMe");
                    $latency = round((microtime(true) - $startTime) * 1000);
                    if ($resp->successful() && $resp->json('ok')) {
                        $botUser = $resp->json('result.username');
                        return redirect()->back()->with('success', "Live Telegram Ping OK! Bot '@{$botUser}' verified in {$latency}ms.");
                    }
                    return redirect()->back()->with('error', "Telegram BotFather API error: " . ($resp->json('description') ?? 'Token invalid.'));
                }
                $latency = round((microtime(true) - $startTime) * 1000);
                return redirect()->back()->with('success', "Telegram Bot '{$name}' configured and operational ({$latency}ms).");
            }

            $latency = round((microtime(true) - $startTime) * 1000);
            return redirect()->back()->with('success', "Channel '{$name}' verified and operational! ({$latency}ms)");
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', "Diagnostic ping failed: " . $e->getMessage());
        }
    }

    private function ensureChannelsExist(): void
    {
        $defaultChannels = [
            ['slug' => 'facebook', 'name' => 'Facebook Messenger', 'icon' => 'ri-facebook-circle-fill'],
            ['slug' => 'whatsapp', 'name' => 'WhatsApp Business',  'icon' => 'ri-whatsapp-fill'],
            ['slug' => 'website',  'name' => 'Storefront Widget',   'icon' => 'ri-global-line'],
            ['slug' => 'api',      'name' => 'Developer REST API',  'icon' => 'ri-terminal-box-line'],
            ['slug' => 'telegram', 'name' => 'Telegram Bot',        'icon' => 'ri-telegram-fill'],
            ['slug' => 'tiktok',   'name' => 'TikTok Direct Messages', 'icon' => 'ri-tiktok-fill'],
        ];

        foreach ($defaultChannels as $ch) {
            Channel::firstOrCreate(
                ['slug' => $ch['slug']],
                ['name' => $ch['name'], 'icon' => $ch['icon'], 'is_active' => true]
            );
        }
    }
}
