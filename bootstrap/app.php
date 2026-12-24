<?php

use App\Http\Middleware\ResolveBillingActor;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prependToPriorityList(ThrottleRequests::class, ResolveBillingActor::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $exception) => $request->is('usage', 'me/*', 'plan-change-requests', 'plan-change-requests/*', 'customers', 'customers/*', 'invoices', 'invoices/*', 'plans', 'merchants/*') || $request->expectsJson());
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if ($request->is('usage', 'me/*', 'plan-change-requests', 'plan-change-requests/*', 'customers', 'customers/*', 'invoices', 'invoices/*', 'plans', 'merchants/*') && $exception->getStatusCode() < 500) {
                return response()->json(['message' => $exception->getMessage()], $exception->getStatusCode(), $exception->getHeaders());
            }
        });
    })->create();
