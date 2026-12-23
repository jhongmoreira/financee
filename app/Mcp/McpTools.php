<?php

namespace App\Mcp;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CreditCard;
use App\Models\InvestmentAsset;
use App\Models\InvestmentPortfolio;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\McpToken;
use App\Models\McpWriteLog;
use App\Models\Recurrence;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Services\AccountBalanceService;
use App\Services\BudgetService;
use App\Services\ForecastService;
use App\Services\InvestmentService;
use App\Services\InvoiceService;
use App\Services\MonthSummary;
use App\Services\RecurrenceService;
use App\Services\ReportService;
use App\Support\Money;
use App\Support\Month;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Catálogo e execução das tools de leitura e escrita (opt-in com limites e auditoria) do servidor MCP.
 * Nenhuma tool executa exclusão definitiva de registros, contas ou cartões.
 */
class McpTools
{
    private const READ_ONLY_ANNOTATIONS = [
        'readOnlyHint' => true,
        'destructiveHint' => false,
        'idempotentHint' => true,
        'openWorldHint' => false,
    ];

    private const WRITE_ANNOTATIONS = [
        'readOnlyHint' => false,
        'destructiveHint' => false,
        'idempotentHint' => false,
        'openWorldHint' => false,
    ];

    private const IDEMPOTENT_WRITE_ANNOTATIONS = [
        'readOnlyHint' => false,
        'destructiveHint' => false,
        'idempotentHint' => true,
        'openWorldHint' => false,
    ];

    private const MAX_DESCRIPTION_LENGTH = 120;

    private const MAX_NOTES_LENGTH = 1000;

    private const MAX_CATEGORY_NAME_LENGTH = 60;

    /** @var array<string, string> tool_name => scope */
    private const TOOL_SCOPES = [
        // Leitura
        'get_month_summary' => 'summary',
        'list_accounts' => 'accounts',
        'search_transactions' => 'transactions',
        'list_transfers' => 'transactions',
        'list_categories' => 'transactions',
        'list_credit_cards' => 'cards',
        'list_card_invoices' => 'cards',
        'get_budgets' => 'budgets',
        'get_forecast' => 'forecast',
        'get_investments' => 'investments',
        'get_spending_report' => 'reports',
        'list_recurrences' => 'recurrences',
        // Escrita (opt-in explícito, sem exclusão)
        'create_transaction' => 'transactions:write',
        'update_transaction' => 'transactions:write',
        'set_transaction_paid' => 'transactions:write',
        'create_transfer' => 'transactions:write',
        'adjust_account_balance' => 'transactions:write',
        'create_category' => 'categories:write',
        'set_budget' => 'budgets:write',
        'create_recurrence' => 'recurrences:write',
    ];

    /** @var list<string> */
    private const WRITE_TOOLS = [
        'create_transaction',
        'update_transaction',
        'set_transaction_paid',
        'create_transfer',
        'adjust_account_balance',
        'create_category',
        'set_budget',
        'create_recurrence',
    ];

    public function __construct(
        private MonthSummary $summary,
        private AccountBalanceService $balances,
        private InvoiceService $invoices,
        private BudgetService $budgets,
        private ForecastService $forecast,
        private InvestmentService $investments,
        private ReportService $reports,
        private RecurrenceService $recurrences,
    ) {}

    public function scopeFor(string $name): ?string
    {
        return self::TOOL_SCOPES[$name] ?? null;
    }

    public function isWriteTool(string $name): bool
    {
        return in_array($name, self::WRITE_TOOLS, true);
    }

    /** @return list<array<string, mixed>> */
    public function definitionsFor(McpToken $token): array
    {
        $all = [
            $this->def(
                'get_month_summary',
                'Resumo financeiro do mês: receitas, despesas (efetivadas e previstas), balanço do mês, saldo geral atual e saldo previsto no fim do mês.',
                [
                    'month' => ['type' => 'string', 'description' => 'Mês no formato YYYY-MM (padrão: mês atual).'],
                ],
            ),
            $this->def(
                'list_accounts',
                'Lista as contas financeiras (banco, poupança, carteira) e seus saldos atuais efetivados.',
                [
                    'include_archived' => ['type' => 'boolean', 'description' => 'Incluir contas arquivadas (padrão: false).'],
                ],
            ),
            $this->def(
                'search_transactions',
                'Busca e lista lançamentos (receitas e despesas em conta ou cartão) com filtros e paginação.',
                [
                    'month' => ['type' => 'string', 'description' => 'Mês de referência YYYY-MM (cartão usa o mês de vencimento da fatura).'],
                    'start_date' => ['type' => 'string', 'description' => 'Data inicial YYYY-MM-DD (data efetiva do lançamento).'],
                    'end_date' => ['type' => 'string', 'description' => 'Data final YYYY-MM-DD (data efetiva do lançamento).'],
                    'type' => ['type' => 'string', 'enum' => ['expense', 'income'], 'description' => 'Filtrar por tipo.'],
                    'status' => ['type' => 'string', 'enum' => ['paid', 'pending', 'all'], 'description' => 'Status de efetivação (padrão: all).'],
                    'account_id' => ['type' => 'integer', 'description' => 'Filtrar por ID da conta.'],
                    'credit_card_id' => ['type' => 'integer', 'description' => 'Filtrar por ID do cartão de crédito.'],
                    'category_id' => ['type' => 'integer', 'description' => 'Filtrar por ID da categoria.'],
                    'search' => ['type' => 'string', 'description' => 'Texto para buscar na descrição.'],
                    'limit' => ['type' => 'integer', 'description' => 'Quantidade máxima de itens (1 a 100, padrão: 50).'],
                    'offset' => ['type' => 'integer', 'description' => 'Deslocamento para paginação (padrão: 0).'],
                ],
            ),
            $this->def(
                'list_transfers',
                'Lista as transferências entre contas próprias (não contam como receita nem despesa).',
                [
                    'month' => ['type' => 'string', 'description' => 'Mês da transferência YYYY-MM.'],
                    'account_id' => ['type' => 'integer', 'description' => 'Filtrar por ID da conta (origem ou destino).'],
                    'limit' => ['type' => 'integer', 'description' => 'Quantidade máxima de itens (1 a 100, padrão: 50).'],
                    'offset' => ['type' => 'integer', 'description' => 'Deslocamento para paginação (padrão: 0).'],
                ],
            ),
            $this->def(
                'list_categories',
                'Lista as categorias e subcategorias de receitas e despesas.',
                [
                    'type' => ['type' => 'string', 'enum' => ['expense', 'income'], 'description' => 'Filtrar por tipo.'],
                ],
            ),
            $this->def(
                'list_credit_cards',
                'Lista os cartões de crédito com limite total, limite utilizado e limite disponível.',
                [
                    'include_archived' => ['type' => 'boolean', 'description' => 'Incluir cartões arquivados (padrão: false).'],
                ],
            ),
            $this->def(
                'list_card_invoices',
                'Lista as faturas de cartão de crédito existentes com totais, status e opcionalmente os itens da fatura.',
                [
                    'credit_card_id' => ['type' => 'integer', 'description' => 'Filtrar por ID do cartão.'],
                    'month' => ['type' => 'string', 'description' => 'Mês de vencimento YYYY-MM.'],
                    'limit' => ['type' => 'integer', 'description' => 'Quantidade máxima de faturas (1 a 24, padrão: 12).'],
                    'include_items' => ['type' => 'boolean', 'description' => 'Incluir lançamentos de cada fatura (padrão: false).'],
                ],
            ),
            $this->def(
                'get_budgets',
                'Consulta os orçamentos mensais por categoria, quanto já foi gasto, percentual atingido e saldo restante.',
                [
                    'month' => ['type' => 'string', 'description' => 'Mês no formato YYYY-MM (padrão: mês atual).'],
                ],
            ),
            $this->def(
                'get_forecast',
                'Previsão de saldo geral mês a mês considerando receitas/despesas pendentes e faturas a pagar.',
                [
                    'months' => ['type' => 'integer', 'description' => 'Quantidade de meses à frente (1 a 24, padrão: 6).'],
                ],
            ),
            $this->def(
                'get_investments',
                'Lista carteiras e ativos de investimento com valor atual, total aportado e rentabilidade (saldo separado das contas).',
                [
                    'include_archived' => ['type' => 'boolean', 'description' => 'Incluir carteiras/ativos arquivados (padrão: false).'],
                ],
            ),
            $this->def(
                'get_spending_report',
                'Relatório de receitas ou despesas por categoria (com subcategorias e variação) e evolução mensal.',
                [
                    'preset' => ['type' => 'string', 'enum' => ['this_month', 'last_month', 'last_3', 'last_6', 'year', 'last_12', 'custom'], 'description' => 'Período predefinido (padrão: this_month).'],
                    'start_date' => ['type' => 'string', 'description' => 'Data inicial YYYY-MM-DD (quando preset=custom).'],
                    'end_date' => ['type' => 'string', 'description' => 'Data final YYYY-MM-DD (quando preset=custom).'],
                    'type' => ['type' => 'string', 'enum' => ['expense', 'income'], 'description' => 'Tipo do relatório por categoria (padrão: expense).'],
                    'regime' => ['type' => 'string', 'enum' => ['competencia', 'caixa'], 'description' => 'Regime contábil (padrão: competencia).'],
                ],
            ),
            $this->def(
                'list_recurrences',
                'Lista lançamentos fixos/recorrentes (salário, aluguel, assinaturas) e o total mensal comprometido.',
                [
                    'include_ended' => ['type' => 'boolean', 'description' => 'Incluir fixos já encerrados (padrão: false).'],
                ],
            ),
            $this->def(
                'create_transaction',
                'Cria um novo lançamento (despesa ou receita) em uma conta OU em um cartão de crédito (respeita fechamento/vencimento da fatura e limites do token).',
                [
                    'type' => ['type' => 'string', 'enum' => ['expense', 'income'], 'description' => 'Tipo do lançamento.'],
                    'description' => ['type' => 'string', 'description' => 'Descrição curta (1 a 120 caracteres).'],
                    'amount_brl' => ['type' => 'number', 'description' => 'Valor em reais (ex.: 45.90). Informe amount_brl OU amount_cents.'],
                    'amount_cents' => ['type' => 'integer', 'description' => 'Valor em centavos (ex.: 4590). Informe amount_brl OU amount_cents.'],
                    'date' => ['type' => 'string', 'description' => 'Data do lançamento YYYY-MM-DD (padrão: hoje).'],
                    'account_id' => ['type' => 'integer', 'description' => 'ID da conta ativa (obrigatório se não informar credit_card_id).'],
                    'credit_card_id' => ['type' => 'integer', 'description' => 'ID do cartão ativo (obrigatório se não informar account_id).'],
                    'category_id' => ['type' => 'integer', 'description' => 'ID da categoria ou subcategoria (mesmo tipo).'],
                    'is_paid' => ['type' => 'boolean', 'description' => 'Apenas para lançamentos em conta: efetivado/pago (padrão: true se data <= hoje).'],
                    'notes' => ['type' => 'string', 'description' => 'Observação opcional (máx. 1000 caracteres).'],
                ],
                ['type', 'description'],
                self::WRITE_ANNOTATIONS,
            ),
            $this->def(
                'update_transaction',
                'Edita um lançamento existente (não permite alterar ajustes de saldo, trocar conta/cartão ou alterar valor/data de parcelas).',
                [
                    'id' => ['type' => 'integer', 'description' => 'ID do lançamento.'],
                    'description' => ['type' => 'string', 'description' => 'Nova descrição (1 a 120 caracteres).'],
                    'amount_brl' => ['type' => 'number', 'description' => 'Novo valor em reais.'],
                    'amount_cents' => ['type' => 'integer', 'description' => 'Novo valor em centavos.'],
                    'date' => ['type' => 'string', 'description' => 'Nova data YYYY-MM-DD.'],
                    'category_id' => ['type' => ['integer', 'null'], 'description' => 'Novo ID de categoria (ou null para limpar).'],
                    'notes' => ['type' => ['string', 'null'], 'description' => 'Nova observação (ou null para limpar).'],
                ],
                ['id'],
                self::IDEMPOTENT_WRITE_ANNOTATIONS,
            ),
            $this->def(
                'set_transaction_paid',
                'Marca um lançamento em conta como pago/efetivado ou pendente. Compras no cartão são quitadas pelo pagamento da fatura.',
                [
                    'id' => ['type' => 'integer', 'description' => 'ID do lançamento em conta.'],
                    'is_paid' => ['type' => 'boolean', 'description' => 'true para efetivar/pagar, false para voltar a pendente.'],
                    'paid_at' => ['type' => 'string', 'description' => 'Data do pagamento YYYY-MM-DD (opcional quando is_paid=true; padrão: data do lançamento).'],
                ],
                ['id', 'is_paid'],
                self::IDEMPOTENT_WRITE_ANNOTATIONS,
            ),
            $this->def(
                'create_transfer',
                'Registra uma transferência entre duas contas do próprio usuário no Financee (não movimenta dinheiro no banco e não conta como receita nem despesa).',
                [
                    'from_account_id' => ['type' => 'integer', 'description' => 'ID da conta de origem (ativa).'],
                    'to_account_id' => ['type' => 'integer', 'description' => 'ID da conta de destino (ativa, diferente da origem).'],
                    'amount_brl' => ['type' => 'number', 'description' => 'Valor em reais (ex.: 150.00). Informe amount_brl OU amount_cents.'],
                    'amount_cents' => ['type' => 'integer', 'description' => 'Valor em centavos (ex.: 15000). Informe amount_brl OU amount_cents.'],
                    'date' => ['type' => 'string', 'description' => 'Data da transferência YYYY-MM-DD (padrão: hoje).'],
                    'description' => ['type' => 'string', 'description' => 'Descrição opcional (máx. 120 caracteres).'],
                    'is_paid' => ['type' => 'boolean', 'description' => 'Efetivada (padrão: true se data <= hoje).'],
                ],
                ['from_account_id', 'to_account_id'],
                self::WRITE_ANNOTATIONS,
            ),
            $this->def(
                'adjust_account_balance',
                'Ajusta o saldo atual de uma conta para bater com o saldo real do banco. Informe o SALDO FINAL desejado, não a diferença: o Financee cria hoje um lançamento de ajuste com a diferença (não conta como receita nem despesa). O limite de valor do token vale para a diferença.',
                [
                    'account_id' => ['type' => 'integer', 'description' => 'ID da conta ativa.'],
                    'balance_brl' => ['type' => 'number', 'description' => 'Saldo real em reais, pode ser zero ou negativo (ex.: 1234.56). Informe balance_brl OU balance_cents.'],
                    'balance_cents' => ['type' => 'integer', 'description' => 'Saldo real em centavos, pode ser zero ou negativo (ex.: 123456). Informe balance_brl OU balance_cents.'],
                ],
                ['account_id'],
                self::IDEMPOTENT_WRITE_ANNOTATIONS,
            ),
            $this->def(
                'create_category',
                'Cria uma categoria ou subcategoria (máx. 2 níveis) de receita ou despesa.',
                [
                    'type' => ['type' => 'string', 'enum' => ['expense', 'income'], 'description' => 'Tipo da categoria.'],
                    'name' => ['type' => 'string', 'description' => 'Nome da categoria (1 a 60 caracteres).'],
                    'parent_id' => ['type' => 'integer', 'description' => 'ID da categoria pai (opcional, para criar subcategoria).'],
                    'color' => ['type' => 'string', 'description' => 'Cor hexadecimal #RRGGBB (opcional).'],
                ],
                ['type', 'name'],
                self::WRITE_ANNOTATIONS,
            ),
            $this->def(
                'set_budget',
                'Define ou atualiza o orçamento mensal (ou padrão) de uma categoria principal de despesa.',
                [
                    'category_id' => ['type' => 'integer', 'description' => 'ID da categoria principal de despesa.'],
                    'amount_brl' => ['type' => 'number', 'description' => 'Valor do orçamento em reais.'],
                    'amount_cents' => ['type' => 'integer', 'description' => 'Valor do orçamento em centavos.'],
                    'month' => ['type' => 'string', 'description' => 'Mês YYYY-MM (omita para definir o orçamento padrão de todos os meses).'],
                ],
                ['category_id'],
                self::IDEMPOTENT_WRITE_ANNOTATIONS,
            ),
            $this->def(
                'create_recurrence',
                'Cria um lançamento fixo/recorrente (salário, aluguel, assinatura) em uma conta ou cartão.',
                [
                    'type' => ['type' => 'string', 'enum' => ['expense', 'income'], 'description' => 'Tipo do lançamento fixo.'],
                    'description' => ['type' => 'string', 'description' => 'Descrição curta (1 a 120 caracteres).'],
                    'amount_brl' => ['type' => 'number', 'description' => 'Valor em reais.'],
                    'amount_cents' => ['type' => 'integer', 'description' => 'Valor em centavos.'],
                    'frequency' => ['type' => 'string', 'enum' => array_keys(Recurrence::FREQUENCIES), 'description' => 'Frequência da recorrência.'],
                    'start_date' => ['type' => 'string', 'description' => 'Data inicial YYYY-MM-DD.'],
                    'end_date' => ['type' => 'string', 'description' => 'Data final YYYY-MM-DD (opcional).'],
                    'account_id' => ['type' => 'integer', 'description' => 'ID da conta ativa (ou informe credit_card_id).'],
                    'credit_card_id' => ['type' => 'integer', 'description' => 'ID do cartão ativo (ou informe account_id).'],
                    'category_id' => ['type' => 'integer', 'description' => 'ID da categoria (mesmo tipo).'],
                    'auto_mark_paid' => ['type' => 'boolean', 'description' => 'Efetivar automaticamente no dia (padrão: false).'],
                ],
                ['type', 'description', 'frequency', 'start_date'],
                self::WRITE_ANNOTATIONS,
            ),
        ];

        return array_values(array_filter(
            $all,
            fn (array $tool): bool => $token->hasScope(self::TOOL_SCOPES[$tool['name']]),
        ));
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function call(string $name, array $args, McpToken $token): array
    {
        return match ($name) {
            'get_month_summary' => $this->getMonthSummary($args, $token),
            'list_accounts' => $this->listAccounts($args),
            'search_transactions' => $this->searchTransactions($args, $token),
            'list_transfers' => $this->listTransfers($args, $token),
            'list_categories' => $this->listCategories($args),
            'list_credit_cards' => $this->listCreditCards($args),
            'list_card_invoices' => $this->listCardInvoices($args, $token),
            'get_budgets' => $this->getBudgets($args, $token),
            'get_forecast' => $this->getForecast($args),
            'get_investments' => $this->getInvestments($args),
            'get_spending_report' => $this->getSpendingReport($args, $token),
            'list_recurrences' => $this->listRecurrences($args),
            'create_transaction' => $this->createTransaction($args, $token),
            'create_transfer' => $this->createTransfer($args, $token),
            'adjust_account_balance' => $this->adjustAccountBalance($args, $token),
            'update_transaction' => $this->updateTransaction($args, $token),
            'set_transaction_paid' => $this->setTransactionPaid($args, $token),
            'create_category' => $this->createCategory($args, $token),
            'set_budget' => $this->setBudget($args, $token),
            'create_recurrence' => $this->createRecurrence($args, $token),
            default => throw new InvalidArgumentException("Tool desconhecida: {$name}"),
        };
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function getMonthSummary(array $args, McpToken $token): array
    {
        $month = $this->parseMonth($args['month'] ?? null);
        $this->enforceMinMonth($month, $token);

        $totals = $this->summary->totals($month);
        $currentTotal = $this->summary->currentTotal();
        $projectedTotal = $this->summary->projectedTotal($month);
        $openInvoices = $this->summary->openInvoicesDueBy($month->endOfMonth());

        return [
            'month' => Month::key($month),
            'label' => Month::label($month),
            'income' => $this->money($totals['income']),
            'income_paid' => $this->money($totals['income_paid']),
            'expense' => $this->money($totals['expense']),
            'expense_paid' => $this->money($totals['expense_paid']),
            'month_balance' => $this->money($totals['balance']),
            'current_total_balance' => $this->money($currentTotal),
            'projected_end_balance' => $this->money($projectedTotal),
            'open_invoices_due_by_end' => $this->money($openInvoices),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function listAccounts(array $args): array
    {
        $includeArchived = (bool) ($args['include_archived'] ?? false);
        $balances = $this->balances->current();

        $accounts = Account::query()
            ->with(['institution', 'category'])
            ->when(! $includeArchived, fn ($q) => $q->active())
            ->ordered()
            ->get();

        $totalIncluded = 0;
        $items = $accounts->map(function (Account $account) use ($balances, &$totalIncluded): array {
            $balance = (int) ($balances[$account->id] ?? $account->initial_balance);
            if ($account->include_in_total && ! $account->archived_at) {
                $totalIncluded += $balance;
            }

            return [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type,
                'type_label' => $account->typeLabel(),
                'institution' => $account->institution?->name,
                'group' => $account->category?->name,
                'balance' => $this->money($balance),
                'include_in_total' => $account->include_in_total,
                'archived' => $account->archived_at !== null,
            ];
        })->values()->all();

        return [
            'total_in_general_balance' => $this->money($totalIncluded),
            'count' => count($items),
            'accounts' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function searchTransactions(array $args, McpToken $token): array
    {
        $limit = max(1, min(100, (int) ($args['limit'] ?? 50)));
        $offset = max(0, (int) ($args['offset'] ?? 0));

        $query = Transaction::query()
            ->with(['category', 'account', 'creditCard', 'invoice'])
            ->withoutAdjustments();

        if (is_string($args['month'] ?? null) && $args['month'] !== '') {
            $month = $this->parseMonth($args['month']);
            $this->enforceMinMonth($month, $token);
            $query->inMonth($month);
        } else {
            $start = $this->parseDate($args['start_date'] ?? null);
            $end = $this->parseDate($args['end_date'] ?? null);
            $minDate = $token->minDate();

            if ($minDate !== null && ($start === null || $start->lessThan($minDate))) {
                $start = $minDate;
            }

            if ($start !== null && $end !== null) {
                $query->effectiveBetween($start, $end);
            } elseif ($start !== null) {
                $query->where(fn ($q) => $q
                    ->where(fn ($a) => $a->whereNull('credit_card_id')->where('date', '>=', $start->toDateString()))
                    ->orWhereHas('invoice', fn ($i) => $i->where('due_date', '>=', $start->toDateString())));
            } elseif ($end !== null) {
                $query->where(fn ($q) => $q
                    ->where(fn ($a) => $a->whereNull('credit_card_id')->where('date', '<=', $end->toDateString()))
                    ->orWhereHas('invoice', fn ($i) => $i->where('due_date', '<=', $end->toDateString())));
            }
        }

        if (in_array($args['type'] ?? null, ['expense', 'income'], true)) {
            $query->where('type', $args['type']);
        }

        $status = $args['status'] ?? 'all';
        if ($status === 'paid') {
            $query->whereNotNull('paid_at');
        } elseif ($status === 'pending') {
            $query->whereNull('paid_at');
        }

        if (isset($args['account_id']) && is_numeric($args['account_id'])) {
            $query->where('account_id', (int) $args['account_id']);
        }

        if (isset($args['credit_card_id']) && is_numeric($args['credit_card_id'])) {
            $query->where('credit_card_id', (int) $args['credit_card_id']);
        }

        if (isset($args['category_id']) && is_numeric($args['category_id'])) {
            $categoryId = (int) $args['category_id'];
            $childIds = Category::query()->where('parent_id', $categoryId)->pluck('id')->all();
            $query->whereIn('category_id', array_merge([$categoryId], $childIds));
        }

        if (is_string($args['search'] ?? null) && trim($args['search']) !== '') {
            $term = '%'.trim($args['search']).'%';
            $query->where('description', 'like', $term);
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('date')->orderByDesc('id')->offset($offset)->limit($limit)->get();

        $items = $rows->map(function (Transaction $t) use ($token): array {
            $item = [
                'id' => $t->id,
                'type' => $t->type,
                'description' => $t->description,
                'amount' => $this->money($t->amount),
                'date' => $t->date->toDateString(),
                'paid_at' => $t->paid_at?->toDateString(),
                'is_paid' => $t->paid_at !== null,
                'category' => $t->category?->name,
                'account' => $t->account?->name,
                'credit_card' => $t->creditCard?->name,
                'invoice_month' => $t->invoice?->reference_month,
                'installment' => $t->installmentLabel(),
                'is_recurring' => $t->recurrence_id !== null,
            ];

            if (! $token->hide_notes) {
                $item['notes'] = $t->notes;
            }

            return $item;
        })->values()->all();

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => ($offset + count($items)) < $total,
            'transactions' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function listCategories(array $args): array
    {
        $type = in_array($args['type'] ?? null, ['expense', 'income'], true) ? $args['type'] : null;

        $roots = Category::query()
            ->roots()
            ->with('children')
            ->when($type, fn ($q) => $q->ofType($type))
            ->orderBy('type')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return [
            'categories' => $roots->map(fn (Category $c): array => [
                'id' => $c->id,
                'name' => $c->name,
                'type' => $c->type,
                'color' => $c->color,
                'archived' => $c->archived_at !== null,
                'children' => $c->children->map(fn (Category $child): array => [
                    'id' => $child->id,
                    'name' => $child->name,
                    'color' => $child->color,
                    'archived' => $child->archived_at !== null,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function listCreditCards(array $args): array
    {
        $includeArchived = (bool) ($args['include_archived'] ?? false);
        $today = CarbonImmutable::today();

        $cards = CreditCard::query()
            ->with(['institution', 'paymentAccount'])
            ->when(! $includeArchived, fn ($q) => $q->active())
            ->ordered()
            ->get();

        // Cálculo estritamente somente leitura (não chama CreditCard::usedLimit() nem currentInvoice(),
        // pois esses métodos podem criar faturas novas no banco via firstOrCreate).
        $items = $cards->map(function (CreditCard $card) use ($today): array {
            $currentRef = $this->invoices->dueDateFor($card, $today)->format('Y-m');

            $purchases = (int) Transaction::query()
                ->where('credit_card_id', $card->id)
                ->where(fn ($q) => $q
                    ->whereNull('recurrence_id')
                    ->orWhere('date', '<=', $today->toDateString())
                    ->orWhereHas('invoice', fn ($i) => $i->where('reference_month', '<=', $currentRef)))
                ->selectRaw("COALESCE(SUM(CASE WHEN type = 'expense' THEN amount ELSE -amount END), 0) AS total")
                ->value('total');

            $payments = (int) InvoicePayment::query()
                ->whereIn('invoice_id', Invoice::query()->where('credit_card_id', $card->id)->select('id'))
                ->sum('amount');

            $used = max(0, $purchases - $payments);

            return [
                'id' => $card->id,
                'name' => $card->name,
                'brand' => $card->brandLabel(),
                'institution' => $card->institution?->name,
                'payment_account' => $card->paymentAccount?->name,
                'closing_day' => $card->closing_day,
                'due_day' => $card->due_day,
                'current_invoice_month' => $currentRef,
                'limit' => $this->money($card->limit),
                'used_limit' => $this->money($used),
                'available_limit' => $this->money($card->limit - $used),
                'archived' => $card->archived_at !== null,
            ];
        })->values()->all();

        return [
            'count' => count($items),
            'cards' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function listCardInvoices(array $args, McpToken $token): array
    {
        $limit = max(1, min(24, (int) ($args['limit'] ?? 12)));
        $includeItems = (bool) ($args['include_items'] ?? false);
        $minDate = $token->minDate();

        $query = Invoice::query()->with('creditCard');

        if (isset($args['credit_card_id']) && is_numeric($args['credit_card_id'])) {
            $query->where('credit_card_id', (int) $args['credit_card_id']);
        }

        if (is_string($args['month'] ?? null) && $args['month'] !== '') {
            $month = $this->parseMonth($args['month']);
            $this->enforceMinMonth($month, $token);
            $query->where('reference_month', Month::key($month));
        }

        if ($minDate !== null) {
            $query->where('due_date', '>=', $minDate->toDateString());
        }

        $invoices = $query->orderByDesc('due_date')->limit($limit)->get();
        $summaries = $this->invoices->summaries($invoices);

        $itemsByInvoice = [];
        if ($includeItems && $invoices->isNotEmpty()) {
            $transactions = Transaction::query()
                ->with('category')
                ->whereIn('invoice_id', $invoices->pluck('id'))
                ->orderBy('date')
                ->orderBy('id')
                ->get()
                ->groupBy('invoice_id');

            foreach ($transactions as $invoiceId => $group) {
                $itemsByInvoice[$invoiceId] = $group->map(function (Transaction $t) use ($token): array {
                    $row = [
                        'id' => $t->id,
                        'type' => $t->type,
                        'description' => $t->description,
                        'amount' => $this->money($t->amount),
                        'date' => $t->date->toDateString(),
                        'category' => $t->category?->name,
                        'installment' => $t->installmentLabel(),
                    ];
                    if (! $token->hide_notes) {
                        $row['notes'] = $t->notes;
                    }

                    return $row;
                })->values()->all();
            }
        }

        return [
            'count' => $invoices->count(),
            'invoices' => $invoices->map(function (Invoice $invoice) use ($summaries, $includeItems, $itemsByInvoice): array {
                $s = $summaries[$invoice->id];
                $row = [
                    'id' => $invoice->id,
                    'credit_card_id' => $invoice->credit_card_id,
                    'credit_card' => $invoice->creditCard?->name,
                    'reference_month' => $invoice->reference_month,
                    'closing_date' => $invoice->closing_date->toDateString(),
                    'due_date' => $invoice->due_date->toDateString(),
                    'status' => $s['status'],
                    'status_label' => $s['label'],
                    'purchases' => $this->money($s['purchases']),
                    'refunds' => $this->money($s['refunds']),
                    'carried_in' => $this->money($s['carried_in']),
                    'carried_out' => $this->money($s['carried_out']),
                    'total' => $this->money($s['total']),
                    'paid' => $this->money($s['paid']),
                    'remaining' => $this->money($s['remaining']),
                ];

                if ($includeItems) {
                    $row['items'] = $itemsByInvoice[$invoice->id] ?? [];
                }

                return $row;
            })->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function getBudgets(array $args, McpToken $token): array
    {
        $month = $this->parseMonth($args['month'] ?? null);
        $this->enforceMinMonth($month, $token);

        $rows = $this->budgets->forMonth($month);
        $totals = $this->budgets->totals($rows, $month);

        return [
            'month' => Month::key($month),
            'label' => Month::label($month),
            'totals' => [
                'budget' => $this->money($totals['budget']),
                'spent' => $this->money($totals['spent']),
                'remaining' => $this->money($totals['remaining']),
                'pct' => $totals['pct'],
                'available_per_day' => $this->money($totals['per_day']),
            ],
            'categories' => $rows->map(fn (array $row): array => [
                'category_id' => $row['category']->id,
                'category' => $row['category']->name,
                'budget' => $this->money($row['budget']),
                'spent' => $this->money($row['spent']),
                'paid' => $this->money($row['paid']),
                'remaining' => $this->money($row['remaining']),
                'pct' => $row['pct'],
                'is_default' => $row['is_default'],
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function getForecast(array $args): array
    {
        $count = max(1, min(24, (int) ($args['months'] ?? 6)));
        $months = $this->forecast->months($count);

        return [
            'months_count' => count($months),
            'months' => array_map(fn (array $m): array => [
                'month' => Month::key($m['month']),
                'label' => $m['label'],
                'start_balance' => $this->money($m['start']),
                'pending_income' => $this->money($m['income']),
                'pending_expense' => $this->money($m['expense']),
                'invoices_to_pay' => $this->money($m['invoices']),
                'end_balance' => $this->money($m['end']),
            ], $months),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function getInvestments(array $args): array
    {
        $includeArchived = (bool) ($args['include_archived'] ?? false);

        $portfolios = InvestmentPortfolio::query()
            ->with(['institution', 'assets'])
            ->when(! $includeArchived, fn ($q) => $q->active())
            ->orderBy('name')
            ->get();

        $allAssets = $portfolios->flatMap(fn (InvestmentPortfolio $p) => $includeArchived
            ? $p->assets
            : $p->assets->whereNull('archived_at'));

        $stats = $this->investments->stats($allAssets);
        $grand = $this->investments->sum($stats);

        return [
            'totals' => [
                'contributed' => $this->money($grand['contributed']),
                'invested' => $this->money($grand['invested']),
                'current_value' => $this->money($grand['current']),
                'gain' => $this->money($grand['gain']),
                'gain_pct' => $grand['pct'],
            ],
            'portfolios' => $portfolios->map(function (InvestmentPortfolio $p) use ($stats, $includeArchived): array {
                $assets = $includeArchived ? $p->assets : $p->assets->whereNull('archived_at');
                $portfolioStats = array_intersect_key($stats, array_flip($assets->pluck('id')->all()));
                $sum = $this->investments->sum($portfolioStats);

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'institution' => $p->institution?->name,
                    'current_value' => $this->money($sum['current']),
                    'gain' => $this->money($sum['gain']),
                    'gain_pct' => $sum['pct'],
                    'assets' => $assets->map(function (InvestmentAsset $a) use ($stats): array {
                        $s = $stats[$a->id];

                        return [
                            'id' => $a->id,
                            'name' => $a->name,
                            'ticker' => $a->ticker,
                            'class' => $a->class,
                            'class_label' => $a->classLabel(),
                            'rate_description' => $a->rate_description,
                            'maturity_date' => $a->maturity_date?->toDateString(),
                            'quantity' => $a->quantity,
                            'current_value' => $this->money($s['current']),
                            'current_value_at' => $a->current_value_at?->toDateString(),
                            'contributed' => $this->money($s['contributed']),
                            'withdrawn' => $this->money($s['withdrawn']),
                            'gain' => $this->money($s['gain']),
                            'gain_pct' => $s['pct'],
                        ];
                    })->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function getSpendingReport(array $args, McpToken $token): array
    {
        $preset = is_string($args['preset'] ?? null) ? $args['preset'] : 'this_month';
        $type = in_array($args['type'] ?? null, ['expense', 'income'], true) ? $args['type'] : 'expense';
        $regime = in_array($args['regime'] ?? null, ['competencia', 'caixa'], true) ? $args['regime'] : 'competencia';

        [$start, $end] = ReportService::presetRange(
            $preset,
            is_string($args['start_date'] ?? null) ? $args['start_date'] : null,
            is_string($args['end_date'] ?? null) ? $args['end_date'] : null,
        );

        $minDate = $token->minDate();
        if ($minDate !== null && $start->lessThan($minDate)) {
            $start = $minDate;
        }
        if ($end->lessThan($start)) {
            $end = $start->endOfMonth();
        }

        $categories = $this->reports->byCategory($type, $start, $end, $regime);
        $monthly = $this->reports->monthly($start, $end);

        return [
            'period' => [
                'preset' => $preset,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'type' => $type,
                'regime' => $regime,
            ],
            'by_category' => array_map(fn (array $row): array => [
                'category_id' => $row['id'],
                'name' => $row['name'],
                'total' => $this->money($row['total']),
                'pct' => $row['pct'],
                'previous' => $this->money($row['previous']),
                'change_pct' => $row['change'],
                'subcategories' => array_map(fn (array $child): array => [
                    'name' => $child['name'],
                    'total' => $this->money($child['total']),
                ], $row['children']),
            ], $categories),
            'monthly_evolution' => array_map(fn (array $m): array => [
                'month' => Month::key($m['month']),
                'label' => $m['label'],
                'income' => $this->money($m['income']),
                'expense' => $this->money($m['expense']),
                'balance' => $this->money($m['balance']),
            ], $monthly),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function listRecurrences(array $args): array
    {
        $includeEnded = (bool) ($args['include_ended'] ?? false);

        $rows = Recurrence::query()
            ->with(['category', 'account', 'creditCard'])
            ->when(! $includeEnded, fn ($q) => $q->active())
            ->orderBy('type')
            ->orderBy('description')
            ->get();

        $monthlyIncome = 0;
        $monthlyExpense = 0;

        $items = $rows->map(function (Recurrence $r) use (&$monthlyIncome, &$monthlyExpense): array {
            $monthly = $r->monthlyAmount();
            $isActive = $r->end_date === null || $r->end_date->greaterThanOrEqualTo(CarbonImmutable::today());
            if ($isActive) {
                if ($r->type === 'income') {
                    $monthlyIncome += $monthly;
                } else {
                    $monthlyExpense += $monthly;
                }
            }

            return [
                'id' => $r->id,
                'type' => $r->type,
                'description' => $r->description,
                'amount' => $this->money($r->amount),
                'monthly_equivalent' => $this->money($monthly),
                'frequency' => $r->frequency,
                'frequency_label' => $r->frequencyLabel(),
                'category' => $r->category?->name,
                'account' => $r->account?->name,
                'credit_card' => $r->creditCard?->name,
                'start_date' => $r->start_date->toDateString(),
                'end_date' => $r->end_date?->toDateString(),
                'auto_mark_paid' => $r->auto_mark_paid,
                'active' => $isActive,
            ];
        })->values()->all();

        return [
            'monthly_income_total' => $this->money($monthlyIncome),
            'monthly_expense_total' => $this->money($monthlyExpense),
            'count' => count($items),
            'recurrences' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function createTransaction(array $args, McpToken $token): array
    {
        $type = $args['type'] ?? null;
        if (! in_array($type, ['expense', 'income'], true)) {
            throw new InvalidArgumentException('Parâmetro "type" deve ser "expense" ou "income".');
        }

        $description = $this->cleanRequiredString($args['description'] ?? null, 'description', self::MAX_DESCRIPTION_LENGTH);
        $amount = $this->parseWriteAmount($args, $token);
        $date = $this->parseDate($args['date'] ?? null) ?? CarbonImmutable::today();
        $this->enforceWriteDateBounds($date, $token);

        $accountId = $this->optionalInt($args['account_id'] ?? null, 'account_id');
        $cardId = $this->optionalInt($args['credit_card_id'] ?? null, 'credit_card_id');

        if (($accountId === null) === ($cardId === null)) {
            throw new InvalidArgumentException('Informe exatamente um destino: account_id OU credit_card_id.');
        }

        $category = $this->resolveCategory($this->optionalInt($args['category_id'] ?? null, 'category_id'), $type);
        $notes = $this->cleanOptionalString($args['notes'] ?? null, 'notes', self::MAX_NOTES_LENGTH);

        $account = null;
        $card = null;

        if ($accountId !== null) {
            /** @var Account|null $account */
            $account = Account::query()->active()->find($accountId);
            if (! $account) {
                throw new InvalidArgumentException('Conta não encontrada ou arquivada.');
            }
        } else {
            /** @var CreditCard|null $card */
            $card = CreditCard::query()->active()->find($cardId);
            if (! $card) {
                throw new InvalidArgumentException('Cartão de crédito não encontrado ou arquivado.');
            }
        }

        $isPaid = null;
        if ($account !== null) {
            $isPaid = array_key_exists('is_paid', $args)
                ? (bool) $args['is_paid']
                : $date->lessThanOrEqualTo(CarbonImmutable::today());
        }

        $tx = DB::transaction(function () use ($type, $description, $notes, $amount, $date, $account, $card, $category, $isPaid, $token): Transaction {
            $invoiceId = null;
            if ($card !== null) {
                $invoice = $this->invoices->invoiceFor($card, $date);
                $invoiceId = $invoice->id;
            }

            /** @var Transaction $tx */
            $tx = Transaction::query()->create([
                'type' => $type,
                'description' => $description,
                'notes' => $notes,
                'amount' => $amount,
                'date' => $date,
                'paid_at' => $isPaid ? $date : null,
                'account_id' => $account?->id,
                'credit_card_id' => $card?->id,
                'invoice_id' => $invoiceId,
                'category_id' => $category?->id,
                'is_adjustment' => false,
            ]);

            $target = $card ? "cartão {$card->name}" : "conta {$account->name}";
            $this->logWrite($token, 'create_transaction', 'Transaction', $tx->id, $amount, "Criou {$description} (".Money::format($amount).") em {$target}");

            return $tx;
        });

        $tx->load(['category', 'account', 'creditCard', 'invoice']);

        return [
            'status' => 'created',
            'transaction' => $this->formatTransaction($tx, $token),
            'quota' => $this->quotaPayload($token),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function updateTransaction(array $args, McpToken $token): array
    {
        $id = $this->optionalInt($args['id'] ?? null, 'id');
        if ($id === null) {
            throw new InvalidArgumentException('Parâmetro "id" é obrigatório.');
        }

        /** @var Transaction|null $tx */
        $tx = Transaction::query()->with(['creditCard', 'account', 'category', 'invoice'])->find($id);
        if (! $tx) {
            throw new InvalidArgumentException('Lançamento não encontrado.');
        }

        if ($tx->is_adjustment) {
            throw new InvalidArgumentException('Ajustes de saldo não podem ser alterados via MCP.');
        }

        $changes = [];

        if (array_key_exists('description', $args)) {
            $changes['description'] = $this->cleanRequiredString($args['description'], 'description', self::MAX_DESCRIPTION_LENGTH);
        }

        if (array_key_exists('notes', $args)) {
            $changes['notes'] = $args['notes'] === null
                ? null
                : $this->cleanOptionalString($args['notes'], 'notes', self::MAX_NOTES_LENGTH);
        }

        if (array_key_exists('category_id', $args)) {
            if ($args['category_id'] === null) {
                $changes['category_id'] = null;
            } else {
                $category = $this->resolveCategory($this->optionalInt($args['category_id'], 'category_id'), $tx->type);
                $changes['category_id'] = $category?->id;
            }
        }

        $hasAmount = array_key_exists('amount_brl', $args) || array_key_exists('amount_cents', $args);
        if ($hasAmount) {
            if ($tx->installment_plan_id !== null) {
                throw new InvalidArgumentException('Não é permitido alterar o valor de uma parcela via MCP.');
            }
            $changes['amount'] = $this->parseWriteAmount($args, $token);
        }

        if (array_key_exists('date', $args)) {
            if ($tx->installment_plan_id !== null) {
                throw new InvalidArgumentException('Não é permitido alterar a data de uma parcela via MCP.');
            }
            $newDate = $this->parseDate($args['date']);
            if ($newDate === null) {
                throw new InvalidArgumentException('Informe uma data válida no formato YYYY-MM-DD.');
            }
            $this->enforceWriteDateBounds($newDate, $token);
            $changes['date'] = $newDate;
        }

        if ($changes === []) {
            throw new InvalidArgumentException('Informe pelo menos um campo para atualizar.');
        }

        DB::transaction(function () use ($tx, &$changes, $token): void {
            if (isset($changes['date']) && $tx->isCard() && $tx->creditCard !== null) {
                $invoice = $this->invoices->invoiceFor($tx->creditCard, $changes['date']);
                $changes['invoice_id'] = $invoice->id;
            }

            $tx->update($changes);

            $this->logWrite(
                $token,
                'update_transaction',
                'Transaction',
                $tx->id,
                (int) $tx->amount,
                "Editou {$tx->description} (campos: ".implode(', ', array_keys($changes)).')',
            );
        });

        $tx->load(['category', 'account', 'creditCard', 'invoice']);

        return [
            'status' => 'updated',
            'transaction' => $this->formatTransaction($tx, $token),
            'quota' => $this->quotaPayload($token),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function setTransactionPaid(array $args, McpToken $token): array
    {
        $id = $this->optionalInt($args['id'] ?? null, 'id');
        if ($id === null) {
            throw new InvalidArgumentException('Parâmetro "id" é obrigatório.');
        }

        if (! array_key_exists('is_paid', $args) || ! is_bool($args['is_paid'])) {
            throw new InvalidArgumentException('Parâmetro "is_paid" (boolean) é obrigatório.');
        }

        /** @var Transaction|null $tx */
        $tx = Transaction::query()->with(['category', 'account', 'creditCard', 'invoice'])->find($id);
        if (! $tx) {
            throw new InvalidArgumentException('Lançamento não encontrado.');
        }

        if ($tx->is_adjustment) {
            throw new InvalidArgumentException('Ajustes de saldo não podem ser alterados via MCP.');
        }

        if ($tx->isCard()) {
            throw new InvalidArgumentException('Compras no cartão são quitadas pelo pagamento da fatura.');
        }

        $isPaid = $args['is_paid'];
        $paidAt = null;

        if ($isPaid) {
            $paidAt = $this->parseDate($args['paid_at'] ?? null) ?? $tx->date;
            $this->enforceWriteDateBounds($paidAt, $token);
        }

        DB::transaction(function () use ($tx, $paidAt, $isPaid, $token): void {
            $tx->update(['paid_at' => $paidAt]);
            $label = $isPaid ? 'efetivado' : 'pendente';
            $this->logWrite($token, 'set_transaction_paid', 'Transaction', $tx->id, (int) $tx->amount, "Marcou {$tx->description} como {$label}");
        });

        return [
            'status' => 'updated',
            'transaction' => $this->formatTransaction($tx->fresh(['category', 'account', 'creditCard', 'invoice']) ?? $tx, $token),
            'quota' => $this->quotaPayload($token),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function createCategory(array $args, McpToken $token): array
    {
        $type = $args['type'] ?? null;
        if (! in_array($type, ['expense', 'income'], true)) {
            throw new InvalidArgumentException('Parâmetro "type" deve ser "expense" ou "income".');
        }

        $name = $this->cleanRequiredString($args['name'] ?? null, 'name', self::MAX_CATEGORY_NAME_LENGTH);
        $parentId = $this->optionalInt($args['parent_id'] ?? null, 'parent_id');

        if ($parentId !== null) {
            /** @var Category|null $parent */
            $parent = Category::query()->whereNull('archived_at')->find($parentId);
            if (! $parent) {
                throw new InvalidArgumentException('Categoria pai não encontrada ou arquivada.');
            }
            if ($parent->parent_id !== null) {
                throw new InvalidArgumentException('O Financee permite no máximo 2 níveis (categoria e subcategoria).');
            }
            if ($parent->type !== $type) {
                throw new InvalidArgumentException('A subcategoria deve ter o mesmo tipo da categoria pai.');
            }
        }

        $duplicate = Category::query()
            ->where('type', $type)
            ->where('parent_id', $parentId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->exists();

        if ($duplicate) {
            throw new InvalidArgumentException("Já existe uma categoria chamada \"{$name}\" nesse nível.");
        }

        $color = is_string($args['color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $args['color'])
            ? strtolower($args['color'])
            : ($type === 'income' ? '#10b981' : '#6366f1');

        $category = DB::transaction(function () use ($type, $name, $parentId, $color, $token): Category {
            /** @var Category $category */
            $category = Category::query()->create([
                'type' => $type,
                'name' => $name,
                'parent_id' => $parentId,
                'color' => $color,
                'icon' => 'tag',
            ]);

            $this->logWrite($token, 'create_category', 'Category', $category->id, null, "Criou categoria {$name}");

            return $category;
        });

        return [
            'status' => 'created',
            'category' => [
                'id' => $category->id,
                'name' => $category->name,
                'type' => $category->type,
                'parent_id' => $category->parent_id,
                'color' => $category->color,
            ],
            'quota' => $this->quotaPayload($token),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function setBudget(array $args, McpToken $token): array
    {
        $categoryId = $this->optionalInt($args['category_id'] ?? null, 'category_id');
        if ($categoryId === null) {
            throw new InvalidArgumentException('Parâmetro "category_id" é obrigatório.');
        }

        /** @var Category|null $category */
        $category = Category::query()->whereNull('archived_at')->find($categoryId);
        if (! $category || $category->type !== 'expense' || $category->parent_id !== null) {
            throw new InvalidArgumentException('Informe uma categoria principal de despesa ativa.');
        }

        $amount = $this->parseWriteAmount($args, $token);
        $monthKey = null;

        if (is_string($args['month'] ?? null) && $args['month'] !== '') {
            $month = $this->parseMonth($args['month']);
            $this->enforceMinMonth($month, $token);
            $monthKey = Month::key($month);
        }

        $budget = DB::transaction(function () use ($category, $monthKey, $amount, $token): Budget {
            /** @var Budget $budget */
            $budget = Budget::query()->updateOrCreate(
                ['category_id' => $category->id, 'month' => $monthKey],
                ['amount' => $amount],
            );

            $periodLabel = $monthKey ? "em {$monthKey}" : '(padrão)';
            $this->logWrite($token, 'set_budget', 'Budget', $budget->id, $amount, "Definiu orçamento de {$category->name} {$periodLabel}: ".Money::format($amount));

            return $budget;
        });

        return [
            'status' => 'saved',
            'budget' => [
                'id' => $budget->id,
                'category_id' => $category->id,
                'category' => $category->name,
                'month' => $monthKey,
                'is_default' => $monthKey === null,
                'amount' => $this->money($amount),
            ],
            'quota' => $this->quotaPayload($token),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function createRecurrence(array $args, McpToken $token): array
    {
        $type = $args['type'] ?? null;
        if (! in_array($type, ['expense', 'income'], true)) {
            throw new InvalidArgumentException('Parâmetro "type" deve ser "expense" ou "income".');
        }

        $description = $this->cleanRequiredString($args['description'] ?? null, 'description', self::MAX_DESCRIPTION_LENGTH);
        $amount = $this->parseWriteAmount($args, $token);

        $frequency = $args['frequency'] ?? null;
        if (! is_string($frequency) || ! array_key_exists($frequency, Recurrence::FREQUENCIES)) {
            throw new InvalidArgumentException('Frequência inválida. Opções: '.implode(', ', array_keys(Recurrence::FREQUENCIES)).'.');
        }

        $startDate = $this->parseDate($args['start_date'] ?? null);
        if ($startDate === null) {
            throw new InvalidArgumentException('Parâmetro "start_date" (YYYY-MM-DD) é obrigatório.');
        }
        $this->enforceWriteDateBounds($startDate, $token);

        $endDate = $this->parseDate($args['end_date'] ?? null);
        if ($endDate !== null && $endDate->lessThan($startDate)) {
            throw new InvalidArgumentException('A data final não pode ser anterior à data inicial.');
        }

        $accountId = $this->optionalInt($args['account_id'] ?? null, 'account_id');
        $cardId = $this->optionalInt($args['credit_card_id'] ?? null, 'credit_card_id');
        if (($accountId === null) === ($cardId === null)) {
            throw new InvalidArgumentException('Informe exatamente um destino: account_id OU credit_card_id.');
        }

        $account = $accountId !== null ? Account::query()->active()->find($accountId) : null;
        if ($accountId !== null && ! $account) {
            throw new InvalidArgumentException('Conta não encontrada ou arquivada.');
        }

        $card = $cardId !== null ? CreditCard::query()->active()->find($cardId) : null;
        if ($cardId !== null && ! $card) {
            throw new InvalidArgumentException('Cartão de crédito não encontrado ou arquivado.');
        }

        $category = $this->resolveCategory($this->optionalInt($args['category_id'] ?? null, 'category_id'), $type);
        $autoMarkPaid = $account !== null && (bool) ($args['auto_mark_paid'] ?? false);

        $recurrence = DB::transaction(function () use ($type, $description, $amount, $category, $account, $card, $frequency, $startDate, $endDate, $autoMarkPaid, $token): Recurrence {
            /** @var Recurrence $recurrence */
            $recurrence = Recurrence::query()->create([
                'type' => $type,
                'description' => $description,
                'amount' => $amount,
                'category_id' => $category?->id,
                'account_id' => $account?->id,
                'credit_card_id' => $card?->id,
                'frequency' => $frequency,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'auto_mark_paid' => $autoMarkPaid,
            ]);

            $this->recurrences->generate($recurrence);

            $this->logWrite($token, 'create_recurrence', 'Recurrence', $recurrence->id, $amount, "Criou fixo {$description} (".Money::format($amount).')');

            return $recurrence;
        });

        return [
            'status' => 'created',
            'recurrence' => [
                'id' => $recurrence->id,
                'type' => $recurrence->type,
                'description' => $recurrence->description,
                'amount' => $this->money($recurrence->amount),
                'frequency' => $recurrence->frequency,
                'frequency_label' => $recurrence->frequencyLabel(),
                'start_date' => $recurrence->start_date->toDateString(),
                'end_date' => $recurrence->end_date?->toDateString(),
                'category' => $category?->name,
                'account' => $account?->name,
                'credit_card' => $card?->name,
                'auto_mark_paid' => $recurrence->auto_mark_paid,
            ],
            'quota' => $this->quotaPayload($token),
        ];
    }

    /** @return array<string, mixed> */
    private function formatTransaction(Transaction $t, McpToken $token): array
    {
        $item = [
            'id' => $t->id,
            'type' => $t->type,
            'description' => $t->description,
            'amount' => $this->money($t->amount),
            'date' => $t->date->toDateString(),
            'paid_at' => $t->paid_at?->toDateString(),
            'is_paid' => $t->paid_at !== null,
            'category_id' => $t->category_id,
            'category' => $t->category?->name,
            'account_id' => $t->account_id,
            'account' => $t->account?->name,
            'credit_card_id' => $t->credit_card_id,
            'credit_card' => $t->creditCard?->name,
            'invoice_month' => $t->invoice?->reference_month,
            'installment' => $t->installmentLabel(),
            'is_recurring' => $t->recurrence_id !== null,
        ];

        if (! $token->hide_notes) {
            $item['notes'] = $t->notes;
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function listTransfers(array $args, McpToken $token): array
    {
        $limit = max(1, min(100, (int) ($args['limit'] ?? 50)));
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $accountId = $this->optionalInt($args['account_id'] ?? null, 'account_id');

        $query = Transfer::query()->with(['fromAccount', 'toAccount']);

        if (is_string($args['month'] ?? null) && $args['month'] !== '') {
            $month = $this->parseMonth($args['month']);
            $this->enforceMinMonth($month, $token);
            $query->whereBetween('date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()]);
        } elseif ($token->minDate() !== null) {
            $query->where('date', '>=', $token->minDate()->toDateString());
        }

        if ($accountId !== null) {
            $query->where(fn ($q) => $q->where('from_account_id', $accountId)->orWhere('to_account_id', $accountId));
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('date')->orderByDesc('id')->offset($offset)->limit($limit)->get();

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => $offset + $rows->count() < $total,
            'transfers' => $rows->map(fn (Transfer $t): array => $this->formatTransfer($t))->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function createTransfer(array $args, McpToken $token): array
    {
        $fromId = $this->optionalInt($args['from_account_id'] ?? null, 'from_account_id');
        $toId = $this->optionalInt($args['to_account_id'] ?? null, 'to_account_id');

        if ($fromId === null || $toId === null) {
            throw new InvalidArgumentException('Informe "from_account_id" (origem) e "to_account_id" (destino).');
        }

        if ($fromId === $toId) {
            throw new InvalidArgumentException('A conta de destino deve ser diferente da conta de origem.');
        }

        $amount = $this->parseWriteAmount($args, $token);
        $date = $this->parseDate($args['date'] ?? null) ?? CarbonImmutable::today();
        $this->enforceWriteDateBounds($date, $token);
        $description = $this->cleanOptionalString($args['description'] ?? null, 'description', self::MAX_DESCRIPTION_LENGTH);

        if (array_key_exists('is_paid', $args) && ! is_bool($args['is_paid'])) {
            throw new InvalidArgumentException('Parâmetro "is_paid" deve ser booleano.');
        }
        $isPaid = $args['is_paid'] ?? $date->lessThanOrEqualTo(CarbonImmutable::today());

        /** @var Account|null $from */
        $from = Account::query()->active()->find($fromId);
        /** @var Account|null $to */
        $to = Account::query()->active()->find($toId);
        if (! $from || ! $to) {
            throw new InvalidArgumentException(($from ? 'Conta de destino' : 'Conta de origem').' não encontrada ou arquivada.');
        }

        $transfer = DB::transaction(function () use ($from, $to, $amount, $date, $isPaid, $description, $token): Transfer {
            /** @var Transfer $transfer */
            $transfer = Transfer::query()->create([
                'from_account_id' => $from->id,
                'to_account_id' => $to->id,
                'amount' => $amount,
                'date' => $date,
                'paid_at' => $isPaid ? $date : null,
                'description' => $description,
            ]);

            $this->logWrite($token, 'create_transfer', 'Transfer', $transfer->id, $amount, 'Transferiu '.Money::format($amount)." de {$from->name} para {$to->name}");

            return $transfer;
        });

        return [
            'status' => 'created',
            'transfer' => $this->formatTransfer($transfer),
            'quota' => $this->quotaPayload($token),
        ];
    }

    /**
     * Mesma regra do "Ajustar saldo" do app: lançamento de ajuste efetivado hoje com a diferença.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function adjustAccountBalance(array $args, McpToken $token): array
    {
        $accountId = $this->optionalInt($args['account_id'] ?? null, 'account_id');
        if ($accountId === null) {
            throw new InvalidArgumentException('Informe "account_id".');
        }

        $target = $this->parseCents($args, 'balance');

        /** @var Account|null $account */
        $account = Account::query()->active()->find($accountId);
        if (! $account) {
            throw new InvalidArgumentException('Conta não encontrada ou arquivada.');
        }

        // Saldo lido e ajuste gravado na mesma transação, para não ajustar sobre um saldo defasado.
        [$previous, $adjustment] = DB::transaction(function () use ($account, $target, $token): array {
            $this->balances->flush();
            $previous = $account->balance();
            $difference = $target - $previous;

            if ($difference === 0) {
                return [$previous, null];
            }

            $maxAllowed = $token->effectiveMaxWriteAmountCents();
            if (abs($difference) > $maxAllowed) {
                throw new InvalidArgumentException(
                    'A diferença do ajuste está acima do limite permitido por este token (máx. '.Money::format($maxAllowed).' por operação).'
                );
            }

            /** @var Transaction $adjustment */
            $adjustment = Transaction::query()->create([
                'type' => $difference > 0 ? 'income' : 'expense',
                'description' => 'Ajuste de saldo',
                'amount' => abs($difference),
                'date' => CarbonImmutable::today(),
                'paid_at' => CarbonImmutable::today(),
                'account_id' => $account->id,
                'is_adjustment' => true,
            ]);

            $this->logWrite($token, 'adjust_account_balance', 'Transaction', $adjustment->id, abs($difference), "Ajustou o saldo de {$account->name} de ".Money::format($previous).' para '.Money::format($target));

            return [$previous, $adjustment];
        });

        $result = [
            'status' => $adjustment ? 'adjusted' : 'unchanged',
            'account_id' => $account->id,
            'account' => $account->name,
            'balance' => $this->money($target),
            'adjustment_id' => $adjustment?->id,
        ];

        // O saldo anterior só aparece para tokens que podem consultar contas.
        if ($token->hasScope('accounts')) {
            $result['previous_balance'] = $this->money($previous);
            $result['difference'] = $this->money($target - $previous);
        }

        return $result + ['quota' => $this->quotaPayload($token)];
    }

    /** @return array<string, mixed> */
    private function formatTransfer(Transfer $t): array
    {
        return [
            'id' => $t->id,
            'description' => $t->description,
            'amount' => $this->money($t->amount),
            'date' => $t->date->toDateString(),
            'paid_at' => $t->paid_at?->toDateString(),
            'is_paid' => $t->isPaid(),
            'from_account_id' => $t->from_account_id,
            'from_account' => $t->fromAccount?->name,
            'to_account_id' => $t->to_account_id,
            'to_account' => $t->toAccount?->name,
        ];
    }

    /** @return array{used_today: int, daily_limit: int, remaining_today: int, max_amount: array{brl: float, formatted: string, cents: int}} */
    private function quotaPayload(McpToken $token): array
    {
        $used = $token->writesToday();
        $limit = $token->effectiveMaxWritesPerDay();

        return [
            'used_today' => $used,
            'daily_limit' => $limit,
            'remaining_today' => max(0, $limit - $used),
            'max_amount' => $this->money($token->effectiveMaxWriteAmountCents()),
        ];
    }

    private function logWrite(McpToken $token, string $tool, string $subjectType, int $subjectId, ?int $amountCents, string $summary): void
    {
        McpWriteLog::query()->create([
            'mcp_token_id' => $token->id,
            'user_id' => $token->user_id,
            'tool' => $tool,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'amount_cents' => $amountCents,
            'summary' => mb_substr($summary, 0, 250),
            'created_at' => now(),
        ]);
    }

    /**
     * Lê "{campo}_brl" (reais) ou "{campo}_cents" (centavos) e devolve centavos.
     *
     * @param  array<string, mixed>  $args
     */
    private function parseCents(array $args, string $field): int
    {
        $brl = $args["{$field}_brl"] ?? null;
        $cents = $args["{$field}_cents"] ?? null;

        if ($brl === null && $cents === null) {
            throw new InvalidArgumentException("Informe o valor usando \"{$field}_brl\" (em reais) ou \"{$field}_cents\" (em centavos).");
        }

        if ($brl !== null && $cents !== null) {
            throw new InvalidArgumentException("Informe apenas \"{$field}_brl\" OU \"{$field}_cents\", não ambos.");
        }

        if ($cents !== null) {
            if (! is_numeric($cents) || floor((float) $cents) !== (float) $cents) {
                throw new InvalidArgumentException("O parâmetro \"{$field}_cents\" deve ser um número inteiro.");
            }
            $value = (float) $cents;
        } else {
            if (! is_numeric($brl) || ! is_finite((float) $brl)) {
                throw new InvalidArgumentException("O parâmetro \"{$field}_brl\" deve ser um número válido.");
            }
            $value = round((float) $brl * 100);
        }

        // Mesmo teto do app (R$ 1 bilhão); também evita estouro na conversão para int.
        if (abs($value) > 100_000_000_000) {
            throw new InvalidArgumentException('Valor fora do intervalo permitido.');
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $args */
    private function parseWriteAmount(array $args, McpToken $token): int
    {
        $cents = $this->parseCents($args, 'amount');

        if ($cents <= 0) {
            throw new InvalidArgumentException('O valor deve ser maior que zero.');
        }

        $maxAllowed = $token->effectiveMaxWriteAmountCents();
        if ($cents > $maxAllowed) {
            throw new InvalidArgumentException(
                'Valor acima do limite permitido por este token (máx. '.Money::format($maxAllowed).' por operação).'
            );
        }

        return $cents;
    }

    private function enforceWriteDateBounds(CarbonImmutable $date, McpToken $token): void
    {
        $minDate = $token->minDate();
        if ($minDate !== null && $date->lessThan($minDate)) {
            throw new InvalidArgumentException(
                "Este token só permite alterar dados a partir de {$minDate->format('Y-m')} (limite de {$token->max_history_months} meses)."
            );
        }

        $today = CarbonImmutable::today();
        if ($date->lessThan($today->subYears(2))) {
            throw new InvalidArgumentException('Data antiga demais para operações via MCP (máximo: 2 anos no passado).');
        }

        if ($date->greaterThan($today->addYear())) {
            throw new InvalidArgumentException('Data futura demais para operações via MCP (máximo: 1 ano no futuro).');
        }
    }

    private function resolveCategory(?int $categoryId, string $type): ?Category
    {
        if ($categoryId === null) {
            return null;
        }

        /** @var Category|null $category */
        $category = Category::query()->whereNull('archived_at')->find($categoryId);
        if (! $category) {
            throw new InvalidArgumentException('Categoria não encontrada ou arquivada.');
        }

        if ($category->type !== $type) {
            throw new InvalidArgumentException('A categoria selecionada não corresponde ao tipo do lançamento.');
        }

        return $category;
    }

    private function cleanRequiredString(mixed $value, string $field, int $maxLength): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Parâmetro \"{$field}\" é obrigatório.");
        }

        $clean = trim($value);
        if (mb_strlen($clean) > $maxLength) {
            throw new InvalidArgumentException("Parâmetro \"{$field}\" excede o limite de {$maxLength} caracteres.");
        }

        return $clean;
    }

    private function cleanOptionalString(mixed $value, string $field, int $maxLength): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("Parâmetro \"{$field}\" deve ser texto.");
        }

        $clean = trim($value);
        if ($clean === '') {
            return null;
        }

        if (mb_strlen($clean) > $maxLength) {
            throw new InvalidArgumentException("Parâmetro \"{$field}\" excede o limite de {$maxLength} caracteres.");
        }

        return $clean;
    }

    private function optionalInt(mixed $value, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new InvalidArgumentException("Parâmetro \"{$field}\" deve ser um inteiro positivo.");
        }

        $int = (int) $value;
        if ($int <= 0) {
            throw new InvalidArgumentException("Parâmetro \"{$field}\" deve ser um inteiro positivo.");
        }

        return $int;
    }

    /** @return array{brl: float, formatted: string, cents: int} */
    private function money(int $cents): array
    {
        return [
            'brl' => round($cents / 100, 2),
            'formatted' => Money::format($cents),
            'cents' => $cents,
        ];
    }

    private function parseMonth(mixed $value): CarbonImmutable
    {
        if ($value === null || $value === '') {
            return CarbonImmutable::today()->startOfMonth();
        }

        if (! is_string($value) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
            throw new InvalidArgumentException('Formato de mês inválido. Use YYYY-MM (ex.: 2026-12).');
        }

        return Month::parse($value);
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new InvalidArgumentException('Formato de data inválido. Use YYYY-MM-DD (ex.: 2026-12-22).');
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        if (! $parsed || $parsed->toDateString() !== $value) {
            throw new InvalidArgumentException('Data inválida.');
        }

        return $parsed;
    }

    private function enforceMinMonth(CarbonImmutable $month, McpToken $token): void
    {
        $minDate = $token->minDate();
        if ($minDate !== null && $month->startOfMonth()->lessThan($minDate)) {
            throw new InvalidArgumentException(
                "Este token só permite consultar dados a partir de {$minDate->format('Y-m')} (limite de {$token->max_history_months} meses)."
            );
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @param  array<string, bool>  $annotations
     * @return array<string, mixed>
     */
    private function def(
        string $name,
        string $description,
        array $properties,
        array $required = [],
        array $annotations = self::READ_ONLY_ANNOTATIONS,
    ): array {
        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? new stdClass : $properties,
            'additionalProperties' => false,
        ];

        if ($required !== []) {
            $schema['required'] = $required;
        }

        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => $schema,
            'annotations' => $annotations,
        ];
    }
}
