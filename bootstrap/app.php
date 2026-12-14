<?php

use App\Exceptions\KitchenFullException;
use App\Exceptions\OrderAlreadyCompletedException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '', // the spec exposes /orders, not /api/orders
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // This service is a pure JSON API: never render HTML error pages.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);

        $exceptions->dontReport([
            KitchenFullException::class,
            OrderAlreadyCompletedException::class,
        ]);

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            $message = $e->getPrevious() instanceof ModelNotFoundException
                ? 'Order not found.'
                : 'Not found.';

            return response()->json(['message' => $message], 404);
        });
    })->create();
