<?php

namespace App\Services;

use App\Models\Commitment;
use App\Models\Debt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

class DebtBalanceSummary
{
    public function unlinkedLoanCommitments(int $userId, ?Carbon $historyFrom = null): Collection
    {
        $query = Commitment::query()
            ->where('user_id', $userId)
            ->where('type', 'loan')
            ->whereNull('debt_id')
            ->whereNotIn('id', Debt::query()
                ->where('user_id', $userId)
                ->where('kind', 'loan')
                ->whereNotNull('commitment_id')
                ->select('commitment_id'));

        if ($historyFrom) {
            $query->with(['occurrences' => function ($occurrences) use ($historyFrom) {
                $occurrences->where(function ($query) use ($historyFrom) {
                    $query->whereDate('due_date', '>=', $historyFrom->toDateString())
                        ->orWhereHas('payments', fn ($payments) => $payments
                            ->whereNull('reversed_at')
                            ->where('paid_at', '>=', $historyFrom));
                })->with(['payments' => fn ($payments) => $payments->whereNull('reversed_at')]);
            }]);
        }

        return $query->get();
    }

    public function forUser(int $userId): array
    {
        $debtBalances = Debt::query()
            ->where('user_id', $userId)
            ->selectRaw('kind, SUM(outstanding_amount) as balance_total')
            ->groupBy('kind')
            ->pluck('balance_total', 'kind');

        $cardTotal = (string) ($debtBalances->get('credit_card') ?: '0.00');
        $loanTotal = (string) ($debtBalances->get('loan') ?: '0.00');
        $otherTotal = '0.00';
        foreach ($debtBalances as $kind => $balance) {
            if (!in_array($kind, ['credit_card', 'loan'], true)) {
                $otherTotal = bcadd($otherTotal, (string) $balance, 2);
            }
        }

        $unlinkedLoans = $this->unlinkedLoanCommitments($userId);
        foreach ($unlinkedLoans as $commitment) {
            $loanBalance = (string) ($commitment->current_balance ?? $commitment->opening_balance ?? '0.00');
            $loanTotal = bcadd($loanTotal, $loanBalance, 2);
        }

        return [
            'has_debts' => $debtBalances->isNotEmpty() || $unlinkedLoans->isNotEmpty(),
            'card_balance_total' => $cardTotal,
            'loan_balance_total' => $loanTotal,
            'other_balance_total' => $otherTotal,
            'total_balance' => bcadd(bcadd($cardTotal, $loanTotal, 2), $otherTotal, 2),
        ];
    }
}