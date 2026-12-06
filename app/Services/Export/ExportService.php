<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\Conversation;
use App\Models\Message;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

class ExportService
{
    /**
     * Export structured tabular data to CSV, XLSX, or PDF.
     *
     * @param array{headers: array<string>, rows: array<array<mixed>>, summary?: array<string, mixed>, title?: string} $data
     * @param string $format 'csv' | 'xlsx' | 'pdf'
     * @param string $filename
     * @param \App\Services\Spreadsheet\Security\ServerControlledContext|null $context
     * @return Response|StreamedResponse
     */
    public function exportData(
        array $data,
        string $format = 'csv',
        string $filename = 'analytics-export',
        ?\App\Services\Spreadsheet\Security\ServerControlledContext $context = null,
    ): Response|StreamedResponse {
        $headers = $data['headers'] ?? [];
        $rows = $data['rows'] ?? [];
        $title = $data['title'] ?? 'Business Analytics Report';
        $summary = $data['summary'] ?? [];

        // If context provided, enforce field-level export boundaries
        if ($context !== null && ! $context->isOwner()) {
            $policy = new \App\Services\Spreadsheet\Security\DataProjectionPolicy();
            $filteredIndices = [];
            $filteredHeaders = [];

            foreach ($headers as $idx => $h) {
                $role = str_replace([' ', '-'], '_', strtolower(trim((string) $h)));
                $sens = \App\Services\Spreadsheet\Security\SpreadsheetDataClassification::classifyRole($role);
                if ($policy->canProjectField((string) $idx, $role, $sens, $context, (string) $h)) {
                    $filteredIndices[] = $idx;
                    $filteredHeaders[] = $h;
                }
            }

            if (count($filteredHeaders) < count($headers)) {
                $headers = $filteredHeaders;
                $filteredRows = [];
                foreach ($rows as $row) {
                    $newRow = [];
                    foreach ($filteredIndices as $fIdx) {
                        $newRow[] = $row[$fIdx] ?? '';
                    }
                    $filteredRows[] = $newRow;
                }
                $rows = $filteredRows;
            }
        }

        return match (strtolower($format)) {
            'xlsx', 'excel' => $this->generateXlsx($headers, $rows, $title, $summary, $filename),
            'pdf'           => $this->generatePdf($headers, $rows, $title, $summary, $filename),
            default         => $this->generateCsv($headers, $rows, $filename),
        };
    }

    /**
     * Export structured records via FieldLevelProjectionService.
     *
     * @param iterable<\App\Models\StructuredRecord> $records
     */
    public function exportStructuredRecords(
        iterable $records,
        \App\Services\Spreadsheet\Security\ServerControlledContext $context,
        string $format = 'csv',
        string $filename = 'records-export',
        string $title = 'Structured Records Export'
    ): Response|StreamedResponse {
        $projectionService = app(\App\Services\Spreadsheet\Projections\FieldLevelProjectionService::class);
        $projectedRecords = $projectionService->projectBatch($records, $context);

        if ($projectedRecords->isEmpty()) {
            return $this->exportData([
                'headers' => ['Status'],
                'rows'    => [['No authorized records available for export']],
                'title'   => $title,
            ], $format, $filename);
        }

        $headers = [];
        foreach ($projectedRecords as $pr) {
            foreach (array_keys($pr->fields) as $role) {
                if (! in_array($role, $headers, true)) {
                    $headers[] = $role;
                }
            }
        }

        $formattedHeaders = array_map(fn ($h) => ucwords(str_replace('_', ' ', $h)), $headers);
        $rows = [];

        foreach ($projectedRecords as $pr) {
            $row = [];
            foreach ($headers as $role) {
                $val = $pr->get($role, '');
                $row[] = is_array($val) ? json_encode($val, JSON_UNESCAPED_UNICODE) : (string) $val;
            }
            $rows[] = $row;
        }

        return $this->exportData([
            'headers' => $formattedHeaders,
            'rows'    => $rows,
            'title'   => $title,
        ], $format, $filename, $context);
    }

    /**
     * Export conversation transcript to CSV, XLSX, or PDF.
     */
    public function exportConversation(Conversation $conversation, string $format = 'pdf'): Response|StreamedResponse
    {
        $messages = $conversation->messages()->orderBy('created_at', 'asc')->orderBy('id', 'asc')->get();
        $title = 'Conversation Transcript - ' . ($conversation->customer_name ?? 'Customer #' . $conversation->id);
        $filename = 'conversation-' . $conversation->id . '-' . date('Ymd-His');

        $headers = ['Time', 'Sender', 'Type', 'Route', 'Message'];
        $rows = [];
        $tz = config('app.timezone', 'Asia/Dhaka');

        foreach ($messages as $msg) {
            $sender = $msg->exportSenderLabel($conversation->customer_name);
            $route = $msg->exportRouteLabel();

            $rows[] = [
                $msg->created_at?->copy()->timezone($tz)->format('Y-m-d H:i:s') ?? '',
                $sender,
                strtoupper((string) $msg->type),
                $route,
                $msg->body ?? '',
            ];
        }

        $summary = [
            'Conversation ID' => $conversation->id,
            'Customer'        => $conversation->customer_name ?? 'N/A',
            'Channel'         => $conversation->channelAccount?->channel?->name ?? 'Web Chat',
            'Total Messages'  => $messages->count(),
            'Exported At'     => now($tz)->format('Y-m-d H:i:s'),
        ];

        return match (strtolower($format)) {
            'xlsx', 'excel' => $this->generateXlsx($headers, $rows, $title, $summary, $filename),
            'csv'           => $this->generateCsv($headers, $rows, $filename),
            default         => $this->generateConversationPdf($conversation, $messages, $title, $filename),
        };
    }

    /**
     * Generate UTF-8 CSV with BOM for universal Excel compatibility.
     */
    private function generateCsv(array $headers, array $rows, string $filename): StreamedResponse
    {
        $headersList = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}.csv\"",
            'Pragma'              => 'no-cache',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Expires'             => '0',
        ];

        return response()->stream(function () use ($headers, $rows) {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                return;
            }

            // UTF-8 BOM for Microsoft Excel compatibility
            fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

            if (!empty($headers)) {
                fputcsv($output, $headers);
            }

            foreach ($rows as $row) {
                $flatRow = array_map(function ($val) {
                    if (is_array($val) || is_object($val)) {
                        $val = json_encode($val, JSON_UNESCAPED_UNICODE);
                    }
                    $strVal = (string) $val;
                    // Escape spreadsheet formula triggers (=, +, -, @, |, %) if non-numeric
                    return app(\App\Services\Spreadsheet\SpreadsheetInspectorService::class)->sanitizeCellForDisplay($strVal);
                }, $row);
                fputcsv($output, $flatRow);
            }

            fclose($output);
        }, 200, $headersList);
    }

    /**
     * Generate styled Excel workbook using PhpSpreadsheet.
     */
    private function generateXlsx(array $headers, array $rows, string $title, array $summary, string $filename): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Data Report');

        $currentRow = 1;

        // Title Row
        $sheet->setCellValue('A1', $title);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('2563EB'));
        $currentRow += 2;

        // Summary KPI Section (if provided)
        if (!empty($summary)) {
            foreach ($summary as $key => $val) {
                $sheet->setCellValue('A' . $currentRow, (string) $key);
                $sheet->setCellValue('B' . $currentRow, is_array($val) ? json_encode($val) : (string) $val);
                $sheet->getStyle('A' . $currentRow)->getFont()->setBold(true);
                $currentRow++;
            }
            $currentRow++;
        }

        // Table Header Row
        $headerStartRow = $currentRow;
        $colIndex = 1;
        foreach ($headers as $header) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex);
            $sheet->setCellValue($colLetter . $currentRow, (string) $header);
            $colIndex++;
        }

        $lastColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(max(1, count($headers)));

        // Style Headers
        if (!empty($headers)) {
            $sheet->getStyle("A{$headerStartRow}:{$lastColLetter}{$headerStartRow}")->applyFromArray([
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => 'FFFFFF'],
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '1E40AF'],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_LEFT,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ]);
            $sheet->getRowDimension($headerStartRow)->setRowHeight(24);
            $currentRow++;
        }

        // Table Rows
        foreach ($rows as $row) {
            $colIndex = 1;
            foreach ($row as $cellValue) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex);
                $valStr = (is_array($cellValue) || is_object($cellValue))
                    ? json_encode($cellValue, JSON_UNESCAPED_UNICODE)
                    : (string) $cellValue;

                // Explicit literal string binding for formula-like values to prevent execution
                $cleanLeading = ltrim($valStr, " \t\r\n\0\x0B");
                if ($cleanLeading !== '' && in_array($cleanLeading[0], ['=', '+', '-', '@', '|', '%'], true) && ! is_numeric($valStr)) {
                    $sheet->setCellValueExplicit($colLetter . $currentRow, $valStr, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue($colLetter . $currentRow, $valStr);
                }
                $colIndex++;
            }
            $currentRow++;
        }

        // Auto-size columns
        for ($i = 1; $i <= max(1, count($headers)); $i++) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $headersList = [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}.xlsx\"",
            'Pragma'              => 'no-cache',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Expires'             => '0',
        ];

        return response()->stream(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 200, $headersList);
    }

    /**
     * Generate styled PDF report.
     */
    private function generatePdf(array $headers, array $rows, string $title, array $summary, string $filename): Response
    {
        $html = view('exports.analytics_pdf', [
            'title'     => $title,
            'summary'   => $summary,
            'headers'   => $headers,
            'rows'      => $rows,
            'timestamp' => now(config('app.timezone', 'Asia/Dhaka'))->format('Y-m-d H:i:s'),
        ])->render();

        return response($this->renderHtmlToPdf($html), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}.pdf\"",
        ]);
    }

    /**
     * Generate styled PDF for full conversation thread.
     */
    private function generateConversationPdf(Conversation $conversation, $messages, string $title, string $filename): Response
    {
        $html = view('exports.conversation_pdf', [
            'conversation' => $conversation,
            'messages'     => $messages,
            'title'        => $title,
            'timestamp'    => now(config('app.timezone', 'Asia/Dhaka'))->format('Y-m-d H:i:s'),
        ])->render();

        return response($this->renderHtmlToPdf($html), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}.pdf\"",
        ]);
    }

    /**
     * Render HTML to PDF using headless Chromium (preserves complex Bengali script/ligatures)
     * with automatic DomPDF fallback when browser binary is absent or in unit tests.
     */
    private function renderHtmlToPdf(string $html): string
    {
        if (! app()->runningUnitTests()) {
            $chromeCandidates = array_filter([
                config('services.pdf.chrome_binary'),
                '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
                '/usr/bin/google-chrome',
                '/usr/bin/chromium',
                '/usr/bin/chromium-browser',
            ]);

            foreach ($chromeCandidates as $binary) {
                if (is_string($binary) && is_file($binary) && is_executable($binary)) {
                    $token = bin2hex(random_bytes(8));
                    $tmpDir = sys_get_temp_dir() . "/pdf_render_{$token}";
                    $htmlFile = "{$tmpDir}/doc.html";
                    $pdfFile = "{$tmpDir}/doc.pdf";
                    $profDir = "{$tmpDir}/profile";

                    @mkdir($profDir, 0700, true);
                    file_put_contents($htmlFile, $html);

                    try {
                        $process = new \Symfony\Component\Process\Process([
                            $binary,
                            '--headless=new',
                            '--disable-gpu',
                            '--no-sandbox',
                            '--no-pdf-header-footer',
                            "--user-data-dir={$profDir}",
                            "--print-to-pdf={$pdfFile}",
                            'file://' . $htmlFile,
                        ]);
                        $process->setTimeout(25);
                        $process->run();

                        if ($process->isSuccessful() && is_file($pdfFile) && filesize($pdfFile) > 500) {
                            $bytes = file_get_contents($pdfFile);
                            if (is_string($bytes) && str_starts_with($bytes, '%PDF')) {
                                return $bytes;
                            }
                        }
                    } catch (\Throwable) {
                        // Fall through cleanly to DomPDF fallback
                    } finally {
                        @unlink($htmlFile);
                        @unlink($pdfFile);
                        $this->deleteDirectory($tmpDir);
                    }

                    break;
                }
            }
        }

        return Pdf::loadHTML($html)->setPaper('a4', 'portrait')->output();
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->deleteDirectory($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
