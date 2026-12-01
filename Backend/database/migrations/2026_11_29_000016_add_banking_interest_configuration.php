<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('interest_type', 32)->nullable()->after('currency');
            $table->decimal('interest_rate', 8, 3)->nullable()->after('interest_type');
            $table->string('interest_frequency', 32)->nullable()->after('interest_rate');
            $table->json('interest_options')->nullable()->after('interest_frequency');
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['interest_type', 'interest_rate', 'interest_frequency', 'interest_options']);
        });
    }
};
