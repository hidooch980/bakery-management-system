<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * دستهٔ «برداشت مالک» برای هزینه‌ها.
 *
 * فقط مقدار تازه به فهرست ستون اضافه می‌شود؛ هیچ ردیفی جابه‌جا نمی‌شود.
 * اینکه کدام ردیف «سایر» برداشت شخصی است تصمیم مالک است و با دست
 * عوض می‌شود، نه با این مهاجرت.
 */
return new class extends Migration
{
    private const BEFORE = [
        'flour', 'fuel', 'utilities', 'rent', 'maintenance', 'salary',
        'freight', 'unloading', 'salt', 'dough', 'insurance', 'tax',
        'equipment', 'packaging', 'other',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            return;
        }

        $this->setEnum([...self::BEFORE, 'owner_drawing']);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            return;
        }

        // ردیفی که مالک به این دسته برده، بی‌صدا به «سایر» برنمی‌گردد.
        if (DB::table('expenses')->where('category', 'owner_drawing')->exists()) {
            throw new RuntimeException('ردیف‌هایی با دستهٔ «برداشت مالک» هست؛ اول با دست دسته‌شان را عوض کنید.');
        }

        $this->setEnum(self::BEFORE);
    }

    private function setEnum(array $values): void
    {
        $list = collect($values)->map(fn ($v) => "'".$v."'")->implode(',');

        DB::statement("ALTER TABLE expenses MODIFY category ENUM({$list}) NOT NULL");
    }
};
