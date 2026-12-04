<?php

declare(strict_types=1);

namespace App\AI\Support;

use Carbon\Carbon;

class AnalyticsDatePeriodResolver
{
    /**
     * Resolve start and end dates from structured arguments and/or natural language query.
     *
     * @param array<string, mixed> $arguments
     * @param string|null $fallbackQuery
     * @param string $timezone
     * @return array{0: Carbon|null, 1: Carbon|null, 2: string} [startDate, endDate, periodLabel]
     */
    public static function resolve(
        array $arguments = [],
        ?string $fallbackQuery = null,
        string $timezone = 'Asia/Dhaka'
    ): array {
        $rawStart = $arguments['start_date'] ?? $arguments['date_from'] ?? null;
        $rawEnd = $arguments['end_date'] ?? $arguments['date_to'] ?? null;

        $hasExplicitStart = ($rawStart !== null && trim((string) $rawStart) !== '');
        $hasExplicitEnd = ($rawEnd !== null && trim((string) $rawEnd) !== '');

        if ($hasExplicitStart || $hasExplicitEnd) {
            $start = null;
            $end = null;

            if ($hasExplicitStart) {
                try {
                    $start = Carbon::parse((string) $rawStart, $timezone)->startOfDay();
                } catch (\Throwable $e) {
                    throw new \InvalidArgumentException("Invalid date format provided for start date: '{$rawStart}'. Expected format is 'YYYY-MM-DD'.", 0, $e);
                }
            }

            if ($hasExplicitEnd) {
                try {
                    $end = Carbon::parse((string) $rawEnd, $timezone)->endOfDay();
                } catch (\Throwable $e) {
                    throw new \InvalidArgumentException("Invalid date format provided for end date: '{$rawEnd}'. Expected format is 'YYYY-MM-DD'.", 0, $e);
                }
            }

            $now = Carbon::now($timezone);
            $startObj = $start ?? $now->copy()->subDays(29)->startOfDay();
            $endObj = $end ?? $now->copy()->endOfDay();

            return [$startObj, $endObj, "{$startObj->toDateString()} থেকে {$endObj->toDateString()}"];
        }

        // 2. Explicit period key in arguments
        $periodArg = strtolower(trim((string) ($arguments['period'] ?? '')));

        // 3. Natural Language Query Inspection
        $query = trim((string) ($arguments['query'] ?? $arguments['question'] ?? $fallbackQuery ?? ''));
        $lower = mb_strtolower($query);

        $now = Carbon::now($timezone);

        // A. TODAY
        if ($periodArg === 'today' || preg_match('/(?:আজকে|আজকের|আজ\b|today|current\s*day)/ui', $lower)) {
            $today = $now->copy()->startOfDay();
            return [$today, $today->copy()->endOfDay(), 'আজকের (' . $today->toDateString() . ')'];
        }

        // B. YESTERDAY
        if ($periodArg === 'yesterday' || preg_match('/(?:গতকাল|গতকালের|yesterday)/ui', $lower)) {
            $yesterday = $now->copy()->subDay()->startOfDay();
            return [$yesterday, $yesterday->copy()->endOfDay(), 'গতকালের (' . $yesterday->toDateString() . ')'];
        }

        // C. THIS WEEK (Monday/Start of week to Today)
        if ($periodArg === 'this_week' || preg_match('/(?:এই\s*সপ্তাহ|চলতি\s*সপ্তাহ|this\s*week)/ui', $lower)) {
            $startWeek = $now->copy()->startOfWeek();
            return [$startWeek, $now->copy()->endOfDay(), 'এই সপ্তাহের (' . $startWeek->toDateString() . ' থেকে ' . $now->toDateString() . ')'];
        }

        // D. LAST 7 DAYS
        if ($periodArg === 'last_7_days' || preg_match('/(?:গত\s*৭\s*দিন|গত\s*7\s*দিন|last\s*7\s*days)/ui', $lower)) {
            $start7 = $now->copy()->subDays(6)->startOfDay();
            return [$start7, $now->copy()->endOfDay(), 'গত ৭ দিনের (' . $start7->toDateString() . ' থেকে ' . $now->toDateString() . ')'];
        }

        // E. THIS MONTH (1st of month to Today)
        if ($periodArg === 'this_month' || preg_match('/(?:এই\s*মাস|চলতি\s*মাস|this\s*month)/ui', $lower)) {
            $startMonth = $now->copy()->startOfMonth();
            return [$startMonth, $now->copy()->endOfDay(), 'এই মাসের (' . $startMonth->toDateString() . ' থেকে ' . $now->toDateString() . ')'];
        }

        // F. LAST MONTH (Full previous month)
        if ($periodArg === 'last_month' || preg_match('/(?:গত\s*মাস|last\s*month)/ui', $lower)) {
            $lastMonthStart = $now->copy()->subMonth()->startOfMonth();
            $lastMonthEnd = $now->copy()->subMonth()->endOfMonth();
            return [$lastMonthStart, $lastMonthEnd, 'গত মাসের (' . $lastMonthStart->toDateString() . ' থেকে ' . $lastMonthEnd->toDateString() . ')'];
        }

        // G. THIS YEAR (1st of Jan to Today)
        if ($periodArg === 'this_year' || preg_match('/(?:এই\s*বছর|চলতি\s*বছর|this\s*year)/ui', $lower)) {
            $startYear = $now->copy()->startOfYear();
            return [$startYear, $now->copy()->endOfDay(), 'এই বছরের (' . $startYear->toDateString() . ' থেকে ' . $now->toDateString() . ')'];
        }

        // H. ALL TIME
        if ($periodArg === 'all_time' || preg_match('/(?:সব\s*সময়|সবসময়|সর্বকাল|all\s*time|so\s*far|all\s*orders)/ui', $lower)) {
            return [null, null, 'সর্বমোট (All Time)'];
        }

        // H.5 Specific Dates, Explicit Date Ranges & Named Months (Bangla + English)
        if ($lower !== '' && empty($arguments['start_date'])) {
            $parsedNaturalRange = self::parseNaturalBanglaOrEnglishDates($lower, $now, $timezone);
            if ($parsedNaturalRange !== null) {
                return $parsedNaturalRange;
            }
        }

        // I. Single explicit start_date without end_date
        if (!empty($arguments['start_date'])) {
            try {
                $start = Carbon::parse((string) $arguments['start_date'], $timezone)->startOfDay();
                $end = !empty($arguments['end_date'])
                    ? Carbon::parse((string) $arguments['end_date'], $timezone)->endOfDay()
                    : $now->copy()->endOfDay();
                return [$start, $end, "{$start->toDateString()} থেকে {$end->toDateString()}"];
            } catch (\Throwable) {
                // fall through to default
            }
        }

        // J. Default: Last 30 Days
        $defaultStart = $now->copy()->subDays(29)->startOfDay();
        return [$defaultStart, $now->copy()->endOfDay(), "গত ৩০ দিনের ({$defaultStart->toDateString()} থেকে {$now->toDateString()})"];
    }

    /**
     * Parse explicit dates ("২৫ নভেম্বর", "25 November"), ranges ("১ ডিসেম্বর থেকে ৪ ডিসেম্বর"), or named months ("নভেম্বর মাস").
     *
     * @return array{0: Carbon, 1: Carbon, 2: string}|null
     */
    private static function parseNaturalBanglaOrEnglishDates(string $lower, Carbon $now, string $timezone): ?array
    {
        $normalized = strtr($lower, [
            '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
        ]);

        $monthMap = [
            'জানুয়ারি' => 1, 'জানুয়ারি' => 1, 'january' => 1, 'jan' => 1,
            'ফেব্রুয়ারি' => 2, 'ফেব্রুয়ারি' => 2, 'february' => 2, 'feb' => 2,
            'মার্চ' => 3, 'march' => 3, 'mar' => 3,
            'এপ্রিল' => 4, 'april' => 4, 'apr' => 4,
            'মে' => 5, 'may' => 5,
            'জুন' => 6, 'june' => 6, 'jun' => 6,
            'জুলাই' => 7, 'july' => 7, 'jul' => 7,
            'আগস্ট' => 8, 'august' => 8, 'aug' => 8,
            'সেপ্টেম্বর' => 9, 'september' => 9, 'sep' => 9, 'sept' => 9,
            'অক্টোবর' => 10, 'october' => 10, 'oct' => 10,
            'নভেম্বর' => 11, 'november' => 11, 'nov' => 11,
            'ডিসেম্বর' => 12, 'december' => 12, 'dec' => 12,
        ];

        $monthPattern = implode('|', array_map(fn (string $m) => preg_quote($m, '/'), array_keys($monthMap)));

        // 1. Explicit date range: "1 ডিসেম্বর থেকে 4 ডিসেম্বর" / "25 nov to 30 nov" / "2026-11-20 থেকে 2026-11-30"
        if (preg_match('/(\d{4}-\d{2}-\d{2})\s*(?:থেকে|to|\-)\s*(\d{4}-\d{2}-\d{2})/iu', $normalized, $isoRange)) {
            try {
                $s = Carbon::parse($isoRange[1], $timezone)->startOfDay();
                $e = Carbon::parse($isoRange[2], $timezone)->endOfDay();
                if ($s->lte($e)) {
                    return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
                }
            } catch (\Throwable) {}
        }

        if (preg_match("/(\\d{1,2})\\s*(?:st|nd|rd|th)?\\s+({$monthPattern})(?:ের|ে)?\\s*(?:থেকে|to|\\-)\\s*(\\d{1,2})\\s*(?:st|nd|rd|th)?\\s+({$monthPattern})/iu", $normalized, $rangeM)) {
            $d1 = (int) $rangeM[1];
            $m1 = $monthMap[mb_strtolower($rangeM[2])] ?? null;
            $d2 = (int) $rangeM[3];
            $m2 = $monthMap[mb_strtolower($rangeM[4])] ?? null;
            if ($m1 !== null && $m2 !== null) {
                $y1 = $m1 > $now->month ? $now->year - 1 : $now->year;
                $y2 = $m2 > $now->month ? $now->year - 1 : $now->year;
                try {
                    $s = Carbon::create($y1, $m1, $d1, 0, 0, 0, $timezone)->startOfDay();
                    $e = Carbon::create($y2, $m2, $d2, 23, 59, 59, $timezone)->endOfDay();
                    if ($s->lte($e)) {
                        return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
                    }
                } catch (\Throwable) {}
            }
        }

        // 2. Single explicit day + month: "25 নভেম্বর" / "25 november" / "november 25"
        if (preg_match("/(\\d{1,2})\\s*(?:st|nd|rd|th)?\\s+({$monthPattern})(?:ের|ে)?|\\b({$monthPattern})\\s+(\\d{1,2})(?:st|nd|rd|th)?\\b/iu", $normalized, $dayM)) {
            $day = ! empty($dayM[1]) ? (int) $dayM[1] : (int) ($dayM[4] ?? 0);
            $mName = ! empty($dayM[2]) ? $dayM[2] : ($dayM[3] ?? '');
            $month = $monthMap[mb_strtolower($mName)] ?? null;
            if ($month !== null && $day >= 1 && $day <= 31) {
                $year = $month > $now->month ? $now->year - 1 : $now->year;
                try {
                    $dt = Carbon::create($year, $month, $day, 0, 0, 0, $timezone);
                    return [$dt->copy()->startOfDay(), $dt->copy()->endOfDay(), $dt->toDateString()];
                } catch (\Throwable) {}
            }
        }

        // 3. Full named month: "নভেম্বর মাস" / "november sales" / "in may"
        if (preg_match("/(?:^|[\\s,])({$monthPattern})(?:\\s*(?:মাস(?:ের|ে)?|month))?(?:[\\s,?!।]|$)/iu", $normalized, $monOnly)) {
            $tokenLower = mb_strtolower($monOnly[1]);
            $isAmbiguousMay = ($tokenLower === 'may' && ! preg_match('/\b(?:month|in\s+may|for\s+may|may\s+(?:sales|revenue|profit|orders))\b/i', $normalized));
            $month = $isAmbiguousMay ? null : ($monthMap[$tokenLower] ?? null);
            if ($month !== null) {
                $year = $month > $now->month ? $now->year - 1 : $now->year;
                $s = Carbon::create($year, $month, 1, 0, 0, 0, $timezone)->startOfMonth();
                $e = $s->copy()->endOfMonth();
                return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
            }
        }

        return null;
    }
}
