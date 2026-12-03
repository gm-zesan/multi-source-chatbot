<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\ReceiveMessengerWebhookJob;
use App\Services\Chat\ChannelAccountResolver;
use App\Support\ChannelManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    public function __construct(
        protected ChannelAccountResolver $resolver,
    ) {}

    /**
     * Handle incoming webhook — ultra-thin.
     *
     * 1. Verify webhook (GET)
     * 2. Parse payload
     * 3. Dispatch a single queued job
     * 4. Return HTTP 200 immediately
     *
     * All business logic (persistence, CRM, FAQ, etc.) runs asynchronously
     * via jobs, events, and listeners on dedicated queues.
     */
    public function handle(Request $request, ?string $channel = null)
    {
        $channel = $channel ?? (string) ($request->route('channel') ?: 'facebook');

        try {
            $driver = ChannelManager::driver($channel);
        } catch (\InvalidArgumentException $e) {
            return response('Unsupported channel', 404);
        }

        // Webhook verification (Meta/Facebook)
        if ($request->isMethod('GET')) {
            return $driver->verifyWebhook($request);
        }

        // Verify HMAC Signature on POST if supported by driver
        if (method_exists($driver, 'verifyWebhookSignature') && ! $driver->verifyWebhookSignature($request)) {
            Log::warning('[Webhook] Inbound webhook rejected: invalid signature', ['channel' => $channel]);
            return response('Invalid Signature', 403);
        }

        $payload = $request->all();

        // Parse webhook payload via channel driver
        $data = $driver->parseWebhook($payload);

        // Ignore non-message events (delivery, read, echo)
        if ($data === null) {
            return response('EVENT_IGNORED', 200);
        }

        // Resolve channel account ID synchronously (lightweight DB query)
        $accountId = $driver->extractAccountId($payload);

        try {
            $account = $this->resolver->resolve(
                $channel,
                $accountId,
            );
        } catch (\RuntimeException $e) {
            Log::info('[Webhook] Ignoring event for unmapped or disconnected channel account', [
                'channel'    => $channel,
                'account_id' => $accountId,
                'error'      => $e->getMessage(),
            ]);

            return response('EVENT_IGNORED', 200);
        }

        // Dispatch a single job — everything else is event-driven
        ReceiveMessengerWebhookJob::dispatch(
            channelAccountId: $account->id,
            channel: $channel,
            payload: $data,
        );

        Log::info('[Webhook] Job dispatched', [
            'channel'      => $channel,
            'account_id'   => $account->id,
            'msg_id'       => $data['external_message_id'] ?? null,
        ]);

        return response('EVENT_RECEIVED', 200);
    }
}
