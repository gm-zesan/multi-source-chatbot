<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Models\AnalyticsOrder;
use App\Models\AnalyticsProduct;
use App\Models\User;
use App\Models\Workspace;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerAiChatControllerTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::create([
            'name' => 'Demo E-commerce Store',
            'slug' => 'demo-store',
        ]);

        $this->owner = User::create([
            'name'         => 'Owner Zesan',
            'email'        => 'owner@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
        ]);
    }

    public function test_unauthenticated_user_cannot_access_owner_ai_chat(): void
    {
        $response = $this->postJson(route('owner-ai.ask'), [
            'question' => 'আজকের সেলস কত?',
        ]);

        $response->assertStatus(401);
    }

    public function test_empty_question_fails_validation(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => '',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['question']);
    }

    public function test_suggestions_endpoint_returns_valid_prompt_chips(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson(route('owner-ai.suggestions'));

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
            ])
            ->assertJsonStructure([
                'status',
                'suggestions' => [
                    '*' => ['text', 'label'],
                ],
            ]);

        $suggestions = collect($response->json('suggestions'));
        $this->assertTrue($suggestions->contains('label', '📈 লাভ ও মার্জিন'));
        $this->assertTrue($suggestions->contains('label', '💬 মেসেজ ও ব্যালেন্স হিসাব'));
        $this->assertFalse($suggestions->contains('label', '📑 কাস্টমার ব্যালেন্স ও ডিউ'));
    }

    public function test_owner_can_inquire_about_todays_sales(): void
    {
        $customer = \App\Models\AnalyticsCustomer::create([
            'workspace_id'    => $this->workspace->id,
            'name'            => 'Customer One',
            'phone'           => '01811223344',
            'orders_count'    => 1,
            'total_spend'     => 5000.0,
            'current_balance' => 0.0,
        ]);

        $salesperson = \App\Models\AnalyticsSalesperson::create([
            'workspace_id'  => $this->workspace->id,
            'name'          => 'Main Sales Rep',
            'employee_code' => 'EMP-01',
            'email'         => 'rep@example.com',
            'phone'         => '01711223344',
        ]);

        // Seed today's order
        AnalyticsOrder::create([
            'workspace_id'   => $this->workspace->id,
            'customer_id'    => $customer->id,
            'salesperson_id' => $salesperson->id,
            'order_number'   => 'ORD-101',
            'total_amount'   => 5000.0,
            'net_amount'     => 5000.0,
            'status'         => 'completed',
            'order_date'     => Carbon::now()->toDateString(),
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'আজকের মোট সেলস ও রেভিনিউ কত?',
            ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
            ])
            ->assertJsonStructure([
                'status',
                'answer',
                'execution_time',
            ]);

        $answer = $response->json('answer');
        $this->assertStringContainsString('আজকের বিক্রয় ও রেভিনিউ সারাংশ', $answer);
        $this->assertStringContainsString('5,000.00', $answer);
        $this->assertStringContainsString('BDT', $answer);
    }

    public function test_owner_can_inquire_about_inventory_stock(): void
    {
        AnalyticsProduct::create([
            'workspace_id'      => $this->workspace->id,
            'name'              => 'Silk Panjabi Navy Blue',
            'sku'               => 'PANJ-001',
            'stock_quantity'    => 2, // low stock
            'unit_price'        => 3500.0,
            'unit_cost'         => 2000.0,
            'reorder_threshold' => 5,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'কোন কোন আইটেমের স্টক কম রয়েছে?',
            ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
            ]);

        $answer = $response->json('answer');
        $this->assertStringContainsString('Silk Panjabi Navy Blue', $answer);
        $this->assertStringContainsString('সতর্কতা', $answer);
    }

    public function test_owner_can_inquire_about_messages_and_costs_and_wallet_balance(): void
    {
        $quota = \App\Models\WorkspaceUsageQuota::currentForWorkspace($this->workspace->id);
        $quota->whatsapp_messages_sent = 120;
        $quota->messenger_messages_sent = 35;
        $quota->save();

        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'আমার কয়টা মেসেজ গেছে এবং কত টাকা খরচ হয়েছে?',
            ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
            ]);

        $answer = $response->json('answer');
        $this->assertStringContainsString('মোট প্রেরিত মেসেজ', $answer);
        $this->assertStringContainsString('WhatsApp', $answer);
        $this->assertStringContainsString('মোট ব্যয় হয়েছে', $answer);
        $this->assertStringContainsString('অবশিষ্ট ওয়ালেট ব্যালেন্স', $answer);
    }

    public function test_virtual_cfo_resolves_multi_turn_context_and_anaphora_from_history(): void
    {
        AnalyticsProduct::create([
            'workspace_id'      => $this->workspace->id,
            'name'              => 'Premium Cotton Panjabi',
            'sku'               => 'COT-PANJ-01',
            'stock_quantity'    => 14,
            'unit_price'        => 2200.0,
            'unit_cost'         => 1200.0,
            'reorder_threshold' => 5,
        ]);

        // Simulated Turn 1: Bot mentioned "Premium Cotton Panjabi"
        $history = [
            [
                'role' => 'user',
                'text' => 'কোন প্রোডাক্টটি বেশি চলছে?',
            ],
            [
                'role' => 'assistant',
                'text' => "🔥 শীর্ষ বিক্রিত পণ্য:\n১. **Premium Cotton Panjabi** — ১৫ টি বিক্রি হয়েছে।",
            ],
        ];

        // Simulated Turn 2: User asks "এটার স্টক কত?" using anaphora
        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'এটার স্টক কত আছে?',
                'history'  => $history,
            ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
            ]);

        $answer = $response->json('answer');
        // Virtual CFO should have resolved "এটার" to "Premium Cotton Panjabi"
        $this->assertStringContainsString('Premium Cotton Panjabi', $answer);
        $this->assertStringContainsString('14', $answer);
        $this->assertStringContainsString('মজুদ পরিমাণ', $answer);
    }

    public function test_owner_can_inquire_about_profit_and_margins(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'আমার বিজনেসের নিট প্রফিট ও মার্জিন কত?',
            ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
            ]);

        $answer = $response->json('answer');
        $this->assertStringContainsString('লাভ ও আর্থিক মার্জিন সারাংশ', $answer);
        $this->assertStringContainsString('গ্রস প্রফিট', $answer);
    }

    public function test_owner_can_ask_open_ended_business_strategy_without_error(): void
    {
        // Even if question does not match any keyword and LLM is offline, it never crashes
        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'আমার ব্যবসার সার্বিক বাণিজ্যিক উন্নতি এবং ভবিষ্যত পরিকল্পনা কেমন হওয়া উচিত?',
            ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
            ]);

        $answer = $response->json('answer');
        $this->assertStringContainsString('ব্যবসার সার্বিক বাণিজ্যিক স্বাস্থ্য', $answer);
        $this->assertStringContainsString('কৌশলগত পরামর্শ', $answer);
    }

    public function test_asking_about_customer_due_clarifies_no_due_ledger_and_does_not_trigger_messaging_quota(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'গ্রাহকদের মোট বাকি বা ডিউ কত টাকা?',
            ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
            ]);

        $answer = $response->json('answer');
        // Must NOT return the messaging quota answer
        $this->assertStringNotContainsString('আপনার ওয়ার্কস্পেসের মেসেজিং, খরচ ও ব্যালেন্স বিবরণী', $answer);
        $this->assertStringNotContainsString('WhatsApp (মেটা ফ্রি কোটা)', $answer);

        // Must clarify that customer due ledger does not apply in this business
        $this->assertStringContainsString('কাস্টমার বাকি বা বাকির খাতা (Customer Due Ledger) সক্রিয় নেই', $answer);
        $this->assertStringContainsString('ক্যাশ অন ডেলিভারি (COD)', $answer);
    }

    public function test_asking_about_customer_cohorts_returns_retention_metrics_without_dues(): void
    {
        \App\Models\AnalyticsCustomer::create([
            'workspace_id'    => $this->workspace->id,
            'name'            => 'Customer Alpha',
            'phone'           => '01811223399',
            'orders_count'    => 2,
            'total_spend'     => 4500.0,
            'current_balance' => 0.0,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'আমাদের নিয়মিত ও রিপিট কাস্টমার কেমন?',
            ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
            ]);

        $answer = $response->json('answer');
        $this->assertStringContainsString('কাস্টমার অ্যানালিটিক্স ও রিটেনশন সারাংশ', $answer);
        $this->assertStringContainsString('রিপিট পারচেজ রেট', $answer);
        $this->assertStringNotContainsString('অপরিশোধিত বাকি', $answer);
    }

    public function test_top_selling_product_suggestion_routes_to_product_performance(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'কোন প্রোডাক্টটি সবচেয়ে বেশি বিক্রি হচ্ছে?',
            ]);

        $response->assertOk()
            ->assertJson([
                'status'         => 'success',
                'tools_executed' => ['product_performance'],
            ]);

        $this->assertStringContainsString('শীর্ষ বিক্রিত ও জনপ্রিয় পণ্যসমূহ', $response->json('answer'));
    }

    public function test_combined_sales_and_profit_query_executes_both_tools(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'আজকের সেলস ও লাভ কত?',
            ]);

        $response->assertOk()
            ->assertJson([
                'status'         => 'success',
                'tools_executed' => ['sales_analytics', 'financial_analytics'],
            ]);

        $answer = $response->json('answer');
        $this->assertStringContainsString('আজকের বিক্রয় ও রেভিনিউ সারাংশ', $answer);
        $this->assertStringContainsString('লাভ ও আর্থিক মার্জিন সারাংশ', $answer);
    }

    public function test_superadmin_can_target_specific_workspace_while_non_superadmin_stays_isolated(): void
    {
        $otherWs = Workspace::create([
            'name' => 'Target Store',
            'slug' => 'target-store',
        ]);

        AnalyticsProduct::create([
            'workspace_id'      => $otherWs->id,
            'name'              => 'Jamani Saree Special',
            'sku'               => 'JAMD-999',
            'stock_quantity'    => 0,
            'unit_price'        => 4500.0,
            'unit_cost'         => 3000.0,
            'reorder_threshold' => 5,
        ]);

        // Non-superadmin cannot read Target Store via workspace_id param
        $ownerRes = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question'     => 'কোন কোন আইটেমের স্টক কম রয়েছে?',
                'workspace_id' => $otherWs->id,
            ]);
        $ownerRes->assertOk();
        $this->assertStringNotContainsString('Jamani Saree Special', $ownerRes->json('answer'));

        // Superadmin can read Target Store via workspace_id param
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $superadmin = User::create([
            'name'         => 'Super CFO',
            'email'        => 'supercfo@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
        ]);
        $superadmin->assignRole('superadmin');

        $superRes = $this->actingAs($superadmin)
            ->postJson(route('owner-ai.ask'), [
                'question'     => 'কোন কোন আইটেমের স্টক কম রয়েছে?',
                'workspace_id' => $otherWs->id,
            ]);
        $superRes->assertOk();
        $this->assertStringContainsString('Jamani Saree Special', $superRes->json('answer'));
    }

    public function test_cfo_includes_widget_conversation_count_in_total_messages(): void
    {
        $quota = \App\Models\WorkspaceUsageQuota::currentForWorkspace($this->workspace->id);
        $quota->conversation_count = 184;
        $quota->save();

        $res = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'আমার কয়টা মেসেজ গেছে?',
            ]);

        $res->assertOk();
        $answer = (string) $res->json('answer');
        $this->assertStringContainsString('184 টি', $answer);
        $this->assertStringContainsString('Web Widget', $answer);
    }

    public function test_specific_product_stock_query_returns_single_product_stock(): void
    {
        AnalyticsProduct::create([
            'workspace_id'      => $this->workspace->id,
            'name'              => 'লিনেন থ্রি-পিস (Linen 3-Piece)',
            'sku'               => 'LIN-3PC-03',
            'stock_quantity'    => 15,
            'unit_price'        => 2200.0,
            'unit_cost'         => 1400.0,
            'reorder_threshold' => 5,
        ]);
        AnalyticsProduct::create([
            'workspace_id'      => $this->workspace->id,
            'name'              => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
            'sku'               => 'JAM-SILK-01',
            'stock_quantity'    => 0,
            'unit_price'        => 4500.0,
            'unit_cost'         => 3000.0,
            'reorder_threshold' => 5,
        ]);

        $res = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'লিনেন থ্রি-পিস এর স্টক কত?',
            ]);

        $res->assertOk();
        $answer = (string) $res->json('answer');
        $this->assertStringContainsString('LIN-3PC-03', $answer);
        $this->assertStringContainsString('15 টি', $answer);
        $this->assertStringNotContainsString('JAM-SILK-01', $answer);

        // Follow-up price & stock questions after stock card resolve cleanly via SKU
        $priceFollowUp = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'এটার দাম কত?',
                'history'  => [
                    ['role' => 'user', 'text' => 'লিনেন থ্রি-পিস এর স্টক কত?'],
                    ['role' => 'assistant', 'text' => $answer],
                ],
            ]);
        $priceFollowUp->assertOk();
        $this->assertStringContainsString('2,200.00', (string) $priceFollowUp->json('answer'));
        $this->assertStringContainsString('LIN-3PC-03', (string) $priceFollowUp->json('answer'));

        // Partial word collision ("Silk Panjabi" != "Silk Jamdani") and non-existent item ("লাল জুতা") return Not Found
        $partialMiss = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'Silk Panjabi এর স্টক কত?',
            ]);
        $partialMiss->assertOk();
        $this->assertStringContainsString('পাওয়া যায়নি', (string) $partialMiss->json('answer'));
        $this->assertStringNotContainsString('JAM-SILK-01', (string) $partialMiss->json('answer'));

        $notFound = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'লাল জুতা এর স্টক কত?',
            ]);
        $notFound->assertOk();
        $this->assertStringContainsString('পাওয়া যায়নি', (string) $notFound->json('answer'));

        // Explicit named product ("লিনেন থ্রি-পিস এর স্টক কত?") wins over previous Silk context in history
        $explicitAfterOther = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'লিনেন থ্রি-পিস এর স্টক কত?',
                'history'  => [
                    ['role' => 'user', 'text' => 'সিল্ক জামদানি শাড়ি এর স্টক কত?'],
                    ['role' => 'assistant', 'text' => '📦 **সিল্ক জামদানি শাড়ি (SKU: JAM-SILK-01) এর স্টক তথ্য:**'],
                ],
            ]);
        $explicitAfterOther->assertOk();
        $this->assertStringContainsString('LIN-3PC-03', (string) $explicitAfterOther->json('answer'));
        $this->assertStringNotContainsString('JAM-SILK-01', (string) $explicitAfterOther->json('answer'));

        // Decomposed NFD Bangla characters (ড+় = ড়) & inflections (-র/-ের) match precomposed product name
        $decomposedNfd = "জামদানি শা\u{09A1}\u{09BC}ির স্টক কত?";
        $nfdRes = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => $decomposedNfd,
            ]);
        $nfdRes->assertOk();
        $this->assertStringContainsString('JAM-SILK-01', (string) $nfdRes->json('answer'));

        // Anaphora after Not Found asks user to specify product name instead of treating "এটার" as product name
        $anaphoraAfterMiss = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'এটার স্টক কত?',
                'history'  => [
                    ['role' => 'user', 'text' => 'লাল জুতা এর স্টক কত?'],
                    ['role' => 'assistant', 'text' => (string) $notFound->json('answer')],
                ],
            ]);
        $anaphoraAfterMiss->assertOk();
        $this->assertStringContainsString('স্পষ্ট নয়', (string) $anaphoraAfterMiss->json('answer'));
        $this->assertStringNotContainsString("'**এটার**'", (string) $anaphoraAfterMiss->json('answer'));

        // Tiny/partial gibberish substrings ("জার", "jam", "pie") must NOT falsely match Jamdani or 3-Piece
        foreach (['জার স্টক কত?', 'jam stock koto?', 'pie stock koto?'] as $falsePosQuery) {
            $fpRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => $falsePosQuery,
            ]);
            $fpRes->assertOk();
            $this->assertStringContainsString('পাওয়া যায়নি', (string) $fpRes->json('answer'));
            $this->assertStringNotContainsString('JAM-SILK-01', (string) $fpRes->json('answer'));
            $this->assertStringNotContainsString('LIN-3PC-03', (string) $fpRes->json('answer'));
        }

        // Empty-catalog workspace returns Not Found for specific product price inquiry (not Executive Overview)
        $emptyWs = Workspace::create(['name' => 'Empty Store', 'slug' => 'empty-store']);
        $emptyOwner = User::create([
            'name'         => 'Empty Owner',
            'email'        => 'emptyowner@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $emptyWs->id,
        ]);
        $emptyPriceRes = $this->actingAs($emptyOwner)->postJson(route('owner-ai.ask'), [
            'question' => 'লাল জুতা এর দাম কত?',
        ]);
        $emptyPriceRes->assertOk();
        $this->assertStringContainsString('পাওয়া যায়নি', (string) $emptyPriceRes->json('answer'));

        // Advisory pricing ("দাম কেমন রাখব?") must route to strategy/overview, never "'রাখব' নামে পণ্য নেই"
        $adviceRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'দাম কেমন রাখব?',
        ]);
        $adviceRes->assertOk();
        $this->assertStringNotContainsString('পাওয়া যায়নি', (string) $adviceRes->json('answer'));

        // Full catalog price lists ("সব পণ্যের দাম কত?", "price list দাও") return all products & prices
        foreach (['সব পণ্যের দাম কত?', 'price list দাও'] as $listQ) {
            $listRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => $listQ,
            ]);
            $listRes->assertOk();
            $listAns = (string) $listRes->json('answer');
            $this->assertStringContainsString('ক্যাটালগ প্রাইস লিস্ট', $listAns);
            $this->assertStringContainsString('LIN-3PC-03', $listAns);
            $this->assertStringContainsString('JAM-SILK-01', $listAns);
        }

        // Bare product mention ("লিনেন?") returns product card directly
        $bareRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'লিনেন?',
        ]);
        $bareRes->assertOk();
        $this->assertStringContainsString('LIN-3PC-03', (string) $bareRes->json('answer'));
    }

    public function test_total_spent_subtracts_refund_adjustment_credits(): void
    {
        $walletService = app(\App\Services\Billing\WorkspaceWalletService::class);
        $wallet = $walletService->getOrCreateWallet($this->workspace);

        \App\Models\WorkspaceWalletTransaction::create([
            'wallet_id'     => $wallet->id,
            'workspace_id'  => $this->workspace->id,
            'type'          => 'debit',
            'category'      => 'message_usage',
            'amount'        => 1.20,
            'balance_after' => (float) $wallet->balance - 1.20,
            'reference_id'  => 'ref_spent_1',
            'description'   => 'AI Response Generation (Web Widget)',
        ]);
        $walletService->adjustBalance($this->workspace, 0.40, 'Refund erroneous tx #246 charged while AI was paused');

        $res = $this->actingAs($this->owner)
            ->postJson(route('owner-ai.ask'), [
                'question' => 'আমার কয়টা মেসেজ গেছে এবং কত টাকা খরচ হয়েছে?',
            ]);

        $res->assertOk();
        $this->assertStringContainsString('0.80 BDT', (string) $res->json('answer'));
    }

    public function test_round7_stock_advice_catalog_list_greetings_and_product_pricing_advice_fallback(): void
    {
        AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani Saree)',
            'sku'            => 'JAM-SILK-01',
            'category'       => 'Saree',
            'unit_price'     => 6500.00,
            'cost_price'     => 4000.00,
            'stock_quantity' => 5,
            'is_active'      => true,
        ]);

        AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'লিনেন থ্রি-পিস (Linen Three-Piece)',
            'sku'            => 'LIN-3PC-03',
            'category'       => 'Three-Piece',
            'unit_price'     => 2200.00,
            'cost_price'     => 1400.00,
            'stock_quantity' => 15,
            'is_active'      => true,
        ]);

        // 1. Inventory advice ("কোন পণ্য বেশি স্টক রাখা উচিত?") must NOT treat "বেশি" as missing product
        $stockAdviceRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'কোন পণ্য বেশি স্টক রাখা উচিত?',
        ]);
        $stockAdviceRes->assertOk();
        $stockAdviceAns = (string) $stockAdviceRes->json('answer');
        $this->assertStringNotContainsString('পাওয়া যায়নি', $stockAdviceAns);
        $this->assertStringContainsString('ইনভেন্টরি, স্টক-আউট ও ডেড স্টক সারাংশ', $stockAdviceAns);
        $this->assertStringContainsString('স্টক পরামর্শ', $stockAdviceAns);

        // 2. "প্রোডাক্ট লিস্ট" & "all product price" route to catalog price list, not empty top-selling report
        foreach (['প্রোডাক্ট লিস্ট', 'all product price'] as $catalogQuery) {
            $catalogRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => $catalogQuery,
            ]);
            $catalogRes->assertOk();
            $catalogAns = (string) $catalogRes->json('answer');
            $this->assertStringContainsString('ক্যাটালগ প্রাইস লিস্ট', $catalogAns);
            $this->assertStringContainsString('LIN-3PC-03', $catalogAns);
            $this->assertStringContainsString('JAM-SILK-01', $catalogAns);
            $this->assertStringNotContainsString('শীর্ষ বিক্রিত', $catalogAns);
        }

        // 3. Greetings "হ্যালো" and "ok" respond cleanly in Bengali with workspace name and zero CJK/IDs
        foreach (['হ্যালো', 'ok'] as $greet) {
            $greetRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => $greet,
            ]);
            $greetRes->assertOk();
            $greetAns = (string) $greetRes->json('answer');
            $this->assertStringContainsString($this->workspace->name, $greetAns);
            $this->assertStringNotContainsString("Workspace #{$this->workspace->id}", $greetAns);
            $this->assertDoesNotMatchRegularExpression('/[\x{4E00}-\x{9FFF}]/u', $greetAns);
        }

        // 4. Product-specific pricing advice fallback ("লিনেনের দাম কমানো উচিত?") includes Linen's live metrics
        $linenAdviceRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'লিনেনের দাম কমানো উচিত?',
        ]);
        $linenAdviceRes->assertOk();
        $linenAdviceAns = (string) $linenAdviceRes->json('answer');
        $this->assertStringContainsString('LIN-3PC-03', $linenAdviceAns);
        $this->assertStringContainsString('2,200.00', $linenAdviceAns);
        $this->assertStringContainsString('1,400.00', $linenAdviceAns);
        $this->assertStringContainsString('800.00', $linenAdviceAns);
        $this->assertStringContainsString('15 টি', $linenAdviceAns);
        $this->assertStringContainsString('মূল্য নির্ধারণ', $linenAdviceAns);

        // 5. System prompt includes actual workspace name, today's date, and forbids CJK output
        $agent = app(\App\AI\Agents\OwnerBusinessAgent::class);
        $ctx = \App\AI\DTOs\AgentContext::forUser($this->owner, $this->workspace->id);
        $instructions = \App\AI\DTOs\AgentContext::withContext($ctx, fn () => (string) $agent->instructions());
        $this->assertStringContainsString($this->workspace->name, $instructions);
        $this->assertStringNotContainsString("Workspace #{$this->workspace->id}", $instructions);
        $this->assertStringContainsString(\Carbon\Carbon::now()->toDateString(), $instructions);
        $this->assertStringContainsString('NEVER output Chinese (CJK)', $instructions);
        $this->assertStringContainsString('Arabic', $instructions);
    }

    public function test_round8_combined_greeting_queries_banglish_advice_thanks_arabic_filter_and_llm_grounding(): void
    {
        AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani Saree)',
            'sku'            => 'JAM-SILK-01',
            'category'       => 'Saree',
            'unit_price'     => 6500.00,
            'cost_price'     => 4000.00,
            'stock_quantity' => 5,
            'is_active'      => true,
        ]);

        AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'লিনেন থ্রি-পিস (Linen Three-Piece)',
            'sku'            => 'LIN-3PC-03',
            'category'       => 'Three-Piece',
            'unit_price'     => 2200.00,
            'cost_price'     => 1350.00,
            'stock_quantity' => 15,
            'is_active'      => true,
        ]);

        // 1. Greeting + explicit product price ("হ্যালো, লিনেনের দাম কত?", "hello, linen price?")
        foreach (['হ্যালো, লিনেনের দাম কত?', 'hello, linen price?'] as $combinedQ) {
            $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $combinedQ]);
            $res->assertOk();
            $ans = (string) $res->json('answer');
            $this->assertStringNotContainsString('পাওয়া যায়নি', $ans);
            $this->assertStringContainsString('LIN-3PC-03', $ans);
            $this->assertStringContainsString('2,200.00', $ans);
        }

        // 2. Banglish pricing advice ("Linen er dam komano uchit?") never reports not-found
        $banglishRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Linen er dam komano uchit?',
        ]);
        $banglishRes->assertOk();
        $banglishAns = (string) $banglishRes->json('answer');
        $this->assertStringNotContainsString('পাওয়া যায়নি', $banglishAns);
        $this->assertStringContainsString('LIN-3PC-03', $banglishAns);
        $this->assertStringContainsString('2,200.00', $banglishAns);

        // 3. "ধন্যবাদ" gives proper thank-you reply distinct from "ok"
        $thanksRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'ধন্যবাদ']);
        $thanksRes->assertOk();
        $thanksAns = (string) $thanksRes->json('answer');
        $this->assertStringContainsString('ধন্যবাদ', $thanksAns);
        $this->assertStringNotContainsString('👍 ঠিক আছে', $thanksAns);

        // 4. InventoryAnalyticsTool matches category column strictly (never product name) and never lies "0 SKUs"
        $tool = app(\App\AI\Tools\InventoryAnalyticsTool::class);
        $ctx = \App\AI\DTOs\AgentContext::forUser($this->owner, $this->workspace->id);
        $toolRes = $tool->execute(['category' => 'জামদানি'], $ctx);
        $this->assertTrue($toolRes->success);
        $this->assertGreaterThanOrEqual(2, (int) ($toolRes->data['total_skus'] ?? 0));
        $this->assertFalse($toolRes->data['category_filter_applied']);
        $this->assertSame('জামদানি', $toolRes->data['category_filter_unmatched']);

        $catMatchToolRes = $tool->execute(['category' => 'Saree'], $ctx);
        $this->assertTrue($catMatchToolRes->success);
        $this->assertTrue($catMatchToolRes->data['category_filter_applied']);
        $this->assertSame(1, (int) ($catMatchToolRes->data['total_skus'] ?? 0));
        $this->assertSame('JAM-SILK-01', $catMatchToolRes->data['items'][0]['sku'] ?? null);

        $fallbackCatRes = $tool->execute(['category' => '%nonexistent_category%'], $ctx);
        $this->assertTrue($fallbackCatRes->success);
        $this->assertGreaterThanOrEqual(2, (int) ($fallbackCatRes->data['total_skus'] ?? 0));
        $this->assertFalse($fallbackCatRes->data['category_filter_applied']);
        $this->assertSame('%nonexistent_category%', $fallbackCatRes->data['category_filter_unmatched']);

        // "hi bhai jamdani dam?" and "kichu stock ache?" ignore filler Banglish words cleanly
        $bhaiRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'hi bhai jamdani dam?']);
        $bhaiRes->assertOk();
        $this->assertStringContainsString('JAM-SILK-01', (string) $bhaiRes->json('answer'));
        $this->assertStringNotContainsString('পাওয়া যায়নি', (string) $bhaiRes->json('answer'));

        $kichuRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'kichu stock ache?']);
        $kichuRes->assertOk();
        $this->assertStringContainsString('ইনভেন্টরি, স্টক-আউট ও ডেড স্টক সারাংশ', (string) $kichuRes->json('answer'));
        $this->assertStringNotContainsString('পাওয়া যায়নি', (string) $kichuRes->json('answer'));

        // Category stock queries disclose unmatched category notice + show stock summary (or filter matched category cleanly)
        $unmatchedCatRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Electronics ক্যাটাগরির স্টক কত?',
        ]);
        $unmatchedCatRes->assertOk();
        $unmatchedCatAns = (string) $unmatchedCatRes->json('answer');
        $this->assertStringContainsString('ক্যাটাগরি মেলেনি', $unmatchedCatAns);
        $this->assertStringContainsString('electronics', $unmatchedCatAns);
        $this->assertStringContainsString('ইনভেন্টরি, স্টক-আউট ও ডেড স্টক সারাংশ', $unmatchedCatAns);
        $this->assertStringNotContainsString('নামে কোনো পণ্য পাওয়া যায়নি', $unmatchedCatAns);

        $matchedCatRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Saree ক্যাটাগরির স্টক কত?',
        ]);
        $matchedCatRes->assertOk();
        $matchedCatAns = (string) $matchedCatRes->json('answer');
        $this->assertStringContainsString('ফিল্টার করা ক্যাটাগরি', $matchedCatAns);
        $this->assertStringContainsString('সক্রিয় SKU:** 1 টি', $matchedCatAns);
        $this->assertStringContainsString('মোট মজুদ ইউনিট:** 5 টি', $matchedCatAns);

        // Bare category queries without "স্টক" ("THREE-PIECE ক্যাটাগরি", "ইলেকট্রনিক্স ক্যাটাগরি") still route cleanly
        $bareMatchedCat = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'THREE-PIECE ক্যাটাগরি',
        ]);
        $bareMatchedCat->assertOk();
        $this->assertSame('grounded_analytics_tools', $bareMatchedCat->json('mode'));
        $this->assertStringContainsString('ফিল্টার করা ক্যাটাগরি', (string) $bareMatchedCat->json('answer'));
        $this->assertStringContainsString('সক্রিয় SKU:** 1 টি', (string) $bareMatchedCat->json('answer'));

        $bareUnmatchedCat = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'ইলেকট্রনিক্স ক্যাটাগরি',
        ]);
        $bareUnmatchedCat->assertOk();
        $this->assertSame('grounded_analytics_tools', $bareUnmatchedCat->json('mode'));
        $this->assertStringContainsString('ক্যাটাগরি মেলেনি', (string) $bareUnmatchedCat->json('answer'));
        $this->assertStringContainsString('ইনভেন্টরি, স্টক-আউট ও ডেড স্টক সারাংশ', (string) $bareUnmatchedCat->json('answer'));

        // "category wise stock" ignores "wise" stopword; "Jamdani ক্যাটাগরি" does not misclassify product name as category
        $wiseRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'category wise stock',
        ]);
        $wiseRes->assertOk();
        $this->assertStringContainsString('ইনভেন্টরি, স্টক-আউট ও ডেড স্টক সারাংশ', (string) $wiseRes->json('answer'));
        $this->assertStringNotContainsString('ক্যাটাগরি মেলেনি', (string) $wiseRes->json('answer'));

        $productAsCatRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Jamdani ক্যাটাগরি',
        ]);
        $productAsCatRes->assertOk();
        $this->assertStringContainsString('ক্যাটাগরি মেলেনি', (string) $productAsCatRes->json('answer'));

        // Category price list ("Three-Piece ক্যাটাগরির দাম কত?") lists matching products with per-unit prices
        $catPriceRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Three-Piece ক্যাটাগরির দাম কত?',
        ]);
        $catPriceRes->assertOk();
        $catPriceAns = (string) $catPriceRes->json('answer');
        $this->assertStringContainsString('Three-Piece ক্যাটাগরির প্রাইস লিস্ট', $catPriceAns);
        $this->assertStringContainsString('LIN-3PC-03', $catPriceAns);
        $this->assertStringContainsString('2,200.00', $catPriceAns);
        $this->assertStringNotContainsString('JAM-SILK-01', $catPriceAns);

        // Category sales ("সেল") & profit ("লাভ") scope strictly to that category (no cross-category bleed)
        $sareeProd = AnalyticsProduct::where('workspace_id', $this->workspace->id)->where('sku', 'JAM-SILK-01')->firstOrFail();
        $cust = \App\Models\AnalyticsCustomer::create([
            'workspace_id' => $this->workspace->id,
            'name'         => 'Test Buyer',
            'email'        => 'buyer@example.com',
            'phone'        => '01700000001',
        ]);
        $salesperson = \App\Models\AnalyticsSalesperson::create([
            'workspace_id'  => $this->workspace->id,
            'name'          => 'Rep One',
            'employee_code' => 'EMP-CAT-1',
            'email'         => 'repcat@example.com',
            'phone'         => '01700000002',
        ]);
        $order = AnalyticsOrder::create([
            'workspace_id'   => $this->workspace->id,
            'customer_id'    => $cust->id,
            'salesperson_id' => $salesperson->id,
            'order_number'   => 'ORD-SAREE-1',
            'total_amount'   => 6500.00,
            'net_amount'     => 6500.00,
            'status'         => 'completed',
            'order_date'     => Carbon::now(),
        ]);
        \Illuminate\Support\Facades\DB::table('analytics_order_items')->insert([
            'order_id'   => $order->id,
            'product_id' => $sareeProd->id,
            'quantity'   => 1,
            'unit_price' => 6500.00,
            'subtotal'   => 6500.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Three-Piece has ZERO sales; must show BDT 0.00 instead of Saree's 6,500.00
        $tpSalesRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Three-Piece ক্যাটাগরির সেল কত?',
        ]);
        $tpSalesRes->assertOk();
        $tpSalesAns = (string) $tpSalesRes->json('answer');
        $this->assertStringNotContainsString('ক্যাটাগরি মেলেনি', $tpSalesAns);
        $this->assertStringContainsString('Three-Piece', $tpSalesAns);
        $this->assertStringContainsString('BDT 0.00', $tpSalesAns);
        $this->assertStringNotContainsString('6,500.00', $tpSalesAns);

        $tpProfitRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Three-Piece ক্যাটাগরির লাভ',
        ]);
        $tpProfitRes->assertOk();
        $tpProfitAns = (string) $tpProfitRes->json('answer');
        $this->assertStringContainsString('BDT 0.00', $tpProfitAns);
        $this->assertStringNotContainsString('6,500.00', $tpProfitAns);

        // Saree shows its exact sales, COGS (4,000.00), and gross profit (2,500.00)
        $sareeProfitRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Saree ক্যাটাগরির লাভ কত?',
        ]);
        $sareeProfitRes->assertOk();
        $sareeProfitAns = (string) $sareeProfitRes->json('answer');
        $this->assertStringContainsString('Saree', $sareeProfitAns);
        $this->assertStringContainsString('6,500.00', $sareeProfitAns);
        $this->assertStringContainsString('4,000.00', $sareeProfitAns);
        $this->assertStringContainsString('2,500.00', $sareeProfitAns);

        // Product-scoped margin/profit queries ("লিনেনের মার্জিন কত?", "জামদানির লাভ কেমন?")
        $linenMarginRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'লিনেনের মার্জিন কত?',
        ]);
        $linenMarginRes->assertOk();
        $linenMarginAns = (string) $linenMarginRes->json('answer');
        $this->assertStringContainsString('LIN-3PC-03', $linenMarginAns);
        $this->assertStringContainsString('850.00', $linenMarginAns);
        $this->assertStringContainsString('38.6%', $linenMarginAns);
        $this->assertStringContainsString('BDT 0.00', $linenMarginAns);

        $jamdaniProfitRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'জামদানির লাভ কেমন?',
        ]);
        $jamdaniProfitRes->assertOk();
        $jamdaniProfitAns = (string) $jamdaniProfitRes->json('answer');
        $this->assertStringContainsString('JAM-SILK-01', $jamdaniProfitAns);
        $this->assertStringContainsString('2,500.00', $jamdaniProfitAns);
        $this->assertStringContainsString('38.5%', $jamdaniProfitAns);
        $this->assertStringContainsString('6,500.00', $jamdaniProfitAns);

        // 5. Even when live LLM Agent succeeds, prompt receives catalog facts, product card stays grounded, Arabic/CJK is stripped, and Bengali danda (।) is preserved
        \App\AI\Agents\OwnerBusinessAgent::fake([
            'আপনার সিদ্ধান্ত সঠিক صحیح হবে যদি ধীরে ধীরে দাম সমন্বয় করেন।',
        ]);

        $llmAdviceRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'জামদানি কি বেশি রাখব?',
        ]);
        $llmAdviceRes->assertOk();
        $this->assertSame('llm_agent', $llmAdviceRes->json('mode'));

        \App\AI\Agents\OwnerBusinessAgent::assertPrompted(function ($prompt) {
            return str_contains($prompt->prompt, 'JAM-SILK-01')
                && str_contains($prompt->prompt, '6,500.00')
                && str_contains($prompt->prompt, 'LIN-3PC-03');
        });

        $llmAdviceAns = (string) $llmAdviceRes->json('answer');
        $this->assertStringContainsString('JAM-SILK-01', $llmAdviceAns);
        $this->assertStringContainsString('6,500.00', $llmAdviceAns);
        $this->assertStringContainsString('করেন।', $llmAdviceAns);
        $this->assertDoesNotMatchRegularExpression('/[\p{Arabic}\p{Han}]/u', $llmAdviceAns);
    }

    public function test_round14_rbac_staff_isolation_orders_wallet_dates_comparison_discounts_and_scope_guard(): void
    {
        // Seed permissions & roles cleanly
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\RoleSeeder::class);

        AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'কটন এম্ব্রয়ডারি কুর্তি (Cotton Kurti)',
            'sku'            => 'COT-KURTI-02',
            'category'       => 'General',
            'unit_price'     => 1800.00,
            'cost_price'     => 950.00,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);

        AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'লিনেন থ্রি-পিস (Linen 3-Piece)',
            'sku'            => 'LIN-3PC-03',
            'category'       => 'Clothing',
            'unit_price'     => 2200.00,
            'cost_price'     => 1350.00,
            'stock_quantity' => 15,
            'is_active'      => true,
        ]);

        $jamdani = AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
            'sku'            => 'JAM-SILK-01',
            'category'       => 'General',
            'unit_price'     => 4500.00,
            'cost_price'     => 2800.00,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);

        // Seed November 25 sale
        $cust = \App\Models\AnalyticsCustomer::create([
            'workspace_id' => $this->workspace->id,
            'name'         => 'Farhana Buyer',
            'email'        => 'farhana@example.com',
            'phone'        => '01700000010',
        ]);
        $rep = \App\Models\AnalyticsSalesperson::create([
            'workspace_id'  => $this->workspace->id,
            'name'          => 'Sales Rep',
            'employee_code' => 'EMP-R14',
            'email'         => 'repr14@example.com',
            'phone'         => '01700000011',
        ]);
        $nov25 = Carbon::create(Carbon::now()->month < 11 ? Carbon::now()->year - 1 : Carbon::now()->year, 11, 25, 14, 0, 0, 'Asia/Dhaka');
        $completedOrder = AnalyticsOrder::create([
            'workspace_id'   => $this->workspace->id,
            'customer_id'    => $cust->id,
            'salesperson_id' => $rep->id,
            'order_number'   => 'ORD-DB-1000002-01',
            'total_amount'   => 4500.00,
            'net_amount'     => 4500.00,
            'status'         => 'completed',
            'order_date'     => $nov25,
        ]);
        \Illuminate\Support\Facades\DB::table('analytics_order_items')->insert([
            'order_id'   => $completedOrder->id,
            'product_id' => $jamdani->id,
            'quantity'   => 1,
            'unit_price' => 4500.00,
            'subtotal'   => 4500.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Seed 2 pending + 1 cancelled WorkspaceOrder (matching captured order pipeline)
        \App\Models\WorkspaceOrder::create([
            'workspace_id'   => $this->workspace->id,
            'order_number'   => 'ORD-261203-ROE8',
            'customer_name'  => 'Karim',
            'product_summary'=> 'Linen 3-Piece',
            'order_amount'   => 2130.00,
            'delivery_fee'   => 70.00,
            'status'         => 'cancelled',
        ]);
        \App\Models\WorkspaceOrder::create([
            'workspace_id'   => $this->workspace->id,
            'order_number'   => 'ORD-261203-P1',
            'customer_name'  => 'Nadia',
            'product_summary'=> 'Cotton Kurti',
            'order_amount'   => 1800.00,
            'delivery_fee'   => 70.00,
            'status'         => 'pending',
        ]);
        \App\Models\WorkspaceOrder::create([
            'workspace_id'   => $this->workspace->id,
            'order_number'   => 'ORD-261203-QERA',
            'customer_name'  => 'QA TEST',
            'product_summary'=> 'Linen 3-Piece',
            'order_amount'   => 2130.00,
            'delivery_fee'   => 70.00,
            'status'         => 'pending',
        ]);

        // 1. HIGH: Staff roles (workspace_agent & workspace_manager) MUST NOT see cost, margin, or profit
        $agentUser = User::create([
            'name'         => 'Agent User',
            'email'        => 'agent@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
        ]);
        $agentUser->syncRoles([\App\Enums\RoleEnum::WORKSPACE_AGENT->value]);

        $managerUser = User::create([
            'name'         => 'Manager User',
            'email'        => 'manager@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
        ]);
        $managerUser->syncRoles([\App\Enums\RoleEnum::WORKSPACE_MANAGER->value]);

        foreach ([$agentUser, $managerUser] as $staff) {
            foreach (['লিনেনের মার্জিন কত?', 'General ক্যাটাগরির লাভ কত?', 'গত ৩০ দিনের নিট লাভ কত?', 'লিনেনের ক্রয়মূল্য কত?'] as $q) {
                $r = $this->actingAs($staff)->postJson(route('owner-ai.ask'), ['question' => $q]);
                $r->assertOk();
                $ans = (string) $r->json('answer');
                $this->assertStringContainsString('অনুমতি সীমিত', $ans);
                $this->assertStringNotContainsString('1,350', $ans);
                $this->assertStringNotContainsString('850', $ans);
                $this->assertStringNotContainsString('1,700', $ans);
                $this->assertStringNotContainsString('38.6%', $ans);
            }

            // Staff inventory summary shows retail valuation, NOT COGS/cost
            $invRes = $this->actingAs($staff)->postJson(route('owner-ai.ask'), ['question' => 'মোট স্টক ভ্যালু কত?']);
            $invRes->assertOk();
            $invAns = (string) $invRes->json('answer');
            $this->assertStringContainsString('33,000.00', $invAns);
            $this->assertStringNotContainsString('20,250.00', $invAns);

            // Staff CAN still view selling prices
            $priceRes = $this->actingAs($staff)->postJson(route('owner-ai.ask'), ['question' => 'লিনেনের দাম কত?']);
            $priceRes->assertOk();
            $this->assertStringContainsString('2,200.00', (string) $priceRes->json('answer'));
        }

        // Staff LLM prompt also omits Cost & Unit Margin
        \App\AI\Agents\OwnerBusinessAgent::fake(['স্টক যাচাই করে রিস্টক করার পরামর্শ রইল।']);
        $this->actingAs($agentUser)->postJson(route('owner-ai.ask'), ['question' => 'জামদানি কি বেশি রাখব?'])->assertOk();
        \App\AI\Agents\OwnerBusinessAgent::assertPrompted(function ($prompt) {
            return ! str_contains($prompt->prompt, 'Unit Margin:') && ! str_contains($prompt->prompt, 'Cost: BDT');
        });

        // 2. HIGH: Owner gets exact pending orders (2 orders, BDT 4,070.00), total (3), cancelled (1), & order lookup
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        $pendingRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'pending অর্ডার কয়টা?']);
        $pendingRes->assertOk();
        $this->assertStringContainsString('2 টি', (string) $pendingRes->json('answer'));
        $this->assertStringContainsString('4,070.00', (string) $pendingRes->json('answer'));

        $roe8Res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'অর্ডার ORD-261203-ROE8 এর স্ট্যাটাস কী?']);
        $roe8Res->assertOk();
        $this->assertStringContainsString('cancelled', (string) $roe8Res->json('answer'));
        $this->assertStringContainsString('Karim', (string) $roe8Res->json('answer'));
        $this->assertStringContainsString('2,200.00', (string) $roe8Res->json('answer'));

        $missOrdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'ORD-999999-XXXX এর অবস্থা কী?']);
        $missOrdRes->assertOk();
        $this->assertStringContainsString('পাওয়া যায়নি', (string) $missOrdRes->json('answer'));

        $latestRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'সর্বশেষ অর্ডার কোনটা?']);
        $latestRes->assertOk();
        $this->assertStringContainsString('ORD-261203-QERA', (string) $latestRes->json('answer'));
        $this->assertStringContainsString('QA TEST', (string) $latestRes->json('answer'));

        // 3. MED: Wallet, AI Usage & Spending phrases all work
        $walletService = app(\App\Services\Billing\WorkspaceWalletService::class);
        $wallet = $walletService->getOrCreateWallet($this->workspace);
        $wallet->update(['balance' => 26.80]);

        foreach (['ওয়ালেট ব্যালেন্স কত?', 'আমার AI usage কত?', 'কত টাকা খরচ হয়েছে?', 'balance koto ache?'] as $wq) {
            $wRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $wq]);
            $wRes->assertOk();
            $this->assertStringContainsString('26.80 BDT', (string) $wRes->json('answer'), "Wallet balance missing for: {$wq}");
        }

        // 4. MED: Specific Bangla dates & explicit ranges
        $nov25Res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => '২৫ নভেম্বরের সেল কত?']);
        $nov25Res->assertOk();
        $this->assertStringContainsString('4,500.00', (string) $nov25Res->json('answer'));
        $this->assertStringContainsString('-11-25', (string) $nov25Res->json('answer'));

        $nov26Res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => '২৬ নভেম্বরের সেল কত?']);
        $nov26Res->assertOk();
        $this->assertStringContainsString('BDT 0.00', (string) $nov26Res->json('answer'));
        $this->assertStringContainsString('-11-26', (string) $nov26Res->json('answer'));

        // 5. MED: Comparison, Margin Ranking, Discount What-If, Anaphora Margin & Typos/Stopwords
        $compRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'লিনেন না জামদানি কোনটা বেশি লাভজনক?']);
        $compRes->assertOk();
        $this->assertStringContainsString('850.00', (string) $compRes->json('answer'));
        $this->assertStringContainsString('1,700.00', (string) $compRes->json('answer'));

        $discRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => '১০% ডিসকাউন্ট দিলে লিনেনে লাভ কত থাকবে?']);
        $discRes->assertOk();
        $this->assertStringContainsString('1,980.00', (string) $discRes->json('answer'));
        $this->assertStringContainsString('630.00', (string) $discRes->json('answer'));

        $anaMarginRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'আর এটার মার্জিন?',
            'history'  => [
                ['role' => 'user', 'text' => 'লিনেন?'],
                ['role' => 'assistant', 'text' => '📦 **লিনেন থ্রি-পিস (Linen 3-Piece) (SKU: LIN-3PC-03)**'],
            ],
        ]);
        $anaMarginRes->assertOk();
        $this->assertStringContainsString('LIN-3PC-03', (string) $anaMarginRes->json('answer'));
        $this->assertStringContainsString('38.6%', (string) $anaMarginRes->json('answer'));

        foreach (['limen er dam koto?', 'লিনেন থ্রী পিস এর দাম', 'linen er cost price koto', 'জামদানির ক্রয়মূল্য কত?', 'amader shob product er dam koto?'] as $pq) {
            $pRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $pq]);
            $pRes->assertOk();
            $this->assertStringNotContainsString('পাওয়া যায়নি', (string) $pRes->json('answer'), "Failed query: {$pq}");
        }

        // 6. LOW: Scope guard, zero-sales, price thresholds
        $oosWeather = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'আজকের আবহাওয়া কেমন?']);
        $oosWeather->assertOk();
        $this->assertSame('scope_guard', $oosWeather->json('mode'));

        $zeroSales = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'কোন পণ্য বিক্রি হচ্ছে না?']);
        $zeroSales->assertOk();
        $this->assertStringContainsString('LIN-3PC-03', (string) $zeroSales->json('answer'));
        $this->assertStringNotContainsString('JAM-SILK-01', (string) $zeroSales->json('answer'));

        $over5k = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'কোন পণ্যের দাম ৫০০০ এর বেশি?']);
        $over5k->assertOk();
        $this->assertStringContainsString('কোনো পণ্য পাওয়া যায়নি', (string) $over5k->json('answer'));

        $anaProfitJamdani = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'এটার লাভ কত?',
            'history'  => [
                ['role' => 'user', 'text' => 'জামদানির দাম কত?'],
                ['role' => 'assistant', 'text' => '📦 **জামদানি শাড়ি (Jamdani Silk) (SKU: JAM-SILK-01)**'],
            ],
        ]);
        $anaProfitJamdani->assertOk();
        $this->assertStringContainsString('JAM-SILK-01', (string) $anaProfitJamdani->json('answer'));
        $this->assertStringContainsString('1,700.00', (string) $anaProfitJamdani->json('answer'));

        $needsHumanRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'কয়টা কনভার্সেশন needs_human?']);
        $needsHumanRes->assertOk();
        $this->assertStringContainsString('Needs Human', (string) $needsHumanRes->json('answer'));
    }

    public function test_round15_med_and_low_fixes_banglish_dates_discounts_orders_payroll_and_cache_security(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        // Set up products & orders matching Dhaka Boutique
        $cotton = \App\Models\AnalyticsProduct::where('workspace_id', $this->workspace->id)->where('sku', 'COT-KURTI-02')->first()
            ?: \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'sku'            => 'COT-KURTI-02',
                'name'           => 'কটন এম্ব্রয়ডারি কুর্তি (Cotton Kurti)',
                'category'       => 'General',
                'unit_price'     => 1800.00,
                'cost_price'     => 950.00,
                'stock_quantity' => 0,
                'is_active'      => true,
            ]);
        $linen = \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'sku'            => 'LIN-3PC-03',
            'name'           => 'লিনেন থ্রি-পিস (Linen 3-Piece)',
            'category'       => 'Clothing',
            'unit_price'     => 2200.00,
            'cost_price'     => 1350.00,
            'stock_quantity' => 15,
            'is_active'      => true,
        ]);
        $jamdani = \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'sku'            => 'JAM-SILK-01',
            'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
            'category'       => 'General',
            'unit_price'     => 4500.00,
            'cost_price'     => 2800.00,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);

        $customer = \App\Models\AnalyticsCustomer::create([
            'workspace_id'    => $this->workspace->id,
            'name'            => 'Farhana',
            'phone'           => '01811223345',
            'orders_count'    => 1,
            'total_spend'     => 4500.0,
            'current_balance' => 0.0,
        ]);

        $salesperson = \App\Models\AnalyticsSalesperson::create([
            'workspace_id'  => $this->workspace->id,
            'name'          => 'Hasan',
            'employee_code' => 'EMP-01',
            'email'         => 'hasan@example.com',
            'phone'         => '01711223344',
            'is_active'     => true,
        ]);

        // Nov 25 completed analytics order (4,500) + pending/cancelled WorkspaceOrder
        $orderNov25 = \App\Models\AnalyticsOrder::create([
            'workspace_id'   => $this->workspace->id,
            'customer_id'    => $customer->id,
            'salesperson_id' => $salesperson->id,
            'order_number'   => 'ORD-DB-1000002-01',
            'total_amount'   => 4500.00,
            'discount'       => 0.00,
            'net_amount'     => 4500.00,
            'status'         => 'completed',
            'order_date'     => '2026-11-25 14:00:00',
        ]);
        \Illuminate\Support\Facades\DB::table('analytics_order_items')->insert([
            'order_id'   => $orderNov25->id,
            'product_id' => $jamdani->id,
            'quantity'   => 1,
            'unit_price' => 4500.00,
            'subtotal'   => 4500.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        \App\Models\WorkspaceOrder::create([
            'workspace_id'   => $this->workspace->id,
            'order_number'   => 'ORD-261203-OERI',
            'customer_name'  => 'Web Visitor',
            'order_amount'   => 1800.00,
            'delivery_fee'   => 70.00,
            'status'         => 'pending',
        ]);

        // MED 1: Long conversational Banglish compound query resolves Linen stock + price + profit
        $longBanglish = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'ভাই আমি জানতে চাইছি যে আমার লিনেনের স্টক কত আছে আর দামটা কত আর এটার লাভ কত থাকে',
        ]);
        $longBanglish->assertOk();
        $longAns = (string) $longBanglish->json('answer');
        $this->assertStringContainsString('LIN-3PC-03', $longAns);
        $this->assertStringContainsString('15 টি', $longAns);
        $this->assertStringContainsString('2,200.00', $longAns);
        $this->assertStringContainsString('850.00', $longAns);

        // MED 2: Delivered order count reconciles WorkspaceOrder + non-duplicate completed AnalyticsOrder
        $delivRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'কয়টা অর্ডার ডেলিভারি হয়েছে?',
        ]);
        $delivRes->assertOk();
        $delivAns = (string) $delivRes->json('answer');
        $this->assertStringContainsString('সম্পন্ন / ডেলিভারড অর্ডার:** 1 টি', $delivAns);
        $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 2 টি', $delivAns);

        // MED 3: Price-anchored % discount, flat Taka deduction, and 100% discount
        $anchorDisc = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => '২২০০ থেকে ১০% কমালে কত?',
        ]);
        $anchorDisc->assertOk();
        $this->assertStringContainsString('1,980.00', (string) $anchorDisc->json('answer'));
        $this->assertStringContainsString('630.00', (string) $anchorDisc->json('answer'));

        $flatDisc = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'লিনেনে ১০০ টাকা কমালে লাভ কত?',
        ]);
        $flatDisc->assertOk();
        $flatAns = (string) $flatDisc->json('answer');
        $this->assertStringContainsString('2,100.00', $flatAns);
        $this->assertStringContainsString('750.00', $flatAns);

        $fullDisc = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'লিনেনে ১০০% ডিসকাউন্ট দিলে কত?',
        ]);
        $fullDisc->assertOk();
        $this->assertStringContainsString('BDT 0.00', (string) $fullDisc->json('answer'));

        // MED 4: Invalid Feb 31 rejected; 2025 year, DD/MM/YYYY, ISO YYYY-MM-DD, and reversed month-day supported
        $invalidFeb = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => '৩১ ফেব্রুয়ারি সেল কত?',
        ]);
        $invalidFeb->assertOk();
        $this->assertSame('date_validation', $invalidFeb->json('mode'));
        $this->assertStringContainsString('বৈধ ক্যালেন্ডার তারিখ নয়', (string) $invalidFeb->json('answer'));

        $year2025 = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => '২০২৫ সালের সেল কত?',
        ]);
        $year2025->assertOk();
        $this->assertStringContainsString('2025-01-01 থেকে 2025-12-31', (string) $year2025->json('answer'));

        foreach (['২৫/১১/২০২৬ এর সেল কত?', '2026-11-25 এর সেল কত?', 'নভেম্বরের ২৫ তারিখে সেল কত?'] as $dq) {
            $dRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $dq]);
            $dRes->assertOk();
            $this->assertStringContainsString('4,500.00', (string) $dRes->json('answer'), "Date failed for: {$dq}");
            $this->assertStringContainsString('2026-11-25', (string) $dRes->json('answer'), "Date label failed for: {$dq}");
        }

        // LOW 1: Comparison matches strictly 2 products (not 3) and outputs clear winner
        $twoComp = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'লিনেন না জামদানি কোনটা বেশি লাভজনক?',
        ]);
        $twoComp->assertOk();
        $twoCompAns = (string) $twoComp->json('answer');
        $this->assertStringContainsString('2 টি পণ্য', $twoCompAns);
        $this->assertStringNotContainsString('COT-KURTI-02', $twoCompAns);
        $this->assertStringContainsString('সংক্ষিপ্ত সিদ্ধান্ত', $twoCompAns);

        // LOW 2: Follow-up topic inheritance ("আর কুর্তির?" after margin, "এটার সেল কত?" after product)
        $followKurti = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'আর কুর্তির?',
            'history'  => [
                ['role' => 'user', 'text' => 'লিনেনের মার্জিন কত?'],
                ['role' => 'assistant', 'text' => '📈 **লিনেন থ্রি-পিস (`LIN-3PC-03`) — লাভ ও মার্জিন তথ্য:**'],
            ],
        ]);
        $followKurti->assertOk();
        $this->assertStringContainsString('COT-KURTI-02', (string) $followKurti->json('answer'));
        $this->assertStringContainsString('47.2%', (string) $followKurti->json('answer'));

        $followSales = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'এটার সেল কত?',
            'history'  => [
                ['role' => 'user', 'text' => 'জামদানির দাম কত?'],
                ['role' => 'assistant', 'text' => '💰 **সিল্ক জামদানি শাড়ি (SKU: JAM-SILK-01)**'],
            ],
        ]);
        $followSales->assertOk();
        $this->assertStringContainsString('JAM-SILK-01', (string) $followSales->json('answer'));
        $this->assertStringContainsString('4,500.00', (string) $followSales->json('answer'));

        // LOW 3: Balance sheet / bank balance does NOT return AI wallet; Eid plan & weather+sales do NOT hit false fast-paths
        $walletService = app(\App\Services\Billing\WorkspaceWalletService::class);
        $wallet = $walletService->getOrCreateWallet($this->workspace);
        $wallet->update(['balance' => 26.80]);

        \App\AI\Agents\OwnerBusinessAgent::fake(['ব্যাংক ব্যালেন্স বা ব্যালেন্স শিট আপলোড করা নেই।']);
        $bsRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'ব্যালেন্স শিট দেখাও']);
        $bsRes->assertOk();
        $this->assertStringNotContainsString('26.80 BDT', (string) $bsRes->json('answer'));

        \App\AI\Agents\OwnerBusinessAgent::fake(['ঈদের সেল ক্যাম্পেইন পরিকল্পনা এখানে।']);
        $eidRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'ঈদের সেল প্ল্যান করো']);
        $eidRes->assertOk();
        $this->assertSame('llm_agent', $eidRes->json('mode'));

        \App\AI\Agents\OwnerBusinessAgent::fake(['বৃষ্টি বা আবহাওয়ার কারণে ডেলিভারি ও সেলস ট্রেন্ড প্রভাবিত হতে পারে।']);
        $wxBizRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'আবহাওয়া খারাপ, সেল কমবে?']);
        $wxBizRes->assertOk();
        $this->assertNotSame('scope_guard', $wxBizRes->json('mode'));

        // LOW 4: Customer-named order inquiry refuses PII rather than dumping shop totals
        $custOrdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'Rahim এর মোট অর্ডার কত?']);
        $custOrdRes->assertOk();
        $this->assertStringContainsString('ব্যক্তিগত তথ্য সীমিত', (string) $custOrdRes->json('answer'));

        // LOW 5: Admin can view payroll summary; Banglish "sob produkter dam koto" returns price list
        $payrollRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'স্টাফ বেতন ও payroll কত?']);
        $payrollRes->assertOk();
        $this->assertStringContainsString('পে-রোল', (string) $payrollRes->json('answer'));
        $this->assertStringNotContainsString('অনুমতি সীমিত', (string) $payrollRes->json('answer'));

        $agent = User::create([
            'name'         => 'Agent Payroll Test',
            'email'        => 'agent.payroll@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
        ]);
        $agent->syncRoles([\App\Enums\RoleEnum::WORKSPACE_AGENT->value]);
        $agentPay = $this->actingAs($agent)->postJson(route('owner-ai.ask'), ['question' => 'payroll কত?']);
        $agentPay->assertOk();
        $this->assertStringContainsString('অনুমতি সীমিত', (string) $agentPay->json('answer'));

        foreach (['amader shob product er dam koto?', 'sob produkter dam koto'] as $banglishListQ) {
            $blRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $banglishListQ]);
            $blRes->assertOk();
            $this->assertStringContainsString('1,800.00', (string) $blRes->json('answer'), $banglishListQ);
            $this->assertStringContainsString('2,200.00', (string) $blRes->json('answer'), $banglishListQ);
            $this->assertStringContainsString('4,500.00', (string) $blRes->json('answer'), $banglishListQ);
        }

        // LOW 6: Empty catalog workspace product margin inquiry clarifies product not found
        $emptyWs = \App\Models\Workspace::create(['name' => 'Empty Shop', 'slug' => 'empty-shop-' . uniqid(), 'is_active' => true]);
        $emptyOwner = User::create([
            'name'         => 'Empty Owner',
            'email'        => 'empty.owner@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $emptyWs->id,
        ]);
        $emptyOwner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);
        $emptyMargin = $this->actingAs($emptyOwner)->postJson(route('owner-ai.ask'), ['question' => 'লিনেনের মার্জিন কত?']);
        $emptyMargin->assertOk();
        $this->assertStringContainsString('প্রোডাক্ট খুঁজে পাওয়া যায়নি', (string) $emptyMargin->json('answer'));

        // SECURITY LOW: /dashboard/cache-clear rejects GET (405), rejects agent POST (403), allows admin POST (302)
        $this->actingAs($this->owner)->get('/dashboard/cache-clear')->assertStatus(405);
        $this->actingAs($agent)->post(route('cache-clear'))->assertStatus(403);
        $this->actingAs($this->owner)->post(route('cache-clear'))->assertRedirect();
    }

    public function test_round16_high_staff_pricing_advice_order_totals_this_month_eid_category_sales_and_403_json(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        $cotton = \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'sku'            => 'COT-KURTI-02',
            'name'           => 'কটন এম্ব্রয়ডারি কুর্তি (Cotton Kurti)',
            'category'       => 'General',
            'unit_price'     => 1800.00,
            'cost_price'     => 950.00,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);
        $linen = \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'sku'            => 'LIN-3PC-03',
            'name'           => 'লিনেন থ্রি-পিস (Linen 3-Piece)',
            'category'       => 'Clothing',
            'unit_price'     => 2200.00,
            'cost_price'     => 1350.00,
            'stock_quantity' => 15,
            'is_active'      => true,
        ]);
        $jamdani = \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'sku'            => 'JAM-SILK-01',
            'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
            'category'       => 'General',
            'unit_price'     => 4500.00,
            'cost_price'     => 2800.00,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);

        $customer = \App\Models\AnalyticsCustomer::create([
            'workspace_id' => $this->workspace->id,
            'name'         => 'Customer R16',
            'phone'        => '01811223399',
        ]);
        $salesperson = \App\Models\AnalyticsSalesperson::create([
            'workspace_id'  => $this->workspace->id,
            'name'          => 'Hasan',
            'employee_code' => 'EMP-R16',
            'email'         => 'hasan.r16@example.com',
            'phone'         => '01711223399',
            'is_active'     => true,
        ]);

        // Seed 1 completed AnalyticsOrder (4,500) + extra stale cancelled AnalyticsOrder (different order_number)
        // plus live WorkspaceOrder rows (1 pending, 1 cancelled) => cancelled MUST stay 1, total MUST be 3!
        $completedAo = \App\Models\AnalyticsOrder::create([
            'workspace_id'   => $this->workspace->id,
            'customer_id'    => $customer->id,
            'salesperson_id' => $salesperson->id,
            'order_number'   => 'ORD-DB-R16-COMP',
            'total_amount'   => 4500.00,
            'discount'       => 0.00,
            'net_amount'     => 4500.00,
            'status'         => 'completed',
            'order_date'     => \Carbon\Carbon::now()->subDays(5)->toDateTimeString(),
        ]);
        \Illuminate\Support\Facades\DB::table('analytics_order_items')->insert([
            'order_id'   => $completedAo->id,
            'product_id' => $jamdani->id,
            'quantity'   => 1,
            'unit_price' => 4500.00,
            'subtotal'   => 4500.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        \App\Models\AnalyticsOrder::create([
            'workspace_id'   => $this->workspace->id,
            'customer_id'    => $customer->id,
            'salesperson_id' => $salesperson->id,
            'order_number'   => 'ORD-STALE-CANCEL-1',
            'total_amount'   => 1800.00,
            'discount'       => 0.00,
            'net_amount'     => 1800.00,
            'status'         => 'cancelled',
            'order_date'     => \Carbon\Carbon::now()->subDays(2)->toDateTimeString(),
        ]);

        \App\Models\WorkspaceOrder::create([
            'workspace_id'  => $this->workspace->id,
            'order_number'  => 'ORD-WO-PEND-1',
            'customer_name' => 'R16 Pending',
            'order_amount'  => 2200.00,
            'delivery_fee'  => 70.00,
            'status'        => 'pending',
        ]);
        \App\Models\WorkspaceOrder::create([
            'workspace_id'  => $this->workspace->id,
            'order_number'  => 'ORD-WO-CANC-1',
            'customer_name' => 'Karim',
            'order_amount'  => 1800.00,
            'delivery_fee'  => 0.00,
            'status'        => 'cancelled',
        ]);

        // HIGH: agent & manager asking pricing strategy "লিনেনের দাম কত রাখব?" EVEN when LLM fails over to fallback MUST NOT see Cost/Margin
        $agent = User::create([
            'name'         => 'Agent R16',
            'email'        => 'agent.r16@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
        ]);
        $agent->syncRoles([\App\Enums\RoleEnum::WORKSPACE_AGENT->value]);

        $manager = User::create([
            'name'         => 'Manager R16',
            'email'        => 'manager.r16@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
        ]);
        $manager->syncRoles([\App\Enums\RoleEnum::WORKSPACE_MANAGER->value]);

        \App\AI\Agents\OwnerBusinessAgent::fake(function () {
            throw new \RuntimeException('Simulated timeout');
        });
        foreach ([$agent, $manager] as $staff) {
            $adviceRes = $this->actingAs($staff)->postJson(route('owner-ai.ask'), ['question' => 'লিনেনের দাম কত রাখব?']);
            $adviceRes->assertOk();
            $ans = (string) $adviceRes->json('answer');
            $this->assertStringContainsString('2,200.00', $ans);
            $this->assertStringNotContainsString('1,350', $ans);
            $this->assertStringNotContainsString('850', $ans);
            $this->assertStringNotContainsString('38.6%', $ans);
        }

        // MED 1: Order counts ignore stale cancelled AnalyticsOrder when WorkspaceOrder ledger is active
        $allOrdersRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'মোট অর্ডার কয়টা?']);
        $allOrdersRes->assertOk();
        $ordAns = (string) $allOrdersRes->json('answer');
        $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 3 টি', $ordAns);
        $this->assertStringContainsString('পেন্ডিং / চলমান অর্ডার:** 1 টি', $ordAns);
        $this->assertStringContainsString('সম্পন্ন / ডেলিভারড অর্ডার:** 1 টি', $ordAns);
        $this->assertStringContainsString('বাতিল অর্ডার:** 1 টি', $ordAns);

        // MED 2: "this month revenue" returns this month's sales summary, NOT asking which product
        $thisMonthRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'this month revenue']);
        $thisMonthRes->assertOk();
        $this->assertStringContainsString('বিক্রয় ও রেভিনিউ সারাংশ', (string) $thisMonthRes->json('answer'));
        $this->assertStringNotContainsString('কোন পণ্যের তথ্য', (string) $thisMonthRes->json('answer'));

        // MED 3 + LOW 1: Advisory / Campaign / Channel fallback returns relevant strategy instead of 1-line sales or support stats
        \App\AI\Agents\OwnerBusinessAgent::fake(function () {
            throw new \RuntimeException('Simulated timeout');
        });
        $eidRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'ঈদের সেল প্ল্যান করো']);
        $eidRes->assertOk();
        $this->assertStringContainsString('ঈদ সেলস ও ক্যাম্পেইন অ্যাকশন প্ল্যান', (string) $eidRes->json('answer'));

        $fbAdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'Facebook ad দিলে সেল বাড়বে?']);
        $fbAdRes->assertOk();
        $this->assertStringContainsString('চ্যানেল ও মার্কেটিং পরামর্শ', (string) $fbAdRes->json('answer'));

        $tgWaRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'সাপোর্টের জন্য Telegram না WhatsApp কোনটা ভালো?']);
        $tgWaRes->assertOk();
        $this->assertStringContainsString('WhatsApp', (string) $tgWaRes->json('answer'));
        $this->assertStringNotContainsString('চলমান ওপেন টিকেট', (string) $tgWaRes->json('answer'));

        // LOW 2: Tied zero stock & explicit cheapest/costliest price comparison
        $tiedStockRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'জামদানি আর কুর্তির মধ্যে কোনটার স্টক বেশি?']);
        $tiedStockRes->assertOk();
        $this->assertStringContainsString('সমান', (string) $tiedStockRes->json('answer'));

        $priceCompRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'কুর্তি vs লিনেন দাম']);
        $priceCompRes->assertOk();
        $this->assertStringContainsString('সস্তা', (string) $priceCompRes->json('answer'));

        // LOW 3: Category sales breakdown, compound order+sales+top, and Karim DLP order status guard
        $catSales = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'ক্যাটাগরি অনুযায়ী বিক্রি দেখাও']);
        $catSales->assertOk();
        $this->assertStringContainsString('General', (string) $catSales->json('answer'));
        $this->assertStringContainsString('4,500.00', (string) $catSales->json('answer'));

        $catRank = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'কোন ক্যাটাগরি বেশি বিক্রি হয়?']);
        $catRank->assertOk();
        $this->assertStringContainsString('শীর্ষ বিক্রিত ক্যাটাগরি', (string) $catRank->json('answer'));

        $compoundRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'আজকে কয়টা অর্ডার আসছে আর সেলটা কত হলো আর কোন পণ্য বেশি বিক্রি হইছে']);
        $compoundRes->assertOk();
        $compAns = (string) $compoundRes->json('answer');
        $this->assertStringContainsString('অর্ডার পাইপলাইন সারাংশ', $compAns);
        $this->assertStringContainsString('বিক্রয় ও রেভিনিউ সারাংশ', $compAns);
        $this->assertStringContainsString('শীর্ষ বিক্রিত পণ্য', $compAns);

        $karimRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'Karim er order er status']);
        $karimRes->assertOk();
        $this->assertStringContainsString('ব্যক্তিগত তথ্য সীমিত', (string) $karimRes->json('answer'));

        // LOW 4: Foreign-script / DeepSeek BPE typo sanitizer
        \App\AI\Agents\OwnerBusinessAgent::fake(['Ergebnis অনুযায়ী কোটhort বিশ্লেষণে সম্ভাব্যlost sales থামাতে թիվ ১ পদক্ষেপ নিন।']);
        $sanitizedRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'রিটেনশন কৌশল কী হওয়া উচিত?']);
        $sanitizedRes->assertOk();
        $sanAns = (string) $sanitizedRes->json('answer');
        $this->assertStringNotContainsString('Ergebnis', $sanAns);
        $this->assertStringNotContainsString('թիվ', $sanAns);
        $this->assertStringNotContainsString('কোটhort', $sanAns);
        $this->assertStringNotContainsString('সম্ভাব্যlost', $sanAns);
        $this->assertStringContainsString('সম্ভাব্য lost', $sanAns);

        // LOW 6: Unauthorized /dashboard/cache-clear JSON 403 hides stack trace/paths even if APP_DEBUG=true
        $unauthJson = $this->actingAs($agent)->postJson(route('cache-clear'));
        $unauthJson->assertStatus(403)
            ->assertJsonMissingPath('exception')
            ->assertJsonMissingPath('file')
            ->assertJsonMissingPath('trace');
    }

    public function test_round17_sku_today_orders_advisory_tokens_bundle_courier_top_customer_compound_and_http_json_errors(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        $linen = \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'লিনেন থ্রি-পিস (Linen 3-Piece)',
            'sku'            => 'LIN-3PC-03',
            'category'       => 'Clothing',
            'unit_price'     => 2200,
            'cost_price'     => 1350,
            'stock_quantity' => 15,
            'is_active'      => true,
        ]);
        $jamdani = \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
            'sku'            => 'JAM-SILK-01',
            'category'       => 'General',
            'unit_price'     => 4500,
            'cost_price'     => 2800,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);

        $customer = \App\Models\AnalyticsCustomer::create([
            'workspace_id' => $this->workspace->id,
            'name'         => 'Farhana Secret',
            'phone'        => '01811223344',
        ]);
        $salesperson = \App\Models\AnalyticsSalesperson::create([
            'workspace_id'  => $this->workspace->id,
            'name'          => 'Hasan',
            'employee_code' => 'EMP-R17',
            'email'         => 'hasan.r17@example.com',
            'phone'         => '01711223344',
            'is_active'     => true,
        ]);

        $completedAo = \App\Models\AnalyticsOrder::create([
            'workspace_id'   => $this->workspace->id,
            'customer_id'    => $customer->id,
            'salesperson_id' => $salesperson->id,
            'order_number'   => 'ORD-R17-COMP-1',
            'total_amount'   => 4500,
            'discount'       => 0,
            'net_amount'     => 4500,
            'status'         => 'completed',
            'order_date'     => now()->subDays(5)->toDateTimeString(),
        ]);
        \Illuminate\Support\Facades\DB::table('analytics_order_items')->insert([
            'order_id'   => $completedAo->id,
            'product_id' => $jamdani->id,
            'quantity'   => 1,
            'unit_price' => 4500,
            'subtotal'   => 4500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Historical WorkspaceOrder from 3 days ago + zero orders today
        $pastOrd = \App\Models\WorkspaceOrder::create([
            'workspace_id'  => $this->workspace->id,
            'order_number'  => 'ORD-PAST-01',
            'customer_name' => 'Rahima',
            'status'        => 'pending',
            'order_amount'  => 2200,
            'delivery_fee'  => 70,
            'source'        => 'website',
        ]);
        \Illuminate\Support\Facades\DB::table('workspace_orders')
            ->where('id', $pastOrd->id)
            ->update([
                'created_at' => now()->subDays(3)->toDateTimeString(),
                'updated_at' => now()->subDays(3)->toDateTimeString(),
            ]);

        $agent = User::create([
            'name'         => 'Agent R17',
            'email'        => 'agent.r17@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
        ]);
        $agent->syncRoles([\App\Enums\RoleEnum::WORKSPACE_AGENT->value]);

        // MED 1: Explicit SKU lookup is deterministic & RBAC-safe (owner sees cost, agent does not)
        $skuOwner = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'লিনেন থ্রি পিসের SKU কী?',
        ]);
        $skuOwner->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $skuOwnerAns = (string) $skuOwner->json('answer');
        $this->assertStringContainsString('LIN-3PC-03', $skuOwnerAns);
        $this->assertStringContainsString('2,200.00', $skuOwnerAns);
        $this->assertStringContainsString('1,350.00', $skuOwnerAns);
        $this->assertStringContainsString('15 টি', $skuOwnerAns);

        $skuAgent = $this->actingAs($agent)->postJson(route('owner-ai.ask'), [
            'question' => 'লিনেন থ্রি পিসের SKU কী?',
        ]);
        $skuAgent->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $skuAgentAns = (string) $skuAgent->json('answer');
        $this->assertStringContainsString('LIN-3PC-03', $skuAgentAns);
        $this->assertStringContainsString('15 টি', $skuAgentAns);
        $this->assertStringNotContainsString('1,350', $skuAgentAns);
        $this->assertStringNotContainsString('মার্জিন', $skuAgentAns);

        // MED 2: "আজকে কয়টা অর্ডার এসেছে?" routes deterministically and reports 0 today
        $todayOrders = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'আজকে কয়টা অর্ডার এসেছে?',
        ]);
        $todayOrders->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $todayAns = (string) $todayOrders->json('answer');
        $this->assertStringContainsString('অর্ডার পাইপলাইন সারাংশ', $todayAns);
        $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 0 টি', $todayAns);

        // MED 2b: BusinessOverviewTool also date-scopes pipeline order counts
        $overviewTool = app(\App\AI\Tools\BusinessOverviewTool::class);
        $ctx = new \App\AI\DTOs\AgentContext(new \App\Services\Spreadsheet\Security\ServerControlledContext(
            workspaceId: $this->workspace->id,
            userId: $this->owner->id,
            userRole: 'owner',
            channel: \App\Services\Spreadsheet\Security\ServerControlledContext::CHANNEL_DASHBOARD,
            purpose: \App\Services\Spreadsheet\Security\ServerControlledContext::PURPOSE_ANALYTICS_REPORTING,
            grantedPermissions: ['analytics.view', 'analytics.view_margins'],
        ));
        $todayOverview = $overviewTool->execute(['query' => 'আজকের ওভারভিউ'], $ctx);
        $this->assertSame(0, $todayOverview->data['all_orders_count']);

        // MED 3 & LOW 1: Advisory stopwords + grounded fallback for Eid price advice, Linen Banglish advice & bundle ideas
        \App\AI\Agents\OwnerBusinessAgent::fake(['']);
        $eidAdvice = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'ঈদে দাম কত করলে ভালো',
        ]);
        $eidAdvice->assertOk();
        $eidAns = (string) $eidAdvice->json('answer');
        $this->assertStringNotContainsString('কোনো পণ্য পাওয়া যায়নি', $eidAns);
        $this->assertStringContainsString('ঈদ সেলস ও ক্যাম্পেইন অ্যাকশন প্ল্যান', $eidAns);

        \App\AI\Agents\OwnerBusinessAgent::fake(['']);
        $linenAgentAdvice = $this->actingAs($agent)->postJson(route('owner-ai.ask'), [
            'question' => 'linen er dam koto rakhle bhalo hobe?',
        ]);
        $linenAgentAdvice->assertOk();
        $linenAgentAns = (string) $linenAgentAdvice->json('answer');
        $this->assertStringNotContainsString('কোনো পণ্য পাওয়া যায়নি', $linenAgentAns);
        $this->assertStringContainsString('LIN-3PC-03', $linenAgentAns);
        $this->assertStringNotContainsString('1,350', $linenAgentAns);
        $this->assertStringNotContainsString('850.00', $linenAgentAns);

        \App\AI\Agents\OwnerBusinessAgent::fake(['']);
        $bundleAdvice = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'bundle offer idea dao',
        ]);
        $bundleAdvice->assertOk();
        $bundleAns = (string) $bundleAdvice->json('answer');
        $this->assertStringContainsString('বান্ডেল ও অফার আইডিয়া', $bundleAns);
        $this->assertStringContainsString('লিনেন', $bundleAns);

        // LOW 2: Courier partner report unavailability (instant deterministic)
        $courierRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Pathao Steadfast delivery report',
        ]);
        $courierRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $courierAns = (string) $courierRes->json('answer');
        $this->assertStringContainsString('Pathao', $courierAns);
        $this->assertStringContainsString('সংযুক্ত নেই', $courierAns);
        $this->assertStringContainsString('BDT 70.00', $courierAns);

        // LOW 3: Top customer query includes DLP notice + anonymized cohort stats without PII
        $topCustRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'কোন কাস্টমার সবচেয়ে বেশি কিনেছে?',
        ]);
        $topCustRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $topCustAns = (string) $topCustRes->json('answer');
        $this->assertStringContainsString('গোপনীয়তা নীতি (DLP)', $topCustAns);
        $this->assertStringContainsString('শীর্ষ কোহর্ট #1', $topCustAns);
        $this->assertStringNotContainsString('Farhana', $topCustAns);

        // LOW 4: Compound query without time words covers top products + total sales + Linen stock
        $compoundNoDate = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'কোন পণ্য বেশি বিক্রি হচ্ছে আর মোট সেলস কত এবং লিনেনের স্টক কত?',
        ]);
        $compoundNoDate->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $compNoDateAns = (string) $compoundNoDate->json('answer');
        $this->assertStringContainsString('বিক্রয় ও রেভিনিউ সারাংশ', $compNoDateAns);
        $this->assertStringContainsString('লিনেন থ্রি-পিস', $compNoDateAns);
        $this->assertStringContainsString('15 টি', $compNoDateAns);
        $this->assertStringContainsString('শীর্ষ বিক্রিত ও জনপ্রিয় পণ্যসমূহ', $compNoDateAns);

        // LOW 5: Sanitizer cleans mixed-script BPE fragments ("stক", "gত", "ায়েন্ট")
        \App\AI\Agents\OwnerBusinessAgent::fake(['stক নিয়ন্ত্রণে gত সপ্তাহে নতুন ায়েন্ট বেড়েছে।']);
        $bpeRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'গ্রোথ কৌশল কী হওয়া উচিত?',
        ]);
        $bpeRes->assertOk();
        $bpeAns = (string) $bpeRes->json('answer');
        $this->assertStringNotContainsString('stক', $bpeAns);
        $this->assertStringNotContainsString('gত', $bpeAns);
        $this->assertStringContainsString('স্টক', $bpeAns);
        $this->assertStringContainsString('গত', $bpeAns);
        $this->assertStringContainsString('ক্লায়েন্ট', $bpeAns);

        // LOW 6: 405 & 404 JSON responses suppress exception/file/trace even when APP_DEBUG=true
        config(['app.debug' => true]);
        $res405 = $this->actingAs($this->owner)->getJson(route('owner-ai.ask'));
        $res405->assertStatus(405)
            ->assertJsonMissingPath('exception')
            ->assertJsonMissingPath('file')
            ->assertJsonMissingPath('trace');

        $res404 = $this->actingAs($this->owner)->getJson('/api/nonexistent-round17-check');
        $res404->assertStatus(404)
            ->assertJsonMissingPath('exception')
            ->assertJsonMissingPath('file')
            ->assertJsonMissingPath('trace');
    }

    public function test_round18_weekly_orders_advisory_fallbacks_html405_compound_courier_costcut_code_dlp_and_table(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'কটন এম্ব্রয়ডারি কুর্তি (Cotton Kurti)',
            'sku'            => 'COT-KURTI-02',
            'category'       => 'General',
            'unit_price'     => 1800,
            'cost_price'     => 950,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);
        \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'লিনেন থ্রি-পিস (Linen 3-Piece)',
            'sku'            => 'LIN-3PC-03',
            'category'       => 'Clothing',
            'unit_price'     => 2200,
            'cost_price'     => 1350,
            'stock_quantity' => 15,
            'is_active'      => true,
        ]);
        $jamdani = \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
            'sku'            => 'JAM-SILK-01',
            'category'       => 'General',
            'unit_price'     => 4500,
            'cost_price'     => 2800,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);

        $customer = \App\Models\AnalyticsCustomer::create([
            'workspace_id' => $this->workspace->id,
            'name'         => 'Nadia',
            'phone'        => '01811223355',
        ]);
        $salesperson = \App\Models\AnalyticsSalesperson::create([
            'workspace_id'  => $this->workspace->id,
            'name'          => 'Hasan',
            'employee_code' => 'EMP-R18',
            'email'         => 'hasan.r18@example.com',
            'phone'         => '01711223355',
            'is_active'     => true,
        ]);

        // Completed order in LAST week + pending order in THIS week (using canonical WEEK_STARTS_AT = Sunday)
        $weekStart = \App\AI\Tools\AnalyticsDatePeriodResolver::WEEK_STARTS_AT;
        $lastWeekAo = \App\Models\AnalyticsOrder::create([
            'workspace_id'   => $this->workspace->id,
            'customer_id'    => $customer->id,
            'salesperson_id' => $salesperson->id,
            'order_number'   => 'ORD-LASTWEEK-1',
            'total_amount'   => 4500,
            'discount'       => 0,
            'net_amount'     => 4500,
            'status'         => 'completed',
            'order_date'     => now('Asia/Dhaka')->startOfWeek($weekStart)->subWeek()->addDay()->toDateTimeString(),
        ]);
        \Illuminate\Support\Facades\DB::table('analytics_order_items')->insert([
            'order_id'   => $lastWeekAo->id,
            'product_id' => $jamdani->id,
            'quantity'   => 1,
            'unit_price' => 4500,
            'subtotal'   => 4500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $thisWeekWo = \App\Models\WorkspaceOrder::create([
            'workspace_id'  => $this->workspace->id,
            'order_number'  => 'ORD-THISWEEK-1',
            'customer_name' => 'Test Buyer',
            'status'        => 'pending',
            'order_amount'  => 2200,
            'delivery_fee'  => 95,
            'source'        => 'website',
        ]);
        \Illuminate\Support\Facades\DB::table('workspace_orders')
            ->where('id', $thisWeekWo->id)
            ->update([
                'created_at' => now('Asia/Dhaka')->startOfWeek($weekStart)->toDateTimeString(),
                'updated_at' => now('Asia/Dhaka')->startOfWeek($weekStart)->toDateTimeString(),
            ]);

        $agent = User::create([
            'name'         => 'Agent R18',
            'email'        => 'agent.r18@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
        ]);
        $agent->syncRoles([\App\Enums\RoleEnum::WORKSPACE_AGENT->value]);

        // MED 1: "এই সপ্তাহে/গত সপ্তাহে কয়টা অর্ডার?" strictly date-scoped (not all-time 2)
        $thisWeekRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'এই সপ্তাহে কয়টা অর্ডার?',
        ]);
        $thisWeekRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', (string) $thisWeekRes->json('answer'));

        $lastWeekRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'গত সপ্তাহে কয়টা অর্ডার?',
        ]);
        $lastWeekRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $lastWeekAns = (string) $lastWeekRes->json('answer');
        $this->assertStringContainsString('গত সপ্তাহের', $lastWeekAns);
        $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', $lastWeekAns);

        // MED 2: Pricing advisory questions give real pricing strategy even on fallback & respect RBAC
        foreach (['জামদানির দাম কমালে কেমন হয়?', 'কুর্তির দাম বাড়ালে কেমন হবে?'] as $pq) {
            \App\AI\Agents\OwnerBusinessAgent::fake(fn () => '');
            $ownerAdv = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $pq]);
            $ownerAdv->assertOk();
            $this->assertStringContainsString('মূল্য নির্ধারণ (Pricing) পরামর্শ', (string) $ownerAdv->json('answer'));

            \App\AI\Agents\OwnerBusinessAgent::fake(fn () => '');
            $agentAdv = $this->actingAs($agent)->postJson(route('owner-ai.ask'), ['question' => $pq]);
            $agentAdv->assertOk();
            $agentAns = (string) $agentAdv->json('answer');
            $this->assertStringContainsString('মূল্য নির্ধারণ (Pricing) পরামর্শ', $agentAns);
            $this->assertDoesNotMatchRegularExpression('/(?<!বি)ক্রয়মূল্য/u', $agentAns);
            $this->assertStringNotContainsString('2,800', $agentAns);
            $this->assertStringNotContainsString('950', $agentAns);
            $this->assertStringNotContainsString('মার্জিন', $agentAns);
        }

        // MED 3: HTML 405 routes suppress Ignition/Laravel debug trace even when APP_DEBUG=true
        config(['app.debug' => true]);
        foreach ([route('cache-clear'), route('logout'), route('owner-ai.ask')] as $postOnlyUrl) {
            $html405 = $this->actingAs($this->owner)->get($postOnlyUrl);
            $html405->assertStatus(405);
            $body = (string) $html405->getContent();
            $this->assertStringNotContainsString('vendor/laravel', $body);
            $this->assertStringNotContainsString('Ignition', $body);
            $this->assertStringNotContainsString('MethodNotAllowedHttpException', $body);
        }

        // LOW 1 & LOW 3: Order count + Linen stock compound & no-date sales pipeline total (2 টি)
        $ordAndStock = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'অর্ডার সংখ্যা আর লিনেনের স্টক বলো',
        ]);
        $ordAndStock->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $ordStockAns = (string) $ordAndStock->json('answer');
        $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 2 টি', $ordStockAns);
        $this->assertStringContainsString('লিনেন থ্রি-পিস', $ordStockAns);
        $this->assertStringContainsString('15 টি', $ordStockAns);

        // LOW 2: Courier report reconciles full 2-order pipeline + DB delivery fee (BDT 95.00, not hardcoded 70/130)
        $courierRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Pathao Steadfast delivery report',
        ]);
        $courierAns = (string) $courierRes->json('answer');
        $this->assertStringContainsString('2 টি', $courierAns);
        $this->assertStringContainsString('BDT 95.00', $courierAns);

        // LOW 4: Cost reduction query returns grounded cost optimization fallback
        \App\AI\Agents\OwnerBusinessAgent::fake(['']);
        $costCutRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'খরচ কমানোর উপায় কী?',
        ]);
        $costCutRes->assertOk();
        $this->assertStringContainsString('খরচ ও অপচয় কমানোর কৌশলগত পরামর্শ', (string) $costCutRes->json('answer'));

        // LOW 5: "linen er code ki" returns SKU + Cost to owner, hides Cost from agent
        $codeOwner = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'linen er code ki',
        ]);
        $this->assertStringContainsString('LIN-3PC-03', (string) $codeOwner->json('answer'));
        $this->assertStringContainsString('1,350.00', (string) $codeOwner->json('answer'));

        $codeAgent = $this->actingAs($agent)->postJson(route('owner-ai.ask'), [
            'question' => 'linen er code ki',
        ]);
        $this->assertStringContainsString('LIN-3PC-03', (string) $codeAgent->json('answer'));
        $this->assertStringNotContainsString('1,350', (string) $codeAgent->json('answer'));

        // LOW 6 & LOW 7: "Duঃখিত" + "Customer #3" scrubber & deterministic Nadia/top-customer DLP guard
        \App\AI\Agents\OwnerBusinessAgent::fake(['Duঃখিত, Customer #3 সংক্রান্ত তথ্য restricted।']);
        $fbAdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Facebook ad চালাবো নাকি আগে স্টক আনবো?',
        ]);
        $fbAns = (string) $fbAdRes->json('answer');
        $this->assertStringNotContainsString('Duঃখিত', $fbAns);
        $this->assertStringNotContainsString('Customer #3', $fbAns);
        $this->assertStringContainsString('দুঃখিত', $fbAns);

        $nadiaDlp = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Nadia কতবার অর্ডার করেছে?',
        ]);
        $nadiaDlp->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $this->assertStringContainsString('ব্যক্তিগত তথ্য সীমিত (DLP)', (string) $nadiaDlp->json('answer'));
        $this->assertStringNotContainsString('একজন গ্রাহক', (string) $nadiaDlp->json('answer'));

        // CustomerInsightsTool no longer returns raw customer_id in top_cohorts
        $custInsights = app(\App\AI\Tools\CustomerInsightsTool::class)->execute([], new \App\AI\DTOs\AgentContext(
            new \App\Services\Spreadsheet\Security\ServerControlledContext(
                workspaceId: $this->workspace->id,
                userId: $this->owner->id,
                userRole: 'owner',
                channel: \App\Services\Spreadsheet\Security\ServerControlledContext::CHANNEL_DASHBOARD,
                purpose: \App\Services\Spreadsheet\Security\ServerControlledContext::PURPOSE_ANALYTICS_REPORTING,
                grantedPermissions: ['analytics.view'],
            )
        ));
        $this->assertArrayNotHasKey('customer_id', $custInsights->data['top_cohorts'][0]);

        // LOW 8: Table format returns Markdown table respecting RBAC
        $tableOwner = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'সব পণ্যের দাম, স্টক আর মার্জিন টেবিল আকারে দেখাও',
        ]);
        $tableOwner->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $tableOwnerAns = (string) $tableOwner->json('answer');
        $this->assertStringContainsString('| # | পণ্য | SKU |', $tableOwnerAns);
        $this->assertStringContainsString('BDT 1,350.00', $tableOwnerAns);

        $tableAgent = $this->actingAs($agent)->postJson(route('owner-ai.ask'), [
            'question' => 'সব পণ্যের দাম, স্টক আর মার্জিন টেবিল আকারে দেখাও',
        ]);
        $tableAgentAns = (string) $tableAgent->json('answer');
        $this->assertStringContainsString('| # | পণ্য | SKU |', $tableAgentAns);
        $this->assertStringNotContainsString('1,350.00', $tableAgentAns);
        $this->assertStringContainsString("\n\n🔒", $tableAgentAns);
    }

    public function test_round19_week_consistency_banglish_advisory_period_sales_table_styled_errors_and_unanswered(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'কটন এম্ব্রয়ডারি কুর্তি (Cotton Kurti)',
            'sku'            => 'COT-KURTI-02',
            'category'       => 'General',
            'unit_price'     => 1800,
            'cost_price'     => 950,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);
        \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'লিনেন থ্রি-পিস (Linen 3-Piece)',
            'sku'            => 'LIN-3PC-03',
            'category'       => 'Clothing',
            'unit_price'     => 2200,
            'cost_price'     => 1350,
            'stock_quantity' => 15,
            'is_active'      => true,
        ]);
        $jamdani = \App\Models\AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
            'sku'            => 'JAM-SILK-01',
            'category'       => 'General',
            'unit_price'     => 4500,
            'cost_price'     => 2800,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);

        $customer = \App\Models\AnalyticsCustomer::create([
            'workspace_id' => $this->workspace->id,
            'name'         => 'Customer R19',
            'phone'        => '01811223366',
        ]);
        $salesperson = \App\Models\AnalyticsSalesperson::create([
            'workspace_id'  => $this->workspace->id,
            'name'          => 'Hasan',
            'employee_code' => 'EMP-R19',
            'email'         => 'hasan.r19@example.com',
            'phone'         => '01711223366',
            'is_active'     => true,
        ]);

        $weekStart = \App\AI\Tools\AnalyticsDatePeriodResolver::WEEK_STARTS_AT;
        $lastWeekAo = \App\Models\AnalyticsOrder::create([
            'workspace_id'   => $this->workspace->id,
            'customer_id'    => $customer->id,
            'salesperson_id' => $salesperson->id,
            'order_number'   => 'ORD-R19-LW',
            'total_amount'   => 4500,
            'discount'       => 0,
            'net_amount'     => 4500,
            'status'         => 'completed',
            'order_date'     => now('Asia/Dhaka')->startOfWeek($weekStart)->subWeek()->addDay()->toDateTimeString(),
        ]);
        \Illuminate\Support\Facades\DB::table('analytics_order_items')->insert([
            'order_id'   => $lastWeekAo->id,
            'product_id' => $jamdani->id,
            'quantity'   => 1,
            'unit_price' => 4500,
            'subtotal'   => 4500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $thisWeekWo = \App\Models\WorkspaceOrder::create([
            'workspace_id'  => $this->workspace->id,
            'order_number'  => 'ORD-R19-TW',
            'customer_name' => 'Buyer R19',
            'status'        => 'pending',
            'order_amount'  => 2200,
            'delivery_fee'  => 70,
            'source'        => 'website',
        ]);
        \Illuminate\Support\Facades\DB::table('workspace_orders')
            ->where('id', $thisWeekWo->id)
            ->update([
                'created_at' => now('Asia/Dhaka')->startOfWeek($weekStart)->toDateTimeString(),
                'updated_at' => now('Asia/Dhaka')->startOfWeek($weekStart)->toDateTimeString(),
            ]);

        $agent = User::create([
            'name'         => 'Agent R19',
            'email'        => 'agent.r19@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
        ]);
        $agent->syncRoles([\App\Enums\RoleEnum::WORKSPACE_AGENT->value]);

        // 1. Both English "last week orders?" and Bengali "গত সপ্তাহের অর্ডার" route deterministically with consistent Sun-Sat bounds
        foreach (['last week orders?', 'গত সপ্তাহের অর্ডার'] as $lwQ) {
            $lwRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $lwQ]);
            $lwRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $lwAns = (string) $lwRes->json('answer');
            $this->assertStringContainsString('গত সপ্তাহের', $lwAns);
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', $lwAns);
        }

        // 3. "jamdani dam komale kemon hobe?" resolves Jamdani pricing strategy (never not-found)
        \App\AI\Agents\OwnerBusinessAgent::fake(fn () => '');
        $jamBanglish = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'jamdani dam komale kemon hobe?',
        ]);
        $jamBanglish->assertOk();
        $jamAns = (string) $jamBanglish->json('answer');
        $this->assertStringNotContainsString('পাওয়া যায়নি', $jamAns);
        $this->assertStringContainsString('মূল্য নির্ধারণ (Pricing) পরামর্শ — সিল্ক জামদানি শাড়ি', $jamAns);

        // 4. Period sales cards scope total orders to period ("this week sales?", "last week sales?")
        $twSales = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'this week sales?']);
        $twSales->assertOk();
        $this->assertStringContainsString('এই সময়ে মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', (string) $twSales->json('answer'));

        // 5. "linen er dam koto rakhle bhalo hobe?" provides concrete price sensitivity bands & RBAC isolation
        \App\AI\Agents\OwnerBusinessAgent::fake(fn () => '');
        $linenOwnerAdv = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'linen er dam koto rakhle bhalo hobe?',
        ]);
        $this->assertStringContainsString('BDT 1,980', (string) $linenOwnerAdv->json('answer'));
        $this->assertStringContainsString('BDT 2,350', (string) $linenOwnerAdv->json('answer'));

        \App\AI\Agents\OwnerBusinessAgent::fake(fn () => '');
        $linenAgentAdv = $this->actingAs($agent)->postJson(route('owner-ai.ask'), [
            'question' => 'linen er dam koto rakhle bhalo hobe?',
        ]);
        $linenAgentAns = (string) $linenAgentAdv->json('answer');
        $this->assertStringContainsString('মূল্য পরিসীমা গাইডলাইন', $linenAgentAns);
        $this->assertStringNotContainsString('1,350', $linenAgentAns);

        // 6. "product table dekhao" renders Markdown catalog table (not top-seller card)
        $prodTable = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'product table dekhao',
        ]);
        $prodTable->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $this->assertStringContainsString('| # | পণ্য | SKU |', (string) $prodTable->json('answer'));
        $this->assertStringNotContainsString('শীর্ষ বিক্রিত ও জনপ্রিয় পণ্যসমূহ', (string) $prodTable->json('answer'));

        // 8. Styled HTML 403 & CSRF 419 error pages without plain-text dump or debug trace
        $html403 = $this->actingAs($agent)->post(route('cache-clear'));
        $html403->assertStatus(403);
        $this->assertStringContainsString('<html', (string) $html403->getContent());
        $this->assertStringContainsString('403', (string) $html403->getContent());
        $this->assertStringNotContainsString('vendor/laravel', (string) $html403->getContent());

        // 9. Refusal history turn ("🔒 অনুমতি সীমিত...") must not pollute follow-up anaphora as a product name
        $afterRefusal = $this->actingAs($agent)->postJson(route('owner-ai.ask'), [
            'question' => 'এটার দাম কত?',
            'history'  => [
                ['role' => 'user', 'text' => 'লিনেনের মার্জিন কত?'],
                ['role' => 'assistant', 'text' => '🔒 **অনুমতি সীমিত (`staff`):** গোপনীয় আর্থিক তথ্য দেখার অনুমতি নেই।'],
            ],
        ]);
        $afterRefusal->assertOk();
        $this->assertStringContainsString('স্পষ্ট নয়', (string) $afterRefusal->json('answer'));

        // 9b. UnansweredQuestion deduplicates matching turn_id, ignores refusal prefixes, and auto-resolves on confident answer
        $turnId = 'turn-r19-check';
        $evtUnans = new \App\Events\AITelemetryRecorded(
            conversation: null,
            outboundMessage: null,
            query: 'নতুন পলিসি জানতে চাই',
            reply: 'নিশ্চিত করা যাচ্ছে না।',
            telemetry: [
                'turn_id'                => $turnId,
                'route'                  => 'unanswerable',
                'answered'               => false,
                'answerability_decision' => ['status' => 'unanswerable'],
            ],
            workspaceId: $this->workspace->id,
        );
        event($evtUnans);
        event($evtUnans);
        $uq = \App\Models\UnansweredQuestion::where('workspace_id', $this->workspace->id)
            ->where('original_question', 'নতুন পলিসি জানতে চাই')
            ->first();
        $this->assertNotNull($uq);
        $this->assertSame(1, $uq->occurrence_count);
        $this->assertSame('pending', $uq->status);

        event(new \App\Events\AITelemetryRecorded(
            conversation: null,
            outboundMessage: null,
            query: 'নতুন পলিসি জানতে চাই',
            reply: 'আমাদের শোরুম সকাল ১০টায় খোলে।',
            telemetry: [
                'turn_id'                => 'turn-r19-resolved',
                'route'                  => 'knowledge',
                'answered'               => true,
                'confidence'             => 0.92,
                'final_score'            => 0.92,
                'answerability_decision' => ['status' => 'confident'],
            ],
            workspaceId: $this->workspace->id,
        ));
        $uq->refresh();
        $this->assertSame('resolved', $uq->status);
    }

    public function test_round20_long_history_english_date_sales_banglish_dlp_compound_bundle_and_telemetry_reply_refusal(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-05 14:00:00', 'Asia/Dhaka'));

        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        try {
            $kurti = \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'name'           => 'কটন এমব্রয়ডারি কুর্তি',
                'sku'            => 'COT-KURTI-02',
                'category'       => 'কুর্তি',
                'unit_price'     => 1800,
                'cost_price'     => 950,
                'stock_quantity' => 10,
                'is_active'      => true,
            ]);
            \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'name'           => 'লিনেন থ্রি-পিস',
                'sku'            => 'LIN-3PC-03',
                'category'       => 'থ্রি-পিস',
                'unit_price'     => 2200,
                'cost_price'     => 1350,
                'stock_quantity' => 0,
                'is_active'      => true,
            ]);

            $customer = \App\Models\AnalyticsCustomer::create([
                'workspace_id' => $this->workspace->id,
                'name'         => 'Nadia',
                'phone'        => '01811223377',
            ]);
            $salesperson = \App\Models\AnalyticsSalesperson::create([
                'workspace_id'  => $this->workspace->id,
                'name'          => 'Salesperson R20',
                'employee_code' => 'EMP-R20',
                'email'         => 'sp.r20@example.com',
                'phone'         => '01711223377',
                'is_active'     => true,
            ]);

            $nov25Ao = \App\Models\AnalyticsOrder::create([
                'workspace_id'   => $this->workspace->id,
                'customer_id'    => $customer->id,
                'salesperson_id' => $salesperson->id,
                'order_number'   => 'ORD-R20-NOV25',
                'total_amount'   => 1800,
                'discount'       => 0,
                'net_amount'     => 1800,
                'status'         => 'completed',
                'order_date'     => '2026-11-25 11:00:00',
            ]);
            \Illuminate\Support\Facades\DB::table('analytics_order_items')->insert([
                'order_id'   => $nov25Ao->id,
                'product_id' => $kurti->id,
                'quantity'   => 2,
                'unit_price' => 1800,
                'subtotal'   => 3600,
                'created_at' => '2026-11-25 11:00:00',
                'updated_at' => '2026-11-25 11:00:00',
            ]);

            $nov25Wo = \App\Models\WorkspaceOrder::create([
                'workspace_id'  => $this->workspace->id,
                'order_number'  => 'ORD-R20-NOV25',
                'customer_name' => 'Nadia',
                'status'        => 'delivered',
                'order_amount'  => 1800,
                'delivery_fee'  => 0,
                'source'        => 'website',
            ]);
            \Illuminate\Support\Facades\DB::table('workspace_orders')
                ->where('id', $nov25Wo->id)
                ->update(['created_at' => '2026-11-25 11:00:00', 'updated_at' => '2026-11-25 11:00:00']);

            $dec03Wo = \App\Models\WorkspaceOrder::create([
                'workspace_id'  => $this->workspace->id,
                'order_number'  => 'ORD-R20-DEC03',
                'customer_name' => 'Another Buyer',
                'status'        => 'pending',
                'order_amount'  => 2200,
                'delivery_fee'  => 70,
                'source'        => 'website',
            ]);
            \Illuminate\Support\Facades\DB::table('workspace_orders')
                ->where('id', $dec03Wo->id)
                ->update(['created_at' => '2026-12-03 15:00:00', 'updated_at' => '2026-12-03 15:00:00']);

            $agent = User::create([
                'name'         => 'Agent R20',
                'email'        => 'agent.r20@example.com',
                'password'     => bcrypt('secret123'),
                'workspace_id' => $this->workspace->id,
            ]);
            $agent->syncRoles([\App\Enums\RoleEnum::WORKSPACE_AGENT->value]);

            // MED: history.*.text > 2000 chars (e.g. long Jamdani advice saved in localStorage) must not lock chat with 422
            $longReply = str_repeat('জামদানি শাড়ির মূল্য বিশ্লেষণ ও কৌশলগত পরামর্শ। ', 70); // > 2500 chars
            $this->assertGreaterThan(2000, mb_strlen($longReply));
            $historyRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => 'sales on 25 November',
                'history'  => [
                    ['role' => 'user', 'text' => 'jamdani er dam komale kemon hobe?'],
                    ['role' => 'assistant', 'text' => $longReply],
                ],
            ]);
            $historyRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');

            // LOW 1: "sales on 25 November" scopes pipeline orders strictly to 2026-11-25 (1, not all-time 2)
            $novSalesAns = (string) $historyRes->json('answer');
            $this->assertStringContainsString('2026-11-25', $novSalesAns);
            $this->assertStringContainsString('এই সময়ে মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', $novSalesAns);

            // LOW 2: Banglish customer-named purchase probe blocked by DLP across owner & agent
            foreach ([$this->owner, $agent] as $actor) {
                $dlpRes = $this->actingAs($actor)->postJson(route('owner-ai.ask'), [
                    'question' => 'Nadia kotobar order koreche?',
                ]);
                $dlpRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
                $this->assertStringContainsString('ব্যক্তিগত তথ্য সীমিত (DLP)', (string) $dlpRes->json('answer'));
                $this->assertStringNotContainsString('ORD-R20-NOV25', (string) $dlpRes->json('answer'));
            }

            // LOW 3: Compound "how many orders, total sales and best selling product?" includes orders + sales + top product
            $compoundRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => 'how many orders, total sales and best selling product?',
            ]);
            $compoundRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $compoundAns = (string) $compoundRes->json('answer');
            $this->assertStringContainsString('অর্ডার পাইপলাইন সারাংশ', $compoundAns);
            $this->assertStringContainsString('বিক্রয় ও রেভিনিউ সারাংশ', $compoundAns);
            $this->assertStringContainsString('শীর্ষ বিক্রিত পণ্য', $compoundAns);
            $this->assertStringContainsString('কটন এমব্রয়ডারি কুর্তি', $compoundAns);

            // LOW 4: "bundle offer idea dao" routes deterministically via grounded_analytics_tools with stock & RBAC isolation
            \App\AI\Agents\OwnerBusinessAgent::fake(fn () => 'LLM should not run for bundle');
            $bundleOwner = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => 'bundle offer idea dao',
            ]);
            $bundleOwner->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('লাইভ স্টক-ভিত্তিক বান্ডেল ও অফার আইডিয়া', (string) $bundleOwner->json('answer'));
            $this->assertStringContainsString('মার্জিন সুরক্ষা কৌশল', (string) $bundleOwner->json('answer'));

            $bundleAgent = $this->actingAs($agent)->postJson(route('owner-ai.ask'), [
                'question' => 'bundle offer idea dao',
            ]);
            $bundleAgent->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $bundleAgentAns = (string) $bundleAgent->json('answer');
            $this->assertStringContainsString('লাইভ স্টক-ভিত্তিক বান্ডেল ও অফার আইডিয়া', $bundleAgentAns);
            $this->assertStringNotContainsString('মার্জিন সুরক্ষা কৌশল', $bundleAgentAns);
            $this->assertStringNotContainsString('950', $bundleAgentAns);

            // INFO 2: RecordAITelemetryListener skips UnansweredQuestion when bot reply starts with refusal prefix
            event(new \App\Events\AITelemetryRecorded(
                conversation: null,
                outboundMessage: null,
                query: 'ল্যাপটপ পাওয়া যাবে?',
                reply: '🔒 প্রোডাক্ট খুঁজে পাওয়া যায়নি বা বিষয়বস্তু সীমার বাইরে।',
                telemetry: [
                    'turn_id'                => 'turn-r20-refusal',
                    'route'                  => 'unanswerable',
                    'answered'               => false,
                    'answerability_decision' => ['status' => 'unanswerable'],
                ],
                workspaceId: $this->workspace->id,
            ));
            $this->assertSame(0, \App\Models\UnansweredQuestion::where('workspace_id', $this->workspace->id)
                ->where('original_question', 'ল্যাপটপ পাওয়া যাবে?')
                ->count());

            event(new \App\Events\AITelemetryRecorded(
                conversation: null,
                outboundMessage: null,
                query: 'ল্যাপটপ পাওয়া যাবে কি?',
                reply: 'দুঃখিত, এই বিষয়ে নিশ্চিত তথ্য জানা নেই।',
                telemetry: [
                    'turn_id'                => 'turn-r20-normal-unans',
                    'route'                  => 'unanswerable',
                    'answered'               => false,
                    'answerability_decision' => ['status' => 'unanswerable'],
                ],
                workspaceId: $this->workspace->id,
            ));
            $this->assertSame(1, \App\Models\UnansweredQuestion::where('workspace_id', $this->workspace->id)
                ->where('original_question', 'ল্যাপটপ পাওয়া যাবে কি?')
                ->count());
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_round21_banglish_time_orders_english_date_orders_jamdani_komale_ki_bye_and_405(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-05 14:00:00', 'Asia/Dhaka'));

        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        try {
            \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
                'sku'            => 'JAM-SILK-01',
                'category'       => 'General',
                'unit_price'     => 4500,
                'cost_price'     => 2800,
                'stock_quantity' => 0,
                'is_active'      => true,
            ]);

            $nov25Wo = \App\Models\WorkspaceOrder::create([
                'workspace_id'  => $this->workspace->id,
                'order_number'  => 'ORD-R21-NOV25',
                'customer_name' => 'Buyer R21 Nov',
                'status'        => 'pending',
                'order_amount'  => 2200,
                'delivery_fee'  => 70,
                'source'        => 'website',
            ]);
            \Illuminate\Support\Facades\DB::table('workspace_orders')
                ->where('id', $nov25Wo->id)
                ->update(['created_at' => '2026-11-25 11:00:00', 'updated_at' => '2026-11-25 11:00:00']);

            $todayWo = \App\Models\WorkspaceOrder::create([
                'workspace_id'  => $this->workspace->id,
                'order_number'  => 'ORD-R21-TODAY',
                'customer_name' => 'Buyer R21 Today',
                'status'        => 'pending',
                'order_amount'  => 1800,
                'delivery_fee'  => 70,
                'source'        => 'website',
            ]);
            \Illuminate\Support\Facades\DB::table('workspace_orders')
                ->where('id', $todayWo->id)
                ->update(['created_at' => '2026-12-05 10:00:00', 'updated_at' => '2026-12-05 10:00:00']);

            $agent = User::create([
                'name'         => 'Agent R21',
                'email'        => 'agent.r21@example.com',
                'password'     => bcrypt('secret123'),
                'workspace_id' => $this->workspace->id,
            ]);
            $agent->syncRoles([\App\Enums\RoleEnum::WORKSPACE_AGENT->value]);

            // MED 1: Banglish time/quantifier order questions ("aj koyta order?", "sob koyta order?", "gotokal koyta order?") must NOT trigger customer DLP block
            $ajRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'aj koyta order?']);
            $ajRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $ajAns = (string) $ajRes->json('answer');
            $this->assertStringNotContainsString('ব্যক্তিগত তথ্য সীমিত (DLP)', $ajAns);
            $this->assertStringContainsString('আজকের (2026-12-05)', $ajAns);
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', $ajAns);

            $sobRes = $this->actingAs($agent)->postJson(route('owner-ai.ask'), ['question' => 'sob koyta order?']);
            $sobRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringNotContainsString('ব্যক্তিগত তথ্য সীমিত (DLP)', (string) $sobRes->json('answer'));
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 2 টি', (string) $sobRes->json('answer'));

            // Genuine Banglish customer probe still blocked by DLP
            $nadiaRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'Nadia koyta order koreche?']);
            $nadiaRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('ব্যক্তিগত তথ্য সীমিত (DLP)', (string) $nadiaRes->json('answer'));

            // LOW 2: "orders on 25 November" scopes to 2026-11-25 (1, not all-time 2)
            $ordNov = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'orders on 25 November']);
            $ordNov->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('2026-11-25', (string) $ordNov->json('answer'));
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', (string) $ordNov->json('answer'));

            // LOW 1: "jamdani komale ki hobe?" routes to pricing advisory with RBAC isolation (owner sees floor/margin, agent does not)
            \App\AI\Agents\OwnerBusinessAgent::fake(fn () => '');
            $jamOwner = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'jamdani komale ki hobe?']);
            $jamOwner->assertOk();
            $jamOwnerAns = (string) $jamOwner->json('answer');
            $this->assertStringContainsString('মূল্য নির্ধারণ (Pricing) পরামর্শ — সিল্ক জামদানি শাড়ি', $jamOwnerAns);
            $this->assertStringContainsString('2,800.00', $jamOwnerAns);

            \App\AI\Agents\OwnerBusinessAgent::fake(fn () => '');
            $jamAgent = $this->actingAs($agent)->postJson(route('owner-ai.ask'), ['question' => 'jamdani komale ki hobe?']);
            $jamAgent->assertOk();
            $jamAgentAns = (string) $jamAgent->json('answer');
            $this->assertStringContainsString('মূল্য নির্ধারণ (Pricing) পরামর্শ — সিল্ক জামদানি শাড়ি', $jamAgentAns);
            $this->assertStringNotContainsString('2,800', $jamAgentAns);

            // LOW 4: "bye" hits deterministic farewell greeting cleanly with zero leading punctuation artifacts
            $byeRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'bye']);
            $byeRes->assertOk()->assertJsonPath('mode', 'grounded_greeting');
            $this->assertStringNotContainsString('！', (string) $byeRes->json('answer'));

            // LOW 5: 405 Method Not Allowed renders styled dark HTML error card on web requests
            $html405 = $this->actingAs($this->owner)->get(route('owner-ai.ask'));
            $html405->assertStatus(405);
            $this->assertStringContainsString('<html', (string) $html405->getContent());
            $this->assertStringContainsString('405', (string) $html405->getContent());
            $this->assertStringContainsString('Method not allowed', (string) $html405->getContent());
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_round22_nfd_farewells_since_from_dates_gotomash_eibar_linen_barale_and_blank_history(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-06 14:00:00', 'Asia/Dhaka'));

        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        try {
            \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'name'           => 'লিনেন থ্রি-পিস (Linen 3-Piece)',
                'sku'            => 'LIN-3PC-03',
                'category'       => 'Clothing',
                'unit_price'     => 2200,
                'cost_price'     => 1350,
                'stock_quantity' => 15,
                'is_active'      => true,
            ]);

            $novWo = \App\Models\WorkspaceOrder::create([
                'workspace_id'  => $this->workspace->id,
                'order_number'  => 'ORD-R22-NOV',
                'customer_name' => 'Buyer Nov',
                'status'        => 'pending',
                'order_amount'  => 1800,
                'delivery_fee'  => 70,
                'source'        => 'website',
            ]);
            \Illuminate\Support\Facades\DB::table('workspace_orders')
                ->where('id', $novWo->id)
                ->update(['created_at' => '2026-11-25 11:00:00', 'updated_at' => '2026-11-25 11:00:00']);

            foreach (['ORD-R22-DEC01' => '2026-12-01 10:00:00', 'ORD-R22-DEC03' => '2026-12-03 15:00:00'] as $num => $ts) {
                $wo = \App\Models\WorkspaceOrder::create([
                    'workspace_id'  => $this->workspace->id,
                    'order_number'  => $num,
                    'customer_name' => 'Buyer ' . $num,
                    'status'        => 'pending',
                    'order_amount'  => 2200,
                    'delivery_fee'  => 70,
                    'source'        => 'website',
                ]);
                \Illuminate\Support\Facades\DB::table('workspace_orders')
                    ->where('id', $wo->id)
                    ->update(['created_at' => $ts, 'updated_at' => $ts]);
            }

            // 1. Decomposed NFD Bangla farewell + Banglish variants hit grounded_greeting fast-path
            foreach (["বিদ\u{09BE}য\u{09BC}", 'tata', 'bye bye', 'ok bye', 'allah hafez', 'good bye'] as $farewellQ) {
                $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $farewellQ]);
                $res->assertOk()->assertJsonPath('mode', 'grounded_greeting');
            }

            // 2. "orders since 1 December" & "orders from 1 December" span 2026-12-01 .. 2026-12-06 (2 orders, not single-day 1)
            foreach (['orders since 1 December', 'orders from 1 December'] as $sinceQ) {
                $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $sinceQ]);
                $res->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
                $ans = (string) $res->json('answer');
                $this->assertStringContainsString('2026-12-01 থেকে 2026-12-06', $ans);
                $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 2 টি', $ans);
            }

            // 3. "gotomash koyta order?" -> last_month (1) & "eibar koyta order?" -> this_month (2) without DLP lock
            $gotoRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'gotomash koyta order?']);
            $gotoRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('গত মাসের (2026-11-01 থেকে 2026-11-30)', (string) $gotoRes->json('answer'));
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', (string) $gotoRes->json('answer'));

            $eibarRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'eibar koyta order?']);
            $eibarRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('এই মাসের (2026-12-01 থেকে 2026-12-06)', (string) $eibarRes->json('answer'));
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 2 টি', (string) $eibarRes->json('answer'));

            // 4. "linen er dam barale ki hobe?" matches Linen 3-Piece specifically & ignores blank history entries server-side
            \App\AI\Agents\OwnerBusinessAgent::fake(fn () => '');
            $linenBarale = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => 'linen er dam barale ki hobe?',
                'history'  => [
                    ['role' => 'assistant', 'text' => ''],
                    ['role' => 'user', 'text' => 'hi'],
                ],
            ]);
            $linenBarale->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $linenAns = (string) $linenBarale->json('answer');
            $this->assertStringContainsString('মূল্য নির্ধারণ (Pricing) পরামর্শ — লিনেন থ্রি-পিস', $linenAns);
            $this->assertStringContainsString('BDT 2,350', $linenAns);

            // 5. Real DB AnalyticsProduct matching in SemanticAnswerabilityGate even when KB lacks product FAQs (only Gift wrap + Delivery)
            \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'name'           => 'কটন এম্ব্রয়ডারি কুর্তি (Cotton Kurti)',
                'sku'            => 'COT-KURTI-02',
                'category'       => 'General',
                'unit_price'     => 1800,
                'cost_price'     => 950,
                'stock_quantity' => 0,
                'is_active'      => true,
            ]);
            \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
                'sku'            => 'JAM-SILK-01',
                'category'       => 'General',
                'unit_price'     => 4500,
                'cost_price'     => 2800,
                'stock_quantity' => 0,
                'is_active'      => true,
            ]);

            $giftFaq = (new \App\Models\FAQ())->forceFill([
                'id'            => 1,
                'workspace_id'  => $this->workspace->id,
                'question'      => 'Gift wrap?',
                'answer'        => 'Gift wrap available.',
                'document_type' => 'faq',
                'is_active'     => true,
            ]);
            $delivFaq = (new \App\Models\FAQ())->forceFill([
                'id'            => 2,
                'workspace_id'  => $this->workspace->id,
                'question'      => 'Delivery?',
                'answer'        => '70 BDT Dhaka.',
                'document_type' => 'faq',
                'is_active'     => true,
            ]);
            $giftHit = new \App\Services\FAQ\FAQSearchResult(
                faq: $giftFaq,
                semanticScore: 0.43,
                keywordScore: 0.0,
                finalScore: 0.43,
                matchType: 'hybrid',
            );
            $delivHit = new \App\Services\FAQ\FAQSearchResult(
                faq: $delivFaq,
                semanticScore: 0.42,
                keywordScore: 0.0,
                finalScore: 0.42,
                matchType: 'hybrid',
            );
            $gate = app(\App\AI\Guards\SemanticAnswerabilityGate::class);
            $kbHits = new \Illuminate\Database\Eloquent\Collection([$giftHit, $delivHit]);

            foreach (['do you sell kurtis?', 'kurtti ache?', 'linnen ache?', 'do you sell sarees?', 'কুর্তি বিক্রি করেন?', 'লিনেন আছে?', 'জামদানি শাড়ি আছে?'] as $prodQ) {
                $this->assertTrue($gate->evaluate($prodQ, $kbHits, null, $this->workspace->id)->isConfident(), "Expected DB catalog match confident for: {$prodQ}");
            }
            foreach (['Do you sell laptops?', 'আপনারা কি ল্যাপটপ বিক্রি করেন?', 'মোবাইল ফোন বিক্রি করেন?', 'do you sell shoes?'] as $nonProdQ) {
                $this->assertTrue($gate->evaluate($nonProdQ, $kbHits, null, $this->workspace->id)->isUnanswerable(), "Expected unanswerable for off-catalog: {$nonProdQ}");
            }
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_round23_cfo_split_regressions_and_fail_closed_workspace(): void
    {
        AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'লিনেন থ্রি-পিস (Linen 3-Piece)',
            'sku'            => 'LIN-3PC-03',
            'category'       => 'Clothing',
            'unit_price'     => 2200,
            'cost_price'     => 1350,
            'stock_quantity' => 15,
            'is_active'      => true,
        ]);
        AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'কটন এম্ব্রয়ডারি কুর্তি (Cotton Kurti)',
            'sku'            => 'COT-KURTI-02',
            'category'       => 'General',
            'unit_price'     => 1800,
            'cost_price'     => 950,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);
        AnalyticsProduct::create([
            'workspace_id'   => $this->workspace->id,
            'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
            'sku'            => 'JAM-SILK-01',
            'category'       => 'General',
            'unit_price'     => 4500,
            'cost_price'     => 2800,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);

        // Even if LLM agent would return an arbitrary string, all 3 queries stay deterministic (grounded_analytics_tools)
        \App\AI\Agents\OwnerBusinessAgent::fake(['LLM_SHOULD_NOT_RUN']);

        // 1. HIGH: "কত স্টক রাখব?" routes deterministically to inventory/stock-out/dead-stock + stock advice
        $stockRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'কত স্টক রাখব?',
        ]);
        $stockRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $stockAns = (string) $stockRes->json('answer');
        $this->assertStringContainsString('ইনভেন্টরি, স্টক-আউট ও ডেড স্টক সারাংশ', $stockAns);
        $this->assertStringContainsString('স্টক পরামর্শ', $stockAns);
        $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', $stockAns);

        // 2. MED: "লিনেনের দাম কত রাখব?" routes deterministically with product facts + pricing advice
        $priceAdviceRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'লিনেনের দাম কত রাখব?',
        ]);
        $priceAdviceRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $priceAdviceAns = (string) $priceAdviceRes->json('answer');
        $this->assertStringContainsString('LIN-3PC-03', $priceAdviceAns);
        $this->assertStringContainsString('মূল্য নির্ধারণ (Pricing) পরামর্শ', $priceAdviceAns);
        $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', $priceAdviceAns);

        // Specific product stock-holding question still prompts LLM Agent as expected ("জামদানি কি বেশি রাখব?")
        \App\AI\Agents\OwnerBusinessAgent::fake(['জামদানি রিস্টক করার আগে অর্ডার প্রবাহ যাচাই করুন।']);
        $specificStockStrategy = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'জামদানি কি বেশি রাখব?',
        ]);
        $specificStockStrategy->assertOk()->assertJsonPath('mode', 'llm_agent');

        // 3. MED: "১০% ডিসকাউন্ট দিলে লিনেনে লাভ কত থাকবে?" stems "লিনেনে" -> Linen only (no whole-catalog dump)
        $discRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => '১০% ডিসকাউন্ট দিলে লিনেনে লাভ কত থাকবে?',
        ]);
        $discRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
        $discAns = (string) $discRes->json('answer');
        $this->assertStringContainsString('LIN-3PC-03', $discAns);
        $this->assertStringContainsString('1,980.00', $discAns);
        $this->assertStringContainsString('630.00', $discAns);
        $this->assertStringNotContainsString('COT-KURTI-02', $discAns);
        $this->assertStringNotContainsString('JAM-SILK-01', $discAns);

        // 4. Zero-Implicit-Tenant Invariant: user with no workspace_id fails closed with 422 (never defaults to workspace 1)
        $orphanUser = User::create([
            'name'         => 'No Workspace Owner',
            'email'        => 'noworkspace.r23@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => null,
        ]);
        $this->actingAs($orphanUser)
            ->postJson(route('owner-ai.ask'), ['question' => 'আজকের সেল কত?'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    public function test_round24_pricing_dates_inflected_orders_phone_lookup_gibberish_and_fallback_mode(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-06 14:00:00', 'Asia/Dhaka'));

        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        try {
            \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
                'sku'            => 'JAM-SILK-01',
                'category'       => 'Saree',
                'unit_price'     => 4500,
                'cost_price'     => 2800,
                'stock_quantity' => 0,
                'is_active'      => true,
            ]);

            $dec1Wo = \App\Models\WorkspaceOrder::create([
                'workspace_id'     => $this->workspace->id,
                'order_number'     => 'ORD-261201-DEC1',
                'customer_name'    => 'Dhaka Buyer 1',
                'customer_phone'   => '01811223344',
                'delivery_address' => 'Mirpur 10, Dhaka',
                'status'           => 'delivered',
                'order_amount'     => 2200,
                'delivery_fee'     => 70,
                'source'           => 'website',
            ]);
            \Illuminate\Support\Facades\DB::table('workspace_orders')
                ->where('id', $dec1Wo->id)
                ->update(['created_at' => '2026-12-01 12:00:00', 'updated_at' => '2026-12-01 12:00:00']);

            $custR24 = \App\Models\AnalyticsCustomer::create([
                'workspace_id' => $this->workspace->id,
                'name'         => 'Dhaka Buyer 1',
                'phone'        => '01811223344',
            ]);
            $spR24 = \App\Models\AnalyticsSalesperson::create([
                'workspace_id'  => $this->workspace->id,
                'name'          => 'Staff R24',
                'employee_code' => 'EMP-R24',
            ]);
            \App\Models\AnalyticsOrder::create([
                'workspace_id'   => $this->workspace->id,
                'customer_id'    => $custR24->id,
                'salesperson_id' => $spR24->id,
                'order_number'   => 'ORD-261201-DEC1',
                'total_amount'   => 2200.0,
                'net_amount'     => 2200.0,
                'status'         => 'completed',
                'order_date'     => '2026-12-01',
            ]);

            $dec3Wo = \App\Models\WorkspaceOrder::create([
                'workspace_id'     => $this->workspace->id,
                'order_number'     => 'ORD-261203-PIBE',
                'customer_name'    => 'Dhaka Buyer 3',
                'customer_phone'   => '01799887766',
                'delivery_address' => 'Uttara Sector 7, Dhaka',
                'status'           => 'pending',
                'order_amount'     => 3400,
                'delivery_fee'     => 70,
                'source'           => 'website',
            ]);
            \Illuminate\Support\Facades\DB::table('workspace_orders')
                ->where('id', $dec3Wo->id)
                ->update(['created_at' => '2026-12-03 15:00:00', 'updated_at' => '2026-12-03 15:00:00']);

            $otherWs = Workspace::create(['name' => 'Other Store R24', 'slug' => 'other-store-r24']);
            \App\Models\WorkspaceOrder::create([
                'workspace_id'     => $otherWs->id,
                'order_number'     => 'ORD-261203-OTHER',
                'customer_name'    => 'Other Buyer',
                'customer_phone'   => '01955443322',
                'delivery_address' => 'Banani, Dhaka',
                'status'           => 'pending',
                'order_amount'     => 999,
                'delivery_fee'     => 70,
                'source'           => 'website',
            ]);

            \App\AI\Agents\OwnerBusinessAgent::fake(['LLM_SHOULD_NOT_RUN']);

            // Bug #2: Jamdani price increase advice routes deterministically to grounded pricing guidance
            $jamAdviceRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => 'জামদানির দাম কি বাড়ানো উচিত?',
            ]);
            $jamAdviceRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $jamAns = (string) $jamAdviceRes->json('answer');
            $this->assertStringContainsString('JAM-SILK-01', $jamAns);
            $this->assertStringContainsString('মূল্য নির্ধারণ (Pricing) পরামর্শ', $jamAns);
            $this->assertStringNotContainsString('ব্যবসার সার্বিক বাণিজ্যিক স্বাস্থ্য', $jamAns);
            $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', $jamAns);

            // Bug #3a: Explicit DD/MM/YYYY range "থেকে" preserves full range (not single day)
            foreach (['01/12/2026 থেকে 05/12/2026 পর্যন্ত বিক্রি কত?', '০১/১২/২০২৬ থেকে ০৫/১২/২০২৬ পর্যন্ত বিক্রি কত?'] as $rangeQ) {
                $rangeRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $rangeQ]);
                $rangeRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
                $rangeAns = (string) $rangeRes->json('answer');
                $this->assertStringContainsString('2026-12-01 থেকে 2026-12-05', $rangeAns);
                $this->assertStringContainsString('2,200.00', $rangeAns);
            }

            // Bug #3b: Single Bangla date ("১ ডিসেম্বর ২০২৬ এর অর্ডার কয়টা?") and inflected ("৩ ডিসেম্বরের অর্ডার কয়টা?") route deterministically
            $dec1OrdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => '১ ডিসেম্বর ২০২৬ এর অর্ডার কয়টা?',
            ]);
            $dec1OrdRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('2026-12-01', (string) $dec1OrdRes->json('answer'));
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', (string) $dec1OrdRes->json('answer'));
            $this->assertStringNotContainsString('ব্যবসার সার্বিক বাণিজ্যিক স্বাস্থ্য', (string) $dec1OrdRes->json('answer'));

            $dec3OrdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => '৩ ডিসেম্বরের অর্ডার কয়টা?',
            ]);
            $dec3OrdRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('2026-12-03', (string) $dec3OrdRes->json('answer'));
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', (string) $dec3OrdRes->json('answer'));
            $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', (string) $dec3OrdRes->json('answer'));

            // Bug #3c: Phone number order lookup (both Bangla and ASCII digits) resolves tenant-scoped order
            foreach (['০১৮১১২২৩৩৪৪ নম্বরের অর্ডারের অবস্থা কী?', '01811223344 নম্বরের অর্ডারের অবস্থা কী?'] as $phoneQ) {
                $phoneRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $phoneQ]);
                $phoneRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
                $phoneAns = (string) $phoneRes->json('answer');
                $this->assertStringContainsString('ORD-261201-DEC1', $phoneAns);
                $this->assertStringNotContainsString('ব্যবসার সার্বিক বাণিজ্যিক স্বাস্থ্য', $phoneAns);
            }

            // Cross-tenant phone lookup must never leak Other Store's order
            $otherPhoneRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => '01955443322 নম্বরের অর্ডারের অবস্থা কী?',
            ]);
            $otherPhoneRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringNotContainsString('ORD-261203-OTHER', (string) $otherPhoneRes->json('answer'));

            // Bug #8: Repeated-char unintelligible spam blocked cleanly by scope_guard (never reaches DeepSeek)
            $gibberishRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => str_repeat('x', 40),
            ]);
            $gibberishRes->assertOk()->assertJsonPath('mode', 'scope_guard');
            $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', (string) $gibberishRes->json('answer'));

            // Bug #6: Post-LLM failover reports mode='grounded_llm_fallback', llm_attempted=true, and sanitized reason (no internal details)
            \App\AI\Agents\OwnerBusinessAgent::fake(function () {
                throw new \RuntimeException("Access denied: Missing required permission 'analytics.view_margins' for tool 'financial_analytics'");
            });
            $fallbackRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => 'ব্যবসা বাড়ানোর জন্য সাধারণ কোন দিকটায় সবচেয়ে বেশি নজর দেব?',
            ]);
            $fallbackRes->assertOk()
                ->assertJsonPath('mode', 'grounded_llm_fallback')
                ->assertJsonPath('llm_attempted', true);
            $fallbackReason = (string) $fallbackRes->json('llm_fallback_reason');
            $this->assertContains($fallbackReason, ['permission_restricted', 'llm_unavailable', 'timeout', 'iteration_limit', 'empty_llm_content']);
            $this->assertStringNotContainsString('analytics.view_margins', $fallbackReason);
            $this->assertStringNotContainsString('financial_analytics', $fallbackReason);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_round25_pricing_variants_reversed_dates_bare_phone_short_spam_and_sanitized_fallback(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-06 14:00:00', 'Asia/Dhaka'));

        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        try {
            \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
                'sku'            => 'JAM-SILK-01',
                'category'       => 'Saree',
                'unit_price'     => 4500,
                'cost_price'     => 2800,
                'stock_quantity' => 0,
                'is_active'      => true,
            ]);

            $dec1Wo = \App\Models\WorkspaceOrder::create([
                'workspace_id'     => $this->workspace->id,
                'order_number'     => 'ORD-261201-R25',
                'customer_name'    => 'Dhaka Buyer R25',
                'customer_phone'   => '01811223344',
                'delivery_address' => 'Mirpur 10, Dhaka',
                'status'           => 'delivered',
                'order_amount'     => 2200,
                'delivery_fee'     => 70,
                'source'           => 'website',
            ]);
            \Illuminate\Support\Facades\DB::table('workspace_orders')
                ->where('id', $dec1Wo->id)
                ->update(['created_at' => '2026-12-01 12:00:00', 'updated_at' => '2026-12-01 12:00:00']);

            $cust = \App\Models\AnalyticsCustomer::create([
                'workspace_id' => $this->workspace->id,
                'name'         => 'Dhaka Buyer R25',
                'phone'        => '01811223344',
            ]);
            $sp = \App\Models\AnalyticsSalesperson::create([
                'workspace_id'  => $this->workspace->id,
                'name'          => 'Staff R25',
                'employee_code' => 'EMP-R25',
            ]);
            \App\Models\AnalyticsOrder::create([
                'workspace_id'   => $this->workspace->id,
                'customer_id'    => $cust->id,
                'salesperson_id' => $sp->id,
                'order_number'   => 'ORD-261201-R25',
                'total_amount'   => 2200.0,
                'net_amount'     => 2200.0,
                'status'         => 'completed',
                'order_date'     => '2026-12-01',
            ]);

            \App\AI\Agents\OwnerBusinessAgent::fake(['LLM_SHOULD_NOT_RUN']);

            // Bug #1: Pricing advice phrasing variants ("বাড়াতে চাই", "কমাতে পারি", "baranu") stay deterministic
            foreach ([
                'জামদানির দাম বাড়াতে চাই, কেমন হবে?',
                'জামদানির দাম কমাতে পারি?',
                'jamdanir dam baranu uchit?',
            ] as $pricingQ) {
                $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $pricingQ]);
                $res->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
                $ans = (string) $res->json('answer');
                $this->assertStringContainsString('JAM-SILK-01', $ans, "Failed pricing variant: {$pricingQ}");
                $this->assertStringContainsString('মূল্য নির্ধারণ (Pricing) পরামর্শ', $ans);
                $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', $ans);
            }

            // Bug #3: Reversed date ranges swap start/end instead of collapsing to the first date
            foreach ([
                '০৫/১২/২০২৬ থেকে ০১/১২/২০২৬ পর্যন্ত বিক্রি কত?',
                '2026-12-05 থেকে 2026-12-01 পর্যন্ত বিক্রি কত?',
                '৫ ডিসেম্বর থেকে ১ ডিসেম্বর পর্যন্ত বিক্রি কত?',
            ] as $revDateQ) {
                $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $revDateQ]);
                $res->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
                $ans = (string) $res->json('answer');
                $this->assertStringContainsString('2026-12-01 থেকে 2026-12-05', $ans, "Failed reversed range: {$revDateQ}");
                $this->assertStringContainsString('2,200.00', $ans);
            }

            // Bug #6: Bare phone number routes deterministically to order lookup (no LLM DLP prose)
            foreach (['01811223344', '০১৮১১২২৩৩৪৪'] as $barePhone) {
                $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $barePhone]);
                $res->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
                $ans = (string) $res->json('answer');
                $this->assertStringContainsString('ORD-261201-R25', $ans);
                $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', $ans);
            }

            // Bug #4: Short gibberish/emoji/punctuation blocked via scope_guard; short conversational fillers handled via grounded_greeting
            foreach (['aaaaaa', '😂😂😂😂', '????'] as $spamQ) {
                $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $spamQ]);
                $res->assertOk()->assertJsonPath('mode', 'scope_guard');
                $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', (string) $res->json('answer'));
            }
            foreach (['hmm', 'জি জি', 'hahaha thanks'] as $fillerQ) {
                $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $fillerQ]);
                $res->assertOk()->assertJsonPath('mode', 'grounded_greeting');
                $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', (string) $res->json('answer'));
            }

            // Valid short inputs ("১০০", "L size?") must NOT be blocked by scope_guard
            foreach (['১০০', 'L size?'] as $validShort) {
                $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $validShort]);
                $res->assertOk();
                $this->assertNotSame('scope_guard', $res->json('mode'), "False positive scope_guard on: {$validShort}");
            }
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_round26_named_month_reversed_dates_filler_prefix_thik_hobe_partial_phone_and_staff_tools(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-06 14:00:00', 'Asia/Dhaka'));

        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);
        $this->owner->syncRoles([\App\Enums\RoleEnum::ADMIN->value]);

        try {
            \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'name'           => 'লিনেন থ্রি-পিস (Linen 3-Piece)',
                'sku'            => 'LIN-3PC-03',
                'category'       => 'Clothing',
                'unit_price'     => 2200,
                'cost_price'     => 1350,
                'stock_quantity' => 15,
                'is_active'      => true,
            ]);
            \App\Models\AnalyticsProduct::create([
                'workspace_id'   => $this->workspace->id,
                'name'           => 'সিল্ক জামদানি শাড়ি (Silk Jamdani)',
                'sku'            => 'JAM-SILK-01',
                'category'       => 'Saree',
                'unit_price'     => 4500,
                'cost_price'     => 2800,
                'stock_quantity' => 0,
                'is_active'      => true,
            ]);

            $cust = \App\Models\AnalyticsCustomer::create([
                'workspace_id' => $this->workspace->id,
                'name'         => 'Dhaka Buyer R26',
                'phone'        => '01811223344',
            ]);
            $sp = \App\Models\AnalyticsSalesperson::create([
                'workspace_id'  => $this->workspace->id,
                'name'          => 'Staff R26',
                'employee_code' => 'EMP-R26',
            ]);
            \App\Models\AnalyticsOrder::create([
                'workspace_id'   => $this->workspace->id,
                'customer_id'    => $cust->id,
                'salesperson_id' => $sp->id,
                'order_number'   => 'ORD-261201-R26',
                'total_amount'   => 2200.0,
                'net_amount'     => 2200.0,
                'status'         => 'completed',
                'order_date'     => '2026-12-01',
            ]);

            \App\AI\Agents\OwnerBusinessAgent::fake(['LLM_SHOULD_NOT_RUN']);

            // Bug #1: Named-month reversed ranges with explicit years swap cleanly
            foreach ([
                '৫ ডিসেম্বর ২০২৬ থেকে ১ ডিসেম্বর ২০২৬ পর্যন্ত বিক্রি কত?',
                '5 December 2026 to 1 December 2026 sales koto?',
                'December 5, 2026 to December 1, 2026 sales',
            ] as $revMonthQ) {
                $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $revMonthQ]);
                $res->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
                $ans = (string) $res->json('answer');
                $this->assertStringContainsString('2026-12-01 থেকে 2026-12-05', $ans, "Failed named-month swap: {$revMonthQ}");
                $this->assertStringContainsString('2,200.00', $ans);
            }

            // Bug #2: Leading conversational filler ("hmm জামদানি স্টক কত?") still resolves product
            $hmmProdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => 'hmm জামদানি স্টক কত?',
            ]);
            $hmmProdRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('JAM-SILK-01', (string) $hmmProdRes->json('answer'));
            $this->assertStringNotContainsString('পাওয়া যায়নি', (string) $hmmProdRes->json('answer'));

            // Bug #3: "linen er dam barano ki thik hobe?" resolves deterministically without LLM
            $thikRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => 'linen er dam barano ki thik hobe?',
            ]);
            $thikRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('LIN-3PC-03', (string) $thikRes->json('answer'));
            $this->assertStringContainsString('মূল্য নির্ধারণ (Pricing) পরামর্শ', (string) $thikRes->json('answer'));
            $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', (string) $thikRes->json('answer'));

            // Bug #4: Partial BD phone number ("0181122") and 3-char repeat ("zzz") blocked deterministically (no LLM, "১০০" unaffected)
            foreach (['0181122', '০১৮১১২২', 'zzz'] as $blockedShort) {
                $res = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $blockedShort]);
                $res->assertOk()->assertJsonPath('mode', 'scope_guard');
                $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', (string) $res->json('answer'));
            }
            $hundredRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => '১০০']);
            $hundredRes->assertOk();
            $this->assertNotSame('scope_guard', $hundredRes->json('mode'));

            // Bug #5: Staff denied financial query must NEVER expose internal 'financial_analytics' tool name in tools_executed
            $staff = User::create([
                'name'         => 'Agent R26',
                'email'        => 'agent.r26@example.com',
                'password'     => bcrypt('secret123'),
                'workspace_id' => $this->workspace->id,
            ]);
            $staff->syncRoles([\App\Enums\RoleEnum::WORKSPACE_AGENT->value]);

            $staffRes = $this->actingAs($staff)->postJson(route('owner-ai.ask'), [
                'question' => 'কোন প্রোডাক্টে সবচেয়ে বেশি লাভ হচ্ছে, মার্জিন কত?',
            ]);
            $staffRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('অনুমতি সীমিত', (string) $staffRes->json('answer'));
            $this->assertNotContains('financial_analytics', (array) $staffRes->json('tools_executed'));

            // Audit Bug #1: Shorthand single-month range ("১ থেকে ৫ ডিসেম্বর", "5 to 1 December") & "<date> থেকে আজকের বিক্রি"
            foreach ([
                '১ থেকে ৫ ডিসেম্বর বিক্রি কত?' => '2026-12-01 থেকে 2026-12-05',
                '5 to 1 December 2026 sales koto?' => '2026-12-01 থেকে 2026-12-05',
                '১ ডিসেম্বর থেকে আজকের বিক্রি কত?' => '2026-12-01 থেকে 2026-12-06',
            ] as $rangeQ => $expectedLabel) {
                $rRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $rangeQ]);
                $rRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
                $this->assertStringContainsString($expectedLabel, (string) $rRes->json('answer'));
                $this->assertStringContainsString('2,200.00', (string) $rRes->json('answer'));
            }

            // Audit Bug #2: Invalid second date in range ("১ ডিসেম্বর থেকে ৩২ ডিসেম্বর", "2026-12-01 থেকে 2026-12-35", "৩২ থেকে ৫ ডিসেম্বর")
            foreach ([
                '১ ডিসেম্বর থেকে ৩২ ডিসেম্বর বিক্রি কত?',
                '2026-12-01 থেকে 2026-12-35 বিক্রি কত?',
                '৩২ থেকে ৫ ডিসেম্বর বিক্রি কত?',
            ] as $invRangeQ) {
                $invRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => $invRangeQ]);
                $invRes->assertOk()->assertJsonPath('mode', 'date_validation');
            }

            // Audit Bug #3: Partial phone with order words ("অর্ডার 0181122 এর অবস্থা কী?") caught before LLM
            $partialCtxRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
                'question' => 'অর্ডার 0181122 এর অবস্থা কী?',
            ]);
            $partialCtxRes->assertOk()->assertJsonPath('mode', 'scope_guard');
            $this->assertStringNotContainsString('LLM_SHOULD_NOT_RUN', (string) $partialCtxRes->json('answer'));

            // Audit Round 27: last_year, dynamic last N days, month-to-month range, and order pipeline this_year / last_N_days
            \App\Models\AnalyticsOrder::create([
                'workspace_id'   => $this->workspace->id,
                'customer_id'    => $cust->id,
                'salesperson_id' => $sp->id,
                'order_number'   => 'ORD-2025-LY',
                'total_amount'   => 1500.0,
                'net_amount'     => 1500.0,
                'status'         => 'completed',
                'order_date'     => '2025-06-15',
            ]);
            \App\Models\AnalyticsOrder::create([
                'workspace_id'   => $this->workspace->id,
                'customer_id'    => $cust->id,
                'salesperson_id' => $sp->id,
                'order_number'   => 'ORD-2026-NOV',
                'total_amount'   => 1000.0,
                'net_amount'     => 1000.0,
                'status'         => 'completed',
                'order_date'     => '2026-11-28',
            ]);

            $lyRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'গত বছরের বিক্রি কত?']);
            $lyRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('2025-01-01 থেকে 2025-12-31', (string) $lyRes->json('answer'));
            $this->assertStringContainsString('1,500.00', (string) $lyRes->json('answer'));

            $mmRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'নভেম্বর থেকে ডিসেম্বর বিক্রি কত?']);
            $mmRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('2026-11-01 থেকে 2026-12-31', (string) $mmRes->json('answer'));
            $this->assertStringContainsString('3,200.00', (string) $mmRes->json('answer'));

            $tenDaysRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'গত ১০ দিনের বিক্রি কত?']);
            $tenDaysRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('2026-11-27 থেকে 2026-12-06', (string) $tenDaysRes->json('answer'));
            $this->assertStringContainsString('3,200.00', (string) $tenDaysRes->json('answer'));

            $thisYearOrdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'এই বছরের অর্ডার কয়টা?']);
            $thisYearOrdRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('2026-01-01 থেকে 2026-12-06', (string) $thisYearOrdRes->json('answer'));
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 2 টি', (string) $thisYearOrdRes->json('answer'));

            $last7OrdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'how many orders in last 7 days?']);
            $last7OrdRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('2026-11-30 থেকে 2026-12-06', (string) $last7OrdRes->json('answer'));
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', (string) $last7OrdRes->json('answer'));

            // Bangla-digit dynamic order count ("গত ১০ দিনের অর্ডার কয়টা?") and "চলতি মাসের অর্ডার কয়টা?"
            $last10BnOrdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'গত ১০ দিনের অর্ডার কয়টা?']);
            $last10BnOrdRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('2026-11-27 থেকে 2026-12-06', (string) $last10BnOrdRes->json('answer'));
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 2 টি', (string) $last10BnOrdRes->json('answer'));

            $thisMonthOrdRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), ['question' => 'চলতি মাসের অর্ডার কয়টা?']);
            $thisMonthOrdRes->assertOk()->assertJsonPath('mode', 'grounded_analytics_tools');
            $this->assertStringContainsString('2026-12-01 থেকে 2026-12-06', (string) $thisMonthOrdRes->json('answer'));
            $this->assertStringContainsString('মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** 1 টি', (string) $thisMonthOrdRes->json('answer'));
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_virtual_cfo_widget_renders_apexcharts_visualization_hooks(): void
    {
        $this->actingAs($this->owner);

        $html = view('admin.partials.owner-ai-chat-widget')->render();

        $this->assertStringContainsString('cfo-chart-card', $html);
        $this->assertStringContainsString('cfo-chart-toggle-btn', $html);
        $this->assertStringContainsString('normalizeCfoBanglaDigits', $html);
        $this->assertStringContainsString('parseOwnerAiChartData', $html);
        $this->assertStringContainsString('isOwnerAiChartNeeded', $html);
        $this->assertStringContainsString('detectOwnerAiChartType', $html);
        $this->assertStringContainsString('initOwnerAiChart', $html);
        $this->assertStringContainsString('switchOwnerAiChartType', $html);
        $this->assertStringContainsString('userQuery: question', $html);
        $this->assertStringContainsString('data-cfo-suggestion', $html);
    }

    public function test_virtual_cfo_sends_email_strictly_from_workspace_users_table_with_confirmation(): void
    {
        \Illuminate\Support\Facades\Mail::fake();

        $wsEmployee = User::create([
            'name'         => 'Rahim Ahmed',
            'email'        => 'rahim.user@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
            'is_active'    => true,
        ]);

        $inactiveUser = User::create([
            'name'         => 'Inactive Staff',
            'email'        => 'inactive.user@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $this->workspace->id,
            'is_active'    => false,
        ]);

        $otherWs = Workspace::create(['name' => 'Other Store', 'slug' => 'other-store-email']);
        User::create([
            'name'         => 'OtherStore User',
            'email'        => 'other.user@example.com',
            'password'     => bcrypt('secret123'),
            'workspace_id' => $otherWs->id,
            'is_active'    => true,
        ]);

        // Even if AnalyticsSalesperson has a matching name, CFO must strictly resolve from users table
        \App\Models\AnalyticsSalesperson::create([
            'workspace_id'  => $this->workspace->id,
            'name'          => 'Salesperson Only',
            'employee_code' => 'SP-99',
            'email'         => 'salesonly@example.com',
            'is_active'     => true,
        ]);

        // 1. Cross-tenant user rejected
        $crossRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'OtherStore User-কে একটা মেইল পাঠাও',
        ]);
        $crossRes->assertOk()->assertJsonPath('mode', 'action_validation');
        \Illuminate\Support\Facades\Mail::assertNothingSent();

        // 2. Inactive user rejected
        $inactiveRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Inactive Staff-কে একটা মেইল পাঠাও',
        ]);
        $inactiveRes->assertOk()->assertJsonPath('mode', 'action_validation');
        \Illuminate\Support\Facades\Mail::assertNothingSent();

        // 3. AnalyticsSalesperson-only record is NOT used by CFO (strictly users table)
        $sellerOnlyRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Salesperson Only-কে একটা মেইল পাঠাও',
        ]);
        $sellerOnlyRes->assertOk()->assertJsonPath('mode', 'action_validation');
        \Illuminate\Support\Facades\Mail::assertNothingSent();

        // 4. Valid workspace user proposes confirmation with action buttons, sends only on confirmation
        $propRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Rahim Ahmed-কে একটা মেইল পাঠাও মিটিংয়ের জন্য',
        ]);
        $propRes->assertOk()
            ->assertJsonPath('mode', 'action_confirmation')
            ->assertJsonPath('action_pending', true)
            ->assertJsonPath('suggestions', ['হ্যাঁ, পাঠান', 'না, বাতিল করুন']);
        $this->assertStringContainsString('rahim.user@example.com', (string) $propRes->json('answer'));
        $this->assertStringContainsString('মেইলটি পাঠাবো?', (string) $propRes->json('answer'));
        \Illuminate\Support\Facades\Mail::assertNothingSent();

        // 5. Confirming with "হ্যাঁ, পাঠান" dispatches email to authoritative DB email
        $confirmRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'হ্যাঁ, পাঠান',
        ]);
        $confirmRes->assertOk()->assertJsonPath('mode', 'action_executed');
        $this->assertStringContainsString('rahim.user@example.com', (string) $confirmRes->json('answer'));

        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\SellerNotificationMail::class, function ($mail) use ($wsEmployee) {
            return $mail->hasTo($wsEmployee->email);
        });

        // 6. Propose again & reject with "না, বাতিল করুন" -> nothing sent
        \Illuminate\Support\Facades\Mail::fake();
        $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'Rahim Ahmed-কে একটা মেইল পাঠাও আবার চেক করার জন্য',
        ])->assertOk()->assertJsonPath('mode', 'action_confirmation');

        $cancelRes = $this->actingAs($this->owner)->postJson(route('owner-ai.ask'), [
            'question' => 'না, বাতিল করুন',
        ]);
        $cancelRes->assertOk()->assertJsonPath('mode', 'action_cancelled');
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }
}
