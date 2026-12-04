<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\AI\Orchestration\CustomerSupportService;
use App\Models\Channel;
use App\Models\ChannelAccount;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Workspace;
use App\Services\Subscription\SubscriptionQuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class WidgetChatController extends Controller
{
    public function __construct(
        protected CustomerSupportService $supportService,
        protected SubscriptionQuotaService $quotaService,
    ) {}

    /**
     * Show Web Chat Widget Management & Live Preview Dashboard.
     */
    public function manage(Request $request): \Illuminate\View\View
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        if (! $user || (! $user->hasRole(\App\Enums\RoleEnum::SUPERADMIN->value) && ! $user->hasRole(\App\Enums\RoleEnum::ADMIN->value))) {
            abort(403, 'Unauthorized. Only workspace business owners can manage the web widget.');
        }
        $workspaceId = $user->workspace_id ?? session('active_workspace_id', 1);
        $workspace = Workspace::find($workspaceId) ?? Workspace::first();

        $websiteChannel = Channel::firstOrCreate(
            ['slug' => 'website'],
            ['name' => 'Website', 'is_active' => true]
        );

        $channelAccount = ChannelAccount::where('workspace_id', $workspace?->id ?? 1)
            ->whereHas('channel', fn($q) => $q->whereIn('slug', ['website', 'web']))
            ->first();

        if (!$channelAccount && $workspace) {
            $channelAccount = ChannelAccount::create([
                'workspace_id' => $workspace->id,
                'channel_id'   => $websiteChannel->id,
                'name'         => $workspace->name . ' Web Widget',
                'external_id'  => 'widget_' . Str::random(12),
                'access_token' => 'widget_public_token',
                'is_active'    => true,
            ]);
        }

        $widgetUrl = url('/widget/chat.js');
        $chatEndpoint = url('/widget/chat');

        return view('admin.widget.manage', [
            'workspace'      => $workspace,
            'channelAccount' => $channelAccount,
            'widgetUrl'      => $widgetUrl,
            'chatEndpoint'   => $chatEndpoint,
        ]);
    }

    /**
     * Render live storefront widget preview bound to the requested or authenticated store.
     */
    public function demo(Request $request): \Illuminate\Http\Response
    {
        $channelAccount = null;

        if ($request->filled('account_id')) {
            $accParam = trim((string) $request->input('account_id'));
            $channelAccount = ChannelAccount::with('workspace')
                ->where(function ($q) use ($accParam) {
                    if (ctype_digit($accParam)) {
                        $q->where('id', (int) $accParam);
                    }
                    $q->orWhere('external_id', $accParam);
                })
                ->first();
        }

        if (! $channelAccount && $request->filled('workspace_id')) {
            $channelAccount = ChannelAccount::with('workspace')
                ->where('workspace_id', (int) $request->input('workspace_id'))
                ->whereHas('channel', fn($q) => $q->whereIn('slug', ['website', 'web']))
                ->first();
        }

        if (! $channelAccount && \Illuminate\Support\Facades\Auth::check()) {
            $wsId = (int) (\Illuminate\Support\Facades\Auth::user()?->workspace_id ?: 0);
            if ($wsId > 0) {
                $channelAccount = ChannelAccount::with('workspace')
                    ->where('workspace_id', $wsId)
                    ->whereHas('channel', fn($q) => $q->whereIn('slug', ['website', 'web']))
                    ->first();
            }
        }

        if (! $channelAccount) {
            $channelAccount = ChannelAccount::with('workspace')
                ->whereHas('channel', fn($q) => $q->whereIn('slug', ['website', 'web']))
                ->first();
        }

        $storeName = $channelAccount?->workspace?->name
            ?: ($channelAccount?->display_name ?: 'Storefront Demo');
        $accountId = (int) ($channelAccount?->id ?? 1);
        $workspaceId = (int) ($channelAccount?->workspace_id ?? 0);

        $products = $workspaceId > 0
            ? \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
                ->where('is_active', true)
                ->orderByDesc('stock_quantity')
                ->take(12)
                ->get()
            : collect();

        $html = file_get_contents(public_path('widget/demo.html')) ?: '';
        $safeStore = htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8');

        $heroHtml = '<!-- DEMO_HERO_START -->
        <div class="hero-banner">
            <div class="hero-tag">
                <i class="ri-sparkling-fill"></i> Storefront Widget Preview
            </div>
            <h1 class="hero-title">' . $safeStore . '</h1>
            <p class="hero-desc">Ask our AI Assistant about product availability, prices, delivery rates, or place your order right from the chat bubble.</p>
            <a href="#products" class="hero-btn">
                <span>Explore Catalog</span>
                <i class="ri-arrow-right-line"></i>
            </a>
        </div>
        <!-- DEMO_HERO_END -->';

        if ($products->isNotEmpty()) {
            $cardsHtml = '';
            foreach ($products as $prod) {
                $pName = htmlspecialchars((string) $prod->name, ENT_QUOTES, 'UTF-8');
                $pCat = htmlspecialchars((string) ($prod->category ?: 'Product'), ENT_QUOTES, 'UTF-8');
                $pPrice = number_format((float) $prod->unit_price, 0);
                $stockQty = (int) ($prod->stock_quantity ?? 0);
                $badgeStyle = $stockQty > 0 ? '' : ' style="color:#dc2626; border-color:#fecaca;"';
                $badgeText = $stockQty > 0 ? "In Stock ({$stockQty})" : 'Out of Stock';
                $cardsHtml .= <<<HTML
            <div class="product-card">
                <div>
                    <div class="product-media">
                        <span class="product-badge"{$badgeStyle}>{$badgeText}</span>
                        <i class="ri-shopping-bag-3-line"></i>
                    </div>
                    <div class="product-body">
                        <div class="product-cat">{$pCat}</div>
                        <h3 class="product-title">{$pName}</h3>
                        <div class="product-price">৳ {$pPrice}</div>
                    </div>
                </div>
                <div style="padding: 0 16px 16px;">
                    <button class="btn-add-cart"><i class="ri-shopping-cart-line"></i> Add to Cart</button>
                </div>
            </div>
HTML;
            }
            $productsSection = '<!-- DEMO_PRODUCTS_START -->
        <div class="section-header" id="products">
            <h2 class="section-title">' . $safeStore . ' — Catalog</h2>
            <span style="font-size: 13px; color: var(--text-muted);">' . $products->count() . ' Product(s) Listed</span>
        </div>
        <div class="products-grid">' . $cardsHtml . '</div>
        <!-- DEMO_PRODUCTS_END -->';
        } else {
            $productsSection = '<!-- DEMO_PRODUCTS_START -->
        <div class="section-header" id="products">
            <h2 class="section-title">' . $safeStore . ' — Catalog Preview</h2>
            <span style="font-size: 13px; color: var(--text-muted);">0 Products Added</span>
        </div>
        <div class="products-grid">
            <div class="product-card" style="grid-column: 1 / -1; padding: 28px; text-align: center;">
                <p style="color: var(--text-muted); font-size: 14px;">No products are currently added to <strong>' . $safeStore . '</strong>\'s catalog yet. Add products or FAQs from Knowledge Base to see them reflected here and in AI replies.</p>
            </div>
        </div>
        <!-- DEMO_PRODUCTS_END -->';
        }

        $categories = $products->pluck('category')
            ->map(fn($c) => trim((string) $c))
            ->filter(fn($c) => $c !== '' && strcasecmp($c, 'General') !== 0)
            ->unique()
            ->values();

        $navLinksHtml = '<a href="#products" class="cat-link active">All Products</a>';
        foreach ($categories as $catName) {
            $safeCat = htmlspecialchars($catName, ENT_QUOTES, 'UTF-8');
            $navLinksHtml .= "\n        <a href=\"#products\" class=\"cat-link\">{$safeCat}</a>";
        }
        $navHtml = "<!-- DEMO_NAV_START -->\n    <nav class=\"categories-bar\">\n        {$navLinksHtml}\n    </nav>\n    <!-- DEMO_NAV_END -->";

        $html = preg_replace('/<!-- DEMO_NAV_START -->.*?<!-- DEMO_NAV_END -->/s', $navHtml, $html) ?? $html;
        $html = preg_replace('/<!-- DEMO_HERO_START -->.*?<!-- DEMO_HERO_END -->/s', $heroHtml, $html) ?? $html;
        $html = preg_replace('/<!-- DEMO_PRODUCTS_START -->.*?<!-- DEMO_PRODUCTS_END -->/s', $productsSection, $html) ?? $html;

        $html = str_replace(
            [
                'Storefront Demo | Live AI Chatbot Simulator',
                '<span>Storefront Demo</span>',
                'data-account-id="1"',
                'data-title="Customer Support"',
            ],
            [
                "{$safeStore} | Live AI Chatbot Simulator",
                "<span>{$safeStore}</span>",
                "data-account-id=\"{$accountId}\"",
                "data-title=\"{$safeStore}\"",
            ],
            $html
        );

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * Poll latest messages (including manual human agent replies sent from Inbox) for a Web Chat visitor.
     */
    public function messages(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'visitor_id'         => ['required', 'string', 'max:100'],
            'channel_account_id' => ['nullable'],
            'workspace_id'       => ['nullable', 'integer'],
            'after_id'           => ['nullable', 'integer', 'min:0'],
        ]);

        $visitorId = trim((string) $validated['visitor_id']);
        $afterId = (int) ($validated['after_id'] ?? 0);

        $channelAccount = $this->resolveChannelAccount(
            $validated['channel_account_id'] ?? null,
            isset($validated['workspace_id']) ? (int) $validated['workspace_id'] : null,
        );

        if (! $channelAccount) {
            return response()->json([
                'success'  => false,
                'messages' => [],
                'ai_paused' => false,
            ], 400);
        }

        $conversation = Conversation::where('channel_account_id', $channelAccount->id)
            ->where('external_user_id', $visitorId)
            ->first();

        if (! $conversation) {
            return response()->json([
                'success'   => true,
                'messages'  => [],
                'ai_paused' => false,
            ]);
        }

        $query = Message::where('conversation_id', $conversation->id)
            ->orderBy('id', 'asc');
        if ($afterId > 0) {
            $query->where('id', '>', $afterId);
        }

        $items = $query->take(100)->get()->map(function (Message $m) {
            $body = (string) $m->body;
            if ($m->direction === 'outbound') {
                $body = preg_replace('/\s*\[(?:Doc|doc)\s*\d+(?:\s*:[^\]]*)?\]/u', '', $body) ?? $body;
                $body = trim(preg_replace('/[ \t]+([।.,!?;:])/u', '$1', $body) ?? $body);
            }

            return [
                'id'         => $m->id,
                'direction'  => $m->direction,
                'body'       => $body,
                'created_at' => $m->created_at?->toIso8601String(),
            ];
        })->values();

        return response()->json([
            'success'         => true,
            'conversation_id' => $conversation->id,
            'ai_paused'       => $conversation->isAiPaused(),
            'messages'        => $items,
        ]);
    }

    private function resolveChannelAccount(mixed $accountIdParam = null, ?int $workspaceIdParam = null): ?ChannelAccount
    {
        $channelAccount = null;

        if (!empty($accountIdParam)) {
            $accParam = trim((string) $accountIdParam);
            $channelAccount = ChannelAccount::where(function ($q) use ($accParam) {
                if (ctype_digit($accParam)) {
                    $q->where('id', (int) $accParam);
                }
                $q->orWhere('external_id', $accParam);
            })->first();
        }

        if (!$channelAccount && !empty($workspaceIdParam)) {
            $channelAccount = ChannelAccount::where('workspace_id', $workspaceIdParam)
                ->whereHas('channel', fn($q) => $q->whereIn('slug', ['website', 'web']))
                ->first();
        }

        if (!$channelAccount && empty($accountIdParam) && empty($workspaceIdParam) && (app()->environment('local', 'testing') || config('app.debug'))) {
            $authWs = (int) (\Illuminate\Support\Facades\Auth::user()?->workspace_id ?: 0);
            if ($authWs > 0) {
                $channelAccount = ChannelAccount::where('workspace_id', $authWs)
                    ->whereHas('channel', fn($q) => $q->whereIn('slug', ['website', 'web']))
                    ->first();
            }
            if (!$channelAccount) {
                $channelAccount = ChannelAccount::whereHas('channel', fn($q) => $q->whereIn('slug', ['website', 'web']))->first();
            }
        }

        return $channelAccount;
    }

    /**
     * Process synchronous chat interaction from the Web Chat Widget.
     */
    public function chat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'text'               => ['required', 'string', 'max:2000'],
            'visitor_id'         => ['required', 'string', 'max:100'],
            'visitor_name'       => ['nullable', 'string', 'max:100'],
            'channel_account_id' => ['nullable'],
            'workspace_id'       => ['nullable', 'integer'],
        ]);

        $visitorId = trim((string) $validated['visitor_id']);
        $text = trim((string) $validated['text']);
        $visitorName = !empty($validated['visitor_name']) ? trim((string) $validated['visitor_name']) : 'Web Visitor';

        // 1. Resolve Channel Account
        $channelAccount = null;
        if (!empty($validated['channel_account_id'])) {
            $accParam = trim((string) $validated['channel_account_id']);
            $channelAccount = ChannelAccount::where(function ($q) use ($accParam) {
                if (ctype_digit($accParam)) {
                    $q->where('id', (int) $accParam);
                }
                $q->orWhere('external_id', $accParam);
            })->first();
        }

        if (!$channelAccount && !empty($validated['workspace_id'])) {
            $channelAccount = ChannelAccount::where('workspace_id', (int) $validated['workspace_id'])
                ->whereHas('channel', fn($q) => $q->whereIn('slug', ['website', 'web']))
                ->first();
        }

        // Only fallback when caller omitted both explicit identifiers
        if (!$channelAccount && empty($validated['channel_account_id']) && empty($validated['workspace_id']) && (app()->environment('local', 'testing') || config('app.debug'))) {
            $authWs = (int) (\Illuminate\Support\Facades\Auth::user()?->workspace_id ?: 0);
            if ($authWs > 0) {
                $channelAccount = ChannelAccount::where('workspace_id', $authWs)
                    ->whereHas('channel', fn($q) => $q->whereIn('slug', ['website', 'web']))
                    ->first();
            }
            if (!$channelAccount) {
                $channelAccount = ChannelAccount::whereHas('channel', fn($q) => $q->whereIn('slug', ['website', 'web']))->first();
            }
        }

        // If still no channel account and workspace_id was provided, create it on-demand for that workspace
        if (!$channelAccount && !empty($validated['workspace_id'])) {
            $workspace = Workspace::find($validated['workspace_id']);
            if ($workspace) {
                $websiteChannel = Channel::firstOrCreate(
                    ['slug' => 'website'],
                    ['name' => 'Website', 'is_active' => true]
                );

                $channelAccount = ChannelAccount::create([
                    'workspace_id' => $workspace->id,
                    'channel_id'   => $websiteChannel->id,
                    'name'         => $workspace->name . ' Storefront Web Widget',
                    'external_id'  => 'widget_' . Str::random(12),
                    'access_token' => 'widget_public_token',
                    'is_active'    => true,
                ]);
            }
        }

        if (!$channelAccount) {
            return response()->json([
                'success' => false,
                'reply'   => 'Service temporarily unavailable: invalid or missing channel_account_id or workspace_id.',
            ], 400);
        }

        $workspaceId = (int) $channelAccount->workspace_id;

        // 2. Enforce SaaS Subscription Quota
        if (!$this->quotaService->canCreateConversation($workspaceId)) {
            return response()->json([
                'success'        => false,
                'reply'          => 'This organization has reached its conversation quota limit. Please contact support.',
                'quota_exceeded' => true,
            ], 429);
        }

        // 3. Find or Create Conversation
        $conversation = Conversation::firstOrCreate([
            'channel_account_id' => $channelAccount->id,
            'external_user_id'   => $visitorId,
        ], [
            'customer_name'   => $visitorName,
            'status'          => 'open',
            'priority'        => 'normal',
            'last_direction'  => 'inbound',
            'last_message'    => $text,
            'last_message_at' => now(),
        ]);

        $conversation->update([
            'last_direction'  => 'inbound',
            'last_message'    => $text,
            'last_message_at' => now(),
        ]);

        // 4. Record Inbound Message
        $inboundMessage = Message::create([
            'conversation_id'     => $conversation->id,
            'external_message_id' => 'msg_' . Str::uuid(),
            'direction'           => 'inbound',
            'type'                => 'text',
            'body'                => $text,
            'status'              => 'delivered',
        ]);

        // 5. Orchestrate Synchronous AI Decision & Tool Execution
        $outboundMessage = $this->supportService->handleConversation($conversation, $inboundMessage);

        // 6. Record Subscription Quota Usage & wallet deduction ONLY when AI actually replied
        if ($outboundMessage !== null) {
            $this->quotaService->recordConversationUsage($workspaceId);
        }

        $reply = $outboundMessage?->body ?? 'ধন্যবাদ! আপনার বার্তাটি আমরা পেয়েছি। আমাদের প্রতিনিধি শীঘ্রই আপনার সাথে যোগাযোগ করবেন।';
        $reply = preg_replace('/\s*\[(?:Doc|doc)\s*\d+(?:\s*:[^\]]*)?\]/u', '', $reply) ?? $reply;
        $reply = trim(preg_replace('/[ \t]+([।.,!?;:])/u', '$1', $reply) ?? $reply);

        return response()->json([
            'success'         => true,
            'reply'           => $reply,
            'conversation_id' => $conversation->id,
            'message_id'      => $outboundMessage?->id,
            'inbound_id'      => $inboundMessage->id,
            'ai_paused'       => $conversation->isAiPaused(),
            'timestamp'       => now()->toIso8601String(),
        ]);
    }
}
