<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardService $dashboard,
    ) {}

    /**
     * Render the Executive AI & Business Dashboard.
     */
    public function dashboard(Request $request): View|JsonResponse
    {
        $user = Auth::user();
        $workspaceId = ($user && $user->hasRole(\App\Enums\RoleEnum::SUPERADMIN->value) && $request->filled('workspace_id'))
            ? (int) $request->input('workspace_id')
            : (int) ($user?->workspace_id ?: 1);

        $range = (string) $request->input('range', '14d');
        $metrics = $this->dashboard->metrics($workspaceId, $range);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'status'  => 'success',
                'data'    => $metrics,
            ]);
        }

        $workspace = $user?->workspace ?? \App\Models\Workspace::find($workspaceId);

        // Compute Onboarding Progress Checklist
        $hasProfile = !empty($workspace?->support_phone) || !empty($workspace?->support_email) || !empty($workspace?->business_address);
        $hasKnowledge = ($workspace?->faqs()->count() ?? 0) >= 2 || ($workspace?->knowledgeDocuments()->count() ?? 0) > 0;
        $hasSimulator = ($workspace?->channelAccounts()->withCount('conversations')->get()->sum('conversations_count') ?? 0) > 0;
        
        $hasApiKey = false;
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('api_keys')) {
                $hasApiKey = ($workspace?->apiKeys()->count() ?? 0) > 0;
            }
        } catch (\Throwable) {
            $hasApiKey = false;
        }

        $walletBalance = 50.00;
        $hasWallet = true;
        $totalSpentThisMonth = 0.0;
        $messagesThisMonth = 0;
        $remainingMessages = 125;
        $walletModel = null;
        $startOfMonth = \Carbon\Carbon::now()->startOfMonth();

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('workspace_wallets')) {
                $walletModel = $workspace?->wallet ?? \App\Models\WorkspaceWallet::firstOrCreate(
                    ['workspace_id' => $workspaceId],
                    ['balance' => 50.00, 'rate_per_message' => 0.40]
                );
                $walletBalance = (float) $walletModel->balance;
                $remainingMessages = $walletModel->estimatedRemainingMessages();

                $totalSpentThisMonth = (float) \App\Models\WorkspaceWalletTransaction::where('workspace_id', $workspaceId)
                    ->where('type', 'debit')
                    ->where('created_at', '>=', $startOfMonth)
                    ->sum('amount');

                $messagesThisMonth = \App\Models\WorkspaceWalletTransaction::where('workspace_id', $workspaceId)
                    ->where('category', 'message_usage')
                    ->where('created_at', '>=', $startOfMonth)
                    ->count();
                $hasWallet = $walletBalance > 0;
            }
        } catch (\Throwable) {
            $hasWallet = true;
        }

        $checklist = [
            [
                'id'          => 'profile',
                'title'       => 'Configure Business Profile',
                'description' => 'Set your support phone, business address, and operating hours.',
                'completed'   => $hasProfile,
                'action_url'  => route('workspace.settings.edit'),
                'action_text' => 'Edit Profile',
                'icon'        => 'ri-building-line',
            ],
            [
                'id'          => 'knowledge',
                'title'       => 'Train Your AI Knowledge Base',
                'description' => 'Add custom business FAQs or upload product/policy PDFs and spreadsheets.',
                'completed'   => $hasKnowledge,
                'action_url'  => route('knowledge-base.index'),
                'action_text' => 'Manage Knowledge',
                'icon'        => 'ri-book-open-line',
            ],
            [
                'id'          => 'simulator',
                'title'       => $user && $user->hasRole(\App\Enums\RoleEnum::SUPERADMIN->value)
                    ? 'Test in AI Chat Simulator'
                    : 'Test Live AI Assistant',
                'description' => $user && $user->hasRole(\App\Enums\RoleEnum::SUPERADMIN->value)
                    ? 'Simulate customer conversations and verify AI responses in real-time.'
                    : 'Preview and test your storefront AI assistant in real-time.',
                'completed'   => $hasSimulator,
                'action_url'  => $user && $user->hasRole(\App\Enums\RoleEnum::SUPERADMIN->value)
                    ? route('simulator.index')
                    : route('widget.manage'),
                'action_text' => $user && $user->hasRole(\App\Enums\RoleEnum::SUPERADMIN->value)
                    ? 'Open Simulator'
                    : 'Open Widget Studio',
                'icon'        => 'ri-robot-2-line',
            ],
            [
                'id'          => 'widget',
                'title'       => 'Deploy Storefront Web Widget',
                'description' => 'Copy the 1-line script tag to embed your live customer assistant on your website.',
                'completed'   => true, // Default widget is auto-provisioned
                'action_url'  => route('widget.manage'),
                'action_text' => 'View Widget Code',
                'icon'        => 'ri-code-s-slash-line',
            ],
            [
                'id'          => 'api',
                'title'       => 'Generate Developer API Key',
                'description' => 'Connect external mobile apps, Shopify/WooCommerce, or custom ERP systems.',
                'completed'   => $hasApiKey,
                'action_url'  => route('api-keys.index'),
                'action_text' => 'API Credentials',
                'icon'        => 'ri-terminal-box-line',
            ],
            [
                'id'          => 'wallet',
                'title'       => 'Prepaid Wallet & Starter Bonus',
                'description' => 'Your workspace is preloaded with ৳50.00 BDT (125 free AI messages).',
                'completed'   => $hasWallet,
                'action_url'  => route('billing.index'),
                'action_text' => 'Manage Wallet',
                'icon'        => 'ri-wallet-3-line',
            ],
        ];

        $completedCount = count(array_filter($checklist, fn($item) => $item['completed']));
        $totalSteps = count($checklist);
        $progressPercent = (int) round(($completedCount / $totalSteps) * 100);
        $allCompleted = $completedCount === $totalSteps;

        $dailySummary = null;
        try {
            $dailySummary = app(\App\AI\Orchestration\LeadIntelligenceService::class)->generateDailyExecutiveSummary($workspaceId);
        } catch (\Throwable $eSummary) {
            \Illuminate\Support\Facades\Log::warning('[DashboardController] Daily summary calculation non-fatal: ' . $eSummary->getMessage());
        }

        $metaZeroProtection = app(\App\Services\Channels\MetaZeroCostProtectionService::class)->getQuotaTelemetry($workspaceId);

        return view('admin.dashboard', [
            'metrics'             => $metrics,
            'currentRange'        => $range,
            'workspace'           => $workspace,
            'wallet'              => $walletModel,
            'walletBalance'       => $walletBalance,
            'remainingMessages'   => $remainingMessages,
            'totalSpentThisMonth' => $totalSpentThisMonth,
            'messagesThisMonth'   => $messagesThisMonth,
            'dailySummary'        => $dailySummary,
            'metaZeroProtection'  => $metaZeroProtection,
            'onboarding'          => [
                'steps'         => $checklist,
                'completed'     => $completedCount,
                'total'         => $totalSteps,
                'percent'       => $progressPercent,
                'all_completed' => $allCompleted,
            ],
        ]);
    }

    public function cacheClear()
    {
        Artisan::call('optimize:clear');
        Artisan::call('view:clear');
        Artisan::call('config:clear');
        Artisan::call('cache:clear');
        Artisan::call('route:clear');
        return back()->with('success', 'Cache Cleared Successfully');
    }

    public function changePassword()
    {
        return view('profile.change-password');
    }
}
