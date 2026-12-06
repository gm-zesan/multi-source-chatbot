<?php

declare(strict_types=1);

namespace App\AI\Context;

use App\AI\DTOs\ContextualResolutionResult;
use App\Models\Conversation;
use App\Services\Memory\ConversationMemoryService;

/**
 * KGM-Aware Contextual Query & Anaphora Resolver (Phase M2)
 *
 * Implements clean separation of concerns:
 * 1. Self-contained gate: complete queries remain unchanged (status: 'self_contained').
 * 2. Local Dialogue Turns: checks recent turns for active topic and immediate antecedents.
 * 3. KGM-Aware Memory Candidates: delegates persistent memory retrieval to ConversationMemoryService.
 * 4. Entity-Type Compatibility: ensures "দাম কত" matches Product, while "কবে পাবো" matches Order.
 * 5. Margin-Based Ambiguity Guard: winner_score >= 0.70 AND (winner - second) >= 0.20,
 *    otherwise marks query as 'ambiguous' and leaves resolvedQuery = null (no guessing).
 * 6. Raw query remains strictly immutable for database persistence.
 */
class ContextualQueryBuilder
{
    public const CONFIDENCE_THRESHOLD = 0.70;
    public const WINNER_MARGIN = 0.20;

    private readonly ConversationMemoryService $memoryService;
    private readonly DialogueEntityExtractor $entityExtractor;
    private readonly AnaphoraQueryRewriter $queryRewriter;

    public function __construct(
        ?ConversationMemoryService $memoryService = null,
        ?DialogueEntityExtractor $entityExtractor = null,
        ?AnaphoraQueryRewriter $queryRewriter = null,
    ) {
        $this->memoryService = $memoryService ?? app(ConversationMemoryService::class);
        $this->entityExtractor = $entityExtractor ?? app(DialogueEntityExtractor::class);
        $this->queryRewriter = $queryRewriter ?? app(AnaphoraQueryRewriter::class);
    }

    /**
     * Resolve structured contextual resolution result (Phase M2 KGM-Aware Contract).
     *
     * @param string                 $query
     * @param Conversation|null      $conversation
     * @param array<int, mixed>      $history
     * @param array<int, array>|null $memoryCandidates Pre-extracted or mocked memory candidates
     * @param string|null            $memoryContext
     */
    public function resolveContext(
        string $query,
        ?Conversation $conversation = null,
        array $history = [],
        ?array $memoryCandidates = null,
        ?string $memoryContext = null,
    ): ContextualResolutionResult {
        $cleanQuery = trim($query);
        if ($cleanQuery === '') {
            return new ContextualResolutionResult(
                rawQuery: '',
                resolvedQuery: '',
                confidence: 1.0,
                status: 'self_contained',
                source: 'self_contained'
            );
        }

        if ($this->isOodQuery($cleanQuery)) {
            $this->clearPendingClarification($conversation);

            return new ContextualResolutionResult(
                rawQuery: $cleanQuery,
                resolvedQuery: $cleanQuery,
                confidence: 1.0,
                status: 'self_contained',
                source: 'self_contained'
            );
        }

        if ($conversation !== null && !empty($conversation->metadata['pending_clarification'])) {
            $restored = $this->tryResolvePendingClarification($cleanQuery, $conversation);
            if ($restored !== null) {
                return $restored;
            }
        }

        if ($this->isSelfContained($cleanQuery)) {
            $this->clearPendingClarification($conversation);

            return new ContextualResolutionResult(
                rawQuery: $cleanQuery,
                resolvedQuery: $cleanQuery,
                confidence: 1.0,
                status: 'self_contained',
                source: 'self_contained'
            );
        }

        $recentTurns = $this->entityExtractor->extractRecentSubstantiveTurns($cleanQuery, $conversation, $history);

        $activeTopic = null;
        $localRawEntities = [];
        $entityTurnDistances = [];

        foreach ($recentTurns as $turnIndex => $turn) {
            $text = $turn['text'];
            if ($activeTopic === null) {
                $activeTopic = $this->entityExtractor->detectTopicFromTurn($text);
            }
            foreach ($this->entityExtractor->extractCandidateEntitiesFromTurn($text) as $ent) {
                if (!in_array($ent, $localRawEntities, true)) {
                    $localRawEntities[] = $ent;
                    $entityTurnDistances[$ent] = $turnIndex;
                }
            }
        }

        $localRawEntities = $this->entityExtractor->filterCandidateEntities($localRawEntities);

        $legacyResolved = $this->queryRewriter->resolveEllipticalLegacy($cleanQuery, $activeTopic, $recentTurns);
        if ($legacyResolved !== null) {
            return new ContextualResolutionResult(
                rawQuery: $cleanQuery,
                resolvedQuery: $legacyResolved,
                activeTopic: $activeTopic,
                confidence: 0.95,
                status: 'resolved',
                source: 'local_turns'
            );
        }

        $expectedType = $this->determineExpectedEntityType($cleanQuery, $activeTopic);

        if ($this->queryRewriter->hasDanglingPronoun($cleanQuery)) {
            return $this->resolveDanglingPronounQuery(
                $cleanQuery,
                $activeTopic,
                $expectedType,
                $localRawEntities,
                $entityTurnDistances,
                $conversation,
                $memoryCandidates
            );
        }

        if (preg_match('/^(?:\s*(?:order|অর্ডার|#)\s*\d{3,8}\s*)$/ui', $cleanQuery)
            || ($activeTopic === 'Order_Tracking' && preg_match('/^\s*\d{3,8}\s*$/', $cleanQuery))
        ) {
            $extracted = $this->entityExtractor->extractCandidateEntitiesFromTurn($cleanQuery);
            $orderId = !empty($extracted) ? $extracted[0] : $cleanQuery;

            return new ContextualResolutionResult(
                rawQuery: $cleanQuery,
                resolvedQuery: "অর্ডার {$orderId} এর বর্তমান স্ট্যাটাস কী? কবে পাবো পার্সেল ডেলিভারি ট্র্যাকিং",
                activeTopic: 'Order_Tracking',
                resolvedEntity: ['type' => 'Order', 'name' => $orderId],
                confidence: 0.98,
                status: 'resolved',
                source: 'topic_continuation'
            );
        }

        if ($this->queryRewriter->isSubjectlessShortQuery($cleanQuery)) {
            return $this->resolveSubjectlessQuery($cleanQuery, $activeTopic, $localRawEntities, $conversation);
        }

        return new ContextualResolutionResult(
            rawQuery: $cleanQuery,
            resolvedQuery: $cleanQuery,
            activeTopic: $activeTopic,
            confidence: 0.85,
            status: 'resolved',
            source: $activeTopic !== null ? 'topic_continuation' : 'self_contained'
        );
    }

    /**
     * Backward-compatible auxiliary contextual retrieval signal (Phase 2E legacy support).
     *
     * @param array<int, mixed> $history
     */
    public function resolveContextualSignal(
        string $query,
        ?Conversation $conversation = null,
        array $history = [],
    ): ?string {
        $result = $this->resolveContext($query, $conversation, $history);
        if ($result->isSelfContained() || $result->needsClarification()) {
            return null;
        }

        return ($result->resolvedQuery !== null && $result->resolvedQuery !== $result->rawQuery)
            ? $result->resolvedQuery
            : null;
    }

    /**
     * Backward-compatible contextual query builder string method.
     */
    public function buildContextualQuery(string $query, ?Conversation $conversation): string
    {
        if ($conversation === null) {
            return $query;
        }

        $result = $this->resolveContext($query, $conversation);

        return $result->resolvedQuery ?? $result->rawQuery;
    }

    public function isSelfContained(string $query): bool
    {
        $qLower = mb_strtolower(trim($query));

        if (preg_match(BanglaCommerceLexicon::selfContainedPhraseRegex(), $qLower)) {
            return true;
        }

        if ($this->queryRewriter->hasDanglingPronoun($query) || $this->queryRewriter->isSubjectlessShortQuery($query)) {
            return false;
        }

        if (preg_match(BanglaCommerceLexicon::ellipticalOpenerRegex(), $qLower)) {
            return false;
        }

        if (preg_match('/(?:^|[^\p{L}\p{N}])(details|বিস্তারিত|বিবরণ|specs?|specification|configuration|features?|বৈশিষ্ট্য|জানাও|জানান|বলুন|বলো|bolo|bolen|tell\s*me)(?:$|[^\p{L}\p{N}])/ui', $qLower)) {
            $hasExplicitSubject = !empty($this->entityExtractor->extractCandidateEntitiesFromTurn($query))
                || preg_match('/(?:order\s*#?\d+|রিটার্ন\s*পলিসি|return\s*policy|delivery\s*policy|shipping\s*policy|exchange\s*policy|ওয়ারেন্টি\s*পলিসি|warranty\s*policy)/ui', $qLower);
            if (!$hasExplicitSubject) {
                return false;
            }
        }

        $words = preg_split('/\s+/u', $qLower, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return count($words) >= 4;
    }

    /**
     * Check if a query is clearly Out-of-Domain to prevent clarification hijacking.
     */
    public function isOodQuery(string $query): bool
    {
        $qLower = mb_strtolower(trim($query));
        foreach (BanglaCommerceLexicon::oodNonCommercePatterns() as $pattern) {
            if (preg_match($pattern, $qLower)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string[]             $localRawEntities
     * @param array<string, int>   $entityTurnDistances
     * @param array<int, array>|null $memoryCandidates
     */
    private function resolveDanglingPronounQuery(
        string $cleanQuery,
        ?string $activeTopic,
        ?string $expectedType,
        array $localRawEntities,
        array $entityTurnDistances,
        ?Conversation $conversation,
        ?array $memoryCandidates
    ): ContextualResolutionResult {
        $localCandidates = $this->structureLocalCandidates($localRawEntities, $expectedType, $entityTurnDistances);

        if (!empty($localCandidates)) {
            $isDual = (bool) preg_match('/(?:dutoi|duto|duitai|duita|দুটোই|দুটো|দুইটাই|দুইটা|উভয়|উভয়টি)\b/ui', $cleanQuery);
            if ($isDual && count($localCandidates) >= 2) {
                $combinedName = "{$localCandidates[0]['name']} এবং {$localCandidates[1]['name']}";
                $resolved = $this->queryRewriter->substitutePronounWithEntity($cleanQuery, $combinedName, 'Product', $activeTopic);

                return new ContextualResolutionResult(
                    rawQuery: $cleanQuery,
                    resolvedQuery: $resolved,
                    activeTopic: $activeTopic ?? 'Product',
                    resolvedEntity: ['type' => 'Product', 'id' => 'dual', 'name' => $combinedName],
                    candidates: $localCandidates,
                    confidence: 0.95,
                    status: 'resolved',
                    source: 'local_turns'
                );
            }

            if (count($localCandidates) >= 2) {
                $comparative = $this->queryRewriter->rewriteComparativeReference(
                    $cleanQuery,
                    $localCandidates[0]['name'],
                    $localCandidates[1]['name']
                );
                if ($comparative !== null) {
                    return new ContextualResolutionResult(
                        rawQuery: $cleanQuery,
                        resolvedQuery: $comparative,
                        activeTopic: $activeTopic ?? 'Product_Inquiry',
                        resolvedEntity: ['type' => 'Product', 'id' => 'comparative', 'name' => "{$localCandidates[0]['name']} vs {$localCandidates[1]['name']}"],
                        candidates: $localCandidates,
                        confidence: 0.95,
                        status: 'resolved',
                        source: 'local_turns'
                    );
                }
            }

            $scored = $this->evaluateCandidates($localCandidates);
            if ($scored['status'] === 'ambiguous') {
                return new ContextualResolutionResult(
                    rawQuery: $cleanQuery,
                    resolvedQuery: null,
                    activeTopic: $activeTopic,
                    resolvedEntity: null,
                    candidates: $scored['candidates'],
                    confidence: $scored['confidence'],
                    status: 'ambiguous',
                    source: 'local_turns',
                    diagnostics: ['reason' => 'multiple_competing_local_candidates']
                );
            }
            if ($scored['status'] === 'resolved') {
                $winner = $scored['winner'];

                return new ContextualResolutionResult(
                    rawQuery: $cleanQuery,
                    resolvedQuery: $this->queryRewriter->substitutePronounWithEntity($cleanQuery, $winner['name'], $winner['type'], $activeTopic),
                    activeTopic: $activeTopic ?? ($winner['type'] === 'Order' ? 'Order_Tracking' : 'Product'),
                    resolvedEntity: $winner,
                    candidates: $scored['candidates'],
                    confidence: $scored['confidence'],
                    status: 'resolved',
                    source: 'local_turns'
                );
            }
        }

        $kgmCandidates = $this->fetchKgmCandidates($conversation, $cleanQuery, $memoryCandidates);
        if (!empty($kgmCandidates)) {
            $compatibleKgm = $this->filterCandidatesByExpectedType($kgmCandidates, $expectedType);
            if (!empty($compatibleKgm)) {
                $scored = $this->evaluateCandidates($compatibleKgm);
                if ($scored['status'] === 'ambiguous') {
                    return new ContextualResolutionResult(
                        rawQuery: $cleanQuery,
                        resolvedQuery: null,
                        activeTopic: $activeTopic,
                        resolvedEntity: null,
                        candidates: $scored['candidates'],
                        confidence: $scored['confidence'],
                        status: 'ambiguous',
                        source: 'kgm',
                        diagnostics: ['reason' => 'competing_kgm_candidates_within_margin']
                    );
                }
                if ($scored['status'] === 'resolved') {
                    $winner = $scored['winner'];

                    return new ContextualResolutionResult(
                        rawQuery: $cleanQuery,
                        resolvedQuery: $this->queryRewriter->substitutePronounWithEntity($cleanQuery, $winner['name'], $winner['type'], $activeTopic),
                        activeTopic: $activeTopic ?? ($winner['type'] === 'Order' ? 'Order_Tracking' : 'Product'),
                        resolvedEntity: $winner,
                        candidates: $scored['candidates'],
                        confidence: $scored['confidence'],
                        status: 'resolved',
                        source: 'kgm'
                    );
                }
            }
        }

        if ($activeTopic === 'Order_Tracking') {
            return new ContextualResolutionResult(
                rawQuery: $cleanQuery,
                resolvedQuery: 'আমার অর্ডার পার্সেল ডেলিভারি কবে পাবো ট্র্যাকিং',
                activeTopic: 'Order_Tracking',
                resolvedEntity: null,
                confidence: 0.90,
                status: 'resolved',
                source: 'topic_continuation'
            );
        }

        if ($activeTopic !== null) {
            $resolved = $this->queryRewriter->resolveTopicContinuationQuery($cleanQuery, $activeTopic);
            if ($resolved !== null) {
                return new ContextualResolutionResult(
                    rawQuery: $cleanQuery,
                    resolvedQuery: $resolved,
                    activeTopic: $activeTopic,
                    resolvedEntity: null,
                    confidence: 0.85,
                    status: 'resolved',
                    source: 'topic_continuation'
                );
            }
        }

        return new ContextualResolutionResult(
            rawQuery: $cleanQuery,
            resolvedQuery: null,
            activeTopic: null,
            resolvedEntity: null,
            confidence: 0.40,
            status: 'unresolved',
            source: 'unresolved',
            diagnostics: ['reason' => 'unresolvable_pronoun_without_entity_or_topic']
        );
    }

    /**
     * @param string[] $localRawEntities
     */
    private function resolveSubjectlessQuery(
        string $cleanQuery,
        ?string $activeTopic,
        array $localRawEntities,
        ?Conversation $conversation
    ): ContextualResolutionResult {
        if (count($localRawEntities) > 1) {
            $localCandidates = $this->structureLocalCandidates($localRawEntities, null);
            $scored = $this->evaluateCandidates($localCandidates);
            if ($scored['status'] === 'ambiguous') {
                return new ContextualResolutionResult(
                    rawQuery: $cleanQuery,
                    resolvedQuery: null,
                    activeTopic: $activeTopic,
                    resolvedEntity: null,
                    candidates: $scored['candidates'],
                    confidence: $scored['confidence'],
                    status: 'ambiguous',
                    source: 'local_turns',
                    diagnostics: ['reason' => 'competing_entities_for_subjectless_query']
                );
            }
        }

        $activeProductMeta = $conversation?->metadata['active_product'] ?? null;
        $activeProductName = !empty($activeProductMeta['name'])
            ? (string) $activeProductMeta['name']
            : (count($localRawEntities) === 1 ? $localRawEntities[0] : null);

        if ($activeProductName === null && $conversation !== null) {
            $activeProductName = $this->entityExtractor->resolveWorkspaceActiveProduct($conversation);
        }

        if ($activeProductName !== null && preg_match('/(order|অর্ডার|কিন|kin|দাম|dam|price|নিতে|nite|পাব|pabo)/ui', $cleanQuery)) {
            return new ContextualResolutionResult(
                rawQuery: $cleanQuery,
                resolvedQuery: "{$activeProductName} {$cleanQuery}",
                activeTopic: 'Order_Placement',
                resolvedEntity: ['type' => 'Product', 'name' => $activeProductName],
                confidence: 0.95,
                status: 'resolved',
                source: 'active_product_context'
            );
        }

        if ($activeTopic !== null && !in_array($activeTopic, ['Product_Inquiry', 'Product'], true)) {
            $resolved = $this->queryRewriter->resolveTopicContinuationQuery($cleanQuery, $activeTopic);
            if ($resolved !== null) {
                return new ContextualResolutionResult(
                    rawQuery: $cleanQuery,
                    resolvedQuery: $resolved,
                    activeTopic: $activeTopic,
                    resolvedEntity: !empty($localRawEntities) ? ['type' => 'Product', 'name' => $localRawEntities[0]] : null,
                    confidence: 0.95,
                    status: 'resolved',
                    source: 'topic_continuation'
                );
            }
        }

        if ($activeProductName !== null) {
            return new ContextualResolutionResult(
                rawQuery: $cleanQuery,
                resolvedQuery: $this->queryRewriter->resolveSubjectlessWithAntecedent($cleanQuery, $activeProductName),
                activeTopic: $activeTopic ?? $activeProductName,
                resolvedEntity: ['type' => 'Entity', 'name' => $activeProductName],
                confidence: 0.90,
                status: 'resolved',
                source: 'antecedent_context'
            );
        }

        return new ContextualResolutionResult(
            rawQuery: $cleanQuery,
            resolvedQuery: null,
            activeTopic: null,
            resolvedEntity: null,
            confidence: 0.35,
            status: 'unresolved',
            source: 'unresolved',
            diagnostics: ['reason' => 'subjectless_query_without_active_topic']
        );
    }

    private function clearPendingClarification(?Conversation $conversation): void
    {
        if ($conversation === null || empty($conversation->metadata['pending_clarification'])) {
            return;
        }

        $meta = $conversation->metadata;
        unset($meta['pending_clarification']);
        $conversation->metadata = $meta;
        if ($conversation->exists) {
            $conversation->save();
        }
    }

    private function determineExpectedEntityType(string $query, ?string $activeTopic): ?string
    {
        $qLower = mb_strtolower($query);

        foreach (BanglaCommerceLexicon::expectedEntityTypePatterns() as $type => $pattern) {
            if (preg_match($pattern, $qLower)) {
                return $type;
            }
        }

        return match ($activeTopic) {
            'Product_Inquiry', 'Product' => 'Product',
            'Order_Tracking'            => 'Order',
            default                     => null,
        };
    }

    /**
     * Structure raw strings extracted from local turns into typed candidates.
     *
     * @param string[]           $rawEntities
     * @param array<string, int> $turnDistances
     * @return array<int, array{type: string, id?: string, name: string, score: float, sku?: string}>
     */
    private function structureLocalCandidates(array $rawEntities, ?string $expectedType, array $turnDistances = []): array
    {
        $foundSku = null;
        $hasNamedProduct = false;
        foreach ($rawEntities as $name) {
            if (preg_match('/^[A-Z]{2,5}-[A-Z0-9]{2,5}-\d{2,5}$/', $name)) {
                $foundSku ??= $name;
            } elseif (!str_starts_with($name, '#')) {
                $hasNamedProduct = true;
            }
        }

        $hasExplicitOrder = !empty(array_filter($rawEntities, fn($e) => str_starts_with($e, '#')));
        $candidates = [];

        foreach ($rawEntities as $idx => $name) {
            if ($foundSku !== null && $hasNamedProduct && $name === $foundSku) {
                continue;
            }

            $isOrder = (bool) preg_match('/(#\d+|order|অর্ডার)/ui', $name);
            $isSku = (bool) preg_match('/^[A-Z]{2,5}-[A-Z0-9]{2,5}-\d{2,5}$/', $name);
            $isAttr = $this->entityExtractor->isKnownAttributeOrMaterial($name);
            $type = $isOrder ? 'Order' : ($isAttr ? 'Attribute' : 'Product');

            $turnDist = $turnDistances[$name] ?? $idx;
            $recencyScore = max(0.50, 0.90 - ($turnDist * 0.15));

            if ($isSku || ($foundSku !== null && $type === 'Product')) {
                $recencyScore = min(0.95, $recencyScore + 0.05);
            }

            if ($expectedType !== null && $type !== $expectedType) {
                if ($expectedType === 'Order' && $type === 'Product') {
                    $recencyScore -= $hasExplicitOrder ? 0.35 : 0.15;
                } elseif ($expectedType === 'Product' && $type === 'Attribute') {
                    $recencyScore -= 0.35;
                } else {
                    $recencyScore -= 0.40;
                }
            }

            if ($recencyScore < 0.40) {
                continue;
            }

            $candidateId = $isOrder
                ? trim($name, '# ')
                : ($isSku ? $name : ($foundSku !== null && $type === 'Product' ? $foundSku : 'local_' . ($idx + 1)));

            $candidate = [
                'type'  => $type,
                'id'    => $candidateId,
                'name'  => $name,
                'score' => round($recencyScore, 2),
            ];
            if ($isSku || ($foundSku !== null && $type === 'Product')) {
                $candidate['sku'] = $isSku ? $name : $foundSku;
            }
            $candidates[] = $candidate;
        }

        return $candidates;
    }

    /**
     * Fetch persistent memory candidates via ConversationMemoryService abstraction.
     *
     * @param array<int, array>|null $injectedCandidates
     * @return array<int, array{type: string, id?: string, name: string, score: float, status?: string}>
     */
    private function fetchKgmCandidates(?Conversation $conversation, string $query, ?array $injectedCandidates): array
    {
        if ($injectedCandidates !== null) {
            return $injectedCandidates;
        }

        if ($conversation === null) {
            return [];
        }

        try {
            $structured = $this->memoryService->retrieveStructuredMemory($conversation, $query);
            if (empty($structured['long_term']['active_facts'])) {
                return [];
            }

            $candidates = [];
            foreach ($structured['long_term']['active_facts'] as $fact) {
                $relation = (string) ($fact['relation'] ?? '');
                $obj = (string) ($fact['object'] ?? '');
                if ($obj === '') {
                    continue;
                }

                $type = match (strtoupper($relation)) {
                    'INTERESTED_IN', 'PURCHASED', 'ORDERED_PRODUCT' => 'Product',
                    'DISCUSSED', 'HAS_LATEST_ORDER', 'PLACED_ORDER' => 'Order',
                    'PREFERS_SIZE', 'PREFERS_COLOR'                 => 'Preference',
                    'PREFERS'                                       => 'PaymentMethod',
                    default                                         => 'Entity',
                };

                $confidence = (float) ($fact['confidence'] ?? 0.85);
                $status = (string) ($fact['status'] ?? 'current');
                $score = $status === 'current' ? $confidence : max(0.40, $confidence - 0.25);

                $candidates[] = [
                    'type'   => $type,
                    'id'     => (string) ($fact['id'] ?? $obj),
                    'name'   => $obj,
                    'score'  => round($score, 2),
                    'status' => $status,
                ];
            }

            return $candidates;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<int, array> $candidates
     * @return array<int, array>
     */
    private function filterCandidatesByExpectedType(array $candidates, ?string $expectedType): array
    {
        if ($expectedType === null) {
            return $candidates;
        }

        return array_values(array_filter($candidates, function ($c) use ($expectedType) {
            $type = $c['type'] ?? '';

            return $type === $expectedType || ($expectedType === 'Order' && $type === 'Product');
        }));
    }

    /**
     * Evaluate candidates using Winner Threshold (>= 0.70) and Margin Check (>= 0.20).
     *
     * @param array<int, array{type: string, id?: string, name: string, score: float}> $candidates
     * @return array{status: string, winner: ?array, confidence: float, candidates: array}
     */
    private function evaluateCandidates(array $candidates): array
    {
        if (empty($candidates)) {
            return ['status' => 'unresolved', 'winner' => null, 'confidence' => 0.0, 'candidates' => []];
        }

        usort($candidates, fn($a, $b) => ($b['score'] <=> $a['score']));
        $winner = $candidates[0];

        if (count($candidates) === 1) {
            return $winner['score'] >= self::CONFIDENCE_THRESHOLD
                ? ['status' => 'resolved', 'winner' => $winner, 'confidence' => $winner['score'], 'candidates' => $candidates]
                : ['status' => 'unresolved', 'winner' => null, 'confidence' => $winner['score'], 'candidates' => $candidates];
        }

        $margin = round($winner['score'] - $candidates[1]['score'], 4);
        if ($winner['score'] >= self::CONFIDENCE_THRESHOLD && $margin >= self::WINNER_MARGIN) {
            return ['status' => 'resolved', 'winner' => $winner, 'confidence' => $winner['score'], 'candidates' => $candidates];
        }

        return ['status' => 'ambiguous', 'winner' => null, 'confidence' => $winner['score'], 'candidates' => $candidates];
    }

    /**
     * Attempt to resolve a pending clarification state using user's answer (Phase M4).
     */
    private function tryResolvePendingClarification(string $query, Conversation $conversation): ?ContextualResolutionResult
    {
        $pending = $conversation->metadata['pending_clarification'] ?? null;
        if (!is_array($pending) || empty($pending['candidates'])) {
            return null;
        }

        $candidates = $pending['candidates'];
        $qLower = mb_strtolower(trim($query));
        $matched = null;

        if (preg_match('/^(প্রথম|১ম|১\b|first|1st|first\s+one|1)\b/ui', $qLower)) {
            $matched = $candidates[0] ?? null;
        } elseif (preg_match('/^(দ্বিতীয়|২য়|২\b|second|2nd|second\s+one|2)\b/ui', $qLower)) {
            $matched = $candidates[1] ?? null;
        }

        if ($matched === null) {
            $queryClean = mb_strtolower(trim(str_replace('#', '', $query)));
            foreach ($candidates as $candidate) {
                $nameClean = mb_strtolower(trim(str_replace('#', '', (string) ($candidate['name'] ?? ''))));
                if ($nameClean !== '' && (str_contains($queryClean, $nameClean) || str_contains($nameClean, $queryClean))) {
                    $matched = $candidate;
                    break;
                }
            }
        }

        if ($matched === null) {
            return null;
        }

        $origQuery = (string) ($pending['original_query'] ?? '');
        $activeTopic = $pending['active_topic'] ?? null;
        $entityType = (string) ($matched['type'] ?? 'Entity');
        $resolvedQuery = $this->queryRewriter->substitutePronounWithEntity($origQuery, $matched['name'], $entityType, $activeTopic);

        $metadata = $conversation->metadata;
        unset($metadata['pending_clarification']);
        $metadata['uncertain_count'] = 0;
        $conversation->metadata = $metadata;
        if ($conversation->exists) {
            $conversation->save();
        }

        return new ContextualResolutionResult(
            rawQuery: $query,
            resolvedQuery: $resolvedQuery,
            activeTopic: $activeTopic ?? ($entityType === 'Order' ? 'Order_Tracking' : 'Product'),
            resolvedEntity: $matched,
            candidates: [$matched],
            confidence: 0.98,
            status: 'resolved',
            source: 'clarification_resolution',
            diagnostics: [
                'restored_from_pending_clarification' => true,
                'original_query'                     => $origQuery,
            ]
        );
    }
}
