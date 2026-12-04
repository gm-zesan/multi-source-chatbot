<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\IngestionPurpose;
use App\Enums\RoleEnum;
use App\Models\AnalyticsCustomer;
use App\Models\AnalyticsOrder;
use App\Models\AnalyticsProduct;
use App\Models\AnalyticsSalesperson;
use App\Models\KnowledgeDocument;
use App\Models\StructuredRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Analytics\AnalyticsClient;
use App\Services\Knowledge\KnowledgeDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Round10BugFixesRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function createOwnerWorkspace(): array
    {
        Role::firstOrCreate(['name' => RoleEnum::ADMIN->value, 'guard_name' => 'web']);
        $ws = Workspace::create(['name' => 'Dhaka Boutique Test', 'slug' => 'dhaka-test']);
        $user = User::factory()->create([
            'workspace_id'      => $ws->id,
            'email_verified_at' => now(),
        ]);
        $user->assignRole(RoleEnum::ADMIN->value);

        return [$ws, $user];
    }

    public function test_virtual_cfo_compound_profit_and_stock_out_dead_stock_query_returns_real_metrics(): void
    {
        [$ws, $user] = $this->createOwnerWorkspace();

        $soldProduct = AnalyticsProduct::create([
            'workspace_id'   => $ws->id,
            'name'           => 'Silk Jamdani',
            'sku'            => 'JAM-01',
            'unit_price'     => 4500,
            'cost_price'     => 2800,
            'stock_quantity' => 0,
            'is_active'      => true,
        ]);

        AnalyticsProduct::create([
            'workspace_id'   => $ws->id,
            'name'           => 'Linen 3-Piece',
            'sku'            => 'LIN-03',
            'unit_price'     => 2200,
            'cost_price'     => 1350,
            'stock_quantity' => 10,
            'is_active'      => true,
        ]);

        $customer = AnalyticsCustomer::create([
            'workspace_id' => $ws->id,
            'name'         => 'Test Buyer',
            'phone'        => '01711000001',
        ]);

        $salesperson = AnalyticsSalesperson::create([
            'workspace_id'  => $ws->id,
            'name'          => 'Sales Rep',
            'employee_code' => 'EMP-T1',
            'target_amount' => 50000,
            'is_active'     => true,
        ]);

        $completedOrder = AnalyticsOrder::create([
            'workspace_id'   => $ws->id,
            'customer_id'    => $customer->id,
            'salesperson_id' => $salesperson->id,
            'order_number'   => 'ORD-COMP-1',
            'order_date'     => now()->subDays(2)->toDateString(),
            'total_amount'   => 4500,
            'discount'       => 0,
            'net_amount'     => 4500,
            'status'         => 'completed',
        ]);

        DB::table('analytics_order_items')->insert([
            'order_id'   => $completedOrder->id,
            'product_id' => $soldProduct->id,
            'quantity'   => 1,
            'unit_price' => 4500,
            'subtotal'   => 4500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AnalyticsOrder::create([
            'workspace_id'   => $ws->id,
            'customer_id'    => $customer->id,
            'salesperson_id' => $salesperson->id,
            'order_number'   => 'ORD-PEND-1',
            'order_date'     => now()->toDateString(),
            'total_amount'   => 2200,
            'discount'       => 0,
            'net_amount'     => 2200,
            'status'         => 'pending',
        ]);

        $response = $this->actingAs($user)->postJson(route('owner-ai.ask'), [
            'question' => 'গত ৭ দিনের নিট লাভ ও মার্জিন কত? কোন পণ্য স্টক-আউট ও ডেড স্টক?',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('mode', 'grounded_analytics_tools')
            ->assertJsonPath('tools_executed', ['financial_analytics', 'inventory_analytics']);

        $answer = $response->json('answer');
        $this->assertStringContainsString('4,500.00', $answer);
        $this->assertStringContainsString('1,700.00', $answer);
        $this->assertStringContainsString('Silk Jamdani', $answer);
        $this->assertStringContainsString('Linen 3-Piece', $answer);
        $this->assertStringNotContainsString('))', $answer);
        $this->assertStringNotContainsString('উপাত্ত সংগ্রহ করা হচ্ছে', $answer);
    }

    public function test_soft_deleting_knowledge_document_cleans_up_structured_records(): void
    {
        [$ws] = $this->createOwnerWorkspace();

        $doc = KnowledgeDocument::create([
            'id'                => '11111111-1111-4111-8111-111111111111',
            'workspace_id'      => $ws->id,
            'title'             => 'stale-test-csv',
            'original_filename' => 'stale-test-csv.csv',
            'file_path'         => 'documents/test/stale-test-csv.csv',
            'mime_type'         => 'text/csv',
            'file_size'         => 128,
            'content_hash'      => hash('sha256', 'stale-test-csv'),
            'source_id'         => '11111111-1111-4111-8111-111111111111',
            'purpose'           => IngestionPurpose::DATA_ANALYTICS->value,
            'is_active'         => true,
        ]);

        StructuredRecord::create([
            'workspace_id'          => $ws->id,
            'document_id'           => $doc->id,
            'sheet_name'            => 'Default',
            'row_index'             => 1,
            'canonical_entity_name' => 'Ghost Test Product',
            'canonical_quantity'    => 5,
            'canonical_amount'      => 100,
        ]);

        $analyticsClient = Mockery::mock(AnalyticsClient::class);
        $analyticsClient->shouldReceive('deleteSource')->once()->andReturn(['success' => true]);
        $this->app->instance(AnalyticsClient::class, $analyticsClient);

        app(KnowledgeDocumentService::class)->delete($doc);

        $this->assertSame(0, StructuredRecord::where('document_id', $doc->id)->count());
    }

    public function test_channels_ui_disables_roadmap_connect_buttons_and_telegram_webhook_rejects_unsigned_post(): void
    {
        [, $user] = $this->createOwnerWorkspace();

        $response = $this->actingAs($user)->get(route('channels.index'));
        $response->assertOk();
        $response->assertSee('Coming Soon (In Progress)');
        $response->assertSee('Coming Soon (Planned)');
        $response->assertDontSee('Connect WhatsApp');
        $response->assertDontSee('Connect Telegram');
        $response->assertDontSee('Connect TikTok');

        $tgWebhook = $this->postJson('/webhook/telegram', ['update_id' => 1]);
        $tgWebhook->assertStatus(403);
    }

    public function test_public_copy_consistency_for_sla_inbox_cookies_and_resources_guides(): void
    {
        $pricing = $this->withSession(['locale' => 'en'])->get(route('pricing'));
        $pricing->assertOk();
        $pricing->assertDontSee('99.9% Uptime SLA');
        $pricing->assertSee('best-effort service basis');

        $bi = $this->withSession(['locale' => 'en'])->get(route('business-intelligence'));
        $bi->assertOk();
        $bi->assertDontSee('99.98% Live');
        $bi->assertSee('Live Operational Telemetry');

        $inbox = $this->withSession(['locale' => 'en'])->get(route('unified-inbox'));
        $inbox->assertOk();
        $inbox->assertDontSee('merchant bKash payment instructions');
        $inbox->assertDontSee('pay directly online at checkout');
        $inbox->assertSee('Cash on Delivery');

        $cookies = $this->withSession(['locale' => 'en'])->get(route('cookies'));
        $cookies->assertOk();
        $cookies->assertSee('agy_widget_visitor_id_ts');
        $cookies->assertSee('24 Hours');
        $cookies->assertSee('120 Minutes');

        $bnCookies = $this->withSession(['locale' => 'bn'])->get(route('cookies'));
        $bnCookies->assertOk();
        $bnCookies->assertSee('কুকি পলিসি — Entrepreneurs Automation');
        $bnCookies->assertSee('প্রকাশনা ও <br>কুকি পলিসি', false);
        $bnCookies->assertSee('কুকি / কী নাম');
        $bnCookies->assertSee('ব্যবহারের উদ্দেশ্য');
        $bnCookies->assertSee('১২০ মিনিট');
        $bnCookies->assertSee('২৪ ঘণ্টা');

        $bnPlatform = $this->withSession(['locale' => 'bn'])->get(route('platform'));
        $bnPlatform->assertOk();
        $bnPlatform->assertDontSee('সরাসরি হিউম্যান টেকওভার');

        $bnAbout = $this->withSession(['locale' => 'bn'])->get(route('about'));
        $bnAbout->assertOk();
        $bnAbout->assertDontSee('সরাসরি হিউম্যান টেকওভার');

        $chatJs = file_get_contents(public_path('widget/chat.js'));
        $this->assertIsString($chatJs);
        $this->assertStringContainsString('agy_widget_visitor_id_ts', $chatJs);
        $this->assertStringContainsString('24 * 60 * 60 * 1000', $chatJs);

        $resources = $this->withSession(['locale' => 'en'])->get(route('resources'));
        $resources->assertOk();
        $resources->assertSee(route('resources.show', 'spreadsheet-ingestion-guide'));
        $resources->assertSee(route('resources.show', 'storefront-web-widget-embed'));
        $resources->assertSee(route('resources.show', 'rbac-security-multi-tenancy'));
        $resources->assertDontSee('/widget/bundle.js');

        $guide = $this->withSession(['locale' => 'en'])->get(route('resources.show', 'storefront-web-widget-embed'));
        $guide->assertOk();
        $guide->assertSee('agy_widget_visitor_id');

        $this->get('/resources/unknown-guide-slug')->assertStatus(404);

        $sitemap = $this->get(route('sitemap'));
        $sitemap->assertOk();
        $sitemap->assertSee('/resources/spreadsheet-ingestion-guide');
    }

    public function test_email_verify_route_alias_redirects_to_verification_notice(): void
    {
        $unverified = User::factory()->unverified()->create();

        $response = $this->actingAs($unverified)->get('/email/verify');
        $response->assertRedirect('/verify-email');
    }

    public function test_soft_deleted_knowledge_document_preview_resolves_without_404(): void
    {
        [$ws, $user] = $this->createOwnerWorkspace();
        $perm = \Spatie\Permission\Models\Permission::firstOrCreate(
            [
                'name'       => \App\Enums\Permissions\KnowledgeDocumentPermission::VIEW->value,
                'guard_name' => 'web',
            ],
            [
                'display_name' => 'View Documents',
                'module'       => 'knowledge_document',
            ]
        );
        $user->givePermissionTo($perm);

        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put(
            'documents/test/trashed-preview.txt',
            "Product: Jamdani\nPrice: 2500"
        );

        $doc = KnowledgeDocument::create([
            'id'                => '22222222-2222-4222-8222-222222222222',
            'workspace_id'      => $ws->id,
            'title'             => 'trashed-preview',
            'original_filename' => 'trashed-preview.txt',
            'file_path'         => 'documents/test/trashed-preview.txt',
            'mime_type'         => 'text/plain',
            'file_size'         => 29,
            'content_hash'      => hash('sha256', 'trashed-preview'),
            'source_id'         => '22222222-2222-4222-8222-222222222222',
            'lifecycle_status'  => \App\Enums\DocumentLifecycleStatus::ACTIVE,
            'is_active'         => true,
        ]);
        $doc->delete();

        $response = $this->actingAs($user)->getJson(route('documents.preview', ['document' => $doc->id]));
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('type', 'text');
    }

    public function test_business_source_of_truth_checks_faq_is_active_column_without_sql_error(): void
    {
        [$ws] = $this->createOwnerWorkspace();

        \App\Models\FAQ::create([
            'workspace_id' => $ws->id,
            'question'     => 'apnader package er dam koto?',
            'answer'       => 'Amader Metered Billing package 0.40 BDT per reply.',
            'is_active'    => true,
        ]);

        $service = app(\App\Services\Business\BusinessSourceOfTruthService::class);
        $context = $service->buildBusinessContext('apnader package er dam koto?', null, $ws->id);

        // Should NOT mark as UNAVAILABLE because an active FAQ matches, and should NOT throw on missing is_published column
        $this->assertTrue($context === null || !str_contains($context, 'UNAVAILABLE / NOT FOUND'));
    }

    public function test_webhook_returns_200_event_ignored_for_disconnected_or_unmapped_facebook_page(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Config::set('services.facebook.client_secret', 'test_meta_secret_123');
        \App\Models\Channel::firstOrCreate(['slug' => 'facebook'], ['name' => 'Facebook Messenger', 'is_active' => true]);

        $payload = [
            'object' => 'page',
            'entry'  => [[
                'id'        => '999999999999999',
                'messaging' => [[
                    'sender'    => ['id' => 'user_psid_1'],
                    'recipient' => ['id' => '999999999999999'],
                    'message'   => ['mid' => 'mid.test.unmapped.1', 'text' => 'Hello?'],
                ]],
            ]],
        ];

        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256=' . hash_hmac('sha256', $rawBody, 'test_meta_secret_123');

        $response = $this->call('POST', '/webhook/facebook', [], [], [], [
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
            'CONTENT_TYPE'             => 'application/json',
        ], $rawBody);

        $response->assertOk();
        $this->assertSame('EVENT_IGNORED', $response->getContent());
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    public function test_conversations_index_search_filters_matching_threads(): void
    {
        [$ws, $user] = $this->createOwnerWorkspace();
        $perm = \Spatie\Permission\Models\Permission::firstOrCreate(
            [
                'name'       => \App\Enums\Permissions\ConversationPermission::VIEW->value,
                'guard_name' => 'web',
            ],
            [
                'display_name' => 'View Conversations',
                'module'       => 'conversation',
            ]
        );
        $user->givePermissionTo($perm);

        $channel = \App\Models\Channel::firstOrCreate(['slug' => 'facebook'], ['name' => 'Facebook Messenger', 'is_active' => true]);
        $account = \App\Models\ChannelAccount::create([
            'workspace_id' => $ws->id,
            'channel_id'   => $channel->id,
            'name'         => 'FB Page',
            'external_id'  => 'fb_search_1',
            'access_token' => 'dummy_tok',
            'is_active'    => true,
        ]);

        \App\Models\Conversation::create([
            'channel_account_id' => $account->id,
            'external_user_id'   => 'u_alpha',
            'customer_name'      => 'Rahim Uddin',
            'last_message'       => 'Sharee price koto?',
            'last_message_at'    => now(),
            'last_direction'     => 'inbound',
        ]);
        \App\Models\Conversation::create([
            'channel_account_id' => $account->id,
            'external_user_id'   => 'u_beta',
            'customer_name'      => 'Karim Mia',
            'last_message'       => 'Delivery update please',
            'last_message_at'    => now()->subMinute(),
            'last_direction'     => 'inbound',
        ]);

        $res = $this->actingAs($user)->get('/dashboard/conversations?search=Rahim');
        $res->assertOk();
        $res->assertSee('Rahim Uddin');
        $res->assertDontSee('Karim Mia');

        $updatePerm = \Spatie\Permission\Models\Permission::firstOrCreate(
            [
                'name'       => \App\Enums\Permissions\ConversationPermission::UPDATE->value,
                'guard_name' => 'web',
            ],
            [
                'display_name' => 'Update Conversations',
                'module'       => 'conversation',
            ]
        );
        $user->givePermissionTo($updatePerm);

        // show() preserves ?search= sidebar filter and ?partial=1 returns lightweight list HTML with active highlight
        $rahimConv = \App\Models\Conversation::where('customer_name', 'Rahim Uddin')->firstOrFail();
        $showRes = $this->actingAs($user)->get('/dashboard/conversations/' . $rahimConv->id . '?search=Rahim');
        $showRes->assertOk()->assertSee('Rahim Uddin')->assertDontSee('Karim Mia');

        $partialRes = $this->actingAs($user)->get('/dashboard/conversations/' . $rahimConv->id . '?search=Rahim&partial=1');
        $partialRes->assertOk()
            ->assertSee('Rahim Uddin')
            ->assertDontSee('<!DOCTYPE html>', false);

        // Pagination links generated during ?partial=1 must never carry partial=1
        for ($i = 1; $i <= 21; $i++) {
            \App\Models\Conversation::create([
                'channel_account_id' => $account->id,
                'external_user_id'   => 'u_page_' . $i,
                'customer_name'      => 'PageUser ' . $i,
                'last_message'       => 'Test pagination',
                'last_message_at'    => now()->subMinutes($i),
                'last_direction'     => 'inbound',
            ]);
        }
        $paginatedPartial = $this->actingAs($user)->get('/dashboard/conversations?search=PageUser&partial=1');
        $paginatedPartial->assertOk()
            ->assertSee('page=2', false)
            ->assertDontSee('partial=1', false);

        // Direct browser top-level navigation to ?partial=1 (Sec-Fetch-Dest: document) still renders the full layout
        $browserDirect = $this->actingAs($user)
            ->withHeaders(['Sec-Fetch-Dest' => 'document'])
            ->get('/dashboard/conversations?search=PageUser&partial=1&page=2');
        $browserDirect->assertOk()
            ->assertSee('<!DOCTYPE html>', false)
            ->assertSee('PageUser', false);

        // Re-analyze on a Banglish thread preserves Bengali executive summary
        \App\Models\Message::create([
            'conversation_id' => $rahimConv->id,
            'direction'       => 'inbound',
            'type'            => 'text',
            'body'            => 'apnader package er dam koto?',
            'status'          => 'sent',
        ]);

        $reanalyzeRes = $this->actingAs($user)->postJson(route('conversations.regenerate-intelligence', $rahimConv));
        $reanalyzeRes->assertOk()->assertJsonPath('success', true);
        $this->assertMatchesRegularExpression('/[\x{0980}-\x{09FF}]/u', (string) $reanalyzeRes->json('summary'));
        $this->assertContains('price_inquiry', (array) $reanalyzeRes->json('tags'));

        // Wildcard search characters (%) must be escaped and not match all rows
        $wildcardRes = $this->actingAs($user)->get('/dashboard/conversations?search=' . urlencode('%'));
        $wildcardRes->assertOk()->assertSee('No conversations found.');

        // Pausing AI shows persistent banner on thread reload AND matches ?tag=needs_human filter
        $this->actingAs($user)->postJson(route('conversations.toggle-ai', $rahimConv))->assertOk()->assertJsonPath('is_ai_paused', true);
        $pausedShow = $this->actingAs($user)->get(route('conversations.show', $rahimConv));
        $pausedShow->assertOk()->assertSee('id="ai-paused-banner" class=" px-3', false);

        $needsHumanRes = $this->actingAs($user)->get('/dashboard/conversations?tag=needs_human');
        $needsHumanRes->assertOk()->assertSee('Rahim Uddin');

        // Even superadmin cannot assign a conversation to a regular user from another workspace
        Role::firstOrCreate(['name' => RoleEnum::SUPERADMIN->value, 'guard_name' => 'web']);
        $superadmin = User::factory()->create(['workspace_id' => $ws->id]);
        $superadmin->assignRole(RoleEnum::SUPERADMIN->value);
        $otherWs = Workspace::create(['name' => 'Other Store', 'slug' => 'other-store']);
        $otherUser = User::factory()->create(['workspace_id' => $otherWs->id]);

        $assignRes = $this->actingAs($superadmin)->post(route('conversations.assign', $rahimConv), [
            'assigned_to_user_id' => $otherUser->id,
        ]);
        $assignRes->assertStatus(403);
    }

    public function test_paused_widget_conversation_does_not_deduct_wallet_or_increment_quota(): void
    {
        [$ws] = $this->createOwnerWorkspace();
        $channel = \App\Models\Channel::firstOrCreate(['slug' => 'website'], ['name' => 'Website Widget', 'is_active' => true]);
        $account = \App\Models\ChannelAccount::create([
            'workspace_id' => $ws->id,
            'channel_id'   => $channel->id,
            'name'         => 'Web Widget',
            'external_id'  => 'widget_pause_test_1',
            'access_token' => 'dummy_tok',
            'is_active'    => true,
        ]);

        $wallet = app(\App\Services\Billing\WorkspaceWalletService::class)->getOrCreateWallet($ws);
        $initialBalance = (float) $wallet->balance;

        $conv = \App\Models\Conversation::create([
            'channel_account_id' => $account->id,
            'external_user_id'   => 'vis_paused_1',
            'customer_name'      => 'Paused Visitor',
            'last_message'       => 'hi',
            'last_message_at'    => now(),
            'last_direction'     => 'inbound',
        ]);
        $conv->pauseAi();

        $res = $this->postJson('/api/widget/chat', [
            'channel_account_id' => $account->id,
            'visitor_id'         => 'vis_paused_1',
            'text'               => 'Hello while paused?',
        ]);

        $res->assertOk()->assertJsonPath('ai_paused', true);
        $this->assertSame($initialBalance, (float) $wallet->fresh()->balance);
        $this->assertSame(0, (int) \App\Models\WorkspaceUsageQuota::currentForWorkspace($ws->id)->conversation_count);
    }
}
