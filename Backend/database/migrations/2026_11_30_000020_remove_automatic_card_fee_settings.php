<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $feeColumns = [
        'overdraft_fee_type',
        'overdraft_fee_amount',
        'overdraft_fee_percentage',
        'overdraft_fee_tax_rate',
    ];

    public function up(): void
    {
        if (Schema::hasColumn('commitments', 'interest_rate')) {
            DB::table('commitments')->where('type', 'credit_card')->update(['interest_rate' => null]);
        }

        foreach (['commitments', 'debts', 'accounts'] as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            $columns = array_values(array_filter(
                $this->feeColumns,
                fn (string $column) => Schema::hasColumn($tableName, $column),
            ));
            if ($columns !== []) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($columns));
            }
        }
    }

    public function down(): void
    {
        foreach (['commitments', 'debts', 'accounts'] as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (!Schema::hasColumn($tableName, 'overdraft_fee_type')) {
                    $table->string('overdraft_fee_type', 32)->default('none');
                }
                if (!Schema::hasColumn($tableName, 'overdraft_fee_amount')) {
                    $table->decimal('overdraft_fee_amount', 15, 2)->default(0.00);
                }
                if (!Schema::hasColumn($tableName, 'overdraft_fee_percentage')) {
                    $table->decimal('overdraft_fee_percentage', 5, 2)->default(0.00);
                }
                if (!Schema::hasColumn($tableName, 'overdraft_fee_tax_rate')) {
                    $table->decimal('overdraft_fee_tax_rate', 5, 2)->default(0.00);
                }
            });
        }
    }
};
