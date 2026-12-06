<?php

declare(strict_types=1);

namespace App\Services\Knowledge;

use App\Models\KnowledgeDocument;
use App\Services\Spreadsheet\Projections\FieldLevelProjectionService;
use App\Services\Spreadsheet\Security\ServerControlledContext;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Extracts readable text and structural metadata from uploaded documents and spreadsheets,
 * and splits text into natural sentence- and section-boundary-aware semantic chunks.
 */
final class DocumentTextExtractor
{
    private const ID_COLUMN_PATTERNS = ['id', 'product_id', 'item_id', 'sku', 'code', 'আইডি', 'কোড', 'পণ্য_আইডি', 'আইটেম_আইডি'];
    private const NAME_COLUMN_PATTERNS = ['name', 'product_name', 'item_name', 'title', 'পণ্যের_নাম', 'পণ্য', 'নাম', 'আইটেম', 'প্রোডাক্ট'];

    /**
     * Extract raw text from a knowledge document (structured projection, metadata raw_text, or file).
     */
    public function extractDocumentText(KnowledgeDocument $document): string
    {
        if ($document->structuredRecords()->exists()) {
            $publicRecords = $document->structuredRecords()->where('is_public', true)->get();
            if ($publicRecords->isEmpty()) {
                return '';
            }

            $context = ServerControlledContext::forCustomer((int) $document->workspace_id);
            $projected = app(FieldLevelProjectionService::class)->projectBatch($publicRecords, $context);
            $lines = [];
            foreach ($projected as $pr) {
                $str = $pr->toPromptString();
                if ($str !== '') {
                    $lines[] = $str;
                }
            }

            return implode("\n", $lines);
        }

        if (! empty($document->metadata['raw_text'])) {
            return (string) $document->metadata['raw_text'];
        }

        $filePath = $document->file_path;
        if (! $filePath || ! Storage::disk('local')->exists($filePath)) {
            throw new \RuntimeException('Document file is missing from private storage.');
        }

        $extension = strtolower(pathinfo($document->original_filename ?: $filePath, PATHINFO_EXTENSION));

        if (in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
            $realPath = Storage::disk('local')->path($filePath);
            $extracted = $this->extractSpreadsheetText($realPath, $extension);
            if (trim($extracted) !== '') {
                return $extracted;
            }
            if ($extension === 'csv') {
                $rawCsv = Storage::disk('local')->get($filePath);
                if ($rawCsv !== null && trim($rawCsv) !== '') {
                    return $rawCsv;
                }
            }
        }

        if (in_array($extension, ['txt', 'md', 'json', 'log'], true)) {
            return Storage::disk('local')->get($filePath) ?? '';
        }

        if (in_array($extension, ['pdf', 'doc', 'docx', 'ppt', 'pptx'], true)) {
            throw new \RuntimeException(
                "Unsupported file format for text extraction (.{$extension}). Text extraction requires plain text (.txt, .md), spreadsheets (.xlsx, .xls, .csv), or direct text entries."
            );
        }

        $raw = Storage::disk('local')->get($filePath);
        if ($raw !== null && mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }

        throw new \RuntimeException("Unable to extract text from document of type: .{$extension}");
    }

    /**
     * Extract structured, readable textual content from a spreadsheet (.xlsx, .xls, .csv).
     */
    public function extractSpreadsheetText(string $absolutePath, string $extension): string
    {
        if ($extension === 'csv') {
            return $this->extractCsvText($absolutePath);
        }

        try {
            $reader = IOFactory::createReaderForFile($absolutePath);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($absolutePath);

            [$allSheetsData, $entityLookup] = $this->collectWorkbookSheetsAndEntityLookup($spreadsheet);

            return $this->formatWorkbookSheetsText($allSheetsData, $entityLookup);
        } catch (\Throwable $e) {
            Log::warning('[KnowledgeDocumentService] PhpSpreadsheet text extraction fallback', [
                'path'  => $absolutePath,
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }

    /**
     * Extract structured, row-aware textual content from a CSV file.
     */
    public function extractCsvText(string $absolutePath): string
    {
        $handle = fopen($absolutePath, 'r');
        if (! $handle) {
            return '';
        }

        $headers = [];
        $lines = [];
        $rowNum = 0;

        while (($row = fgetcsv($handle)) !== false) {
            $rowNum++;
            $cleaned = array_filter(array_map('trim', array_map('strval', $row)));
            if (empty($cleaned)) {
                continue;
            }

            if (empty($headers)) {
                $headers = array_map('trim', array_map('strval', $row));
                $cleanHeaders = array_filter($headers, fn ($h) => $h !== '');
                if (! empty($cleanHeaders)) {
                    $lines[] = 'Columns: ' . implode(' | ', $cleanHeaders);
                }
                continue;
            }

            $rowParts = [];
            foreach ($row as $colIdx => $val) {
                $colHeader = $headers[$colIdx] ?? ('Col ' . ($colIdx + 1));
                $valStr = trim((string) $val);
                if ($valStr !== '') {
                    $rowParts[] = "{$colHeader}: {$valStr}";
                }
            }

            if (! empty($rowParts)) {
                $lines[] = "- Row {$rowNum}: " . implode(' | ', $rowParts);
            }
        }

        fclose($handle);

        return implode("\n", $lines);
    }

    /**
     * Extract structured ingestion metadata (sheet names, column headers, character counts, line counts, timestamps).
     *
     * @return array<string, mixed>
     */
    public function extractDocumentIngestionMetadata(KnowledgeDocument $document, string $extractedText): array
    {
        $meta = [
            'extracted_character_count' => mb_strlen($extractedText),
            'ingested_at'               => now()->toIso8601String(),
        ];

        $filePath = $document->file_path;
        $extension = strtolower(pathinfo($document->original_filename ?: ($filePath ?? ''), PATHINFO_EXTENSION));

        if (! in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
            $meta['line_count'] = substr_count($extractedText, "\n") + 1;
            return $meta;
        }

        if (! $filePath || ! Storage::disk('local')->exists($filePath)) {
            return $meta;
        }

        $absPath = Storage::disk('local')->path($filePath);

        if ($extension === 'csv') {
            return array_merge($meta, $this->extractCsvMetadata($absPath));
        }

        return array_merge($meta, $this->extractExcelMetadata($absPath));
    }

    /**
     * Deterministically split text into natural, sentence-boundary-aware chunks.
     *
     * @return array<int, string>
     */
    public function chunkText(string $text, int $chunkSize = 500, int $overlap = 80): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        if ($text === '') {
            return [];
        }

        $length = mb_strlen($text);
        if ($length <= $chunkSize) {
            return [$text];
        }

        $chunks = [];
        $start = 0;

        while ($start < $length) {
            $remaining = $length - $start;
            if ($remaining <= $chunkSize) {
                $tail = trim(mb_substr($text, $start));
                if ($tail !== '') {
                    $chunks[] = $tail;
                }
                break;
            }

            $candidate = mb_substr($text, $start, $chunkSize);
            $searchZoneStart = max(0, (int) ($chunkSize * 0.6));
            $searchSubstr = mb_substr($candidate, $searchZoneStart);

            $bestCut = null;
            if (preg_match_all('/(\n\n|\n|[।\?\!\.]\s*|\s+)/u', $searchSubstr, $matches, PREG_OFFSET_CAPTURE)) {
                $lastMatch = end($matches[0]);
                $delimOffset = $lastMatch[1] + mb_strlen($lastMatch[0]);
                $bestCut = $searchZoneStart + $delimOffset;
            }

            $actualChunkLength = ($bestCut !== null && $bestCut > 0) ? $bestCut : $chunkSize;
            $chunk = trim(mb_substr($text, $start, $actualChunkLength));

            if ($chunk !== '') {
                $chunks[] = $chunk;
            }

            $step = max(1, $actualChunkLength - $overlap);
            $start += $step;
        }

        return $chunks;
    }

    /**
     * Chunk document text with section-boundary and parent context awareness.
     *
     * @return array<int, string>
     */
    public function chunkDocumentText(string $text, string $documentTitle = '', int $chunkSize = 500, int $overlap = 80): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        if ($text === '') {
            return [];
        }

        if (mb_strlen($text) <= $chunkSize) {
            return [$text];
        }

        $sectionPattern = '/(?=(?:^|\n)(?:#{1,4}\s+|###\s+Worksheet:\s+|(?:Section|Part|Chapter|অধ্যায়|ধারা|পর্ব)\s+\d+[:\s]))/u';
        $rawSections = preg_split($sectionPattern, $text, -1, PREG_SPLIT_NO_EMPTY);

        if (! is_array($rawSections) || count($rawSections) <= 1) {
            return $this->chunkText($text, $chunkSize, $overlap);
        }

        $allChunks = [];
        foreach ($rawSections as $section) {
            $section = trim($section);
            if ($section === '') {
                continue;
            }

            $lines = explode("\n", $section, 2);
            $cleanHeading = trim((string) preg_replace('/^#{1,4}\s+/u', '', trim($lines[0])));
            $body = isset($lines[1]) ? trim($lines[1]) : '';

            $sectionBreadcrumb = $documentTitle !== ''
                ? "[Doc: {$documentTitle} | {$cleanHeading}]\n"
                : "[{$cleanHeading}]\n";

            if (mb_strlen($section) <= $chunkSize) {
                $allChunks[] = ($body !== '') ? $sectionBreadcrumb . $body : $section;
                continue;
            }

            $bodyToSplit = $body !== '' ? $body : $section;
            $availSize = max(200, $chunkSize - mb_strlen($sectionBreadcrumb));
            $subChunks = $this->chunkText($bodyToSplit, $availSize, $overlap);
            $subTotal = count($subChunks);
            foreach ($subChunks as $sIdx => $sChunk) {
                $part = $sIdx + 1;
                $subBreadcrumb = $documentTitle !== ''
                    ? "[Doc: {$documentTitle} | {$cleanHeading} (Part {$part}/{$subTotal})]\n"
                    : "[{$cleanHeading} (Part {$part}/{$subTotal})]\n";
                $allChunks[] = $subBreadcrumb . $sChunk;
            }
        }

        return ! empty($allChunks) ? $allChunks : $this->chunkText($text, $chunkSize, $overlap);
    }

    /**
     * @return array{0: array<string, array{headers: array<int, string>, dataStartIdx: int, rows: array<int, array<int, mixed>>}>, 1: array<string, array{name: string, sheet: string}>}
     */
    private function collectWorkbookSheetsAndEntityLookup(Spreadsheet $spreadsheet): array
    {
        $entityLookup = [];
        $allSheetsData = [];

        foreach ($spreadsheet->getSheetNames() as $sheetName) {
            $worksheet = $spreadsheet->getSheetByName($sheetName);
            if (! $worksheet) {
                continue;
            }

            $rows = $worksheet->toArray(null, true, false, false);
            if (empty($rows)) {
                continue;
            }

            $headers = [];
            $dataStartIdx = 0;
            foreach ($rows as $idx => $row) {
                if (! empty(array_filter(array_map('trim', array_map('strval', $row))))) {
                    $headers = array_map('trim', array_map('strval', $row));
                    $dataStartIdx = $idx + 1;
                    break;
                }
            }

            $allSheetsData[$sheetName] = [
                'headers'      => $headers,
                'dataStartIdx' => $dataStartIdx,
                'rows'         => $rows,
            ];

            $idColIdx = $this->findMatchingColumnIndex($headers, self::ID_COLUMN_PATTERNS);
            $nameColIdx = $this->findMatchingColumnIndex($headers, self::NAME_COLUMN_PATTERNS);

            if ($idColIdx !== null && $nameColIdx !== null && $idColIdx !== $nameColIdx) {
                for ($i = $dataStartIdx; $i < count($rows); $i++) {
                    $idVal = trim((string) ($rows[$i][$idColIdx] ?? ''));
                    $nameVal = trim((string) ($rows[$i][$nameColIdx] ?? ''));
                    if ($idVal !== '' && $nameVal !== '') {
                        $entityLookup[mb_strtolower($idVal)] = [
                            'name'  => $nameVal,
                            'sheet' => $sheetName,
                        ];
                    }
                }
            }
        }

        return [$allSheetsData, $entityLookup];
    }

    /**
     * @param array<string, array{headers: array<int, string>, dataStartIdx: int, rows: array<int, array<int, mixed>>}> $allSheetsData
     * @param array<string, array{name: string, sheet: string}> $entityLookup
     */
    private function formatWorkbookSheetsText(array $allSheetsData, array $entityLookup): string
    {
        $output = [];
        foreach ($allSheetsData as $sheetName => $sheetData) {
            $headers = $sheetData['headers'];
            $dataStartIdx = $sheetData['dataStartIdx'];
            $rows = $sheetData['rows'];

            $sheetLines = ["### Worksheet: {$sheetName}"];
            $cleanHeaders = array_filter($headers, fn ($h) => $h !== '');
            if (! empty($cleanHeaders)) {
                $sheetLines[] = 'Columns: ' . implode(' | ', $cleanHeaders);
            }

            $hasNameCol = $this->findMatchingColumnIndex($headers, self::NAME_COLUMN_PATTERNS) !== null;
            $fkColIdx = $this->findMatchingColumnIndex($headers, self::ID_COLUMN_PATTERNS);

            for ($i = $dataStartIdx; $i < count($rows); $i++) {
                $row = $rows[$i];
                if (empty(array_filter(array_map('trim', array_map('strval', $row))))) {
                    continue;
                }

                $rowParts = [];
                foreach ($row as $colIdx => $val) {
                    $colHeader = $headers[$colIdx] ?? ('Col ' . ($colIdx + 1));
                    $valStr = trim((string) $val);
                    if ($valStr === '') {
                        continue;
                    }
                    if ($fkColIdx === $colIdx && ! $hasNameCol && isset($entityLookup[mb_strtolower($valStr)])) {
                        $refName = $entityLookup[mb_strtolower($valStr)]['name'];
                        $rowParts[] = "{$colHeader}: {$valStr} (Ref Product: {$refName})";
                    } else {
                        $rowParts[] = "{$colHeader}: {$valStr}";
                    }
                }

                if (! empty($rowParts)) {
                    $sheetLines[] = '- Row ' . ($i + 1) . ': ' . implode(' | ', $rowParts);
                }
            }

            if (count($sheetLines) > 1) {
                $output[] = implode("\n", $sheetLines);
            }
        }

        return implode("\n\n", $output);
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, string> $patterns
     */
    private function findMatchingColumnIndex(array $headers, array $patterns): ?int
    {
        foreach ($headers as $colIdx => $h) {
            $hLower = mb_strtolower(trim((string) $h));
            foreach ($patterns as $pat) {
                if ($hLower === $pat || str_contains($hLower, $pat)) {
                    return $colIdx;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractExcelMetadata(string $absPath): array
    {
        $meta = [];
        try {
            $reader = IOFactory::createReaderForFile($absPath);
            $reader->setReadDataOnly(true);
            $sheetNames = $reader->listWorksheetNames($absPath);
            $meta['sheet_names'] = $sheetNames;
            $columnHeaders = [];
            $totalRows = 0;

            foreach ($sheetNames as $sName) {
                $reader->setLoadSheetsOnly([$sName]);
                $ss = $reader->load($absPath);
                $ws = $ss->getSheetByName($sName);
                if (! $ws) {
                    continue;
                }
                $highestRow = (int) $ws->getHighestRow();
                $highestCol = $ws->getHighestColumn();
                $totalRows += $highestRow;
                $firstRow = $ws->rangeToArray("A1:{$highestCol}1", null, true, true, false);
                if (! empty($firstRow[0])) {
                    $cleanH = array_values(array_filter(array_map('trim', array_map('strval', $firstRow[0])), fn ($h) => $h !== ''));
                    if (! empty($cleanH)) {
                        $columnHeaders[$sName] = $cleanH;
                    }
                }
                $ss->disconnectWorksheets();
                unset($ss);
            }

            $meta['column_headers'] = $columnHeaders;
            $meta['total_rows'] = $totalRows;
        } catch (\Throwable $e) {
            Log::debug('[KnowledgeDocumentService] Failed to extract spreadsheet metadata: ' . $e->getMessage());
        }

        return $meta;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractCsvMetadata(string $absPath): array
    {
        $meta = [];
        try {
            $handle = fopen($absPath, 'r');
            if (! $handle) {
                return $meta;
            }
            $meta['sheet_names'] = ['Sheet1'];
            $totalRows = 0;
            $firstRowHeaders = [];
            while (($row = fgetcsv($handle)) !== false) {
                $totalRows++;
                if (empty($firstRowHeaders)) {
                    $cleaned = array_filter(array_map('trim', array_map('strval', $row)));
                    if (! empty($cleaned)) {
                        $firstRowHeaders = array_values($cleaned);
                    }
                }
            }
            fclose($handle);
            $meta['column_headers'] = ['Sheet1' => $firstRowHeaders];
            $meta['total_rows'] = $totalRows;
        } catch (\Throwable $e) {
            Log::debug('[KnowledgeDocumentService] Failed to extract csv metadata: ' . $e->getMessage());
        }

        return $meta;
    }
}
