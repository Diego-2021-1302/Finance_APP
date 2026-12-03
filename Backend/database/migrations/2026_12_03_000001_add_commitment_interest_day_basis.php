<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commitments', function (Blueprint $table) {
            $table->unsignedSmallInteger('interest_day_basis')->default(365);
            $table->boolean('interest_accrue_through_today')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('commitments', function (Blueprint $table) {
            $table->dropColumn(['interest_day_basis', 'interest_accrue_through_today']);
        });
    }
};