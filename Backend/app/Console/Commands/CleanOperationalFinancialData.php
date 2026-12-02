<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CleanOperationalFinancialData extends Command
{
    protected $signature = 'finance:clean-operational-data {--force : Execute the cleanup instead of running in preview mode}';

    protected $description = 'Preserve only users, piggy_bank_deposits and user_preferences; remove all other application data';

    private const PRESERVED_TABLES = [
        'users',
        'piggy_bank_deposits',
        'user_preferences',
    ];

    private const TABLES_IN_DELETE_ORDER = [
        'notification_deliveries',
        'chat_messages',
        'imported_transactions',
        'loan_interest_accruals',
        'credit_card_statements',
        'debt_balance_movements',
        'account_transfers',
        'transactions',
        'payments',
        'expenses',
        'incomes',
        'commitment_occurrences',
        'reserves',
        'budgets',
        'debts',
        'commitments',
        'accounts',
        'monthly_debt_history',
        'personal_access_tokens',
        'password_reset_tokens',
        'sessions',
        'cache_locks',
        'cache',
        'jobs',
        'job_batches',
        'failed_jobs',
    ];

    public function handle(): int
    {
        $force = (bool) $this->option('force');

        $preserved = [];
        foreach (self::PRESERVED_TABLES as $table) {
            $preserved[$table] = Schema::hasTable($table) ? DB::table($table)->count() : 0;
        }

        $deletionCounts = [];
        foreach (self::TABLES_IN_DELETE_ORDER as $table) {
            if (Schema::hasTable($table)) {
                $deletionCounts[$table] = DB::table($table)->count();
            }
        }

        $this->table(['Scope', 'Records'], array_merge(
            array_map(fn ($name, $count) => ['PRESERVE ' . $name, $count], array_keys($preserved), array_values($preserved)),
            array_map(fn ($name, $count) => ['DELETE ' . $name, $count], array_keys($deletionCounts), array_values($deletionCounts)),
        ));

        if (!$force) {
            $this->warn('Preview only. Re-run with --force to execute the cleanup in a database transaction.');
            return self::SUCCESS;
        }

        DB::transaction(function () {
            foreach (self::TABLES_IN_DELETE_ORDER as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }
        }, 3);

        $this->info('Database cleaned successfully. Only users, piggy_bank_deposits and user_preferences were preserved.');

        return self::SUCCESS;
    }
}
