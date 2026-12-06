<?php

declare(strict_types=1);

namespace App\Services\Knowledge;

use App\Enums\DocumentLifecycleStatus;
use App\Enums\IngestionPurpose;
use App\Enums\Permissions\KnowledgeDocumentPermission;
use App\Enums\RoleEnum;
use App\Models\KnowledgeDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Yajra\DataTables\DataTables;

/**
 * Formats DataTables payloads, spreadsheet/text previews, and binary file streams for knowledge documents.
 */
final class DocumentPreviewAndTableService
{
    /**
     * Build server-side DataTables response for workspace-scoped documents.
     *
     * @param Builder<KnowledgeDocument> $baseQuery
     */
    public function getDataTables(Builder $baseQuery, ?Request $request = null): JsonResponse
    {
        $query = $baseQuery->with('workspace:id,name');

        $status = $request?->input('status');
        if ($status === 'trashed') {
            $query->onlyTrashed();
        } elseif ($status === 'active') {
            $query->where('lifecycle_status', DocumentLifecycleStatus::ACTIVE->value);
        } elseif ($status === 'pending') {
            $query->where('lifecycle_status', DocumentLifecycleStatus::PENDING_INGESTION->value);
        } elseif ($status === 'failed') {
            $query->where('lifecycle_status', DocumentLifecycleStatus::FAILED->value);
        } else {
            $query->withTrashed();
        }

        $purpose = $request?->input('purpose');
        $hasPurpose = KnowledgeDocument::hasPurposeColumn();

        if ($purpose === 'data_analytics' || $purpose === 'generic_analytics') {
            $query->where(function ($q) use ($hasPurpose) {
                if ($hasPurpose) {
                    $q->where('purpose', IngestionPurpose::DATA_ANALYTICS->value)
                        ->orWhere('original_filename', 'LIKE', '%.xlsx')
                        ->orWhere('original_filename', 'LIKE', '%.csv');
                } else {
                    $q->where('original_filename', 'LIKE', '%.xlsx')
                        ->orWhere('original_filename', 'LIKE', '%.csv');
                }
            });
        } elseif ($purpose === 'knowledge_base' || $purpose === 'semantic_knowledge') {
            $query->where(function ($q) use ($hasPurpose) {
                if ($hasPurpose) {
                    $q->where('purpose', IngestionPurpose::KNOWLEDGE_BASE->value)
                        ->orWhere(function ($sub) {
                            $sub->where('original_filename', 'NOT LIKE', '%.xlsx')
                                ->where('original_filename', 'NOT LIKE', '%.csv');
                        });
                } else {
                    $q->where('original_filename', 'NOT LIKE', '%.xlsx')
                        ->where('original_filename', 'NOT LIKE', '%.csv');
                }
            });
        }

        /** @var User|null $user */
        $user = Auth::user();
        if ($user && $user->hasRole(RoleEnum::SUPERADMIN->value) && $request?->filled('workspace_id')) {
            $query->where('workspace_id', (int) $request->input('workspace_id'));
        }

        return DataTables::of($query->latest())
            ->addIndexColumn()
            ->addColumn('title', fn (KnowledgeDocument $doc) => e($doc->title))
            ->addColumn('original_filename', fn (KnowledgeDocument $doc) => e($doc->original_filename))
            ->addColumn('purpose_badge', fn (KnowledgeDocument $doc) => $this->formatPurposeBadge($doc))
            ->addColumn('file_size', fn (KnowledgeDocument $doc) => $doc->formattedFileSize())
            ->addColumn('mime_type', fn (KnowledgeDocument $doc) => '<span class="app-badge app-badge-pill app-badge-secondary font-mono">' . e($doc->mime_type) . '</span>')
            ->addColumn('sheets_count', fn (KnowledgeDocument $doc) => $this->formatSheetsCountBadge($doc))
            ->addColumn('created_at', fn (KnowledgeDocument $doc) => $doc->created_at ? $doc->created_at->format('M d, Y H:i') : '-')
            ->addColumn('status_badge', fn (KnowledgeDocument $doc) => $this->formatStatusBadge($doc))
            ->addColumn('action-btn', fn (KnowledgeDocument $doc) => $this->formatActionPayload($doc))
            ->rawColumns(['mime_type', 'sheets_count', 'status_badge', 'purpose_badge'])
            ->make(true);
    }

    /**
     * Get preview data for a knowledge document (Excel, CSV, Text, Markdown, JSON, Log).
     *
     * @return array<string, mixed>
     */
    public function getDocumentPreview(KnowledgeDocument $document, ?string $sheetName = null, int $maxRows = 100): array
    {
        $filePath = $document->file_path;
        if (! $filePath || ! Storage::disk('local')->exists($filePath)) {
            return [
                'success'  => false,
                'type'     => 'missing',
                'message'  => 'The physical file is not available on local storage.',
                'filename' => $document->original_filename,
            ];
        }

        $absolutePath = Storage::disk('local')->path($filePath);
        $extension = strtolower(pathinfo($document->original_filename, PATHINFO_EXTENSION));

        if (in_array($extension, ['txt', 'md', 'json', 'log'], true)) {
            $content = Storage::disk('local')->get($filePath) ?? '';
            $isTruncated = strlen($content) > 51200;
            $previewText = $isTruncated ? substr($content, 0, 51200) . "\n\n... [Content truncated for preview. Download file to view completely] ..." : $content;

            return [
                'success'      => true,
                'type'         => 'text',
                'filename'     => $document->original_filename,
                'content'      => $previewText,
                'is_truncated' => $isTruncated,
                'metadata'     => $document->metadata ?? [],
                'stream_url'   => route('documents.preview', ['document' => $document->id, 'stream' => 1]),
            ];
        }

        if (in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
            try {
                $preview = $this->extractSpreadsheetPreview($absolutePath, $document->original_filename, $extension, $sheetName, $maxRows);

                if (! empty($preview['sheets']) && is_array($preview['sheets'])) {
                    $physicalCount = count($preview['sheets']);
                    if ((int) $document->sheets_count !== $physicalCount) {
                        $meta = $document->metadata ?? [];
                        $meta['sheets'] = $preview['sheets'];
                        $document->update([
                            'sheets_count' => $physicalCount,
                            'metadata'     => $meta,
                        ]);
                    }
                }

                $preview['metadata'] = $document->metadata ?? [];

                return $preview;
            } catch (\Throwable $e) {
                Log::warning('[KnowledgeDocumentService] Failed to parse spreadsheet for preview: ' . $e->getMessage(), [
                    'document_id' => $document->id,
                ]);

                return [
                    'success'    => false,
                    'type'       => 'error',
                    'message'    => 'Could not parse spreadsheet data: ' . $e->getMessage(),
                    'filename'   => $document->original_filename,
                    'stream_url' => route('documents.preview', ['document' => $document->id, 'stream' => 1]),
                ];
            }
        }

        return [
            'success'    => true,
            'type'       => 'unsupported',
            'filename'   => $document->original_filename,
            'extension'  => $extension,
            'message'    => 'Inline preview is not directly supported for .' . $extension . ' files. You can download the file below or query it in the simulator.',
            'stream_url' => route('documents.preview', ['document' => $document->id, 'stream' => 1]),
        ];
    }

    /**
     * Get binary response for streaming or downloading the raw file.
     */
    public function getDocumentFileStream(KnowledgeDocument $document): BinaryFileResponse
    {
        $filePath = $document->file_path;
        if (! $filePath || ! Storage::disk('local')->exists($filePath)) {
            abort(404, 'File not found on storage disk.');
        }

        $absolutePath = Storage::disk('local')->path($filePath);
        $extension = strtolower(pathinfo($document->original_filename, PATHINFO_EXTENSION));

        $mimeType = match ($extension) {
            'csv'        => 'text/csv; charset=UTF-8',
            'txt', 'log' => 'text/plain; charset=UTF-8',
            'json'       => 'application/json',
            'xlsx'       => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls'        => 'application/vnd.ms-excel',
            default      => $document->mime_type ?: 'application/octet-stream',
        };

        return response()->file($absolutePath, [
            'Content-Type'        => $mimeType,
            'Content-Disposition' => 'inline; filename="' . addslashes($document->original_filename) . '"',
        ]);
    }

    private function formatPurposeBadge(KnowledgeDocument $doc): string
    {
        return match ($doc->getIngestionPurpose()) {
            IngestionPurpose::DATA_ANALYTICS => '<span class="badge bg-primary text-white" style="font-size: 11px;"><i class="ri-bar-chart-2-line me-1"></i>Data & Analytics</span>',
            IngestionPurpose::KNOWLEDGE_BASE => '<span class="badge bg-secondary text-white" style="font-size: 11px;"><i class="ri-book-read-line me-1"></i>Knowledge Base</span>',
        };
    }

    private function formatSheetsCountBadge(KnowledgeDocument $doc): string
    {
        $count = (int) ($doc->sheets_count ?: 1);
        if ($count > 1) {
            $sheetNames = $doc->metadata['sheets'] ?? [];
            $titleAttr = ! empty($sheetNames) ? implode(', ', $sheetNames) : "{$count} sheets";
            return '<span class="app-badge app-badge-pill app-badge-primary font-mono" title="' . e($titleAttr) . '">'
                . '<i class="ri-stack-line"></i><span>' . $count . ' sheets</span></span>';
        }

        return '<span class="app-badge app-badge-pill app-badge-secondary font-mono">'
            . '<i class="ri-file-list-line"></i><span>1 sheet</span></span>';
    }

    private function formatStatusBadge(KnowledgeDocument $doc): string
    {
        if ($doc->trashed()) {
            return '<span class="badge bg-secondary"><i class="ri-delete-bin-line me-1"></i>Deleted</span>';
        }

        $status = $doc->lifecycle_status;
        $isReindexing = ! empty($doc->active_generation_id) && in_array($status, [
            DocumentLifecycleStatus::PENDING_INGESTION,
            DocumentLifecycleStatus::INDEXING,
        ], true);

        if ($isReindexing) {
            return '<div class="d-flex flex-column gap-1">' .
                '<span class="badge bg-success" style="font-size: 10px;"><i class="ri-checkbox-circle-line me-1"></i>Active Catalog Live</span>' .
                '<span class="badge bg-info text-white" style="font-size: 10px;"><i class="ri-refresh-line ri-spin me-1"></i>Re-indexing New Version</span>' .
                '</div>';
        }

        $badgeClass = $status?->badgeClass() ?? 'bg-secondary';
        $icon = $status?->icon() ?? 'ri-file-line';
        $label = $status?->label() ?? 'Unknown';

        if ($doc->hasFailed()) {
            return sprintf(
                '<span class="badge bg-danger" style="font-size: 11px;" title="%s"><i class="ri-close-circle-line me-1"></i>%s</span>',
                e($doc->error_message ?? 'Processing failed'),
                e($label)
            );
        }

        return sprintf(
            '<span class="badge %s" style="font-size: 11px;"><i class="%s me-1"></i>%s</span>',
            e($badgeClass),
            e($icon),
            e($label)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function formatActionPayload(KnowledgeDocument $doc): array
    {
        /** @var User|null $user */
        $user = Auth::user();
        $isSuperAdmin = $user && $user->hasRole(RoleEnum::SUPERADMIN->value);
        $canUpdate = $isSuperAdmin || ($user && $user->can(KnowledgeDocumentPermission::UPDATE->value));
        $canDelete = $isSuperAdmin || ($user && $user->can(KnowledgeDocumentPermission::DELETE->value));

        $status = $doc->lifecycle_status;
        $isReindexing = ! empty($doc->active_generation_id) && in_array($status, [
            DocumentLifecycleStatus::PENDING_INGESTION,
            DocumentLifecycleStatus::INDEXING,
        ], true);

        $extension = strtolower(pathinfo($doc->original_filename, PATHINFO_EXTENSION));
        $purpose = $doc->getIngestionPurpose();
        $isDataAnalytics = $purpose === IngestionPurpose::DATA_ANALYTICS;

        return [
            'id'                        => (string) $doc->id,
            'workspace_id'              => (int) $doc->workspace_id,
            'workspace_name'            => $doc->workspace?->name ?? "Workspace #{$doc->workspace_id}",
            'title'                     => $doc->title,
            'filename'                  => $doc->original_filename,
            'purpose'                   => $purpose->value,
            'purpose_label'             => $purpose->label(),
            'is_data_analytics'         => $isDataAnalytics,
            'is_generic_analytics'      => $isDataAnalytics,
            'is_product_catalog'        => false,
            'source_id'                 => $doc->source_id ?: (string) $doc->id,
            'file_size'                 => $doc->formattedFileSize(),
            'trashed'                   => $doc->trashed(),
            'lifecycle_status'          => $status?->value ?? 'unknown',
            'has_failed'                => $doc->hasFailed(),
            'is_active'                 => $status === DocumentLifecycleStatus::ACTIVE,
            'has_active_catalog'        => ! empty($doc->active_generation_id),
            'is_reindexing'             => $isReindexing,
            'is_indexing'               => $status === DocumentLifecycleStatus::INDEXING,
            'is_pending'                => $status === DocumentLifecycleStatus::PENDING_INGESTION,
            'requires_mapping'          => $status === DocumentLifecycleStatus::REQUIRES_MAPPING,
            'is_spreadsheet'            => in_array($extension, ['csv', 'xlsx', 'xls'], true),
            'can_update'                => $canUpdate,
            'can_delete'                => $canDelete,
            'error'                     => $doc->error_message,
            'status_label'              => $status?->label() ?? 'Unknown',
            'status_badge'              => $status?->badgeClass() ?? 'bg-secondary',
            'status_icon'               => $status?->icon() ?? 'ri-file-line',
            'sheets'                    => $doc->metadata['sheet_names'] ?? $doc->metadata['sheets'] ?? [],
            'sheets_count'              => (int) ($doc->sheets_count ?: 1),
            'total_rows'                => (int) ($doc->metadata['total_rows'] ?? $doc->chunk_count ?? 0),
            'staged_rows'               => (int) ($doc->metadata['checkpoint']['staged_rows_count'] ?? 0),
            'schema_summary'            => $doc->metadata['schema_summary'] ?? null,
            'tables'                    => $doc->metadata['tables'] ?? [],
            'column_headers'            => $doc->metadata['column_headers'] ?? null,
            'extracted_character_count' => (int) ($doc->metadata['extracted_character_count'] ?? 0),
            'ingested_at'               => $doc->metadata['ingested_at'] ?? null,
            'metadata'                  => $doc->metadata ?? [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractSpreadsheetPreview(string $absolutePath, string $filename, string $extension, ?string $sheetName = null, int $maxRows = 100): array
    {
        if ($extension === 'csv') {
            $rows = [];
            if (($handle = fopen($absolutePath, 'r')) !== false) {
                $rowCount = 0;
                while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== false && $rowCount < $maxRows + 1) {
                    $rows[] = array_map(fn ($val) => is_string($val) ? trim($val) : $val, $data);
                    $rowCount++;
                }
                fclose($handle);
            }

            $headers = ! empty($rows) ? array_shift($rows) : [];
            $rows = array_values(array_filter($rows, fn ($r) => ! empty(array_filter($r, fn ($c) => $c !== '' && $c !== null))));

            return [
                'success'           => true,
                'type'              => 'spreadsheet',
                'filename'          => $filename,
                'extension'         => $extension,
                'sheets'            => ['Default'],
                'active_sheet'      => 'Default',
                'headers'           => $headers,
                'rows'              => $rows,
                'loaded_rows_count' => count($rows),
                'total_rows'        => count($rows),
                'is_truncated'      => count($rows) >= $maxRows,
            ];
        }

        $reader = IOFactory::createReaderForFile($absolutePath);
        $reader->setReadDataOnly(true);

        $sheetNames = $reader->listWorksheetNames($absolutePath);
        if (empty($sheetNames)) {
            $sheetNames = ['Sheet1'];
        }

        $targetSheet = ($sheetName !== null && in_array($sheetName, $sheetNames, true)) ? $sheetName : $sheetNames[0];
        $reader->setLoadSheetsOnly([$targetSheet]);
        $spreadsheet = $reader->load($absolutePath);
        $worksheet = $spreadsheet->getSheetByName($targetSheet) ?? $spreadsheet->getActiveSheet();

        $highestRow = min((int) $worksheet->getHighestRow(), $maxRows + 1);
        $highestColumn = $worksheet->getHighestColumn();
        $sheetData = $worksheet->rangeToArray("A1:{$highestColumn}{$highestRow}", null, true, true, false);

        $headers = [];
        $rows = [];

        if (! empty($sheetData)) {
            $rawHeader = array_shift($sheetData);
            foreach ($rawHeader as $idx => $headerVal) {
                $colName = trim((string) $headerVal);
                $headers[] = $colName !== '' ? $colName : 'Column ' . ($idx + 1);
            }

            foreach ($sheetData as $row) {
                $hasData = false;
                $formattedRow = [];
                foreach ($row as $cell) {
                    $cellStr = is_scalar($cell) ? (string) $cell : '';
                    if (trim($cellStr) !== '') {
                        $hasData = true;
                    }
                    $formattedRow[] = $cellStr;
                }
                if ($hasData) {
                    $rows[] = $formattedRow;
                }
            }
        }

        $totalEstimatedRows = (int) $worksheet->getHighestRow();

        return [
            'success'           => true,
            'type'              => 'spreadsheet',
            'filename'          => $filename,
            'extension'         => $extension,
            'sheets'            => $sheetNames,
            'active_sheet'      => $targetSheet,
            'headers'           => $headers,
            'rows'              => $rows,
            'loaded_rows_count' => count($rows),
            'total_rows'        => max(0, $totalEstimatedRows - 1),
            'is_truncated'      => $totalEstimatedRows > $maxRows,
        ];
    }
}
