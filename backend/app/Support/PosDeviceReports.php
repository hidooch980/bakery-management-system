<?php

namespace App\Support;

use App\Models\ChaneEntry;
use App\Models\Holiday;
use App\Models\PosDeviceReport;
use App\Models\Sale;
use Illuminate\Support\Carbon;

/**
 * حساب‌های گزارش روز قبل دستگاه کارتخوان، یک جا، تا اپ فروشنده، گزارش
 * مدیر و خانهٔ مدیر یک جواب بدهند.
 *
 * همهٔ مبلغ‌ها به تومان‌اند (واحد ذخیره). دستگاه هر شب ساعت ۲۱:۳۰ گزارش
 * روزش را می‌بندد، پس صبح هر روز گزارش آخرین روز کاری قبل فرستاده می‌شود.
 */
final class PosDeviceReports
{
    /** برای پیدا کردن آخرین روز کاری، حداکثر چند روز عقب برویم. */
    public const LOOKBACK_DAYS = 7;

    /** نانینو خیرات را هر ۵ روز یک بار واریز می‌کند. */
    public const CHARITY_WINDOW_DAYS = 5;

    /** آخرین روز کاری پیش از امروز: دیروز، مگر اینکه تعطیل ثبت شده باشد. */
    public static function targetDate(?Carbon $now = null): Carbon
    {
        $cursor = ($now ?? now())->copy()->startOfDay()->subDay();
        $first = $cursor->copy();
        for ($i = 0; $i < self::LOOKBACK_DAYS; $i++) {
            if (! self::isHoliday($cursor)) {
                return $cursor;
            }
            $cursor->subDay();
        }

        return $first;
    }

    private static function isHoliday(Carbon $date): bool
    {
        try {
            return Holiday::query()->whereDate('date', $date->toDateString())->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /** نان کارتخوانِ ثبت‌شدهٔ ما در هر روز بازه: [Y-m-d => تعداد]. */
    public static function cardBreadByDay(Carbon $from, Carbon $to): array
    {
        return Sale::query()
            ->where('payment_type', 'card')
            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->get(['bread_count', 'created_at'])
            ->groupBy(fn (Sale $s) => $s->created_at->toDateString())
            ->map(fn ($rows) => (int) $rows->sum('bread_count'))
            ->all();
    }

    /**
     * کل چانه‌های ثبت‌شدهٔ هر روز: [Y-m-d => تعداد].
     *
     * نان دستگاه از کل چانهٔ همان روز بیشتر نمی‌شود؛ اگر شد، یا چانه کم
     * ثبت شده یا دستگاه نانی را حساب کرده که پخته نشده.
     */
    public static function chaneByDay(Carbon $from, Carbon $to): array
    {
        return ChaneEntry::query()
            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->get(['chane_count', 'created_at'])
            ->groupBy(fn (ChaneEntry $c) => $c->created_at->toDateString())
            ->map(fn ($rows) => (int) $rows->sum('chane_count'))
            ->all();
    }

    public static function breadPrice(): float
    {
        return (float) (CurrentBakery::get()?->bread_price ?? 0);
    }

    /** مبلغ کل گزارش دستگاه (تومان). */
    public static function totalAmount(int $breadCount): float
    {
        return round($breadCount * self::breadPrice(), 2);
    }

    /** دریافتی نانوا که نانینو فردا واریز می‌کند: کل منهای خیرات (تومان). */
    public static function bakerPayout(int $breadCount, int $charity): float
    {
        return max(0.0, self::totalAmount($breadCount) - $charity);
    }

    /** آنچه فروشنده می‌بیند؛ نان کارتخوانِ ثبت ما عمداً اینجا نیست. */
    public static function sellerJson(PosDeviceReport $r): array
    {
        return [
            'id' => $r->id,
            'report_date' => $r->report_date->toDateString(),
            'bread_count' => (int) $r->bread_count,
            'charity_amount' => (int) $r->charity_amount,
            'note' => $r->note,
            'photo_url' => $r->photo_url,
            'submitted_at' => $r->submitted_at?->toIso8601String(),
        ];
    }

    /**
     * هشدار کوچک خانهٔ مدیر: null وقتی گزارش آخرین روز کاری آمده و با ثبت
     * ما می‌خواند. روزی که هیچ فروشی ثبت نشده (مغازه بسته بوده) هشدار ندارد.
     */
    public static function ownerAlert(?Carbon $now = null): ?array
    {
        try {
            $date = self::targetDate($now);
            $recorded = self::cardBreadByDay($date, $date)[$date->toDateString()] ?? 0;
            $report = PosDeviceReport::query()->whereDate('report_date', $date->toDateString())->first();
        } catch (\Throwable) {
            return null;
        }

        if ($report === null) {
            $hadSales = Sale::query()
                ->whereBetween('created_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
                ->exists();
            if (! $hadSales) {
                return null;
            }

            return [
                'status' => 'missing',
                'report_date' => $date->toDateString(),
                'report_date_label' => Jalali::date($date),
                'device_bread_count' => null,
                'recorded_card_bread_count' => $recorded,
                'diff' => null,
            ];
        }

        $diff = (int) $report->bread_count - $recorded;
        if ($diff === 0) {
            return null;
        }

        return [
            'status' => 'mismatch',
            'report_date' => $date->toDateString(),
            'report_date_label' => Jalali::date($date),
            'device_bread_count' => (int) $report->bread_count,
            'recorded_card_bread_count' => $recorded,
            'diff' => $diff,
        ];
    }
}
