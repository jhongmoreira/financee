<?php

use App\Livewire\McpTokens\Index as McpTokensIndex;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CreditCard;
use App\Models\InstallmentPlan;
use App\Models\McpToken;
use App\Models\McpWriteLog;
use App\Models\Recurrence;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

function mcpWriteCall(string $plainToken, string $method, array $params = [], mixed $id = 1)
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => $id,
        'method' => $method,
        'params' => $params,
    ], [
        'Authorization' => 'Bearer '.$plainToken,
    ]);
}

function mcpWriteTool(string $plainToken, string $tool, array $args = []): array
{
    $response = mcpWriteCall($plainToken, 'tools/call', [
        'name' => $tool,
        'arguments' => $args,
    ]);

    $response->assertOk();
    expect($response->json('result.isError'))->toBeFalse();

    return json_decode((string) $response->json('result.content.0.text'), true);
}

function mcpWriteExpectError(string $plainToken, string $tool, array $args = []): string
{
    $response = mcpWriteCall($plainToken, 'tools/call', [
        'name' => $tool,
        'arguments' => $args,
    ]);

    $response->assertOk();
    expect($response->json('result.isError'))->toBeTrue();

    return (string) $response->json('result.content.0.text');
}

it('mantém tokens existentes somente leitura bloqueados para escrita e sem expor tools de escrita', function () {
    $user = User::factory()->create();
    $readOnly = McpToken::generate($user, [
        'name' => 'Token Antigo',
        'scopes' => array_keys(McpToken::SCOPES),
    ]);

    expect($readOnly['token']->hasAnyWriteScope())->toBeFalse()
        ->and($readOnly['token']->max_write_amount_cents)->toBeNull()
        ->and($readOnly['token']->max_writes_per_day)->toBeNull();

    $init = mcpWriteCall($readOnly['plain'], 'initialize', ['protocolVersion' => '2025-06-18'])->assertOk();
    expect($init->json('result.instructions'))->toContain('SOMENTE LEITURA');

    $tools = mcpWriteCall($readOnly['plain'], 'tools/list')->assertOk()->json('result.tools');
    $names = array_column($tools, 'name');

    expect($names)->not->toContain('create_transaction')
        ->and($names)->not->toContain('update_transaction')
        ->and($names)->not->toContain('set_transaction_paid')
        ->and($names)->not->toContain('create_category')
        ->and($names)->not->toContain('set_budget')
        ->and($names)->not->toContain('create_recurrence');

    $blocked = mcpWriteCall($readOnly['plain'], 'tools/call', [
        'name' => 'create_transaction',
        'arguments' => ['type' => 'expense', 'description' => 'Teste', 'amount_brl' => 10, 'account_id' => 1],
    ])->assertOk();

    expect($blocked->json('error.code'))->toBe(-32003);
});

it('expõe tools de escrita apenas para os escopos concedidos e com annotations corretas', function () {
    $user = User::factory()->create();
    $generated = McpToken::generate($user, [
        'name' => 'Escrita Parcial',
        'scopes' => ['summary', 'transactions:write', 'budgets:write'],
        'max_write_amount_cents' => 100000,
        'max_writes_per_day' => 10,
    ]);

    $init = mcpWriteCall($generated['plain'], 'initialize', ['protocolVersion' => '2025-06-18'])->assertOk();
    expect($init->json('result.instructions'))
        ->toContain('LEITURA e ESCRITA limitada')
        ->toContain('1.000,00')
        ->toContain('10 operações/dia')
        ->toContain('sem exclusões');

    $tools = mcpWriteCall($generated['plain'], 'tools/list')->assertOk()->json('result.tools');
    $names = array_column($tools, 'name');

    expect($names)->toContain('create_transaction', 'update_transaction', 'set_transaction_paid', 'set_budget')
        ->and($names)->not->toContain('create_category', 'create_recurrence');

    $byName = collect($tools)->keyBy('name');
    expect($byName['create_transaction']['annotations']['readOnlyHint'])->toBeFalse()
        ->and($byName['create_transaction']['annotations']['destructiveHint'])->toBeFalse()
        ->and($byName['create_transaction']['annotations']['idempotentHint'])->toBeFalse()
        ->and($byName['set_budget']['annotations']['idempotentHint'])->toBeTrue();
});

it('cria, edita e altera status de pagamento em conta e cartão respeitando regras de fatura', function () {
    $user = User::factory()->create();
    Auth::setUser($user);

    $today = CarbonImmutable::today();
    $account = Account::query()->create(['name' => 'Nubank', 'type' => 'checking', 'initial_balance' => 100000, 'color' => '#8b5cf6', 'include_in_total' => true]);
    $card = CreditCard::query()->create(['name' => 'Black', 'brand' => 'visa', 'limit' => 500000, 'closing_day' => 10, 'due_day' => 17, 'color' => '#111827', 'payment_account_id' => $account->id]);
    $food = Category::query()->create(['type' => 'expense', 'name' => 'Alimentação', 'icon' => 'tag', 'color' => '#ef4444']);

    $generated = McpToken::generate($user, [
        'name' => 'Writer',
        'scopes' => ['transactions:write'],
        'max_write_amount_cents' => 500000,
        'max_writes_per_day' => 20,
    ]);

    // 1. Lançamento em conta usando amount_brl
    $created = mcpWriteTool($generated['plain'], 'create_transaction', [
        'type' => 'expense',
        'description' => 'Padaria',
        'amount_brl' => 25.50,
        'date' => $today->toDateString(),
        'account_id' => $account->id,
        'category_id' => $food->id,
        'notes' => 'Café e pão',
    ]);

    expect($created['status'])->toBe('created')
        ->and($created['transaction']['amount']['cents'])->toBe(2550)
        ->and($created['transaction']['is_paid'])->toBeTrue()
        ->and($created['transaction']['account'])->toBe('Nubank')
        ->and($created['quota']['used_today'])->toBe(1)
        ->and($created['quota']['remaining_today'])->toBe(19);

    $txId = $created['transaction']['id'];

    // 2. Marcar como pendente e depois pago novamente
    $pending = mcpWriteTool($generated['plain'], 'set_transaction_paid', [
        'id' => $txId,
        'is_paid' => false,
    ]);
    expect($pending['transaction']['is_paid'])->toBeFalse();

    $paid = mcpWriteTool($generated['plain'], 'set_transaction_paid', [
        'id' => $txId,
        'is_paid' => true,
        'paid_at' => $today->toDateString(),
    ]);
    expect($paid['transaction']['is_paid'])->toBeTrue();

    // 3. Atualizar lançamento em conta
    $updated = mcpWriteTool($generated['plain'], 'update_transaction', [
        'id' => $txId,
        'description' => 'Padaria da Esquina',
        'amount_cents' => 3000,
    ]);
    expect($updated['transaction']['description'])->toBe('Padaria da Esquina')
        ->and($updated['transaction']['amount']['cents'])->toBe(3000);

    // 4. Compra no cartão no dia do fechamento (10) deve cair na fatura seguinte
    $closingDate = CarbonImmutable::create($today->year, $today->month, 10);
    $expectedInvoiceMonth = app(InvoiceService::class)->dueDateFor($card, $closingDate)->format('Y-m');

    $cardTx = mcpWriteTool($generated['plain'], 'create_transaction', [
        'type' => 'expense',
        'description' => 'Streaming',
        'amount_brl' => 59.90,
        'date' => $closingDate->toDateString(),
        'credit_card_id' => $card->id,
        'category_id' => $food->id,
        'is_paid' => true, // Deve ser ignorado em cartão
    ]);

    expect($cardTx['transaction']['is_paid'])->toBeFalse()
        ->and($cardTx['transaction']['paid_at'])->toBeNull()
        ->and($cardTx['transaction']['invoice_month'])->toBe($expectedInvoiceMonth);

    // Não permite marcar compra no cartão como paga diretamente
    $cardErr = mcpWriteExpectError($generated['plain'], 'set_transaction_paid', [
        'id' => $cardTx['transaction']['id'],
        'is_paid' => true,
    ]);
    expect($cardErr)->toContain('pagamento da fatura');

    // Auditoria gravada corretamente
    expect(McpWriteLog::query()->where('mcp_token_id', $generated['token']->id)->count())->toBe(5);
});

it('bloqueia acesso entre usuários e protege registros sensíveis (ajustes, parcelas, arquivados)', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    Auth::setUser($userB);
    $bobAccount = Account::query()->create(['name' => 'Conta Bob', 'type' => 'checking', 'initial_balance' => 100000, 'color' => '#10b981', 'include_in_total' => true]);
    $bobCategory = Category::query()->create(['type' => 'expense', 'name' => 'Bob Cat', 'icon' => 'tag', 'color' => '#10b981']);
    $bobTx = Transaction::query()->create([
        'type' => 'expense', 'description' => 'Gasto Bob', 'amount' => 5000, 'date' => CarbonImmutable::today(), 'paid_at' => CarbonImmutable::today(), 'account_id' => $bobAccount->id,
    ]);

    Auth::setUser($userA);
    $aliceAccount = Account::query()->create(['name' => 'Conta Alice', 'type' => 'checking', 'initial_balance' => 100000, 'color' => '#2563eb', 'include_in_total' => true]);
    $archivedAccount = Account::query()->create(['name' => 'Antiga', 'type' => 'checking', 'initial_balance' => 0, 'color' => '#64748b', 'include_in_total' => false, 'archived_at' => now()]);
    $incomeCategory = Category::query()->create(['type' => 'income', 'name' => 'Salário', 'icon' => 'tag', 'color' => '#10b981']);
    $adjustment = Transaction::query()->create([
        'type' => 'income', 'description' => 'Ajuste de saldo', 'amount' => 1000, 'date' => CarbonImmutable::today(), 'paid_at' => CarbonImmutable::today(), 'account_id' => $aliceAccount->id, 'is_adjustment' => true,
    ]);
    $plan = InstallmentPlan::query()->create([
        'description' => 'Notebook', 'total_amount' => 300000, 'installments' => 3, 'first_date' => CarbonImmutable::today(), 'account_id' => $aliceAccount->id,
    ]);
    $installment = Transaction::query()->create([
        'type' => 'expense', 'description' => 'Notebook', 'amount' => 100000, 'date' => CarbonImmutable::today(), 'account_id' => $aliceAccount->id, 'installment_plan_id' => $plan->id, 'installment_number' => 1, 'installment_total' => 3,
    ]);

    $aliceToken = McpToken::generate($userA, [
        'name' => 'Alice Writer',
        'scopes' => array_keys(McpToken::WRITE_SCOPES),
    ]);

    // Cross-tenant bloqueado
    expect(mcpWriteExpectError($aliceToken['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Invasão', 'amount_brl' => 10, 'account_id' => $bobAccount->id,
    ]))->toContain('Conta não encontrada');

    expect(mcpWriteExpectError($aliceToken['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Invasão', 'amount_brl' => 10, 'account_id' => $aliceAccount->id, 'category_id' => $bobCategory->id,
    ]))->toContain('Categoria não encontrada');

    expect(mcpWriteExpectError($aliceToken['plain'], 'update_transaction', [
        'id' => $bobTx->id, 'description' => 'Hack',
    ]))->toContain('Lançamento não encontrado');

    // Conta arquivada bloqueada
    expect(mcpWriteExpectError($aliceToken['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Arquivada', 'amount_brl' => 10, 'account_id' => $archivedAccount->id,
    ]))->toContain('arquivada');

    // Categoria de tipo errado bloqueada
    expect(mcpWriteExpectError($aliceToken['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Tipo errado', 'amount_brl' => 10, 'account_id' => $aliceAccount->id, 'category_id' => $incomeCategory->id,
    ]))->toContain('tipo do lançamento');

    // Ajuste de saldo protegido
    expect(mcpWriteExpectError($aliceToken['plain'], 'update_transaction', [
        'id' => $adjustment->id, 'description' => 'Alterar ajuste',
    ]))->toContain('Ajustes de saldo');

    expect(mcpWriteExpectError($aliceToken['plain'], 'set_transaction_paid', [
        'id' => $adjustment->id, 'is_paid' => false,
    ]))->toContain('Ajustes de saldo');

    // Parcela: não pode alterar valor/data, mas pode alterar descrição
    expect(mcpWriteExpectError($aliceToken['plain'], 'update_transaction', [
        'id' => $installment->id, 'amount_brl' => 50,
    ]))->toContain('parcela');

    expect(mcpWriteExpectError($aliceToken['plain'], 'update_transaction', [
        'id' => $installment->id, 'date' => CarbonImmutable::today()->addDay()->toDateString(),
    ]))->toContain('parcela');

    $ok = mcpWriteTool($aliceToken['plain'], 'update_transaction', [
        'id' => $installment->id, 'description' => 'Notebook Trabalho',
    ]);
    expect($ok['transaction']['description'])->toBe('Notebook Trabalho');
});

it('aplica limites de valor, data, histórico, cota diária e rate limit por minuto', function () {
    $user = User::factory()->create();
    Auth::setUser($user);

    $account = Account::query()->create(['name' => 'Principal', 'type' => 'checking', 'initial_balance' => 1000000, 'color' => '#2563eb', 'include_in_total' => true]);
    $generated = McpToken::generate($user, [
        'name' => 'Limitado',
        'scopes' => ['transactions:write'],
        'max_history_months' => 3,
        'max_write_amount_cents' => 50000, // R$ 500,00
        'max_writes_per_day' => 2,
    ]);

    RateLimiter::clear("mcp-write:{$generated['token']->id}");

    // Valor acima do limite
    expect(mcpWriteExpectError($generated['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Caro demais', 'amount_brl' => 500.01, 'account_id' => $account->id,
    ]))->toContain('limite permitido');

    // Valor negativo / zero / ambos campos
    expect(mcpWriteExpectError($generated['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Zero', 'amount_brl' => 0, 'account_id' => $account->id,
    ]))->toContain('maior que zero');

    expect(mcpWriteExpectError($generated['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Conflito', 'amount_brl' => 10, 'amount_cents' => 1000, 'account_id' => $account->id,
    ]))->toContain('não ambos');

    // Data inválida de calendário
    expect(mcpWriteExpectError($generated['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Data falsa', 'amount_brl' => 10, 'date' => '2026-02-31', 'account_id' => $account->id,
    ]))->toContain('Data inválida');

    // Data fora do limite de histórico do token
    expect(mcpWriteExpectError($generated['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Antiga', 'amount_brl' => 10, 'date' => CarbonImmutable::today()->subMonthsNoOverflow(6)->toDateString(), 'account_id' => $account->id,
    ]))->toContain('limite de 3 meses');

    // Data futura acima de 1 ano
    expect(mcpWriteExpectError($generated['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Longe', 'amount_brl' => 10, 'date' => CarbonImmutable::today()->addYears(2)->toDateString(), 'account_id' => $account->id,
    ]))->toContain('1 ano no futuro');

    // Consome as 2 escritas diárias permitidas
    mcpWriteTool($generated['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Ok 1', 'amount_brl' => 10, 'account_id' => $account->id,
    ]);
    mcpWriteTool($generated['plain'], 'create_transaction', [
        'type' => 'expense', 'description' => 'Ok 2', 'amount_brl' => 20, 'account_id' => $account->id,
    ]);

    // 3ª escrita é bloqueada pela cota diária
    $quotaBlocked = mcpWriteCall($generated['plain'], 'tools/call', [
        'name' => 'create_transaction',
        'arguments' => ['type' => 'expense', 'description' => 'Ok 3', 'amount_brl' => 30, 'account_id' => $account->id],
    ])->assertOk();
    expect($quotaBlocked->json('error.code'))->toBe(-32029)
        ->and($quotaBlocked->json('error.message'))->toContain('Limite diário');

    // Rate limit por minuto
    $generated['token']->update(['max_writes_per_day' => 50]);
    for ($i = 0; $i < 10; $i++) {
        RateLimiter::hit("mcp-write:{$generated['token']->id}", 60);
    }
    $rateBlocked = mcpWriteCall($generated['plain'], 'tools/call', [
        'name' => 'create_transaction',
        'arguments' => ['type' => 'expense', 'description' => 'Rápido demais', 'amount_brl' => 10, 'account_id' => $account->id],
    ])->assertOk();
    expect($rateBlocked->json('error.code'))->toBe(-32029)
        ->and($rateBlocked->json('error.message'))->toContain('por minuto');
});

it('respeita hide_notes nas respostas de escrita', function () {
    $user = User::factory()->create();
    Auth::setUser($user);

    $account = Account::query()->create(['name' => 'Conta', 'type' => 'checking', 'initial_balance' => 0, 'color' => '#2563eb', 'include_in_total' => true]);
    $token = McpToken::generate($user, [
        'name' => 'Privado',
        'scopes' => ['transactions:write'],
        'hide_notes' => true,
    ]);

    $created = mcpWriteTool($token['plain'], 'create_transaction', [
        'type' => 'expense',
        'description' => 'Teste',
        'amount_brl' => 15,
        'account_id' => $account->id,
        'notes' => 'Segredo',
    ]);

    expect($created['transaction'])->not->toHaveKey('notes');
});

it('cria categorias (máx. 2 níveis), define orçamentos e cria lançamentos fixos', function () {
    $user = User::factory()->create();
    Auth::setUser($user);

    $account = Account::query()->create(['name' => 'Conta', 'type' => 'checking', 'initial_balance' => 0, 'color' => '#2563eb', 'include_in_total' => true]);
    $token = McpToken::generate($user, [
        'name' => 'Full Write',
        'scopes' => array_keys(McpToken::WRITE_SCOPES),
    ]);

    // Categoria + subcategoria
    $root = mcpWriteTool($token['plain'], 'create_category', [
        'type' => 'expense',
        'name' => 'Lazer',
        'color' => '#f59e0b',
    ]);
    $child = mcpWriteTool($token['plain'], 'create_category', [
        'type' => 'expense',
        'name' => 'Cinema',
        'parent_id' => $root['category']['id'],
    ]);

    expect($root['category']['name'])->toBe('Lazer')
        ->and($child['category']['parent_id'])->toBe($root['category']['id']);

    // Bloqueia duplicata (case-insensitive)
    expect(mcpWriteExpectError($token['plain'], 'create_category', [
        'type' => 'expense',
        'name' => 'lazer',
    ]))->toContain('Já existe');

    // Bloqueia 3º nível
    expect(mcpWriteExpectError($token['plain'], 'create_category', [
        'type' => 'expense',
        'name' => 'Pipoca',
        'parent_id' => $child['category']['id'],
    ]))->toContain('2 níveis');

    // Orçamento mensal + atualização idempotente
    $budget = mcpWriteTool($token['plain'], 'set_budget', [
        'category_id' => $root['category']['id'],
        'amount_brl' => 400,
        'month' => CarbonImmutable::today()->format('Y-m'),
    ]);
    expect($budget['budget']['amount']['cents'])->toBe(40000);

    $budget2 = mcpWriteTool($token['plain'], 'set_budget', [
        'category_id' => $root['category']['id'],
        'amount_brl' => 600,
        'month' => CarbonImmutable::today()->format('Y-m'),
    ]);
    expect($budget2['budget']['amount']['cents'])->toBe(60000)
        ->and(Budget::query()->count())->toBe(1);

    // Subcategoria não aceita orçamento
    expect(mcpWriteExpectError($token['plain'], 'set_budget', [
        'category_id' => $child['category']['id'],
        'amount_brl' => 100,
    ]))->toContain('categoria principal');

    // Lançamento fixo materializa ocorrências
    $rec = mcpWriteTool($token['plain'], 'create_recurrence', [
        'type' => 'expense',
        'description' => 'Academia',
        'amount_brl' => 129.90,
        'frequency' => 'monthly',
        'start_date' => CarbonImmutable::today()->toDateString(),
        'account_id' => $account->id,
        'category_id' => $root['category']['id'],
        'auto_mark_paid' => true,
    ]);

    expect($rec['recurrence']['description'])->toBe('Academia')
        ->and(Recurrence::query()->count())->toBe(1)
        ->and(Transaction::query()->where('recurrence_id', $rec['recurrence']['id'])->count())->toBeGreaterThan(0);
});

it('permite habilitar escrita de forma opcional pela UI Livewire e pelo OAuth', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    // Livewire: create() começa somente leitura
    $component = Livewire::test(McpTokensIndex::class)->call('create');
    expect($component->get('selectedScopes'))->toBe(array_keys(McpToken::SCOPES));

    $component
        ->set('name', 'Assistente Escrita')
        ->set('selectedScopes', ['summary', 'transactions:write'])
        ->set('maxWriteAmountCents', '100000')
        ->set('maxWritesPerDay', '10')
        ->call('save')
        ->assertHasNoErrors();

    $token = McpToken::query()->firstOrFail();
    expect($token->hasAnyWriteScope())->toBeTrue()
        ->and($token->max_write_amount_cents)->toBe(100000)
        ->and($token->max_writes_per_day)->toBe(10);

    // OAuth metadata expõe mcp:read e mcp:write
    $this->getJson('/.well-known/oauth-protected-resource')
        ->assertOk()
        ->assertJsonPath('scopes_supported', ['mcp:read', 'mcp:write']);

    // OAuth fluxo com escrita
    $reg = $this->postJson('/oauth/register', [
        'client_name' => 'App Escrita',
        'redirect_uris' => ['https://app.example/cb'],
        'token_endpoint_auth_method' => 'none',
    ])->assertStatus(201);

    $clientId = (string) $reg->json('client_id');
    $verifier = 'v'.str_repeat('b', 48);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $this->get('/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => 'https://app.example/cb',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ]))->assertOk()->assertSee('Permissões de escrita (opcional)');

    $approved = $this->post('/oauth/authorize', [
        'client_id' => $clientId,
        'redirect_uri' => 'https://app.example/cb',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'decision' => 'approve',
        'scopes' => ['summary', 'transactions:write'],
        'max_write_amount_cents' => '50000',
        'max_writes_per_day' => '5',
    ])->assertRedirect();

    parse_str((string) parse_url((string) $approved->headers->get('Location'), PHP_URL_QUERY), $cbParams);

    $tokenRes = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'code' => $cbParams['code'],
        'redirect_uri' => 'https://app.example/cb',
        'code_verifier' => $verifier,
    ])->assertOk()->assertJsonPath('scope', 'mcp:read mcp:write');

    $oauthToken = McpToken::withoutGlobalScope('user')->where('oauth_client_id', $clientId)->firstOrFail();
    expect($oauthToken->max_write_amount_cents)->toBe(50000)
        ->and($oauthToken->max_writes_per_day)->toBe(5)
        ->and($tokenRes->json('access_token'))->toStartWith('fn_mcp_');
});
