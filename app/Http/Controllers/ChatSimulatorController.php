<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\AI\Simulator\SimulatorDiagnosticsFormatter;
use App\AI\Simulator\SimulatorScenarioService;
use App\Enums\DocumentLifecycleStatus;
use App\Enums\RoleEnum;
use App\Models\Channel;
use App\Models\ChannelAccount;
use App\Models\Conversation;
use App\Models\CRMContact;
use App\Models\KnowledgeDocument;
use App\Models\Message;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ChatSimulatorController extends Controller
{
    public function __construct(
        private readonly SimulatorScenarioService $scenarioService,
        private readonly SimulatorDiagnosticsFormatter $diagnosticsFormatter,
    ) {}

    public function index(Request $request): View
    {
        $user = Auth::user();
        if (! $this->isSuperAdmin($user)) {
            abort(403, 'Unauthorized. The AI Simulator is strictly reserved for Superadmin diagnostics.');
        }

        $workspaceId = $this->resolveWorkspaceId($request);
        $isSuperAdmin = true;
        $allWorkspaces = Workspace::orderBy('id', 'asc')->get();
        $currentWorkspace = Workspace::find($workspaceId);

        $conversation = $this->resolveSimulatorConversation($request, $workspaceId);
        $messages = $conversation->messages()->orderBy('created_at', 'asc')->get();
        $llmUsageHistory = $this->diagnosticsFormatter->formatLlmUsageHistory(
            (array) ($conversation->metadata['llm_usage_history'] ?? [])
        );

        $fileId = $request->query('file_id');
        if (! empty($fileId)) {
            $this->attachActiveDocument($conversation, $workspaceId, (string) $fileId);
        }

        $activeSpreadsheet = [
            'file_id'    => $conversation->metadata['active_file_id'] ?? null,
            'filename'   => $conversation->metadata['active_filename'] ?? null,
            'sheets'     => $conversation->metadata['active_file_sheets'] ?? [],
            'total_rows' => $conversation->metadata['active_file_rows'] ?? 0,
        ];

        $availableDocuments = KnowledgeDocument::where('workspace_id', $workspaceId)
            ->where('lifecycle_status', DocumentLifecycleStatus::ACTIVE)
            ->whereNotNull('source_id')
            ->orderBy('created_at', 'desc')
            ->get();

        $storedMessages = $this->diagnosticsFormatter->formatStoredMessages($conversation);

        return view('admin.simulator', compact(
            'messages',
            'storedMessages',
            'llmUsageHistory',
            'activeSpreadsheet',
            'availableDocuments',
            'allWorkspaces',
            'workspaceId',
            'currentWorkspace',
            'isSuperAdmin'
        ));
    }

    /**
     * Dispatch an incoming Simulator turn through CustomerSupportService or diagnostic scenarios.
     */
    public function send(Request $request): JsonResponse
    {
        $currentUser = Auth::user();
        if (! $this->isSuperAdmin($currentUser)) {
            abort(403, 'Unauthorized. The AI Simulator is strictly reserved for Superadmin diagnostics.');
        }

        $request->validate([
            'message'    => 'required|string|max:1000',
            'file_id'    => 'nullable|string',
            'agent_mode' => 'nullable|string|in:auto,sales,support,cfo,retention,whatsapp,csat,catalog_sync',
        ]);

        $query = (string) $request->input('message');
        $fileId = $request->input('file_id');
        $agentMode = (string) $request->input('agent_mode', 'auto');
        $workspaceId = $this->resolveWorkspaceId($request);
        $workspaceName = (string) (Workspace::where('id', $workspaceId)->value('name') ?: "Workspace #{$workspaceId}");
        $startTime = microtime(true);
        @set_time_limit(120);

        $conversation = $this->resolveSimulatorConversation($request, $workspaceId);

        if (! empty($fileId) && ($conversation->metadata['active_file_id'] ?? null) !== $fileId) {
            $this->attachActiveDocument($conversation, $workspaceId, (string) $fileId);
        }

        $inboundSimMsg = Message::create([
            'conversation_id' => $conversation->id,
            'direction'       => 'inbound',
            'type'            => 'text',
            'body'            => $query,
        ]);

        return response()->json(
            $this->scenarioService->executeTurn(
                user: $currentUser,
                workspaceId: $workspaceId,
                workspaceName: $workspaceName,
                conversation: $conversation,
                inboundMsg: $inboundSimMsg,
                query: $query,
                agentMode: $agentMode,
                startTime: $startTime,
            )
        );
    }

    public function clear(Request $request): JsonResponse
    {
        $workspaceId = $this->resolveWorkspaceId($request);
        $conversation = $this->resolveSimulatorConversation($request, $workspaceId);
        $conversation->messages()->delete();
        $conversation->update(['metadata' => []]);

        CRMContact::where('workspace_id', $workspaceId)->where('source', 'simulator')->delete();

        return response()->json(['success' => true, 'message' => 'Simulator conversation history cleared.']);
    }

    public function clearExcel(Request $request): JsonResponse
    {
        $workspaceId = $this->resolveWorkspaceId($request);
        $conversation = $this->resolveSimulatorConversation($request, $workspaceId);

        $metadata = $conversation->metadata ?? [];
        unset($metadata['active_file_id'], $metadata['active_filename'], $metadata['active_file_sheets'], $metadata['active_file_rows'], $metadata['uploaded_sources']);
        $conversation->metadata = $metadata;
        $conversation->save();

        return response()->json([
            'success' => true,
            'message' => 'Active data sources removed from simulator session.',
        ]);
    }

    public function selectSource(Request $request): JsonResponse
    {
        $request->validate(['file_id' => 'nullable|string']);

        $workspaceId = $this->resolveWorkspaceId($request);
        $conversation = $this->resolveSimulatorConversation($request, $workspaceId);
        $fileId = $request->input('file_id');
        $metadata = $conversation->metadata ?? [];

        if (empty($fileId)) {
            unset($metadata['active_file_id'], $metadata['active_filename'], $metadata['active_file_sheets'], $metadata['active_file_rows']);
            $conversation->metadata = $metadata;
            $conversation->save();

            return response()->json([
                'success'            => true,
                'message'            => 'Active document context cleared. Queries will auto-resolve across all workspace sources.',
                'active_spreadsheet' => null,
            ]);
        }

        $doc = KnowledgeDocument::where('workspace_id', $workspaceId)
            ->where(function ($q) use ($fileId) {
                $q->where('source_id', $fileId)->orWhere('id', $fileId);
            })
            ->first();

        if ($doc) {
            $active = $this->attachActiveDocument($conversation, $workspaceId, (string) $fileId, $doc, recordHistory: true);

            return response()->json([
                'success'            => true,
                'message'            => 'Active document set to ' . $active['filename'],
                'active_spreadsheet' => $active,
            ]);
        }

        $uploadedSources = $metadata['uploaded_sources'] ?? [];
        if (isset($uploadedSources[$fileId])) {
            $src = $uploadedSources[$fileId];
            $metadata['active_file_id'] = $fileId;
            $metadata['active_filename'] = $src['filename'] ?? $fileId;
            $metadata['active_file_sheets'] = $src['sheets'] ?? [];
            $metadata['active_file_rows'] = $src['total_rows'] ?? 0;
            $conversation->metadata = $metadata;
            $conversation->save();

            return response()->json([
                'success'            => true,
                'message'            => 'Active document set to ' . ($src['filename'] ?? $fileId),
                'active_spreadsheet' => [
                    'file_id'    => $fileId,
                    'filename'   => $src['filename'] ?? $fileId,
                    'sheets'     => $src['sheets'] ?? [],
                    'total_rows' => $src['total_rows'] ?? 0,
                ],
            ]);
        }

        return response()->json(['success' => false, 'message' => 'Document not found in workspace.'], 404);
    }

    public function switchWorkspace(Request $request): JsonResponse
    {
        $request->validate(['workspace_id' => 'required|integer|exists:workspaces,id']);

        if (! $this->isSuperAdmin(Auth::user())) {
            abort(403, 'Unauthorized: Only superadmins can switch workspace context.');
        }

        $workspaceId = (int) $request->input('workspace_id');
        session(['active_simulator_workspace_id' => $workspaceId]);

        return response()->json([
            'success'      => true,
            'message'      => 'Active simulator workspace switched successfully.',
            'workspace_id' => $workspaceId,
        ]);
    }

    public function simulateWhatsAppScenario(Request $request): JsonResponse
    {
        if (! $this->isSuperAdmin(Auth::user())) {
            abort(403, 'Unauthorized.');
        }

        $query = match ((string) $request->input('type', 'text')) {
            'button' => '[Interactive Button: অর্ডার কনফার্ম করুন]',
            'media'  => '[Attachment: Image] এই শার্টটির প্রাইস কত?',
            default  => 'আপনাদের ক্যাশ অন ডেলিভারি চার্জ কত?',
        };

        $request->merge(['message' => $query, 'agent_mode' => 'whatsapp']);

        return $this->send($request);
    }

    public function simulateDeliveryCsatScenario(Request $request): JsonResponse
    {
        if (! $this->isSuperAdmin(Auth::user())) {
            abort(403, 'Unauthorized.');
        }

        $query = match ((string) $request->input('action', 'trigger_delivery')) {
            'rating_5' => '৫ স্টার, অনেক ভালো সার্ভিস!',
            'rating_1' => '১ স্টার - সাইজ মিলেনি, বাজে ডেলিভারি',
            default    => 'Steadfast Courier Delivered #ORD-SIM',
        };

        $request->merge(['message' => $query, 'agent_mode' => 'csat']);

        return $this->send($request);
    }

    public function simulateCatalogSyncScenario(Request $request): JsonResponse
    {
        if (! $this->isSuperAdmin(Auth::user())) {
            abort(403, 'Unauthorized.');
        }

        $platform = (string) $request->input('platform', 'shopify');
        $query = $platform === 'woocommerce'
            ? 'Sync WooCommerce Store Catalog Product'
            : 'Sync Shopify Store Catalog Product';

        $request->merge(['message' => $query, 'agent_mode' => 'catalog_sync']);

        return $this->send($request);
    }

    /**
     * @return array{file_id: string, filename: string, sheets: array, total_rows: int}|null
     */
    private function attachActiveDocument(
        Conversation $conversation,
        int $workspaceId,
        string $fileId,
        ?KnowledgeDocument $doc = null,
        bool $recordHistory = false,
    ): ?array {
        $doc ??= KnowledgeDocument::where('workspace_id', $workspaceId)
            ->where(function ($q) use ($fileId) {
                $q->where('source_id', $fileId)->orWhere('id', $fileId);
            })
            ->first();

        if (! $doc) {
            return null;
        }

        $effectiveFileId = (string) ($doc->source_id ?? $doc->id);
        $effectiveFilename = (string) ($doc->original_filename ?: $doc->title);
        $effectiveSheets = (array) ($doc->metadata['sheets'] ?? $doc->sheets ?? []);
        $effectiveRows = (int) ($doc->chunk_count ?? $doc->total_rows ?? 0);

        $metadata = $conversation->metadata ?? [];
        $metadata['active_file_id'] = $effectiveFileId;
        $metadata['active_filename'] = $effectiveFilename;
        $metadata['active_file_sheets'] = $effectiveSheets;
        $metadata['active_file_rows'] = $effectiveRows;

        if ($recordHistory) {
            $uploadedSources = $metadata['uploaded_sources'] ?? [];
            $uploadedSources[$effectiveFileId] = [
                'file_id'    => $effectiveFileId,
                'filename'   => $effectiveFilename,
                'sheets'     => $effectiveSheets,
                'total_rows' => $effectiveRows,
            ];
            $metadata['uploaded_sources'] = $uploadedSources;
        }

        $conversation->metadata = $metadata;
        $conversation->save();

        return $metadata['uploaded_sources'][$effectiveFileId] ?? [
            'file_id'    => $effectiveFileId,
            'filename'   => $effectiveFilename,
            'sheets'     => $effectiveSheets,
            'total_rows' => $effectiveRows,
        ];
    }

    private function isSuperAdmin(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        try {
            if (class_exists(RoleEnum::class) && $user->hasRole(RoleEnum::SUPERADMIN->value)) {
                return true;
            }
            if ($user->hasAnyRole(['superadmin', 'super-admin', 'super_admin', 'Super Admin', 'SuperAdmin']) || $user->can('access all workspaces')) {
                return true;
            }
        } catch (\Throwable) {
        }

        return false;
    }

    private function resolveWorkspaceId(?Request $request = null): int
    {
        $request ??= request();
        $user = Auth::user();
        $isSuperAdmin = $this->isSuperAdmin($user);

        if ($isSuperAdmin && $request && $request->filled('workspace_id')) {
            $requestedWsId = (int) $request->input('workspace_id');
            if (Workspace::where('id', $requestedWsId)->exists()) {
                session(['active_simulator_workspace_id' => $requestedWsId]);

                return $requestedWsId;
            }
        }

        if ($isSuperAdmin && session()->has('active_simulator_workspace_id')) {
            $sessionWsId = (int) session('active_simulator_workspace_id');
            if (Workspace::where('id', $sessionWsId)->exists()) {
                return $sessionWsId;
            }
        }

        if ($user && $user->workspace_id) {
            return (int) $user->workspace_id;
        }

        if ($isSuperAdmin && ($firstWs = Workspace::first())) {
            session(['active_simulator_workspace_id' => (int) $firstWs->id]);

            return (int) $firstWs->id;
        }

        abort(403, 'Unauthorized: User is not associated with an active workspace context.');
    }

    private function resolveSimulatorConversation(Request $request, int $workspaceId): Conversation
    {
        $currentUser = Auth::user();
        $userIdentifier = $currentUser?->id
            ? 'user_' . $currentUser->id
            : ($request->hasSession() ? 'sess_' . $request->session()->getId() : 'default');
        $sessionKey = 'simulator_' . $userIdentifier . '_ws_' . $workspaceId;

        $channel = Channel::where('slug', 'simulator')->first() ?? Channel::create([
            'name'   => 'Simulator Channel',
            'slug'   => 'simulator',
            'driver' => 'web',
        ]);

        $channelAccount = ChannelAccount::firstOrCreate(
            ['workspace_id' => $workspaceId, 'external_id' => 'sim_acc_' . $workspaceId],
            [
                'name'         => 'Simulator Account',
                'channel_id'   => $channel->id,
                'access_token' => 'simulator_token',
                'is_active'    => true,
            ]
        );

        if ($channelAccount->channel_id !== $channel->id) {
            $channelAccount->channel_id = $channel->id;
            $channelAccount->save();
        }

        $isOwnerOrAdmin = $currentUser?->hasRole('owner')
            || $currentUser?->hasRole('admin')
            || $currentUser?->hasRole('superadmin');
        $effectiveRole = $isOwnerOrAdmin
            ? 'owner'
            : ($currentUser?->hasRole('manager') ? 'manager' : ($currentUser?->roles->first()?->name ?? 'staff'));

        $conversation = Conversation::firstOrCreate(
            ['channel_account_id' => $channelAccount->id, 'external_user_id' => $sessionKey],
            [
                'status'         => 'active',
                'customer_name'  => $currentUser?->name ?? 'Simulator User',
                'last_direction' => 'inbound',
                'metadata'       => ['is_simulator' => true, 'is_customer' => false, 'role' => $effectiveRole],
            ]
        );

        $meta = $conversation->metadata ?? [];
        $meta['is_simulator'] = true;
        $meta['is_customer'] = false;
        $meta['role'] = $effectiveRole;
        $conversation->metadata = $meta;
        $conversation->save();

        return $conversation;
    }
}
