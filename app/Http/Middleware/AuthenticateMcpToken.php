<?php

namespace App\Http\Middleware;

use App\Models\McpToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autenticação stateless por Bearer Token para o endpoint /mcp.
 * Define Auth::setUser() para ativar o escopo global BelongsToUser em todas as leituras.
 */
class AuthenticateMcpToken
{
    public const CORS_HEADERS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'POST, GET, DELETE, OPTIONS',
        'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, MCP-Protocol-Version, Mcp-Session-Id',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();

        if (! $plain) {
            return $this->unauthorized('Token Bearer ausente. Envie Authorization: Bearer <token>.');
        }

        /** @var McpToken|null $token */
        $token = McpToken::withoutGlobalScope('user')
            ->active()
            ->with('user')
            ->where('token_hash', hash('sha256', $plain))
            ->first();

        if (! $token || $token->isExpired() || ! $token->user || ! $token->user->is_active) {
            return $this->unauthorized('Token MCP inválido, expirado, revogado ou usuário inativo.');
        }

        Auth::setUser($token->user);
        $request->attributes->set('mcp_token', $token);

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinutes(5))) {
            DB::table('mcp_tokens')->where('id', $token->id)->update(['last_used_at' => now()]);
        }

        $response = $next($request);

        return $this->withCors($response);
    }

    private function unauthorized(string $message): Response
    {
        $response = response()->json([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => -32001, 'message' => $message],
        ], 401);

        $metadataUrl = url('/.well-known/oauth-protected-resource');
        $response->headers->set('WWW-Authenticate', 'Bearer realm="Financee MCP", resource_metadata="'.$metadataUrl.'"');

        return $this->withCors($response);
    }

    private function withCors(Response $response): Response
    {
        foreach (self::CORS_HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
