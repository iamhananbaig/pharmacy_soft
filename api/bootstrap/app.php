<?php

use App\Http\Middleware\CheckAppClient;
use App\Http\Middleware\EnsureBranchAccess;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind nginx (and Nginx Proxy Manager) in production.
        $middleware->trustProxies(at: '*');
        // There is no login page to send guests to: always answer 401 JSON (even without Accept: json).
        $middleware->redirectGuestsTo(fn () => null);
        // Android: minimum app version, blocked devices, last seen.
        $middleware->api(append: [CheckAppClient::class]);
        $middleware->alias([
            'permission' => PermissionMiddleware::class,
            'branch' => EnsureBranchAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*'));

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                $message = $e->getMessage() === 'Unauthenticated.' ? 'Unauthenticated.' : $e->getMessage();

                return response()->json(['message' => $message], 401);
            }
        });

        // "No query results for model [App\Models\User] 9" → plain "Not found."
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Not found.'], 404);
            }
        });
    })->create();
