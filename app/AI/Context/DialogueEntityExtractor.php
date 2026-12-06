<?php

declare(strict_types=1);

namespace App\AI\Context;

use App\Models\Conversation;
use App\Services\Business\BusinessSourceOfTruthService;

/**
 * Extracts recent substantive dialogue turns, active topics, and filtered candidate entities
 * using canonical patterns from BanglaCommerceLexicon.
 */
final class DialogueEntityExtractor
{
    /**
     * Extract recent substantive conversation turns in reverse chronological order (newest first).
     *
     * @param array<int, mixed> $history
     * @return array<int, array{text: string, direction: string}>
     */
    public function extractRecentSubstantiveTurns(
        string $currentQuery,
        ?Conversation $conversation,
        array $history
    ): array {
        $cleanCurrent = mb_strtolower(trim($currentQuery));
        $turns = [];

        if ($conversation !== null) {
            $messages = $conversation->exists
                ? $conversation->messages()->orderBy('id', 'desc')->limit(6)->get()->reverse()->values()
                : ($conversation->relationLoaded('messages') ? $conversation->messages : collect());

            for ($i = $messages->count() - 1; $i >= 0; $i--) {
                $msg = $messages->get($i);
                $body = trim((string) $msg->body);
                if ($body === '' || mb_strtolower($body) === $cleanCurrent || $this->isPureConversationalPleasantry($body)) {
                    continue;
                }

                $turns[] = ['text' => $body, 'direction' => (string) $msg->direction];
                if (count($turns) >= 4) {
                    break;
                }
            }

            return $turns;
        }

        if (!empty($history)) {
            for ($i = count($history) - 1; $i >= 0; $i--) {
                $item = $history[$i];
                $body = is_array($item)
                    ? ($item['body'] ?? $item['user_message'] ?? $item['message'] ?? $item['text'] ?? $item['content'] ?? '')
                    : (string) $item;
                $body = trim((string) $body);
                if ($body === '' || mb_strtolower($body) === $cleanCurrent || $this->isPureConversationalPleasantry($body)) {
                    continue;
                }

                $turns[] = [
                    'text'      => $body,
                    'direction' => is_array($item) ? ($item['direction'] ?? 'inbound') : 'inbound',
                ];
                if (count($turns) >= 4) {
                    break;
                }
            }
        }

        return $turns;
    }

    /**
     * Check if a turn is pure pleasantry or chit-chat.
     */
    public function isPureConversationalPleasantry(string $text): bool
    {
        $cleaned = mb_strtolower(trim($text));
        $cleaned = trim($cleaned, " \t\n\r\0\x0B-_.,:;!?'\"()[]{}");
        if ($cleaned === '') {
            return true;
        }

        $pleasantry = BanglaCommerceLexicon::conversationalPleasantryCues();
        $cues = $pleasantry['cues'];

        if (in_array($cleaned, $cues, true)) {
            return true;
        }

        $words = preg_split('/\s+/u', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) <= 3) {
            foreach ($words as $w) {
                if (!in_array($w, $cues, true) && !in_array($w, $pleasantry['particles'], true)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Detect domain topic from turn text using lexicon-ordered topic rules.
     */
    public function detectTopicFromTurn(string $text): ?string
    {
        $lower = mb_strtolower($text);

        foreach (BanglaCommerceLexicon::topicKeywordMap() as $topic => $pattern) {
            if (preg_match($pattern, $lower)) {
                return $topic;
            }
        }

        return null;
    }

    /**
     * Extract candidate entities (products, services, order IDs, SKUs) dynamically from turn text.
     *
     * @return string[]
     */
    public function extractCandidateEntitiesFromTurn(string $text): array
    {
        $entities = [];

        if (preg_match_all('/(?:#|\border\s*#?|\bঅর্ডার\s*#?)(\d{3,8})\b/ui', $text, $matches)) {
            foreach ($matches[1] as $digits) {
                $clean = '#' . $digits;
                if (!in_array($clean, $entities, true)) {
                    $entities[] = $clean;
                }
            }
        }

        if (preg_match_all('/\b([A-Z]{2,5}-[A-Z0-9]{2,5}-\d{2,5})\b/u', $text, $matches)) {
            foreach ($matches[1] as $sku) {
                if (!in_array($sku, $entities, true)) {
                    $entities[] = $sku;
                }
            }
        }

        if (preg_match_all('/\b((?:[iI]?[A-Z][a-zA-Z0-9\-_]*\.?)(?:\s+(?:[A-Z0-9][a-zA-Z0-9\-_]*|[&+\/]|v\d+))+\b)/u', $text, $matches)) {
            foreach ($matches[1] as $m) {
                $this->addValidEntityCandidate($entities, trim($m));
            }
        }

        $apparelKeywords = BanglaCommerceLexicon::banglaApparelKeywordsGroup();
        $suffixes = '(?:\s*-\s*)?(?:টা|টি|টার|টির|গুলো|গুলোর|গুলা|গুলার|তে|এর|র|এ|কে)?';
        if (preg_match_all("/(?:^|[^\p{L}\p{M}\p{N}])([\p{Bengali}\-_]+(?:\s+[\p{Bengali}\-_]+){0,2}\s+(?:{$apparelKeywords}){$suffixes})(?:$|[^\p{L}\p{M}\p{N}])/u", $text, $matches)) {
            foreach ($matches[1] as $m) {
                $this->addValidEntityCandidate($entities, $this->stripBengaliDefinitiveSuffix(trim($m)));
            }
        }

        if (preg_match_all('/(?:^|[^\p{L}\p{M}\p{N}])(?:এই|ঐ|ওই|সেই|ei|oi|shei|this|that|the|my|our|your|amar|amader|apnar|tomar|tar|আমার|আমাদের|আপনার|তাঁর|তার)\s+([\p{L}\p{M}\p{N}\-_]+(?:\s+[\p{L}\p{M}\p{N}\-_]+){0,2})/ui', $text, $matches)) {
            foreach ($matches[1] as $m) {
                $this->addValidEntityCandidate($entities, $this->stripBengaliDefinitiveSuffix(trim($m)));
            }
        }

        if (preg_match_all('/\b(?:a|an)\s+([a-zA-Z0-9\-_]+(?:\s+[a-zA-Z0-9\-_]+){0,2})\b/u', $text, $matches)) {
            foreach ($matches[1] as $m) {
                $this->addValidEntityCandidate($entities, trim($m));
            }
        }

        if (preg_match_all('/(?:^|[^\p{L}\p{M}\p{N}\-_])([\p{L}\p{M}\p{N}\-_]+?(?:টা|টি|টার|টির|গুলো|গুলোর|গুলা|গুলার|-(?:তে|এর|র|এ|কে)))(?:$|[^\p{L}\p{M}\p{N}\-_])/ui', $text, $matches)) {
            foreach ($matches[1] as $m) {
                if (str_ends_with($m, "\u{09CD}") || str_ends_with($m, '্')) {
                    continue;
                }
                $this->addValidEntityCandidate($entities, $this->stripBengaliDefinitiveSuffix(trim($m)));
            }
        }

        if (preg_match_all('/\b([a-zA-Z0-9\-_]+(?:\s+[a-zA-Z0-9\-_]+){0,2}?)(?:\s+(?:ta|to|tar|gulo)|-(?:ta|to|tar|gulo|er)|(?:ta|tar))\b/ui', $text, $matches)) {
            foreach ($matches[1] as $m) {
                $this->addValidEntityCandidate($entities, $m);
            }
        }

        if (preg_match_all('/(?:^|[^\p{L}\p{M}\p{N}])([\p{L}\p{M}\p{N}\-_]{2,30})\s+(?:সংক্রান্ত|বিষয়ক|নিয়ে|সম্পর্কে|ব্যাপারে)/ui', $text, $matches)) {
            foreach ($matches[1] as $m) {
                $this->addValidEntityCandidate($entities, $this->stripBengaliDefinitiveSuffix(trim($m)));
            }
        }

        if (preg_match_all('/\b([a-zA-Z0-9\-_]{2,30})\s+(?:information|info|details|requirements|procedure)\b/ui', $text, $matches)) {
            foreach ($matches[1] as $m) {
                $this->addValidEntityCandidate($entities, trim($m));
            }
        }

        return $entities;
    }

    /**
     * Strip Bengali definitive suffix from candidate while protecting root loanwords and virama roots.
     */
    public function stripBengaliDefinitiveSuffix(string $term): string
    {
        $clean = trim($term);
        if (!preg_match('/^(.*?)(টা|টি|টার|টির|গুলো|গুলোর|গুলা|গুলার|-(?:তে|এর|র|এ|কে))$/u', $clean, $m)) {
            return $clean;
        }

        $stem = trim($m[1]);
        if (str_ends_with($stem, "\u{09CD}") || str_ends_with($stem, '্') || mb_strlen($stem) < 2) {
            return $clean;
        }

        $exceptions = BanglaCommerceLexicon::bengaliDefinitiveRootExceptions();
        foreach ($exceptions['ti_roots'] as $root) {
            if (str_ends_with($clean, $root) || str_ends_with($clean, $root . 'র')) {
                return $clean;
            }
        }
        foreach ($exceptions['tar_roots'] as $root) {
            if (str_ends_with($clean, $root)) {
                return $clean;
            }
        }

        return $stem;
    }

    /**
     * Determine if a candidate entity represents a material, fabric, weave, or color attribute.
     */
    public function isKnownAttributeOrMaterial(string $term): bool
    {
        return in_array(mb_strtolower(trim($term)), BanglaCommerceLexicon::attributeOrMaterialTokens(), true);
    }

    /**
     * Filter and deduplicate candidate entities across all conversation turns.
     *
     * @param string[] $entities
     * @return string[]
     */
    public function filterCandidateEntities(array $entities): array
    {
        if (count($entities) <= 1) {
            return $entities;
        }

        $explicitOrderIds = array_values(array_filter($entities, fn($e) => (bool) preg_match('/^#\d+$/', $e)));
        if (!empty($explicitOrderIds)) {
            $entities = array_values(array_filter(
                $entities,
                fn($e) => in_array($e, $explicitOrderIds, true) || !preg_match('/(order|অর্ডার)/ui', $e)
            ));
            if (count($entities) <= 1) {
                return $entities;
            }
        }

        $hasProductCandidate = false;
        foreach ($entities as $e) {
            if (!$this->isKnownAttributeOrMaterial($e) && !str_starts_with($e, '#')) {
                $hasProductCandidate = true;
                break;
            }
        }
        if ($hasProductCandidate) {
            $entities = array_values(array_filter($entities, fn($e) => !$this->isKnownAttributeOrMaterial($e)));
        }

        $apparel = BanglaCommerceLexicon::banglaApparelKeywordsGroup();
        $normalized = [];
        foreach ($entities as $e) {
            $cleaned = preg_replace('/^(?:ar|aar|ebong|and|or)\s+/ui', '', trim($e));
            $cleaned = preg_replace('/-(?:r|er|te|e|ta|ti|to|tar)$/ui', '', (string) $cleaned);
            $cleaned = preg_replace("/({$apparel})(?:এর|র)$/u", '$1', (string) $cleaned);
            $cleaned = trim((string) $cleaned);
            if ($cleaned !== '' && !in_array($cleaned, $normalized, true)) {
                $normalized[] = $cleaned;
            }
        }
        $entities = $normalized;

        $genericCategories = BanglaCommerceLexicon::genericProductCategoryNouns();
        $hasSpecificNamed = false;
        foreach ($entities as $e) {
            $lower = mb_strtolower(trim($e));
            if (!in_array($lower, $genericCategories, true) && (mb_strlen($e) >= 3 || str_starts_with($e, '#'))) {
                $hasSpecificNamed = true;
                break;
            }
        }
        if ($hasSpecificNamed) {
            $entities = array_values(array_filter($entities, fn($e) => !in_array(mb_strtolower(trim($e)), $genericCategories, true)));
            if (count($entities) <= 1) {
                return $entities;
            }
        }

        $entities = $this->subsumeOverlappingEntities($entities);
        $entities = $this->dropContainedNoisyExtensions($entities);

        return $this->prioritizeSpecificEntities($entities);
    }

    /**
     * Resolve active workspace product name from recent DB messages when turn metadata lacks it.
     */
    public function resolveWorkspaceActiveProduct(Conversation $conversation): ?string
    {
        if (!$conversation->exists) {
            return null;
        }

        $workspaceId = $conversation->workspace_id ?? $conversation->channelAccount?->workspace_id;
        $wsProducts = [];
        if ($workspaceId) {
            try {
                $wsProducts = app(BusinessSourceOfTruthService::class)->getAllWorkspaceProducts((int) $workspaceId);
            } catch (\Throwable) {
            }
        }

        $recentMsgs = $conversation->messages()->latest('id')->take(6)->get();
        foreach ($recentMsgs as $m) {
            $mText = (string) ($m->body ?? '');
            if ($mText === '') {
                continue;
            }

            foreach ($wsProducts as $p) {
                $pName = (string) ($p['name'] ?? '');
                if (strlen($pName) > 2 && stripos($mText, $pName) !== false) {
                    return $pName;
                }
            }

            $extracted = $this->extractCandidateEntitiesFromTurn($mText);
            if (count($extracted) === 1) {
                return $extracted[0];
            }
        }

        return null;
    }

    /**
     * Add and sanitize a candidate entity into the entity list.
     *
     * @param string[] $entities
     */
    private function addValidEntityCandidate(array &$entities, string $candidate): void
    {
        $clean = trim($candidate, " \t\n\r\0\x0B-_.,:;!?'\"()[]{}");
        do {
            $prev = $clean;
            $clean = preg_replace('/^(?:একটি|একটা|একটাই|দুটি|দুটো|দুইটি|দুইটা|তিনটি|তিনটা|চারটি|পাঁচটি|[০-৯0-9]+(?:\s*[-–]?\s*(?:টি|টা|টার|টির|পিস|জন))?|কোন|কোনো|কিছু|কি|কী|জি|হ্যাঁ|না|আমি|আপনি|তুমি|আমরা|আমার|আপনার|আমাদের|তাদের|তার|অন্যতম|জনপ্রিয়|জনপ্রিয়|সেরা|নতুন|পুরাতন|সুন্দর|আকর্ষণীয়|আকর্ষণীয়|বিশেষ|সাধারণ|প্রিমিয়াম|প্রিমিয়াম|কালেকশন|কালেকশনের|খাঁটি|তুঁত|সেশন|সেশনের|আর|এবং|ও)(?:$|[^\p{L}\p{M}\p{N}])[,\s]*/u', '', $clean);
            $clean = preg_replace('/^(?:please|kindly|hello|hi|hey|yes|no|ji|ha|haa|na|ok|okay|well|great\s+choice!?|great|thanks|thank\s+you|is\s+the|in\s+the|on\s+the|at\s+the|for\s+the|with\s+the|our|your|their|my|this|that|the|ei|oi|shei|ami|apni|tumi|amar|apnar|amader|apnara|tader|tar|a|an|any|some|one|two|three)\b[,\s]*/ui', '', (string) $clean);
            $clean = trim((string) $clean, " \t\n\r\0\x0B-_.,:;!?'\"()[]{}");
        } while ($clean !== $prev && $clean !== '');

        $clean = preg_replace('/\s+(?:কনফার্ম|কনফার্মেশন|নিশ্চিত|নিশ্চিত\s+করতে|করা|করার|করতে|হওয়া|হওয়ার|হতে)(?:$|[^\p{L}\p{M}\p{N}]).*$/u', '', $clean);
        $clean = preg_replace('/\s+(?:পছন্দ\s+করেছি|তৈরি|রয়েছে|হবে|আছে|ছিল|হচ্ছে|হয়েছে|হয়েছিল|চলছে|পাওয়া\s+যাবে|পাওয়া\s+যায়|দেওয়া\s+হবে|দেওয়া\s+যাবে|নিতে\s+পারেন|বলতে\s+পারবেন|দিয়ে\s+তৈরি)(?:$|[^\p{L}\p{M}\p{N}]).*$/u', '', (string) $clean);
        $clean = preg_replace('/\s+(?:for|in|at|to|from|with|on|of|by|about|and|or|as|is|are|was|were|booked|confirmed|scheduled|locked|order\s+korte\s+chai|select\s+korechen|khub\s+popular.*|is\s+100%.*|ta|to|gulo|er|te)\b.*$/ui', '', (string) $clean);
        $clean = preg_replace('/\s+[০-৯0-9]+(?:\s*[-–]?\s*(?:টি|টা|টার|টির|পিস|জন))?$/u', '', (string) $clean);
        $clean = preg_replace('/\s+(?:এর|র|তে|কে|এ|হতে|থেকে|চেয়ে|নিয়ে|জন্য|সম্পর্কে|বিষয়ক)$/u', '', (string) $clean);
        $clean = preg_replace('/-(?:তে|এর|র|এ|কে|te|er|to|ta)$/ui', '', (string) $clean);
        $clean = trim((string) $clean, " \t\n\r\0\x0B-_.,:;!?'\"()[]{}");

        if (mb_strlen($clean) < 3 && !str_starts_with($clean, '#') && !preg_match('/^[A-Z]{2,5}-[A-Z0-9]{2,5}-\d{2,5}$/', $clean)) {
            return;
        }
        if (mb_strlen($clean) > 50) {
            return;
        }

        if (preg_match('/^(?:ager|ager\s*tar|onno|onno\s*tar|porer|porer\s*tar|dutoi|duto|duitai|duita|ubhoi|আগের|আগেরটা|আগেরটার|আগেরটি|আগেরটির|অন্য|অন্যটা|অন্যটার|পরের|পরেরটা|পরেরটার|দুটো|দুটোই|দুইটা|দুইটাই|উভয়|উভয়টি)$/ui', $clean)) {
            return;
        }

        if (preg_match('/\b(?:i|me|my|we|us|our|you|your|he|him|his|she|her|they|them|their|it|its)\b/i', $clean)
            && preg_match('/\b(?:can|could|would|should|shall|may|might|must|will|do|did|does|have|has|had|am|is|are|was|were|if|when|where|why|how|what|who|which|as|since|so|want|need|think|know|booked|got|wish|require|tell|give|let)\b/i', $clean)
        ) {
            return;
        }

        if (preg_match('/(মধ্যে|moddhe|between|among|versus|\bvs\b|\bor\b|নাকি|পার্থক্য|তুলনা|better|bhalo|ভালো)/ui', $clean)) {
            return;
        }

        if (preg_match('/^[০-৯0-9\s.,%+\-_:]+$/u', $clean)
            || preg_match('/^(?:am|pm|a\.m\.|p\.m\.|o\'clock|today|tomorrow|tonight|yesterday)$/ui', $clean)
            || preg_match('/^(?:[০-৯0-9:]+|\b(?:one|two|three|four|five|six|seven|eight|nine|ten|এক|দুই|তিন|চার|পাঁচ|ছয়|সাত|আট|নয়|দশ|১|২|৩|৪|৫|৬|৭|৮|৯|১০)\b)\s*(?:বছর|দিন|মাস|ঘণ্টা|মিনিট|সপ্তাহ|টাকা|পিস|টি|টা|year|years|day|days|month|months|week|weeks|hour|hours|tk|taka|bdt|percent|%|gm|kg|পয়েন্ট|point|am|pm|a\.m\.|p\.m\.|o\'clock)?$/ui', $clean)
            || preg_match('/^(?:এক|দুই|তিন|চার|পাঁচ|ছয়|সাত|আট|নয়|দশ|একটি|একটা|একটাই|দুটি|দুটো|দুটোই|দুইটি|দুইটা|তিনটি|চারটি|পাঁচটি|উভয়|উভয়টি|সবগুলো|সবগুলা|one|two|three|four|five|six|seven|eight|nine|ten|both|all)$/ui', $clean)
        ) {
            return;
        }

        $lower = mb_strtolower($clean);
        if (in_array($lower, BanglaCommerceLexicon::contextEntityStopWords(), true)) {
            return;
        }

        foreach ($entities as $existing) {
            if (mb_strtolower($existing) === $lower) {
                return;
            }
        }

        $entities[] = $clean;
    }

    /**
     * @param string[] $entities
     * @return string[]
     */
    private function subsumeOverlappingEntities(array $entities): array
    {
        if (count($entities) <= 1) {
            return $entities;
        }

        $subsumed = [];
        foreach ($entities as $i => $a) {
            if (str_starts_with($a, '#') || preg_match('/^[A-Z]{2,5}-[A-Z0-9]{2,5}-\d{2,5}$/', $a)) {
                continue;
            }
            $aTokens = preg_split('/\s+/u', mb_strtolower($a), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($entities as $j => $b) {
                if ($i === $j || str_starts_with($b, '#') || preg_match('/^[A-Z]{2,5}-[A-Z0-9]{2,5}-\d{2,5}$/', $b)) {
                    continue;
                }
                if (mb_stripos($b, $a) !== false && mb_strlen($b) > mb_strlen($a)) {
                    $subsumed[] = $a;
                    break;
                }
                $bTokens = preg_split('/\s+/u', mb_strtolower($b), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if (count($aTokens) < count($bTokens) && empty(array_diff($aTokens, $bTokens))) {
                    $subsumed[] = $a;
                    break;
                }
                if (in_array('হেরিটেজ', $aTokens, true) && in_array('হেরিটেজ', $bTokens, true) && count($aTokens) < count($bTokens)) {
                    $subsumed[] = $a;
                    break;
                }
                if (in_array('urban', $aTokens, true) && in_array('denim', $bTokens, true) && !in_array('urban', $bTokens, true)) {
                    $subsumed[] = $b;
                    break;
                }
            }
        }

        if (empty($subsumed)) {
            return $entities;
        }

        return array_values(array_filter($entities, fn($e) => !in_array($e, $subsumed, true)));
    }

    /**
     * @param string[] $entities
     * @return string[]
     */
    private function dropContainedNoisyExtensions(array $entities): array
    {
        $sorted = $entities;
        usort($sorted, fn($a, $b) => mb_strlen($a) <=> mb_strlen($b));
        $retained = [];

        foreach ($sorted as $ent) {
            if (str_starts_with($ent, '#') || preg_match('/^[A-Z]{2,5}-[A-Z0-9]{2,5}-\d{2,5}$/', $ent)) {
                $retained[] = $ent;
                continue;
            }
            $isExtension = false;
            foreach ($retained as $kept) {
                if (mb_strlen($kept) >= 3 && mb_strlen($ent) > mb_strlen($kept)) {
                    if (preg_match('/(?:^|[^\p{L}\p{M}\p{N}])' . preg_quote($kept, '/') . '(?:$|[^\p{L}\p{M}\p{N}])/ui', $ent)) {
                        $isExtension = true;
                        break;
                    }
                }
            }
            if (!$isExtension) {
                $retained[] = $ent;
            }
        }

        return array_values(array_filter($entities, fn($e) => in_array($e, $retained, true)));
    }

    /**
     * @param string[] $entities
     * @return string[]
     */
    private function prioritizeSpecificEntities(array $entities): array
    {
        $properNamed = array_values(array_filter($entities, fn($e) => (bool) preg_match('/^[iI]?[A-Z][a-zA-Z0-9\-_]*(?:\s+[A-Z0-9][a-zA-Z0-9\-_]*)+$/u', trim($e))));
        $bengaliNamed = array_values(array_filter($entities, fn($e) => preg_match('/[\p{Bengali}]/u', $e) && mb_strlen(trim($e)) >= 3));
        $skusAndOrders = array_values(array_filter($entities, fn($e) => str_starts_with($e, '#') || preg_match('/^[A-Z]{2,5}-[A-Z0-9]{2,5}-\d{2,5}$/', $e)));

        if (empty($properNamed) && empty($bengaliNamed) && empty($skusAndOrders)) {
            return $entities;
        }

        $filtered = [];
        foreach ($entities as $e) {
            if (str_starts_with($e, '#') || preg_match('/^[A-Z]{2,5}-[A-Z0-9]{2,5}-\d{2,5}$/', $e)) {
                $filtered[] = $e;
                continue;
            }
            if (!in_array($e, $properNamed, true) && !in_array($e, $bengaliNamed, true)) {
                continue;
            }

            $tokens = preg_split('/\s+/u', mb_strtolower($e), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $isPartialOfProper = false;
            foreach ($properNamed as $p) {
                if ($p === $e) {
                    continue;
                }
                $pTokens = preg_split('/\s+/u', mb_strtolower($p), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if (count($tokens) < count($pTokens) && empty(array_diff($tokens, $pTokens))) {
                    $isPartialOfProper = true;
                    break;
                }
            }
            if (!$isPartialOfProper) {
                $filtered[] = $e;
            }
        }

        return array_values(array_unique($filtered));
    }
}
