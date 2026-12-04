<?php

declare(strict_types=1);

namespace App\Services\FAQ;

use App\Enums\RoleEnum;
use App\Models\FAQ;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\DataTables;

class FAQService
{
    public function __construct(
        private readonly FAQIndexer $indexer,
        private readonly ?\App\Services\Retrieval\RetrievalClient $retrievalClient = null,
    ) {}

    /**
     * Get the authenticated user's workspace ID.
     */
    private function getWorkspaceId(): ?int
    {
        return Auth::user()?->workspace_id;
    }

    /**
     * Resolve and validate the authorized workspace ID for FAQ mutations.
     *
     * @throws ValidationException
     */
    public function resolveAuthorizedWorkspaceId(?int $explicitWorkspaceId = null): int
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (! $user) {
            throw ValidationException::withMessages([
                'workspace' => 'Unauthenticated user context.',
            ]);
        }

        $isSuperAdmin = $user->hasRole(RoleEnum::SUPERADMIN->value);

        if ($isSuperAdmin) {
            if ($explicitWorkspaceId !== null && $explicitWorkspaceId > 0) {
                $exists = \App\Models\Workspace::where('id', $explicitWorkspaceId)->exists();
                if (! $exists) {
                    throw ValidationException::withMessages([
                        'workspace_id' => 'The selected workspace does not exist.',
                    ]);
                }

                return $explicitWorkspaceId;
            }

            if ($user->workspace_id !== null && (int) $user->workspace_id > 0) {
                return (int) $user->workspace_id;
            }

            throw ValidationException::withMessages([
                'workspace_id' => 'No active workspace selected or found for superadmin context.',
            ]);
        }

        // Regular tenant user
        $userWorkspaceId = $user->workspace_id !== null ? (int) $user->workspace_id : 0;
        if ($userWorkspaceId <= 0) {
            throw ValidationException::withMessages([
                'workspace_id' => 'No active workspace found for this user context.',
            ]);
        }

        if ($explicitWorkspaceId !== null && $explicitWorkspaceId > 0 && $explicitWorkspaceId !== $userWorkspaceId) {
            throw ValidationException::withMessages([
                'workspace_id' => 'Unauthorized workspace selection. Users may only target their assigned workspace.',
            ]);
        }

        return $userWorkspaceId;
    }

    /**
     * Return a query scoped to the current workspace.
     *
     * Superadmin sees all records across all workspaces.
     * Regular users are scoped to their own workspace.
     */
    private function workspaceQuery()
    {
        /** @var User|null $user */
        $user = Auth::user();

        // Superadmin sees everything
        if ($user && $user->hasRole(RoleEnum::SUPERADMIN->value)) {
            return FAQ::query();
        }

        // Regular users scope to their workspace
        return FAQ::where('workspace_id', $this->getWorkspaceId());
    }

    /**
     * Get all FAQs for DataTables (server-side).
     */
    public function getDataTables(?Request $request = null): JsonResponse
    {
        $query = $this->workspaceQuery();

        /** @var User|null $user */
        $user = Auth::user();
        if ($user && $user->hasRole(RoleEnum::SUPERADMIN->value) && $request?->filled('workspace_id')) {
            $query->where('workspace_id', (int) $request->input('workspace_id'));
        }

        $status = $request?->input('status');
        if ($status === 'trashed') {
            $query->onlyTrashed();
        } elseif ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        } else {
            $query->withTrashed();
        }

        $typeGroup = $request?->input('type_group');
        if ($typeGroup === 'faq') {
            $query->where(function ($q) {
                $q->where('document_type', 'faq')
                  ->orWhereNull('document_type')
                  ->orWhere('document_type', '');
            });
        } elseif ($typeGroup === 'policy') {
            $query->whereIn('document_type', [
                'refund_policy', 'return_policy', 'exchange_policy', 'delivery_policy',
                'payment_policy', 'cancellation_policy', 'warranty_policy', 'terms',
                'privacy_policy', 'social_media_policy',
            ]);
        } elseif ($typeGroup === 'business_info') {
            $query->whereIn('document_type', ['about_us', 'contact', 'customer_support']);
        }

        $documentType = $request?->input('document_type');
        if ($documentType && ! $typeGroup) {
            $query->where('document_type', $documentType);
        }

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('question', function (FAQ $faq) {
                return $faq->question;
            })
            ->addColumn('document_type', function (FAQ $faq) {
                $label = $faq->documentTypeLabel();
                if ($faq->isPolicy()) {
                    $badgeClass = 'app-badge app-badge-pill app-badge-purple';
                    $icon = 'ri-shield-check-line';
                } elseif ($faq->isBusinessInfo()) {
                    $badgeClass = 'app-badge app-badge-pill app-badge-success';
                    $icon = 'ri-building-line';
                } else {
                    $badgeClass = 'app-badge app-badge-pill app-badge-primary';
                    $icon = 'ri-question-line';
                }

                return '<span class="' . $badgeClass . '">'
                    . '<i class="' . $icon . '"></i><span>' . e($label) . '</span></span>';
            })
            ->addColumn('priority', function (FAQ $faq) {
                return $faq->priority;
            })
            ->addColumn('hit_count', function (FAQ $faq) {
                return '<span class="badge bg-info">' . number_format($faq->hit_count) . '</span>';
            })
            ->addColumn('status_badge', function (FAQ $faq) {
                if ($faq->trashed()) {
                    return '<span class="badge bg-secondary">Deleted</span>';
                }

                $status = $faq->lifecycle_status ?? ($faq->is_active ? \App\Enums\FaqLifecycleStatus::ACTIVE : \App\Enums\FaqLifecycleStatus::DRAFT);

                return match ($status) {
                    \App\Enums\FaqLifecycleStatus::ACTIVE => '<span class="badge bg-success" style="font-size: 11px;"><i class="ri-checkbox-circle-line me-1"></i>Active</span>',
                    \App\Enums\FaqLifecycleStatus::SYNCING, \App\Enums\FaqLifecycleStatus::VALIDATING => '<span class="badge" style="background-color: #8b5cf6; color: white; font-size: 11px;"><i class="ri-refresh-line ri-spin me-1"></i>Syncing</span>',
                    \App\Enums\FaqLifecycleStatus::SYNC_FAILED, \App\Enums\FaqLifecycleStatus::VALIDATION_FAILED => '<span class="badge bg-danger" style="font-size: 11px;" title="' . e($faq->sync_error ?? 'Sync failed') . '"><i class="ri-close-circle-line me-1"></i>Sync Failed</span>',
                    default => '<span class="badge bg-secondary" style="font-size: 11px;">Draft</span>',
                };
            })
            ->addColumn('is_active', function (FAQ $faq) {
                return ['id' => $faq->id, 'is_active' => $faq->is_active];
            })
            ->addColumn('action-btn', function (FAQ $faq) {
                return [
                    'id'         => $faq->id,
                    'trashed'    => $faq->trashed(),
                    'has_failed' => $faq->hasFailed(),
                    'error'      => $faq->sync_error,
                ];
            })
            ->rawColumns(['document_type', 'hit_count', 'status_badge'])
            ->make(true);
    }

    /**
     * Create a new FAQ.
     */
    public function create(array $data): FAQ
    {
        $explicitWsId = isset($data['workspace_id']) && $data['workspace_id'] !== '' ? (int) $data['workspace_id'] : null;
        $authorizedWsId = $this->resolveAuthorizedWorkspaceId($explicitWsId);

        $faq = DB::transaction(function () use ($data, $authorizedWsId) {
            $data['workspace_id'] = $authorizedWsId;
            $data['searchable_text'] = strip_tags(($data['question'] ?? '') . ' ' . ($data['answer'] ?? ''));
            $data['created_by'] = Auth::id();

            $wantsActive = (bool) ($data['is_active'] ?? true);
            if ($wantsActive) {
                // Starts as SYNCING and is unsearchable until vector sync succeeds
                $data['lifecycle_status'] = \App\Enums\FaqLifecycleStatus::SYNCING->value;
                $data['is_active'] = false;
            } else {
                $data['lifecycle_status'] = \App\Enums\FaqLifecycleStatus::DRAFT->value;
                $data['is_active'] = false;
            }

            return FAQ::create($data);
        });

        if ($faq->lifecycle_status === \App\Enums\FaqLifecycleStatus::SYNCING) {
            try {
                $this->indexer->dispatchIndex($faq, 'index');
            } catch (\Throwable $e) {
                FAQ::where('id', $faq->id)
                    ->where('updated_at', $faq->updated_at)
                    ->where('lifecycle_status', \App\Enums\FaqLifecycleStatus::SYNCING->value)
                    ->update([
                        'lifecycle_status' => \App\Enums\FaqLifecycleStatus::SYNC_FAILED->value,
                        'is_active'        => false,
                        'sync_error'       => 'Queue dispatch failed: ' . $e->getMessage(),
                    ]);
                $faq->refresh();
                Log::error('[FAQService] Queue dispatch failed on create', [
                    'faq_id' => $faq->id,
                    'error'  => $e->getMessage(),
                ]);
            }
        }

        return $faq;
    }

    /**
     * Update an existing FAQ.
     */
    public function update(FAQ $faq, array $data): FAQ
    {
        $faq = DB::transaction(function () use ($faq, $data) {
            if (isset($data['question']) || isset($data['answer'])) {
                $data['searchable_text'] = strip_tags(
                    ($data['question'] ?? $faq->question) . ' ' . ($data['answer'] ?? $faq->answer)
                );
            }
            $data['updated_by'] = Auth::id();

            $wantsActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $faq->is_active;
            if ($wantsActive) {
                $data['lifecycle_status'] = \App\Enums\FaqLifecycleStatus::SYNCING->value;
                $data['is_active'] = false;
                $data['sync_error'] = null;
            } else {
                $data['lifecycle_status'] = \App\Enums\FaqLifecycleStatus::DRAFT->value;
                $data['is_active'] = false;
            }

            $faq->update($data);

            return $faq->fresh();
        });

        if ($faq->lifecycle_status === \App\Enums\FaqLifecycleStatus::SYNCING) {
            try {
                $this->indexer->dispatchIndex($faq, 'update');
            } catch (\Throwable $e) {
                FAQ::where('id', $faq->id)
                    ->where('updated_at', $faq->updated_at)
                    ->where('lifecycle_status', \App\Enums\FaqLifecycleStatus::SYNCING->value)
                    ->update([
                        'lifecycle_status' => \App\Enums\FaqLifecycleStatus::SYNC_FAILED->value,
                        'is_active'        => false,
                        'sync_error'       => 'Queue dispatch failed: ' . $e->getMessage(),
                    ]);
                $faq->refresh();
                Log::error('[FAQService] Queue dispatch failed on update', [
                    'faq_id' => $faq->id,
                    'error'  => $e->getMessage(),
                ]);
            }
        } else {
            try {
                $this->indexer->dispatchIndex($faq, 'delete');
            } catch (\Throwable $e) {
                Log::error('[FAQService] Queue dispatch failed on delete sync', [
                    'faq_id' => $faq->id,
                    'error'  => $e->getMessage(),
                ]);
            }
        }

        return $faq;
    }

    /**
     * Soft delete a FAQ.
     */
    public function delete(FAQ $faq): void
    {
        $faq->delete();
        $this->indexer->dispatchIndex($faq, 'delete');
    }

    /**
     * Restore a soft-deleted FAQ.
     */
    public function restore(string $id): void
    {
        $faq = $this->workspaceQuery()->withTrashed()->findOrFail($id);
        $faq->restore();
        $this->indexer->dispatchIndex($faq, 'index');
    }

    /**
     * Bulk soft delete FAQs.
     */
    public function bulkDelete(array $ids): int
    {
        $count = $this->workspaceQuery()->whereIn('id', $ids)->delete();

        // Dispatch delete jobs for each removed FAQ
        FAQ::onlyTrashed()->whereIn('id', $ids)->chunk(100, function ($faqs) {
            $this->indexer->dispatchBatch($faqs, 'delete');
        });

        return $count;
    }

    /**
     * Toggle active/inactive status.
     */
    public function toggleActive(FAQ $faq): bool
    {
        $newActive = ! $faq->is_active;

        if ($newActive) {
            $faq->update([
                'is_active'        => false,
                'lifecycle_status' => \App\Enums\FaqLifecycleStatus::SYNCING,
                'sync_error'       => null,
                'updated_by'       => Auth::id(),
            ]);
            $this->indexer->dispatchIndex($faq, 'index');
            return true;
        }

        $faq->update([
            'is_active'        => false,
            'lifecycle_status' => \App\Enums\FaqLifecycleStatus::DRAFT,
            'updated_by'       => Auth::id(),
        ]);
        $this->indexer->dispatchIndex($faq, 'delete');
        return false;
    }

    /**
     * Manually trigger immediate re-sync to vector search engine.
     */
    public function resync(FAQ $faq): void
    {
        $faq->update([
            'lifecycle_status' => \App\Enums\FaqLifecycleStatus::SYNCING,
            'is_active'        => false,
            'sync_error'       => null,
        ]);

        $this->indexer->dispatchIndex($faq, 'index');
    }

    /**
     * Re-index active FAQs to the vector search engine (Python AI service & Typesense).
     *
     * Directly synchronizes each active FAQ, updates its lifecycle status to ACTIVE,
     * and clears any existing sync errors without depending on background queue workers.
     *
     * @return array{total: int, synced: int, failed: int}
     */
    public function reindexAll(?int $workspaceId = null): array
    {
        $retrievalClient = $this->retrievalClient ?? app(\App\Services\Retrieval\RetrievalClient::class);

        $query = FAQ::query()->where('is_active', true);

        if ($workspaceId !== null && $workspaceId > 0) {
            $query->where('workspace_id', $workspaceId);
        } else {
            /** @var User|null $user */
            $user = Auth::user();
            if ($user && ! $user->hasRole(RoleEnum::SUPERADMIN->value)) {
                $query->where('workspace_id', $user->workspace_id);
            }
        }

        $faqs = $query->get();
        $total = $faqs->count();
        $synced = 0;
        $failed = 0;

        foreach ($faqs as $faq) {
            try {
                $faq->update([
                    'lifecycle_status' => \App\Enums\FaqLifecycleStatus::SYNCING,
                    'sync_error'       => null,
                ]);

                $success = $retrievalClient->syncFaq($faq);

                if ($success) {
                    $faq->update([
                        'lifecycle_status' => \App\Enums\FaqLifecycleStatus::ACTIVE,
                        'is_active'        => true,
                        'sync_error'       => null,
                    ]);
                    $synced++;
                } else {
                    $faq->update([
                        'lifecycle_status' => \App\Enums\FaqLifecycleStatus::SYNC_FAILED,
                        'sync_error'       => 'Vector sync returned non-200 from retrieval engine',
                    ]);
                    $failed++;
                }
            } catch (\Throwable $e) {
                $faq->update([
                    'lifecycle_status' => \App\Enums\FaqLifecycleStatus::SYNC_FAILED,
                    'sync_error'       => $e->getMessage(),
                ]);
                $failed++;
            }
        }

        return [
            'total'  => $total,
            'synced' => $synced,
            'failed' => $failed,
        ];
    }
}
