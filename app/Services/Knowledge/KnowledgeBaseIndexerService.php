<?php

declare(strict_types=1);

namespace App\Services\Knowledge;

use App\Enums\DocumentLifecycleStatus;
use App\Models\KnowledgeDocument;
use App\Services\Retrieval\RetrievalClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Manages concurrency-locked, generation-fenced semantic ingestion and Typesense chunk cleanup
 * for knowledge base documents.
 */
final class KnowledgeBaseIndexerService
{
    public function __construct(
        private readonly ?RetrievalClient $retrievalClient = null,
        private readonly ?DocumentTextExtractor $textExtractor = null,
    ) {}

    public function retrievalClient(): RetrievalClient
    {
        return $this->retrievalClient ?? app(RetrievalClient::class);
    }

    /**
     * Ingest, chunk, and index a knowledge base document into the semantic retrieval engine.
     */
    public function ingest(KnowledgeDocument $document, ?RetrievalClient $overrideClient = null): void
    {
        $client = $overrideClient ?? $this->retrievalClient();
        $extractor = $this->textExtractor ?? app(DocumentTextExtractor::class);

        $lock = null;
        try {
            $lock = Cache::lock("knowledge_doc_indexing:{$document->id}", 60);
            $acquired = $lock->get();
        } catch (\Throwable) {
            $acquired = true;
            $lock = null;
        }

        if (! $acquired) {
            Log::info("[KnowledgeDocumentService] Concurrency lock could not be acquired for document {$document->id}; an indexing operation is already in progress.");
            return;
        }

        $expectedVersion = (int) ($document->fresh()?->version ?? $document->version ?? 1);
        $wasActive = ($document->lifecycle_status === DocumentLifecycleStatus::ACTIVE && $document->is_active);
        $previousGenerationId = $document->active_generation_id;
        $previousChunkCount = (int) ($document->chunk_count ?? 0);

        $syncedChunkIds = [];
        $generationId = null;
        $chunks = null;

        try {
            if (! $this->cleanupAbandonedPendingGeneration($document, $client)) {
                throw new \RuntimeException('Failed to confirm cleanup of previous abandoned generation from retrieval engine. Ingestion aborted to prevent orphaned chunks.');
            }

            $text = $extractor->extractDocumentText($document);
            $trimmed = trim($text);
            if ($trimmed === '') {
                throw new \RuntimeException('Document content is empty or contains no extractable text.');
            }

            $ingestionMetadata = $extractor->extractDocumentIngestionMetadata($document, $trimmed);
            $chunks = $extractor->chunkDocumentText($trimmed, (string) $document->title);
            if (empty($chunks)) {
                throw new \RuntimeException('Failed to generate chunks from document text.');
            }

            $generationId = (string) Str::uuid();
            $this->persistPendingGeneration($document, $generationId, count($chunks), $wasActive);

            $indexedCount = 0;
            foreach ($chunks as $idx => $chunk) {
                $chunkId = "doc_{$document->id}_{$generationId}_{$idx}";
                $synced = $client->syncDocumentChunk(
                    id: $chunkId,
                    workspaceId: (int) $document->workspace_id,
                    title: $document->title,
                    content: $chunk,
                    documentType: 'knowledge_document',
                    sourceId: $document->source_id ?? $document->id
                );

                if (! $synced) {
                    throw new \RuntimeException("Failed to sync chunk {$idx} to retrieval engine.");
                }

                $syncedChunkIds[] = $chunkId;
                $indexedCount++;
            }

            $newVersion = $expectedVersion + 1;
            $affected = KnowledgeDocument::where('id', $document->id)
                ->where('workspace_id', $document->workspace_id)
                ->where('version', $expectedVersion)
                ->whereNull('deleted_at')
                ->update([
                    'version'              => $newVersion,
                    'lifecycle_status'     => DocumentLifecycleStatus::ACTIVE,
                    'is_active'            => true,
                    'chunk_count'          => $indexedCount,
                    'active_generation_id' => $generationId,
                    'error_message'        => null,
                ]);

            if ($affected === 0) {
                $this->cleanupGenerationChunks($document, $generationId, count($syncedChunkIds), $client);
                throw new \RuntimeException("Indexing aborted: document version was superseded by a concurrent operation or deleted (expected version {$expectedVersion}).");
            }

            $this->cleanupSupersededGenerations($document, $previousGenerationId, $generationId, $previousChunkCount, $client);
            $this->finalizePublishedMetadata($document, $ingestionMetadata);

            Log::info('[KnowledgeDocumentService] Successfully indexed knowledge document generation', [
                'document_id'   => $document->id,
                'workspace_id'  => $document->workspace_id,
                'generation_id' => $generationId,
                'chunk_count'   => $indexedCount,
                'version'       => $newVersion,
            ]);
        } catch (\Throwable $e) {
            Log::error('[KnowledgeDocumentService] Failed to index knowledge base document', [
                'document_id' => $document->id,
                'error'       => $e->getMessage(),
            ]);

            $this->handleIngestionFailure(
                $document,
                $client,
                $e,
                $syncedChunkIds,
                $expectedVersion,
                $wasActive,
                $generationId,
                is_array($chunks) ? count($chunks) : null
            );
        } finally {
            if ($lock) {
                try {
                    $lock->release();
                } catch (\Throwable) {
                }
            }
        }
    }

    /**
     * Clean up an abandoned pending generation from a previous crashed or interrupted attempt.
     */
    public function cleanupAbandonedPendingGeneration(KnowledgeDocument $document, ?RetrievalClient $overrideClient = null): bool
    {
        $client = $overrideClient ?? $this->retrievalClient();
        $meta = $document->metadata ?? [];
        $abandonedGenId = $meta['pending_generation_id'] ?? null;
        $abandonedCount = (int) ($meta['pending_chunk_count'] ?? 0);

        if (! empty($abandonedGenId)) {
            if ($abandonedGenId !== $document->active_generation_id) {
                $count = max($abandonedCount, (int) ($document->chunk_count ?? 0), 10);
                if (! $this->cleanupGenerationChunks($document, $abandonedGenId, $count, $client)) {
                    return false;
                }
            }
            unset($meta['pending_generation_id'], $meta['pending_chunk_count']);
            $document->metadata = $meta;
            $document->saveQuietly();
        }

        if (! empty($meta['partial_chunks']) && is_array($meta['partial_chunks'])) {
            $uncleaned = [];
            foreach ($meta['partial_chunks'] as $chunkId) {
                if (! is_string($chunkId) || ! str_starts_with($chunkId, "doc_{$document->id}_")) {
                    continue;
                }
                if (! empty($document->active_generation_id) && str_contains($chunkId, "_{$document->active_generation_id}_")) {
                    continue;
                }
                if (! $this->tryDeleteChunk($client, $chunkId, (int) $document->workspace_id)) {
                    $uncleaned[] = $chunkId;
                }
            }

            if (! empty($uncleaned)) {
                $meta['partial_chunks'] = $uncleaned;
                $document->metadata = $meta;
                $document->saveQuietly();
                return false;
            }

            unset($meta['partial_chunks']);
            $document->metadata = $meta;
            $document->saveQuietly();
        }

        return true;
    }

    /**
     * Delete chunks for a specific document generation.
     */
    public function cleanupGenerationChunks(KnowledgeDocument $document, string $generationId, int $count, ?RetrievalClient $overrideClient = null): bool
    {
        if ($count <= 0) {
            $count = max((int) ($document->chunk_count ?? 0), 10);
        }

        $client = $overrideClient ?? $this->retrievalClient();
        $allSuccess = true;

        for ($i = 0; $i < $count; $i++) {
            $chunkId = "doc_{$document->id}_{$generationId}_{$i}";
            if (! $this->tryDeleteChunk($client, $chunkId, (int) $document->workspace_id)) {
                $allSuccess = false;
            }
        }

        return $allSuccess;
    }

    /**
     * Delete legacy non-generation-tagged chunks (doc_{id}_{i}).
     */
    public function cleanupLegacyChunks(KnowledgeDocument $document, int $count, ?RetrievalClient $overrideClient = null): bool
    {
        if ($count <= 0) {
            return true;
        }

        $client = $overrideClient ?? $this->retrievalClient();
        $allSuccess = true;

        for ($i = 0; $i < $count; $i++) {
            $chunkId = "doc_{$document->id}_{$i}";
            if (! $this->tryDeleteChunk($client, $chunkId, (int) $document->workspace_id)) {
                $allSuccess = false;
            }
        }

        return $allSuccess;
    }

    /**
     * Cleanup all indexed chunks for a knowledge base document in Typesense.
     *
     * @throws \RuntimeException If cleanup of any chunk cannot be confirmed by the retrieval service
     */
    public function cleanupKnowledgeBaseChunks(KnowledgeDocument $document, ?int $expectedChunkCount = null, ?RetrievalClient $overrideClient = null): void
    {
        $existingCount = (int) ($document->chunk_count ?? 0);
        $metadata = $document->metadata ?? [];
        $lastAttempted = (int) ($metadata['last_attempted_chunk_count'] ?? 0);
        $maxCount = max($existingCount, $lastAttempted, (int) ($expectedChunkCount ?? 0));

        $chunkIds = [];
        for ($i = 0; $i < $maxCount; $i++) {
            $chunkIds[] = "doc_{$document->id}_{$i}";
        }

        if (! empty($document->active_generation_id)) {
            for ($i = 0; $i < $maxCount; $i++) {
                $chunkIds[] = "doc_{$document->id}_{$document->active_generation_id}_{$i}";
            }
        }

        if (! empty($metadata['pending_generation_id'])) {
            $pendingCount = max((int) ($metadata['pending_chunk_count'] ?? 0), $maxCount);
            for ($i = 0; $i < $pendingCount; $i++) {
                $chunkIds[] = "doc_{$document->id}_{$metadata['pending_generation_id']}_{$i}";
            }
        }

        if (! empty($metadata['partial_chunks']) && is_array($metadata['partial_chunks'])) {
            foreach ($metadata['partial_chunks'] as $pid) {
                if (is_string($pid) && str_starts_with($pid, "doc_{$document->id}_")) {
                    $chunkIds[] = $pid;
                }
            }
        }

        $chunkIds = array_values(array_unique($chunkIds));
        if (empty($chunkIds)) {
            return;
        }

        $client = $overrideClient ?? $this->retrievalClient();
        $uncleaned = [];
        foreach ($chunkIds as $chunkId) {
            if (! $this->tryDeleteChunk($client, $chunkId, (int) $document->workspace_id)) {
                $uncleaned[] = $chunkId;
            }
        }

        if (! empty($uncleaned)) {
            $metadata['partial_chunks'] = array_values(array_unique(array_merge(
                $metadata['partial_chunks'] ?? [],
                $uncleaned
            )));
            $document->metadata = $metadata;
            $document->saveQuietly();

            throw new \RuntimeException(sprintf(
                'Failed to confirm cleanup of %d chunk(s) from retrieval engine: %s',
                count($uncleaned),
                implode(', ', array_slice($uncleaned, 0, 3))
            ));
        }

        if (isset($metadata['partial_chunks']) || isset($metadata['last_attempted_chunk_count']) || isset($metadata['pending_generation_id'])) {
            unset($metadata['partial_chunks'], $metadata['last_attempted_chunk_count'], $metadata['pending_generation_id'], $metadata['pending_chunk_count']);
            $document->metadata = $metadata;
            $document->saveQuietly();
        }
    }

    private function persistPendingGeneration(KnowledgeDocument $document, string $generationId, int $chunkCount, bool $wasActive): void
    {
        $meta = $document->fresh()?->metadata ?? $document->metadata ?? [];
        $meta['pending_generation_id'] = $generationId;
        $meta['pending_chunk_count'] = $chunkCount;

        $updatePayload = ['metadata' => $meta];
        if (! $wasActive) {
            $updatePayload['lifecycle_status'] = DocumentLifecycleStatus::INDEXING;
            $updatePayload['is_active'] = false;
            $updatePayload['error_message'] = null;
        }

        $document->update($updatePayload);
    }

    private function cleanupSupersededGenerations(
        KnowledgeDocument $document,
        ?string $previousGenerationId,
        string $generationId,
        int $previousChunkCount,
        RetrievalClient $client
    ): void {
        try {
            if ($previousGenerationId && $previousGenerationId !== $generationId) {
                $cleanedOld = $this->cleanupGenerationChunks($document, $previousGenerationId, $previousChunkCount, $client);
                if (! $cleanedOld) {
                    Log::warning("[KnowledgeDocumentService] Failed to clean up superseded generation {$previousGenerationId} after publication", [
                        'document_id'  => $document->id,
                        'workspace_id' => $document->workspace_id,
                    ]);
                }
            }
            $this->cleanupLegacyChunks($document, $previousChunkCount, $client);
        } catch (\Throwable $cleanupEx) {
            Log::warning('[KnowledgeDocumentService] Obsolete generation cleanup encountered an error: ' . $cleanupEx->getMessage(), [
                'document_id'  => $document->id,
                'workspace_id' => $document->workspace_id,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $ingestionMetadata
     */
    private function finalizePublishedMetadata(KnowledgeDocument $document, array $ingestionMetadata): void
    {
        $meta = $document->fresh()?->metadata ?? $document->metadata ?? [];
        unset($meta['pending_generation_id'], $meta['pending_chunk_count']);
        $meta = array_merge($meta, $ingestionMetadata);
        $document->metadata = $meta;
        if (! empty($ingestionMetadata['sheet_names'])) {
            $document->sheets_count = count($ingestionMetadata['sheet_names']);
        }
        $document->saveQuietly();
        $document->refresh();
    }

    /**
     * @param array<int, string> $syncedChunkIds
     */
    private function handleIngestionFailure(
        KnowledgeDocument $document,
        RetrievalClient $client,
        \Throwable $e,
        array $syncedChunkIds,
        int $expectedVersion,
        bool $wasActive,
        ?string $generationId,
        ?int $attemptedChunkCount
    ): void {
        $uncleanedRollbacks = [];
        foreach ($syncedChunkIds as $rollbackId) {
            if (! $this->tryDeleteChunk($client, $rollbackId, (int) $document->workspace_id)) {
                $uncleanedRollbacks[] = $rollbackId;
            }
        }

        $freshDoc = KnowledgeDocument::find($document->id);
        if ($freshDoc && ($freshDoc->version > $expectedVersion || $freshDoc->trashed())) {
            Log::warning("[KnowledgeDocumentService] Stale indexing worker discarded for document {$document->id} (worker v{$expectedVersion} <= current v{$freshDoc->version})");
            return;
        }

        $meta = $document->fresh()?->metadata ?? $document->metadata ?? [];
        if (! empty($uncleanedRollbacks)) {
            $meta['partial_chunks'] = array_values(array_unique(array_merge(
                $meta['partial_chunks'] ?? [],
                $uncleanedRollbacks
            )));
        }
        if ($attemptedChunkCount !== null) {
            $meta['last_attempted_chunk_count'] = $attemptedChunkCount;
        }

        if ($generationId !== null && empty($uncleanedRollbacks)) {
            unset($meta['pending_generation_id'], $meta['pending_chunk_count']);
        }

        if ($wasActive) {
            $meta['last_reindex_error'] = $e->getMessage();
            $document->update(['metadata' => $meta]);
            return;
        }

        $document->update([
            'lifecycle_status' => DocumentLifecycleStatus::FAILED,
            'is_active'        => false,
            'error_message'    => $e->getMessage(),
            'metadata'         => $meta,
        ]);
    }

    private function tryDeleteChunk(RetrievalClient $client, string $chunkId, int $workspaceId): bool
    {
        try {
            return $client->deleteFaq($chunkId, $workspaceId);
        } catch (\Throwable) {
            return false;
        }
    }
}
