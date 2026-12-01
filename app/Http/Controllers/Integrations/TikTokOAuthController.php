<?php

declare(strict_types=1);

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ChannelAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TikTokOAuthController extends Controller
{
    private const AUTHORIZE_URL = 'https://www.tiktok.com/v2/auth/authorize/';
    private const TOKEN_URL = 'https://open.tiktokapis.com/v2/oauth/token/';

    /**
     * Redirect an authenticated merchant to TikTok's OAuth authorization screen.
     */
    public function connect(Request $request): RedirectResponse
    {
        $clientKey = (string) config('services.tiktok.client_key', '');
        if ($clientKey === '') {
            return redirect()->route('channels.index')
                ->with('error', 'TikTok OAuth credentials are not configured yet.');
        }

        $state = Str::random(40);
        $request->session()->put('tiktok_oauth_state', $state);
        $request->session()->put('tiktok_oauth_workspace_id', (int) (Auth::user()?->workspace_id ?: 1));

        $query = http_build_query([
            'client_key' => $clientKey,
            'scope' => (string) config('services.tiktok.scopes', 'user.info.basic'),
            'response_type' => 'code',
            'redirect_uri' => $this->resolveRedirectUri(),
            'state' => $state,
        ]);

        return redirect()->away(self::AUTHORIZE_URL . '?' . $query);
    }

    /**
     * Handle TikTok OAuth redirect callback (?code=...&state=... or ?error=...).
     */
    public function callback(Request $request): Response|RedirectResponse
    {
        if ($request->filled('error')) {
            $request->session()->forget(['tiktok_oauth_state', 'tiktok_oauth_workspace_id']);

            $errorCode = (string) $request->query('error', 'access_denied');
            $errorDescription = (string) $request->query('error_description', 'TikTok authorization was denied or cancelled.');

            Log::warning('TikTok OAuth callback returned error', [
                'error' => $errorCode,
            ]);

            return response()->view('public.tiktok-callback', [
                'status' => 'error',
                'errorCode' => $errorCode,
                'errorMessage' => $errorDescription,
                'openId' => null,
            ], 200);
        }

        if ($request->filled('code')) {
            $expectedState = (string) $request->session()->pull('tiktok_oauth_state', '');
            $incomingState = (string) $request->query('state', '');

            if ($expectedState === '' || $incomingState === '' || ! hash_equals($expectedState, $incomingState)) {
                return response()->view('public.tiktok-callback', [
                    'status' => 'error',
                    'errorCode' => 'invalid_state',
                    'errorMessage' => 'Invalid or expired OAuth state parameter. Please initiate TikTok connection again from your workspace.',
                    'openId' => null,
                ], 200);
            }

            if (! Auth::check()) {
                return response()->view('public.tiktok-callback', [
                    'status' => 'error',
                    'errorCode' => 'unauthenticated',
                    'errorMessage' => 'Please sign in to your workspace before linking a TikTok account.',
                    'openId' => null,
                ], 200);
            }

            $clientKey = (string) config('services.tiktok.client_key', '');
            $clientSecret = (string) config('services.tiktok.client_secret', '');
            if ($clientKey === '' || $clientSecret === '') {
                return response()->view('public.tiktok-callback', [
                    'status' => 'error',
                    'errorCode' => 'not_configured',
                    'errorMessage' => 'TikTok OAuth client credentials are not configured on this server.',
                    'openId' => null,
                ], 200);
            }

            try {
                $tokenResponse = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
                    'client_key' => $clientKey,
                    'client_secret' => $clientSecret,
                    'code' => (string) $request->query('code'),
                    'grant_type' => 'authorization_code',
                    'redirect_uri' => $this->resolveRedirectUri(),
                ]);

                $payload = $tokenResponse->json() ?: [];
                $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

                $accessToken = (string) ($data['access_token'] ?? '');
                $openId = (string) ($data['open_id'] ?? '');

                if (! $tokenResponse->successful() || $accessToken === '' || $openId === '') {
                    $upstreamError = (string) ($data['error_description'] ?? $payload['message'] ?? $data['error'] ?? 'Failed to exchange TikTok authorization code.');

                    Log::warning('TikTok OAuth token exchange failed', [
                        'status' => $tokenResponse->status(),
                        'error' => $data['error'] ?? null,
                    ]);

                    return response()->view('public.tiktok-callback', [
                        'status' => 'error',
                        'errorCode' => (string) ($data['error'] ?? 'token_exchange_failed'),
                        'errorMessage' => $upstreamError,
                        'openId' => null,
                    ], 200);
                }

                $workspaceId = (int) ($request->session()->pull('tiktok_oauth_workspace_id') ?: Auth::user()?->workspace_id ?: 1);

                $channel = Channel::firstOrCreate(
                    ['slug' => 'tiktok'],
                    ['name' => 'TikTok Direct Messages', 'icon' => 'ri-tiktok-fill', 'is_active' => true]
                );

                ChannelAccount::updateOrCreate(
                    [
                        'workspace_id' => $workspaceId,
                        'channel_id' => $channel->id,
                        'external_id' => $openId,
                    ],
                    [
                        'name' => 'TikTok Account (' . Str::limit($openId, 12, '') . ')',
                        'display_name' => 'TikTok Account',
                        'access_token' => $accessToken,
                        'refresh_token' => (string) ($data['refresh_token'] ?? ''),
                        'settings' => [
                            'scope' => $data['scope'] ?? '',
                            'expires_in' => $data['expires_in'] ?? null,
                            'connected_via' => 'oauth',
                        ],
                        'is_active' => true,
                    ]
                );

                return redirect()->route('channels.index')
                    ->with('success', 'TikTok account connected successfully.');
            } catch (\Throwable $e) {
                Log::error('TikTok OAuth callback exception', ['message' => $e->getMessage()]);

                return response()->view('public.tiktok-callback', [
                    'status' => 'error',
                    'errorCode' => 'oauth_exception',
                    'errorMessage' => 'Unable to complete TikTok authorization right now. Please try again.',
                    'openId' => null,
                ], 200);
            }
        }

        return response()->view('public.tiktok-callback', [
            'status' => 'ready',
            'errorCode' => null,
            'errorMessage' => null,
            'openId' => null,
        ], 200);
    }

    private function resolveRedirectUri(): string
    {
        $configured = (string) config('services.tiktok.redirect', '');

        if ($configured !== '' && ! str_starts_with($configured, '/')) {
            return $configured;
        }

        return route('integrations.tiktok.callback');
    }
}
