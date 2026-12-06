<?php

declare(strict_types=1);

namespace App\AI\Context;

use App\Support\BanglaText;

/**
 * Single canonical source of truth for Bangla, Banglish, and English unicode normalization,
 * stopwords, inflection stems, non-customer DLP subjects, and bilingual commerce tokens.
 */
final class BanglaCommerceLexicon
{
    public const BANGLA_TO_ASCII_DIGITS = BanglaText::BANGLA_TO_ASCII_DIGITS;

    /**
     * Convert Bengali numerals (০-৯) into standard ASCII digits (0-9).
     */
    public static function toAsciiDigits(string $text): string
    {
        return BanglaText::toAsciiDigits($text);
    }

    /**
     * Normalize Bengali digits (optionally) and strip every non-digit character (e.g. for phone numbers).
     */
    public static function stripNonDigits(string $text, bool $convertBanglaDigits = true): string
    {
        return BanglaText::stripNonDigits($text, $convertBanglaDigits);
    }

    /**
     * Normalize Unicode (NFC) and compose common decomposed Bangla nukta characters.
     */
    public static function normalizeUnicode(string $text): string
    {
        if ($text === '') {
            return '';
        }

        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_C);
            if (is_string($normalized)) {
                $text = $normalized;
            }
        }

        return str_replace(["য\u{09BC}", "ড\u{09BC}", "ঢ\u{09BC}"], ['য়', 'ড়', 'ঢ়'], $text);
    }

    /**
     * Normalize product and store text (NFC, spelling variants, lowercase) for matching.
     */
    public static function normalizeProductText(string $text): string
    {
        $trimmed = self::normalizeUnicode(trim($text));
        $trimmed = str_replace(['থ্রী', 'শাড়ী', 'তৈরী'], ['থ্রি', 'শাড়ি', 'তৈরি'], $trimmed);

        return mb_strtolower($trimmed);
    }

    /**
     * Banglish and Bangla time/quantifier/generic tokens that must NEVER be treated as customer names in DLP probes.
     *
     * @return list<string>
     */
    public static function nonCustomerDlpSubjects(): array
    {
        return [
            'আজ', 'আজকে', 'আজকের', 'গতকাল', 'গতকালের', 'মোট', 'সর্বমোট', 'সব', 'পেন্ডিং', 'pending', 'cancelled', 'cancel', 'বাতিল',
            'ডেলিভারি', 'ডেলিভারড', 'delivered', 'সম্পন্ন', 'দোকানের', 'স্টোরের', 'আমাদের', 'আমার', 'ওয়ার্কস্পেসের', 'এই', 'গত',
            'ক্যাটাগরির', 'মাসের', 'সপ্তাহের', 'বছরের', 'কাস্টমারের', 'গ্রাহকের', 'সেলের', 'সেলসের', 'কোন', 'কতজন', 'সবচেয়ে',
            'this', 'last', 'today', 'yesterday', 'store', 'shop', 'our', 'all', 'total', 'completed', 'refunded', 'month', 'week', 'year',
            'aj', 'aaj', 'ajk', 'ajke', 'ajker', 'kal', 'kalke', 'kalker', 'gotokal', 'gotokaler', 'gotomash', 'gotomashe',
            'gotoshoptaho', 'gotobosor', 'eibar', 'ei', 'eimashe', 'oi', 'sob', 'shob', 'sobai', 'shobai', 'mot', 'shorbomot',
            'eto', 'koto', 'kotogulo', 'koyta', 'koyti', 'amar', 'amader', 'tomar', 'apnar', 'customer', 'customers',
            'client', 'clients', 'grahok', 'notun', 'purono', 'next', 'past', 'recent', 'how', 'many', 'orders', 'order', 'status',
            'kon', 'ke', 'ki', 'je',
        ];
    }

    /**
     * Common Bangla grammatical/inflectional suffixes stripped during product matching.
     *
     * @return list<string>
     */
    public static function banglaInflectionSuffixes(): array
    {
        return [
            'গুলোর', 'গুলির', 'গুলো', 'গুলি', 'টার', 'টির', 'ের', 'তে', 'য়ে', 'টা', 'টি', 'কে', 'এ', 'য়', 'র', 'ে',
        ];
    }

    /**
     * Cross-script English/Banglish/Bangla token equivalents for knowledge gate and product matching.
     *
     * @return array<string, list<string>>
     */
    public static function bilingualCommerceEquivalents(): array
    {
        return [
            'return'   => ['রিটার্ন', 'ফেরত'],
            'refund'   => ['রিফান্ড', 'ফেরত'],
            'exchange' => ['এক্সচেঞ্জ', 'বদল'],
            'delivery' => ['ডেলিভারি', 'ডেলিভারী'],
            'charge'   => ['চার্জ', 'খরচ'],
            'policy'   => ['পলিসি', 'নীতি', 'নীতিমালা', 'নিয়ম', 'নিয়ম', 'policies'],
            'policies' => ['পলিসি', 'নীতি', 'নীতিমালা', 'নিয়ম', 'নিয়ম', 'policy'],
            'price'    => ['দাম', 'মূল্য'],
            'stock'    => ['স্টক', 'মজুদ'],
            'cash'     => ['ক্যাশ', 'নগদ'],
            'kurti'    => ['কুর্তি', 'kurtis'],
            'kurtis'   => ['কুর্তি', 'kurti'],
            'linen'    => ['লিনেন'],
            'jamdani'  => ['জামদানি', 'জামদানী'],
            'saree'    => ['শাড়ি', 'শাড়ী', 'শাড়ি', 'শাড়ী', 'sarees', 'sharee', 'sharees'],
            'sarees'   => ['শাড়ি', 'শাড়ী', 'শাড়ি', 'শাড়ী', 'saree', 'sharee', 'sharees'],
            'sharee'   => ['শাড়ি', 'শাড়ী', 'শাড়ি', 'শাড়ী', 'saree', 'sarees', 'sharees'],
            'sharees'  => ['শাড়ি', 'শাড়ী', 'শাড়ি', 'শাড়ী', 'saree', 'sarees', 'sharee'],
            'product'  => ['পণ্য', 'প্রোডাক্ট', 'products'],
            'products' => ['পণ্য', 'প্রোডাক্ট', 'product'],
        ];
    }

    /**
     * Stopwords filtered out when isolating explicit product names/SKUs from analytics queries.
     *
     * @return list<string>
     */
    public static function productQueryStopWords(): array
    {
        return [
            'এর', 'এ', 'টি', 'টা', 'গুলো', 'স্টক', 'স্টকে', 'স্টকের', 'স্টকটা', 'ইনভেন্টরি', 'মজুদ', 'কত', 'কয়টি', 'কয়টি', 'কয়টা', 'কয়টা',
            'আছে', 'আমাদের', 'কোন', 'কি', 'কী', 'নাকি', 'নাই', 'নেই', 'পণ্য', 'পণ্যের', 'পণ্যগুলোর', 'প্রোডাক্ট', 'প্রোডাক্টের', 'আইটেম', 'আইটেমের', 'মোট', 'সর্বমোট',
            'ক্যাটাগরি', 'ক্যাটাগরির', 'ক্যাটাগরিগুলোর', 'ইউনিট', 'ভ্যালু', 'ভ্যালুয়েশন', 'একসাথে', 'সাথে', 'গড়',
            'সেল', 'সেলস', 'সেলের', 'সেলসের', 'বিক্রি', 'বিক্রির', 'লাভ', 'লাভের', 'প্রফিট', 'প্রফিটের', 'মার্জিন', 'মার্জিনের', 'রেভিনিউ', 'নিট', 'গ্রস', 'আর্থিক',
            'ক্রয়মূল্য', 'ক্রয়মূল্যের', 'কস্ট', 'কস্টের', 'প্রাইস', 'প্রাইসের', 'ছাড়', 'ডিসকাউন্ট', 'দিলে', 'দিতে', 'কমালে', 'কমিয়ে', 'কমাইলে', 'বাড়ালে', 'বাদ',
            'কতগুলো', 'কেমন', 'অবস্থা', 'স্ট্যাটাস', 'দেখাও', 'দেখান', 'বলো', 'বলুন', 'জানাও', 'জানান', 'দাম', 'দামটা', 'দামের', 'মূল্য', 'মূল্যের', 'টাকা', 'টাকার',
            'সব', 'সকল', 'সবগুলো', 'সবগুলোর', 'তালিকা', 'লিস্ট', 'দাও', 'দিন', 'দেন', 'রাখব', 'রাখতে', 'রাখা', 'থাকা', 'থাকে', 'থাকলে', 'থাকবে', 'উচিত', 'বাড়ানো', 'বাড়াতে', 'বাড়াব', 'বাড়াবো', 'কমানো', 'কমাতে', 'কমাব', 'কমাবো', 'পারি', 'পারব', 'পারবো', 'যায়', 'যাবে', 'হয়', 'হয়েছে', 'হলো', 'হইছে', 'হবে', 'হচ্ছে', 'হচ্ছিল', 'আসছে', 'এসেছে', 'চলছে', 'কিনা',
            'বেশি', 'কম', 'অধিক', 'দরকার', 'প্রয়োজন', 'ভালো', 'ভাল', 'অনুযায়ী', 'ভিত্তিক', 'হিসেবে', 'জানতে', 'চাইছি', 'চাই', 'যে', 'আমার', 'আমি', 'আমরা', 'আপনি', 'আপনার', 'তোমার', 'আর', 'এবং',
            'বিজনেস', 'বিজনেসের', 'ব্যবসা', 'ব্যবসার', 'দোকান', 'দোকানের', 'স্টোর', 'স্টোরের', 'মাস', 'মাসের', 'দিন', 'দিনের', 'সপ্তাহ', 'সপ্তাহের', 'বছর', 'বছরের', 'সাল', 'সালের', 'গত', 'চলতি', 'আজ', 'আজকে', 'আজকের', 'গতকাল', 'গতকালের',
            'থেকে', 'নিয়ে', 'জন্য', 'ব্যাপারে', 'বিষয়ে', 'করে', 'করুন', 'করো', 'করি', 'আচ্ছা', 'তো', 'যদি', 'তবে', 'তাহলে', 'কীভাবে', 'কিভাবে', 'কেন', 'একটা', 'একটি', 'শুধু', 'মাত্র', 'বা', 'ও',
            'হ্যালো', 'হাই', 'সালাম', 'আসসালামু', 'আলাইকুম', 'নমস্কার', 'শুভ', 'সকাল', 'ধন্যবাদ', 'থ্যাংকস', 'ওকে', 'হুম', 'হুঁ', 'জি', 'জ্বি', 'ঠিক',
            'ভাই', 'ভাইয়া', 'আপু', 'দাদা', 'স্যার', 'দয়া', 'আমাকে', 'একটু', 'কিছু', 'কোনো', 'বাকি',
            'এটার', 'এটির', 'এগুলোর', 'ওটার', 'ওটির', 'এটি', 'ওটি', 'তার', 'এই', 'ঐ', 'এটা', 'ওটা',
            'stock', 'inventory', 'available', 'sku', 'এসকেইউ', 'কোড', 'code', 'অর্ডার', 'অর্ডারের', 'অর্ডারগুলো', 'সংখ্যা', 'order', 'orders', 'how', 'many', 'much', 'is', 'are', 'the', 'of', 'in', 'to', 'for', 'from', 'with', 'about', 'and', 'or', 'er', 'ar', 'ebong',
            'ঈদ', 'ঈদে', 'ঈদের', 'eid', 'করলে', 'রাখলে', 'বান্ডেল', 'বান্ডল', 'কম্বো', 'অফার', 'আইডিয়া', 'bundle', 'offer', 'idea', 'rakhle', 'korle', 'kore', 'bhalo', 'valo', 'komabo', 'barabo', 'hocche', 'hoise', 'cholche', 'eseche', 'asche',
            'খরচ', 'খরচের', 'উপায়', 'টেবিল', 'টেবিলে', 'আকারে', 'table', 'ছক', 'kemon', 'hoy',
            'product', 'products', 'produkter', 'item', 'items', 'category', 'categories', 'wise', 'all', 'every', 'total', 'summary', 'status', 'check', 'show', 'me',
            'sale', 'sales', 'revenue', 'profit', 'margin', 'net', 'gross', 'financial', 'business', 'store', 'shop', 'company', 'cost', 'value', 'valuation', 'unit', 'units', 'average', 'aov', 'discount', 'off', 'less', 'reduce', 'after', 'remain', 'remains', 'remaining',
            'today', 'yesterday', 'day', 'days', 'week', 'weekly', 'month', 'monthly', 'year', 'yearly', 'last', 'this', 'current',
            'hello', 'hi', 'hey', 'hm', 'hmm', 'hmmm', 'hum', 'umm', 'ummm', 'ok', 'okay', 'ji', 'haha', 'hahaha', 'thanks', 'thank', 'you', 'please', 'plz', 'tell', 'give', 'want', 'know', 'what', 'which', 'out',
            'bhai', 'vai', 'vaiya', 'apu', 'dada', 'bhaijan', 'kichu', 'kisu', 'kono', 'kon', 'konta', 'kontay', 'kontar', 'amader', 'ami', 'amra', 'apni', 'apnar', 'amar', 'tomar', 'accha', 'acha', 'toh', 'sob', 'shob',
            'koyta', 'koto', 'ache', 'ase', 'nai', 'nei', 'hobe', 'thik', 'keno', 'kivabe', 'kibhabe', 'kina', 'ki', 'ta', 'ti', 'gulo', 'naki', 'bolo', 'bolun', 'jante', 'chay', 'chai', 'korte', 'pari', 'parbo', 'parbe', 'parben', 'janan', 'dekhan', 'thakle', 'thake',
            'dam', 'mulya', 'taka', 'tk', 'komano', 'komanu', 'komabo', 'komate', 'komale', 'barano', 'baranu', 'barabo', 'barate', 'barale', 'uchit', 'rakhbo', 'rakha', 'rakhle', 'thaka', 'kora', 'beshi', 'kom', 'dile', 'te', 'niye', 'jonno', 'ekta', 'akta',
            'price', 'prices', 'list', 'catalog', 'it', 'this', 'that', 'its', 'these', 'my', 'our', 'your', 'since', 'from',
            'should', 'keep', 'more', 'most', 'recommend', 'recommended', 'best', 'increase', 'decrease',
        ];
    }

    /**
     * Resolve pure standalone greeting, acknowledgement, or farewell intent without LLM overhead.
     */
    public static function classifyStandaloneGreeting(string $question): ?string
    {
        $normalized = trim(preg_replace('/[.!?,।]+$/u', '', mb_strtolower($question)) ?? '');
        if (! preg_match(
            '/^(?:(?:হাহা(?:হা)?|haha(?:ha)?)\s+)?(?:হ্যালো|হাই|সালাম|আসসালামু\s*আলাইকুম|নমস্কার|শুভ\s*(?:সকাল|দুপুর|বিকাল|সন্ধ্যা|রাত্রি)|কেমন\s*(?:আছো|আছেন)|ভালো\s*আছো|ধন্যবাদ|থ্যাংকস|ওকে|ঠিক\s*আছে|আচ্ছা|জি(?:\s*জি)?|জ্বি(?:\s*জ্বি)?|হুম+|হুঁ|বিদায়|টাটা|বাই|আল্লাহ\s*হাফেজ|খোদা\s*হাফেজ|আবার\s*কথা\s*হবে|hello|hi|hey|assalamu\s*alaikum|good\s*(?:morning|afternoon|evening)|how\s*are\s*you|ok|okay|hm+|umm+|accha|acha|ji(?:\s*ji)?|hahaha|haha|thanks|thank\s*you|bye(?:\s*bye)?|ok(?:ay)?\s*bye|good\s*bye|good\s*night|see\s*you(?:\s*later)?|ta\s*ta|tata|allah\s*haf(?:e|i)z|khoda\s*hafez)$/iu',
            $normalized
        )) {
            return null;
        }

        if (preg_match('/^(?:(?:হাহা(?:হা)?|haha(?:ha)?)\s+)?(?:ধন্যবাদ|থ্যাংকস|thanks|thank\s*you)$/iu', $normalized)) {
            return 'thanks';
        }
        if (preg_match('/^(?:ওকে|ঠিক\s*আছে|আচ্ছা|জি(?:\s*জি)?|জ্বি(?:\s*জ্বি)?|হুম+|হুঁ|ok|okay|hm+|umm+|accha|acha|ji(?:\s*ji)?|hahaha|haha)$/iu', $normalized)) {
            return 'ack';
        }
        if (preg_match('/^(?:বিদায়|টাটা|বাই|আল্লাহ\s*হাফেজ|খোদা\s*হাফেজ|আবার\s*কথা\s*হবে|bye(?:\s*bye)?|ok(?:ay)?\s*bye|good\s*bye|good\s*night|see\s*you(?:\s*later)?|ta\s*ta|tata|allah\s*haf(?:e|i)z|khoda\s*hafez)$/iu', $normalized)) {
            return 'farewell';
        }
        if (preg_match('/^(?:hello|hi|hey|good\s*(?:morning|afternoon|evening)|how\s*are\s*you)$/i', $normalized)) {
            return 'english_greeting';
        }

        return 'bangla_greeting';
    }

    public static function selfContainedPhraseRegex(): string
    {
        return '/(cash on delivery|advance for|cancel after the parcel|handed to courier|stitching defect|share my phone number|external marketers|pricing change without|promotional codes on one|phone number ki third party|third party marketing agency|dynamic bhabe change|automatic washing machine|how is my data encrypted|encryption standards|privacy policy|terms and conditions)/ui';
    }

    public static function ellipticalOpenerRegex(): string
    {
        return '/^(and\s+|what\s+about\s+|how\s+about\s+|ar\s+|aar\s+|ebong\s+|আর\s+|এবং\s+)/ui';
    }

    public static function englishBanglishPronounRegex(): string
    {
        return '/\b(it|this|that|them|they|these|those|its|their|his|her|he|she|him|eta|ota|sheta|eita|oita|sheita|etar|otar|shetar|eitar|oitar|tader|tar|taderke|unader|oder|taderki|uni|onar|unar|ager\s*ta|ager\s*tar|onno\s*ta|onno\s*tar|porer\s*ta|porer\s*tar|dutoi|duto|duitai|duita|ubhoi|otai|etai|kalota|shadata|lalta|neelta|chotota|borota|notunta)\b/ui';
    }

    public static function bengaliPronounRegex(): string
    {
        return '/(?:^|[^\p{L}\p{M}\p{N}])(এটা|ওটা|সেটা|এইটা|ওইটা|সেইটা|এটার|ওটার|সেটার|এইটার|ওইটার|সেইটার|এগুলোর|ওগুলোর|এইগুলোর|ওইগুলোর|এগুলো|ওগুলো|এইগুলো|ওইগুলো|তারা|তাদের|তার|তাঁর|তাদেরকে|উনাদের|ওদের|উনি|তিনি|ওনার|উনার|আগেরটা|আগেরটার|আগেরটি|আগেরটির|পরেরটা|পরেরটার|পরেরটি|পরেরটির|অন্যটা|অন্যটার|অন্যটি|অন্যটির|দুটোই|দুটো|দুইটাই|দুইটা|উভয়|উভয়টি|উভয়টার|ওটাই|এটাই|সেইটাই|কালোটা|কালোটি|কালোটার|কালোটির|সাদাটা|সাদাটি|সাদাটার|সাদাটির|লালটা|লালটি|লালটার|লালটির|নীলটা|নীলটি|নীলটার|নীলটির|সবুজটা|সবুজটি|হলুদটা|হলুদটি|মেরুনটা|মেরুনটি|বড়টা|বড়টি|ছোটটা|ছোটটি|নতুনটা|নতুনটি)(?:$|[^\p{L}\p{M}\p{N}])/u';
    }

    public static function bengaliColorDemonstrativeRegex(): string
    {
        return '/(?:^|[^\p{L}\p{M}\p{N}])(কালোটা|কালোটি|কালোটার|কালোটির|সাদাটা|সাদাটি|সাদাটার|সাদাটির|লালটা|লালটি|লালটার|লালটির|নীলটা|নীলটি|নীলটার|নীলটির|সবুজটা|সবুজটি|হলুদটা|হলুদটি|মেরুনটা|মেরুনটি|বড়টা|বড়টি|ছোটটা|ছোটটি|নতুনটা|নতুনটি)(?:$|[^\p{L}\p{M}\p{N}])/u';
    }

    /**
     * Regexes matching subject-less short follow-up queries.
     *
     * @return list<string>
     */
    public static function subjectlessShortQueryPatterns(): array
    {
        return [
            '/^(কত\s*দিন\s*(সময়\s*)?(লাগবে|লাগে|হবে)\??)$/ui',
            '/^(koto\s*din\s*(somoy\s*)?(lagbe|lage|hobe)\??)$/ui',
            '/^(how\s+long(\s+does\s+it\s+take)?\??)$/ui',
            '/^((?:চার্জ|ফি|খরচ|cost|fee|charge)\s*কত\??|কত\s*(?:চার্জ|ফি|খরচ)\??)$/ui',
            '/^(charge\s*koto\??|koto\s*charge\??|fee\s*koto\??|koto\s*fee\??|how\s+much\s+is\s+the\s+fee\??|what\s+is\s+the\s+fee\??)$/ui',
            '/^(কবে\s*পাবো\??|কবে\s*আসবে\??|kobe\s*pabo\??|kobe\s*ashbe\??|when\s+will\s+i\s+get\s+it\??)$/ui',
            '/^(দেরি\s*হলে\s*(কি|কী)\s*(করব|করবো|করণীয়|করণীয়|করতে\s*হবে)\??|deri\s*hole\s*ki\s*(korbo|korte\s*hobe)\??|(late|delayed)\s*হলে\s*(কি|কী)\s*(করব|করবো|করণীয়|করণীয়|করতে\s*হবে)\??)$/ui',
            '/^(what\s+(should\s+i\s+do\s+|to\s+do\s+|happens\s+)?if\s+(i\s+am\s+|it\s+is\s+)?(late|delayed)\??|what\s+if\s+(i\s+am\s+|it\s+is\s+)?(late|delayed)\??)$/ui',
            '/^((?:বাড়ানো|এক্সটেন্ড)\s*(কি\s*)?(যাবে|যায়|করা\s*যাবে|করা\s*যায়|সম্ভব)\??|extend\s*(kora\s*)?(jabe|jay)\??)$/ui',
            '/^((can\s+i|how\s+to|how\s+do\s+i)\s+(extend|renew|reschedule)\??)$/ui',
            '/^(ট্র্যাক\s*করব\s*কীভাবে\??|ট্র্যাকিং\s*কীভাবে\??|track\s*kivabe\??|tracking\s*kivabe\??)$/ui',
            '/^(দাম\s*কত\??|কত\s*দাম\??|dam\s*koto\??|price\s*koto\??|how\s+much\??)$/ui',
            '/^(সাইজ\s*(কি\s*)?আছে\??|size\s*ache\??|available\s*size\??)$/ui',
            '/^(কালার\s*(ভ্যারিয়েন্ট\s*)?(কি\s*কি\s*)?আছে\??|color\s*(variant\s*)?ache\??)$/ui',
            '/^((কীভাবে|কিভাবে)\s*অর্ডার\s*(করব|করবো|করা\s*যায়|করতে\s*হবে)\??)$/ui',
            '/^(kivabe\s*order\s*(korbo|kora\s*jay|korte\s*hobe)?\??|order\s*kivabe\??|how\s*(to|can\s*i)\s*order\??)$/ui',
            '/^(অর্ডার\s*(করতে|দিতে)\s*চাই\??|order\s*korte\s*chai\??|নিতে\s*চাই\??|nite\s*chai\??|কিনতে\s*চাই\??|kinte\s*chai\??)$/ui',
            '/^((আমার\s+)?(পার্সেল|অর্ডার|প্যাকেজ|ডেলিভারি)\s*(কই|কোথায়|কোথাই|কখন\s*আসবে|কবে\s*পাব|কোন\s*পর্যায়ে)\??)$/ui',
            '/^((amar\s+)?(parcel|order|package|delivery)\s*(kothay|koi|kotay|kokhon\s*ashbe|kobe\s*pabo|status)\??)$/ui',
            '/^((where\s+is\s+(my\s+)?(parcel|order|package|delivery))\??)$/ui',
            '/^(where\s+is\s+it(\s+located)?\??)$/ui',
            '/^(কোথায়\s*(অবস্থিত|পাব|পাওয়া\s*যায়)\??)$/ui',
            '/^(?:ok\s*[\.,]?\s*)?(?:amake\s+|আমাকে\s+)?(?:details|বিস্তারিত|বিবরণ|specs?|specification|configuration|features?|বৈশিষ্ট্য)\s*(?:bolo|bolen|janaw|janan|বলুন|বলো|জানাও|জানান|দাও|দিন|tell\s*me)?\??$/ui',
            '/^(?:ok\s*[\.,]?\s*)?(?:tell\s+me\s+)?(?:more\s+)?(?:details|info|specs?)\??$/ui',
            '/^(?:ok\s*[\.,]?\s*)?(?:er|etar|shetar|itar|এর|এটার|সেটার)\s+(?:details|বিস্তারিত|বিবরণ|specs?|specification|configuration|features?|বৈশিষ্ট্য)\s*(?:ki|bolo|bolen|janan|janaw|কী|বলুন|বলো|জানাও|জানান)?\??$/ui',
            '/^(?:ok\s*[\.,]?\s*)?(?:details|বিস্তারিত|বিবরণ)\s*(?:bolo|bolen|janaw|janan|বলুন|বলো|জানাও|জানান|দাও|দিন)?\??$/ui',
            '/^(?:ok\s*[\.,]?\s*)?(?:configuration|specs?|specification|features?|বৈশিষ্ট্য)\s*(?:ki|কী)\??$/ui',
        ];
    }

    /**
     * Regexes matching out-of-domain non-commerce queries.
     *
     * @return list<string>
     */
    public static function oodNonCommercePatterns(): array
    {
        return [
            '/(আজকের\s*আবহাওয়া|weather|temperature|বৃষ্টি\s*হবে|weather\s*forecast)/ui',
            '/(world\s*cup|football\s*score|cricket\s*score|খেলা\s*কবে|score\s*koto)/ui',
            '/(tell\s*me\s*a\s*joke|কৌতুক|funny\s*story|sing\s*a\s*song)/ui',
            '/(capital\s+of|president\s+of|prime\s+minister|who\s+won|ইতিহাস\s+বলো)/ui',
            '/(write\s+(a\s+)?python|write\s+(a\s+)?code|script|program|coding|কোড\s+লিখে\s+দাও)/ui',
        ];
    }

    /**
     * Conversational pleasantry cues and trailing filler words ignored during turn extraction.
     *
     * @return array{cues: list<string>, particles: list<string>}
     */
    public static function conversationalPleasantryCues(): array
    {
        return [
            'cues' => [
                'thanks', 'thank you', 'ok', 'okay', 'cool', 'great', 'awesome',
                'hi', 'hello', 'hey', 'hello again', 'got it', 'sure', 'dhonnobad',
                'thank you so much', 'you are very welcome', 'welcome',
                'ধন্যবাদ', 'থ্যাংকস', 'ঠিক আছে', 'আচ্ছা', 'জি', 'হ্যাঁ', 'না', 'ji', 'ha', 'haa', 'na',
            ],
            'particles' => ['so', 'much', 'very', 'too', 'again', 'there', 'you'],
        ];
    }

    /**
     * Ordered map of topic identifiers to turn-detection regex patterns.
     *
     * @return array<string, string>
     */
    public static function topicKeywordMap(): array
    {
        return [
            'Return_Exchange'      => '/(return|refund|exchange|ফেরত|রিটার্ন|রিফান্ড|বদলানো|চেঞ্জ|না\s+মিললে)/ui',
            'Delivery'             => '/(delivery|shipping|ডেলিভারি|কুরিয়ার|courier|পার্সেল|parcel|শিপিং)/ui',
            'Warranty'             => '/(warranty|guarantee|ওয়ারেন্টি|গ্যারান্টি|ভাঙা|নষ্ট|defect|damage|বোতাম|সেলাই)/ui',
            'Payment'              => '/(payment|bkash|bikash|nagad|card|পেমেন্ট|বিকাশ|নগদ|কার্ড|cod|ক্যাশ\s+অন)/ui',
            'Order_Tracking'       => '/(#\d{3,8}|order\s+#?\d+|অর্ডার\s+#?\d+|consignment)/ui',
            'Product_Inquiry'      => '/(সাইজ|size|কালার|color|রং|মডেল|model|stock|available|পাওয়া|পাওয়া|ফিচার|feature|spec|ram|মেমোরি|ডাক্তার|doctor|package|মেনু|menu|item|product|পণ্য|দাম|price)/ui',
            'Free_Trial'           => '/(free trial|trial|ট্রায়াল)/ui',
            'WhatsApp_Integration' => '/(whatsapp|হোয়াটসঅ্যাপ)/ui',
            'Telegram_Integration' => '/(telegram|টেলিগ্রাম)/ui',
            'Billing_Invoices'     => '/(invoice|billing|bill|ইনভয়েস)/ui',
            'API_Keys'             => '/(api key|rate limit)/ui',
        ];
    }

    /**
     * Ordered map of expected entity type cue regexes for pronoun/candidate filtering.
     *
     * @return array<string, string>
     */
    public static function expectedEntityTypePatterns(): array
    {
        return [
            'Product'    => '/(দাম|price|cost|টাকা|খরচ|সাইজ|size|কালার|color|রং|fabric|কাপড়|মডেল|model|spec|feature|ram|warranty|stock|available|পাওয়া|পাওয়া|ফি|চার্জ|fee|charge|মেনু|menu|ডাক্তার|doctor|package|item|product|পণ্য)/ui',
            'Order'      => '/(কবে\s*পাবো|kobe\s*pabo|when\s+will\s+i\s+get|when\s+will\s+it\s+arrive|কবে\s*আসবে|পৌঁছাবে|ডেলিভারি|delivery|ট্র্যাক|track|tracking|কুরিয়ার|courier|পার্সেল|parcel|অর্ডার|order)/ui',
            'Preference' => '/(আমার\s*সাইজ|amar\s*size|আমার\s*পছন্দ|preference)/ui',
        ];
    }

    public static function banglaApparelKeywordsGroup(): string
    {
        return 'পাঞ্জাবি|পোলো|শার্ট|জিন্স|প্যান্ট|জ্যাকেট|কুর্তি|শাড়ি|টি-শার্ট|ব্লেজার|হুডি';
    }

    /**
     * Root loanwords and nouns ending in টি/টি-র or টার whose stems must not be stripped.
     *
     * @return array{ti_roots: list<string>, tar_roots: list<string>}
     */
    public static function bengaliDefinitiveRootExceptions(): array
    {
        return [
            'ti_roots' => [
                'চিঠি', 'মাটি', 'ঘটি', 'বাটি', 'ছুটি', 'খুঁটি', 'ঘাঁটি', 'কাঠি', 'গুটি', 'পেটি',
                'খাঁটি', 'মিষ্টি', 'বৃষ্টি', 'রুটি', 'দৃষ্টি', 'সৃষ্টি', 'কৃষ্টি',
                'কোয়ালিটি', 'কোয়ালিটি', 'সিকিউরিটি', 'কমিউনিটি', 'ইউনিটি', 'ওয়ারেন্টি', 'ওয়ারেন্টি', 'গ্যারান্টি',
                'লটারি', 'সিটি', 'পার্টি', 'ডিউটি', 'প্রোপার্টি', 'প্রপার্টি', 'কমিটি', 'ভ্যারাইটি', 'অ্যাক্টিভিটি',
                'ক্যাপাসিটি', 'সেফটি', 'পকেট', 'প্যাকেট', 'সোসাইটি',
            ],
            'tar_roots' => [
                'ওয়াটার', 'ওয়াটার', 'কম্পিউটার', 'মাস্টার', 'রাউটার', 'মিটার', 'সেন্টার', 'ফিল্টার',
                'প্রিন্টার', 'হিটার', 'স্কুটার', 'টুইটার', 'পোস্টার', 'স্টার্টার', 'কাস্টমার', 'ক্যারেক্টার',
                'চ্যাপ্টার', 'সেক্রেটার', 'মিনিস্টার', 'ব্যাটার', 'শাটার',
            ],
        ];
    }

    /**
     * Material, fabric, weave, and color attributes subordinate to independent product entities.
     *
     * @return list<string>
     */
    public static function attributeOrMaterialTokens(): array
    {
        return [
            'mulberry silk', 'raw silk', 'pure silk', 'silk', 'tussar silk',
            'cotton', 'pure cotton', 'combed cotton', 'egyptian cotton', 'pique cotton', 'mercerized cotton',
            'denim', 'stretch denim', 'spandex', 'lycra', 'linen', 'chiffon', 'georgette',
            'viscose', 'polyester', 'nylon', 'ripstop nylon', 'wool', 'cashmere', 'velvet',
            'fleece', 'rayon', 'satin', 'twill', 'jersey', 'leather', 'chanderi cotton silk',
            'chanderi silk', 'zardozi threadwork', 'zardozi', 'zari', 'embroidery',
            'mesh lining', 'dwr coating', 'dwr',
            'তুঁত সিল্ক', 'তুত সিল্ক', 'সিল্ক', 'খাঁটি সিল্ক', 'পিওর সিল্ক',
            'কটন', 'সুতি', 'খাঁটি কটন', 'ডেনিম', 'স্প্যানডেক্স', 'নাইলন',
            'লিনেন', 'জর্জেট', 'ভেলভেট', 'পলিয়েস্টার', 'পলিয়েস্টার', 'চান্দেরি',
            'জরদৌসি', 'এমব্রয়ডারি', 'এমব্রয়ডারি', 'সুতা', 'সুতোর কাজ',
            'charcoal black', 'vintage blue', 'olive green', 'mustard yellow',
            'pastel pink', 'forest green', 'matte black', 'navy blue', 'royal blue',
            'deep maroon', 'crimson red', 'white', 'black', 'red', 'blue', 'green', 'yellow',
            'চারকোল ব্ল্যাক', 'ভিন্টেজ ব্লু', 'অলিভ গ্রিন', 'সরিষা হলুদ',
            'প্যাস্টেল পিংক', 'ফরেস্ট গ্রিন', 'ম্যাট ব্ল্যাক', 'নেভি ব্লু',
            'ডিপ মেরুন', 'ক্রিমসন রেড', 'কালো', 'সাদা', 'নীল', 'লাল', 'সবুজ', 'হলুদ',
        ];
    }

    /**
     * Generic category nouns subordinated when a more specific named candidate exists.
     *
     * @return list<string>
     */
    public static function genericProductCategoryNouns(): array
    {
        return [
            'পাঞ্জাবি', 'পোলো', 'শার্ট', 'জিন্স', 'প্যান্ট', 'জ্যাকেট', 'কুর্তি', 'শাড়ি', 'টি-শার্ট', 'ব্লেজার', 'হুডি',
            'ল্যাপটপ', 'ফোন', 'মোবাইল', 'কম্পিউটার', 'ঘড়ি', 'জুতো', 'জুতা', 'ব্যাগ',
            'panjabi', 'polo', 'shirt', 'jeans', 'pant', 'jacket', 'kurti', 'saree', 'shari', 't-shirt', 'blazer', 'hoodie',
            'laptop', 'phone', 'mobile',
        ];
    }

    /**
     * Stopwords/pronouns/units filtered from candidate entity extraction in contextual resolution.
     *
     * @return list<string>
     */
    public static function contextEntityStopWords(): array
    {
        return [
            'ei', 'oi', 'shei', 'eta', 'ota', 'sheta', 'eita', 'oita', 'etar', 'otar', 'shetar',
            'er', 'ar', 'aar', 'ta', 'to', 'tar', 'gulo', 'te', 'ti',
            'it', 'this', 'that', 'them', 'these', 'those', 'its', 'their', 'what', 'how', 'when', 'where', 'who', 'why',
            'can', 'could', 'would', 'should', 'shall', 'may', 'might', 'must', 'will', 'do', 'did', 'does',
            'have', 'has', 'had', 'am', 'is', 'are', 'was', 'were', 'want', 'need', 'please', 'kindly',
            'ami', 'apni', 'tumi', 'amra', 'apnara', 'amar', 'apnar', 'tomar',
            'আমি', 'আপনি', 'তুমি', 'আমরা', 'আপনার', 'আমার', 'তোমার', 'আমাদের', 'তাদের', 'তার',
            'এটা', 'ওটা', 'সেটা', 'এইটা', 'ওইটা', 'সেইটা', 'এটার', 'ওটার', 'সেটার',
            'এটি', 'এটির', 'ওটি', 'ওটির', 'সেটি', 'সেটির', 'এইটি', 'ওইটি', 'সেইটি',
            'ওটাই', 'ওটায়', 'সেটাই', 'সেটায়', 'এটাই', 'এটায়', 'এটাতেই', 'ওটাতেই', 'সেটাতেই', 'তাতেই', 'তাতে',
            'ওয়া', 'ওয়া',
            'দাম', 'price', 'cost', 'টাকা', 'ডেলিভারি', 'delivery', 'শিপিং', 'shipping',
            'রিটার্ন', 'return', 'রিফান্ড', 'refund', 'ওয়ারেন্টি', 'warranty', 'গ্যারান্টি', 'guarantee', 'পেমেন্ট', 'payment',
            'চার্জ', 'charge', 'ফি', 'fee', 'অর্ডার', 'order', 'পার্সেল', 'parcel', 'কুরিয়ার', 'courier',
            'thanks', 'thank you', 'ধন্যবাদ', 'help', 'support', 'yes', 'no', 'জি', 'হ্যাঁ', 'না', 'okay', 'sure',
            'product', 'পণ্য', 'item', 'details', 'feature', 'features', 'info', 'subscription',
            'বছর', 'মাস', 'দিন', 'সপ্তাহ', 'ঘণ্টা', 'স্টক', 'stock', 'স্টকে', 'চেম্বার', 'chamber', 'অফিস', 'office', 'দোকান', 'shop',
            'করা', 'করার', 'করতে', 'হওয়া', 'হওয়ার', 'হতে', 'জানা', 'জানার', 'জানতে',
            'বৃষ্টি', 'বৃষ্টির', 'বৃষ্টিতে', 'শীত', 'শীতের', 'গরম', 'গরমে', 'রোদে', 'দিনে', 'রাতে', 'সকালে', 'বিকালে', 'সন্ধ্যায়', 'সন্ধ্যায়',
            'খাঁটি', 'তুঁত', '১০০%', '100%', 'অন্যতম', 'জনপ্রিয়', 'জনপ্রিয়', 'কোয়ালি', 'কোয়ালিটি', 'কোয়ালিটি', 'quality',
            'কালেকশন', 'কালেকশনে', 'প্রিমিয়াম', 'প্রিমিয়াম', 'সেশন', 'সেশনের', 'বিজ্ঞপ্তি',
            'am', 'pm', 'a.m.', 'p.m.', "o'clock", 'today', 'tomorrow', 'tonight', 'yesterday',
            'system', 'platform', 'website', 'app', 'application', 'store', 'company', 'team',
        ];
    }
}
