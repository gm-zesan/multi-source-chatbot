<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\AITelemetryRecorded;
use App\Models\Channel;
use App\Models\ChannelAccount;
use App\Models\Conversation;
use App\Models\UnansweredQuestion;
use App\Models\Workspace;
use App\Services\Spreadsheet\SpreadsheetInspectorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Round6BugFixesRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_widget_endpoints_return_cors_headers_on_options_and_get(): void
    {
        $optionsChat = $this->call('OPTIONS', '/widget/chat', [], [], [], [
            'HTTP_ORIGIN' => 'https://shop.example.test',
        ]);
        $optionsChat->assertStatus(204);
        $optionsChat->assertHeader('Access-Control-Allow-Origin', '*');

        $optionsMsgs = $this->call('OPTIONS', '/widget/messages', [], [], [], [
            'HTTP_ORIGIN' => 'https://shop.example.test',
        ]);
        $optionsMsgs->assertStatus(204);
        $optionsMsgs->assertHeader('Access-Control-Allow-Origin', '*');

        $getMsgs = $this->get('/widget/messages?visitor_id=nonexistent', [
            'Origin' => 'https://shop.example.test',
        ]);
        $getMsgs->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_whatsapp_webhook_rejects_unsigned_post_and_unsupported_channel_returns_404(): void
    {
        config(['services.whatsapp.client_secret' => 'test_whatsapp_secret_123']);

        $unsigned = $this->postJson('/webhook/whatsapp', [
            'entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => '999']]]]]],
        ]);
        $unsigned->assertStatus(403);
        $this->assertSame('Invalid Signature', $unsigned->getContent());

        $tiktok = $this->postJson('/webhook/tiktok', ['test' => true]);
        $tiktok->assertStatus(404);
    }

    public function test_telemetry_listener_deduplicates_turn_id_and_skips_answered_out_of_stock_price_replies(): void
    {
        $ws = Workspace::create(['name' => 'Telemetry Shop', 'slug' => 'telemetry-shop']);
        $channel = Channel::create(['slug' => 'website', 'name' => 'Website', 'is_active' => true]);
        $acc = ChannelAccount::create([
            'channel_id'   => $channel->id,
            'workspace_id' => $ws->id,
            'name'         => 'Web',
            'external_id'  => 'widget_test_1',
            'access_token' => 'tok',
            'is_active'    => true,
        ]);
        $conv = Conversation::create([
            'channel_account_id' => $acc->id,
            'external_user_id'   => 'visitor_1',
            'customer_name'      => 'Visitor',
            'status'             => 'open',
            'last_direction'     => 'inbound',
            'last_message'       => 'iPhone 15 case ase?',
            'last_message_at'    => now(),
        ]);

        // 1. Duplicate AITelemetryRecorded event with same turn_id must count ONCE, not twice
        $turnId = 'turn-dedup-1';
        for ($i = 0; $i < 2; $i++) {
            event(new AITelemetryRecorded(
                conversation: $conv,
                outboundMessage: null,
                query: 'iPhone 15 case ase?',
                reply: 'দুঃখিত, এই পণ্যটির তথ্য আমাদের কাছে নেই।',
                telemetry: [
                    'turn_id'    => $turnId,
                    'route'      => 'unanswerable',
                    'answered'   => false,
                    'confidence' => 0.1,
                ],
                workspaceId: $ws->id,
            ));
        }

        $uq = UnansweredQuestion::where('workspace_id', $ws->id)->where('normalized_question', 'iphone 15 case ase?')->first();
        $this->assertNotNull($uq);
        $this->assertSame(1, (int) $uq->occurrence_count);

        // 2. Accurate out-of-stock reply quoting price must NOT be logged as unanswered
        event(new AITelemetryRecorded(
            conversation: $conv,
            outboundMessage: null,
            query: 'silk jamdani ache?',
            reply: 'সিল্ক জামদানি শাড়ির দাম ৳৪,৫০০, তবে এটি বর্তমানে স্টকে নেই।',
            telemetry: [
                'turn_id'    => 'turn-oos-ok-1',
                'route'      => 'knowledge',
                'answered'   => true,
                'confidence' => 0.1,
            ],
            workspaceId: $ws->id,
        ));

        $this->assertDatabaseMissing('unanswered_questions', [
            'workspace_id'        => $ws->id,
            'normalized_question' => 'silk jamdani ache?',
        ]);
    }

    public function test_spreadsheet_inspector_recognizes_bangla_price_rate_and_stock_headers(): void
    {
        $csv = "পণ্য,মূল্য,দর,পরিমাণ,মজুদ\nকটন পাঞ্জাবি,1500,1500,8,8\nলিনেন শাড়ি,2200,2200,15,15\n";
        $tmpPath = storage_path('framework/testing/bangla_headers_test.csv');
        @mkdir(dirname($tmpPath), 0777, true);
        file_put_contents($tmpPath, $csv);

        try {
            $inspector = app(SpreadsheetInspectorService::class);
            $result = $inspector->inspectWorkbook($tmpPath, 'bangla_headers_test.csv');
            $cols = collect($result['inspection']['columns'] ?? [])->keyBy('name');

            $this->assertSame(SpreadsheetInspectorService::CATEGORY_AMOUNT, $cols['মূল্য']['suggested_category'] ?? null);
            $this->assertSame(SpreadsheetInspectorService::CATEGORY_AMOUNT, $cols['দর']['suggested_category'] ?? null);
            $this->assertSame(SpreadsheetInspectorService::CATEGORY_QUANTITY, $cols['পরিমাণ']['suggested_category'] ?? null);
            $this->assertSame(SpreadsheetInspectorService::CATEGORY_QUANTITY, $cols['মজুদ']['suggested_category'] ?? null);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_dashboard_and_needs_human_filter_handle_paused_ai_metadata_without_missing_columns(): void
    {
        $ws = Workspace::create(['name' => 'Pause Test Shop', 'slug' => 'pause-test-shop']);
        $channel = Channel::create(['slug' => 'webchat', 'name' => 'Web Chat', 'is_active' => true]);
        $acc = ChannelAccount::create([
            'channel_id' => $channel->id,
            'workspace_id' => $ws->id,
            'name' => 'Web Widget',
            'external_id' => 'widget-pause-test',
            'access_token' => 'test_token',
        ]);

        $pausedConv = Conversation::create([
            'channel_account_id' => $acc->id,
            'external_user_id' => 'vis_paused_1',
            'customer_name' => 'Paused Visitor',
            'status' => 'open',
            'last_direction' => 'inbound',
            'last_message' => 'Hello',
            'last_message_at' => now(),
            'metadata' => [
                'ai_paused' => true,
                'ai_paused_until' => now()->addMinutes(30)->toIso8601String(),
            ],
        ]);
        $activeConv = Conversation::create([
            'channel_account_id' => $acc->id,
            'external_user_id' => 'vis_active_1',
            'customer_name' => 'Active Visitor',
            'status' => 'open',
            'last_direction' => 'inbound',
            'last_message' => 'Hi there',
            'last_message_at' => now(),
            'metadata' => ['ai_paused' => false],
        ]);

        $permViewConv = \Spatie\Permission\Models\Permission::firstOrCreate(
            ['name' => 'view conversation', 'guard_name' => 'web'],
            ['display_name' => 'View Conversation', 'module' => 'conversations']
        );
        $role = \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $role->givePermissionTo($permViewConv);

        $admin = \App\Models\User::factory()->create(['workspace_id' => $ws->id]);
        $admin->assignRole($role);

        $this->actingAs($admin)->get('/dashboard')->assertOk();
        $res = $this->actingAs($admin)->get('/dashboard/conversations?tag=needs_human');
        $res->assertOk();
        $res->assertSee('Paused Visitor');
        $res->assertDontSee('Active Visitor');
        $this->assertTrue($pausedConv->fresh()->hasActiveAiPause());
        $this->assertFalse($activeConv->fresh()->hasActiveAiPause());
    }
}
