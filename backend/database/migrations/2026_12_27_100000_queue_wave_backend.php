<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * موج صف ۱۴۰۵/۱۰/۰۶: ستون‌ها و جدول‌هایی که نیمهٔ بک‌اند صف لازم دارد.
 *
 * هر افزوده یا جای خالیِ واقعی است (عکس رسید هزینه، بودجهٔ ماهانه،
 * سفارش تلفنی، درخواست مرخصی، شمارش تنور، همگام‌سازی آفلاین) یا
 * مغایرت‌گیری نانینو را کامل می‌کند (مبلغ و تعداد دستگاه، اختلاف،
 * دلیل‌ها و تأیید مدیر). هیچ دادهٔ نمونه‌ای اینجا ساخته نمی‌شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_device_reports', function (Blueprint $table) {
            // مبلغ و تعداد تراکنشِ خودِ دستگاه؛ تا امروز فقط تعداد نان بود
            // و مغایرت مبلغی با فروش کارتخوانِ ثبت‌شده ممکن نبود.
            $table->decimal('device_amount', 14, 2)->nullable();
            $table->unsignedInteger('transaction_count')->nullable();
            $table->foreignId('seller_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reconciliation_status', 20)->default('pending');
            $table->decimal('difference_amount', 14, 2)->nullable();
            $table->integer('difference_count')->nullable();
            $table->json('reason_breakdown')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->index(['bakery_id', 'report_date'], 'pos_reports_bakery_date_idx');
        });

        Schema::table('settlement_requests', function (Blueprint $table) {
            // عکس دستگاه روی همان سند تسویه می‌نشیند، نه در فهرستی جدا.
            $table->foreignId('pos_device_report_id')->nullable()
                ->constrained('pos_device_reports')->nullOnDelete();
            $table->string('device_photo_path')->nullable();
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->string('receipt_photo_path')->nullable();
            $table->index(['bakery_id', 'spent_on'], 'expenses_bakery_spent_idx');
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->string('receipt_photo_path')->nullable();
            $table->string('factory_name')->nullable();
        });

        Schema::table('inventory_movements', function (Blueprint $table) {
            // ورود کیسه با کارخانه و تاریخ و عکس رسید تحویل.
            $table->string('factory_name')->nullable();
            $table->date('received_on')->nullable();
            $table->string('receipt_photo_path')->nullable();
            $table->index(['inventory_item_id', 'created_at'], 'inv_movements_item_created_idx');
        });

        Schema::table('customers', function (Blueprint $table) {
            // سهمیهٔ روزانهٔ مشتری ثابت و مهلت پرداخت نسیه (روز).
            $table->unsignedInteger('daily_quota')->nullable();
            $table->unsignedInteger('credit_due_days')->nullable();
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->date('due_on')->nullable();
            // برگشت آخرین فروش: ردیف می‌ماند و دلیلش رویش نوشته می‌شود،
            // تا دفتر فروش بی‌صدا کوتاه نشود.
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['bakery_id', 'created_at'], 'sales_bakery_created_idx');
            $table->index(['bakery_id', 'user_id', 'created_at'], 'sales_bakery_seller_created_idx');
            $table->index(['bakery_id', 'payment_type', 'created_at'], 'sales_bakery_pay_created_idx');
        });

        Schema::table('chane_entries', function (Blueprint $table) {
            // وزن واقعی هر چانه، اگر شاطر وزن کرده باشد؛ انحراف از
            // استاندارد تنظیمات در پاسخ حساب می‌شود.
            $table->decimal('actual_chane_weight_kg', 8, 3)->nullable();
            $table->index(['bakery_id', 'created_at'], 'chane_bakery_created_idx');
        });

        Schema::table('dough_entries', function (Blueprint $table) {
            $table->unsignedInteger('rest_minutes')->nullable();
            $table->index(['bakery_id', 'created_at'], 'dough_bakery_created_idx');
        });

        Schema::table('bakeries', function (Blueprint $table) {
            // کارت‌به‌کارت (پیامک بانکی) را مدیر روشن/خاموش می‌کند؛
            // مغازه‌ای که تا امروز از آن استفاده می‌کرده روشن می‌ماند و
            // خاموش‌کردن یعنی هیچ پیامکی ثبت نمی‌شود (بسته‌ماندن امن).
            $table->boolean('card_to_card_enabled')->default(true);
            $table->unsignedInteger('dough_rest_minutes')->default(60);
            $table->decimal('chane_weight_tolerance_percent', 5, 2)->default(5);
        });

        Schema::table('incomes', function (Blueprint $table) {
            $table->index(['bakery_id', 'received_on'], 'incomes_bakery_received_idx');
        });

        Schema::table('attendances', function (Blueprint $table) {
            $table->index(['bakery_id', 'date'], 'attendances_bakery_date_idx');
        });

        Schema::create('monthly_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bakery_id')->index();
            $table->date('month_start');
            // خالی یعنی بودجهٔ کل ماه؛ پر یعنی بودجهٔ همان دستهٔ هزینه.
            $table->string('category')->nullable();
            $table->decimal('amount', 14, 2);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['bakery_id', 'month_start', 'category'], 'monthly_budget_unique');
        });

        Schema::create('phone_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bakery_id')->index();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_name');
            $table->string('phone', 20)->nullable();
            $table->unsignedInteger('bread_count');
            $table->timestamp('scheduled_at');
            $table->string('note')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('reminded_at')->nullable();
            // پیامک آماده‌شدن: sent یا not_sent؛ بدون سرویس‌دهنده هرگز
            // «فرستاده شد» گفته نمی‌شود.
            $table->string('sms_status', 20)->default('not_sent');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['bakery_id', 'scheduled_at'], 'phone_orders_bakery_sched_idx');
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bakery_id')->index();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            $table->string('reason')->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::create('oven_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bakery_id')->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('bread_count');
            $table->timestamp('started_at');
            $table->timestamp('exited_at')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['bakery_id', 'started_at'], 'oven_batches_bakery_started_idx');
        });

        Schema::create('production_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bakery_id')->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // یادداشت سریع شاطر: کیفیت آرد، آب، نمک و مانند آن.
            $table->string('context', 30)->default('shater');
            $table->string('note');
            $table->timestamps();
        });

        Schema::create('offline_sync_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bakery_id')->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // شناسه‌ای که گوشی هنگام ثبت آفلاین ساخته؛ همان قفل
            // تکرارنشدن است، نه زمان رسیدن درخواست.
            $table->string('uuid', 64);
            $table->string('type', 30);
            $table->json('payload');
            $table->string('status', 20);
            $table->unsignedBigInteger('result_id')->nullable();
            $table->string('message')->nullable();
            $table->timestamp('client_created_at')->nullable();
            $table->timestamps();
            $table->unique(['bakery_id', 'uuid'], 'offline_sync_uuid_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_sync_items');
        Schema::dropIfExists('production_notes');
        Schema::dropIfExists('oven_batches');
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('phone_orders');
        Schema::dropIfExists('monthly_budgets');

        Schema::table('attendances', fn (Blueprint $t) => $t->dropIndex('attendances_bakery_date_idx'));
        Schema::table('incomes', fn (Blueprint $t) => $t->dropIndex('incomes_bakery_received_idx'));
        Schema::table('bakeries', fn (Blueprint $t) => $t->dropColumn([
            'card_to_card_enabled', 'dough_rest_minutes', 'chane_weight_tolerance_percent',
        ]));
        Schema::table('dough_entries', function (Blueprint $t) {
            $t->dropIndex('dough_bakery_created_idx');
            $t->dropColumn('rest_minutes');
        });
        Schema::table('chane_entries', function (Blueprint $t) {
            $t->dropIndex('chane_bakery_created_idx');
            $t->dropColumn('actual_chane_weight_kg');
        });
        Schema::table('sales', function (Blueprint $t) {
            $t->dropIndex('sales_bakery_created_idx');
            $t->dropIndex('sales_bakery_seller_created_idx');
            $t->dropIndex('sales_bakery_pay_created_idx');
            $t->dropForeign(['voided_by']);
            $t->dropColumn(['due_on', 'voided_at', 'void_reason', 'voided_by']);
        });
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['daily_quota', 'credit_due_days']));
        Schema::table('inventory_movements', function (Blueprint $t) {
            $t->dropIndex('inv_movements_item_created_idx');
            $t->dropColumn(['factory_name', 'received_on', 'receipt_photo_path']);
        });
        Schema::table('purchases', fn (Blueprint $t) => $t->dropColumn(['receipt_photo_path', 'factory_name']));
        Schema::table('expenses', function (Blueprint $t) {
            $t->dropIndex('expenses_bakery_spent_idx');
            $t->dropColumn('receipt_photo_path');
        });
        Schema::table('settlement_requests', function (Blueprint $t) {
            $t->dropForeign(['pos_device_report_id']);
            $t->dropColumn(['pos_device_report_id', 'device_photo_path']);
        });
        Schema::table('pos_device_reports', function (Blueprint $t) {
            $t->dropIndex('pos_reports_bakery_date_idx');
            $t->dropForeign(['seller_id']);
            $t->dropForeign(['approved_by']);
            $t->dropColumn([
                'device_amount', 'transaction_count', 'seller_id', 'reconciliation_status',
                'difference_amount', 'difference_count', 'reason_breakdown',
                'approved_by', 'approved_at',
            ]);
        });
    }
};
