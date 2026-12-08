<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * هر ویرایش و حذفی که مدیر از اپ انجام می‌دهد، دلیلش را کنار ردِ تغییر
 * نگه می‌دارد.
 *
 * فقط یک ستون اضافه می‌شود و به هیچ ردیف موجودی دست نمی‌خورد: ردهای
 * قدیمی دلیل نداشتند و همان «بدون دلیل» می‌مانند.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audit_logs') || Schema::hasColumn('audit_logs', 'reason')) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('reason', 500)->nullable()->after('after');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('audit_logs', 'reason')) {
            Schema::table('audit_logs', function (Blueprint $table) {
                $table->dropColumn('reason');
            });
        }
    }
};
