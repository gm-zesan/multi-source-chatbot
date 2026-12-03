<?php

namespace App\Channels\Telegram;

use App\Channels\Contracts\ChannelDriver;
use App\Models\ChannelAccount;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TelegramDriver implements ChannelDriver
{
    public function verifyWebhook(Request $request): Response
    {
        return response('Webhook endpoint requires secret token verification (Planned)', 403);
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        $secret = trim((string) config('services.telegram.webhook_secret', ''));
        if ($secret === '') {
            return false;
        }

        $headerSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        return $headerSecret !== '' && hash_equals($secret, $headerSecret);
    }
    public function send(ChannelAccount $account,Conversation $conversation,string $message): array {
        return [];
    }

    public function parseWebhook(array $payload): array{
        return [];
    }

    public function extractAccountId(array $payload): string {
        return '';
    }

    public function getUserProfile(ChannelAccount $account,string $externalUserId): array {
        return [];
    }

    public function markAsRead(ChannelAccount $account,Conversation $conversation): bool {
        return true;
    }

    public function getProfile(ChannelAccount $account,string $externalUserId): array {
        return [];
    }
}
