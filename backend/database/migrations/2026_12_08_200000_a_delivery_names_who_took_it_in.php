<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «ثبت تحویل بار برای فروشنده»: چه کسی بار را تحویل گرفت، و آیا قیمتش هنوز
 * مانده است.
 *
 * فقط ستون تازه اضافه می‌شود و به هیچ ردیف موجودی دست نمی‌خورد. تحویل‌های
 * قدیمی تحویل‌گیرنده ندارند (همان «ثبت: مدیر» می‌مانند) و همه قیمت‌دارند،
 * پس پیش‌فرض «منتظر قیمت نیست» است.
 */
return new class extends Migration
{
    private const TABLES = ['purchases', 'diesel_deliveries'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasTable($name)) {
                continue;
            }

            Schema::table($name, function (Blueprint $table) use ($name) {
                if (! Schema::hasColumn($name, 'received_by')) {
                    $table->foreignId('received_by')->nullable()->after('user_id')
                        ->constrained('users')->nullOnDelete();
                }

                if (! Schema::hasColumn($name, 'price_pending')) {
                    $table->boolean('price_pending')->default(false)->after('received_by');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasTable($name)) {
                continue;
            }

            Schema::table($name, function (Blueprint $table) use ($name) {
                if (Schema::hasColumn($name, 'received_by')) {
                    $table->dropConstrainedForeignId('received_by');
                }

                if (Schema::hasColumn($name, 'price_pending')) {
                    $table->dropColumn('price_pending');
                }
            });
        }
    }
};
