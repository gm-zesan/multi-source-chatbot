<?php

declare(strict_types=1);

namespace App\Services\Knowledge;

use App\Enums\DocumentLifecycleStatus;
use App\Enums\IngestionPurpose;
use App\Enums\RoleEnum;
use App\Models\KnowledgeDocument;
use App\Models\StructuredRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Analytics\AnalyticsClient;
use App\Services\Retrieval\RetrievalClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Facade and lifecycle orchestrator for tenant-isolated knowledge documents.
 * Delegates extraction/chunking, semantic indexing, spreadsheet analytics registration,
 * and preview/DataTables formatting to focused Knowledge domain services.
 */
class KnowledgeDocumentService
{
    public function __construct(
        private readonly AnalyticsClient $analyticsClient,
        private readonly ?RetrievalClient $retrievalClient = null,
        private readonly ?DocumentTextExtractor $textExtractor = null,
        private readonly ?KnowledgeBaseIndexerService $indexer = null,
        private readonly ?SpreadsheetAnalyticsRegistrar $analyticsRegistrar = null,
        private readonly ?DocumentPreviewAndTableService $previewAndTableService = null,
    ) {}

    public function retrievalClient(): RetrievalClient
    {
        return $this->retrievalClient ?? app(RetrievalClient::class);
    }

    /**
     * Get the authenticated user's workspace ID.
     */
    public function getWorkspaceId(): ?int
    {
        return Auth::user()?->workspace_id;
    }

    /**
     * Resolve and validate the authorized workspace ID for the current user context.
     * Fails closed when tenant context is missing or invalid.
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

        if ($user->hasRole(RoleEnum::SUPERADMIN->value)) {
            if ($explicitWorkspaceId !== null && $explicitWorkspaceId > 0) {
                if (! Workspace::where('id', $explicitWorkspaceId)->exists()) {
                    throw ValidationException::withMessages([
                        'workspace' => 'The selected workspace does not exist.',
                    ]);
                }

                return $explicitWorkspaceId;
            }

            if ($user->workspace_id !== null && (int) $user->workspace_id > 0) {
                return (int) $user->workspace_id;
            }

            throw ValidationException::withMessages([
                'workspace' => 'No active workspace selected or found for superadmin context.',
            ]);
        }

        $userWorkspaceId = $user->workspace_id !== null ? (int) $user->workspace_id : 0;
        if ($userWorkspaceId <= 0) {
            throw ValidationException::withMessages([
                'workspace' => 'No active workspace found for this user context.',
            ]);
        }

        if ($explicitWorkspaceId !== null && $explicitWorkspaceId > 0 && $explicitWorkspaceId !== $userWorkspaceId) {
            throw ValidationException::withMessages([
                'workspace' => 'Unauthorized workspace selection. Users may only target their assigned workspace.',
            ]);
        }

        return $userWorkspaceId;
    }

    /**
     * Return a query scoped to the current authorized workspace.
     *
     * @return Builder<KnowledgeDocument>
     */
    public function workspaceQuery(): Builder
    {
        /** @var User|null $user */
        $user = Auth::user();

        if ($user && $user->hasRole(RoleEnum::SUPERADMIN->value)) {
            return KnowledgeDocument::query();
        }

        if ($user) {
            return KnowledgeDocument::where('workspace_id', $this->getWorkspaceId());
        }

        if (app()->runningInConsole()) {
            return KnowledgeDocument::query();
        }

        return KnowledgeDocument::where('workspace_id', $this->getWorkspaceId());
    }

    /**
     * Get all documents for DataTables (server-side).
     */
    public function getDataTables(?Request $request = null): JsonResponse
    {
        return $this->previewAndTableService()->getDataTables($this->workspaceQuery(), $request);
    }

    /**
     * Store and persist an uploaded knowledge document and dispatch registration/indexing.
     *
     * @throws ValidationException
     */
    public function store(
        UploadedFile $file,
        ?string $title = null,
        ?IngestionPurpose $purpose = null,
        ?int $explicitWorkspaceId = null
    ): KnowledgeDocument {
        $workspaceId = $this->resolveAuthorizedWorkspaceId($explicitWorkspaceId);

        $contentHash = hash_file('sha256', $file->getRealPath());
        if ($contentHash === false) {
            throw new \RuntimeException('Failed to compute file content hash.');
        }

        $existing = KnowledgeDocument::where('workspace_id', $workspaceId)
            ->where('active_content_hash', $contentHash)
            ->where('lifecycle_status', '!=', DocumentLifecycleStatus::FAILED->value)
            ->first();

        if ($existing) {
            throw ValidationException::withMessages([
                'document' => 'A document with identical content already exists in this workspace.',
            ]);
        }

        KnowledgeDocument::where('workspace_id', $workspaceId)
            ->where('active_content_hash', $contentHash)
            ->where('lifecycle_status', DocumentLifecycleStatus::FAILED->value)
            ->update(['active_content_hash' => null]);

        $fileUuid = (string) Str::uuid();
        $extension = strtolower($file->getClientOriginalExtension() ?: ($file->guessExtension() ?? 'xlsx'));
        $storageFilename = "{$fileUuid}.{$extension}";
        $relativeDir = "documents/{$workspaceId}";
        $relativePath = "{$relativeDir}/{$storageFilename}";

        if (! Storage::disk('local')->putFileAs($relativeDir, $file, $storageFilename)) {
            throw new \RuntimeException('Failed to write file to private storage.');
        }

        $resolvedPurpose = $purpose ?? IngestionPurpose::resolve(
            value: null,
            document: null,
            filename: $file->getClientOriginalName()
        );

        try {
            $document = DB::transaction(function () use ($file, $title, $workspaceId, $relativePath, $contentHash, $fileUuid, $resolvedPurpose) {
                $docTitle = ! empty(trim((string) $title))
                    ? trim((string) $title)
                    : pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);

                $doc = new KnowledgeDocument([
                    'workspace_id'        => $workspaceId,
                    'title'               => $docTitle,
                    'original_filename'   => $file->getClientOriginalName(),
                    'file_path'           => $relativePath,
                    'mime_type'           => $file->getMimeType() ?: 'application/octet-stream',
                    'file_size'           => $file->getSize(),
                    'content_hash'        => $contentHash,
                    'active_content_hash' => $contentHash,
                    'lifecycle_status'    => DocumentLifecycleStatus::PENDING_INGESTION,
                    'purpose'             => $resolvedPurpose,
                    'chunk_count'         => 0,
                    'sheets_count'        => 1,
                    'version'             => 1,
                    'is_active'           => false,
                    'error_message'       => null,
                    'metadata'            => [
                        'ingestion_purpose' => $resolvedPurpose->value,
                    ],
                    'created_by'          => Auth::id(),
                    'updated_by'          => Auth::id(),
                ]);
                $doc->id = $fileUuid;
                $doc->source_id = $fileUuid;
                $doc->save();

                return $doc;
            });
        } catch (UniqueConstraintViolationException) {
            $this->safeDeleteFile($relativePath);
            throw ValidationException::withMessages([
                'document' => 'A document with identical content already exists in this workspace.',
            ]);
        } catch (\Throwable $e) {
            $this->safeDeleteFile($relativePath);
            throw $e;
        }

        if ($resolvedPurpose === IngestionPurpose::DATA_ANALYTICS) {
            $this->processAnalyticsRegistration($document);
        } else {
            $this->processKnowledgeBaseIngestion($document);
        }

        return $document;
    }

    /**
     * Store and persist a text-based knowledge document (FAQ / Policy / Text).
     */
    public function storeText(
        string $title,
        string $textContent,
        ?IngestionPurpose $purpose = null,
        ?int $explicitWorkspaceId = null
    ): KnowledgeDocument {
        $workspaceId = $this->resolveAuthorizedWorkspaceId($explicitWorkspaceId);

        $fileUuid = (string) Str::uuid();
        $relativePath = "documents/{$workspaceId}/{$fileUuid}.txt";

        if (! Storage::disk('local')->put($relativePath, $textContent)) {
            throw new \RuntimeException('Failed to write text document to private storage.');
        }

        $contentHash = hash('sha256', $textContent);
        $resolvedPurpose = $purpose ?? IngestionPurpose::KNOWLEDGE_BASE;

        $existing = KnowledgeDocument::where('workspace_id', $workspaceId)
            ->where('active_content_hash', $contentHash)
            ->whereNull('deleted_at')
            ->first();

        if ($existing) {
            $this->safeDeleteFile($relativePath);
            throw ValidationException::withMessages([
                'content' => 'An active knowledge document with identical content already exists in this workspace.',
            ]);
        }

        $document = DB::transaction(function () use ($title, $textContent, $workspaceId, $relativePath, $contentHash, $fileUuid, $resolvedPurpose) {
            $doc = new KnowledgeDocument([
                'workspace_id'        => $workspaceId,
                'title'               => trim($title),
                'original_filename'   => Str::slug($title) . '.txt',
                'file_path'           => $relativePath,
                'mime_type'           => 'text/plain',
                'file_size'           => strlen($textContent),
                'content_hash'        => $contentHash,
                'active_content_hash' => $contentHash,
                'lifecycle_status'    => DocumentLifecycleStatus::PENDING_INGESTION,
                'purpose'             => $resolvedPurpose,
                'chunk_count'         => 0,
                'sheets_count'        => 1,
                'version'             => 1,
                'is_active'           => false,
                'error_message'       => null,
                'metadata'            => [
                    'ingestion_purpose'         => $resolvedPurpose->value,
                    'raw_text'                  => $textContent,
                    'extracted_character_count' => mb_strlen($textContent),
                    'line_count'                => substr_count($textContent, "\n") + 1,
                    'ingested_at'               => now()->toIso8601String(),
                ],
                'created_by'          => Auth::id(),
                'updated_by'          => Auth::id(),
            ]);
            $doc->id = $fileUuid;
            $doc->source_id = $fileUuid;
            $doc->save();

            return $doc;
        });

        if ($resolvedPurpose === IngestionPurpose::KNOWLEDGE_BASE) {
            $this->processKnowledgeBaseIngestion($document);
        } else {
            $document->update([
                'lifecycle_status' => DocumentLifecycleStatus::ACTIVE,
                'is_active'        => true,
            ]);
        }

        return $document;
    }

    public function processAnalyticsRegistration(KnowledgeDocument $document): void
    {
        $this->analyticsRegistrar()->register($document, $this->analyticsClient);
    }

    public function processKnowledgeBaseIngestion(KnowledgeDocument $document): void
    {
        $this->indexer()->ingest($document, $this->retrievalClient);
    }

    public function extractDocumentText(KnowledgeDocument $document): string
    {
        return $this->textExtractor()->extractDocumentText($document);
    }

    public function extractSpreadsheetText(string $absolutePath, string $extension): string
    {
        return $this->textExtractor()->extractSpreadsheetText($absolutePath, $extension);
    }

    public function extractCsvText(string $absolutePath): string
    {
        return $this->textExtractor()->extractCsvText($absolutePath);
    }

    /**
     * @return array<string, mixed>
     */
    public function extractDocumentIngestionMetadata(KnowledgeDocument $document, string $extractedText): array
    {
        return $this->textExtractor()->extractDocumentIngestionMetadata($document, $extractedText);
    }

    /**
     * @return array<int, string>
     */
    public function chunkText(string $text, int $chunkSize = 500, int $overlap = 80): array
    {
        return $this->textExtractor()->chunkText($text, $chunkSize, $overlap);
    }

    /**
     * @return array<int, string>
     */
    public function chunkDocumentText(string $text, string $documentTitle = '', int $chunkSize = 500, int $overlap = 80): array
    {
        return $this->textExtractor()->chunkDocumentText($text, $documentTitle, $chunkSize, $overlap);
    }

    public function cleanupAbandonedPendingGeneration(KnowledgeDocument $document): bool
    {
        return $this->indexer()->cleanupAbandonedPendingGeneration($document, $this->retrievalClient);
    }

    public function cleanupGenerationChunks(KnowledgeDocument $document, string $generationId, int $count): bool
    {
        return $this->indexer()->cleanupGenerationChunks($document, $generationId, $count, $this->retrievalClient);
    }

    public function cleanupLegacyChunks(KnowledgeDocument $document, int $count): bool
    {
        return $this->indexer()->cleanupLegacyChunks($document, $count, $this->retrievalClient);
    }

    public function cleanupKnowledgeBaseChunks(KnowledgeDocument $document, ?int $expectedChunkCount = null): void
    {
        $this->indexer()->cleanupKnowledgeBaseChunks($document, $expectedChunkCount, $this->retrievalClient);
    }

    /**
     * Retry registration or semantic indexing for a failed document.
     */
    public function retry(string $id): KnowledgeDocument
    {
        /** @var KnowledgeDocument $document */
        $document = $this->workspaceQuery()->findOrFail($id);

        if ($document->lifecycle_status === DocumentLifecycleStatus::ACTIVE && $document->is_active) {
            return $document;
        }

        $document->increment('version');
        $document->update([
            'lifecycle_status' => DocumentLifecycleStatus::PENDING_INGESTION,
            'error_message'    => null,
        ]);

        if ($document->getIngestionPurpose() === IngestionPurpose::DATA_ANALYTICS) {
            $this->processAnalyticsRegistration($document);
        } else {
            $this->processKnowledgeBaseIngestion($document);
        }

        return $document;
    }

    /**
     * Soft delete a document and clean up derived analytics sources and semantic chunks.
     *
     * @return array{success: bool, cleanup_warning: string|null}
     */
    public function delete(KnowledgeDocument $document): array
    {
        $cleanupWarning = null;
        $sourceId = $document->source_id;

        if (! empty($sourceId) && ! empty($document->workspace_id)) {
            $cleanupResult = $this->analyticsClient->deleteSource($document->workspace_id, $sourceId);
            if (empty($cleanupResult['success'])) {
                $cleanupWarning = 'Derived analytics source cleanup failed: ' . ($cleanupResult['message'] ?? 'Unknown error');
                Log::warning('[KnowledgeDocumentService] Analytics source cleanup failed', [
                    'workspace_id' => $document->workspace_id,
                    'document_id'  => $document->id,
                    'source_id'    => $sourceId,
                    'error'        => $cleanupWarning,
                ]);
            }
        } else {
            Log::info('[KnowledgeDocumentService] Document has no established source_id provenance; skipping remote source deletion', [
                'document_id' => $document->id,
            ]);
        }

        if ($document->getIngestionPurpose() === IngestionPurpose::KNOWLEDGE_BASE) {
            try {
                $this->cleanupKnowledgeBaseChunks($document);
            } catch (\Throwable $e) {
                $cleanupWarning = 'Semantic index chunk cleanup failed: ' . $e->getMessage();
                Log::warning('[KnowledgeDocumentService] Knowledge base chunk cleanup failed', [
                    'workspace_id' => $document->workspace_id,
                    'document_id'  => $document->id,
                    'error'        => $cleanupWarning,
                ]);
            }
        }

        DB::transaction(function () use ($document, $cleanupWarning) {
            $document->increment('version');
            $document->active_content_hash = null;
            $document->is_active = false;
            $document->active_generation_id = null;

            if ($cleanupWarning !== null) {
                $document->error_message = $cleanupWarning;
                $metadata = $document->metadata ?? [];
                $metadata['cleanup_pending'] = true;
                $metadata['cleanup_error'] = $cleanupWarning;
                $metadata['cleanup_failed_at'] = now()->toIso8601String();
                $document->metadata = $metadata;
            }

            $document->save();
            StructuredRecord::where('document_id', $document->id)->delete();
            $document->delete();
        });

        return [
            'success'         => true,
            'cleanup_warning' => $cleanupWarning,
        ];
    }

    /**
     * Reconcile and retry remote source cleanup for a soft-deleted document.
     *
     * @return array{success: bool, message: string}
     */
    public function reconcileRemoteCleanup(KnowledgeDocument $document): array
    {
        $sourceId = $document->source_id;
        if (empty($sourceId) || empty($document->workspace_id)) {
            $metadata = $document->metadata ?? [];
            unset($metadata['cleanup_pending'], $metadata['cleanup_error'], $metadata['cleanup_failed_at']);
            $document->metadata = $metadata;
            $document->error_message = null;
            $document->save();

            return ['success' => true, 'message' => 'No remote source cleanup required.'];
        }

        $result = $this->analyticsClient->deleteSource($document->workspace_id, $sourceId);
        $metadata = $document->metadata ?? [];

        if (! empty($result['success'])) {
            unset($metadata['cleanup_pending'], $metadata['cleanup_error'], $metadata['cleanup_failed_at']);
            $document->metadata = $metadata;
            $document->error_message = null;
            $document->save();

            return ['success' => true, 'message' => 'Remote source cleaned up successfully.'];
        }

        $errorMsg = 'Remote source cleanup retry failed: ' . ($result['message'] ?? 'Unknown error');
        $metadata['cleanup_pending'] = true;
        $metadata['cleanup_error'] = $errorMsg;
        $document->metadata = $metadata;
        $document->error_message = $errorMsg;
        $document->save();

        return ['success' => false, 'message' => $errorMsg];
    }

    /**
     * Restore a soft-deleted document and re-sync its target engine.
     */
    public function restore(string $id): KnowledgeDocument
    {
        $document = DB::transaction(function () use ($id) {
            /** @var KnowledgeDocument $document */
            $document = $this->workspaceQuery()->onlyTrashed()->lockForUpdate()->findOrFail($id);

            $conflict = KnowledgeDocument::where('workspace_id', $document->workspace_id)
                ->where('active_content_hash', $document->content_hash)
                ->where('id', '!=', $document->id)
                ->exists();

            if ($conflict) {
                throw ValidationException::withMessages([
                    'document' => 'Cannot restore document because an active document with identical content already exists in this workspace.',
                ]);
            }

            try {
                $document->active_content_hash = $document->content_hash;
                $document->save();
                $document->restore();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages([
                    'document' => 'Cannot restore document because an active document with identical content already exists in this workspace.',
                ]);
            }

            return $document;
        });

        if ($document->getIngestionPurpose() === IngestionPurpose::DATA_ANALYTICS) {
            $this->processAnalyticsRegistration($document);
        } elseif ($document->getIngestionPurpose() === IngestionPurpose::KNOWLEDGE_BASE) {
            $document->increment('version');
            $this->processKnowledgeBaseIngestion($document);
        }

        return $document;
    }

    /**
     * Update the purpose of an existing document and synchronize analytical vs semantic engines.
     */
    public function updatePurpose(KnowledgeDocument $document, IngestionPurpose $newPurpose): KnowledgeDocument
    {
        if ($document->getIngestionPurpose() === $newPurpose) {
            return $document;
        }

        $document->increment('version');
        $document->purpose = $newPurpose;
        $meta = $document->metadata ?? [];
        $meta['ingestion_purpose'] = $newPurpose->value;
        $document->metadata = $meta;

        if ($newPurpose === IngestionPurpose::DATA_ANALYTICS) {
            $this->cleanupKnowledgeBaseChunks($document);
            $document->save();
            $this->processAnalyticsRegistration($document);
        } else {
            $this->analyticsRegistrar()->unregisterQuietly($document, $this->analyticsClient);
            $document->save();
            $this->processKnowledgeBaseIngestion($document);
        }

        return $document;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDocumentPreview(KnowledgeDocument $document, ?string $sheetName = null, int $maxRows = 100): array
    {
        return $this->previewAndTableService()->getDocumentPreview($document, $sheetName, $maxRows);
    }

    public function getDocumentFileStream(KnowledgeDocument $document): BinaryFileResponse
    {
        return $this->previewAndTableService()->getDocumentFileStream($document);
    }

    private function textExtractor(): DocumentTextExtractor
    {
        return $this->textExtractor ?? app(DocumentTextExtractor::class);
    }

    private function indexer(): KnowledgeBaseIndexerService
    {
        return $this->indexer ?? app(KnowledgeBaseIndexerService::class);
    }

    private function analyticsRegistrar(): SpreadsheetAnalyticsRegistrar
    {
        return $this->analyticsRegistrar ?? app(SpreadsheetAnalyticsRegistrar::class);
    }

    private function previewAndTableService(): DocumentPreviewAndTableService
    {
        return $this->previewAndTableService ?? app(DocumentPreviewAndTableService::class);
    }

    private function safeDeleteFile(string $relativePath): void
    {
        try {
            Storage::disk('local')->delete($relativePath);
        } catch (\Throwable $cleanupException) {
            Log::warning(
                'Failed to cleanup orphaned knowledge document file: ' . $relativePath,
                ['exception' => $cleanupException]
            );
        }
    }
}
