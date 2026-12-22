<?php

use App\Http\Controllers\McpController;
use App\Http\Middleware\AuthenticateMcpToken;
use Illuminate\Support\Facades\Route;

Route::options('/mcp', fn () => response('', 204, AuthenticateMcpToken::CORS_HEADERS))
    ->name('mcp.options');

Route::match(['POST', 'GET', 'DELETE'], '/mcp', McpController::class)
    ->middleware(['throttle:mcp', AuthenticateMcpToken::class])
    ->name('mcp.endpoint');
