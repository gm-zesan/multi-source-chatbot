<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\RoleEnum;
use App\Http\Requests\StoreFAQRequest;
use App\Http\Requests\UpdateFAQRequest;
use App\Models\FAQ;
use App\Models\User;
use App\Services\FAQ\FAQService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class FAQController extends Controller
{
    public function __construct(
        private readonly FAQService $faqService
    ) {}

    /**
     * Display a listing of FAQs.
     */
    public function index(Request $request): View|JsonResponse|RedirectResponse
    {
        if ($request->ajax() || $request->wantsJson() || $request->has('draw')) {
            return $this->faqService->getDataTables($request);
        }

        return redirect()->route('knowledge-base.index', ['tab' => 'faqs']);
    }

    /**
     * Show the form for creating a new FAQ.
     */
    public function create(): View
    {
        /** @var User|null $user */
        $user = Auth::user();
        $isSuperAdmin = $user && $user->hasRole(RoleEnum::SUPERADMIN->value);

        return view('admin.faqs.create', [
            'isSuperAdmin' => $isSuperAdmin,
            'workspaces'   => $isSuperAdmin ? \App\Models\Workspace::orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    /**
     * Store a newly created FAQ.
     */
    public function store(StoreFAQRequest $request): RedirectResponse
    {
        $faq = $this->faqService->create($request->validated());

        if (! app()->runningUnitTests() && $faq->lifecycle_status === \App\Enums\FaqLifecycleStatus::SYNCING) {
            try {
                \App\Jobs\FAQIndexJob::dispatchSync($faq, 'index');
            } catch (\Throwable) {
                // Async queue job dispatched by FAQService remains as fallback
            }
        }

        $targetRoute = ($request->input('redirect_to') === 'hub' || str_contains((string) $request->header('referer'), 'knowledge-base'))
            ? route('knowledge-base.index', ['tab' => 'faqs'])
            : route('faqs.index');

        return redirect($targetRoute)
            ->with('success', 'FAQ created successfully.');
    }

    /**
     * Show the form for editing the specified FAQ.
     */
    public function edit(FAQ $faq): View
    {
        $this->authorizeWorkspace($faq);

        return view('admin.faqs.edit', [
            'faq' => $faq,
        ]);
    }

    /**
     * Update the specified FAQ.
     */
    public function update(UpdateFAQRequest $request, FAQ $faq): RedirectResponse
    {
        $this->authorizeWorkspace($faq);

        $faq = $this->faqService->update($faq, $request->validated());

        if (! app()->runningUnitTests() && $faq->lifecycle_status === \App\Enums\FaqLifecycleStatus::SYNCING) {
            try {
                \App\Jobs\FAQIndexJob::dispatchSync($faq, 'update');
            } catch (\Throwable) {
                // Async queue job remains as fallback
            }
        }

        $targetRoute = ($request->input('redirect_to') === 'hub' || str_contains((string) $request->header('referer'), 'knowledge-base'))
            ? route('knowledge-base.index', ['tab' => 'faqs'])
            : route('faqs.index');

        return redirect($targetRoute)
            ->with('success', 'FAQ updated successfully.');
    }

    /**
     * Soft delete the specified FAQ.
     */
    public function destroy(FAQ $faq): RedirectResponse
    {
        $this->authorizeWorkspace($faq);

        $this->faqService->delete($faq);

        $targetRoute = (request()->input('redirect_to') === 'hub' || str_contains((string) request()->header('referer'), 'knowledge-base'))
            ? route('knowledge-base.index', ['tab' => 'faqs'])
            : route('faqs.index');

        return redirect($targetRoute)
            ->with('success', 'FAQ moved to trash.');
    }

    /**
     * Restore a soft-deleted FAQ.
     */
    public function restore(string $id): RedirectResponse
    {
        $this->faqService->restore($id);

        $targetRoute = (request()->input('redirect_to') === 'hub' || str_contains((string) request()->header('referer'), 'knowledge-base'))
            ? route('knowledge-base.index', ['tab' => 'faqs'])
            : route('faqs.index');

        return redirect($targetRoute)
            ->with('success', 'FAQ restored successfully.');
    }

    /**
     * Toggle active/inactive status.
     */
    public function toggleActive(FAQ $faq): JsonResponse
    {
        $this->authorizeWorkspace($faq);

        $active = $this->faqService->toggleActive($faq);

        return response()->json([
            'success' => true,
            'is_active' => $active,
            'message' => $active ? 'FAQ activated.' : 'FAQ deactivated.',
        ]);
    }

    /**
     * Bulk soft delete FAQs.
     */
    public function bulkDelete(Request $request): RedirectResponse
    {
        $request->validate([
            'ids'   => 'required|array',
            'ids.*' => 'string|exists:faqs,id',
        ]);

        $count = $this->faqService->bulkDelete($request->input('ids'));

        return redirect()->route('faqs.index')
            ->with('success', "$count FAQ(s) moved to trash.");
    }

    /**
     * Manually trigger re-sync to vector search engine.
     */
    public function resync(Request $request, FAQ $faq): JsonResponse|RedirectResponse
    {
        $this->authorizeWorkspace($faq);

        $this->faqService->resync($faq);

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Sync job queued successfully. Vector index is updating.',
            ]);
        }

        return redirect()->back()->with('success', 'FAQ re-sync job dispatched successfully.');
    }

    /**
     * Ensure the FAQ belongs to the user's workspace.
     * Superadmins are allowed to manage FAQs across all workspaces.
     */
    private function authorizeWorkspace(FAQ $faq): void
    {
        /** @var User|null $user */
        $user = Auth::user();

        if ($user && $user->hasRole(RoleEnum::SUPERADMIN->value)) {
            return;
        }

        if ($faq->workspace_id !== $user?->workspace_id) {
            abort(403);
        }
    }
}
