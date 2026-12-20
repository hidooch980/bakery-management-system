<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('bank_fee_source_type', 100)->nullable()->after('bank_account_id');
            $table->unsignedBigInteger('bank_fee_source_id')->nullable()->after('bank_fee_source_type');
            $table->index(['bank_fee_source_type', 'bank_fee_source_id'], 'expenses_bank_fee_source_idx');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex('expenses_bank_fee_source_idx');
            $table->dropColumn(['bank_fee_source_type', 'bank_fee_source_id']);
        });
    }
};
