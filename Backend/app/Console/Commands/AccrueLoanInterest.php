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
            : null;
        $result = $interest->accrueThrough($through);

        $this->info(sprintf(
            'Loan interest processed through configured cutoffs (latest %s; %d standalone debt days, %d commitment days).',
            ($through ?? now()->startOfDay())->toDateString(),
            $result['debt_days'],
            $result['commitment_days'],
        ));

        return self::SUCCESS;
    }
}