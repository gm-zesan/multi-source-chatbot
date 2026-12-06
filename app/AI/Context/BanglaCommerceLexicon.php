<?php

declare(strict_types=1);

namespace App\AI\Context;

/**
 * Single canonical source of truth for Bangla, Banglish, and English unicode normalization,
 * stopwords, inflection stems, non-customer DLP subjects, and bilingual commerce tokens.
 */
final class BanglaCommerceLexicon
{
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
            'সব', 'সকল', 'সবগুলো', 'সবগুলোর', 'তালিকা', 'লিস্ট', 'দাও', 'দিন', 'দেন', 'রাখব', 'রাখা', 'থাকা', 'থাকে', 'থাকলে', 'থাকবে', 'উচিত', 'বাড়ানো', 'কমানো', 'হয়', 'হয়েছে', 'হলো', 'হইছে', 'হবে', 'হচ্ছে', 'হচ্ছিল', 'আসছে', 'এসেছে', 'চলছে', 'কিনা',
            'বেশি', 'কম', 'অধিক', 'দরকার', 'প্রয়োজন', 'ভালো', 'ভাল', 'অনুযায়ী', 'ভিত্তিক', 'হিসেবে', 'জানতে', 'চাইছি', 'চাই', 'যে', 'আমার', 'আমি', 'আমরা', 'আপনি', 'আপনার', 'তোমার', 'আর', 'এবং',
            'বিজনেস', 'বিজনেসের', 'ব্যবসা', 'ব্যবসার', 'দোকান', 'দোকানের', 'স্টোর', 'স্টোরের', 'মাস', 'মাসের', 'দিন', 'দিনের', 'সপ্তাহ', 'সপ্তাহের', 'বছর', 'বছরের', 'সাল', 'সালের', 'গত', 'চলতি', 'আজ', 'আজকে', 'আজকের', 'গতকাল', 'গতকালের',
            'থেকে', 'নিয়ে', 'জন্য', 'ব্যাপারে', 'বিষয়ে', 'করে', 'করুন', 'করো', 'করি', 'আচ্ছা', 'তো', 'যদি', 'তবে', 'তাহলে', 'কীভাবে', 'কিভাবে', 'কেন', 'একটা', 'একটি', 'শুধু', 'মাত্র', 'বা', 'ও',
            'হ্যালো', 'হাই', 'সালাম', 'আসসালামু', 'আলাইকুম', 'নমস্কার', 'ধন্যবাদ', 'থ্যাংকস', 'ওকে',
            'ভাই', 'ভাইয়া', 'আপু', 'দাদা', 'স্যার', 'দয়া', 'আমাকে', 'একটু', 'কিছু', 'কোনো', 'বাকি',
            'এটার', 'এটির', 'এগুলোর', 'ওটার', 'ওটির', 'এটি', 'ওটি', 'তার', 'এই', 'ঐ', 'এটা', 'ওটা',
            'stock', 'inventory', 'available', 'sku', 'এসকেইউ', 'কোড', 'code', 'অর্ডার', 'অর্ডারের', 'অর্ডারগুলো', 'সংখ্যা', 'order', 'orders', 'how', 'many', 'much', 'is', 'are', 'the', 'of', 'in', 'to', 'for', 'from', 'with', 'about', 'and', 'or', 'er', 'ar', 'ebong',
            'ঈদ', 'ঈদে', 'ঈদের', 'eid', 'করলে', 'রাখলে', 'বান্ডেল', 'বান্ডল', 'কম্বো', 'অফার', 'আইডিয়া', 'bundle', 'offer', 'idea', 'rakhle', 'korle', 'kore', 'bhalo', 'valo', 'komabo', 'barabo', 'hocche', 'hoise', 'cholche', 'eseche', 'asche',
            'খরচ', 'খরচের', 'উপায়', 'টেবিল', 'টেবিলে', 'আকারে', 'table', 'ছক', 'kemon', 'hoy',
            'product', 'products', 'produkter', 'item', 'items', 'category', 'categories', 'wise', 'all', 'every', 'total', 'summary', 'status', 'check', 'show', 'me',
            'sale', 'sales', 'revenue', 'profit', 'margin', 'net', 'gross', 'financial', 'business', 'store', 'shop', 'company', 'cost', 'value', 'valuation', 'unit', 'units', 'average', 'aov', 'discount', 'off', 'less', 'reduce', 'after', 'remain', 'remains', 'remaining',
            'today', 'yesterday', 'day', 'days', 'week', 'weekly', 'month', 'monthly', 'year', 'yearly', 'last', 'this', 'current',
            'hello', 'hi', 'hey', 'ok', 'okay', 'thanks', 'thank', 'you', 'please', 'plz', 'tell', 'give', 'want', 'know', 'what', 'which', 'out',
            'bhai', 'vai', 'vaiya', 'apu', 'dada', 'bhaijan', 'kichu', 'kisu', 'kono', 'kon', 'konta', 'kontay', 'kontar', 'amader', 'ami', 'amra', 'apni', 'apnar', 'amar', 'tomar', 'accha', 'acha', 'toh', 'sob', 'shob',
            'koyta', 'koto', 'ache', 'ase', 'nai', 'nei', 'hobe', 'kina', 'ki', 'ta', 'ti', 'gulo', 'naki', 'bolo', 'bolun', 'jante', 'chay', 'chai', 'korte', 'janan', 'dekhan', 'thakle', 'thake',
            'dam', 'mulya', 'taka', 'tk', 'komano', 'komabo', 'komate', 'komale', 'barano', 'barabo', 'barate', 'barale', 'uchit', 'rakhbo', 'rakha', 'rakhle', 'thaka', 'kora', 'beshi', 'kom', 'dile', 'te', 'niye', 'jonno', 'ekta', 'akta',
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
            '/^(?:হ্যালো|হাই|সালাম|আসসালামু\s*আলাইকুম|নমস্কার|শুভ\s*(?:সকাল|দুপুর|বিকাল|সন্ধ্যা|রাত্রি)|কেমন\s*(?:আছো|আছেন)|ভালো\s*আছো|ধন্যবাদ|থ্যাংকস|ওকে|ঠিক\s*আছে|বিদায়|টাটা|বাই|আল্লাহ\s*হাফেজ|খোদা\s*হাফেজ|আবার\s*কথা\s*হবে|hello|hi|hey|assalamu\s*alaikum|good\s*(?:morning|afternoon|evening)|how\s*are\s*you|ok|okay|thanks|thank\s*you|bye(?:\s*bye)?|ok(?:ay)?\s*bye|good\s*bye|good\s*night|see\s*you(?:\s*later)?|ta\s*ta|tata|allah\s*haf(?:e|i)z|khoda\s*hafez)$/iu',
            $normalized
        )) {
            return null;
        }

        if (preg_match('/^(?:ধন্যবাদ|থ্যাংকস|thanks|thank\s*you)$/iu', $normalized)) {
            return 'thanks';
        }
        if (preg_match('/^(?:ওকে|ঠিক\s*আছে|ok|okay)$/iu', $normalized)) {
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
}
