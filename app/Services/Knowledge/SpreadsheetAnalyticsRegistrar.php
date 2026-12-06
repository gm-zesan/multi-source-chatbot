<?php

declare(strict_types=1);

namespace App\Services\Knowledge;

use App\Enums\DocumentLifecycleStatus;
use App\Enums\IngestionPurpose;
use App\Jobs\ProcessSpreadsheetImportJob;
use App\Models\KnowledgeDocument;
use App\Services\Analytics\AnalyticsClient;
use App\Services\Spreadsheet\SpreadsheetIngestionService;
use App\Services\Spreadsheet\SpreadsheetInspectorService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Coordinates spreadsheet inspection, schema disambiguation, Python analytics source registration,
 * and structured import dispatch for Data & Analytics documents.
 */
final class SpreadsheetAnalyticsRegistrar
{
    public function register(KnowledgeDocument $document, AnalyticsClient $analyticsClient): void
    {
        $realStoredPath = Storage::disk('local')->path($document->file_path);
        if (! file_exists($realStoredPath)) {
            $document->update([
                'lifecycle_status' => DocumentLifecycleStatus::FAILED,
                'is_active'        => false,
                'error_message'    => 'Stored document file not found on disk.',
            ]);
            return;
        }

        $extension = strtolower(pathinfo($document->original_filename, PATHINFO_EXTENSION));
        $inspection = app(SpreadsheetInspectorService::class)->inspectWorkbook($realStoredPath, $document->original_filename);

        if (empty($inspection['success'])) {
            $document->update([
                'lifecycle_status' => DocumentLifecycleStatus::FAILED,
                'is_active'        => false,
                'error_message'    => $inspection['error'] ?? 'Spreadsheet validation failed.',
            ]);
            return;
        }

        $detectedSchema = $inspection['inspection'] ?? [];
        $sheets = $inspection['sheets'] ?? ['Default'];
        $sheetsCount = count($sheets);
        $totalRows = (int) ($inspection['total_rows'] ?? 0);
        $isAmbiguous = (bool) ($detectedSchema['is_ambiguous'] ?? false);

        foreach ($detectedSchema['columns'] ?? [] as $col) {
            if (! empty($col['is_ambiguous']) || (float) ($col['confidence'] ?? 0.0) < 0.65) {
                $isAmbiguous = true;
                break;
            }
        }

        $analyticsResponse = [];
        try {
            $analyticsResponse = $analyticsClient->uploadSpreadsheet(
                filePath: $realStoredPath,
                filename: $document->original_filename,
                workspaceId: $document->workspace_id,
                conversationId: null,
                format: $extension,
                sourceId: $document->source_id ?: $document->id,
            );
        } catch (\Throwable $e) {
            Log::warning('[KnowledgeDocumentService] Python analytics registration exception: ' . $e->getMessage());
        }

        if (! empty($analyticsResponse) && empty($analyticsResponse['success'])) {
            $message = (string) ($analyticsResponse['message'] ?? '');
            $isDownstreamUnavailable = str_contains($message, 'Failed to connect')
                || str_contains($message, 'Connection refused')
                || str_contains($message, 'HTTP error uploading data source: 400')
                || str_contains($message, 'HTTP error uploading data source: 5');

            if (! $isDownstreamUnavailable) {
                $document->update([
                    'lifecycle_status' => DocumentLifecycleStatus::FAILED,
                    'is_active'        => false,
                    'error_message'    => $analyticsResponse['message'] ?? 'Failed to register spreadsheet with analytics service.',
                ]);
                return;
            }
        }

        if (! empty($analyticsResponse['total_rows'])) {
            $totalRows = (int) $analyticsResponse['total_rows'];
        }

        $sourceId = (string) ($analyticsResponse['source_id'] ?? $analyticsResponse['file_id'] ?? $document->source_id ?? $document->id);
        $existingMetadata = is_array($document->metadata) ? $document->metadata : [];

        $newMetadata = array_merge($existingMetadata, [
            'source_id'          => $sourceId,
            'sheets'             => $sheets,
            'sheets_count'       => max(1, $sheetsCount),
            'total_rows'         => $totalRows,
            'inspection'         => $detectedSchema,
            'searchable_catalog' => $analyticsResponse['metadata_catalog'] ?? null,
            'schema_summary'     => $analyticsResponse['schema_summary'] ?? null,
            'failed_sheets'      => $analyticsResponse['failed_sheets'] ?? [],
            'ingestion_purpose'  => $existingMetadata['ingestion_purpose'] ?? IngestionPurpose::DATA_ANALYTICS->value,
        ]);

        $ingestionService = app(SpreadsheetIngestionService::class);
        $activeSheet = $inspection['active_sheet'] ?? $sheets[0];
        $headerRowIndex = $detectedSchema['header_row_index'] ?? 0;

        if ($isAmbiguous) {
            $document->update([
                'source_id'        => $sourceId,
                'sheets_count'     => max(1, $sheetsCount),
                'chunk_count'      => $totalRows,
                'lifecycle_status' => DocumentLifecycleStatus::REQUIRES_MAPPING,
                'is_active'        => false,
                'error_message'    => null,
                'metadata'         => $newMetadata,
            ]);

            $ingestionService->createImportJob(
                document: $document,
                sheetName: $activeSheet,
                headerRowIndex: $headerRowIndex,
                mappingConfig: null,
                conflictMode: 'skip',
                userId: Auth::id()
            );
            return;
        }

        $autoMapping = [];
        foreach ($detectedSchema['columns'] ?? [] as $col) {
            $autoMapping[$col['name']] = $col['suggested_category'] ?? $col['canonical_category'] ?? 'General';
        }

        $document->update([
            'source_id'        => $sourceId,
            'sheets_count'     => max(1, $sheetsCount),
            'chunk_count'      => $totalRows,
            'lifecycle_status' => DocumentLifecycleStatus::ACTIVE,
            'is_active'        => true,
            'error_message'    => null,
            'metadata'         => $newMetadata,
        ]);

        $job = $ingestionService->createImportJob(
            document: $document,
            sheetName: $activeSheet,
            headerRowIndex: $headerRowIndex,
            mappingConfig: $autoMapping,
            conflictMode: 'skip',
            userId: Auth::id()
        );

        ProcessSpreadsheetImportJob::dispatch($job, $job->generation_id);
    }

    /**
     * Attempt to unregister an existing analytics source safely.
     */
    public function unregisterQuietly(KnowledgeDocument $document, AnalyticsClient $analyticsClient): void
    {
        if (! $document->source_id) {
            return;
        }

        try {
            $analyticsClient->deleteSource((int) $document->workspace_id, (string) $document->source_id);
        } catch (\Throwable $e) {
            Log::warning('[KnowledgeDocumentService] Failed to unregister analytics source: ' . $e->getMessage());
        }
    }
}
