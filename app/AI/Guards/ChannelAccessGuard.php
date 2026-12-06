<?php

declare(strict_types=1);

namespace App\AI\Guards;

use App\Enums\RoleEnum;
use App\Models\ChannelAccount;
use App\Models\Conversation;
use Illuminate\Support\Facades\Auth;

/**
 * Enforces inbound channel origin detection and fail-closed owner/manager authorization (AC-14, AC-22, AC-38, AC-39).
 */
class ChannelAccessGuard
{
    private const PUBLIC_CHANNEL_SLUGS = [
        'facebook', 'messenger', 'whatsapp', 'instagram', 'telegram',
        'web', 'website', 'web_widget', 'widget', 'public',
    ];

    private const INTERNAL_CHANNEL_SLUGS = [
        'simulator', 'admin', 'dashboard', 'internal', 'console',
    ];

    /**
     * Resolve authoritative workspace ID from a conversation's channel account.
     */
    public function resolveAccountWorkspaceId(Conversation $conversation): ?int
    {
        $channelAccount = $conversation->channelAccount;
        if ($channelAccount === null && $conversation->channel_account_id !== null) {
            $channelAccount = ChannelAccount::find($conversation->channel_account_id);
        }

        if ($channelAccount?->workspace_id !== null && (int) $channelAccount->workspace_id > 0) {
            return (int) $channelAccount->workspace_id;
        }

        return null;
    }

    /**
     * Determine whether a conversation originates from a public customer channel.
     */
    public function isCustomerChannel(?Conversation $conversation): bool
    {
        if ($conversation === null) {
            return ! $this->isAuthenticatedOwnerOrManager();
        }

        $meta = $conversation->metadata ?? [];
        $channelAccount = $conversation->channelAccount;
        if ($channelAccount === null && $conversation->channel_account_id !== null) {
            $channelAccount = ChannelAccount::with('channel')->find($conversation->channel_account_id);
        }

        $channelSlug = $channelAccount?->channel?->slug;
        $workspaceId = $conversation->workspace_id ?? $channelAccount?->workspace_id;
        $isAuthOwnerOrSuper = $this->isAuthenticatedOwnerOrManager($workspaceId);

        if ($isAuthOwnerOrSuper && (! empty($meta['is_simulator']) || ($channelSlug !== null && in_array(mb_strtolower(trim($channelSlug)), self::INTERNAL_CHANNEL_SLUGS, true)))) {
            return false;
        }

        if ($channelSlug !== null) {
            $slug = mb_strtolower(trim($channelSlug));
            if (in_array($slug, self::PUBLIC_CHANNEL_SLUGS, true)) {
                return ! (! empty($meta['is_simulator']) && $isAuthOwnerOrSuper);
            }

            if (in_array($slug, self::INTERNAL_CHANNEL_SLUGS, true)) {
                if ($isAuthOwnerOrSuper || (! empty($meta['is_simulator']) && $meta['is_simulator'] === true)) {
                    return false;
                }
                if (! empty($meta['role']) && in_array($meta['role'], ['owner', 'manager'], true)) {
                    return false;
                }

                return true;
            }
        }

        if (isset($meta['is_customer'])) {
            return (bool) $meta['is_customer'];
        }

        if (! empty($meta['is_simulator']) && $meta['is_simulator'] === true) {
            return false;
        }

        if (! empty($meta['role']) && in_array($meta['role'], ['owner', 'manager'], true)) {
            return false;
        }

        if ($this->isAuthenticatedOwnerOrManager($channelAccount?->workspace_id ?? null)) {
            return false;
        }

        return true;
    }

    /**
     * Verify whether the current authenticated user is an authorized owner, superadmin, or analytics-permitted manager.
     */
    public function isAuthenticatedOwnerOrManager(?int $workspaceId = null): bool
    {
        $user = Auth::user();
        if ($user === null && config('auth.guards.sanctum') !== null) {
            try {
                $user = Auth::guard('sanctum')->user();
            } catch (\Throwable) {
                $user = null;
            }
        }
        if ($user === null) {
            return false;
        }

        if (method_exists($user, 'hasRole') && ($user->hasRole(RoleEnum::SUPERADMIN->value) || $user->hasRole('superadmin'))) {
            return true;
        }

        if ($workspaceId !== null && (int) $user->workspace_id !== (int) $workspaceId) {
            return false;
        }

        if (method_exists($user, 'hasRole') && ($user->hasRole(RoleEnum::ADMIN->value) || $user->hasRole('owner'))) {
            return true;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('manager')) {
            return $this->userHasAnyPermission($user, ['view_analytics', 'analytics.view', 'view_workforce', 'workforce.view']);
        }

        return false;
    }

    /**
     * Verify analytics execution authorization combining user session and workspace context.
     */
    public function isAuthorizedOwnerOrManager(int $workspaceId, ?Conversation $conversation = null): bool
    {
        if ($this->isAuthenticatedOwnerOrManager($workspaceId)) {
            return true;
        }

        if ($conversation !== null) {
            $meta = $conversation->metadata ?? [];
            if (! empty($meta['is_simulator']) && $meta['is_simulator'] === true) {
                return $this->isAuthenticatedOwnerOrManager($workspaceId);
            }

            if (! empty($meta['role']) && $meta['role'] === 'owner') {
                return $this->isAuthenticatedOwnerOrManager($workspaceId);
            }

            if (! empty($meta['role']) && $meta['role'] === 'manager') {
                if (! $this->isAuthenticatedOwnerOrManager($workspaceId)) {
                    return false;
                }
                $perms = $meta['permissions'] ?? [];

                return in_array('view_analytics', $perms, true)
                    || in_array('analytics.view', $perms, true)
                    || in_array('*', $perms, true);
            }
        }

        return false;
    }

    /**
     * @param list<string> $permissions
     */
    private function userHasAnyPermission(object $user, array $permissions): bool
    {
        foreach (['hasPermissionTo', 'can'] as $method) {
            if (! method_exists($user, $method)) {
                continue;
            }
            try {
                foreach ($permissions as $permission) {
                    if ($user->{$method}($permission)) {
                        return true;
                    }
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return false;
    }
}
