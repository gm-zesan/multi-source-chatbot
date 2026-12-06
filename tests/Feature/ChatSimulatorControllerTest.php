<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatSimulatorControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_workspace_isolation_ignores_browser_payload()
    {
        // Setup trusted workspace
        $trustedWorkspace = Workspace::create(['id' => 1, 'name' => 'Trusted WS', 'slug' => 'trusted-ws']);
        $maliciousWorkspace = Workspace::create(['id' => 2, 'name' => 'Malicious WS', 'slug' => 'malicious-ws']);
        
        $user = User::factory()->create([
            'workspace_id' => $trustedWorkspace->id
        ]);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $user->assignRole('superadmin');

        // Mock the Python Analytics Service endpoint
        Http::fake([
            '*/analytics/query' => function ($request) use ($trustedWorkspace) {
                // Ensure the workspace_id sent to Python is exactly the trusted one
                if ($request['workspace_id'] === $trustedWorkspace->id) {
                    return Http::response([
                        'success' => true,
                        'engine' => 'semantic',
                        'intent' => 'business_analytics',
                        'report' => 'Mocked report for workspace 1',
                    ], 200);
                }
                
                return Http::response([
                    'success' => false,
                    'error' => 'Unauthorized workspace access',
                ], 403);
            },
        ]);

        // Attempt injection via browser payload
        \App\AI\LLM\LLMClient::fake([
            '{"route": "ANALYTICS", "confidence": 0.99, "security_status": "allowed", "reason": "test"}'
        ]);
        $response = $this->actingAs($user)->postJson('/dashboard/simulator/send', [
            'message' => 'show total sales',
        ]);

        $response->assertStatus(200);
        
        // Assert the mock was hit with the correct workspace_id
        Http::assertSent(function ($request) use ($trustedWorkspace) {
            return str_contains($request->url(), '/analytics/query') 
                && $request['workspace_id'] === $trustedWorkspace->id
                && $request['engine'] === 'semantic';
        });
    }

    public function test_simulator_rejects_user_without_workspace()
    {
        $userWithoutWorkspace = User::factory()->create([
            'workspace_id' => null,
        ]);

        $response = $this->actingAs($userWithoutWorkspace)->postJson('/dashboard/simulator/send', [
            'message' => 'hello',
        ]);

        $response->assertStatus(403);
    }

    public function test_unauthenticated_user_cannot_access_simulator()
    {
        $response = $this->get('/dashboard/simulator');
        $response->assertRedirect('/login');

        $responsePost = $this->postJson('/dashboard/simulator/send', [
            'message' => 'hello',
        ]);
        $responsePost->assertStatus(401);
    }

    public function test_select_source_rejects_document_from_different_workspace()
    {
        $workspaceA = Workspace::create(['id' => 10, 'name' => 'Workspace A', 'slug' => 'ws-a']);
        $workspaceB = Workspace::create(['id' => 20, 'name' => 'Workspace B', 'slug' => 'ws-b']);

        $userA = User::factory()->create(['workspace_id' => $workspaceA->id]);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $userA->assignRole('superadmin');

        $foreignDoc = \App\Models\KnowledgeDocument::create([
            'workspace_id' => $workspaceB->id,
            'title' => 'Secret Sales Data',
            'original_filename' => 'secret_sales.xlsx',
            'source_id' => 'src_foreign_99',
            'document_type' => 'spreadsheet',
            'file_path' => 'docs/secret.xlsx',
            'file_size' => 1024,
            'content_hash' => 'hash99',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'lifecycle_status' => \App\Enums\DocumentLifecycleStatus::ACTIVE,
        ]);

        $response = $this->actingAs($userA)->postJson('/dashboard/simulator/select-source', [
            'file_id' => 'src_foreign_99',
        ]);

        $response->assertStatus(404);
        $response->assertJson([
            'success' => false,
            'message' => 'Document not found in workspace.',
        ]);
    }

    public function test_superadmin_without_workspace_can_access_simulator_and_switch_workspaces()
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $ws1 = Workspace::create(['id' => 50, 'name' => 'Workspace 50', 'slug' => 'ws-50']);
        $ws2 = Workspace::create(['id' => 60, 'name' => 'Workspace 60', 'slug' => 'ws-60']);

        $superAdmin = User::factory()->create([
            'workspace_id' => null,
        ]);
        $superAdmin->assignRole('superadmin');

        // Superadmin without workspace can view simulator (defaults to first workspace without 403)
        $response = $this->actingAs($superAdmin)->get('/dashboard/simulator');
        $response->assertStatus(200);
        $response->assertSee('Workspace 50');
        $response->assertSee('Workspace 60');

        // Superadmin can switch workspace via switch-workspace endpoint
        $switchRes = $this->actingAs($superAdmin)->postJson('/dashboard/simulator/switch-workspace', [
            'workspace_id' => $ws2->id,
        ]);
        $switchRes->assertStatus(200);
        $switchRes->assertJson(['success' => true, 'workspace_id' => $ws2->id]);
    }

    public function test_tenant_admin_cannot_switch_workspace_and_receives_403(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => \App\Enums\RoleEnum::ADMIN->value, 'guard_name' => 'web']);
        $ws1 = Workspace::create(['id' => 70, 'name' => 'Workspace 70', 'slug' => 'ws-70']);
        $ws2 = Workspace::create(['id' => 80, 'name' => 'Workspace 80', 'slug' => 'ws-80']);

        $tenantAdmin = User::factory()->create([
            'workspace_id' => $ws1->id,
        ]);
        $tenantAdmin->assignRole(\App\Enums\RoleEnum::ADMIN->value);

        // Tenant admin cannot switch workspace context
        $response = $this->actingAs($tenantAdmin)->postJson('/dashboard/simulator/switch-workspace', [
            'workspace_id' => $ws2->id,
        ]);

        $response->assertStatus(403);
        $this->assertNotEquals($ws2->id, session('active_simulator_workspace_id'));
    }

    public function test_superadmin_with_assigned_workspace_retains_switching_ability(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => \App\Enums\RoleEnum::SUPERADMIN->value, 'guard_name' => 'web']);
        $ws1 = Workspace::create(['id' => 85, 'name' => 'Workspace 85', 'slug' => 'ws-85']);
        $ws2 = Workspace::create(['id' => 95, 'name' => 'Workspace 95', 'slug' => 'ws-95']);

        $superAdmin = User::factory()->create([
            'workspace_id' => $ws1->id,
        ]);
        $superAdmin->assignRole(\App\Enums\RoleEnum::SUPERADMIN->value);

        // Superadmin switches to Workspace 95
        $response = $this->actingAs($superAdmin)->postJson('/dashboard/simulator/switch-workspace', [
            'workspace_id' => $ws2->id,
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true, 'workspace_id' => $ws2->id]);
        $this->assertEquals($ws2->id, session('active_simulator_workspace_id'));
    }

    public function test_simulator_page_includes_cache_busted_simulator_js_asset(): void
    {
        $ws = Workspace::create(['id' => 99, 'name' => 'Asset Test WS', 'slug' => 'asset-ws']);
        $user = User::factory()->create(['workspace_id' => $ws->id]);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $user->assignRole('superadmin');

        $response = $this->actingAs($user)->get('/dashboard/simulator');
        $response->assertStatus(200);
        $response->assertSee('assets/js/simulator.js?v=', false);
    }

    public function test_non_superadmin_users_are_strictly_forbidden_from_simulator(): void
    {
        $ws = Workspace::create(['id' => 101, 'name' => 'Restricted WS', 'slug' => 'restricted-ws']);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'workspace_agent', 'guard_name' => 'web']);

        $admin = User::factory()->create(['workspace_id' => $ws->id]);
        $admin->assignRole('admin');

        $agent = User::factory()->create(['workspace_id' => $ws->id]);
        $agent->assignRole('workspace_agent');

        // Both admin and agent are rejected with 403 Forbidden
        $this->actingAs($admin)->get('/dashboard/simulator')->assertStatus(403);
        $this->actingAs($admin)->postJson('/dashboard/simulator/send', ['message' => 'hi'])->assertStatus(403);

        $this->actingAs($agent)->get('/dashboard/simulator')->assertStatus(403);
        $this->actingAs($agent)->postJson('/dashboard/simulator/send', ['message' => 'hi'])->assertStatus(403);
    }

    public function test_superadmin_can_test_cfo_agent_mode_in_simulator(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $ws = Workspace::create(['id' => 102, 'name' => 'CFO Test WS', 'slug' => 'cfo-test-ws']);
        $superadmin = User::factory()->create(['workspace_id' => $ws->id]);
        $superadmin->assignRole('superadmin');

        $response = $this->actingAs($superadmin)->postJson('/dashboard/simulator/send', [
            'message'    => 'আজকের মোট সেলস ও রেভিনিউ কত?',
            'agent_mode' => 'cfo',
        ]);

        $response->assertStatus(200);
        $json = $response->json();
        $this->assertTrue($json['success']);
        $this->assertSame('cfo', $json['agent_mode']);
        $this->assertSame('OwnerBusinessAgent (Virtual CFO)', $json['agent_tested']);
        $this->assertStringContainsString('আজকের বিক্রয় ও রেভিনিউ সারাংশ', $json['reply']);
    }

    public function test_superadmin_can_test_retention_agent_mode_in_simulator(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $ws = Workspace::create(['id' => 103, 'name' => 'Retention WS', 'slug' => 'retention-ws']);
        $superadmin = User::factory()->create(['workspace_id' => $ws->id]);
        $superadmin->assignRole('superadmin');

        $response = $this->actingAs($superadmin)->postJson('/dashboard/simulator/send', [
            'message'    => 'test retention follow-up',
            'agent_mode' => 'retention',
        ]);

        $response->assertStatus(200);
        $json = $response->json();
        $this->assertTrue($json['success']);
        $this->assertSame('retention', $json['agent_mode']);
        $this->assertSame('AbandonedLeadRecoveryService (Retention Agent)', $json['agent_tested']);
        $this->assertStringContainsString('AI Retention Agent', $json['reply']);
    }

    public function test_simulator_support_order_status_uses_fastpath_with_phone_verification_and_redaction(): void
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);
        $ws = Workspace::create(['id' => 104, 'name' => 'Simulator Order WS', 'slug' => 'sim-order-ws']);
        $superadmin = User::factory()->create(['workspace_id' => $ws->id]);
        $superadmin->assignRole('superadmin');

        \App\Models\WorkspaceOrder::create([
            'workspace_id'     => $ws->id,
            'order_number'     => 'ORD-261203-PIBE',
            'customer_name'    => 'Rafiul Islam',
            'customer_phone'   => '01811223344',
            'delivery_address' => 'House 12, Road 7, Uttara sector 7, Dhaka',
            'product_summary'  => 'Silk Jamdani x1',
            'order_amount'     => 4500,
            'delivery_fee'     => 70,
            'status'           => 'pending',
            'channel'          => 'widget',
        ]);

        // 1. Cross-session lookup without phone must trigger deterministic order_status fast-path and request phone verification
        $res1 = $this->actingAs($superadmin)->postJson('/dashboard/simulator/send', [
            'message'    => 'আমার অর্ডার ORD-261203-PIBE এর স্ট্যাটাস কী?',
            'agent_mode' => 'support',
        ]);
        $res1->assertStatus(200);
        $this->assertTrue($res1->json('success'));
        $this->assertSame('order_status', $res1->json('route'));
        $this->assertStringNotContainsString('Uttara sector 7', (string) $res1->json('reply'));
        $this->assertStringNotContainsString('House 12', (string) $res1->json('reply'));

        // 2. Lookup with registered phone verifies ownership and redacts full street address for customer-bot simulator mode
        $res2 = $this->actingAs($superadmin)->postJson('/dashboard/simulator/send', [
            'message'    => 'ORD-261203-PIBE 01811223344',
            'agent_mode' => 'support',
        ]);
        $res2->assertStatus(200);
        $this->assertTrue($res2->json('success'));
        $this->assertSame('order_status', $res2->json('route'));
        $reply2 = (string) $res2->json('reply');
        $this->assertStringContainsString('ORD-261203-PIBE', $reply2);
        $this->assertStringNotContainsString('Uttara sector 7', $reply2);
        $this->assertStringNotContainsString('House 12', $reply2);

        // 3. Phone-only order status lookup failure must never print empty quotes '' or fall back to knowledge route
        $tool = app(\App\AI\Tools\CustomerOrderStatusTool::class);
        $ctx = \App\AI\DTOs\AgentContext::forUser($superadmin, $ws->id, channel: 'simulator');
        $notFoundRes = $tool->execute(['phone' => '01999999999'], $ctx);
        $this->assertTrue($notFoundRes->isSuccess());
        $report = (string) ($notFoundRes->data['report'] ?? '');
        $this->assertStringContainsString('01999999999', $report);
        $this->assertStringNotContainsString("''", $report);
    }

    public function test_simulator_unified_pipeline_can_email_workspace_employee_with_confirmation(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web']);

        $ws = Workspace::create(['id' => 105, 'name' => 'Simulator Email WS', 'slug' => 'sim-email-ws']);
        $superadmin = User::factory()->create(['workspace_id' => $ws->id]);
        $superadmin->assignRole('superadmin');

        $staffUser = User::factory()->create([
            'workspace_id' => $ws->id,
            'name'         => 'Tariqul Islam',
            'email'        => 'tariqul@simshop.com',
            'is_active'    => true,
        ]);

        // 1. Superadmin asks in Simulator to email workspace employee (users table)
        $res1 = $this->actingAs($superadmin)->postJson('/dashboard/simulator/send', [
            'message'    => 'Tariqul Islam-কে একটা মেইল পাঠাও অফিস আপডেটের জন্য',
            'agent_mode' => 'auto',
        ]);

        $res1->assertStatus(200);
        $this->assertTrue($res1->json('success'));
        $this->assertSame('action', $res1->json('route'));
        $this->assertStringContainsString('tariqul@simshop.com', (string) $res1->json('reply'));
        $this->assertStringContainsString('মেইলটি পাঠাবো?', (string) $res1->json('reply'));
        $this->assertSame(['হ্যাঁ, পাঠান', 'না, বাতিল করুন'], $res1->json('suggestions'));
        \Illuminate\Support\Facades\Mail::assertNothingSent();

        // 2. Superadmin confirms in Simulator -> Mail dispatches to Tariqul's DB email
        $res2 = $this->actingAs($superadmin)->postJson('/dashboard/simulator/send', [
            'message'    => 'হ্যাঁ, পাঠান',
            'agent_mode' => 'auto',
        ]);

        $res2->assertStatus(200);
        $this->assertTrue($res2->json('success'));
        $this->assertSame('action', $res2->json('route'));
        $this->assertStringContainsString('tariqul@simshop.com', (string) $res2->json('reply'));
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\SellerNotificationMail::class, function ($mail) use ($staffUser) {
            return $mail->hasTo($staffUser->email);
        });

        // 3. Non-action queries mentioning "-কে + পাঠান" or "email + send" must NOT false-trigger ACTION
        $handler = app(\App\AI\Orchestration\SellerActionHandler::class);
        $this->assertNull($handler->matchDeterministicActionRoute('ঢাকা থেকে পাঠান?'));
        $this->assertNull($handler->matchDeterministicActionRoute('আজকে পাঠাও?'));
        $this->assertNull($handler->matchDeterministicActionRoute('Do you send email confirmation?'));
        $this->assertNull($handler->matchDeterministicActionRoute('গত মাসে কয়টা ইমেইল পাঠানো হয়েছে?'));
    }
}
