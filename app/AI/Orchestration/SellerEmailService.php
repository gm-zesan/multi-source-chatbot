<?php

declare(strict_types=1);

namespace App\AI\Orchestration;

use App\Mail\SellerNotificationMail;
use App\Models\AnalyticsSalesperson;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SellerEmailService
{
    /**
     * Resolve a salesperson entity within the trusted workspace.
     *
     * @return array{
     *     status: 'resolved'|'ambiguous'|'not_found'|'inactive'|'missing_email',
     *     seller?: AnalyticsSalesperson,
     *     matches?: Collection<int, AnalyticsSalesperson>,
     *     recipient_type?: 'seller'|'user'
     * }
     */
    public function resolveSeller(string $reference, int $workspaceId): array
    {
        return $this->resolveRecipientModel(
            modelClass: AnalyticsSalesperson::class,
            reference: $reference,
            workspaceId: $workspaceId,
            hasEmployeeCode: true,
            recipientType: 'seller',
        );
    }

    /**
     * Resolve an active workspace user from the users table strictly scoped to workspaceId.
     *
     * @return array{
     *     status: 'resolved'|'ambiguous'|'not_found'|'inactive'|'missing_email',
     *     seller?: User,
     *     matches?: Collection<int, User>,
     *     recipient_type?: 'seller'|'user'
     * }
     */
    public function resolveWorkspaceUser(string $reference, int $workspaceId): array
    {
        return $this->resolveRecipientModel(
            modelClass: User::class,
            reference: $reference,
            workspaceId: $workspaceId,
            hasEmployeeCode: false,
            recipientType: 'user',
        );
    }

    /**
     * Resolve recipient either exclusively from users table (for CFO) or seller-then-user (for Simulator).
     *
     * @return array{
     *     status: 'resolved'|'ambiguous'|'not_found'|'inactive'|'missing_email',
     *     seller?: AnalyticsSalesperson|User,
     *     matches?: Collection<int, AnalyticsSalesperson|User>,
     *     recipient_type?: 'seller'|'user'
     * }
     */
    public function resolveEmployeeOrSeller(string $reference, int $workspaceId, bool $usersOnly = false): array
    {
        if ($usersOnly) {
            return $this->resolveWorkspaceUser($reference, $workspaceId);
        }

        $sellerRes = $this->resolveSeller($reference, $workspaceId);
        if (($sellerRes['status'] ?? 'not_found') !== 'not_found') {
            return $sellerRes;
        }

        return $this->resolveWorkspaceUser($reference, $workspaceId);
    }

    /**
     * Shared tenant-scoped lookup against either AnalyticsSalesperson or User model.
     *
     * @param class-string<Model> $modelClass
     * @return array<string, mixed>
     */
    private function resolveRecipientModel(
        string $modelClass,
        string $reference,
        int $workspaceId,
        bool $hasEmployeeCode,
        string $recipientType,
    ): array {
        $cleanRef = trim($reference);
        if ($cleanRef === '' || $workspaceId <= 0) {
            return ['status' => 'not_found'];
        }

        // Case 1: Explicit email provided
        if (filter_var($cleanRef, FILTER_VALIDATE_EMAIL)) {
            /** @var Model|null $record */
            $record = $modelClass::where('workspace_id', $workspaceId)
                ->where('email', strtolower($cleanRef))
                ->first();

            if (! $record) {
                return ['status' => 'not_found'];
            }

            if (! $record->getAttribute('is_active')) {
                return ['status' => 'inactive', 'seller' => $record, 'recipient_type' => $recipientType];
            }

            return ['status' => 'resolved', 'seller' => $record, 'recipient_type' => $recipientType];
        }

        // Case 2: Clean reference from common Banglish honorifics/suffixes
        $normalizedName = preg_replace('/\b(bhai|vai|vaia|bhaia|sir|madam|apu|ভাই|ভাইয়া|ভাইয়া|ভায়া|স্যার|ম্যাডাম|আপু)\b/ui', '', $cleanRef);
        $normalizedName = trim((string) preg_replace('/\s+/', ' ', (string) $normalizedName));
        if ($normalizedName === '') {
            $normalizedName = $cleanRef;
        }

        // First attempt: Exact match on name (or employee_code when present)
        $exactMatches = $modelClass::where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->where(function ($query) use ($cleanRef, $normalizedName, $hasEmployeeCode) {
                $query->where('name', $cleanRef)
                    ->orWhere('name', $normalizedName);
                if ($hasEmployeeCode) {
                    $query->orWhere('employee_code', $cleanRef);
                }
            })
            ->get();

        if ($exactMatches->count() === 1) {
            return $this->finalizeMatchedRecord($exactMatches->first(), $recipientType);
        }

        if ($exactMatches->count() > 1) {
            return ['status' => 'ambiguous', 'matches' => $exactMatches, 'recipient_type' => $recipientType];
        }

        // Second attempt: Substring / like match
        $partialMatches = $modelClass::where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->where(function ($query) use ($normalizedName, $hasEmployeeCode) {
                $query->where('name', 'like', "%{$normalizedName}%");
                if ($hasEmployeeCode) {
                    $query->orWhere('employee_code', 'like', "%{$normalizedName}%");
                }
            })
            ->get();

        if ($partialMatches->count() === 1) {
            return $this->finalizeMatchedRecord($partialMatches->first(), $recipientType);
        }

        if ($partialMatches->count() > 1) {
            return ['status' => 'ambiguous', 'matches' => $partialMatches, 'recipient_type' => $recipientType];
        }

        // Check if an inactive record matched
        $inactiveMatch = $modelClass::where('workspace_id', $workspaceId)
            ->where('is_active', false)
            ->where(function ($query) use ($cleanRef, $normalizedName, $hasEmployeeCode) {
                $query->where('name', 'like', "%{$cleanRef}%")
                    ->orWhere('name', 'like', "%{$normalizedName}%");
                if ($hasEmployeeCode) {
                    $query->orWhere('employee_code', $cleanRef);
                }
            })
            ->first();

        if ($inactiveMatch) {
            return ['status' => 'inactive', 'seller' => $inactiveMatch, 'recipient_type' => $recipientType];
        }

        return ['status' => 'not_found'];
    }

    /**
     * @return array<string, mixed>
     */
    private function finalizeMatchedRecord(Model $record, string $recipientType): array
    {
        $email = (string) $record->getAttribute('email');
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'missing_email', 'seller' => $record, 'recipient_type' => $recipientType];
        }

        return ['status' => 'resolved', 'seller' => $record, 'recipient_type' => $recipientType];
    }

    /**
     * Dispatch an email notification to a verified seller.
     * Enforces tenant boundary, active status, authoritative email, and deterministic fingerprint.
     *
     * @return array{
     *     success: bool,
     *     error_code?: string,
     *     message?: string,
     *     seller?: AnalyticsSalesperson,
     *     recipient_email?: string
     * }
     */
    public function sendSellerEmail(
        int $sellerId,
        string $subject,
        string $message,
        int $workspaceId,
        ?string $expectedFingerprint = null,
    ): array {
        $seller = AnalyticsSalesperson::where('id', $sellerId)
            ->where('workspace_id', $workspaceId)
            ->first();

        return $this->dispatchToRecord(
            record: $seller,
            recordId: $sellerId,
            subject: $subject,
            message: $message,
            workspaceId: $workspaceId,
            expectedFingerprint: $expectedFingerprint,
            recipientType: 'seller',
        );
    }

    /**
     * Dispatch an email notification to an active workspace user in the users table.
     *
     * @return array{
     *     success: bool,
     *     error_code?: string,
     *     message?: string,
     *     seller?: User,
     *     recipient_email?: string
     * }
     */
    public function sendWorkspaceUserEmail(
        int $userId,
        string $subject,
        string $message,
        int $workspaceId,
        ?string $expectedFingerprint = null,
    ): array {
        $user = User::where('id', $userId)
            ->where('workspace_id', $workspaceId)
            ->first();

        return $this->dispatchToRecord(
            record: $user,
            recordId: $userId,
            subject: $subject,
            message: $message,
            workspaceId: $workspaceId,
            expectedFingerprint: $expectedFingerprint,
            recipientType: 'user',
        );
    }

    /**
     * Shared tenant, active-status, fingerprint, and Mail dispatch verification.
     *
     * @return array<string, mixed>
     */
    private function dispatchToRecord(
        ?Model $record,
        int $recordId,
        string $subject,
        string $message,
        int $workspaceId,
        ?string $expectedFingerprint,
        string $recipientType,
    ): array {
        $label = $recipientType === 'user' ? 'User' : 'Seller';

        if (! $record) {
            Log::warning("[SellerEmailService] {$label} not found in workspace", [
                'recipient_id'   => $recordId,
                'recipient_type' => $recipientType,
                'workspace_id'   => $workspaceId,
            ]);

            return [
                'success'    => false,
                'error_code' => 'seller_not_found',
                'message'    => "{$label} not found or does not belong to the current workspace.",
            ];
        }

        if (! $record->getAttribute('is_active')) {
            Log::warning("[SellerEmailService] Attempted to send email to inactive {$label}", [
                'recipient_id'   => $recordId,
                'recipient_type' => $recipientType,
                'workspace_id'   => $workspaceId,
            ]);

            return [
                'success'    => false,
                'error_code' => 'seller_inactive',
                'message'    => "{$label} is inactive and cannot receive notifications.",
            ];
        }

        $authoritativeEmail = trim((string) $record->getAttribute('email'));
        if ($authoritativeEmail === '' || ! filter_var($authoritativeEmail, FILTER_VALIDATE_EMAIL)) {
            Log::warning("[SellerEmailService] {$label} does not have a valid authoritative email", [
                'recipient_id'   => $recordId,
                'recipient_type' => $recipientType,
            ]);

            return [
                'success'    => false,
                'error_code' => 'missing_email',
                'message'    => "{$label} does not have a valid authoritative email address.",
            ];
        }

        $cleanSubject = trim($subject);
        $cleanMessage = trim($message);
        if ($cleanSubject === '' || $cleanMessage === '') {
            return [
                'success'    => false,
                'error_code' => 'invalid_content',
                'message'    => 'Subject and message body must not be empty.',
            ];
        }

        if ($expectedFingerprint !== null) {
            $fpParts = [
                (string) $workspaceId,
                (string) $recordId,
                strtolower($authoritativeEmail),
                $cleanSubject,
                $cleanMessage,
            ];
            if ($recipientType === 'user') {
                array_unshift($fpParts, 'user');
            }
            $computedFingerprint = hash('sha256', implode('|', $fpParts));

            if (! hash_equals($expectedFingerprint, $computedFingerprint)) {
                Log::warning('[SellerEmailService] Action fingerprint verification failed', [
                    'recipient_id'         => $recordId,
                    'recipient_type'       => $recipientType,
                    'workspace_id'         => $workspaceId,
                    'expected_fingerprint' => $expectedFingerprint,
                    'computed_fingerprint' => $computedFingerprint,
                ]);

                return [
                    'success'    => false,
                    'error_code' => 'fingerprint_mismatch',
                    'message'    => 'Action authorization fingerprint mismatch.',
                ];
            }
        }

        $recipientName = (string) $record->getAttribute('name');

        try {
            Mail::to($authoritativeEmail)->send(new SellerNotificationMail(
                emailSubject: $cleanSubject,
                emailMessage: $cleanMessage,
                sellerName: $recipientName,
            ));

            Log::info("[SellerEmailService] {$label} notification email dispatched successfully", [
                'recipient_id'   => $recordId,
                'recipient_type' => $recipientType,
                'workspace_id'   => $workspaceId,
                'recipient'      => $authoritativeEmail,
            ]);

            return [
                'success'         => true,
                'seller'          => $record,
                'recipient_email' => $authoritativeEmail,
            ];
        } catch (Throwable $e) {
            Log::error('[SellerEmailService] Mail transport dispatch failed: ' . $e->getMessage(), [
                'recipient_id'   => $recordId,
                'recipient_type' => $recipientType,
                'workspace_id'   => $workspaceId,
            ]);

            return [
                'success'    => false,
                'error_code' => 'mail_transport_failure',
                'message'    => 'Mail transport service encountered an error while dispatching.',
            ];
        }
    }
}
