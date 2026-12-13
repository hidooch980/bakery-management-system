<?php

namespace App\Support;

use App\Models\DoughEntry;
use App\Models\Sale;
use App\Support\Reports\Fa;
use App\Support\Reports\Figures;
use Illuminate\Support\Carbon;

/**
 * خبر هفتگی «بازده یا کسری چند هفته پشت سر هم بدتر شده».
 *
 * روند ماهانه روی خانهٔ مدیر هست، ولی کسی هر هفته آن را باز نمی‌کند. اینجا سه
 * هفتهٔ کاملِ شنبه تا جمعه کنار هم گذاشته می‌شود و فقط وقتی پیام می‌آید که
 * هر دو قدم پشت سر هم بدتر شده باشد و مجموع افت از حد گذشته باشد.
 *
 * هفتهٔ کم‌کار (تعطیلی، چند روز بی‌ثبت) حساب نمی‌شود، چون میانگینش دروغ
 * می‌گوید. اگر همین روند هفتهٔ پیش هم برقرار بود، دوباره خبر نمی‌دهد: خبر
 * برای شروعِ هر روند بد است، نه هر هفتهٔ آن. بی‌نیاز از ستون یا جدول است.
 */
final class TrendAlert
{
    /** هفته‌هایی که کنار هم می‌گذاریم: قدیمی‌ترین تا تازه‌ترین. */
    public const WEEKS = 3;

    /** هفتهٔ کاری: دست‌کم این‌قدر روز ثبت دارد. */
    public const MIN_DAYS = 3;

    /** هفتهٔ بازده: دست‌کم این‌قدر کیسه خمیر شده. */
    public const MIN_BAGS = 20;

    /** بازده: افت کل در سه هفته، و افت هر قدم (چانه در کیسه). */
    public const YIELD_TOTAL_DROP = 2.0;

    public const YIELD_STEP_DROP = 0.5;

    /** کسری: افزایش کل در سه هفته، افزایش هر قدم، و کمترین کسریِ هفتهٔ تازه (نان در روز). */
    public const SHORTAGE_TOTAL_RISE = 10.0;

    public const SHORTAGE_STEP_RISE = 3.0;

    public const SHORTAGE_MIN_NOW = 25.0;

    /**
     * @return array{week_end: Carbon, yield: ?array<int, float>, shortage: ?array<int, float>}|null
     *                                                                                               null وقتی چیزی برای گفتن نیست
     */
    public static function evaluate(Carbon $ref): ?array
    {
        $lastEnd = self::weekStart($ref)->subDay()->endOfDay();

        $yield = self::yieldWorsening($lastEnd) && ! self::yieldWorsening($lastEnd->copy()->subWeek())
            ? self::series($lastEnd, 'yield') : null;
        $shortage = self::shortageWorsening($lastEnd) && ! self::shortageWorsening($lastEnd->copy()->subWeek())
            ? self::series($lastEnd, 'shortage') : null;

        if ($yield === null && $shortage === null) {
            return null;
        }

        return ['week_end' => $lastEnd, 'yield' => $yield, 'shortage' => $shortage];
    }

    public static function message(array $found): string
    {
        $lines = [
            '📉 روند بد سه هفته — '.(string) (CurrentBakery::get()?->name ?? ''),
            'هفته‌های کامل تا جمعهٔ '.Fa::digits((string) Jalali::format($found['week_end'], 'j F')).':',
        ];

        if ($found['yield'] !== null) {
            $lines[] = '• بازده: '.self::arrow($found['yield'], 1).' چانه در کیسه';
        }
        if ($found['shortage'] !== null) {
            $lines[] = '• کسری روزانه: '.self::arrow($found['shortage'], 0).' نان در روز';
        }

        $lines[] = match (true) {
            $found['yield'] !== null && $found['shortage'] !== null => '👉 وزن چانه و علت کسری را در «بازده و ضایعات» ببینید.',
            $found['yield'] !== null => '👉 وزن چانه و کار خمیرگیری را بررسی کنید.',
            default => '👉 علت کسری را در «بازده و ضایعات» ببینید.',
        };

        return implode("\n", $lines);
    }

    /** از قدیمی به تازه، مثل روند ماهانهٔ خانه: ۸۲ ← ۸۰ ← ۷۸. */
    private static function arrow(array $values, int $decimals): string
    {
        return implode(' ← ', array_map(fn (float $v) => Fa::number($v, $decimals), $values));
    }

    private static function yieldWorsening(Carbon $lastEnd): bool
    {
        $v = self::series($lastEnd, 'yield');
        if ($v === null) {
            return false;
        }

        return $v[0] - $v[1] >= self::YIELD_STEP_DROP
            && $v[1] - $v[2] >= self::YIELD_STEP_DROP
            && $v[0] - $v[2] >= self::YIELD_TOTAL_DROP;
    }

    private static function shortageWorsening(Carbon $lastEnd): bool
    {
        $v = self::series($lastEnd, 'shortage');
        if ($v === null) {
            return false;
        }

        return $v[1] - $v[0] >= self::SHORTAGE_STEP_RISE
            && $v[2] - $v[1] >= self::SHORTAGE_STEP_RISE
            && $v[2] - $v[0] >= self::SHORTAGE_TOTAL_RISE
            && $v[2] >= self::SHORTAGE_MIN_NOW;
    }

    /**
     * عددِ هر سه هفتهٔ منتهی به $lastEnd، یا null اگر یکی‌شان کم‌کار بود.
     *
     * @return array<int, float>|null
     */
    private static function series(Carbon $lastEnd, string $metric): ?array
    {
        $out = [];
        for ($i = self::WEEKS - 1; $i >= 0; $i--) {
            $to = $lastEnd->copy()->subWeeks($i)->endOfDay();
            $from = $to->copy()->subDays(6)->startOfDay();
            $value = $metric === 'yield' ? self::weekYield($from, $to) : self::weekShortage($from, $to);
            if ($value === null) {
                return null;
            }
            $out[] = $value;
        }

        return $out;
    }

    /** چانه در کیسهٔ هفته؛ null برای هفتهٔ کم‌کار. */
    private static function weekYield(Carbon $from, Carbon $to): ?float
    {
        $days = (int) DoughEntry::query()->whereBetween('created_at', [$from, $to])
            ->selectRaw('count(distinct date(created_at)) as c')->value('c');
        $prod = Figures::production($from, $to);

        return $days >= self::MIN_DAYS && $prod['bags'] >= self::MIN_BAGS ? $prod['per_bag'] : null;
    }

    /** نان کسری در روزِ هفته (بر روزهای دارای فروش)؛ null برای هفتهٔ کم‌کار. */
    private static function weekShortage(Carbon $from, Carbon $to): ?float
    {
        $days = (int) Sale::query()->whereBetween('created_at', [$from, $to])
            ->selectRaw('count(distinct date(created_at)) as c')->value('c');
        if ($days < self::MIN_DAYS) {
            return null;
        }

        return round(Figures::shortfallLoaves(Figures::salesByType($from, $to)) / $days, 1);
    }

    /** شنبهٔ هفته‌ای که این روز در آن است. */
    private static function weekStart(Carbon $day): Carbon
    {
        return $day->copy()->startOfDay()->subDays(($day->dayOfWeek + 1) % 7);
    }
}
