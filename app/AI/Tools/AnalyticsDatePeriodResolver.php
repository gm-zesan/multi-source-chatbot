<?php

declare(strict_types=1);

namespace App\AI\Tools;

use App\AI\Context\BanglaCommerceLexicon;
use Carbon\Carbon;

class AnalyticsDatePeriodResolver
{
    public const WEEK_STARTS_AT = Carbon::SUNDAY;
    public const WEEK_ENDS_AT = Carbon::SATURDAY;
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
        $lowerAsciiDigits = BanglaCommerceLexicon::toAsciiDigits($lower);

        $now = Carbon::now($timezone);

        // If the query contains explicit range/since connectors (and no structured period/start_date argument was supplied),
        // check explicit natural ranges BEFORE relative keyword shortcuts so "১ ডিসেম্বর থেকে আজকের" doesn't collapse to "today".
        if ($periodArg === '' && $lower !== '' && empty($arguments['start_date']) && preg_match('/(?:থেকে|\bto\b|\bsince\b|\bfrom\b|\d\s*\-\s*\d)/iu', $lower)) {
            $parsedNaturalRange = self::parseNaturalBanglaOrEnglishDates($lower, $now, $timezone);
            if ($parsedNaturalRange !== null) {
                return $parsedNaturalRange;
            }
        }

        // A. TODAY
        if ($periodArg === 'today' || preg_match('/(?:আজকে|আজকের|আজ\b|\b(?:aj|aaj|ajk|ajke|ajker)\b|today|current\s*day)/ui', $lower)) {
            $today = $now->copy()->startOfDay();
            return [$today, $today->copy()->endOfDay(), 'আজকের (' . $today->toDateString() . ')'];
        }

        // B. YESTERDAY
        if ($periodArg === 'yesterday' || preg_match('/(?:গতকাল|গতকালের|\b(?:gotokal|gotokaler|kalke|kalker|kal)\b|yesterday)/ui', $lower)) {
            $yesterday = $now->copy()->subDay()->startOfDay();
            return [$yesterday, $yesterday->copy()->endOfDay(), 'গতকালের (' . $yesterday->toDateString() . ')'];
        }

        // C. THIS WEEK (Canonical Bangladesh Sun-Sat business week)
        if ($periodArg === 'this_week' || preg_match('/(?:এই\s*সপ্তাহ|চলতি\s*সপ্তাহ|this\s*week)/ui', $lower)) {
            $startWeek = $now->copy()->startOfWeek(self::WEEK_STARTS_AT);
            return [$startWeek, $now->copy()->endOfDay(), 'এই সপ্তাহের (' . $startWeek->toDateString() . ' থেকে ' . $now->toDateString() . ')'];
        }

        // C2. LAST WEEK (Full previous canonical Sun-Sat business week)
        if ($periodArg === 'last_week' || preg_match('/(?:গত\s*সপ্তাহ|last\s*week)/ui', $lower)) {
            $lastWeekStart = $now->copy()->startOfWeek(self::WEEK_STARTS_AT)->subWeek();
            $lastWeekEnd = $lastWeekStart->copy()->endOfWeek(self::WEEK_ENDS_AT);
            return [$lastWeekStart, $lastWeekEnd, 'গত সপ্তাহের (' . $lastWeekStart->toDateString() . ' থেকে ' . $lastWeekEnd->toDateString() . ')'];
        }

        // D. LAST N DAYS ("গত ৭ দিন", "গত ১০ দিনের", "last 14 days")
        if ($periodArg === 'last_7_days') {
            $start7 = $now->copy()->subDays(6)->startOfDay();
            return [$start7, $now->copy()->endOfDay(), 'গত ৭ দিনের (' . $start7->toDateString() . ' থেকে ' . $now->toDateString() . ')'];
        }
        if (preg_match('/(?:গত\s*(\d{1,3})\s*দিন|last\s*(\d{1,3})\s*days?)/ui', $lowerAsciiDigits, $mDays)) {
            $days = max(1, min(3650, (int) ($mDays[1] ?: $mDays[2])));
            $startN = $now->copy()->subDays($days - 1)->startOfDay();
            $daysLabel = match ($days) {
                7       => '৭',
                30      => '৩০',
                default => (string) $days,
            };

            return [$startN, $now->copy()->endOfDay(), "গত {$daysLabel} দিনের (" . $startN->toDateString() . ' থেকে ' . $now->toDateString() . ')'];
        }

        // E. THIS MONTH (1st of month to Today)
        if ($periodArg === 'this_month' || preg_match('/(?:এই\s*মাস|চলতি\s*মাস|this\s*month|\b(?:ei\s*mash(?:e|er)?|eimash(?:e|er)?|cholti\s*mash(?:e|er)?|eibar)\b)/ui', $lower)) {
            $startMonth = $now->copy()->startOfMonth();
            return [$startMonth, $now->copy()->endOfDay(), 'এই মাসের (' . $startMonth->toDateString() . ' থেকে ' . $now->toDateString() . ')'];
        }

        // F. LAST MONTH (Full previous month)
        if ($periodArg === 'last_month' || preg_match('/(?:গত\s*মাস|last\s*month|\b(?:goto\s*mash(?:e|er)?|gotomash(?:e|er)?)\b)/ui', $lower)) {
            $lastMonthStart = $now->copy()->subMonth()->startOfMonth();
            $lastMonthEnd = $now->copy()->subMonth()->endOfMonth();
            return [$lastMonthStart, $lastMonthEnd, 'গত মাসের (' . $lastMonthStart->toDateString() . ' থেকে ' . $lastMonthEnd->toDateString() . ')'];
        }

        // G. THIS YEAR (1st of Jan to Today)
        if ($periodArg === 'this_year' || preg_match('/(?:এই\s*বছর|চলতি\s*বছর|this\s*year)/ui', $lower)) {
            $startYear = $now->copy()->startOfYear();
            return [$startYear, $now->copy()->endOfDay(), 'এই বছরের (' . $startYear->toDateString() . ' থেকে ' . $now->toDateString() . ')'];
        }

        // G2. LAST YEAR (Full previous calendar year)
        if ($periodArg === 'last_year' || preg_match('/(?:গত\s*বছর|last\s*year)/ui', $lower)) {
            $lastYearStart = $now->copy()->subYear()->startOfYear();
            $lastYearEnd = $now->copy()->subYear()->endOfYear();

            return [$lastYearStart, $lastYearEnd, 'গত বছরের (' . $lastYearStart->toDateString() . ' থেকে ' . $lastYearEnd->toDateString() . ')'];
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
     * Detect invalid calendar dates in natural-language queries (e.g. "৩১ ফেব্রুয়ারি", "31/02/2026", "2026-02-30")
     * so callers return an explicit validation error instead of rolling forward to March.
     */
    public static function detectInvalidCalendarDateError(string $query, string $timezone = 'Asia/Dhaka'): ?string
    {
        $normalized = BanglaCommerceLexicon::toAsciiDigits(mb_strtolower(trim($query)));
        $now = Carbon::now($timezone);
        $monthMap = self::monthLookupMap();
        $monthPattern = implode('|', array_map(fn (string $m) => preg_quote($m, '/'), array_keys($monthMap)));

        if (preg_match_all('/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/u', $normalized, $isoMatches, PREG_SET_ORDER)) {
            foreach ($isoMatches as $iso) {
                $y = (int) $iso[1];
                $m = (int) $iso[2];
                $d = (int) $iso[3];
                if (! checkdate($m, $d, $y)) {
                    return "'{$iso[0]}' একটি বৈধ ক্যালেন্ডার তারিখ নয়। অনুগ্রহ করে সঠিক তারিখ দিয়ে আবার জিজ্ঞাসা করুন।";
                }
            }
        }

        if (preg_match_all('/(?:^|[^\d-])(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})(?=[^\d-]|$)/u', $normalized, $dmyMatches, PREG_SET_ORDER)) {
            foreach ($dmyMatches as $dmy) {
                $d = (int) $dmy[1];
                $m = (int) $dmy[2];
                $y = (int) $dmy[3];
                if (! checkdate($m, $d, $y)) {
                    return "'{$dmy[1]}/{$dmy[2]}/{$dmy[3]}' একটি বৈধ ক্যালেন্ডার তারিখ নয়।";
                }
            }
        }

        if (preg_match_all("/(\\d{1,2})\\s*(?:st|nd|rd|th|শে|ই|রা|ঠা)?\\s*(?:তারিখ(?:ের|ে)?\\s*)?(?:of\\s+)?({$monthPattern})(?:ের|ে)?(?:\\s*,?\\s*((?:19|20)\\d{2}))?/iu", $normalized, $dmMatches, PREG_SET_ORDER)) {
            foreach ($dmMatches as $dm) {
                $day = (int) $dm[1];
                $mName = $dm[2];
                $explicitY = ! empty($dm[3]) ? (int) $dm[3] : null;
                $month = $monthMap[mb_strtolower($mName)] ?? null;
                if ($month !== null) {
                    $year = $explicitY ?? ($month > $now->month ? $now->year - 1 : $now->year);
                    if (! checkdate($month, $day, $year)) {
                        return "'{$day} {$mName}' একটি বৈধ ক্যালেন্ডার তারিখ নয় (এই মাসে এত দিন নেই)। সঠিক তারিখ দিয়ে আবার চেষ্টা করুন।";
                    }
                }
            }
        }

        if (preg_match_all("/({$monthPattern})(?:ের|ে)?\\s+(\\d{1,2})(?:st|nd|rd|th|শে|ই|রা|ঠা)?(?:\\s*তারিখ(?:ের|ে)?)?(?:\\s*,?\\s*((?:19|20)\\d{2}))?/iu", $normalized, $mdMatches, PREG_SET_ORDER)) {
            foreach ($mdMatches as $md) {
                $mName = $md[1];
                $day = (int) $md[2];
                $explicitY = ! empty($md[3]) ? (int) $md[3] : null;
                $month = $monthMap[mb_strtolower($mName)] ?? null;
                if ($month !== null) {
                    $year = $explicitY ?? ($month > $now->month ? $now->year - 1 : $now->year);
                    if (! checkdate($month, $day, $year)) {
                        return "'{$day} {$mName}' একটি বৈধ ক্যালেন্ডার তারিখ নয় (এই মাসে এত দিন নেই)। সঠিক তারিখ দিয়ে আবার চেষ্টা করুন।";
                    }
                }
            }
        }

        if (preg_match("/(\\d{1,2})\\s*(?:st|nd|rd|th|শে|ই|রা|ঠা)?(?:\\s*তারিখ(?:ের|ে)?)?\\s*(?:থেকে|to|\\-)\\s*(\\d{1,2})\\s*(?:st|nd|rd|th|শে|ই|রা|ঠা)?(?:\\s*তারিখ(?:ের|ে)?)?\\s*(?:of\\s+)?({$monthPattern})(?:ের|ে)?(?:\\s*,?\\s*((?:19|20)\\d{2}))?/iu", $normalized, $shM)) {
            $d1 = (int) $shM[1];
            $d2 = (int) $shM[2];
            $mName = $shM[3];
            $month = $monthMap[mb_strtolower($mName)] ?? null;
            if ($month !== null) {
                $year = ! empty($shM[4]) ? (int) $shM[4] : ($month > $now->month ? $now->year - 1 : $now->year);
                foreach ([$d1, $d2] as $dCheck) {
                    if (! checkdate($month, $dCheck, $year)) {
                        return "'{$dCheck} {$mName}' একটি বৈধ ক্যালেন্ডার তারিখ নয় (এই মাসে এত দিন নেই)। সঠিক তারিখ দিয়ে আবার চেষ্টা করুন।";
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, int>
     */
    private static function monthLookupMap(): array
    {
        return [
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
    }

    /**
     * Parse explicit dates ("২৫ নভেম্বর", "নভেম্বরের ২৫ তারিখে", "2026-11-25", "25/11/2026"), ranges, years ("২০২৫ সাল"), or named months.
     *
     * @return array{0: Carbon, 1: Carbon, 2: string}|null
     */
    private static function parseNaturalBanglaOrEnglishDates(string $lower, Carbon $now, string $timezone): ?array
    {
        $normalized = BanglaCommerceLexicon::toAsciiDigits($lower);

        if (($invalidMsg = self::detectInvalidCalendarDateError($normalized, $timezone)) !== null) {
            throw new \InvalidArgumentException($invalidMsg);
        }

        $monthMap = self::monthLookupMap();
        $monthPattern = implode('|', array_map(fn (string $m) => preg_quote($m, '/'), array_keys($monthMap)));

        // 1. Explicit date range: "2026-11-20 থেকে 2026-11-30" or "1 ডিসেম্বর থেকে 4 ডিসেম্বর"
        if (preg_match('/(\d{4})-(\d{2})-(\d{2})\s*(?:থেকে|to|\-)\s*(\d{4})-(\d{2})-(\d{2})/iu', $normalized, $isoRange)) {
            if (checkdate((int) $isoRange[2], (int) $isoRange[3], (int) $isoRange[1])
                && checkdate((int) $isoRange[5], (int) $isoRange[6], (int) $isoRange[4])) {
                $s = Carbon::create((int) $isoRange[1], (int) $isoRange[2], (int) $isoRange[3], 0, 0, 0, $timezone)->startOfDay();
                $e = Carbon::create((int) $isoRange[4], (int) $isoRange[5], (int) $isoRange[6], 23, 59, 59, $timezone)->endOfDay();
                if ($s->gt($e)) {
                    [$s, $e] = [$e->copy()->startOfDay(), $s->copy()->endOfDay()];
                }

                return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
            }
        }

        if (preg_match('/(?:^|[^\d-])(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})\s*(?:থেকে|to|\-)\s*(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})(?=[^\d-]|$)/iu', $normalized, $dmyRange)) {
            $d1 = (int) $dmyRange[1];
            $m1 = (int) $dmyRange[2];
            $y1 = (int) $dmyRange[3];
            $d2 = (int) $dmyRange[4];
            $m2 = (int) $dmyRange[5];
            $y2 = (int) $dmyRange[6];
            if (checkdate($m1, $d1, $y1) && checkdate($m2, $d2, $y2)) {
                $s = Carbon::create($y1, $m1, $d1, 0, 0, 0, $timezone)->startOfDay();
                $e = Carbon::create($y2, $m2, $d2, 23, 59, 59, $timezone)->endOfDay();
                if ($s->gt($e)) {
                    [$s, $e] = [$e->copy()->startOfDay(), $s->copy()->endOfDay()];
                }

                return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
            }
        }

        $optYear = '(?:\s*,?\s*((?:19|20)\d{2}))?';
        $dMod = '(?:st|nd|rd|th|শে|ই|রা|ঠা)?';
        if (preg_match("/(\\d{1,2})\\s*{$dMod}\\s*(?:তারিখ(?:ের|ে)?\\s*)?(?:of\\s+)?({$monthPattern})(?:ের|ে)?{$optYear}\\s*(?:থেকে|to|\\-)\\s*(\\d{1,2})\\s*{$dMod}\\s*(?:তারিখ(?:ের|ে)?\\s*)?(?:of\\s+)?({$monthPattern})(?:ের|ে)?{$optYear}/iu", $normalized, $rangeM)) {
            $d1 = (int) $rangeM[1];
            $m1 = $monthMap[mb_strtolower($rangeM[2])] ?? null;
            $explicitY1 = ! empty($rangeM[3]) ? (int) $rangeM[3] : null;
            $d2 = (int) $rangeM[4];
            $m2 = $monthMap[mb_strtolower($rangeM[5])] ?? null;
            $explicitY2 = ! empty($rangeM[6]) ? (int) $rangeM[6] : null;
            if ($m1 !== null && $m2 !== null) {
                $y1 = $explicitY1 ?? $explicitY2 ?? ($m1 > $now->month ? $now->year - 1 : $now->year);
                $y2 = $explicitY2 ?? $explicitY1 ?? ($m2 > $now->month ? $now->year - 1 : $now->year);
                if (checkdate($m1, $d1, $y1) && checkdate($m2, $d2, $y2)) {
                    $s = Carbon::create($y1, $m1, $d1, 0, 0, 0, $timezone)->startOfDay();
                    $e = Carbon::create($y2, $m2, $d2, 23, 59, 59, $timezone)->endOfDay();
                    if ($s->gt($e)) {
                        [$s, $e] = [$e->copy()->startOfDay(), $s->copy()->endOfDay()];
                    }

                    return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
                }
            }
        }

        if (preg_match("/({$monthPattern})(?:ের|ে)?\\s+(\\d{1,2})\\s*{$dMod}{$optYear}\\s*(?:থেকে|to|\\-)\\s*({$monthPattern})(?:ের|ে)?\\s+(\\d{1,2})\\s*{$dMod}{$optYear}/iu", $normalized, $rangeMd)) {
            $m1 = $monthMap[mb_strtolower($rangeMd[1])] ?? null;
            $d1 = (int) $rangeMd[2];
            $explicitY1 = ! empty($rangeMd[3]) ? (int) $rangeMd[3] : null;
            $m2 = $monthMap[mb_strtolower($rangeMd[4])] ?? null;
            $d2 = (int) $rangeMd[5];
            $explicitY2 = ! empty($rangeMd[6]) ? (int) $rangeMd[6] : null;
            if ($m1 !== null && $m2 !== null) {
                $y1 = $explicitY1 ?? $explicitY2 ?? ($m1 > $now->month ? $now->year - 1 : $now->year);
                $y2 = $explicitY2 ?? $explicitY1 ?? ($m2 > $now->month ? $now->year - 1 : $now->year);
                if (checkdate($m1, $d1, $y1) && checkdate($m2, $d2, $y2)) {
                    $s = Carbon::create($y1, $m1, $d1, 0, 0, 0, $timezone)->startOfDay();
                    $e = Carbon::create($y2, $m2, $d2, 23, 59, 59, $timezone)->endOfDay();
                    if ($s->gt($e)) {
                        [$s, $e] = [$e->copy()->startOfDay(), $s->copy()->endOfDay()];
                    }

                    return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
                }
            }
        }

        // Shared single-month shorthand range: "১ থেকে ৫ ডিসেম্বর", "5 to 1 December 2026"
        if (preg_match("/(\\d{1,2})\\s*{$dMod}(?:\\s*তারিখ(?:ের|ে)?)?\\s*(?:থেকে|to|\\-)\\s*(\\d{1,2})\\s*{$dMod}(?:\\s*তারিখ(?:ের|ে)?)?\\s*(?:of\\s+)?({$monthPattern})(?:ের|ে)?{$optYear}/iu", $normalized, $shortRangeM)) {
            $d1 = (int) $shortRangeM[1];
            $d2 = (int) $shortRangeM[2];
            $m = $monthMap[mb_strtolower($shortRangeM[3])] ?? null;
            $explicitY = ! empty($shortRangeM[4]) ? (int) $shortRangeM[4] : null;
            if ($m !== null) {
                $y = $explicitY ?? ($m > $now->month ? $now->year - 1 : $now->year);
                if (checkdate($m, $d1, $y) && checkdate($m, $d2, $y)) {
                    $s = Carbon::create($y, $m, $d1, 0, 0, 0, $timezone)->startOfDay();
                    $e = Carbon::create($y, $m, $d2, 23, 59, 59, $timezone)->endOfDay();
                    if ($s->gt($e)) {
                        [$s, $e] = [$e->copy()->startOfDay(), $s->copy()->endOfDay()];
                    }

                    return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
                }
            }
        }

        // Explicit start date to today ("১ ডিসেম্বর থেকে আজকের", "2026-12-01 থেকে আজ পর্যন্ত", "1 December to today")
        if (preg_match('/(\d{4})-(\d{2})-(\d{2})\s*(?:থেকে|to|\-)\s*(?:আজ(?:কে|কের)?|today)\b/iu', $normalized, $isoToToday)
            && checkdate((int) $isoToToday[2], (int) $isoToToday[3], (int) $isoToToday[1])
        ) {
            $s = Carbon::create((int) $isoToToday[1], (int) $isoToToday[2], (int) $isoToToday[3], 0, 0, 0, $timezone)->startOfDay();
            $e = $now->copy()->endOfDay();
            if ($s->lte($e)) {
                return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
            }
        }
        if (preg_match('/(?:^|[^\d-])(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})\s*(?:থেকে|to|\-)\s*(?:আজ(?:কে|কের)?|today)\b/iu', $normalized, $dmyToToday)
            && checkdate((int) $dmyToToday[2], (int) $dmyToToday[1], (int) $dmyToToday[3])
        ) {
            $s = Carbon::create((int) $dmyToToday[3], (int) $dmyToToday[2], (int) $dmyToToday[1], 0, 0, 0, $timezone)->startOfDay();
            $e = $now->copy()->endOfDay();
            if ($s->lte($e)) {
                return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
            }
        }
        if (preg_match("/(\\d{1,2})\\s*{$dMod}\\s*(?:তারিখ(?:ের|ে)?\\s*)?(?:of\\s+)?({$monthPattern})(?:ের|ে)?{$optYear}\\s*(?:থেকে|to|\\-)\\s*(?:আজ(?:কে|কের)?|today)\\b/iu", $normalized, $bnToToday)) {
            $d = (int) $bnToToday[1];
            $m = $monthMap[mb_strtolower($bnToToday[2])] ?? null;
            $explicitY = ! empty($bnToToday[3]) ? (int) $bnToToday[3] : null;
            if ($m !== null) {
                $y = $explicitY ?? ($m > $now->month ? $now->year - 1 : $now->year);
                if (checkdate($m, $d, $y)) {
                    $s = Carbon::create($y, $m, $d, 0, 0, 0, $timezone)->startOfDay();
                    $e = $now->copy()->endOfDay();
                    if ($s->lte($e)) {
                        return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
                    }
                }
            }
        }

        // 1.5 Open-ended "since/from <date>" or "<date> থেকে" ranges (e.g. "orders since 1 December", "from 2026-12-01")
        if (preg_match('/(?:since|from)\s+(\d{4})-(\d{2})-(\d{2})\b/iu', $normalized, $sinceIso)
            && checkdate((int) $sinceIso[2], (int) $sinceIso[3], (int) $sinceIso[1])
        ) {
            $s = Carbon::create((int) $sinceIso[1], (int) $sinceIso[2], (int) $sinceIso[3], 0, 0, 0, $timezone)->startOfDay();
            $e = $now->copy()->endOfDay();
            if ($s->lte($e)) {
                return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
            }
        }
        if (preg_match("/(?:since|from)\\s+(\\d{1,2})\\s*(?:st|nd|rd|th)?\\s*(?:of\\s+)?({$monthPattern})(?:\\s*,?\\s*((?:19|20)\\d{2}))?/iu", $normalized, $sinceDm)
            || preg_match("/(?:since|from)\\s+({$monthPattern})\\s+(\\d{1,2})(?:st|nd|rd|th)?(?:\\s*,?\\s*((?:19|20)\\d{2}))?/iu", $normalized, $sinceMd)
            || preg_match("/(\\d{1,2})\\s*(?:st|nd|rd|th|শে|ই|রা|ঠা)?\\s*(?:তারিখ(?:ের|ে)?\\s*)?(?:of\\s+)?({$monthPattern})(?:ের|ে)?(?:\\s*তারিখ(?:ের|ে)?)?(?:\\s*,?\\s*((?:19|20)\\d{2}))?\\s+থেকে(?!\\s*\\d)/iu", $normalized, $bnSince)
        ) {
            if (! empty($sinceMd)) {
                $mName = $sinceMd[1];
                $day = (int) $sinceMd[2];
                $explicitYear = ! empty($sinceMd[3]) ? (int) $sinceMd[3] : null;
            } else {
                $src = ! empty($sinceDm) ? $sinceDm : $bnSince;
                $day = (int) $src[1];
                $mName = $src[2];
                $explicitYear = ! empty($src[3]) ? (int) $src[3] : null;
            }
            $month = $monthMap[mb_strtolower($mName)] ?? null;
            if ($month !== null && $day >= 1 && $day <= 31) {
                $year = $explicitYear ?? ($month > $now->month ? $now->year - 1 : $now->year);
                if (checkdate($month, $day, $year)) {
                    $s = Carbon::create($year, $month, $day, 0, 0, 0, $timezone)->startOfDay();
                    $e = $now->copy()->endOfDay();
                    if ($s->lte($e)) {
                        return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
                    }
                }
            }
        }

        // 2. Single explicit ISO date: "2026-11-25"
        if (preg_match('/\b(\d{4})-(\d{2})-(\d{2})\b/u', $normalized, $isoOne)) {
            $y = (int) $isoOne[1];
            $m = (int) $isoOne[2];
            $d = (int) $isoOne[3];
            if (checkdate($m, $d, $y)) {
                $dt = Carbon::create($y, $m, $d, 0, 0, 0, $timezone);
                return [$dt->copy()->startOfDay(), $dt->copy()->endOfDay(), $dt->toDateString()];
            }
        }

        // 3. Single numeric DD/MM/YYYY or DD-MM-YYYY date: "২৫/১১/২০২৬" / "25-11-2026"
        if (preg_match('/(?:^|[^\d-])(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})(?:[^\d-]|$)/u', $normalized, $dmyOne)) {
            $d = (int) $dmyOne[1];
            $m = (int) $dmyOne[2];
            $y = (int) $dmyOne[3];
            if (checkdate($m, $d, $y)) {
                $dt = Carbon::create($y, $m, $d, 0, 0, 0, $timezone);
                return [$dt->copy()->startOfDay(), $dt->copy()->endOfDay(), $dt->toDateString()];
            }
        }

        // 4. Single explicit day + month in either order: "২৫ নভেম্বর", "নভেম্বরের ২৫ তারিখে", "november 25"
        if (preg_match("/(\\d{1,2})\\s*(?:st|nd|rd|th|শে|ই|রা|ঠা)?\\s*(?:তারিখ(?:ের|ে)?\\s*)?(?:of\\s+)?({$monthPattern})(?:ের|ে)?(?:\\s*তারিখ(?:ের|ে)?)?(?:\\s*,?\\s*((?:19|20)\\d{2}))?/iu", $normalized, $dayM)
            || preg_match("/({$monthPattern})(?:ের|ে)?\\s+(\\d{1,2})(?:st|nd|rd|th|শে|ই|রা|ঠা)?(?:\\s*তারিখ(?:ের|ে)?)?(?:\\s*,?\\s*((?:19|20)\\d{2}))?/iu", $normalized, $monDayM)
        ) {
            if (! empty($dayM)) {
                $day = (int) $dayM[1];
                $mName = $dayM[2];
                $explicitYear = ! empty($dayM[3]) ? (int) $dayM[3] : null;
            } else {
                $mName = $monDayM[1];
                $day = (int) $monDayM[2];
                $explicitYear = ! empty($monDayM[3]) ? (int) $monDayM[3] : null;
            }
            $month = $monthMap[mb_strtolower($mName)] ?? null;
            if ($month !== null && $day >= 1 && $day <= 31) {
                $year = $explicitYear ?? ($month > $now->month ? $now->year - 1 : $now->year);
                if (checkdate($month, $day, $year)) {
                    $dt = Carbon::create($year, $month, $day, 0, 0, 0, $timezone);
                    return [$dt->copy()->startOfDay(), $dt->copy()->endOfDay(), $dt->toDateString()];
                }
            }
        }

        // 4.9 Month-to-month range without day numbers: "নভেম্বর থেকে ডিসেম্বর", "January to March 2025", "মার্চ থেকে জানুয়ারি"
        $monthSuffixOpt = "(?:\\s*(?:মাস(?:ের|ে)?|month))?{$optYear}";
        if (preg_match("/(?:^|[\\s,])({$monthPattern})(?:ের|ে)?{$monthSuffixOpt}\\s*(?:থেকে|to|\\-)\\s*({$monthPattern})(?:ের|ে)?{$monthSuffixOpt}(?:[\\s,?!।]|$)/iu", $normalized, $mmRange)) {
            $m1 = $monthMap[mb_strtolower($mmRange[1])] ?? null;
            $explicitY1 = ! empty($mmRange[2]) ? (int) $mmRange[2] : null;
            $m2 = $monthMap[mb_strtolower($mmRange[3])] ?? null;
            $explicitY2 = ! empty($mmRange[4]) ? (int) $mmRange[4] : null;
            if ($m1 !== null && $m2 !== null) {
                $y1 = $explicitY1 ?? $explicitY2 ?? ($m1 > $now->month ? $now->year - 1 : $now->year);
                $y2 = $explicitY2 ?? $explicitY1 ?? ($m2 > $now->month ? $now->year - 1 : $now->year);
                $s = Carbon::create($y1, $m1, 1, 0, 0, 0, $timezone)->startOfMonth();
                $e = Carbon::create($y2, $m2, 1, 0, 0, 0, $timezone)->endOfMonth();
                if ($s->gt($e)) {
                    [$s, $e] = [$e->copy()->startOfMonth(), $s->copy()->endOfMonth()];
                }

                return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
            }
        }

        // 5. Full named month with optional year: "নভেম্বর মাস", "নভেম্বর ২০২৫"
        if (preg_match("/(?:^|[\\s,])({$monthPattern})(?:ের|ে)?(?:\\s*(?:মাস(?:ের|ে)?|month))?(?:\\s*((?:19|20)\\d{2}))?(?:[\\s,?!।]|$)/iu", $normalized, $monOnly)) {
            $tokenLower = mb_strtolower($monOnly[1]);
            $isAmbiguousMay = ($tokenLower === 'may' && ! preg_match('/\b(?:month|in\s+may|for\s+may|may\s+(?:sales|revenue|profit|orders))\b/i', $normalized));
            $month = $isAmbiguousMay ? null : ($monthMap[$tokenLower] ?? null);
            if ($month !== null) {
                $year = ! empty($monOnly[2]) ? (int) $monOnly[2] : ($month > $now->month ? $now->year - 1 : $now->year);
                $s = Carbon::create($year, $month, 1, 0, 0, 0, $timezone)->startOfMonth();
                $e = $s->copy()->endOfMonth();
                return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
            }
        }

        // 6. Explicit calendar year: "২০২৫ সাল", "2025 সালের সেল", "sales in 2025"
        if (preg_match('/(?:(?:19|20)\d{2}\s*(?:সাল(?:ের|ে)?|year)|(?:year|in|for)\s*((?:19|20)\d{2})\b)/iu', $normalized, $yearM)) {
            preg_match('/(19|20)\d{2}/', $yearM[0], $yDigits);
            $year = (int) ($yDigits[0] ?? 0);
            if ($year >= 1990 && $year <= 2100) {
                $s = Carbon::create($year, 1, 1, 0, 0, 0, $timezone)->startOfYear();
                $e = $s->copy()->endOfYear();
                return [$s, $e, "{$s->toDateString()} থেকে {$e->toDateString()}"];
            }
        }

        return null;
    }
}
