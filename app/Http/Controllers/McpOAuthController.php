<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthenticateMcpToken;
use App\Models\McpOAuthClient;
use App\Models\McpOAuthCode;
use App\Models\McpToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Endpoints públicos OAuth 2.1 + PKCE (S256) + Dynamic Client Registration (RFC 7591)
 * + Protected Resource Metadata (RFC 9728) + Authorization Server Metadata (RFC 8414).
 */
class McpOAuthController extends Controller
{
    public function protectedResourceMetadata(): JsonResponse
    {
        return $this->json([
            'resource' => url('/mcp'),
            'authorization_servers' => [url('/')],
            'scopes_supported' => ['mcp:read', 'mcp:write'],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Financee MCP',
        ]);
    }

    public function authorizationServerMetadata(): JsonResponse
    {
        return $this->json([
            'issuer' => url('/'),
            'authorization_endpoint' => url('/oauth/authorize'),
            'token_endpoint' => url('/oauth/token'),
            'registration_endpoint' => url('/oauth/register'),
            'revocation_endpoint' => url('/oauth/revoke'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => ['mcp:read', 'mcp:write'],
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $redirectUris = $request->input('redirect_uris');

        if (! is_array($redirectUris) || $redirectUris === []) {
            return $this->oauthError('invalid_redirect_uri', 'Informe pelo menos um redirect_uri válido.');
        }

        $cleanUris = [];
        foreach ($redirectUris as $uri) {
            if (! is_string($uri) || ! $this->isValidRedirectUri($uri)) {
                return $this->oauthError('invalid_redirect_uri', 'Um ou mais redirect_uris são inválidos.');
            }
            $cleanUris[] = $uri;
        }

        $authMethod = $request->input('token_endpoint_auth_method', 'none');
        if (! is_string($authMethod) || ! in_array($authMethod, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            return $this->oauthError('invalid_client_metadata', 'token_endpoint_auth_method não suportado.');
        }

        $rawName = $request->input('client_name');
        $name = is_string($rawName) && trim($rawName) !== '' ? mb_substr(trim($rawName), 0, 120) : 'Cliente MCP';

        $clientId = 'fn_client_'.Str::random(24);
        $plainSecret = $authMethod !== 'none' ? 'fn_secret_'.Str::random(40) : null;

        $client = McpOAuthClient::query()->create([
            'client_id' => $clientId,
            'client_secret_hash' => $plainSecret !== null ? hash('sha256', $plainSecret) : null,
            'name' => $name,
            'redirect_uris' => array_values(array_unique($cleanUris)),
            'token_endpoint_auth_method' => $authMethod,
        ]);

        $payload = [
            'client_id' => $client->client_id,
            'client_id_issued_at' => now()->timestamp,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $client->token_endpoint_auth_method,
            'scope' => 'mcp:read',
        ];

        if ($plainSecret !== null) {
            $payload['client_secret'] = $plainSecret;
            $payload['client_secret_expires_at'] = 0;
        }

        return $this->json($payload, 201);
    }

    public function token(Request $request): JsonResponse
    {
        $grantType = $request->input('grant_type');

        return match ($grantType) {
            'authorization_code' => $this->handleAuthorizationCode($request),
            'refresh_token' => $this->handleRefreshToken($request),
            default => $this->oauthError('unsupported_grant_type', 'Use grant_type=authorization_code ou refresh_token.'),
        };
    }

    public function revoke(Request $request): JsonResponse
    {
        $plain = $request->input('token');

        if (is_string($plain) && $plain !== '') {
            $hash = hash('sha256', $plain);
            McpToken::withoutGlobalScope('user')
                ->where(fn ($q) => $q->where('token_hash', $hash)->orWhere('refresh_token_hash', $hash))
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }

        return $this->json(['revoked' => true]);
    }

    private function handleAuthorizationCode(Request $request): JsonResponse
    {
        [$clientId, $clientSecret] = $this->extractClientCredentials($request);
        $code = $request->input('code');
        $redirectUri = $request->input('redirect_uri');
        $verifier = $request->input('code_verifier');

        if (! is_string($clientId) || $clientId === ''
            || ! is_string($code) || $code === ''
            || ! is_string($redirectUri) || $redirectUri === ''
            || ! is_string($verifier) || $verifier === '') {
            return $this->oauthError('invalid_request', 'Parâmetros obrigatórios ausentes.');
        }

        /** @var McpOAuthClient|null $client */
        $client = McpOAuthClient::query()->where('client_id', $clientId)->first();
        if (! $client || ! $client->verifySecret($clientSecret)) {
            return $this->oauthError('invalid_client', 'Cliente OAuth inválido.', 401);
        }

        /** @var McpOAuthCode|null $authCode */
        $authCode = McpOAuthCode::query()->with('user')
            ->where('code_hash', hash('sha256', $code))
            ->first();

        if (! $authCode
            || $authCode->used_at !== null
            || $authCode->expires_at->isPast()
            || $authCode->client_id !== $client->client_id
            || $authCode->redirect_uri !== $redirectUri
            || ! $authCode->user
            || ! $authCode->user->is_active) {
            return $this->oauthError('invalid_grant', 'Código de autorização inválido ou expirado.');
        }

        $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if ($authCode->code_challenge_method !== 'S256' || ! hash_equals($authCode->code_challenge, $expectedChallenge)) {
            return $this->oauthError('invalid_grant', 'Validação PKCE (S256) falhou.');
        }

        $authCode->update(['used_at' => now()]);

        $issued = McpToken::generateOAuth($authCode->user, $client, [
            'name' => $client->name,
            'scopes' => $authCode->scopes,
            'max_history_months' => $authCode->max_history_months,
            'max_write_amount_cents' => $authCode->max_write_amount_cents,
            'max_writes_per_day' => $authCode->max_writes_per_day,
            'hide_notes' => $authCode->hide_notes,
            'instructions' => $authCode->instructions,
        ]);

        return $this->tokenResponse(
            $issued['access_token'],
            $issued['refresh_token'],
            $issued['expires_in'],
            $issued['token'],
        );
    }

    private function handleRefreshToken(Request $request): JsonResponse
    {
        [$clientId, $clientSecret] = $this->extractClientCredentials($request);
        $refreshToken = $request->input('refresh_token');

        if (! is_string($refreshToken) || $refreshToken === '') {
            return $this->oauthError('invalid_request', 'Parâmetro refresh_token é obrigatório.');
        }

        /** @var McpToken|null $token */
        $token = McpToken::withoutGlobalScope('user')
            ->active()
            ->with('user')
            ->where('refresh_token_hash', hash('sha256', $refreshToken))
            ->first();

        if (! $token || ! $token->oauth_client_id || ! $token->user || ! $token->user->is_active) {
            return $this->oauthError('invalid_grant', 'Refresh token inválido ou revogado.');
        }

        if ($clientId !== null && $clientId !== '' && $clientId !== $token->oauth_client_id) {
            return $this->oauthError('invalid_grant', 'Refresh token não pertence a este cliente.');
        }

        /** @var McpOAuthClient|null $client */
        $client = McpOAuthClient::query()->where('client_id', $token->oauth_client_id)->first();
        if (! $client || ! $client->verifySecret($clientSecret)) {
            return $this->oauthError('invalid_client', 'Cliente OAuth inválido.', 401);
        }

        $rotated = $token->rotateOAuthTokens();

        return $this->tokenResponse(
            $rotated['access_token'],
            $rotated['refresh_token'],
            $rotated['expires_in'],
            $token,
        );
    }

    /** @return array{0: string|null, 1: string|null} */
    private function extractClientCredentials(Request $request): array
    {
        $basicUser = $request->getUser();
        $basicPassword = $request->getPassword();

        $clientId = $basicUser ?: ($request->input('client_id'));
        $clientSecret = $basicPassword ?: ($request->input('client_secret'));

        return [
            is_string($clientId) ? $clientId : null,
            is_string($clientSecret) ? $clientSecret : null,
        ];
    }

    private function isValidRedirectUri(string $uri): bool
    {
        $parts = parse_url($uri);
        if (! is_array($parts) || ! isset($parts['scheme']) || $parts['scheme'] === '') {
            return false;
        }

        $scheme = strtolower($parts['scheme']);

        return ! in_array($scheme, ['javascript', 'data', 'vbscript', 'file'], true);
    }

    private function tokenResponse(string $accessToken, string $refreshToken, int $expiresIn, McpToken $token): JsonResponse
    {
        $scope = $token->hasAnyWriteScope() ? 'mcp:read mcp:write' : 'mcp:read';

        $response = $this->json([
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $expiresIn,
            'refresh_token' => $refreshToken,
            'scope' => $scope,
        ]);

        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    private function oauthError(string $error, string $description, int $status = 400): JsonResponse
    {
        $response = $this->json([
            'error' => $error,
            'error_description' => $description,
        ], $status);

        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = response()->json($data, $status);

        foreach (AuthenticateMcpToken::CORS_HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
