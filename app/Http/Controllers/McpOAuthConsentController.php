<?php

namespace App\Http\Controllers;

use App\Models\McpOAuthClient;
use App\Models\McpOAuthCode;
use App\Models\McpToken;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Tela de consentimento OAuth 2.1 (protegida pelo login do Fortify).
 * Permite ao usuário escolher módulos, período, privacidade e instruções antes de autorizar.
 */
class McpOAuthConsentController extends Controller
{
    public function show(Request $request): View|RedirectResponse|Response
    {
        $clientId = $request->query('client_id');
        $redirectUri = $request->query('redirect_uri');
        $state = $request->query('state');

        /** @var McpOAuthClient|null $client */
        $client = is_string($clientId) ? McpOAuthClient::query()->where('client_id', $clientId)->first() : null;

        if (! $client || ! is_string($redirectUri) || ! $client->hasRedirectUri($redirectUri)) {
            return response()->view('oauth.error', [
                'message' => 'Cliente ou endereço de retorno (redirect_uri) inválido ou não registrado.',
            ], 400);
        }

        $responseType = $request->query('response_type');
        $challenge = $request->query('code_challenge');
        $challengeMethod = $request->query('code_challenge_method', 'S256');

        if ($responseType !== 'code' || ! is_string($challenge) || $challenge === '' || $challengeMethod !== 'S256') {
            return $this->redirectWith($redirectUri, array_filter([
                'error' => 'invalid_request',
                'error_description' => 'Apenas response_type=code com PKCE S256 é suportado.',
                'state' => is_string($state) ? $state : null,
            ]));
        }

        /** @var User $user */
        $user = Auth::user();

        return view('oauth.authorize', [
            'client' => $client,
            'user' => $user,
            'redirectUri' => $redirectUri,
            'state' => is_string($state) ? $state : '',
            'codeChallenge' => $challenge,
            'codeChallengeMethod' => 'S256',
            'resource' => is_string($request->query('resource')) ? $request->query('resource') : '',
            'scopeOptions' => McpToken::SCOPES,
            'writeScopeOptions' => McpToken::WRITE_SCOPES,
            'historyOptions' => McpToken::HISTORY_OPTIONS,
            'writeAmountOptions' => McpToken::WRITE_AMOUNT_OPTIONS,
            'writeDailyOptions' => McpToken::WRITE_DAILY_OPTIONS,
        ]);
    }

    public function approve(Request $request): RedirectResponse|Response
    {
        $clientId = $request->input('client_id');
        $redirectUri = $request->input('redirect_uri');
        $state = $request->input('state');

        /** @var McpOAuthClient|null $client */
        $client = is_string($clientId) ? McpOAuthClient::query()->where('client_id', $clientId)->first() : null;

        if (! $client || ! is_string($redirectUri) || ! $client->hasRedirectUri($redirectUri)) {
            return response()->view('oauth.error', [
                'message' => 'Cliente ou endereço de retorno (redirect_uri) inválido ou não registrado.',
            ], 400);
        }

        if ($request->input('decision') !== 'approve') {
            return $this->redirectWith($redirectUri, array_filter([
                'error' => 'access_denied',
                'error_description' => 'Autorização recusada pelo usuário.',
                'state' => is_string($state) && $state !== '' ? $state : null,
            ]));
        }

        $validated = $request->validate([
            'code_challenge' => ['required', 'string', 'max:128'],
            'code_challenge_method' => ['required', 'in:S256'],
            'resource' => ['nullable', 'string', 'max:255'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(McpToken::allScopeKeys())],
            'max_history_months' => ['nullable', Rule::in(array_keys(McpToken::HISTORY_OPTIONS))],
            'max_write_amount_cents' => ['nullable', Rule::in(array_keys(McpToken::WRITE_AMOUNT_OPTIONS))],
            'max_writes_per_day' => ['nullable', Rule::in(array_keys(McpToken::WRITE_DAILY_OPTIONS))],
            'hide_notes' => ['nullable', 'boolean'],
            'instructions' => ['nullable', 'string', 'max:1000'],
        ], [
            'scopes.required' => 'Escolha pelo menos um módulo para liberar.',
            'scopes.min' => 'Escolha pelo menos um módulo para liberar.',
        ]);

        /** @var User $user */
        $user = Auth::user();
        $plainCode = 'fn_code_'.Str::random(48);

        $months = isset($validated['max_history_months']) && $validated['max_history_months'] !== ''
            ? (int) $validated['max_history_months']
            : null;

        $scopes = array_values(array_unique($validated['scopes']));
        $hasWrite = array_intersect($scopes, array_keys(McpToken::WRITE_SCOPES)) !== [];

        $maxWriteAmount = $hasWrite
            ? McpToken::clampWriteAmount(isset($validated['max_write_amount_cents']) && $validated['max_write_amount_cents'] !== '' ? (int) $validated['max_write_amount_cents'] : null)
            : null;

        $maxWritesPerDay = $hasWrite
            ? McpToken::clampWritesPerDay(isset($validated['max_writes_per_day']) && $validated['max_writes_per_day'] !== '' ? (int) $validated['max_writes_per_day'] : null)
            : null;

        $instructions = isset($validated['instructions']) && trim($validated['instructions']) !== ''
            ? trim($validated['instructions'])
            : null;

        McpOAuthCode::query()->create([
            'code_hash' => hash('sha256', $plainCode),
            'client_id' => $client->client_id,
            'user_id' => $user->id,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $validated['code_challenge'],
            'code_challenge_method' => 'S256',
            'resource' => isset($validated['resource']) && $validated['resource'] !== '' ? $validated['resource'] : null,
            'scopes' => $scopes,
            'max_history_months' => $months,
            'max_write_amount_cents' => $maxWriteAmount,
            'max_writes_per_day' => $maxWritesPerDay,
            'hide_notes' => (bool) ($validated['hide_notes'] ?? false),
            'instructions' => $instructions,
            'expires_at' => now()->addMinutes(5),
        ]);

        return $this->redirectWith($redirectUri, array_filter([
            'code' => $plainCode,
            'state' => is_string($state) && $state !== '' ? $state : null,
        ]));
    }

    /** @param array<string, string> $params */
    private function redirectWith(string $uri, array $params): RedirectResponse
    {
        $separator = str_contains($uri, '?') ? '&' : '?';

        return redirect()->away($uri.$separator.http_build_query($params));
    }
}
