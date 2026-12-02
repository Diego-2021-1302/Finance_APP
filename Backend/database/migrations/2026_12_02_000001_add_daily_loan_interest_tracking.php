<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debts', function (Blueprint $table) {
            if (!Schema::hasColumn('debts', 'opening_balance')) {
                $table->decimal('opening_balance', 15, 2)->nullable();
            }
            if (!Schema::hasColumn('debts', 'loan_baseline_on')) {
                $table->date('loan_baseline_on')->nullable();
            }
            if (!Schema::hasColumn('debts', 'interest_rate')) {
                $table->decimal('interest_rate', 8, 3)->nullable();
            }
            if (!Schema::hasColumn('debts', 'amortization_type')) {
                $table->string('amortization_type', 32)->nullable();
            }
            if (!Schema::hasColumn('debts', 'term_months')) {
                $table->unsignedInteger('term_months')->nullable();
            }
            if (!Schema::hasColumn('debts', 'last_interest_accrued_on')) {
                $table->date('last_interest_accrued_on')->nullable();
            }
        });

        Schema::table('commitments', function (Blueprint $table) {
            if (!Schema::hasColumn('commitments', 'loan_baseline_on')) {
                $table->date('loan_baseline_on')->nullable();
            }
            if (!Schema::hasColumn('commitments', 'last_interest_accrued_on')) {
                $table->date('last_interest_accrued_on')->nullable();
            }
        });

        $baselineDate = now()->toDateString();
        DB::table('debts')->where('kind', 'loan')->whereNull('opening_balance')
            ->update(['opening_balance' => DB::raw('outstanding_amount')]);
        DB::table('debts')->where('kind', 'loan')->whereNull('loan_baseline_on')
            ->update(['loan_baseline_on' => $baselineDate]);
        DB::table('debts')->where('kind', 'loan')->whereNull('last_interest_accrued_on')
            ->update(['last_interest_accrued_on' => $baselineDate]);
        DB::table('commitments')->where('type', 'loan')->whereNull('opening_balance')
            ->update(['opening_balance' => DB::raw('current_balance')]);
        DB::table('commitments')->where('type', 'loan')->whereNull('loan_baseline_on')
            ->update(['loan_baseline_on' => $baselineDate]);
        DB::table('commitments')->where('type', 'loan')->whereNull('last_interest_accrued_on')
            ->update(['last_interest_accrued_on' => $baselineDate]);

        Schema::create('loan_interest_accruals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('loanable_type', 64);
            $table->unsignedBigInteger('loanable_id');
            $table->date('accrued_on');
            $table->decimal('principal_base', 15, 2);
            $table->decimal('annual_rate', 8, 3);
            $table->decimal('interest_amount', 24, 12);
            $table->decimal('capitalized_amount', 15, 2);
            $table->timestamps();
            $table->unique(['loanable_type', 'loanable_id', 'accrued_on'], 'loan_interest_owner_day_uq');
            $table->index(['user_id', 'accrued_on'], 'loan_interest_user_day_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_interest_accruals');

        Schema::table('commitments', function (Blueprint $table) {
            $columns = array_values(array_filter([
                Schema::hasColumn('commitments', 'last_interest_accrued_on') ? 'last_interest_accrued_on' : null,
                Schema::hasColumn('commitments', 'loan_baseline_on') ? 'loan_baseline_on' : null,
            ]));
            if ($columns !== []) $table->dropColumn($columns);
        });

        Schema::table('debts', function (Blueprint $table) {
            $columns = array_values(array_filter([
                Schema::hasColumn('debts', 'interest_rate') ? 'interest_rate' : null,
                Schema::hasColumn('debts', 'opening_balance') ? 'opening_balance' : null,
                Schema::hasColumn('debts', 'loan_baseline_on') ? 'loan_baseline_on' : null,
                Schema::hasColumn('debts', 'amortization_type') ? 'amortization_type' : null,
                Schema::hasColumn('debts', 'term_months') ? 'term_months' : null,
                Schema::hasColumn('debts', 'last_interest_accrued_on') ? 'last_interest_accrued_on' : null,
            ]));
            if ($columns !== []) $table->dropColumn($columns);
        });
    }
};