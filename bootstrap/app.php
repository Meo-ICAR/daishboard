<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inspector\Laravel\Middleware\WebRequestMonitoring;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->appendToGroup('web', WebRequestMonitoring::class)
            ->appendToGroup('api', WebRequestMonitoring::class);
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Client manomessi o scanner che provano a scrivere proprietà Livewire protette (#[Locked]), per esempio
        // hasDefaultActionMounted: Livewire le rifiuta da sé e risponde 419, quindi non sono errori dell'app.
        // Non si segnalano (né a log né a Inspector), così non coprono gli errori veri.
        $exceptions->dontReport(CannotUpdateLockedPropertyException::class);
    })->create();
