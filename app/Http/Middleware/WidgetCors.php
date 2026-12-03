<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class WidgetCors
{
    private const CORS_HEADERS = [
        'Access-Control-Allow-Origin'  => '*',
        'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Accept, Origin, X-Requested-With, Authorization',
        'Access-Control-Max-Age'       => '86400',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return response('', 204, self::CORS_HEADERS);
        }

        /** @var Response $response */
        $response = $next($request);

        foreach (self::CORS_HEADERS as $key => $value) {
            $response->headers->set($key, $value);
        }

        return $response;
    }
}
