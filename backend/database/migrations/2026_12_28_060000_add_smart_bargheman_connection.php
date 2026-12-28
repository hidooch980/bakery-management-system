<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * اتصال حساب «برق من» مدیر و بازه‌های خاموشی امروز و فردا.
 * توکن فقط رمزنگاری‌شده ذخیره می‌شود و هرگز در خروجی API نمی‌آید.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bargheman_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bakery_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('mobile', 20)->nullable();
            $table->text('token')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_error')->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('power_outage_schedules', function (Blueprint $table) {
            // همهٔ بازه‌های امروز و فردا؛ ستون‌های قدیمی برای سازگاری اپ قبلی می‌مانند.
            $table->json('windows')->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('power_outage_schedules', function (Blueprint $table) {
            $table->dropColumn('windows');
        });
        Schema::dropIfExists('bargheman_connections');
    }
};
