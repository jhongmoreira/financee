<?php

namespace App\Services;

use App\Models\CreditCard;
use App\Models\InstallmentPlan;
use App\Models\Recurrence;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lançamentos fixos e parcelamentos em conta.
 *
 * Recorrências são "materializadas": geramos os lançamentos previstos com até
 * antecedência: o restante do ano atual + o ano seguinte inteiro. Assim extrato, previsão, orçamentos e relatórios
 * tratam fixos e avulsos da mesma forma, com consultas simples.
 */
class RecurrenceService
{
    /** Gera até 31/12 do ano seguinte (ex.: lançado em nov/2026 → até dez/2027). */
    public static function horizon(): CarbonImmutable
    {
        return CarbonImmutable::today()->addYear()->endOfYear()->startOfDay();
    }

    public function __construct(private InvoiceService $invoices) {}

    /** Gera os lançamentos de uma recorrência até o horizonte (ou a data final). */
    public function generate(Recurrence $recurrence, ?CarbonImmutable $until = null): int
    {
        $until ??= self::horizon();

        // No cartão também: as compras fixas futuras aparecem nas faturas e na previsão,
        // mas só ocupam limite a partir da data da cobrança (ver CreditCard::usedLimit).

        if ($recurrence->end_date && $recurrence->end_date->lessThan($until)) {
            $until = $recurrence->end_date;
        }

        $created = 0;

        DB::transaction(function () use ($recurrence, $until, &$created) {
            for ($n = 0; $n < 1000; $n++) {
                $date = $recurrence->occurrence($n);

                if ($date->greaterThan($until)) {
                    break;
                }
                if ($recurrence->generated_until && $date->lessThanOrEqualTo($recurrence->generated_until)) {
                    continue;
                }

                $this->createOccurrence($recurrence, $date);
                $created++;
            }

            $recurrence->generated_until = $until;
            $recurrence->save();
        });

        return $created;
    }

    /** Rotina diária: estende todas as recorrências e efetiva os débitos automáticos. */
    public function runDaily(): int
    {
        $count = 0;

        Recurrence::query()->withoutGlobalScopes()
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', today()->toDateString()))
            ->each(function (Recurrence $recurrence) use (&$count) {
                $count += $this->generate($recurrence);
            });

        // Débito automático: efetiva no dia
        Transaction::query()->withoutGlobalScopes()->whereNull('paid_at')
            ->where('date', '<=', today()->toDateString())
            ->whereHas('recurrence', fn ($q) => $q->withoutGlobalScopes()->where('auto_mark_paid', true))
            ->each(fn (Transaction $t) => $t->update(['paid_at' => $t->date]));

        return $count;
    }

    /**
     * Altera a recorrência a partir de uma data: lançamentos pendentes dali em diante
     * são apagados e gerados de novo com os dados novos. Os já pagos ficam como estão.
     *
     * @param  array<string, mixed>  $changes
     */
    public function updateFrom(Recurrence $recurrence, CarbonImmutable $from, array $changes): void
    {
        DB::transaction(function () use ($recurrence, $from, $changes) {
            $this->deletePendingFrom($recurrence, $from);

            $recurrence->fill($changes);
            // Gera de novo a partir de $from, mantendo as ocorrências anteriores.
            $recurrence->generated_until = $from->subDay();
            $recurrence->save();

            $this->generate($recurrence);
        });
    }

    /** Encerra a recorrência: nada a partir de $from (pendentes apagados; pagos ficam). */
    public function stop(Recurrence $recurrence, CarbonImmutable $from): void
    {
        DB::transaction(function () use ($recurrence, $from) {
            $this->deletePendingFrom($recurrence, $from);
            $recurrence->update(['end_date' => $from->subDay()]);
        });
    }

    /** Parcelamento em conta (boleto/carnê/financiamento): N lançamentos previstos mensais. */
    public function createAccountInstallments(
        string $type,
        string $description,
        int $total,
        int $installments,
        CarbonImmutable $firstDate,
        int $accountId,
        ?int $categoryId,
        bool $firstPaid,
        ?string $notes = null,
    ): InstallmentPlan {
        return DB::transaction(function () use ($type, $description, $total, $installments, $firstDate, $accountId, $categoryId, $firstPaid, $notes) {
            $plan = InstallmentPlan::create([
                'description' => $description,
                'total_amount' => $total,
                'installments' => $installments,
                'first_date' => $firstDate,
                'account_id' => $accountId,
                'category_id' => $categoryId,
            ]);

            foreach (InstallmentPlan::split($total, $installments) as $i => $amount) {
                $date = $firstDate->addMonthsNoOverflow($i);
                Transaction::create([
                    'type' => $type,
                    'description' => $description,
                    'notes' => $notes,
                    'amount' => $amount,
                    'date' => $date,
                    'paid_at' => $i === 0 && $firstPaid ? min($date, CarbonImmutable::today()) : null,
                    'account_id' => $accountId,
                    'category_id' => $categoryId,
                    'installment_plan_id' => $plan->id,
                    'installment_number' => $i + 1,
                    'installment_total' => $installments,
                ]);
            }

            return $plan;
        });
    }

    /**
     * Ocorrências virtuais (sem gravar no banco) de fixos que caem em $month
     * além do que já foi materializado (generated_until). No cartão, respeita
     * o mês de vencimento da fatura para nunca duplicar nem deslocar cobranças.
     *
     * @return Collection<int, array{recurrence: Recurrence, date: CarbonImmutable}>
     */
    public function virtualOccurrencesForMonth(CarbonImmutable $month, ?int $accountId = null): Collection
    {
        $start = $month->startOfMonth()->startOfDay();
        $end = $month->endOfMonth()->startOfDay();

        if ($end->lessThanOrEqualTo(self::horizon())) {
            return collect();
        }

        $recurrences = Recurrence::query()->with(['category', 'account', 'creditCard'])
            ->where('start_date', '<=', $end->toDateString())
            ->whereDoesntHave('account', fn ($q) => $q->whereNotNull('archived_at'))
            ->whereDoesntHave('creditCard', fn ($q) => $q->whereNotNull('archived_at'))
            ->when($accountId, fn ($q) => $q->where('account_id', $accountId))
            ->get();

        /** @var Collection<int, array{recurrence: Recurrence, date: CarbonImmutable}> $out */
        $out = collect();

        foreach ($recurrences as $recurrence) {
            $minPurchase = $recurrence->generated_until
                ? $recurrence->generated_until->addDay()->startOfDay()
                : $recurrence->start_date->startOfDay();

            // Compra no cartão até ~2 meses antes pode vencer em $month
            $searchFrom = $recurrence->credit_card_id
                ? $start->subMonthsNoOverflow(2)->max($minPurchase)
                : $start->max($minPurchase);

            if ($recurrence->end_date && $recurrence->end_date->lessThan($searchFrom)) {
                continue;
            }

            $maxPurchase = $recurrence->end_date && $recurrence->end_date->lessThan($end) ? $recurrence->end_date->startOfDay() : $end;
            if ($searchFrom->greaterThan($maxPurchase)) {
                continue;
            }

            $n = $this->firstOccurrenceIndexOnOrAfter($recurrence, $searchFrom);

            for ($i = $n; $i < $n + 16; $i++) {
                $purchaseDate = $recurrence->occurrence($i);
                if ($purchaseDate->greaterThan($maxPurchase)) {
                    break;
                }
                if ($purchaseDate->lessThan($minPurchase)) {
                    continue;
                }

                $effectiveDate = $recurrence->creditCard
                    ? $this->invoices->dueDateFor($recurrence->creditCard, $purchaseDate)
                    : $purchaseDate;

                if ($effectiveDate->betweenIncluded($start, $end)) {
                    $out->push(['recurrence' => $recurrence, 'date' => $effectiveDate]);
                }
            }
        }

        return $out;
    }

    /**
     * Soma virtual (receitas, despesas e líquido) de fixos ainda não materializados
     * até $until, usando contagem matemática direta sem iterar desde start_date.
     *
     * @param  list<int>|null  $accountIds  quando informado, restringe às contas indicadas (+ cartões ativos se $includeCards)
     * @return array{income: int, expense: int, net: int}
     */
    public function virtualTotalsBetween(CarbonImmutable $until, ?array $accountIds = null, bool $includeCards = true): array
    {
        $end = $until->startOfDay();

        if ($end->lessThanOrEqualTo(self::horizon())) {
            return ['income' => 0, 'expense' => 0, 'net' => 0];
        }

        $recurrences = Recurrence::query()->with('creditCard')
            ->where('start_date', '<=', $end->toDateString())
            ->whereDoesntHave('account', fn ($q) => $q->whereNotNull('archived_at'))
            ->whereDoesntHave('creditCard', fn ($q) => $q->whereNotNull('archived_at'))
            ->when($accountIds !== null, function ($q) use ($accountIds, $includeCards) {
                $q->where(function ($q) use ($accountIds, $includeCards) {
                    if ($accountIds !== []) {
                        $q->whereIn('account_id', $accountIds);
                    } else {
                        $q->whereRaw('1 = 0');
                    }
                    if ($includeCards) {
                        $q->orWhereHas('creditCard', fn ($c) => $c->whereNull('archived_at'));
                    }
                });
            })
            ->get();

        $income = 0;
        $expense = 0;

        foreach ($recurrences as $recurrence) {
            $minPurchase = $recurrence->generated_until
                ? $recurrence->generated_until->addDay()->startOfDay()
                : $recurrence->start_date->startOfDay();
            $maxPurchase = $recurrence->end_date && $recurrence->end_date->lessThan($end) ? $recurrence->end_date->startOfDay() : $end;

            if ($minPurchase->greaterThan($maxPurchase)) {
                continue;
            }

            $first = $this->firstOccurrenceIndexOnOrAfter($recurrence, $minPurchase);
            $last = $this->lastOccurrenceIndexOnOrBefore($recurrence, $maxPurchase);

            if ($recurrence->creditCard) {
                while ($last >= $first && $this->invoices->dueDateFor($recurrence->creditCard, $recurrence->occurrence($last))->greaterThan($end)) {
                    $last--;
                }
            }

            $count = $last >= $first ? ($last - $first + 1) : 0;
            if ($count === 0) {
                continue;
            }

            $sum = $count * $recurrence->amount;
            if ($recurrence->type === 'income' && ! $recurrence->credit_card_id) {
                $income += $sum;
            } else {
                $expense += $sum;
            }
        }

        return ['income' => $income, 'expense' => $expense, 'net' => $income - $expense];
    }

    private function firstOccurrenceIndexOnOrAfter(Recurrence $recurrence, CarbonImmutable $target): int
    {
        $start = $recurrence->start_date->startOfDay();
        if ($target->lessThanOrEqualTo($start)) {
            return 0;
        }

        [, $months, $days] = Recurrence::FREQUENCIES[$recurrence->frequency] ?? Recurrence::FREQUENCIES['monthly'];

        if ($months === 0) {
            return (int) ceil($start->diffInDays($target) / max(1, $days));
        }

        $approx = max(0, (int) floor($start->diffInMonths($target) / $months) - 1);
        while ($recurrence->occurrence($approx)->lessThan($target)) {
            $approx++;
        }

        return $approx;
    }

    private function lastOccurrenceIndexOnOrBefore(Recurrence $recurrence, CarbonImmutable $target): int
    {
        $start = $recurrence->start_date->startOfDay();
        if ($target->lessThan($start)) {
            return -1;
        }

        [, $months, $days] = Recurrence::FREQUENCIES[$recurrence->frequency] ?? Recurrence::FREQUENCIES['monthly'];

        if ($months === 0) {
            return (int) floor($start->diffInDays($target) / max(1, $days));
        }

        $approx = max(0, (int) floor($start->diffInMonths($target) / $months) + 1);
        while ($approx >= 0 && $recurrence->occurrence($approx)->greaterThan($target)) {
            $approx--;
        }

        return $approx;
    }

    private function createOccurrence(Recurrence $recurrence, CarbonImmutable $date): void
    {
        if ($recurrence->credit_card_id) {
            $card = CreditCard::query()->withoutGlobalScopes()->find($recurrence->credit_card_id);
            if ($card) {
                $this->invoices->createPurchase($card, $recurrence->description, $recurrence->category_id, $date, $recurrence->amount)
                    ->each(fn (Transaction $t) => $t->update(['recurrence_id' => $recurrence->id]));
            }

            return;
        }

        $paid = $recurrence->auto_mark_paid && $date->lessThanOrEqualTo(CarbonImmutable::today());

        $transaction = new Transaction([
            'type' => $recurrence->type,
            'description' => $recurrence->description,
            'amount' => $recurrence->amount,
            'date' => $date,
            'paid_at' => $paid ? $date : null,
            'account_id' => $recurrence->account_id,
            'category_id' => $recurrence->category_id,
            'recurrence_id' => $recurrence->id,
        ]);
        $transaction->user_id = $recurrence->user_id;
        $transaction->save();
    }

    private function deletePendingFrom(Recurrence $recurrence, CarbonImmutable $from): void
    {
        // Em conta: só os pendentes. No cartão: as compras de faturas que ainda não fecharam.
        Transaction::query()->withoutGlobalScopes()->where('recurrence_id', $recurrence->id)
            ->where('date', '>=', $from->toDateString())
            ->where(fn ($q) => $q->whereNull('paid_at')->orWhereNotNull('credit_card_id'))
            ->get()->each->delete();
    }
}
