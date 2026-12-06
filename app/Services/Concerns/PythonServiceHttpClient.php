<?php

declare(strict_types=1);

namespace App\Services\Concerns;

use App\AI\DTOs\AgentContext;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Shared HTTP request builder for Python microservices (Retrieval, Analytics, Memory).
 * Standardizes connect timeouts, AgentContext SLA deadline clamping, and API-key headers.
 */
trait PythonServiceHttpClient
{
    protected function computeBoundedTimeout(float $defaultTimeout): float
    {
        if (AgentContext::hasCurrent()) {
            return max(0.1, min($defaultTimeout, AgentContext::current()->getRemainingTimeout()));
        }

        return $defaultTimeout;
    }

    /**
     * Build a Laravel HTTP PendingRequest with bounded timeouts and service authentication headers.
     *
     * @param array<string, string> $extraHeaders
     */
    protected function buildPythonRequest(?string $apiKey, float $defaultTimeout, array $extraHeaders = []): PendingRequest
    {
        $timeout = $this->computeBoundedTimeout($defaultTimeout);
        $connectTimeout = min($timeout, 2.0);

        $request = Http::timeout($timeout)->connectTimeout($connectTimeout);

        if (! empty($apiKey)) {
            $request = $request->withHeaders([
                'X-API-Key' => $apiKey,
            ])->withToken($apiKey);
        }

        if (! empty($extraHeaders)) {
            $request = $request->withHeaders($extraHeaders);
        }

        return $request;
    }
}
