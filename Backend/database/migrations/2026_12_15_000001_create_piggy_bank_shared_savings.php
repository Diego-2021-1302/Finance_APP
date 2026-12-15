<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('piggy_share_code', 12)->nullable()->unique();
        });

        Schema::create('piggy_bank_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('low_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('high_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['low_user_id', 'high_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('piggy_bank_shares');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['piggy_share_code']);
            $table->dropColumn('piggy_share_code');
        });
    }
};
