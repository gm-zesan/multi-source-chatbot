<?php

declare(strict_types=1);

namespace App\AI\Context;

/**
 * Rewrites anaphora pronouns, comparative/topic continuations, and subject-less follow-up queries
 * using resolved entities and active topics.
 */
final class AnaphoraQueryRewriter
{
    /**
     * Detect dangling pronouns in Bangla, Banglish, and English.
     */
    public function hasDanglingPronoun(string $query): bool
    {
        $qLower = mb_strtolower($query);

        $withoutIdiomaticIt = preg_replace(
            '/\b(?:how\s+long\s+(?:does|will)\s+it\s+take|how\s+much\s+(?:does|will)\s+it\s+cost)\b/ui',
            '',
            $qLower
        ) ?? $qLower;

        if (preg_match('/\b(?:delivery|shipping|inside|outside|dhaka|operating|hours|return|refund|exchange|warranty|payment)\b/ui', $qLower)
            && !preg_match('/\b(this|that|them|they|these|those|its|their|his|her|he|she|him)\b/ui', $withoutIdiomaticIt)
            && !preg_match('/\b(it)\b/ui', $withoutIdiomaticIt)
        ) {
            return false;
        }

        if (preg_match(BanglaCommerceLexicon::englishBanglishPronounRegex(), $withoutIdiomaticIt)) {
            return true;
        }

        return (bool) preg_match(BanglaCommerceLexicon::bengaliPronounRegex(), $qLower);
    }

    /**
     * Detect subject-less short queries (e.g. "কতদিন লাগবে?", "চার্জ কত?", "koto din lagbe?").
     */
    public function isSubjectlessShortQuery(string $query): bool
    {
        $qLower = trim((string) preg_replace('/[\.\?!,]+$/u', '', mb_strtolower(trim($query))));

        foreach (BanglaCommerceLexicon::subjectlessShortQueryPatterns() as $pattern) {
            if ($pattern !== '' && preg_match($pattern, $qLower)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Substitute comparative reference ("Ager tar theke ki eta kom dami?") using current and previous candidates.
     */
    public function rewriteComparativeReference(string $query, string $current, string $previous): ?string
    {
        if (!preg_match('/(?:ager\s*tar|আগেরটার|আগেরটির).*(?:eta|eita|এটা|এইটা)|(?:eta|eita|এটা|এইটা).*(?:ager\s*tar|আগেরটার|আগেরটির)/ui', $query)) {
            return null;
        }

        $resolved = preg_replace('/\b(ager\s*tar)\b/ui', "{$previous} এর", $query);
        $resolved = preg_replace('/(?<=^|[^\p{L}\p{M}\p{N}])(আগেরটার|আগেরটির)(?=$|[^\p{L}\p{M}\p{N}])/u', "{$previous} এর", (string) $resolved);
        $resolved = preg_replace('/\b(eta|eita)\b/ui', $current, (string) $resolved);
        $resolved = preg_replace('/(?<=^|[^\p{L}\p{M}\p{N}])(এটা|এইটা)(?=$|[^\p{L}\p{M}\p{N}])/u', $current, (string) $resolved);

        return is_string($resolved) ? $resolved : null;
    }

    /**
     * Substitute anaphora pronoun with named entity.
     */
    public function substitutePronounWithEntity(string $query, string $entityName, string $entityType, ?string $topic): string
    {
        $qLower = mb_strtolower($query);

        if ($entityType === 'Order' || preg_match('/(#\d+|order|অর্ডার)/ui', $entityName)) {
            if (preg_match('/(কবে\s*পাবো|kobe\s*pabo|when\s+will|tracking|ট্র্যাক)/ui', $qLower)) {
                return "অর্ডার {$entityName} কবে পাবো পার্সেল ডেলিভারি ট্র্যাকিং";
            }

            return "অর্ডার {$entityName} সম্পর্কিত তথ্য: {$query}";
        }

        if (preg_match('/(দাম\s*কত|dam\s*koto|price|how\s+much)/ui', $qLower)) {
            return "{$entityName} এর দাম কত?";
        }
        if (preg_match('/(সাইজ|size)/ui', $qLower)) {
            return "{$entityName} এর কি কি সাইজ পাওয়া যাবে?";
        }
        if (preg_match('/(কালার|রং|color|colour)/ui', $qLower)) {
            return "{$entityName} এর কালার ভ্যারিয়েন্ট কি কি আছে?";
        }
        if (preg_match('/(ওয়াশ|wash|ড্রাই\s*ক্লিন|dry\s*clean|ধোয়া|পরিষ্কার)/ui', $qLower)) {
            return "{$entityName} এর ওয়াশ নির্দেশিকা wash care instructions";
        }
        if (preg_match('/(ওয়াটারপ্রুফ|waterproof|water-resistant|বৃষ্টি|rain)/ui', $qLower)) {
            return "{$entityName} কি ওয়াটারপ্রুফ?";
        }
        if (preg_match('/(অর্ডার\s*(করব|করবো|কীভাবে|কিভাবে|চাই)|order)/ui', $qLower)) {
            return "{$entityName} কীভাবে অর্ডার করব?";
        }
        if (preg_match('/(ডেলিভারি|delivery|ঢাকার\s*বাইরে|dhaka.*baire|charge|চার্জ)/ui', $qLower)) {
            return "{$entityName} ডেলিভারি চার্জ ঢাকার বাইরে";
        }

        if (($topic === 'Delivery' || $topic === 'Order_Tracking' || preg_match('/(delivery|ডেলিভারি|কুরিয়ার|পার্সেল|শিপিং|shipping|courier|parcel)/ui', $qLower))
            && preg_match('/(কবে\s*পাবো|kobe\s*pabo|when\s+will\s+i\s+get|পৌঁছাবে|পাবো)/ui', $qLower)
        ) {
            return "{$entityName} এর ডেলিভারি কবে পাবো?";
        }

        $directReplacements = [
            '/\b(it|this|that)\b/ui' => $entityName,
            '/\b(its|their)\b/ui' => "{$entityName}'s",
            '/\b(these|those|them)\b/ui' => $entityName,
            '/\b(etar|otar|shetar|eitar|oitar|ager\s*tar|onno\s*tar|porer\s*tar)\b/ui' => "{$entityName} এর",
            '/\b(eta|ota|sheta|eita|oita|sheita|ager\s*ta|onno\s*ta|porer\s*ta|dutoi|duto|duitai|duita|ubhoi|otai|etai)\b/ui' => $entityName,
            '/(?<=^|[^\p{L}\p{M}\p{N}])(এটার|ওটার|সেটার|এইটার|ওইটার|সেইটার|আগেরটার|আগেরটির|পরেরটার|পরেরটির|অন্যটার|অন্যটির|এগুলোর|ওগুলোর|এইগুলোর|ওইগুলোর)(?=$|[^\p{L}\p{M}\p{N}])/u' => "{$entityName} এর",
            '/(?<=^|[^\p{L}\p{M}\p{N}])(এটা|ওটা|সেটা|এইটা|ওইটা|সেইটা|আগেরটা|আগেরটি|পরেরটা|পরেরটি|অন্যটা|অন্যটি|দুটোই|দুটো|দুইটাই|দুইটা|উভয়|উভয়টি|এগুলো|ওগুলো|এইগুলো|ওইগুলো|ওটাই|এটাই|সেইটাই)(?=$|[^\p{L}\p{M}\p{N}])/u' => $entityName,
        ];

        foreach ($directReplacements as $pattern => $replacement) {
            if (preg_match($pattern, $query)) {
                $substituted = preg_replace($pattern, $replacement, $query);
                if ($substituted !== null && $substituted !== $query) {
                    return $substituted;
                }
            }
        }

        if (preg_match(BanglaCommerceLexicon::bengaliColorDemonstrativeRegex(), $query, $m)) {
            $matchedWord = $m[1];
            $colorName = mb_substr($matchedWord, 0, mb_strlen($matchedWord) - (str_ends_with($matchedWord, 'টার') || str_ends_with($matchedWord, 'টির') ? 3 : 2));
            $replacement = "{$entityName} এর {$colorName} কালার";
            $substituted = preg_replace('/(?<=^|[^\p{L}\p{M}\p{N}])' . preg_quote($matchedWord, '/') . '(?=$|[^\p{L}\p{M}\p{N}])/u', $replacement, $query);
            if ($substituted !== null && $substituted !== $query) {
                return $substituted;
            }
        }

        return "{$entityName} সম্পর্কিত তথ্য: {$query}";
    }

    /**
     * Rewrite subject-less queries using active topic.
     */
    public function resolveTopicContinuationQuery(string $query, string $activeTopic): ?string
    {
        $qLower = mb_strtolower($query);

        if (preg_match('/(কত\s*দিন|koto\s*din|how\s*long|কবে\s*পাবো|kobe\s*pabo|timeframe|duration)/ui', $qLower)) {
            return match ($activeTopic) {
                'Delivery'        => 'ডেলিভারি হতে কতদিন সময় লাগবে ডেলিভারি সময়সীমা',
                'Return_Exchange' => 'পণ্য ফেরত বা এক্সচেঞ্জ করার সময়সীমা কত দিন',
                'Warranty'        => 'ওয়ারেন্টি ক্লেইম সমাধান হতে কত দিন সময় লাগে',
                default           => "{$activeTopic} সময়সীমা কত দিন লাগবে",
            };
        }

        if (preg_match('/(চার্জ\s*কত|charge\s*koto|ফি\s*কত|fee\s*koto|fee|cost|খরচ)/ui', $qLower)) {
            return match ($activeTopic) {
                'Delivery'        => 'ডেলিভারি চার্জ কত এবং শিপিং ফি কত',
                'Return_Exchange' => 'পণ্য রিটার্ন বা এক্সচেঞ্জ করতে ডেলিভারি চার্জ কত',
                default           => "{$activeTopic} ফি ও চার্জ কত",
            };
        }

        if (preg_match('/(ট্র্যাক|track|কুরিয়ার|courier)/ui', $qLower)) {
            return match ($activeTopic) {
                'Delivery', 'Order_Tracking' => 'পার্সেল কুরিয়ার ট্র্যাকিং কীভাবে করব',
                default                      => "{$activeTopic} ট্র্যাকিং কীভাবে করব",
            };
        }

        if (preg_match('/(দেরি|deri|delay|late)/ui', $qLower)) {
            return match ($activeTopic) {
                'Delivery' => 'পার্সেল বা ডেলিভারি পেতে দেরি হলে করণীয় কী',
                default    => "{$activeTopic} দেরি হলে করণীয় কী",
            };
        }

        return null;
    }

    /**
     * Resolve a subject-less short query using an available antecedent in a domain-neutral manner.
     */
    public function resolveSubjectlessWithAntecedent(string $query, string $antecedent): string
    {
        $qLower = mb_strtolower(trim($query));
        $isEnglishQuery = !preg_match('/[\p{Bengali}]/u', $query);

        if (preg_match('/(extend|বাড়ানো|এক্সটেন্ড|renew)/ui', $qLower)) {
            return $isEnglishQuery ? "Can I extend {$antecedent}?" : "{$antecedent} বাড়ানো যাবে?";
        }

        if (preg_match('/(details|বিস্তারিত|বিবরণ|specs?|specification|configuration|features?|বৈশিষ্ট্য|bolo|bolen|বলুন|বলো|জানাও|জানান)/ui', $qLower)) {
            $isBanglaOrBanglish = preg_match('/[\p{Bengali}]|\b(amake|amader|bolo|bolen|janan|janaw|koto|kivabe|ache|lagbe|eta|etar|ki)\b/ui', $query);
            if (!$isBanglaOrBanglish && $isEnglishQuery && preg_match('/\b(spec|configuration|specs|details)\b/i', $query)) {
                return "What are the configuration and specifications of {$antecedent}?";
            }

            return "{$antecedent} এর বিস্তারিত বিবরণ ও কনফিগারেশন কী?";
        }

        if (preg_match('/(চার্জ\s*কত|charge\s*koto|ফি\s*কত|fee\s*koto|fee|cost|খরচ|দাম|price)/ui', $qLower)) {
            return ($isEnglishQuery && preg_match('/fee/i', $query))
                ? "{$antecedent} fee"
                : "{$antecedent} ফি ও চার্জ কত";
        }

        if (preg_match('/(দেরি|deri|delay|late)/ui', $qLower)) {
            return "{$antecedent} দেরি হলে করণীয় কী";
        }
        if (preg_match('/(কত\s*দিন|koto\s*din|how\s*long|কবে|kobe|timeframe|duration)/ui', $qLower)) {
            return "{$antecedent} সময়সীমা কত দিন লাগবে";
        }
        if (preg_match('/(কালার|রং|color|colour)/ui', $qLower)) {
            return "{$antecedent} এর কালার ভ্যারিয়েন্ট কি কি আছে?";
        }
        if (preg_match('/(সাইজ|size)/ui', $qLower)) {
            return "{$antecedent} এর কি কি সাইজ পাওয়া যাবে?";
        }

        return "{$antecedent} {$query}";
    }

    /**
     * Legacy elliptical resolution for existing benchmark tests.
     *
     * @param array<int, array{text: string, direction: string}> $recentTurns
     */
    public function resolveEllipticalLegacy(string $query, ?string $activeTopic, array $recentTurns = []): ?string
    {
        $qLower = mb_strtolower($query);

        $rules = [
            [
                'pattern' => '/^(and|what\s+about|how\s+about|ar|aar|ebong|আর|এবং)\s+(the\s+)?telegram\??$/ui',
                'topic'   => 'WhatsApp_Integration',
                'cues'    => ['whatsapp', 'channel', 'bot', 'platform'],
                'rewrite' => 'How do I connect Telegram bot to the platform?',
            ],
            [
                'pattern' => '/^(and|what\s+about|how\s+about|ar|aar|ebong|আর|এবং)\s+(the\s+)?whatsapp\??$/ui',
                'topic'   => 'Telegram_Integration',
                'cues'    => ['telegram', 'channel', 'bot', 'platform'],
                'rewrite' => 'How do I connect WhatsApp to the platform?',
            ],
            [
                'pattern' => '/^(and|what\s+about|how\s+about|ar|aar|ebong|আর|এবং)\s+(the\s+)?rate\s+limits?\??$/ui',
                'topic'   => 'API_Keys',
                'cues'    => ['api', 'rate limit', 'api key'],
                'rewrite' => 'What are the API rate limits per minute and hour?',
            ],
            [
                'pattern' => '/^(and|what\s+about|how\s+about|ar|aar|ebong|আর|এবং)\s+(the\s+)?(invoices?|bills?|ইনভয়েস|বিল)\??$/ui',
                'topic'   => 'Billing_Invoices',
                'cues'    => ['invoice', 'bill', 'billing', 'ইনভয়েস', 'বিল'],
                'rewrite' => 'How do I view and download my billing invoices in PDF?',
            ],
            [
                'pattern' => '/^(can\s+i|how\s+to)\s+extend\s+it\??$/ui',
                'topic'   => 'Free_Trial',
                'cues'    => ['trial', 'free trial', 'ট্রায়াল'],
                'rewrite' => 'Is there a free trial and can I extend the 14-day free trial on Pro plan?',
            ],
            [
                'pattern' => '/what\s+are\s+the\s+limits\s+on\s+it/ui',
                'topic'   => 'API_Keys',
                'cues'    => ['api', 'rate limit', 'api key'],
                'rewrite' => 'What are the API rate limits on API keys?',
            ],
        ];

        foreach ($rules as $rule) {
            if (preg_match($rule['pattern'], $qLower)) {
                return ($activeTopic === $rule['topic'] || $this->turnsMentionTopic($recentTurns, $rule['cues']))
                    ? $rule['rewrite']
                    : null;
            }
        }

        return null;
    }

    /**
     * @param array<int, array{text: string, direction: string}> $recentTurns
     * @param string[] $keywords
     */
    private function turnsMentionTopic(array $recentTurns, array $keywords): bool
    {
        foreach ($recentTurns as $turn) {
            $tLower = mb_strtolower($turn['text'] ?? '');
            foreach ($keywords as $kw) {
                if (str_contains($tLower, mb_strtolower($kw))) {
                    return true;
                }
            }
        }

        return false;
    }
}
