<?php

use App\Http\Controllers\McpController;
use App\Http\Controllers\McpOAuthController;
use App\Http\Middleware\AuthenticateMcpToken;
use Illuminate\Support\Facades\Route;

$cors = fn () => response('', 204, AuthenticateMcpToken::CORS_HEADERS);

// Endpoint MCP (Streamable HTTP stateless)
Route::options('/mcp', $cors)->name('mcp.options');
Route::match(['POST', 'GET', 'DELETE'], '/mcp', McpController::class)
    ->middleware(['throttle:mcp', AuthenticateMcpToken::class])
    ->name('mcp.endpoint');

// Descoberta OAuth 2.1 (RFC 9728 / RFC 8414)
Route::options('/.well-known/oauth-protected-resource', $cors);
Route::get('/.well-known/oauth-protected-resource', [McpOAuthController::class, 'protectedResourceMetadata'])
    ->name('oauth.protected-resource');

Route::options('/.well-known/oauth-protected-resource/mcp', $cors);
Route::get('/.well-known/oauth-protected-resource/mcp', [McpOAuthController::class, 'protectedResourceMetadata'])
    ->name('oauth.protected-resource.mcp');

Route::options('/.well-known/oauth-authorization-server', $cors);
Route::get('/.well-known/oauth-authorization-server', [McpOAuthController::class, 'authorizationServerMetadata'])
    ->name('oauth.authorization-server');

Route::options('/.well-known/openid-configuration', $cors);
Route::get('/.well-known/openid-configuration', [McpOAuthController::class, 'authorizationServerMetadata'])
    ->name('oauth.openid-configuration');

// Registro dinâmico (RFC 7591), emissão/renovação de tokens e revogação (RFC 7009)
Route::options('/oauth/register', $cors);
Route::post('/oauth/register', [McpOAuthController::class, 'register'])
    ->middleware('throttle:oauth-register')
    ->name('oauth.register');

Route::options('/oauth/token', $cors);
Route::post('/oauth/token', [McpOAuthController::class, 'token'])
    ->middleware('throttle:mcp')
    ->name('oauth.token');

Route::options('/oauth/revoke', $cors);
Route::post('/oauth/revoke', [McpOAuthController::class, 'revoke'])
    ->middleware('throttle:mcp')
    ->name('oauth.revoke');
