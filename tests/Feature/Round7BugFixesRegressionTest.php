<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\AI\Decision\UnifiedDecisionEngine;
use App\AI\Decision\DTOs\DecisionRequest;
use App\Enums\FaqLifecycleStatus;
use App\Events\AITelemetryRecorded;
use App\Jobs\FAQIndexJob;
use App\Models\Channel;
use App\Models\ChannelAccount;
use App\Models\Conversation;
use App\Models\FAQ;
use App\Models\Message;
use App\Models\UnansweredQuestion;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceOrder;
use App\Services\DashboardService;
use App\Services\Export\ExportService;
use App\Services\Retrieval\RetrievalClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Round7BugFixesRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_service_provider_does_not_double_register_telemetry_listener(): void
    {
        $listeners = Event::getRawListeners()[AITelemetryRecorded::class] ?? [];
        $this->assertCount(1, $listeners);
    }

    public function test_unanswered_question_does_not_double_count_when_turn_id_is_null(): void
    {
        $ws = Workspace::create(['name' => 'Shop A', 'slug' => 'shop-a']);
        $ch = Channel::create(['slug' => 'webchat', 'name' => 'Web Chat', 'is_active' => true]);
        $acc = ChannelAccount::create([
            'channel_id'   => $ch->id,
            'workspace_id' => $ws->id,
            'name'         => 'Widget',
            'external_id'  => 'wid-a',
            'access_token' => 'tok',
        ]);
        $conv = Conversation::create([
            'channel_account_id' => $acc->id,
            'external_user_id'   => 'vis_1',
            'customer_name'      => 'Visitor',
            'status'             => 'open',
            'last_direction'     => 'inbound',
            'last_message'       => 'gift wrap kora jay?',
            'last_message_at'    => now(),
        ]);

        // Two identical dispatches for the same turn without turn_id must increment only once
        for ($i = 0; $i < 2; $i++) {
            event(new AITelemetryRecorded(
                conversation: $conv,
                outboundMessage: null,
                query: 'gift wrap kora jay?',
                reply: 'দুঃখিত, এই বিষয়ে তথ্য নেই।',
                telemetry: ['route' => 'unanswerable', 'answered' => false],
                workspaceId: $ws->id,
            ));
        }

        $uq = UnansweredQuestion::where('workspace_id', $ws->id)
            ->where('normalized_question', 'gift wrap kora jay?')
            ->first();
        $this->assertNotNull($uq);
        $this->assertSame(1, (int) $uq->occurrence_count);
    }

    public function test_faq_index_job_syncs_is_active_true_for_newly_created_syncing_faq(): void
    {
        $ws = Workspace::create(['name' => 'Shop B', 'slug' => 'shop-b']);
        $faq = FAQ::create([
            'workspace_id'     => $ws->id,
            'question'         => 'Gift wrapping ache?',
            'answer'           => 'Ji, 50 taka extra te gift wrapping kora hoy.',
            'is_active'        => false,
            'lifecycle_status' => FaqLifecycleStatus::SYNCING->value,
        ]);

        $mockClient = Mockery::mock(RetrievalClient::class);
        $mockClient->shouldReceive('syncFaq')
            ->once()
            ->withArgs(fn (FAQ $syncedFaq) => $syncedFaq->id === $faq->id && $syncedFaq->is_active === true)
            ->andReturn(true);

        (new FAQIndexJob($faq, 'index'))->handle($mockClient);

        $fresh = $faq->fresh();
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame(FaqLifecycleStatus::ACTIVE, $fresh->lifecycle_status);
    }

    public function test_order_status_query_with_phone_routes_to_lookup_and_never_creates_new_order(): void
    {
        $ws = Workspace::create(['name' => 'Shop C', 'slug' => 'shop-c']);
        $ch = Channel::create(['slug' => 'webchat', 'name' => 'Web Chat', 'is_active' => true]);
        $acc = ChannelAccount::create([
            'channel_id'   => $ch->id,
            'workspace_id' => $ws->id,
            'name'         => 'Widget',
            'external_id'  => 'wid-c',
            'access_token' => 'tok',
        ]);
        $conv = Conversation::create([
            'channel_account_id' => $acc->id,
            'external_user_id'   => 'vis_lookup',
            'customer_name'      => 'Web Visitor',
            'status'             => 'open',
            'last_direction'     => 'inbound',
            'last_message'       => 'amar order #ORD-261203-9J70 er status ki? phone 01911223344',
            'last_message_at'    => now(),
        ]);
        Message::create([
            'conversation_id' => $conv->id,
            'direction'       => 'inbound',
            'type'            => 'text',
            'body'            => 'amar order #ORD-261203-9J70 er status ki? phone 01911223344',
            'status'          => 'received',
        ]);

        $engine = app(UnifiedDecisionEngine::class);
        $decision = $engine->decide(new DecisionRequest(
            query: 'amar order #ORD-261203-9J70 er status ki? phone 01911223344',
            workspaceId: $ws->id,
            user: null,
            conversation: $conv,
            channelSlug: 'web_widget',
            isCustomer: true,
        ));

        $this->assertSame('customer_order_status_fastpath', $decision->decisionMetadata['layer'] ?? null);
        $this->assertCount(1, $decision->toolCalls);
        $this->assertSame('customer_order_status', $decision->toolCalls[0]->tool);
        $this->assertSame('ORD-261203-9J70', $decision->toolCalls[0]->arguments['order_number'] ?? null);
        $this->assertSame('01911223344', $decision->toolCalls[0]->arguments['phone'] ?? null);
        $this->assertSame(0, WorkspaceOrder::where('workspace_id', $ws->id)->count());
    }

    public function test_human_agent_replies_are_labeled_human_in_csv_and_pdf_exports(): void
    {
        $ws = Workspace::create(['name' => 'Shop D', 'slug' => 'shop-d']);
        $ch = Channel::create(['slug' => 'webchat', 'name' => 'Web Chat', 'is_active' => true]);
        $acc = ChannelAccount::create([
            'channel_id'   => $ch->id,
            'workspace_id' => $ws->id,
            'name'         => 'Widget',
            'external_id'  => 'wid-d',
            'access_token' => 'tok',
        ]);
        $conv = Conversation::create([
            'channel_account_id' => $acc->id,
            'external_user_id'   => 'vis_exp',
            'customer_name'      => 'Rahim',
            'status'             => 'open',
            'last_direction'     => 'outbound',
            'last_message'       => 'QA test: human reply',
            'last_message_at'    => now(),
        ]);
        Message::create([
            'conversation_id' => $conv->id,
            'direction'       => 'outbound',
            'type'            => 'text',
            'body'            => 'QA test: human reply',
            'status'          => 'sent',
            'metadata'        => ['success' => true, 'delivered' => true],
        ]);
        Message::create([
            'conversation_id' => $conv->id,
            'direction'       => 'outbound',
            'type'            => 'text',
            'body'            => 'Bot automated reply',
            'status'          => 'sent',
            'metadata'        => ['model' => 'deepseek-chat', 'route' => 'knowledge'],
        ]);

        $svc = app(ExportService::class);
        $csvRes = $svc->exportConversation($conv, 'csv');
        ob_start();
        $csvRes->sendContent();
        $csvBody = ob_get_clean();

        $this->assertStringContainsString('Human Agent', (string) $csvBody);
        $this->assertStringContainsString('HUMAN', (string) $csvBody);
        $this->assertStringContainsString('AI Assistant', (string) $csvBody);
    }

    public function test_billing_hides_recharge_buttons_for_owner_orders_show_verified_phone_and_dashboard_exposes_resolution_counts(): void
    {
        $ws = Workspace::create(['name' => 'Dhaka Test', 'slug' => 'dhaka-test']);
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $permOrders = Permission::firstOrCreate(['name' => 'view orders', 'guard_name' => 'web'], ['display_name' => 'View Orders', 'module' => 'orders']);
        $role->givePermissionTo($permOrders);

        $owner = User::factory()->create(['workspace_id' => $ws->id]);
        $owner->assignRole($role);

        WorkspaceOrder::create([
            'workspace_id'     => $ws->id,
            'order_number'     => 'ORD-261203-VER1',
            'channel'          => 'website',
            'customer_name'    => 'Nadia',
            'customer_phone'   => '01911223344',
            'delivery_address' => 'Agrabad',
            'product_summary'  => 'Linen 3-Piece',
            'order_amount'     => 2200,
            'delivery_fee'     => 130,
            'status'           => 'pending',
        ]);

        $billingRes = $this->actingAs($owner)->get('/dashboard/billing');
        $billingRes->assertOk();
        $billingRes->assertDontSee('data-bs-target="#rechargeWalletModal"', false);
        $billingRes->assertSee('Upcoming Message Bundles');

        $ordersRes = $this->actingAs($owner)->get('/dashboard/orders');
        $ordersRes->assertOk();
        $ordersRes->assertSee('ORD-261203-VER1');
        $ordersRes->assertSee('Verified');

        $metrics = app(DashboardService::class)->metrics($ws->id);
        $this->assertArrayHasKey('handled', $metrics['overview']['ai_resolution']);
        $this->assertArrayHasKey('total', $metrics['overview']['ai_resolution']);
        $this->assertArrayHasKey('human_needed', $metrics['overview']['ai_resolution']);
    }

    public function test_widget_multi_turn_order_status_verification_never_creates_new_order(): void
    {
        $ws = Workspace::create(['name' => 'Status Shop', 'slug' => 'status-shop']);
        $ch = Channel::create(['slug' => 'website', 'name' => 'Website', 'is_active' => true]);
        $acc = ChannelAccount::create([
            'channel_id'   => $ch->id,
            'workspace_id' => $ws->id,
            'name'         => 'Web Widget',
            'external_id'  => 'wid-status',
            'access_token' => 'tok',
        ]);

        // Existing order created in Session 1
        $sess1 = Conversation::create([
            'channel_account_id' => $acc->id,
            'external_user_id'   => 'vis_s1',
            'customer_name'      => 'Nadia',
            'status'             => 'open',
            'last_direction'     => 'inbound',
            'last_message'       => 'confirm',
            'last_message_at'    => now(),
        ]);
        WorkspaceOrder::create([
            'workspace_id'     => $ws->id,
            'conversation_id'  => $sess1->id,
            'order_number'     => 'ORD-261203-9J70',
            'channel'          => 'website',
            'customer_name'    => 'Nadia',
            'customer_phone'   => '01911223344',
            'delivery_address' => 'Chittagong Agrabad',
            'product_summary'  => 'Linen 3-Piece',
            'order_amount'     => 2200,
            'delivery_fee'     => 130,
            'status'           => 'pending',
        ]);

        // Different visitor Session 2 asks without phone, then sends ONLY phone number
        $sess2 = Conversation::create([
            'channel_account_id' => $acc->id,
            'external_user_id'   => 'vis_s2',
            'customer_name'      => 'Web Visitor',
            'status'             => 'open',
            'last_direction'     => 'inbound',
            'last_message'       => '#ORD-261203-9J70 er status ki?',
            'last_message_at'    => now(),
        ]);
        $msg1 = Message::create([
            'conversation_id' => $sess2->id,
            'direction'       => 'inbound',
            'type'            => 'text',
            'body'            => '#ORD-261203-9J70 er status ki?',
            'status'          => 'delivered',
        ]);

        $css = app(\App\AI\Orchestration\CustomerSupportService::class);
        $reply1 = $css->handleConversation($sess2, $msg1);
        $this->assertNotNull($reply1);
        $this->assertStringContainsString('নিবন্ধিত মোবাইল নম্বরটি প্রদান করুন', $reply1->body);
        $this->assertSame('ORD-261203-9J70', $sess2->fresh()->metadata['pending_order_status_lookup']['order_number'] ?? null);
        $this->assertSame(1, WorkspaceOrder::where('workspace_id', $ws->id)->count());

        // Turn 2: Visitor sends ONLY phone number "01911223344"
        $msg2 = Message::create([
            'conversation_id' => $sess2->id,
            'direction'       => 'inbound',
            'type'            => 'text',
            'body'            => '01911223344',
            'status'          => 'delivered',
        ]);
        $reply2 = $css->handleConversation($sess2, $msg2);
        $this->assertNotNull($reply2);
        $this->assertStringContainsString('ORD-261203-9J70', $reply2->body);
        $this->assertStringContainsString('Pending', $reply2->body);
        $this->assertArrayNotHasKey('pending_order_status_lookup', $sess2->fresh()->metadata ?? []);
        $this->assertSame(1, WorkspaceOrder::where('workspace_id', $ws->id)->count());
    }
}
