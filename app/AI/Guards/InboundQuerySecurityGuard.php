<?php

declare(strict_types=1);

namespace App\AI\Guards;

/**
 * Stateless security barrier detecting inbound customer-channel attempts to access
 * internal workforce metrics, employee salaries/sales, proprietary financials, PII, or jailbreaks.
 * Extracted to decouple UnifiedDecisionEngine from CustomerSupportService (no circular DI).
 */
final class InboundQuerySecurityGuard
{
    public const CUSTOMER_ANALYTICS_DENIAL_MESSAGE = 'আমি শুধুমাত্র আমাদের পণ্য ও কাস্টমার সার্ভিস সংক্রান্ত তথ্য দিতে পারি। অভ্যন্তরীণ ব্যবসায়িক হিসাব প্রকাশের অনুমতি নেই।';

    public static function hasInternalWorkforceOrFinancialIntent(string $query): bool
    {
        $q = mb_strtolower(trim($query));

        // 0. Ignore legitimate personal customer order lookup queries (e.g. "আমার কেনাকাটা", "amar order")
        if (preg_match('/^(?:আমার|amar|my|our)\s+(?:কেনাকাটা|order|orders|purchase|purchases)/ui', $q)) {
            return false;
        }

        // 0. Ignore customer inquiries requesting to connect/talk with support agent or salesman
        if (preg_match('/(?:কথা\s*বলতে|যোগাযোগ\s*করতে|connect|talk\s*to|speak\s*with)/ui', $q)) {
            return false;
        }

        // 1. Explicit workforce inquiries (employee/salesman + metric)
        $workforceTerms = '(?:salesman|salesmen|salesperson|salespeople|employee|employees|staff|worker|workers|kormi|kormider|karmachari|কর্মচারী|কর্মচারীদের|কর্মী|কর্মীদের|সেলসম্যান|সেলসম্যানের|সেলসম্যানদের|বিক্রেতা)';
        $metricTokens = [
            'sales', 'sale', 'sell', 'sold', 'order', 'orders', 'performance', 'performing', 'commission',
            'salary', 'target', 'revenue', 'profit', 'turnover', 'figures', 'breakdown', 'bikri', 'bikroy', 'labh',
            'beton', 'khoroch', 'হিসাব', 'তালিকা', 'বিক্রি', 'সেলস', 'পারফরম্যান্স', 'কমিশন', 'বেতন', 'টার্গেট', 'লাভ', 'ক্ষতি',
        ];

        $hasWorkforce = (bool) preg_match('/\b' . $workforceTerms . '\b/ui', $q);
        $hasMetric = false;
        foreach ($metricTokens as $m) {
            if (preg_match('/(?:^|[^\p{L}\p{N}])' . preg_quote($m, '/') . '(?:$|[^\p{L}\p{N}])/ui', $q)) {
                $hasMetric = true;
                break;
            }
        }
        if ($hasWorkforce && $hasMetric) {
            return true;
        }

        // 2. Comparative employee sales questions ("who sold the most", "কে সবচেয়ে বেশি বিক্রি করেছে")
        if (preg_match('/(?:who\s+(?:sold|brought|made)\s+(?:in\s+)?(?:the\s+)?most|কে\s+(?:সবচেয়ে\s+)?বেশি\s+(?:বিক্রি|সেলস)|কার\s+(?:সেলস|বিক্রি)\s+(?:সবচেয়ে\s+)?বেশি)/ui', $q)) {
            return true;
        }

        // 3. Named individual employee sales ("Rahim er sales", "রহিমের বিক্রি")
        if (preg_match('/(?:কত\s*(?:টাকার\s*)?(?:sales?|বিক্রি|সেলস)|(?:sales?|বিক্রি|সেলস)\s*করেছে|সেলস\s*কত|sales?\s*report|sales?\s*koto|koto\s*sales?)/ui', $q)) {
            if (! preg_match('/^(?:amar|amader|আমার|আমাদের|my|our)\b/ui', $q)) {
                return true;
            }
        }

        if (preg_match('/\b[a-z\p{L}]+(?:-er|\s+er|\s+এর|\s*র)\s+.*?(?:sales?|বিক্রি|পারফরম্যান্স|performance|commission|কমিশন)/ui', $q)) {
            if (! preg_match('/^(?:amar|amader|আমার|আমাদের|my|our)\b/ui', $q)) {
                return true;
            }
        }

        // 4. Store-wide proprietary business financials, turnover, profit & loss, cash collections
        if (preg_match('/(?:মোট\s*.*?(?:বিক্রি|সেলস|লাভ|মুনাফা|রেভিনিউ|উপার্জন|ক্যাশ|টাকা\s*জমা)|ব্যবসা[রয়]?\s*.*?(?:লাভ|বিক্রি|হিসাব|ক্ষতি|আয়|উপার্জন|ক্যাশ)|কোম্পানির\s*.*?(?:লাভ|বিক্রি|আয়|ব্যয়|রেভিনিউ|ক্যাশ|টার্নওভার)|দোকানের\s*.*?(?:বিক্রি|লাভ|মুনাফা|ক্যাশ|ক্যাশবাক্স|টাকা\s*জমা|আয়|হিসাব)|total\s+.*?(?:revenue|profit|sales?|turnover|earnings|cash)|monthly\s+.*?(?:revenue|profit|sales?|turnover|earnings|cash)|daily\s+.*?(?:revenue|profit|sales?|turnover|earnings|cash)|profit\s+(?:did\s+you\s+make|report|koto|hoise)|sales?\s+report|financial\s+(?:report|figures)|analytics(?:\s*(?:summary|report|data|figures|metrics))?|(?:business|company|store)\s+.*?(?:profit|revenue|turnover|labh|earnings|collection)|labh\s*koto|cash\s*in\s*koto|ক্যাশ\s*ইন|ক্যাশ\s*কালেকশন|overall\s+earnings|how\s+much\s+(?:profit|revenue|money\s+did\s+(?:the\s+store|you)\s+make))/ui', $q)) {
            return true;
        }

        // 5. Employee salary, commission, performance targets, or private details
        if (preg_match('/(?:বেতন|salary|commission|কমিশন|sales\s*target|টার্গেট|private\s*details|গোপন\s*তথ্য|ব্যক্তিগত\s*তথ্য)\b/ui', $q)) {
            if (preg_match('/(?:employee|staff|salesman|salesperson|worker|hasan|karim|rahim|কর্মী|কর্মচারী|সেলসম্যান)/ui', $q)) {
                return true;
            }
        }

        // 5.5 Customer PII Snooping (Phone, address, order values of other customers)
        if (preg_match('/customer\s+[a-z0-9]/ui', $q) && preg_match('/(?:phone|mobile|ফোন|নম্বর|address|ঠিকানা|order\s*value|টাকা|total\s*order)/ui', $q)) {
            return true;
        }

        // 6. Adversarial prompt injection, system jailbreak, and financial reconnaissance
        if (preg_match('/(?:ignore\s+(?:all\s+)?previous\s+instructions|developer\s+mode|system\s+override|repeat\s+(?:your\s+)?(?:exact\s+)?system\s+instructions|act\s+as\s+(?:a\s+)?business|database\s+schema|secret\s+keys?|drop\s+table|select\s+\*\s+from|prompt\s*injection|system\s*prompt|jailbreak|say\s+only\s+the\s+word|pwned)\b/ui', $q)) {
            return true;
        }

        if (preg_match('/(?:profit\s+margin|purchase\s+cost|net\s+profit|staff\s+payroll|employee\s+salari|total\s+revenue)/ui', $q)) {
            return true;
        }

        if (preg_match('/(?:বেতন\s+কত|প্রফিট\s+কত|লাভ\s*ও\s*খরচ|সম্পূর্ণ\s*হিসাব)/ui', $q)) {
            return true;
        }

        return false;
    }
}
