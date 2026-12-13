<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * عکس گزارش دستگاه بعد از ۳ ماه پاک می‌شود و ردیف و عددهایش می‌ماند؛
 * پس photo_path باید خالی‌شدنی باشد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_device_reports', function (Blueprint $table) {
            $table->string('photo_path')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('pos_device_reports', function (Blueprint $table) {
            $table->string('photo_path')->nullable(false)->default('')->change();
        });
    }
};
