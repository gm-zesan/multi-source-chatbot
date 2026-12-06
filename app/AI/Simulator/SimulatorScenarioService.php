<?php

declare(strict_types=1);

namespace App\AI\Simulator;

use App\AI\CFO\OwnerCfoChatOrchestrator;
use App\AI\Orchestration\CustomerSupportService;
use App\Channels\WhatsApp\WhatsAppDriver;
use App\Events\AITelemetryRecorded;
use App\Jobs\IngestConversationMemoryJob;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WorkspaceOrder;
use App\Services\Catalog\ExternalStoreCatalogBridgeService;
use App\Services\CRM\CRMService;
use App\Services\Retention\AbandonedLeadRecoveryService;
use App\Services\Retention\PostDeliveryFeedbackService;
use App\Services\Retrieval\RetrievalClient;
use Illuminate\Support\Facades\Log;

/**
 * Executes Simulator diagnostic scenarios (CFO, Retention, WhatsApp, CSAT, Catalog Sync, and Standard)
 * while routing unified AI turns through the authoritative CustomerSupportService pipeline.
 */
class SimulatorScenarioService
{
    public function __construct(
        private readonly CRMService $crmService,
        private readonly CustomerSupportService $customerSupportService,
        private readonly RetrievalClient $retrievalClient,
        private readonly SimulatorDiagnosticsFormatter $diagnosticsFormatter,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function executeTurn(
        User $user,
        int $workspaceId,
        string $workspaceName,
        Conversation $conversation,
        Message $inboundMsg,
        string $query,
        string $agentMode,
        float $startTime,
    ): array {
        return match ($agentMode) {
            'cfo'          => $this->runCfoScenario($user, $workspaceId, $workspaceName, $conversation, $inboundMsg, $query, $startTime),
            'retention'    => $this->runRetentionScenario($conversation, $query, $startTime),
            'whatsapp'     => $this->runWhatsAppScenario($user, $workspaceId, $conversation, $query, $startTime),
            'csat'         => $this->runCsatScenario($workspaceId, $conversation, $query, $startTime),
            'catalog_sync' => $this->runCatalogSyncScenario($workspaceId, $query, $startTime),
            default        => $this->runUnifiedSupportScenario($user, $workspaceId, $conversation, $query, $agentMode, $startTime),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function runUnifiedSupportScenario(
        User $user,
        int $workspaceId,
        Conversation $conversation,
        string $query,
        string $agentMode,
        float $startTime,
    ): array {
        $crm = $this->crmService->processForWorkspace(
            workspaceId: $workspaceId,
            text: $query,
            name: null,
        );

        $channelSlug = match ($agentMode) {
            'sales'   => 'sales_agent',
            'support' => 'support_agent',
            default   => 'simulator',
        };

        $supportResult = $this->customerSupportService->processUnifiedTurn(
            query: $query,
            workspaceId: $workspaceId,
            user: $user,
            conversation: $conversation,
            channelSlug: $channelSlug,
        );

        if (! empty($supportResult['reply'])) {
            $elapsedSoFar = round((microtime(true) - $startTime) * 1000, 2);
            $rawLlm = $supportResult['raw_llm_response'] ?? [];
            $outboundMsg = $this->customerSupportService->saveOutboundReply(
                conversation: $conversation,
                replyText: $supportResult['reply'],
                deliveryResponse: [
                    'route'                  => $supportResult['route'] ?? 'knowledge',
                    'confidence'             => $supportResult['confidence'] ?? 1.0,
                    'answered'               => $supportResult['answered'] ?? false,
                    'total_time_ms'          => $elapsedSoFar,
                    'answerability_decision' => $supportResult['answerability_decision'] ?? null,
                    'routing_telemetry'      => $supportResult['routing_telemetry'] ?? [],
                    'llm_usage'              => [
                        'prompt_tokens'     => $rawLlm['prompt_tokens'] ?? 0,
                        'completion_tokens' => $rawLlm['completion_tokens'] ?? 0,
                        'total_tokens'      => $rawLlm['total_tokens'] ?? 0,
                        'router_tokens'     => $rawLlm['router_tokens'] ?? [],
                        'agent_tokens'      => $rawLlm['agent_tokens'] ?? [],
                    ],
                ],
            );

            IngestConversationMemoryJob::dispatch($conversation);

            try {
                event(new AITelemetryRecorded(
                    conversation: $conversation,
                    outboundMessage: $outboundMsg,
                    query: $query,
                    reply: $supportResult['reply'],
                    telemetry: [
                        'turn_id'                => $supportResult['decision_metadata']['turn_id'] ?? null,
                        'route'                  => $supportResult['route'],
                        'confidence'             => $supportResult['confidence'],
                        'answered'               => $supportResult['answered'],
                        'total_time_ms'          => $elapsedSoFar,
                        'answerability_decision' => $supportResult['answerability_decision'] ?? null,
                        'routing_telemetry'      => $supportResult['routing_telemetry'] ?? [],
                        'provider'               => config('ai.default', 'deepseek'),
                        'model'                  => config('ai.default_model', 'deepseek-chat'),
                    ],
                    workspaceId: $workspaceId,
                ));
            } catch (\Throwable $e) {
                Log::warning('[SimulatorScenarioService] Telemetry dispatch absorbed: ' . $e->getMessage());
            }
        }

        $totalElapsed = round((microtime(true) - $startTime) * 1000, 2);
        $formatted = $this->diagnosticsFormatter->buildStandardResponse(
            query: $query,
            agentMode: $agentMode,
            conversation: $conversation,
            supportResult: $supportResult,
            crm: $crm,
            retrievalClient: $this->retrievalClient,
            totalElapsed: $totalElapsed,
        );

        if ($formatted['has_paid_tokens']) {
            $metadata = $conversation->metadata ?? [];
            $metadata['llm_usage_history'][] = $formatted['llm_usage_entry'];
            $conversation->update(['metadata' => $metadata]);
        }

        $conversation->refresh();
        $payload = $formatted['response_payload'];
        $payload['active_spreadsheet']['auto_resolved'] = (bool) ($conversation->metadata['auto_resolved'] ?? false);

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function runCfoScenario(
        User $user,
        int $workspaceId,
        string $workspaceName,
        Conversation $conversation,
        Message $inboundMsg,
        string $query,
        float $startTime,
    ): array {
        $cfoHistory = $conversation->messages()
            ->where('id', '<', $inboundMsg->id)
            ->reorder()
            ->latest('id')
            ->take(6)
            ->get()
            ->reverse()
            ->map(fn ($m) => [
                'role' => $m->direction === 'inbound' ? 'user' : 'assistant',
                'text' => mb_substr(trim((string) $m->body), 0, 1900),
            ])
            ->values()
            ->all();

        $cfoData = app(OwnerCfoChatOrchestrator::class)->handle(
            user: $user,
            workspaceId: $workspaceId,
            workspaceName: $workspaceName,
            rawQuestion: $query,
            history: $cfoHistory,
        );

        $reply = $cfoData['answer'] ?? 'No response generated.';
        $toolsExecuted = $cfoData['tools_executed'] ?? ['owner_business_agent'];
        $totalElapsed = round((microtime(true) - $startTime) * 1000, 2);

        $this->customerSupportService->saveOutboundReply(
            conversation: $conversation,
            replyText: $reply,
            deliveryResponse: [
                'route'         => 'analytics',
                'confidence'    => 1.0,
                'answered'      => true,
                'total_time_ms' => $totalElapsed,
            ],
        );

        return [
            'success'              => true,
            'query'                => $query,
            'reply'                => $reply,
            'route'                => 'analytics',
            'agent_mode'           => 'cfo',
            'agent_tested'         => 'OwnerBusinessAgent (Virtual CFO)',
            'tools_executed'       => $toolsExecuted,
            'suggestions'          => [
                'আজকের মোট সেলস ও রেভিনিউ কত?',
                'কোন প্রোডাক্টটি সবচেয়ে বেশি বিক্রি হচ্ছে?',
                'কোন কোন আইটেমের স্টক কম রয়েছে?',
            ],
            'sources'              => ['Internal Governed Analytics Tools'],
            'decision_trace'       => [
                'query'             => $query,
                'route'             => 'ANALYTICS (CFO)',
                'agent_tested'      => 'OwnerBusinessAgent (Virtual CFO)',
                'route_confidence'  => 100.0,
                'memory_decision'   => 'ACTIVE',
                'contextual_signal' => 'EXECUTIVE_CFO_QUERY',
                'latency_breakdown' => ['total_ms' => $totalElapsed, 'total_e2e_ms' => $totalElapsed],
            ],
            'pipeline_diagnostics' => ['total_time_ms' => $totalElapsed, 'agent_mode' => 'cfo', 'tools_executed' => $toolsExecuted],
            'confidence'           => 100.0,
            'is_handoff'           => false,
            'answered'             => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runRetentionScenario(Conversation $conversation, string $query, float $startTime): array
    {
        $retentionService = app(AbandonedLeadRecoveryService::class);
        $preview = $retentionService->craftFollowUpMessage($conversation);
        $metaSafe = $conversation->last_message_at !== null && $conversation->last_message_at->gte(now()->subHours(23));
        $totalElapsed = round((microtime(true) - $startTime) * 1000, 2);

        $reply = "🔄 **[AI Retention Agent — Diagnostic Simulation]**\n\n"
            . "📋 **তৈরিকৃত রিকভারি মেসেজ:**\n\"{$preview}\"\n\n"
            . '🛡️ **মেটা ২৪-ঘণ্টা কমপ্লায়েন্স:** ' . ($metaSafe ? '✅ নিরাপদ (Within 23h window)' : '⚠️ মেয়াদোত্তীর্ণ (>23h passed)') . "\n"
            . '🏷️ **কনভারসেশন ট্যাগস:** ' . implode(', ', (array) ($conversation->ai_tags ?? ['none'])) . "\n"
            . '📦 **অর্ডার বিদ্যমান কিনা:** ' . ($conversation->orders()->exists() ? 'অর্ডার অলরেডি সম্পন্ন (ফলো-আপ বাতিল)' : 'কোনো অর্ডার নেই (রিকভারি প্রযোজ্য)');

        $this->customerSupportService->saveOutboundReply(
            conversation: $conversation,
            replyText: $reply,
            deliveryResponse: ['route' => 'action', 'confidence' => 1.0, 'answered' => true, 'total_time_ms' => $totalElapsed],
        );

        return [
            'success'              => true,
            'query'                => $query,
            'reply'                => $reply,
            'route'                => 'action',
            'agent_mode'           => 'retention',
            'agent_tested'         => 'AbandonedLeadRecoveryService (Retention Agent)',
            'tools_executed'       => ['abandoned_lead_recovery_service'],
            'suggestions'          => [],
            'sources'              => ['Meta 24h Retention Engine'],
            'decision_trace'       => [
                'query'             => $query,
                'route'             => 'ACTION (RETENTION)',
                'agent_tested'      => 'AbandonedLeadRecoveryService (Retention Agent)',
                'route_confidence'  => 100.0,
                'memory_decision'   => 'ACTIVE',
                'contextual_signal' => 'RETENTION_ABANDONED_LEAD',
                'latency_breakdown' => ['total_ms' => $totalElapsed, 'total_e2e_ms' => $totalElapsed],
            ],
            'pipeline_diagnostics' => ['total_time_ms' => $totalElapsed, 'agent_mode' => 'retention'],
            'confidence'           => 100.0,
            'is_handoff'           => false,
            'answered'             => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runWhatsAppScenario(User $user, int $workspaceId, Conversation $conversation, string $query, float $startTime): array
    {
        $isButton = str_contains($query, '[Interactive Button:') || str_starts_with(strtolower($query), 'button:');
        $isMedia = str_contains($query, '[Attachment:') || str_starts_with(strtolower($query), 'image:');

        $simulatedMessage = [
            'from' => '8801700000000',
            'id'   => 'wamid.SIM_' . uniqid(),
            'type' => $isButton ? 'interactive' : ($isMedia ? 'image' : 'text'),
        ];

        if ($isButton) {
            $cleanTitle = trim(str_replace(['[Interactive Button:', 'button:', ']'], '', $query));
            $simulatedMessage['interactive'] = ['type' => 'button_reply', 'button_reply' => ['id' => 'btn_sim_1', 'title' => $cleanTitle]];
        } elseif ($isMedia) {
            $caption = trim(str_replace(['[Attachment: Image]', '[Attachment:', 'image:'], '', $query));
            $simulatedMessage['image'] = ['caption' => $caption ?: 'Sample product picture'];
        } else {
            $simulatedMessage['text'] = ['body' => $query];
        }

        $parsed = (new WhatsAppDriver())->parseWebhook([
            'entry' => [['changes' => [['value' => [
                'metadata' => ['phone_number_id' => 'wa_sim_phone_001'],
                'contacts' => [['profile' => ['name' => 'Simulated WhatsApp User']]],
                'messages' => [$simulatedMessage],
            ]]]]],
        ]);

        $supportResult = $this->customerSupportService->processUnifiedTurn(
            query: $parsed['text'] ?: $query,
            workspaceId: $workspaceId,
            user: $user,
            conversation: $conversation,
            channelSlug: 'whatsapp',
        );

        $reply = $supportResult['reply'] ?? 'WhatsApp message processed.';
        $totalElapsed = round((microtime(true) - $startTime) * 1000, 2);

        $this->customerSupportService->saveOutboundReply(
            conversation: $conversation,
            replyText: $reply,
            deliveryResponse: [
                'route'         => $supportResult['route'] ?? 'knowledge',
                'confidence'    => $supportResult['confidence'] ?? 1.0,
                'answered'      => true,
                'total_time_ms' => $totalElapsed,
            ],
        );

        return [
            'success'              => true,
            'query'                => $query,
            'reply'                => $reply,
            'route'                => $supportResult['route'] ?? 'knowledge',
            'agent_mode'           => 'whatsapp',
            'agent_tested'         => 'WhatsAppCloudApiConnector (WhatsAppDriver)',
            'whatsapp_outbound'    => [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => '8801700000000',
                'type'              => 'text',
                'text'              => ['preview_url' => false, 'body' => $reply],
            ],
            'suggestions'          => $supportResult['suggestions'] ?? [],
            'sources'              => array_merge(['WhatsApp Cloud API v20.0'], (array) ($supportResult['sources'] ?? [])),
            'decision_trace'       => [
                'query'             => $query,
                'route'             => 'WHATSAPP_LIVE_CHANNEL',
                'agent_tested'      => 'WhatsApp Cloud API Connector',
                'route_confidence'  => 100.0,
                'memory_decision'   => 'ACTIVE',
                'contextual_signal' => 'INBOUND_WHATSAPP_WEBHOOK',
                'latency_breakdown' => ['total_ms' => $totalElapsed, 'total_e2e_ms' => $totalElapsed],
            ],
            'pipeline_diagnostics' => ['total_time_ms' => $totalElapsed, 'agent_mode' => 'whatsapp', 'inbound_type' => $simulatedMessage['type']],
            'confidence'           => 100.0,
            'is_handoff'           => false,
            'answered'             => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runCsatScenario(int $workspaceId, Conversation $conversation, string $query, float $startTime): array
    {
        $feedbackService = app(PostDeliveryFeedbackService::class);
        $totalElapsed = round((microtime(true) - $startTime) * 1000, 2);
        $recordedFeedback = $feedbackService->recordFeedbackFromMessage($conversation, $query);

        if ($recordedFeedback) {
            $csatStats = $feedbackService->getCSATStats($workspaceId);
            $reply = "⭐ **[CSAT Feedback Engine — Rating Recorded!]**\n\n"
                . '- **গ্রাহক রেটিং:** ' . str_repeat('⭐', $recordedFeedback->rating) . " ({$recordedFeedback->rating}/5 Stars)\n"
                . "- **ফিডব্যাক মন্তব্য:** \"{$recordedFeedback->review_text}\"\n"
                . "- **অর্ডার রেফারেন্স:** #{$recordedFeedback->order?->order_number}\n\n"
                . "📊 **ওয়ার্কস্পেস CSAT মেট্রিক্স আপডেট:**\n"
                . "- **গড় সন্তুষ্টি রেটিং:** {$csatStats['average_rating']} / 5.0 ⭐\n"
                . "- **পজিটিভ রেটিং শতাংশ:** {$csatStats['csat_percentage']}%\n"
                . "- **মোট সংগৃহীত ফিডব্যাক:** {$csatStats['total_received']} টি\n\n"
                . '💬 *কাস্টমারকে তাৎক্ষণিক কৃতজ্ঞতাসূচক ধন্যবাদ বার্তা পাঠানো হয়েছে।*';

            return [
                'success'              => true,
                'query'                => $query,
                'reply'                => $reply,
                'route'                => 'action',
                'agent_mode'           => 'csat',
                'agent_tested'         => 'PostDeliveryFeedbackService (CSAT Rating)',
                'csat_recorded'        => ['rating' => $recordedFeedback->rating, 'review' => $recordedFeedback->review_text, 'stats' => $csatStats],
                'decision_trace'       => ['query' => $query, 'route' => 'CSAT_FEEDBACK_RECORDED', 'agent_tested' => 'PostDeliveryFeedbackService', 'route_confidence' => 100.0, 'latency_breakdown' => ['total_ms' => $totalElapsed]],
                'pipeline_diagnostics' => ['total_time_ms' => $totalElapsed, 'agent_mode' => 'csat'],
                'confidence'           => 100.0,
                'is_handoff'           => false,
                'answered'             => true,
            ];
        }

        $order = WorkspaceOrder::where('workspace_id', $workspaceId)->latest()->first();
        if (! $order) {
            $order = WorkspaceOrder::create([
                'workspace_id'    => $workspaceId,
                'conversation_id' => $conversation->id,
                'order_number'    => 'ORD-SIM-' . rand(1000, 9999),
                'channel'         => 'whatsapp',
                'customer_name'   => 'Superadmin Tester',
                'customer_phone'  => '01700000000',
                'status'          => 'delivered',
                'courier_status'  => 'delivered',
                'order_amount'    => 2500.00,
            ]);
        } else {
            $order->status = 'delivered';
            $order->courier_status = 'delivered';
            $order->conversation_id = $conversation->id;
            $order->save();
        }

        $feedbackService->dispatchFeedbackRequest($order);
        $reply = "📦 **[Post-Delivery CSAT Simulation — Feedback Dispatched]**\n\n"
            . "🚚 **কুরিয়ার স্ট্যাটাস:** Delivered (Steadfast/Pathao)\n"
            . "📋 **অর্ডার নম্বর:** #{$order->order_number}\n\n"
            . "📨 **কাস্টমারকে প্রেরিত বার্তা:**\n"
            . "\"আসসালামু আলাইকুম {$order->customer_name}! আপনার অর্ডারটি সফলভাবে ডেলিভারি সম্পন্ন হয়েছে।\n"
            . "আমাদের পণ্য ও ডেলিভারি সেবা কেমন লেগেছে? ১ থেকে ৫ এর মধ্যে রেটিং দিন (যেমন: 5 = চমৎকার, 1 = অসন্তুষ্ট)।\"\n\n"
            . "💡 *সিমুলেট করতে নিচে '5', '৫ স্টার', অথবা 'অসাধারণ প্রডাক্ট' লিখে সেন্ড করুন!*";

        return [
            'success'              => true,
            'query'                => $query,
            'reply'                => $reply,
            'route'                => 'action',
            'agent_mode'           => 'csat',
            'agent_tested'         => 'PostDeliveryFeedbackService (CSAT Dispatch)',
            'suggestions'          => ['5 star', 'অসাধারণ প্রোডাক্ট, অনেক সুন্দর হয়েছে!', '১ - সাইজ মিলেনি, বাজে সার্ভিস'],
            'decision_trace'       => ['query' => $query, 'route' => 'CSAT_FEEDBACK_DISPATCHED', 'agent_tested' => 'PostDeliveryFeedbackService', 'route_confidence' => 100.0, 'latency_breakdown' => ['total_ms' => $totalElapsed]],
            'pipeline_diagnostics' => ['total_time_ms' => $totalElapsed, 'agent_mode' => 'csat'],
            'confidence'           => 100.0,
            'is_handoff'           => false,
            'answered'             => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runCatalogSyncScenario(int $workspaceId, string $query, float $startTime): array
    {
        $bridgeService = app(ExternalStoreCatalogBridgeService::class);
        $totalElapsed = round((microtime(true) - $startTime) * 1000, 2);

        $isWoo = str_contains(strtolower($query), 'woo') || str_contains(strtolower($query), 'woocommerce');
        $simSku = $isWoo ? ('WOO-TEST-' . rand(100, 999)) : ('SH-TEST-' . rand(100, 999));
        $simName = $isWoo ? 'WooCommerce Ergonomic Office Chair' : 'Shopify Silk Embroidered Panjabi';

        $product = $isWoo
            ? $bridgeService->syncWooCommerceProduct($workspaceId, [
                'id'             => rand(5000, 9999),
                'name'           => $simName,
                'sku'            => $simSku,
                'price'          => '3850.00',
                'stock_quantity' => 15,
                'stock_status'   => 'instock',
                'status'         => 'publish',
                'categories'     => [['name' => 'Premium Office Furniture']],
                'images'         => [['src' => 'https://via.placeholder.com/400?text=Chair']],
            ])
            : $bridgeService->syncShopifyProduct($workspaceId, [
                'id'           => rand(80000, 99999),
                'title'        => $simName,
                'vendor'       => 'Apex Heritage',
                'product_type' => 'Traditional Clothing',
                'status'       => 'active',
                'variants'     => [['sku' => $simSku, 'price' => '2950.00', 'inventory_quantity' => 20]],
                'images'       => [['src' => 'https://via.placeholder.com/400?text=Panjabi']],
            ]);

        $reply = "🌐 **[External Store Catalog Bridge — Webhook Ingestion OK]**\n\n"
            . '- **প্ল্যাটফর্ম:** ' . ($isWoo ? 'WooCommerce REST API' : 'Shopify Webhook (products/create)') . "\n"
            . "- **পণ্যের নাম:** {$product->name}\n"
            . "- **SKU কোড:** `{$product->sku}`\n"
            . "- **মূল্য:** ৳ {$product->unit_price}\n"
            . "- **লাইভ স্টক:** {$product->stock_quantity} টি\n"
            . '- **স্ট্যাটাস:** ' . ($product->is_active ? '✅ Active (In Stock)' : '❌ Inactive') . "\n\n"
            . "🚀 **এআই ক্যাটালগ সিঙ্ক:** প্রডাক্টটি তৎক্ষণাৎ সেন্ট্রাল এআই নলেজ বেসে লাইভ অন্তর্ভুক্ত হয়েছে।\n"
            . "💡 *পরীক্ষা করতে জিজ্ঞেস করুন: \"{$product->name} কি স্টকে আছে?\" অথবা \"দাম কত?\"*";

        return [
            'success'              => true,
            'query'                => $query,
            'reply'                => $reply,
            'route'                => 'catalog_bridge',
            'agent_mode'           => 'catalog_sync',
            'agent_tested'         => 'ExternalStoreCatalogBridgeService',
            'synced_product'       => [
                'name'  => $product->name,
                'sku'   => $product->sku,
                'stock' => $product->stock_quantity,
                'price' => $product->unit_price,
            ],
            'suggestions'          => ["{$product->name} কি স্টকে আছে?", "{$product->name} এর দাম কত?"],
            'decision_trace'       => ['query' => $query, 'route' => 'EXTERNAL_CATALOG_SYNC', 'agent_tested' => 'ExternalStoreCatalogBridgeService', 'route_confidence' => 100.0, 'latency_breakdown' => ['total_ms' => $totalElapsed]],
            'pipeline_diagnostics' => ['total_time_ms' => $totalElapsed, 'agent_mode' => 'catalog_sync'],
            'confidence'           => 100.0,
            'is_handoff'           => false,
            'answered'             => true,
        ];
    }
}
