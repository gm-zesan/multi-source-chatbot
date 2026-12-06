<?php

declare(strict_types=1);

namespace App\AI\Simulator;

use App\Models\Conversation;
use App\Services\Retrieval\RetrievalClient;

/**
 * Formats Simulator diagnostics, decision traces, stored messages, and Python retrieval health probes.
 */
class SimulatorDiagnosticsFormatter
{
    /**
     * @param array<int, array<string, mixed>> $rawHistory
     * @return array<int, array<string, mixed>>
     */
    public function formatLlmUsageHistory(array $rawHistory): array
    {
        return array_values(array_filter(array_map(function ($item) {
            if (isset($item['model']) && ($item['model'] === 'deepseek-chat' || $item['model'] === 'Deepseek-Chat')) {
                $item['model'] = 'deepseek-chat';
            }

            return $item;
        }, $rawHistory), function ($item) {
            $total = (int) ($item['total_tokens'] ?? (($item['prompt_tokens'] ?? 0) + ($item['completion_tokens'] ?? 0)));

            return $total > 0;
        }));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function formatStoredMessages(Conversation $conversation): array
    {
        return $conversation->messages()
            ->orderBy('created_at', 'asc')
            ->get()
            ->map(function ($msg) {
                $meta = $msg->metadata ?? [];

                return [
                    'id'                   => $msg->id,
                    'direction'            => $msg->direction,
                    'body'                 => $msg->body,
                    'route'                => $meta['route'] ?? null,
                    'is_handoff'           => ! empty($meta['handoff_to_human']),
                    'suggestions'          => $meta['suggestions'] ?? [],
                    'sources'              => $meta['sources'] ?? [],
                    'pipeline_diagnostics' => [
                        'total_time_ms' => $meta['total_time_ms'] ?? 0,
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function retrievalDiagnostics(RetrievalClient $retrievalClient): array
    {
        $pyHealth = $retrievalClient->health();

        return [
            'status'        => $pyHealth['ok'] ? 'ok' : 'degraded',
            'latency_ms'    => $pyHealth['latency_ms'],
            'dimensions'    => 768,
            'model'         => 'paraphrase-multilingual-mpnet-base-v2',
            'vector_sample' => [],
            'error'         => $pyHealth['error'],
        ];
    }

    /**
     * @param array<string, mixed> $supportResult
     * @param array<string, mixed> $crm
     * @return array{response_payload: array<string, mixed>, decision_trace: array<string, mixed>, llm_usage_entry: array<string, mixed>, has_paid_tokens: bool}
     */
    public function buildStandardResponse(
        string $query,
        string $agentMode,
        Conversation $conversation,
        array $supportResult,
        array $crm,
        RetrievalClient $retrievalClient,
        float $totalElapsed,
    ): array {
        $topHit = $supportResult['top_hit'] ?? null;
        $retrievalHits = $supportResult['retrieval_hits'] ?? collect();
        $answerabilityDecision = $supportResult['answerability_decision'] ?? null;
        $rawBreakdown = $supportResult['latency_breakdown'] ?? [];

        $knowledgeRetrievalLatency = (float) ($rawBreakdown['knowledge_retrieval_ms'] ?? 0.0);
        $contextualSignal = $supportResult['routing_telemetry']['signals']['contextual_signal']
            ?? $supportResult['routing_telemetry']['intent']
            ?? 'COMMERCE_GENERAL';

        $agentTested = match ($agentMode) {
            'sales'     => 'AI Sales Agent (ConversationalSupportAgent)',
            'support'   => 'AI Customer Support Agent (KnowledgeSupportAgent)',
            'cfo'       => 'AI Virtual CFO Agent (OwnerBusinessAgent)',
            'retention' => 'AI Retention Agent (AbandonedLeadRecoveryService)',
            default     => 'Master Unified Orchestrator (Auto Detect)',
        };

        $decisionTrace = [
            'query'                => $query,
            'agent_tested'         => $agentTested,
            'agent_mode'           => $agentMode,
            'route'                => strtoupper((string) ($supportResult['route'] ?? 'knowledge')),
            'route_confidence'     => round(($supportResult['confidence'] ?? 1.0) * 100, 1),
            'memory_decision'      => ! empty($supportResult['memory_context']) ? 'USED' : 'BYPASSED',
            'memory_preview'       => ! empty($supportResult['memory_context']) ? substr((string) $supportResult['memory_context'], 0, 150) . '...' : null,
            'contextual_signal'    => strtoupper((string) $contextualSignal),
            'retrieval_summary'    => [
                'hits_count'   => $retrievalHits->count(),
                'top_score'    => $topHit ? round($topHit->finalScore * 100, 1) : 0.0,
                'top_doc_type' => $topHit?->faq?->documentTypeLabel() ?? null,
                'top_question' => $topHit?->faq?->question ?? null,
            ],
            'answerability_status' => strtoupper($answerabilityDecision['status'] ?? 'BYPASSED'),
            'answerability_score'  => round(($answerabilityDecision['confidence_score'] ?? 0.0) * 100, 1),
            'grounded_hit_count'   => (int) ($answerabilityDecision['grounded_count'] ?? count($supportResult['sources'] ?? [])),
            'llm_generation'       => [
                'provider'          => config('ai.default', 'deepseek'),
                'model'             => config('ai.default_model', 'deepseek-chat'),
                'status'            => ! empty($supportResult['reply']) ? 'GENERATED' : 'FALLBACK',
                'prompt_tokens'     => $supportResult['raw_llm_response']['prompt_tokens'] ?? 0,
                'completion_tokens' => $supportResult['raw_llm_response']['completion_tokens'] ?? 0,
                'total_tokens'      => $supportResult['raw_llm_response']['total_tokens'] ?? 0,
            ],
            'latency_breakdown'    => [
                'router_ms'              => (float) ($rawBreakdown['router_ms'] ?? $supportResult['routing_telemetry']['router_latency_ms'] ?? 0.0),
                'context_resolution_ms'  => (float) ($rawBreakdown['context_resolution_ms'] ?? 0.0),
                'clarification_ms'       => (float) ($rawBreakdown['clarification_ms'] ?? 0.0),
                'memory_retrieval_ms'    => (float) ($rawBreakdown['memory_retrieval_ms'] ?? 0.0),
                'business_context_ms'    => (float) ($rawBreakdown['business_context_ms'] ?? 0.0),
                'retrieval_ms'           => $knowledgeRetrievalLatency,
                'knowledge_retrieval_ms' => $knowledgeRetrievalLatency,
                'answerability_ms'       => (float) ($rawBreakdown['answerability_ms'] ?? 0.0),
                'llm_ms'                 => (float) ($rawBreakdown['llm_generation_ms'] ?? 0.0),
                'llm_generation_ms'      => (float) ($rawBreakdown['llm_generation_ms'] ?? 0.0),
                'total_ms'               => $totalElapsed,
                'total_e2e_ms'           => (float) ($rawBreakdown['total_e2e_ms'] ?? $totalElapsed),
                'retrieval_sub_stages'   => $supportResult['lexicon_telemetry'] ?? [],
            ],
            'lexicon_telemetry'    => [
                'canonical_concepts'  => $supportResult['lexicon_telemetry']['canonical_concepts'] ?? [],
                'expansion_triggered' => (bool) ($supportResult['lexicon_telemetry']['expansion_triggered'] ?? false),
                'expanded_query'      => $supportResult['lexicon_telemetry']['expanded_query'] ?? null,
                'reranker_applied'    => (bool) ($supportResult['lexicon_telemetry']['reranker_applied'] ?? false),
                'reranker_reason'     => $supportResult['lexicon_telemetry']['reranker_reason'] ?? null,
                'first_pass_score'    => $supportResult['lexicon_telemetry']['first_pass_score'] ?? null,
                'tier_executed'       => $supportResult['lexicon_telemetry']['tier_executed'] ?? null,
            ],
        ];

        $hasPaidTokens = (($decisionTrace['llm_generation']['prompt_tokens'] ?? 0) + ($decisionTrace['llm_generation']['completion_tokens'] ?? 0)) > 0;

        $payload = [
            'success'                => true,
            'query'                  => $query,
            'reply'                  => $supportResult['reply'],
            'route'                  => $supportResult['route'],
            'agent_mode'             => $agentMode,
            'agent_tested'           => $agentTested,
            'suggestions'            => $supportResult['suggestions'] ?? [],
            'sources'                => $supportResult['sources'] ?? [],
            'active_spreadsheet'     => [
                'file_id'       => $conversation->metadata['active_file_id'] ?? null,
                'filename'      => $conversation->metadata['active_filename'] ?? null,
                'sheets'        => $conversation->metadata['active_file_sheets'] ?? [],
                'total_rows'    => $conversation->metadata['active_file_rows'] ?? 0,
                'auto_resolved' => (bool) ($conversation->metadata['auto_resolved'] ?? false),
            ],
            'is_handoff'             => $supportResult['is_handoff'] ?? false,
            'answered'               => $supportResult['answered'],
            'decision_trace'         => $decisionTrace,
            'answerability_decision' => $answerabilityDecision,
            'raw_llm_response'       => $supportResult['raw_llm_response'] ?? null,
            'confidence'             => $topHit ? round($topHit->finalScore * 100, 1) : round(($supportResult['confidence'] ?? 1.0) * 100, 1),
            'match_type'             => $topHit?->matchType ?? 'none',
            'matched_faq'            => $topHit?->faq ? [
                'id'            => (string) $topHit->faq->id,
                'question'      => $topHit->faq->question,
                'answer'        => $topHit->faq->answer,
                'priority'      => $topHit->faq->priority,
                'document_type' => $topHit->faq->documentTypeLabel(),
            ] : null,
            'pipeline_diagnostics'   => [
                'total_time_ms'          => $totalElapsed,
                'answerability_decision' => $answerabilityDecision,
                'memory_context'         => $supportResult['memory_context'] ?? null,
                'has_memory_context'     => ! empty($supportResult['memory_context']),
                'business_context'       => $supportResult['business_context'] ?? null,
                'has_business_context'   => ! empty($supportResult['business_context']),
                'routing_telemetry'      => $supportResult['routing_telemetry'] ?? [],
                'crm_extracted'          => [
                    'has_data'   => $crm['has_data'],
                    'db_saved'   => $crm['db_saved'],
                    'contact_id' => $crm['contact_id'],
                    'name'       => $crm['name'] ?? null,
                    'address'    => $crm['address'] ?? null,
                    'emails'     => $crm['emails'],
                    'phones'     => $crm['phones'],
                    'websites'   => $crm['websites'],
                    'nid'        => $crm['nid'],
                ],
                'python_service'         => $this->retrievalDiagnostics($retrievalClient),
                'typesense'              => [
                    'status'     => $retrievalHits->isNotEmpty() ? 'ok' : 'degraded',
                    'latency_ms' => $knowledgeRetrievalLatency,
                    'hits_found' => $retrievalHits->count(),
                    'error'      => null,
                ],
                'scores'                 => [
                    'keyword_score'    => $topHit ? round($topHit->keywordScore * 100, 1) : 0.0,
                    'semantic_score'   => $topHit ? round($topHit->semanticScore * 100, 1) : 0.0,
                    'final_confidence' => $topHit ? round($topHit->finalScore * 100, 1) : 0.0,
                    'threshold'        => 40.0,
                ],
            ],
        ];

        return [
            'response_payload' => $payload,
            'decision_trace'   => $decisionTrace,
            'llm_usage_entry'  => $decisionTrace['llm_generation'],
            'has_paid_tokens'  => $hasPaidTokens,
        ];
    }
}
