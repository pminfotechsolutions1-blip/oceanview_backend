<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

// Hosting: each Git deploy can replace the whole site folder, so the server's .env is kept next to it in
// oceanview_config/. Without that folder (local PC) the usual .env in the project is used.
$serverConfig = dirname(__DIR__, 2).'/oceanview_config';
if (is_file($serverConfig.'/.env')) {
    $app->useEnvironmentPath($serverConfig);
}

return $app;
