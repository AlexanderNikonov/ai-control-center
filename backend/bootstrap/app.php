<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->call(static function (): void {
            DB::table('logs')->where('created_at', '<', now()->subDays(30))->delete();
        })->daily();

        $schedule->command('telemetry:aggregate')->everyMinute()->withoutOverlapping(10);
        $schedule->command('telemetry:prune')->everyFiveMinutes()->withoutOverlapping(10);
        $schedule->command('alerts:evaluate --once')->everyMinute()->withoutOverlapping(2);
        $schedule->command('telemetry:storage-sample --once')->everyFifteenMinutes()->withoutOverlapping(5);
    })
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/login');
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
