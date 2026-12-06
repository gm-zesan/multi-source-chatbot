<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\AI\CFO\OwnerCfoChatOrchestrator;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OwnerAiChatController extends Controller
{
    public function __construct(
        private readonly OwnerCfoChatOrchestrator $orchestrator,
    ) {}

    /**
     * Ask a question to the Virtual CFO / Owner Business Intelligence Agent.
     */
    public function ask(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question'       => 'required|string|max:1000',
            'workspace_id'   => 'nullable|integer|exists:workspaces,id',
            'history'        => 'nullable|array|max:10',
            'history.*.role' => 'required|string|in:user,assistant',
            'history.*.text' => 'nullable|string|max:10000',
        ]);

        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
        }

        // Enforce strict Zero-Implicit-Tenant Invariant: never fall back to workspace ID 1.
        $workspaceId = ($user->hasRole('superadmin') && ! empty($validated['workspace_id']))
            ? (int) $validated['workspace_id']
            : (int) ($user->workspace_id ?? 0);

        if ($workspaceId <= 0) {
            return response()->json([
                'status'  => 'error',
                'message' => 'A valid workspace context is required.',
            ], 422);
        }

        $workspace = Workspace::find($workspaceId, ['id', 'name']);
        if (! $workspace) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Workspace not found.',
            ], 404);
        }

        $history = array_values(array_filter(
            array_map(
                fn ($item) => [
                    'role' => $item['role'],
                    'text' => trim(mb_substr((string) ($item['text'] ?? ''), 0, 2000)),
                ],
                $validated['history'] ?? []
            ),
            fn ($item) => $item['text'] !== ''
        ));

        return response()->json(
            $this->orchestrator->handle($user, (int) $workspace->id, (string) $workspace->name, $validated['question'], $history)
        );
    }

    /**
     * Suggested quick prompts for the Virtual CFO widget.
     */
    public function suggestions(): JsonResponse
    {
        return response()->json([
            'status'      => 'success',
            'suggestions' => [
                [
                    'text'  => 'আমার কয়টা মেসেজ গেছে এবং কত টাকা খরচ হয়েছে?',
                    'label' => '💬 মেসেজ ও ব্যালেন্স হিসাব',
                ],
                [
                    'text'  => 'আজকের মোট সেলস ও রেভিনিউ কত?',
                    'label' => '💰 আজকের সেলস',
                ],
                [
                    'text'  => 'কোন প্রোডাক্টটি সবচেয়ে বেশি বিক্রি হচ্ছে?',
                    'label' => '🔥 টপ সেলিং প্রোডাক্ট',
                ],
                [
                    'text'  => 'কোন কোন আইটেমের স্টক কম রয়েছে?',
                    'label' => '⚠️ লো-স্টক ইনভেন্টরি',
                ],
                [
                    'text'  => 'চলতি মাসের নিট লাভ বা মার্জিন কত?',
                    'label' => '📈 লাভ ও মার্জিন',
                ],
                [
                    'text'  => 'আমাদের নিয়মিত ও রিপিট কাস্টমার কেমন?',
                    'label' => '👥 কাস্টমার এনগেজমেন্ট',
                ],
            ],
        ]);
    }
}
