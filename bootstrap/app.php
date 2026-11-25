<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Console\Scheduling\Schedule;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        // $schedule->command('subscribers:count-active')
        //     ->twiceDaily(12, 23)
        //     ->withoutOverlapping();

        $schedule->command('subscribers:count-active')
            ->dailyAt('12:00')
            ->withoutOverlapping();

        $schedule->command('subscribers:count-active')
            ->dailyAt('23:30')
            ->withoutOverlapping();

        foreach ([
            '09:00' => '09:03',
            '00:00' => '00:03',
            '15:00' => '15:03',
            '18:00' => '18:03',
        ] as $ontTime => $servicePortTime) {
            $schedule->command('huawei:fetch-onts')
                ->dailyAt($ontTime)
                ->withoutOverlapping();

            $schedule->command('huawei:fetch-service-ports')
                ->dailyAt($servicePortTime)
                ->withoutOverlapping();
        }
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
