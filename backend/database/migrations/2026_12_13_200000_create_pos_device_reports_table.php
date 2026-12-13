<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * گزارش روز قبل دستگاه کارتخوان: فروشنده هر صبح از صفحهٔ «گزارش از
 * سامانه» دستگاه عکس می‌گیرد و تعداد نان تافتون و مبلغ خیرات را می‌نویسد.
 *
 * مبلغ خیرات مثل همهٔ مبلغ‌های دیگر به تومان ذخیره می‌شود؛ اپ عدد ریالیِ
 * صفحهٔ دستگاه را پیش از فرستادن به تومان برمی‌گرداند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_device_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bakery_id')->constrained('bakeries')->cascadeOnDelete();
            $table->date('report_date');
            // تعداد نان تافتون: عدد سبز داخل پرانتز پایین صفحهٔ دستگاه.
            $table->unsignedInteger('bread_count');
            // به تومان، مثل همهٔ ستون‌های پولی.
            $table->unsignedBigInteger('charity_amount')->default(0);
            $table->string('photo_path');
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->unique(['bakery_id', 'report_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_device_reports');
    }
};
