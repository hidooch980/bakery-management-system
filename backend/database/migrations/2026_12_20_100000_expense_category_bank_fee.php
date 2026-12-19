<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * دستهٔ «کارمزد بانکی» برای هزینه‌ها.
 *
 * هنگام ثبت کارمزد انتقال در پرداخت‌های خروجی، اصل مبلغ به حساب شخص یا
 * طرف حساب می‌نشیند و کارمزد جداگانه با این دسته از همان حساب بانکی کسر
 * می‌شود تا موجودی بانک بدون مغایرت بماند.
 */
return new class extends Migration
{
    private const BEFORE = [
        'flour', 'fuel', 'utilities', 'rent', 'maintenance', 'salary',
        'freight', 'unloading', 'salt', 'dough', 'insurance', 'tax',
        'equipment', 'packaging', 'other', 'owner_drawing',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            return;
        }

        $this->setEnum([...self::BEFORE, 'bank_fee']);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            return;
        }

        if (DB::table('expenses')->where('category', 'bank_fee')->exists()) {
            throw new RuntimeException('ردیف‌هایی با دستهٔ «کارمزد بانکی» هست؛ اول با دست دسته‌شان را عوض کنید.');
        }

        $this->setEnum(self::BEFORE);
    }

    private function setEnum(array $values): void
    {
        $list = collect($values)->map(fn ($v) => "'".$v."'")->implode(',');

        DB::statement("ALTER TABLE expenses MODIFY category ENUM({$list}) NOT NULL");
    }
};
