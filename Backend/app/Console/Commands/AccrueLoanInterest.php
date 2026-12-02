<?php

namespace App\Console\Commands;

use App\Services\LoanInterestAccrualService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class AccrueLoanInterest extends Command
{
    protected $signature = 'finance:accrue-loan-interest {--through= : Accrue through this date (YYYY-MM-DD)}';
    protected $description = 'Accrue and capitalize annual loan interest once per day';

    public function handle(LoanInterestAccrualService $interest): int
    {
        $through = $this->option('through')
            ? Carbon::parse($this->option('through'))->startOfDay()
            : now()->copy()->subDay()->startOfDay();
        $result = $interest->accrueThrough($through);

        $this->info(sprintf(
            'Loan interest accrued through %s (%d standalone debt days, %d commitment days).',
            $through->toDateString(),
            $result['debt_days'],
            $result['commitment_days'],
        ));

        return self::SUCCESS;
    }
}