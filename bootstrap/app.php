<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: [
            __DIR__.'/../routes/api.php',
            __DIR__.'/../routes/stock_lots.php',
            __DIR__.'/../routes/accounting_fec.php',
            __DIR__.'/../routes/kpi.php',
            __DIR__.'/../routes/audit.php',
            __DIR__.'/../routes/ai_image_extraction.php',
        ],
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');
        $middleware->append(\App\Http\Middleware\StripTechnologyHeaders::class);
        $middleware->alias([
            'super_admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
            'check.permission' => \App\Http\Middleware\CheckPermission::class,
            'check.ai.segment' => \App\Http\Middleware\CheckAiSegmentPermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
