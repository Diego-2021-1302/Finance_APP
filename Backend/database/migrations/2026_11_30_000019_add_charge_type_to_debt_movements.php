<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debt_balance_movements', function (Blueprint $table) {
            if (!Schema::hasColumn('debt_balance_movements', 'charge_type')) {
                $table->string('charge_type', 40)->nullable()->after('kind');
            }
        });
    }

    public function down(): void
    {
        Schema::table('debt_balance_movements', function (Blueprint $table) {
            if (Schema::hasColumn('debt_balance_movements', 'charge_type')) {
                $table->dropColumn('charge_type');
            }
        });
    }
};
