<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * تأیید شناسهٔ شهر سیب: شناسهٔ 7030068209120 بازهٔ خاموشی فردا را
 * برگرداند و طبق توافق مالک همان «شهر سیب» ماند. وضعیت و بازه‌های
 * ردیف «شهر سیب ۲» به ردیف سیب منتقل و ردیف تکراری حذف می‌شود تا
 * کارت فقط یک شهر سیب نشان دهد و چک ساعتی همان شناسه را بگیرد.
 */
return new class extends Migration
{
    public function up(): void
    {
        $confirmedBillId = '7030068209120';

        $sib2Rows = DB::table('power_outage_schedules')
            ->where('area_key', 'sib2')
            ->get();

        foreach ($sib2Rows as $sib2) {
            $state = [
                'area_name' => 'شهر سیب',
                'bill_id' => $confirmedBillId,
                'status' => $sib2->status,
                'outage_date' => $sib2->outage_date,
                'start_time' => $sib2->start_time,
                'end_time' => $sib2->end_time,
                'reason' => $sib2->reason,
                'windows' => $sib2->windows,
                'last_error' => $sib2->last_error ?? null,
                'last_attempt_at' => $sib2->last_attempt_at ?? null,
                'bill_in_account' => $sib2->bill_in_account ?? null,
                'source' => $sib2->source,
                'checked_at' => $sib2->checked_at,
                'updated_by' => $sib2->updated_by,
                'updated_at' => now(),
            ];

            $existing = DB::table('power_outage_schedules')
                ->where('bakery_id', $sib2->bakery_id)
                ->where('area_key', 'sib')
                ->exists();

            if ($existing) {
                DB::table('power_outage_schedules')
                    ->where('bakery_id', $sib2->bakery_id)
                    ->where('area_key', 'sib')
                    ->update($state);
                DB::table('power_outage_schedules')->where('id', $sib2->id)->delete();
            } else {
                DB::table('power_outage_schedules')
                    ->where('id', $sib2->id)
                    ->update(array_merge($state, ['area_key' => 'sib']));
            }
        }

        // نانوایی‌هایی که ردیف سیب ۲ ندارند: شناسه و نام ردیف سیب تأیید می‌شود.
        DB::table('power_outage_schedules')
            ->where('area_key', 'sib')
            ->update([
                'area_name' => 'شهر سیب',
                'bill_id' => $confirmedBillId,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // برگشت‌پذیر نیست: شناسهٔ قبلی طبق توافق مالک کنار گذاشته شد.
    }
};
