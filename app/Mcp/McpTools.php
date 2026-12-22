<?php

namespace App\Mcp;

use App\Models\Account;
use App\Models\Category;
use App\Models\CreditCard;
use App\Models\InvestmentAsset;
use App\Models\InvestmentPortfolio;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\McpToken;
use App\Models\Recurrence;
use App\Models\Transaction;
use App\Services\AccountBalanceService;
use App\Services\BudgetService;
use App\Services\ForecastService;
use App\Services\InvestmentService;
use App\Services\InvoiceService;
use App\Services\MonthSummary;
use App\Services\ReportService;
use App\Support\Money;
use App\Support\Month;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use stdClass;

/**
 * Catálogo e execução das tools SOMENTE LEITURA expostas pelo servidor MCP.
 * Nenhuma tool cria, altera ou remove registros no banco.
 */
class McpTools
{
    private const READ_ONLY_ANNOTATIONS = [
        'readOnlyHint' => true,
        'destructiveHint' => false,
        'idempotentHint' => true,
        'openWorldHint' => false,
    ];

    /** @var array<string, string> tool_name => scope */
    private const TOOL_SCOPES = [
        'get_month_summary' => 'summary',
        'list_accounts' => 'accounts',
        'search_transactions' => 'transactions',
        'list_categories' => 'transactions',
        'list_credit_cards' => 'cards',
        'list_card_invoices' => 'cards',
        'get_budgets' => 'budgets',
        'get_forecast' => 'forecast',
        'get_investments' => 'investments',
        'get_spending_report' => 'reports',
        'list_recurrences' => 'recurrences',
    ];

    public function __construct(
        private MonthSummary $summary,
        private AccountBalanceService $balances,
        private InvoiceService $invoices,
        private BudgetService $budgets,
        private ForecastService $forecast,
        private InvestmentService $investments,
        private ReportService $reports,
    ) {}

    public function scopeFor(string $name): ?string
    {
        return self::TOOL_SCOPES[$name] ?? null;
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
            'list_categories' => $this->listCategories($args),
            'list_credit_cards' => $this->listCreditCards($args),
            'list_card_invoices' => $this->listCardInvoices($args, $token),
            'get_budgets' => $this->getBudgets($args, $token),
            'get_forecast' => $this->getForecast($args),
            'get_investments' => $this->getInvestments($args),
            'get_spending_report' => $this->getSpendingReport($args, $token),
            'list_recurrences' => $this->listRecurrences($args),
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

        return $parsed ?: throw new InvalidArgumentException('Data inválida.');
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
     * @return array<string, mixed>
     */
    private function def(string $name, string $description, array $properties): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => [
                'type' => 'object',
                'properties' => $properties === [] ? new stdClass : $properties,
                'additionalProperties' => false,
            ],
            'annotations' => self::READ_ONLY_ANNOTATIONS,
        ];
    }
}
