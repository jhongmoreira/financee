<?php

use App\Livewire\McpTokens\Index as McpTokensIndex;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CreditCard;
use App\Models\InvestmentAsset;
use App\Models\InvestmentMovement;
use App\Models\InvestmentPortfolio;
use App\Models\Invoice;
use App\Models\McpToken;
use App\Models\Recurrence;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

function mcpCall(string $plainToken, string $method, array $params = [], mixed $id = 1)
{
    $payload = [
        'jsonrpc' => '2.0',
        'method' => $method,
        'params' => $params,
    ];
    if ($id !== null) {
        $payload['id'] = $id;
    }

    return test()->postJson('/mcp', $payload, [
        'Authorization' => 'Bearer '.$plainToken,
    ]);
}

function mcpToolData(string $plainToken, string $tool, array $args = []): array
{
    $response = mcpCall($plainToken, 'tools/call', [
        'name' => $tool,
        'arguments' => $args,
    ]);

    $response->assertOk();
    expect($response->json('result.isError'))->toBeFalse();

    return json_decode((string) $response->json('result.content.0.text'), true);
}

it('rejeita requisições sem token, com token inválido, revogado ou usuário inativo', function () {
    $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
        ->assertUnauthorized();

    expect((string) $response->headers->get('WWW-Authenticate'))
        ->toContain('Bearer realm="Financee MCP"')
        ->toContain('resource_metadata=');

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], [
        'Authorization' => 'Bearer fn_mcp_invalido',
    ])->assertUnauthorized();

    $user = User::factory()->create();
    $revoked = McpToken::generate($user, [
        'name' => 'Revogado',
        'scopes' => ['summary'],
    ]);
    $revoked['token']->update(['revoked_at' => now()]);

    mcpCall($revoked['plain'], 'ping')->assertUnauthorized();

    $inactive = User::factory()->create(['is_active' => false]);
    $inactiveToken = McpToken::generate($inactive, [
        'name' => 'Inativo',
        'scopes' => ['summary'],
    ]);

    mcpCall($inactiveToken['plain'], 'ping')->assertUnauthorized();
});

it('responde corretamente aos métodos HTTP do Streamable HTTP e CORS', function () {
    $user = User::factory()->create();
    $generated = McpToken::generate($user, ['name' => 'CLI', 'scopes' => ['summary']]);

    $this->options('/mcp')
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', '*');

    $this->get('/mcp', ['Authorization' => 'Bearer '.$generated['plain']])
        ->assertStatus(405)
        ->assertHeader('Allow', 'POST, DELETE, OPTIONS');

    $this->delete('/mcp', [], ['Authorization' => 'Bearer '.$generated['plain']])
        ->assertNoContent();

    mcpCall($generated['plain'], 'notifications/initialized', [], null)
        ->assertStatus(202);
});

it('executa initialize com instruções personalizadas, ping e filtra tools por escopo', function () {
    $user = User::factory()->create();
    $generated = McpToken::generate($user, [
        'name' => 'Claude Code',
        'scopes' => ['summary', 'accounts'],
        'instructions' => 'Meta: economizar R$ 2.000 por mês.',
    ]);

    $init = mcpCall($generated['plain'], 'initialize', [
        'protocolVersion' => '2025-06-18',
        'capabilities' => [],
        'clientInfo' => ['name' => 'test-client', 'version' => '1.0'],
    ])->assertOk();

    expect($init->json('result.protocolVersion'))->toBe('2025-06-18')
        ->and($init->json('result.serverInfo.name'))->toBe('financee')
        ->and($init->json('result.instructions'))->toContain('SOMENTE LEITURA')
        ->and($init->json('result.instructions'))->toContain('Meta: economizar R$ 2.000 por mês.');

    mcpCall($generated['plain'], 'ping')->assertOk()->assertJsonPath('id', 1);

    $tools = mcpCall($generated['plain'], 'tools/list')->assertOk()->json('result.tools');
    $names = array_column($tools, 'name');

    expect($names)->toBe(['get_month_summary', 'list_accounts']);
    foreach ($tools as $tool) {
        expect($tool['annotations']['readOnlyHint'])->toBeTrue()
            ->and($tool['annotations']['destructiveHint'])->toBeFalse();
    }

    // Bloqueia chamada de tool fora do escopo do token
    $blocked = mcpCall($generated['plain'], 'tools/call', [
        'name' => 'search_transactions',
        'arguments' => [],
    ])->assertOk();

    expect($blocked->json('error.code'))->toBe(-32003);
});

it('isola completamente os dados entre usuários diferentes', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    Auth::setUser($userA);
    Account::query()->create(['name' => 'Conta Alice', 'type' => 'checking', 'initial_balance' => 150000, 'color' => '#2563eb', 'include_in_total' => true]);
    $tokenA = McpToken::generate($userA, ['name' => 'Alice', 'scopes' => ['accounts']]);

    Auth::setUser($userB);
    Account::query()->create(['name' => 'Conta Bob', 'type' => 'checking', 'initial_balance' => 999900, 'color' => '#10b981', 'include_in_total' => true]);

    $data = mcpToolData($tokenA['plain'], 'list_accounts');

    expect($data['count'])->toBe(1)
        ->and($data['accounts'][0]['name'])->toBe('Conta Alice')
        ->and($data['accounts'][0]['balance']['brl'])->toEqual(1500);
});

it('respeita controles de privacidade (hide_notes e max_history_months)', function () {
    $user = User::factory()->create();
    Auth::setUser($user);

    $account = Account::query()->create(['name' => 'Nubank', 'type' => 'checking', 'initial_balance' => 0, 'color' => '#8b5cf6', 'include_in_total' => true]);
    $today = CarbonImmutable::today();

    Transaction::query()->create([
        'type' => 'expense',
        'description' => 'Mercado recente',
        'notes' => 'Nota secreta',
        'amount' => 12345,
        'date' => $today,
        'paid_at' => $today,
        'account_id' => $account->id,
    ]);

    Transaction::query()->create([
        'type' => 'expense',
        'description' => 'Gasto antigo',
        'notes' => 'Antiga',
        'amount' => 5000,
        'date' => $today->subMonthsNoOverflow(8),
        'paid_at' => $today->subMonthsNoOverflow(8),
        'account_id' => $account->id,
    ]);

    $generated = McpToken::generate($user, [
        'name' => 'Restrito',
        'scopes' => ['transactions', 'summary'],
        'max_history_months' => 3,
        'hide_notes' => true,
    ]);

    $list = mcpToolData($generated['plain'], 'search_transactions');
    expect($list['total'])->toBe(1)
        ->and($list['transactions'][0]['description'])->toBe('Mercado recente')
        ->and($list['transactions'][0])->not->toHaveKey('notes');

    $oldMonth = mcpCall($generated['plain'], 'tools/call', [
        'name' => 'get_month_summary',
        'arguments' => ['month' => $today->subMonthsNoOverflow(8)->format('Y-m')],
    ])->assertOk();

    expect($oldMonth->json('result.isError'))->toBeTrue();
});

it('não cria faturas no banco ao consultar cartões de crédito (estritamente somente leitura)', function () {
    $user = User::factory()->create();
    Auth::setUser($user);

    $account = Account::query()->create(['name' => 'Principal', 'type' => 'checking', 'initial_balance' => 500000, 'color' => '#2563eb', 'include_in_total' => true]);
    CreditCard::query()->create([
        'name' => 'Roxinho',
        'brand' => 'mastercard',
        'limit' => 300000,
        'closing_day' => 10,
        'due_day' => 17,
        'color' => '#8b5cf6',
        'payment_account_id' => $account->id,
    ]);

    expect(Invoice::withoutGlobalScope('user')->count())->toBe(0);

    $generated = McpToken::generate($user, ['name' => 'Cards', 'scopes' => ['cards']]);
    $cards = mcpToolData($generated['plain'], 'list_credit_cards');

    expect($cards['count'])->toBe(1)
        ->and($cards['cards'][0]['limit']['brl'])->toEqual(3000)
        ->and($cards['cards'][0]['used_limit']['brl'])->toEqual(0)
        ->and(Invoice::withoutGlobalScope('user')->count())->toBe(0);

    $invoices = mcpToolData($generated['plain'], 'list_card_invoices');
    expect($invoices['count'])->toBe(0)
        ->and(Invoice::withoutGlobalScope('user')->count())->toBe(0);
});

it('executa todas as tools de leitura com valores em reais', function () {
    $user = User::factory()->create();
    Auth::setUser($user);

    $today = CarbonImmutable::today();
    $account = Account::query()->create(['name' => 'Itaú', 'type' => 'checking', 'initial_balance' => 100000, 'color' => '#ea580c', 'include_in_total' => true]);
    $cat = Category::query()->create(['type' => 'expense', 'name' => 'Alimentação', 'icon' => 'tag', 'color' => '#ef4444']);
    $card = CreditCard::query()->create(['name' => 'Black', 'brand' => 'visa', 'limit' => 500000, 'closing_day' => 5, 'due_day' => 12, 'color' => '#111827', 'payment_account_id' => $account->id]);
    $invoice = app(InvoiceService::class)->currentInvoice($card);

    Transaction::query()->create([
        'type' => 'income', 'description' => 'Salário', 'amount' => 800000, 'date' => $today, 'paid_at' => $today, 'account_id' => $account->id,
    ]);
    Transaction::query()->create([
        'type' => 'expense', 'description' => 'Almoço', 'amount' => 4500, 'date' => $today, 'paid_at' => $today, 'account_id' => $account->id, 'category_id' => $cat->id,
    ]);
    Transaction::query()->create([
        'type' => 'expense', 'description' => 'Streaming', 'amount' => 5990, 'date' => $today, 'credit_card_id' => $card->id, 'invoice_id' => $invoice->id, 'category_id' => $cat->id,
    ]);

    Budget::query()->create(['category_id' => $cat->id, 'month' => null, 'amount' => 100000]);
    Recurrence::query()->create([
        'type' => 'expense', 'description' => 'Internet', 'amount' => 12000, 'category_id' => $cat->id,
        'account_id' => $account->id, 'frequency' => 'monthly', 'start_date' => $today, 'auto_mark_paid' => false,
    ]);

    $portfolio = InvestmentPortfolio::query()->create(['name' => 'Corretora', 'color' => '#2563eb']);
    $asset = InvestmentAsset::query()->create(['portfolio_id' => $portfolio->id, 'name' => 'Tesouro Selic', 'class' => 'treasury', 'current_value' => 1050000]);
    InvestmentMovement::query()->create(['asset_id' => $asset->id, 'type' => 'contribution', 'amount' => 1000000, 'date' => $today->subMonthsNoOverflow(2)]);

    $generated = McpToken::generate($user, ['name' => 'Full', 'scopes' => array_keys(McpToken::SCOPES)]);

    $summary = mcpToolData($generated['plain'], 'get_month_summary');
    expect($summary['income']['brl'])->toEqual(8000);

    expect(mcpToolData($generated['plain'], 'list_accounts')['count'])->toBe(1);
    expect(mcpToolData($generated['plain'], 'list_categories')['categories'][0]['name'])->toBe('Alimentação');
    expect(mcpToolData($generated['plain'], 'list_card_invoices', ['include_items' => true])['count'])->toBe(1);
    expect(mcpToolData($generated['plain'], 'get_budgets')['categories'][0]['budget']['brl'])->toEqual(1000);
    expect(mcpToolData($generated['plain'], 'get_forecast', ['months' => 3])['months_count'])->toBe(3);

    $investments = mcpToolData($generated['plain'], 'get_investments');
    expect($investments['totals']['current_value']['brl'])->toEqual(10500)
        ->and($investments['totals']['gain']['brl'])->toEqual(500);

    $report = mcpToolData($generated['plain'], 'get_spending_report', ['preset' => 'this_month']);
    expect($report['by_category'])->not->toBeEmpty();

    $recurrences = mcpToolData($generated['plain'], 'list_recurrences');
    expect($recurrences['count'])->toBe(1)
        ->and($recurrences['monthly_expense_total']['brl'])->toEqual(120);
});

it('permite criar, editar e revogar tokens pela interface Livewire e exibe link em Mais', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get('/mais')
        ->assertOk()
        ->assertSee('Acesso para IA (MCP)');

    $this->get('/integracoes/mcp')
        ->assertOk()
        ->assertSee('Nenhum token criado');

    $component = Livewire::test(McpTokensIndex::class)
        ->call('create')
        ->set('name', 'Gemini CLI')
        ->set('selectedScopes', ['summary', 'accounts'])
        ->set('maxHistoryMonths', '6')
        ->set('hideNotes', true)
        ->set('instructions', 'Responda de forma objetiva.')
        ->call('save')
        ->assertHasNoErrors();

    $plain = $component->get('createdPlainToken');
    expect($plain)->toStartWith('fn_mcp_');

    $token = McpToken::query()->firstOrFail();
    expect($token->name)->toBe('Gemini CLI')
        ->and($token->scopes)->toBe(['summary', 'accounts'])
        ->and($token->max_history_months)->toBe(6)
        ->and($token->hide_notes)->toBeTrue()
        ->and($token->token_hash)->toBe(hash('sha256', $plain));

    $component->call('edit', $token->id)
        ->set('name', 'Gemini Atualizado')
        ->call('save')
        ->assertHasNoErrors();

    expect($token->fresh()->name)->toBe('Gemini Atualizado');

    $component->call('revoke', $token->id);
    expect($token->fresh()->revoked_at)->not->toBeNull();
});

it('expõe metadados de descoberta OAuth 2.1 (RFC 9728 / RFC 8414) com CORS', function () {
    foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $path) {
        $this->getJson($path)
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('resource', url('/mcp'))
            ->assertJsonPath('authorization_servers.0', url('/'));
    }

    foreach (['/.well-known/oauth-authorization-server', '/.well-known/openid-configuration'] as $path) {
        $this->getJson($path)
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'))
            ->assertJsonPath('token_endpoint', url('/oauth/token'))
            ->assertJsonPath('registration_endpoint', url('/oauth/register'))
            ->assertJsonPath('code_challenge_methods_supported', ['S256']);
    }
});

it('executa o fluxo completo OAuth 2.1 com DCR, PKCE S256, refresh e revogação', function () {
    // 1. Dynamic Client Registration (público e confidencial)
    $this->postJson('/oauth/register', [
        'client_name' => 'Malicioso',
        'redirect_uris' => ['javascript:alert(1)'],
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');

    $reg = $this->postJson('/oauth/register', [
        'client_name' => 'Muse Mobile',
        'redirect_uris' => ['https://muse.example/callback'],
        'token_endpoint_auth_method' => 'none',
    ])->assertStatus(201)->assertJsonPath('client_name', 'Muse Mobile');

    $clientId = (string) $reg->json('client_id');

    $conf = $this->postJson('/oauth/register', [
        'client_name' => 'Web Confidencial',
        'redirect_uris' => ['https://web.example/cb'],
        'token_endpoint_auth_method' => 'client_secret_post',
    ])->assertStatus(201);
    expect($conf->json('client_secret'))->toStartWith('fn_secret_');

    // 2. PKCE S256
    $verifier = 'v'.str_repeat('a', 48);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $query = http_build_query([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => 'https://muse.example/callback',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'state' => 'xyz123',
    ]);

    // Sem login, redireciona para /login
    $this->get('/oauth/authorize?'.$query)->assertRedirect('/login');

    // 3. Tela de consentimento autenticada (CSP sem form-action 'self')
    $user = User::factory()->create();
    $this->actingAs($user);

    $consent = $this->get('/oauth/authorize?'.$query)
        ->assertOk()
        ->assertSee('Muse Mobile')
        ->assertSee('Resumo do mês');

    expect((string) $consent->headers->get('Content-Security-Policy'))
        ->not->toContain("form-action 'self'");

    // Recusar devolve access_denied
    $this->post('/oauth/authorize', [
        'client_id' => $clientId,
        'redirect_uri' => 'https://muse.example/callback',
        'state' => 'xyz123',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'decision' => 'deny',
    ])->assertRedirectContains('error=access_denied')
        ->assertRedirectContains('state=xyz123');

    // Aprovar devolve code + state
    $approved = $this->post('/oauth/authorize', [
        'client_id' => $clientId,
        'redirect_uri' => 'https://muse.example/callback',
        'state' => 'xyz123',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'decision' => 'approve',
        'scopes' => ['summary', 'accounts'],
        'max_history_months' => '6',
        'hide_notes' => '1',
        'instructions' => 'Foco em economia.',
    ])->assertRedirect();

    $location = (string) $approved->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $cbParams);
    expect($cbParams['state'])->toBe('xyz123')
        ->and($cbParams['code'])->toStartWith('fn_code_');

    // 4. Troca com code_verifier errado falha
    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'code' => $cbParams['code'],
        'redirect_uri' => 'https://muse.example/callback',
        'code_verifier' => 'errado',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    // 5. Troca válida emite access_token + refresh_token
    $tokenRes = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'code' => $cbParams['code'],
        'redirect_uri' => 'https://muse.example/callback',
        'code_verifier' => $verifier,
    ])->assertOk()->assertJsonPath('token_type', 'Bearer');

    $accessToken = (string) $tokenRes->json('access_token');
    $refreshToken = (string) $tokenRes->json('refresh_token');

    // Reuso do código falha
    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'code' => $cbParams['code'],
        'redirect_uri' => 'https://muse.example/callback',
        'code_verifier' => $verifier,
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    // 6. Access token funciona no /mcp e respeita os escopos escolhidos
    $tools = mcpCall($accessToken, 'tools/list')->assertOk()->json('result.tools');
    expect(array_column($tools, 'name'))->toBe(['get_month_summary', 'list_accounts']);

    $init = mcpCall($accessToken, 'initialize', ['protocolVersion' => '2025-06-18'])->assertOk();
    expect($init->json('result.instructions'))->toContain('Foco em economia.');

    // 7. Refresh rotaciona tokens e invalida o access_token antigo
    $refreshed = $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $clientId,
        'refresh_token' => $refreshToken,
    ])->assertOk();

    $newAccessToken = (string) $refreshed->json('access_token');
    expect($newAccessToken)->not->toBe($accessToken);

    mcpCall($accessToken, 'ping')->assertUnauthorized();
    mcpCall($newAccessToken, 'ping')->assertOk();

    // 8. Token expirado é rejeitado
    $stored = McpToken::withoutGlobalScope('user')->where('oauth_client_id', $clientId)->firstOrFail();
    $stored->update(['expires_at' => now()->subMinute()]);
    mcpCall($newAccessToken, 'ping')->assertUnauthorized();

    $stored->update(['expires_at' => now()->addHour()]);
    mcpCall($newAccessToken, 'ping')->assertOk();

    // 9. Revogação (RFC 7009)
    $this->post('/oauth/revoke', ['token' => $newAccessToken])->assertOk();
    mcpCall($newAccessToken, 'ping')->assertUnauthorized();
});
