<?php

namespace App\Support;

use App\Models\DieselAllocation;
use App\Models\DieselDelivery;
use App\Models\DoughEntry;
use App\Models\FlourAllocation;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Sale;
use App\Support\Reports\ReportPeriod;
use Illuminate\Support\Carbon;

/**
 * گزارش کامل آرد و گازوئیل: هر عدد از ثبت واقعی می‌آید و هرجا منبعی
 * نیست null برمی‌گردد تا اپ صادقانه «ثبت نشده» نشان دهد، نه عدد ساخته.
 *
 * مصرف آرد = کیسه‌های خمیر ثبت‌شده؛ مصرف گازوئیل = همان کیسه‌ها × نرخ
 * لیتر هر کیسهٔ سهمیه (برآورد، مثل بقیهٔ سیستم)؛ نان = فروش ثبت‌شده.
 */
class FlourDieselReportData
{
    public static function build(?Carbon $now = null, ?ReportPeriod $period = null): array
    {
        $now = ($now ?? now())->copy();
        $today = $now->copy()->startOfDay();
        $monthStart = FlourAllocation::monthStartFor($today);
        $prevMonthStart = FlourAllocation::monthStartFor($monthStart->copy()->subDay());
        // مقایسهٔ منصفانه: ماه قبل فقط تا همان روزِ ماه جاری.
        $elapsedDays = $monthStart->diffInDays($today);
        $prevSameEnd = $prevMonthStart->copy()->addDays($elapsedDays)->endOfDay();

        $bagWeight = DoughFormula::fromBakery()->bagWeightKg;
        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
        $stockKg = round((float) $flour->balance, 2);
        $stockBags = $bagWeight > 0 ? round($stockKg / $bagWeight, 2) : null;
        $lowBags = 10.0;

        $bagsBetween = fn (Carbon $from, Carbon $to) => round((float) DoughEntry::query()
            ->whereBetween('created_at', [$from, $to])->sum('bag_count'), 2);
        $breadBetween = fn (Carbon $from, Carbon $to) => (int) Sale::query()
            ->whereBetween('created_at', [$from, $to])->sum('bread_count');

        $bagsToday = $bagsBetween($today, $now);
        $bagsMonth = $bagsBetween($monthStart, $now);
        $bagsPrevSame = $bagsBetween($prevMonthStart, $prevSameEnd);
        $breadToday = $breadBetween($today, $now);
        $breadMonth = $breadBetween($monthStart, $now);
        $breadPerBag = $bagsMonth > 0 && $breadMonth > 0
            ? round($breadMonth / $bagsMonth, 1) : null;

        $rate = (float) DieselAllocation::rateInForce();
        $dieselToday = round($bagsToday * $rate, 2);
        $dieselMonth = round($bagsMonth * $rate, 2);
        $dieselPrevSame = round($bagsPrevSame * $rate, 2);
        $tankState = DieselLedger::tankState($now);
        $tank = $tankState['litres'];
        $daysElapsed = $elapsedDays + 1;
        $avgDailyDiesel = $dieselMonth > 0 ? $dieselMonth / $daysElapsed : null;
        $tankDaysLeft = $tankState['days_left'];

        // آخرین ورود آرد: خرید ثبت‌شده با کارخانه و قیمت؛ نبودش یعنی ثبت نشده.
        $lastPurchase = Purchase::query()
            ->whereHas('items', fn ($q) => $q->where('inventory_item_id', $flour->id))
            ->with(['items' => fn ($q) => $q->where('inventory_item_id', $flour->id)])
            ->orderByDesc('purchased_on')->orderByDesc('id')->first();
        $lastFlourIn = null;
        $flourBagPrice = null;
        if ($lastPurchase) {
            $item = $lastPurchase->items->first();
            $bags = (float) ($item?->bags ?? 0);
            $kg = (float) ($item?->quantity_kg ?? 0);
            if ($bags <= 0 && $kg > 0 && $bagWeight > 0) {
                $bags = round($kg / $bagWeight, 2);
            }
            $amount = (float) ($item?->amount ?? 0);
            $flourBagPrice = $bags > 0 && $amount > 0 ? round($amount / $bags) : null;
            $lastFlourIn = [
                'date_label' => AppCalendar::date($lastPurchase->purchased_on),
                'bags' => $bags > 0 ? $bags : null,
                'kg' => $kg > 0 ? round($kg, 2) : ($bags > 0 && $bagWeight > 0 ? round($bags * $bagWeight, 2) : null),
                'factory' => $lastPurchase->factory_name ?: null,
                'amount' => $amount > 0 ? round($amount) : null,
            ];
        }

        $lastDelivery = DieselDelivery::query()
            ->orderByDesc('received_on')->orderByDesc('id')->first();
        $dieselLitrePrice = $lastDelivery && (float) $lastDelivery->litres > 0
            && (float) ($lastDelivery->amount ?? 0) > 0
            ? round((float) $lastDelivery->amount / (float) $lastDelivery->litres)
            : null;
        $lastDieselIn = $lastDelivery ? [
            'date_label' => AppCalendar::date($lastDelivery->received_on),
            'litres' => (float) $lastDelivery->litres,
            'amount' => (float) ($lastDelivery->amount ?? 0) > 0 ? round((float) $lastDelivery->amount) : null,
            'price_per_litre' => $dieselLitrePrice,
        ] : null;

        $bakery = CurrentBakery::get();
        $breadPrice = $bakery && (float) ($bakery->bread_price ?? 0) > 0
            ? (float) $bakery->bread_price : null;
        $flourCostPerBread = $flourBagPrice && $breadPerBag
            ? round($flourBagPrice / $breadPerBag) : null;
        $dieselCostPerBread = $dieselLitrePrice && $breadPerBag
            ? round($rate * $dieselLitrePrice / $breadPerBag) : null;
        $costPerBread = $flourCostPerBread !== null && $dieselCostPerBread !== null
            ? $flourCostPerBread + $dieselCostPerBread : null;
        $profitPerBag = $breadPrice && $breadPerBag && $flourBagPrice
            ? round($breadPerBag * $breadPrice - $flourBagPrice
                - ($dieselLitrePrice ? $rate * $dieselLitrePrice : 0))
            : null;

        // شیفت امروز از ساعت ثبت خمیر: قبل از ۱۴ صبح، بعدش عصر.
        $shift = function (bool $morning) use ($today, $now, $rate, $breadBetween) {
            $from = $morning ? $today : $today->copy()->setTime(14, 0);
            $to = $morning ? $today->copy()->setTime(13, 59, 59) : $now;
            $rows = DoughEntry::query()->with('user:id,name')
                ->whereBetween('created_at', [$from, $to])->get();
            $bags = round((float) $rows->sum('bag_count'), 2);
            $names = $rows->pluck('user.name')->filter()->unique()->values()->all();

            return [
                'bags' => $bags,
                'bread' => $breadBetween($from, $to),
                'diesel_litres' => round($bags * $rate, 2),
                'workers' => collect($names)->map(fn ($n) => ['name' => $n])->all(),
            ];
        };

        // نمودار ۷ روز اخیر.
        $series = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = $today->copy()->subDays($i);
            $bags = $bagsBetween($day, $day->copy()->endOfDay());
            $series[] = [
                'date_label' => AppCalendar::date($day),
                'weekday' => Jalali::format($day, 'l'),
                'flour_bags' => $bags,
                'diesel_litres' => round($bags * $rate, 2),
            ];
        }
        $prevWeekAvg = collect(array_slice($series, 0, 6))->avg('diesel_litres');
        $abnormal = $prevWeekAvg > 0 && $dieselToday > $prevWeekAvg * 1.5;

        $alerts = [];
        if ($stockBags !== null && $stockBags < $lowBags) {
            $alerts[] = 'موجودی آرد زیر '.(int) $lowBags.' کیسه است؛ برای ورود بعدی اقدام شود.';
        }
        if ($tankState['needs_calibration']) {
            $alerts[] = 'ماندهٔ باک با ثبت‌ها نمی‌خواند؛ سطح واقعی باک را ثبت کنید تا مبنا درست شود.';
        } elseif ($tankDaysLeft !== null && $tankDaysLeft <= 7) {
            $alerts[] = 'گازوئیل رو به اتمام است؛ حدود '.$tankDaysLeft.' روز دیگر'
                .($tankState['next_delivery_label'] ? ' ('.$tankState['next_delivery_label'].')' : '')
                .' تمام می‌شود؛ تحویل بعدی را هماهنگ کنید.';
        }
        if ($abnormal) {
            $alerts[] = 'مصرف گازوئیل امروز از میانگین روزهای قبل بالاتر است.';
        }

        $quotaRemainingKg = FlourQuota::remainingKg();

        // سهمیه و باک دو ماندهٔ جدا هستند و جدا گزارش می‌شوند.
        $allocation = DieselAllocation::current();
        $monthDeliveries = DieselLedger::deliverySummary($monthStart, $now);

        // گزارش دوره‌ای: روز، ماه شمسی یا بازهٔ انتخابی — هر دو آرد و گازوئیل.
        $period ??= ReportPeriod::of(ReportPeriod::MONTH, $now);
        $pFrom = $period->from->copy();
        $pTo = $period->to->copy()->min($now->copy()->endOfDay());
        if ($pTo->lt($pFrom)) {
            $pTo = $pFrom->copy()->endOfDay();
        }
        $pBags = $bagsBetween($pFrom, $pTo);
        $pBread = $breadBetween($pFrom, $pTo);
        $pPurchases = Purchase::query()
            ->whereBetween('purchased_on', [$pFrom->toDateString(), $pTo->toDateString()])
            ->whereHas('items', fn ($q) => $q->where('inventory_item_id', $flour->id))
            ->with(['items' => fn ($q) => $q->where('inventory_item_id', $flour->id)])
            ->get();
        $pFlourInBags = 0.0;
        $pFlourInKg = 0.0;
        $pFlourInAmount = 0.0;
        foreach ($pPurchases as $purchase) {
            foreach ($purchase->items as $item) {
                $itemBags = (float) ($item->bags ?? 0);
                $itemKg = (float) ($item->quantity_kg ?? 0);
                if ($itemBags <= 0 && $itemKg > 0 && $bagWeight > 0) {
                    $itemBags = round($itemKg / $bagWeight, 2);
                }
                if ($itemKg <= 0 && $itemBags > 0 && $bagWeight > 0) {
                    $itemKg = round($itemBags * $bagWeight, 2);
                }
                $pFlourInBags += $itemBags;
                $pFlourInKg += $itemKg;
                $pFlourInAmount += (float) ($item->amount ?? 0);
            }
        }
        $pDeliveries = DieselLedger::deliverySummary($pFrom, $pTo);
        $pSeries = [];
        $cursor = $pFrom->copy()->startOfDay();
        $lastDay = $pTo->copy()->startOfDay();
        while ($cursor->lte($lastDay) && count($pSeries) < 92) {
            $dayBags = $bagsBetween($cursor, $cursor->copy()->endOfDay());
            $pSeries[] = [
                'date_label' => AppCalendar::date($cursor),
                'weekday' => Jalali::format($cursor, 'l'),
                'flour_bags' => $dayBags,
                'flour_kg' => round($dayBags * $bagWeight, 2),
                'bread' => $breadBetween($cursor, $cursor->copy()->endOfDay()),
                'diesel_litres' => round($dayBags * $rate, 2),
            ];
            $cursor->addDay();
        }
        $periodData = [
            'kind' => $period->kind,
            'kind_label' => ReportPeriod::KINDS[$period->kind] ?? $period->kind,
            'label' => $period->label(),
            'from_label' => AppCalendar::date($pFrom),
            'to_label' => AppCalendar::date($pTo),
            'days' => $period->days(),
            'flour_bags' => $pBags,
            'flour_kg' => round($pBags * $bagWeight, 2),
            'flour_in_bags' => round($pFlourInBags, 2),
            'flour_in_kg' => round($pFlourInKg, 2),
            'flour_in_amount' => $pFlourInAmount > 0 ? round($pFlourInAmount) : null,
            'bread' => $pBread,
            'bread_per_bag' => $pBags > 0 && $pBread > 0 ? round($pBread / $pBags, 1) : null,
            'diesel_litres' => round($pBags * $rate, 2),
            'diesel_delivered_litres' => $pDeliveries['litres'],
            'diesel_deliveries_count' => $pDeliveries['count'],
            'diesel_amount' => $pDeliveries['amount'],
            'diesel_avg_price_per_litre' => $pDeliveries['avg_price_per_litre'],
            'series' => $pSeries,
            'series_truncated' => $cursor->lte($lastDay),
        ];

        return [
            'date_label' => AppCalendar::date($now),
            'flour' => [
                'stock_bags' => $stockBags,
                'stock_kg' => $stockKg,
                'bag_weight_kg' => $bagWeight,
                'low_threshold_bags' => $lowBags,
                'is_low' => $stockBags !== null && $stockBags < $lowBags,
                'today_bags' => $bagsToday,
                'today_kg' => round($bagsToday * $bagWeight, 2),
                'month_bags' => $bagsMonth,
                'month_kg' => round($bagsMonth * $bagWeight, 2),
                'bread_per_bag' => $breadPerBag,
                'bread_month' => $breadMonth,
                'last_in' => $lastFlourIn,
                'quota_remaining_kg' => round($quotaRemainingKg, 2),
                'quota_remaining_bags' => $bagWeight > 0 ? round($quotaRemainingKg / $bagWeight, 2) : null,
                'shift_morning' => $shift(true),
                'shift_evening' => $shift(false),
                'cost_per_bread' => $flourCostPerBread,
                'profit_per_bag' => $profitPerBag,
                'bag_price' => $flourBagPrice,
            ],
            'diesel' => [
                'tank_litres' => $tank,
                'tank_needs_calibration' => $tankState['needs_calibration'],
                'tank_has_reading' => $tankState['has_reading'],
                'tank_last_reading_label' => $tankState['last_reading_label'],
                'tank_days_left' => $tankDaysLeft,
                'next_delivery_label' => $tankState['next_delivery_label'],
                'real_litres_per_bag' => $tankState['real_litres_per_bag'],
                'quota_remaining_litres' => $allocation ? round((float) $allocation->remaining_litres, 2) : null,
                'quota_delivered_litres' => $allocation ? round((float) $allocation->delivered_litres, 2) : null,
                'delivery_month_count' => $monthDeliveries['count'],
                'delivery_month_litres' => $monthDeliveries['litres'],
                'delivery_month_amount' => $monthDeliveries['amount'],
                'delivery_month_avg_price' => $monthDeliveries['avg_price_per_litre'],
                'today_litres' => $dieselToday,
                'month_litres' => $dieselMonth,
                'month_daily_avg' => $avgDailyDiesel ? round($avgDailyDiesel, 1) : null,
                'litres_per_bag' => $rate,
                'per_1000_bread' => $breadMonth > 0 && $dieselMonth > 0
                    ? round($dieselMonth / $breadMonth * 1000, 1) : null,
                'last_in' => $lastDieselIn,
                'shift_morning_litres' => $shift(true)['diesel_litres'],
                'shift_evening_litres' => $shift(false)['diesel_litres'],
                'month_vs_prev_percent' => $dieselPrevSame > 0
                    ? round(($dieselMonth - $dieselPrevSame) / $dieselPrevSame * 100, 1) : null,
                'abnormal_today' => $abnormal,
                'cost_per_bread' => $dieselCostPerBread,
            ],
            'period' => $periodData,
            'cost_per_bread' => $costPerBread,
            'profit_per_bag' => $profitPerBag,
            'series_7_days' => $series,
            'alerts' => collect($alerts)->map(fn ($a) => ['text' => $a])->all(),
            'note' => 'مصرف آرد از خمیر ثبت‌شده و مصرف گازوئیل برآورد کیسه × نرخ سهمیه است؛ عددی که منبعش ثبت نشده خالی می‌ماند.',
        ];
    }
}
