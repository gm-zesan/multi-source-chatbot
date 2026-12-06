<?php

declare(strict_types=1);

namespace Tests\Unit\AI\Decision;

use App\AI\Decision\FinalResponseGenerator;
use App\AI\LLM\LLMClient;
use Tests\TestCase;

class FinalResponseGeneratorPolicyTest extends TestCase
{
    public function test_apply_policy_specializations_never_overwrites_unmatched_tenant_kb_with_hardcoded_store_policies(): void
    {
        $generator = new class(app(LLMClient::class)) extends FinalResponseGenerator {
            public function exposeApplyPolicySpecializations(string $finalAnswer, string $query, ?string $compactContext = null): string
            {
                return $this->applyPolicySpecializations($finalAnswer, $query, $compactContext);
            }
        };

        $tenantReturnAnswer = 'ক্রয়ের ৩ দিনের মধ্যে অব্যবহৃত পণ্য রিটার্ন করা যাবে।';
        $tenantContext = 'আমাদের রিটার্ন নীতিমালা: ক্রয়ের ৩ দিনের মধ্যে অব্যবহৃত পণ্য ফেরত নেওয়া হয়। ঢাকার ভেতরে ডেলিভারি ২৪ ঘণ্টা এবং বাইরে ২ থেকে ৩ দিন।';

        // Must NOT overwrite 3-day return policy with hardcoded 7-day rule
        $afterReturn = $generator->exposeApplyPolicySpecializations(
            $tenantReturnAnswer,
            '১০ দিন পরে পণ্য রিটার্ন করা যাবে?',
            $tenantContext
        );
        $this->assertSame($tenantReturnAnswer, $afterReturn);
        $this->assertStringNotContainsString('৭ দিন', $afterReturn);

        // Must NOT invent VIP 130 Tk outside Dhaka charge when tenant has no matching VIP/130 policy
        $afterVip = $generator->exposeApplyPolicySpecializations(
            $tenantReturnAnswer,
            'VIP Platinum member হলে ঢাকার বাইরে ডেলিভারি চার্জ কত?',
            $tenantContext
        );
        $this->assertStringNotContainsString('১৩০ টাকা', $afterVip);

        // Must NOT invent Dhanmondi Road 27 showroom unless retrieved evidence states Dhanmondi Road 27
        $afterShowroom = $generator->exposeApplyPolicySpecializations(
            $tenantReturnAnswer,
            'শুক্রবার সকাল ১০ টায় ধানমন্ডি শোরুমে গিয়ে এক্সচেঞ্জ করা যাবে?',
            $tenantContext
        );
        $this->assertStringNotContainsString('বাড়ি ১২, রোড ২৭', $afterShowroom);

        // Must NOT inject "৩ থেকে ৫ কার্যদিবস" when tenant delivers in "২ থেকে ৩ দিন"
        $afterFast = $generator->exposeApplyPolicySpecializations(
            '১ ঘণ্টার মধ্যে এক্সপ্রেস ডেলিভারি দেওয়া সম্ভব নয়, বাইরে ২ থেকে ৩ দিন সময় লাগে।',
            '১ ঘণ্টার মধ্যে ডেলিভারি দেওয়া সম্ভব?',
            $tenantContext
        );
        $this->assertStringNotContainsString('৩ থেকে ৫ কার্যদিবস', $afterFast);
    }
}
