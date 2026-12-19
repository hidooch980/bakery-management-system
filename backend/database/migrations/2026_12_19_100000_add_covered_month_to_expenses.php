<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('expenses', 'covered_month')) {
            Schema::table('expenses', function (Blueprint $table) {
                $table->date('covered_month')->nullable()->after('spent_on');
                $table->index(['bakery_id', 'category', 'covered_month'], 'expenses_bakery_category_covered_month_idx');
            });
        }

        // Backfill the 3 existing bakery-1 insurance expenses (idempotent & guarded).
        $backfill = [
            45 => '2026-05-22', // خرداد ۱۴۰۵ (1405/03/01)
            68 => '2026-06-22', // تیر ۱۴۰۵ (1405/04/01)
            120 => '2026-08-23', // شهریور ۱۴۰۵ (1405/06/01)
        ];

        foreach ($backfill as $id => $date) {
            DB::table('expenses')
                ->where('id', $id)
                ->where('bakery_id', 1)
                ->where('category', 'insurance')
                ->whereNull('covered_month')
                ->update(['covered_month' => $date]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('expenses', 'covered_month')) {
            Schema::table('expenses', function (Blueprint $table) {
                $table->dropIndex('expenses_bakery_category_covered_month_idx');
                $table->dropColumn('covered_month');
            });
        }
    }
};
