<?php

namespace App\Support;

use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\MonthlyBudget;
use App\Models\Sale;
use Illuminate\Support\Carbon;

/**
 * سود و زیان صف مالی، روی همان دفتر (Ledger) گزارش‌های موجود.
 *
 * عدد تازه‌ای از خودش نمی‌سازد: درآمد و هزینه از Ledger می‌آید تا این
 * صفحه با گزارش سود و زیان پنل اختلاف پیدا نکند. دوره‌ها: روز = امروز،
 * هفته = هفت روز تا امروز، ماه = ماه شمسی جاری تا امروز؛ مقایسه با
 * دورهٔ هم‌طولِ بلافاصله قبل از آن.
 */
final class FinancePnl
{
    /** فروش‌هایی که نانِ فروخته‌شده حساب می‌شوند. */
    public const SOLD_TYPES = ['cash', 'card', 'credit', 'schools'];

    /** @return array{0: Carbon, 1: Carbon, 2: Carbon, 3: Carbon} آغاز و پایان دوره و دورهٔ قبل */
    public static function ranges(string $period): array
    {
        $today = today();
        [$from, $to] = match ($period) {
            'day' => [$today->copy(), $today->copy()->endOfDay()],
            'week' => [$today->copy()->subDays(6), $today->copy()->endOfDay()],
            default => [Jalali::currentMonthRange()[0]->startOfDay(), $today->copy()->endOfDay()],
        };
        $days = $from->diffInDays($today) + 1;
        $prevTo = $from->copy()->subDay()->endOfDay();
        $prevFrom = $prevTo->copy()->subDays($days - 1)->startOfDay();

        return [$from->startOfDay(), $to, $prevFrom, $prevTo];
    }

    public static function forPeriod(string $period): array
    {
        [$from, $to, $prevFrom, $prevTo] = self::ranges($period);
        $current = self::figures($from, $to);
        $previousNet = Ledger::profit($prevFrom, $prevTo);

        return [
            'period' => $period,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'from_jalali' => Jalali::date($from),
            'to_jalali' => Jalali::date($to),
            'currency' => Money::currency(),
            ...$current,
            'comparison' => [
                'previous_net' => round($previousNet, 2),
                'change_percent' => abs($previousNet) > 0.01
                    ? round(($current['net'] - $previousNet) / abs($previousNet) * 100, 1)
                    : null,
            ],
        ];
    }

    private static function figures(Carbon $from, Carbon $to): array
    {
        $revenue = Ledger::totalIncome($from, $to);
        $expenses = Ledger::totalExpenses($from, $to);
        $net = round($revenue - $expenses, 2);
        $bread = (int) Sale::query()
            ->whereIn('payment_type', self::SOLD_TYPES)
            ->whereNull('voided_at')
            ->whereBetween('created_at', [$from, $to])
            ->sum('bread_count');
        $bags = (float) DoughEntry::query()
            ->whereBetween('created_at', [$from, $to])
            ->sum('bag_count');

        return [
            'revenue' => round($revenue, 2),
            'expenses' => round($expenses, 2),
            'net' => $net,
            'bread_count' => $bread,
            'cost_per_bread' => $bread > 0 ? round($expenses / $bread, 2) : null,
            'flour_bags_used' => round($bags, 2),
            'profit_per_flour_bag' => $bags > 0 ? round($net / $bags, 2) : null,
        ];
    }

    /**
     * شبیه‌ساز قیمت: حجم واقعی سی روز اخیر، با قیمت‌های پیشنهادی.
     *
     * درآمد نان با قیمت تازه و هزینهٔ آرد با قیمت کیسهٔ تازه حساب
     * می‌شود؛ بقیهٔ درآمد و هزینه همان سی روز است. مبنا در پاسخ
     * نوشته می‌شود تا عدد، پیش‌گویی خوانده نشود.
     */
    public static function simulate(float $breadPrice, float $flourBagPrice): array
    {
        $to = today()->endOfDay();
        $from = today()->subDays(29)->startOfDay();

        $bread = (int) Sale::query()
            ->whereIn('payment_type', self::SOLD_TYPES)
            ->whereNull('voided_at')
            ->whereBetween('created_at', [$from, $to])
            ->sum('bread_count');
        $bags = (float) DoughEntry::query()->whereBetween('created_at', [$from, $to])->sum('bag_count');
        $otherIncome = Ledger::totalIncome($from, $to) - Ledger::breadSales($from, $to);
        $otherCosts = Ledger::totalExpenses($from, $to) - Ledger::flourPurchases($from, $to);
        $currentNet = Ledger::profit($from, $to);

        $revenue = $bread * $breadPrice + $otherIncome;
        $flourCost = $bags * $flourBagPrice;
        $net = $revenue - $flourCost - $otherCosts;

        return [
            'bread_price' => $breadPrice,
            'flour_bag_price' => $flourBagPrice,
            'currency' => Money::currency(),
            'projected_monthly_revenue' => round($revenue, 2),
            'projected_monthly_flour_cost' => round($flourCost, 2),
            'projected_monthly_other_costs' => round($otherCosts, 2),
            'projected_monthly_net' => round($net, 2),
            'current_monthly_net' => round($currentNet, 2),
            'difference' => round($net - $currentNet, 2),
            'basis' => [
                'days' => 30,
                'bread_count' => $bread,
                'flour_bags_used' => round($bags, 2),
                'note' => 'حجم واقعی سی روز اخیر؛ فقط قیمت نان و کیسهٔ آرد عوض شده است.',
            ],
        ];
    }

    /** وضعیت بودجهٔ ماه شمسی جاری، اگر مدیر بودجه‌ای گذاشته باشد. */
    public static function budgetStatus(): ?array
    {
        [$monthFrom, $monthTo] = Jalali::currentMonthRange();
        $budgets = MonthlyBudget::query()
            ->whereDate('month_start', $monthFrom->toDateString())
            ->get();
        if ($budgets->isEmpty()) {
            return null;
        }

        $spent = fn (?string $category) => (float) Expense::query()
            ->when($category, fn ($q) => $q->where('category', $category))
            ->whereBetween('spent_on', [$monthFrom->toDateString(), today()->toDateString()])
            ->sum('amount');

        $rows = $budgets->map(function (MonthlyBudget $budget) use ($spent) {
            $used = $spent($budget->category);

            return [
                'category' => $budget->category,
                'category_label' => $budget->category
                    ? (Expense::categoryLabels()[$budget->category] ?? $budget->category)
                    : 'کل ماه',
                'budget' => round((float) $budget->amount, 2),
                'spent' => round($used, 2),
                'remaining' => round((float) $budget->amount - $used, 2),
                'overrun' => $used > (float) $budget->amount,
                'used_percent' => (float) $budget->amount > 0
                    ? round($used / (float) $budget->amount * 100, 1) : null,
            ];
        })->values();

        return [
            'month_start' => $monthFrom->toDateString(),
            'month_label' => Jalali::monthLabel($monthFrom),
            'budgets' => $rows,
            'overrun' => $rows->contains('overrun', true),
        ];
    }
}
