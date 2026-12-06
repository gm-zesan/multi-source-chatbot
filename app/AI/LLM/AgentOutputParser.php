<?php

declare(strict_types=1);

namespace App\AI\LLM;

/**
 * Stateless parser for unpacking structured JSON / Markdown-fenced LLM agent replies
 * and stripping reasoning tags or rogue JSON fragments safely.
 */
final class AgentOutputParser
{
    /**
     * @return array{answer: string, citations: array<int, mixed>, proposed_follow_up: ?string, follow_up_type: ?string}
     */
    public static function parse(string $rawOutput): array
    {
        $clean = trim($rawOutput);
        $clean = preg_replace('/<think>.*?<\/think>\s*/is', '', $clean) ?? $clean;
        $clean = trim($clean);

        // 1. Direct full JSON decode
        $decoded = json_decode($clean, true);
        if (is_array($decoded) && isset($decoded['answer'])) {
            $ans = preg_replace('/\{[\s\S]*?"(?:proposed_follow_up|follow_up_type)"[\s\S]*?\}/u', '', (string) $decoded['answer']);
            return [
                'answer'             => trim((string) $ans),
                'citations'          => isset($decoded['citations']) && is_array($decoded['citations']) ? array_values(array_filter($decoded['citations'])) : [],
                'proposed_follow_up' => ! empty($decoded['proposed_follow_up']) ? trim((string) $decoded['proposed_follow_up']) : null,
                'follow_up_type'     => ! empty($decoded['follow_up_type']) ? trim((string) $decoded['follow_up_type']) : null,
            ];
        }

        // 2. Markdown code fences ```json ... ```
        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/s', $clean, $matches)) {
            $fenceDecoded = json_decode($matches[1], true);
            if (is_array($fenceDecoded)) {
                $rawAns = isset($fenceDecoded['answer'])
                    ? (string) $fenceDecoded['answer']
                    : (string) str_replace($matches[0], '', $clean);
                $ans = preg_replace('/\{[\s\S]*?"(?:proposed_follow_up|follow_up_type)"[\s\S]*?\}/u', '', $rawAns);
                return [
                    'answer'             => trim((string) $ans),
                    'citations'          => isset($fenceDecoded['citations']) && is_array($fenceDecoded['citations']) ? array_values(array_filter($fenceDecoded['citations'])) : [],
                    'proposed_follow_up' => ! empty($fenceDecoded['proposed_follow_up']) ? trim((string) $fenceDecoded['proposed_follow_up']) : null,
                    'follow_up_type'     => ! empty($fenceDecoded['follow_up_type']) ? trim((string) $fenceDecoded['follow_up_type']) : null,
                ];
            }
        }

        // 3. Embedded or trailing JSON block {...}
        if (preg_match('/(\{[\s\S]*\})/s', $clean, $matches)) {
            $blockDecoded = json_decode($matches[1], true);
            if (is_array($blockDecoded)) {
                $rawAns = isset($blockDecoded['answer'])
                    ? (string) $blockDecoded['answer']
                    : (string) str_replace($matches[1], '', $clean);
                $ans = preg_replace('/\{[\s\S]*?"(?:proposed_follow_up|follow_up_type)"[\s\S]*?\}/u', '', $rawAns);
                return [
                    'answer'             => trim((string) $ans),
                    'citations'          => isset($blockDecoded['citations']) && is_array($blockDecoded['citations']) ? array_values(array_filter($blockDecoded['citations'])) : [],
                    'proposed_follow_up' => ! empty($blockDecoded['proposed_follow_up']) ? trim((string) $blockDecoded['proposed_follow_up']) : null,
                    'follow_up_type'     => ! empty($blockDecoded['follow_up_type']) ? trim((string) $blockDecoded['follow_up_type']) : null,
                ];
            }
        }

        // 4. Safe fallback: Strip any rogue trailing json fragments and return clean text
        $sanitized = preg_replace('/\{[\s\S]*?"(?:proposed_follow_up|follow_up_type)"[\s\S]*?\}/u', '', $clean);
        return [
            'answer'             => trim((string) $sanitized),
            'citations'          => [],
            'proposed_follow_up' => null,
            'follow_up_type'     => null,
        ];
    }
}
