<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * جدول برنامه و وضعیت خاموشی برق مناطق (مانند شهر هیدوچ و شهر سیب)
 * برای نمایش در کارت صفحهٔ اصلی خانهٔ مدیر.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('power_outage_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bakery_id')->constrained('bakeries')->cascadeOnDelete();
            $table->string('area_key', 40);
            $table->string('area_name', 100);
            $table->string('bill_id', 32)->nullable();
            // وضعیت: unknown (بررسی نشده)، normal (بدون خاموشی)، scheduled (خاموشی برنامه‌ریزی‌شده).
            $table->string('status', 20)->default('unknown');
            $table->date('outage_date')->nullable();
            $table->string('start_time', 5)->nullable();
            $table->string('end_time', 5)->nullable();
            $table->string('reason', 255)->nullable();
            // منبع: manual (ثبت دستی) یا bargheman (استعلام از سامانه برق من).
            $table->string('source', 30)->default('manual');
            $table->timestamp('checked_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['bakery_id', 'area_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('power_outage_schedules');
    }
};
