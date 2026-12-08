<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * کلید «گزارش‌های زمان‌بندی‌شدهٔ بله».
 *
 * خاموش شروع می‌شود. تا مالک روشنش نکند، زمان‌بندی داخل برنامه هیچ
 * گزارشی نمی‌فرستد؛ اسکریپت قدیمی روی سرور همچنان تنها فرستنده است و
 * گزارش دوبار نمی‌رسد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bale_settings', function (Blueprint $table) {
            $table->boolean('scheduled_reports_enabled')->default(false)->after('backup_bale_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('bale_settings', function (Blueprint $table) {
            $table->dropColumn('scheduled_reports_enabled');
        });
    }
};
