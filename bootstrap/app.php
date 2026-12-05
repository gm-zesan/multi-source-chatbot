<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->validateCsrfTokens(except: [
            'webhook',
            'webhook/*',
            'widget/*',
            'api/v1/widget/*',
            'webhooks/billing/*',
            'api/v1/integrations/*',
            'api/v1/courier/webhook/*',
        ]);

        // Append SetLocale to web middleware group
        $middleware->web(append: [
            \App\Http\Middleware\SetLocale::class,
        ]);

        // Register middleware aliases
        $middleware->alias([
            'role'               => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission'         => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'auth.api_key'       => \App\Http\Middleware\AuthenticateApiKey::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $renderStyledError = static function (int $status, string $message, \Illuminate\Http\Request $request, array $headers = []) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'status'  => 'error',
                    'message' => $message,
                ], $status, $headers);
            }

            $escapedMsg = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
            $html = "<!DOCTYPE html><html lang=\"en\"><head><meta charset=\"UTF-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><title>{$status} {$escapedMsg}</title>"
                . '<style>body{font-family:system-ui,-apple-system,sans-serif;background:#0f172a;color:#e2e8f0;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}main{text-align:center;padding:2rem;border:1px solid #334155;border-radius:12px;background:#1e293b;max-width:440px;width:90%}h1{margin:0 0 .5rem;font-size:2.25rem;color:#38bdf8}p{margin:0 0 1.25rem;color:#94a3b8}a{display:inline-block;padding:.5rem 1rem;border-radius:8px;background:#0284c7;color:#fff;text-decoration:none;font-size:.875rem;font-weight:600}</style></head>'
                . "<body><main><h1>{$status}</h1><p>{$escapedMsg}</p><a href=\"/\">Go Home</a></main></body></html>";

            return response($html, $status, array_merge($headers, ['Content-Type' => 'text/html; charset=UTF-8']));
        };

        $exceptions->render(fn (\Spatie\Permission\Exceptions\UnauthorizedException $e, \Illuminate\Http\Request $request) => $renderStyledError(403, 'This action is unauthorized.', $request));
        $exceptions->render(fn (\Illuminate\Auth\Access\AuthorizationException $e, \Illuminate\Http\Request $request) => $renderStyledError(403, 'This action is unauthorized.', $request));
        $exceptions->render(fn (\Illuminate\Session\TokenMismatchException $e, \Illuminate\Http\Request $request) => $renderStyledError(419, 'Your session has expired. Please refresh and try again.', $request));
        $exceptions->render(fn (\Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $e, \Illuminate\Http\Request $request) => $renderStyledError(405, 'Method not allowed.', $request, $e->getHeaders()));

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, \Illuminate\Http\Request $request) use ($renderStyledError) {
            $status = $e->getStatusCode();
            $defaultMessages = [
                403 => 'This action is unauthorized.',
                404 => 'Resource not found.',
                405 => 'Method not allowed.',
                419 => 'Your session has expired. Please refresh and try again.',
            ];
            $msg = $defaultMessages[$status] ?? ($e->getMessage() ?: 'HTTP error.');

            if ($request->expectsJson() || $request->is('api/*') || isset($defaultMessages[$status])) {
                return $renderStyledError($status, $msg, $request, $e->getHeaders());
            }
        });
    })->create();
