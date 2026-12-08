<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ثبت‌های کوچکی که عددهای خانهٔ مدیر را درست می‌کنند، و آیتم «تسویهٔ بدهی
 * فروشنده از این حقوق».
 *
 * - چانه‌گیر: چه کسی چانه را گرفت، جدا از کسی که آن را ثبت کرد.
 * - سطح واقعی باک: اندازه‌گیری واقعی، که برآورد باک از آن به بعد حساب شود.
 * - حقوق: کلید تسویهٔ بدهی فروشنده (پیش‌فرض خاموش) و مبلغی که کم شد.
 *
 * هیچ دادهٔ موجودی عوض نمی‌شود: ستون‌ها خالی یا صفر و کلید خاموش اضافه
 * می‌شوند، پس هیچ فیش پرداخت‌شده‌ای دوباره حساب نمی‌شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('chane_entries', 'chane_gir_id')) {
            Schema::table('chane_entries', function (Blueprint $table) {
                $table->foreignId('chane_gir_id')->nullable()->after('user_id')
                    ->constrained('users')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('diesel_tank_readings')) {
            Schema::create('diesel_tank_readings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bakery_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->decimal('litres', 12, 2);
                // برآورد این لحظه، برای اینکه بعداً معلوم باشد اندازه‌گیری چقدر با عدد سیستم فرق داشت.
                $table->decimal('estimated_litres', 12, 2)->nullable();
                $table->dateTime('measured_at');
                $table->string('note', 500)->nullable();
                $table->timestamps();
                $table->index(['bakery_id', 'measured_at']);
            });
        }

        Schema::table('salary_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('salary_payments', 'recover_seller_debt')) {
                $table->boolean('recover_seller_debt')->default(false)->after('recover_bread');
            }
            if (! Schema::hasColumn('salary_payments', 'seller_debt_deduction')) {
                $table->decimal('seller_debt_deduction', 14, 2)->default(0)->after('bread_deduction');
            }
        });

        if (! Schema::hasColumn('seller_settlements', 'salary_payment_id')) {
            Schema::table('seller_settlements', function (Blueprint $table) {
                $table->foreignId('salary_payment_id')->nullable()->after('settlement_request_id')
                    ->constrained('salary_payments')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('seller_settlements', 'salary_payment_id')) {
            Schema::table('seller_settlements', function (Blueprint $table) {
                $table->dropConstrainedForeignId('salary_payment_id');
            });
        }
        Schema::table('salary_payments', function (Blueprint $table) {
            foreach (['recover_seller_debt', 'seller_debt_deduction'] as $column) {
                if (Schema::hasColumn('salary_payments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        Schema::dropIfExists('diesel_tank_readings');
        if (Schema::hasColumn('chane_entries', 'chane_gir_id')) {
            Schema::table('chane_entries', function (Blueprint $table) {
                $table->dropConstrainedForeignId('chane_gir_id');
            });
        }
    }
};
