<?php

declare(strict_types=1);

namespace App\AI\Orchestration;

use App\AI\Guards\ChannelAccessGuard;
use App\AI\Guards\InboundQuerySecurityGuard;
use App\AI\Tools\BusinessAnalyticsTool;
use App\AI\Tools\ExcelAnalyticsTool;
use App\Enums\DocumentLifecycleStatus;
use App\Enums\IngestionPurpose;
use App\Models\Conversation;
use App\Models\KnowledgeDocument;
use App\Services\Analytics\AnalyticsClient;
use Illuminate\Support\Facades\Log;

/**
 * Executes authenticated analytics queries across Production MySQL and Document Sandboxes,
 * enforcing Layer-2 authorization and source-selection precedence.
 */
class CustomerAnalyticsRouteHandler
{
    /**
     * @return array{report: string, clarification_options: array<int, string>}
     */
    public function execute(
        Conversation $conversation,
        string $query,
        int $workspaceId,
        ChannelAccessGuard $accessGuard,
        AnalyticsClient $analyticsClient,
        BusinessAnalyticsTool $businessAnalyticsTool,
        ExcelAnalyticsTool $excelAnalyticsTool,
        string $defaultFallbackText,
    ): array {
        if ($accessGuard->isCustomerChannel($conversation) || ! $accessGuard->isAuthorizedOwnerOrManager($workspaceId, $conversation)) {
            Log::warning('[CustomerAnalyticsRouteHandler] Layer 2 execution boundary blocked unauthorized ANALYTICS execution', [
                'conversation_id' => $conversation->id ?? null,
                'workspace_id'    => $workspaceId,
                'query'           => $query,
            ]);

            return [
                'report'                => InboundQuerySecurityGuard::CUSTOMER_ANALYTICS_DENIAL_MESSAGE,
                'clarification_options' => [],
            ];
        }

        @set_time_limit(120);
        $clarificationOptions = [];
        $history = $this->loadCompactHistory($conversation);
        $activeFileId = $conversation->metadata['active_file_id'] ?? null;
        $isExplicitDb = $this->hasExplicitDatabaseIntent($query);
        $isExplicitDoc = $this->hasExplicitDocumentIntent($query);
        $isSpreadsheetIntent = $this->hasSpreadsheetIntent($query);

        // Rule 1 & 2: Explicit DB request clears active file context and routes directly to Production MySQL
        if ($isExplicitDb) {
            if ($conversation->exists && $activeFileId !== null) {
                $metadata = $conversation->metadata ?? [];
                unset($metadata['active_file_id'], $metadata['active_filename'], $metadata['active_file_sheets'], $metadata['active_file_rows']);
                $conversation->metadata = $metadata;
                $conversation->save();
            }

            $analyticsResult = $businessAnalyticsTool->execute(query: $query, workspaceId: $workspaceId, history: $history);

            return [
                'report'                => $analyticsResult['report'] ?? $defaultFallbackText,
                'clarification_options' => [],
            ];
        }

        // Rule 3: Explicit Document request
        if ($isExplicitDoc) {
            try {
                $excelResult = $excelAnalyticsTool->execute(
                    question: $query,
                    workspaceId: $workspaceId,
                    fileId: $activeFileId !== null ? (string) $activeFileId : null,
                    history: $history,
                );
                if (! empty($excelResult['clarification_options']) && is_array($excelResult['clarification_options'])) {
                    $clarificationOptions = $excelResult['clarification_options'];
                }
                if (! empty($excelResult['success']) && ! empty($excelResult['report'])) {
                    if (! empty($excelResult['source_id']) && $conversation->exists) {
                        $metadata = $conversation->metadata ?? [];
                        $metadata['active_file_id'] = (string) $excelResult['source_id'];
                        if (! empty($excelResult['filename'])) {
                            $metadata['active_filename'] = (string) $excelResult['filename'];
                        }
                        $conversation->metadata = $metadata;
                        $conversation->save();
                    }

                    return ['report' => $excelResult['report'], 'clarification_options' => $clarificationOptions];
                }
                if (! empty($excelResult['is_ambiguous']) || ! empty($excelResult['is_cross_source_unsupported'])) {
                    return [
                        'report'                => $excelResult['report'] ?? 'Please specify which file or sheet you would like to analyze.',
                        'clarification_options' => $clarificationOptions,
                    ];
                }
                if ($activeFileId !== null && ! empty($excelResult['report'])) {
                    return ['report' => $excelResult['report'], 'clarification_options' => $clarificationOptions];
                }
            } catch (\Throwable $e) {
                Log::warning('[CustomerAnalyticsRouteHandler] Explicit document analytics query fallback: ' . $e->getMessage());
            }
        }

        // Rule 4: Conversational follow-up with active file context
        if (! $isExplicitDoc && $activeFileId !== null) {
            try {
                $excelResult = $excelAnalyticsTool->execute(
                    question: $query,
                    workspaceId: $workspaceId,
                    fileId: (string) $activeFileId,
                    history: $history,
                );
                if (! empty($excelResult['clarification_options']) && is_array($excelResult['clarification_options'])) {
                    $clarificationOptions = $excelResult['clarification_options'];
                }
                if (! empty($excelResult['success']) && ! empty($excelResult['report'])) {
                    return ['report' => $excelResult['report'], 'clarification_options' => $clarificationOptions];
                }
                if (! empty($excelResult['is_ambiguous']) || ! empty($excelResult['is_cross_source_unsupported'])) {
                    return [
                        'report'                => $excelResult['report'] ?? 'Please specify which file or sheet you would like to analyze.',
                        'clarification_options' => $clarificationOptions,
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning('[CustomerAnalyticsRouteHandler] Excel analytics query fallback: ' . $e->getMessage());
            }
        }

        // Rule 4b: Automatic Source Detection for generic analytics documents
        if ($activeFileId === null) {
            try {
                $activeGenericDocs = KnowledgeDocument::where('workspace_id', $workspaceId)
                    ->where('lifecycle_status', DocumentLifecycleStatus::ACTIVE)
                    ->where('is_active', true)
                    ->whereNotNull('source_id')
                    ->get()
                    ->filter(fn ($d) => $d->getIngestionPurpose() === IngestionPurpose::DATA_ANALYTICS);

                if ($activeGenericDocs->isNotEmpty()) {
                    $resolveResult = $analyticsClient->resolveSource($query, $workspaceId);
                    if (! empty($resolveResult['status'])) {
                        if ($resolveResult['status'] === 'resolved' && ! empty($resolveResult['source_id'])) {
                            $resolvedSourceId = (string) $resolveResult['source_id'];
                            $matchedDoc = $activeGenericDocs->first(fn ($d) => (string) $d->source_id === $resolvedSourceId || (string) $d->id === $resolvedSourceId);

                            if ($matchedDoc !== null) {
                                $excelResult = $excelAnalyticsTool->execute(
                                    question: $query,
                                    workspaceId: $workspaceId,
                                    fileId: (string) $matchedDoc->source_id,
                                    history: $history,
                                );
                                if (! empty($excelResult['clarification_options']) && is_array($excelResult['clarification_options'])) {
                                    $clarificationOptions = $excelResult['clarification_options'];
                                }
                                if (! empty($excelResult['success']) && ! empty($excelResult['report'])) {
                                    if ($conversation->exists) {
                                        $metadata = $conversation->metadata ?? [];
                                        $metadata['active_file_id'] = (string) $matchedDoc->source_id;
                                        $metadata['active_filename'] = (string) ($matchedDoc->original_filename ?: $matchedDoc->title);
                                        $metadata['active_file_sheets'] = $matchedDoc->metadata['sheets'] ?? [];
                                        $metadata['active_file_rows'] = (int) ($matchedDoc->chunk_count ?? 0);
                                        $metadata['auto_resolved'] = true;
                                        $conversation->metadata = $metadata;
                                        $conversation->save();
                                    }

                                    return ['report' => $excelResult['report'], 'clarification_options' => $clarificationOptions];
                                }
                                if (! empty($excelResult['is_ambiguous']) || ! empty($excelResult['is_cross_source_unsupported'])) {
                                    return [
                                        'report'                => $excelResult['report'] ?? 'Please specify which file or sheet you would like to analyze.',
                                        'clarification_options' => $clarificationOptions,
                                    ];
                                }
                                if ($isSpreadsheetIntent) {
                                    return [
                                        'report'                => $excelResult['report'] ?? 'দুঃখিত, স্প্রেডশিট ডেটা বিশ্লেষণ করা সম্ভব হয়নি।',
                                        'clarification_options' => $clarificationOptions,
                                    ];
                                }
                            }
                        } elseif ($resolveResult['status'] === 'ambiguous') {
                            if (! empty($resolveResult['clarification_options']) && is_array($resolveResult['clarification_options'])) {
                                $clarificationOptions = $resolveResult['clarification_options'];
                            }

                            return [
                                'report'                => $resolveResult['clarification_message'] ?? 'Multiple spreadsheets matched your question. Please specify which file you want to analyze.',
                                'clarification_options' => $clarificationOptions,
                            ];
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('[CustomerAnalyticsRouteHandler] Automatic source resolution failed: ' . $e->getMessage());
            }

            if ($isSpreadsheetIntent) {
                return [
                    'report'                => 'দুঃখিত, আপনার প্রশ্নের সাথে সম্পর্কিত কোনো সক্রিয় স্প্রেডশিট বা ডেটাসেট পাওয়া যায়নি। অনুগ্রহ করে সঠিক ফাইলটি আপলোড করুন অথবা ফাইলের নাম স্পষ্টভাবে উল্লেখ করুন।',
                    'clarification_options' => $clarificationOptions,
                ];
            }
        }

        // Rule 5: Default to Production MySQL Semantic Engine
        $analyticsResult = $businessAnalyticsTool->execute(query: $query, workspaceId: $workspaceId, history: $history);

        return [
            'report'                => $analyticsResult['report'] ?? $defaultFallbackText,
            'clarification_options' => $clarificationOptions,
        ];
    }

    /**
     * @return array<int, array{role: string, content: string}>
     */
    private function loadCompactHistory(Conversation $conversation): array
    {
        $history = [];
        if (! $conversation->exists) {
            return $history;
        }

        $recentMessages = $conversation->messages()->latest('id')->take(4)->get()->reverse();
        foreach ($recentMessages as $msg) {
            $history[] = [
                'role'    => $msg->is_from_user ? 'user' : 'assistant',
                'content' => trim(strip_tags((string) ($msg->body ?? ''))),
            ];
        }

        return $history;
    }

    private function hasExplicitDatabaseIntent(string $query): bool
    {
        $q = mb_strtolower($query, 'UTF-8');
        $patterns = [
            '/\b(database|db|production\s+db|live\s+data|main\s+db|mysql)\b/i',
            '/database[-_\s]*(e|te|er|a|এ|তে|এর|র|ডাটা|data)?/ui',
            '/\b(db)[-_\s]*(e|te|er|a|এ|তে|এর|র)\b/ui',
            '/(ডাটাবেজ|ডাটাবেস|ডাটাবেইজ|ডাটাবেইজে|ডাটাবেজে|ডাটাবেসে)/u',
            '/(সিস্টেম|সিস্টেমে|সিস্টেমের|লাইভ\s*ডাটা|দোকানের\s*ডাটা|দোকানের\s*তথ্য)/u',
            '/\b(system|system\s+data|live\s+database|store\s+data|shop\s+data)\b/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $q)) {
                return true;
            }
        }

        return false;
    }

    private function hasExplicitDocumentIntent(string $query): bool
    {
        $q = mb_strtolower($query, 'UTF-8');
        if (preg_match('/\b[a-zA-Z0-9_\-\.]+\.(xlsx|xls|csv)\b/i', $q)) {
            return true;
        }
        $patterns = [
            '/\b(excel|xlsx|xls|csv|sheet|sheets|spreadsheet|document)\b/i',
            '/\b(file|files)\b/i',
            '/(এই|ওই|ঐ|সেই)\s*(ফাইল|file|excel|এক্সেল|শিট|sheet|csv)/ui',
            '/(ফাইল|ফাইলে|ফাইলের|শিট|শিটে|শিটের|শীট|শীটে|শীটের|এক্সেল|এক্সেলে|স্প্রেডশিট)/u',
            '/\b(this\s+file|this\s+excel|the\s+file|uploaded\s+file|in\s+file|from\s+file)\b/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $q)) {
                return true;
            }
        }

        return false;
    }

    private function hasSpreadsheetIntent(string $query): bool
    {
        if ($this->hasExplicitDocumentIntent($query)) {
            return true;
        }

        $q = mb_strtolower($query, 'UTF-8');
        $patterns = [
            '/\b(payroll|salary|salaries|wage|wages|employee|employees|staff|attendance|bonus|overtime)\b/i',
            '/(বেতন|বেতনভাতা|কর্মচারী|কর্মচারীদের|কর্মী|কর্মীদের|হাজিরা|উপস্থিতি|ওভারটাইম|বোনাস)/u',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $q)) {
                return true;
            }
        }

        return false;
    }
}
