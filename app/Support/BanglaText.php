<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Low-level Bangla/ASCII numeral and digit normalization utilities shared across Models, Services, and AI modules.
 */
final class BanglaText
{
    public const BANGLA_TO_ASCII_DIGITS = [
        '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
        '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
    ];

    /**
     * Convert Bengali numerals (০-৯) into standard ASCII digits (0-9).
     */
    public static function toAsciiDigits(string $text): string
    {
        return $text === '' ? '' : strtr($text, self::BANGLA_TO_ASCII_DIGITS);
    }

    /**
     * Optionally convert Bengali digits to ASCII and strip all non-digit characters (e.g., for phone numbers).
     */
    public static function stripNonDigits(string $text, bool $convertBanglaDigits = true): string
    {
        if ($text === '') {
            return '';
        }

        if ($convertBanglaDigits) {
            $text = self::toAsciiDigits($text);
        }

        return preg_replace('/[^\d]/', '', $text) ?? '';
    }
}
