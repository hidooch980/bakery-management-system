<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * وضعیت استعلام هر منطقه جدا از منطقهٔ دیگر: اگر هیدوچ به‌روز شود و
 * سیب نشود، دلیل دقیق سیب روی همان کارت می‌نشیند و گم نمی‌شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('power_outage_schedules', function (Blueprint $table) {
            $table->text('last_error')->nullable()->after('windows');
            $table->timestamp('last_attempt_at')->nullable()->after('last_error');
            // آیا شناسهٔ قبض این منطقه در حساب «برق من» مدیر هست؟
            // null یعنی هنوز بررسی نشده است.
            $table->boolean('bill_in_account')->nullable()->after('last_attempt_at');
        });
    }

    public function down(): void
    {
        Schema::table('power_outage_schedules', function (Blueprint $table) {
            $table->dropColumn(['last_error', 'last_attempt_at', 'bill_in_account']);
        });
    }
};
