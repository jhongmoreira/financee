<?php

namespace App\Support;

/**
 * Catálogo e normalização dos cards configuráveis da tela inicial (/customizar-inicio).
 */
final class HomeCards
{
    /** @var array<string, array{label: string, description: string, icon: string, default: bool, kind: string}> */
    public const DEFINITIONS = [
        'accounts' => [
            'label' => 'Saldo e minhas contas',
            'description' => 'Saldo geral/patrimônio, filtro e lista de contas',
            'icon' => 'building-library',
            'default' => true,
            'kind' => 'card',
        ],
        'cards' => [
            'label' => 'Faturas e meus cartões',
            'description' => 'Resumo das faturas, limite disponível e cartões',
            'icon' => 'credit-card',
            'default' => true,
            'kind' => 'card',
        ],
        'pending' => [
            'label' => 'Contas a pagar e receber',
            'description' => 'Vencidas e próximos 7 dias',
            'icon' => 'clock',
            'default' => true,
            'kind' => 'card',
        ],
        'balance_chart' => [
            'label' => 'Evolução do saldo',
            'description' => 'Gráfico de linha dos últimos 6 meses',
            'icon' => 'arrow-trending-up',
            'default' => true,
            'kind' => 'chart',
        ],
        'income_expense_chart' => [
            'label' => 'Receitas × despesas',
            'description' => 'Comparativo mensal dos últimos 6 meses',
            'icon' => 'chart-bar',
            'default' => false,
            'kind' => 'chart',
        ],
        'monthly_result_chart' => [
            'label' => 'Resultado mensal',
            'description' => 'Quanto sobrou ou faltou nos últimos 6 meses',
            'icon' => 'scale',
            'default' => false,
            'kind' => 'chart',
        ],
        'projection_chart' => [
            'label' => 'Previsão de saldo',
            'description' => 'Projeção dos próximos 6 meses com fixos e faturas',
            'icon' => 'sparkles',
            'default' => false,
            'kind' => 'chart',
        ],
        'category_chart' => [
            'label' => 'Despesas por categoria',
            'description' => 'Gráfico de rosca das despesas do mês',
            'icon' => 'chart-pie',
            'default' => false,
            'kind' => 'chart',
        ],
        'income_category_chart' => [
            'label' => 'Receitas por categoria',
            'description' => 'Gráfico de rosca das receitas do mês',
            'icon' => 'chart-pie',
            'default' => false,
            'kind' => 'chart',
        ],
        'cards_chart' => [
            'label' => 'Faturas por cartão',
            'description' => 'Histórico de faturas dos últimos 6 meses',
            'icon' => 'presentation-chart-bar',
            'default' => false,
            'kind' => 'chart',
        ],
        'budgets' => [
            'label' => 'Orçamentos',
            'description' => 'Progresso dos 3 principais orçamentos do mês',
            'icon' => 'adjustments-horizontal',
            'default' => false,
            'kind' => 'card',
        ],
        'investments' => [
            'label' => 'Investimentos',
            'description' => 'Card separado do saldo geral',
            'icon' => 'banknotes',
            'default' => false,
            'kind' => 'card',
        ],
        'recent' => [
            'label' => 'Últimos lançamentos',
            'description' => '5 últimos lançamentos efetivados',
            'icon' => 'list-bullet',
            'default' => false,
            'kind' => 'card',
        ],
    ];

    /** @return list<array{key: string, enabled: bool}> */
    public static function defaults(): array
    {
        $items = [];
        foreach (self::DEFINITIONS as $key => $meta) {
            $items[] = ['key' => $key, 'enabled' => $meta['default']];
        }

        return $items;
    }

    /**
     * Normaliza a configuração salva no usuário, descartando chaves inválidas ou repetidas
     * e acrescentando automaticamente cards novos ao final com seu valor padrão.
     *
     * @return list<array{key: string, enabled: bool}>
     */
    public static function resolve(mixed $saved): array
    {
        if (! is_array($saved)) {
            return self::defaults();
        }

        $items = [];
        $seen = [];

        foreach ($saved as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $key = is_string($entry['key'] ?? null) ? $entry['key'] : '';
            if ($key === '' || ! isset(self::DEFINITIONS[$key]) || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $items[] = ['key' => $key, 'enabled' => (bool) ($entry['enabled'] ?? false)];
        }

        foreach (self::DEFINITIONS as $key => $meta) {
            if (! isset($seen[$key])) {
                $items[] = ['key' => $key, 'enabled' => $meta['default']];
            }
        }

        return $items;
    }

    /** @return list<string> chaves habilitadas, já na ordem escolhida pelo usuário */
    public static function enabledKeys(mixed $saved): array
    {
        $keys = [];
        foreach (self::resolve($saved) as $item) {
            if ($item['enabled']) {
                $keys[] = $item['key'];
            }
        }

        return $keys;
    }
}
