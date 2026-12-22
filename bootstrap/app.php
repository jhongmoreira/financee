<?php

use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\LogActivity;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware([])->group(base_path('routes/mcp.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [EnsureUserIsActive::class, EnsurePasswordIsChanged::class, LogActivity::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

/*
| Em produção (Hostoo), o .env, o banco SQLite e o storage ficam em
| "~/financee-data", fora da pasta sincronizada pela integração Git e fora
| do public_html. Assim um deploy nunca sobrescreve nem apaga dados, e nada
| disso fica acessível pela web. Em desenvolvimento a pasta não existe e
| tudo continua na raiz do projeto.
*/
$home = getenv('HOME') ?: (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');

if ($home === '' && preg_match('#^(/home\d*/[^/]+)/#', __DIR__, $m)) {
    $home = $m[1];
}

$dataPath = rtrim($home, '/').'/financee-data';

if ($home !== '' && is_file($dataPath.'/.env')) {
    $app->useEnvironmentPath($dataPath);

    if (is_dir($dataPath.'/storage')) {
        $app->useStoragePath($dataPath.'/storage');
    }
}

return $app;
