<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\BakeryShare;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\FlourSale;
use App\Models\Holiday;
use App\Models\InventoryItem;
use App\Models\SalaryPayment;
use App\Models\Sale;
use App\Models\User;
use App\Support\AppCalendar;
use App\Support\DoughFormula;
use App\Support\FlourDieselReportData;
use App\Support\Jalali;
use App\Support\Ledger;
use App\Support\Money;
use App\Support\PeriodBuckets;
use App\Support\Reports\ReportPeriod;
use App\Support\ReportSeries;
use App\Support\ShopChecks;
use App\Support\StaffYield;
use App\Support\TodayAnswer;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Admin-facing reporting. All endpoints accept optional `from` / `to`
 * date filters and default to the current day.
 */
class ReportController extends Controller
{
    use ApiResponse;

    public function dashboard(): JsonResponse
    {
        $today = now()->toDateString();
        $chaneCount = (int) ChaneEntry::whereDate('created_at', $today)->sum('chane_count');
        $formula = DoughFormula::fromBakery();
        $naninoEquivalent = $formula->naninoEquivalentForNormalCount($chaneCount);

        return $this->success([
            'today' => [
                'dough_bags' => (int) DoughEntry::whereDate('created_at', $today)->sum('bag_count'),
                'chane_count' => $chaneCount,
                'sales_count' => Sale::whereDate('created_at', $today)->count(),
                'sales_amount' => round((float) Sale::whereDate('created_at', $today)->sum('amount'), 2),
                'attendance_count' => Attendance::where('date', $today)->count(),
                // What-if: today's normal chane, expressed as nanino loaves.
                'normal_as_nanino_equivalent' => $naninoEquivalent,
                'normal_as_nanino_announcement' => $naninoEquivalent === null
                    ? null
                    : "چانه‌های عادی امروز ({$chaneCount} عدد) معادل {$naninoEquivalent} نان نانینو است.",
            ],
            'queues' => [
                'pending_dough' => DoughEntry::pending()->count(),
                'pending_chane' => ChaneEntry::pending()->count(),
            ],
            'staff' => [
                'total' => User::ofCurrentBakery()->count(),
                'active' => User::ofCurrentBakery()->where('is_active', true)->count(),
            ],
            'flour_balance_kg' => $this->flourBalance(),
            // Today's flour by where it went: kneaded into dough, dusted
            // on the bench. In sacks, as the shop counts flour.
            'flour_today' => Ledger::flourSplit(now()->startOfDay(), now()->endOfDay()),
            // So a client that shows raw figures still labels them correctly.
            'currency' => Money::currency(),
            'currency_label' => Money::label(),
            'sales_amount_formatted' => Money::format(
                Sale::whereDate('created_at', $today)->sum('amount')
            ),
        ]);
    }

    public function production(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $dough = DoughEntry::whereBetween('created_at', [$from, $to]);
        $chane = ChaneEntry::whereBetween('created_at', [$from, $to]);

        return $this->success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'total_dough_bags' => (int) $dough->sum('bag_count'),
            'total_dough_entries' => $dough->count(),
            'total_chane_count' => (int) $chane->sum('chane_count'),
            // Normal chane is the production figure; nanino is shown beside it
            // for comparison but is not part of the total.
            'total_weight_kg' => round((float) $chane->sum('normal_weight_kg'), 2),
            'total_normal_weight_kg' => round((float) $chane->sum('normal_weight_kg'), 2),
            'total_nanino_weight_kg' => round((float) $chane->sum('nanino_weight_kg'), 2),
            // The real nanino count for the period, derived from its weight —
            // previously only ever reported for today, nowhere over a range.
            'total_nanino_count' => DoughFormula::fromBakery()
                ->naninoCountForWeight((float) $chane->sum('nanino_weight_kg')),
            'total_spray_flour_kg' => round((float) $chane->sum('spray_flour_kg'), 2),
            'total_spray_flour_bags' => self::flourBags((float) $chane->sum('spray_flour_kg')),
            // The two ways flour went into the bread, from the warehouse
            // ledger so a cancelled batch is netted out.
            'flour' => Ledger::flourSplit($from, $to),
            // Day-by-day dough count, so the range total isn't the only
            // figure available — how many batches were made on which day.
            'daily' => $this->dailyDoughCounts($from, $to),
        ]);
    }

    /**
     * What each day in the range produced: the dough kneaded, and the bread
     * baked from it counting both systems. Capped the same way
     * financialTrend is, so an unbounded range cannot blow up the response.
     */
    private function dailyDoughCounts($from, $to): array
    {
        $formula = DoughFormula::fromBakery();

        // Six questions over the whole range rather than two per day.
        // This loop ran `->get()` twice for every date and was capped at
        // 120 — a three-month range cost 240 queries and loaded every
        // batch and every chane row to add up four columns. The same
        // shape the reports page was fixed into: group by date in SQL,
        // bucket in PHP.
        $doughEntries = Ledger::dailyCounts(DoughEntry::query(), 'created_at', $from, $to);
        $doughBags = Ledger::dailySums(DoughEntry::query(), 'created_at', 'bag_count', $from, $to);
        $chaneCount = Ledger::dailySums(ChaneEntry::query(), 'created_at', 'chane_count', $from, $to);
        $naninoWeight = Ledger::dailySums(ChaneEntry::query(), 'created_at', 'nanino_weight_kg', $from, $to);
        $flourItem = InventoryItem::ofKey(InventoryItem::FLOUR);
        $kneadedKg = Ledger::dailyNetOut($flourItem, ['production'], $from, $to);
        $dustedKg = Ledger::dailyNetOut($flourItem, ['spray'], $from, $to);

        $days = collect();
        $cursor = $from->copy()->startOfDay();

        while ($cursor->lte($to) && $days->count() < 120) {
            $date = $cursor->toDateString();

            // Nanino is stored as a weight, so the loaf count is derived
            // the same way every other screen derives it.
            $normalCount = (int) ($chaneCount[$date] ?? 0);
            $naninoCount = $formula->naninoCountForWeight(
                (float) ($naninoWeight[$date] ?? 0)
            );

            $days->push([
                'date' => $date,
                'date_display' => Jalali::date($cursor),
                'dough_entries' => (int) ($doughEntries[$date] ?? 0),
                'dough_bags' => (int) ($doughBags[$date] ?? 0),
                'normal_chane_count' => $normalCount,
                'nanino_chane_count' => $naninoCount,
                'total_bread_count' => $normalCount + $naninoCount,
                'dough_flour_bags' => self::flourBags((float) ($kneadedKg[$date] ?? 0)),
                'spray_flour_bags' => self::flourBags((float) ($dustedKg[$date] ?? 0)),
            ]);

            $cursor->addDay();
        }

        return $days->all();
    }

    public function sales(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $sales = Sale::whereBetween('created_at', [$from, $to])->get();

        return $this->success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'currency' => Money::currency(),
            'currency_label' => Money::label(),
            'count' => $sales->count(),
            'bread_count' => (int) $sales->sum('bread_count'),
            'total_amount' => round((float) $sales->sum('amount'), 2),
            'total_amount_formatted' => Money::format($sales->sum('amount')),
            'by_payment_type' => $sales->groupBy('payment_type')->map(fn ($group, $type) => [
                // The shop's own word for it. The key alone («schools»)
                // is not what anybody calls it, and a phone that
                // translated it here would be a second place the labels
                // live and a second place they can drift.
                'label' => Sale::PAYMENT_LABELS[$type] ?? $type,
                'count' => $group->count(),
                'bread_count' => (int) $group->sum('bread_count'),
                'amount' => round((float) $group->sum('amount'), 2),
                'amount_formatted' => Money::format($group->sum('amount')),
            ]),
            // Names fetched once for the whole group rather than one
            // `find` per seller inside the loop.
            'by_seller' => $this->namedBySeller($sales),
        ]);
    }

    /**
     * What each seller sold, with their name.
     *
     * The names come in one query. It was a `User::find` inside the
     * grouping, so a shop with ten sellers asked the users table ten
     * times for a report that had already loaded every sale.
     *
     * @param  Collection<int, Sale>  $sales
     */
    private function namedBySeller($sales): array
    {
        $grouped = $sales->groupBy('user_id');

        $names = User::whereIn('id', $grouped->keys()->filter()->all())
            ->pluck('name', 'id');

        return $grouped->map(fn ($group, $id) => [
            'seller' => $names[$id] ?? null,
            'count' => $group->count(),
            'bread_count' => (int) $group->sum('bread_count'),
            'amount' => round((float) $group->sum('amount'), 2),
            'amount_formatted' => Money::format($group->sum('amount')),
        ])->values()->all();
    }

    /** گزارش کامل آرد و گازوئیل: یک‌نگاه مدیر، آرد و گازوئیل با عدد واقعی. */
    public function flourDiesel(Request $request): JsonResponse
    {
        // گزارش‌گیری تاریخی، ماهانه و بازهٔ انتخابی برای آرد و گازوئیل.
        $input = $request->only(['kind', 'anchor', 'from', 'to']);
        $input['kind'] = $input['kind'] ?? ReportPeriod::MONTH;
        $period = ReportPeriod::fromInput($input);

        return $this->success(FlourDieselReportData::build(null, $period));
    }

    public function flourConsumption(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        return $this->success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'flour_in_kg' => round((float) InventoryItem::ofKey(InventoryItem::FLOUR)->movements()
                ->where('direction', 'in')
                ->whereBetween('created_at', [$from, $to])->sum('quantity'), 2),
            'flour_out_kg' => round((float) InventoryItem::ofKey(InventoryItem::FLOUR)->movements()
                ->where('direction', 'out')
                ->whereBetween('created_at', [$from, $to])->sum('quantity'), 2),
            'spray_flour_kg' => round((float) ChaneEntry::whereBetween('created_at', [$from, $to])
                ->sum('spray_flour_kg'), 2),
            'current_balance_kg' => $this->flourBalance(),
        ]);
    }

    /**
     * Where every good in the store went over a stretch.
     *
     * The warehouse was the one part of the shop with no report. It had a
     * list of current balances and a raw feed of movements, which answers
     * «چقدر داریم» and never «کجا رفت» — and the second question is the one
     * that catches flour leaving by a door nobody opened.
     *
     * Flour alone had the answer, in a Filament page that the phone cannot
     * reach and that salt and yeast were never part of.
     *
     * Every stocked good is returned, including ones that did not move, so
     * a good with a quiet month reads as quiet rather than missing.
     */
    public function inventory(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        // Items are created the first time something moves them, so a good
        // the shop stocks but has not touched has no row and would simply
        // be absent from its own report — the silent omission this report
        // exists to catch, committed by the report. `ofKey` is
        // firstOrCreate, so this settles the list rather than growing it.
        foreach (array_keys(InventoryItem::DEFAULTS) as $key) {
            InventoryItem::ofKey($key);
        }

        $items = InventoryItem::orderBy('id')->get()->map(function (InventoryItem $item) use ($from, $to) {
            $journey = ReportSeries::itemJourney($item, $from, $to);

            return array_merge($journey, [
                // One row per day something moved. A window total answers
                // «چقدر رفت» and never «کدام روز», which is the question
                // somebody asks when the figures do not match the shop.
                'days' => ReportSeries::itemDays($item, $from, $to),
                'key' => $item->key,
                'name' => $item->name,
                'unit' => $item->unit,
                'balance_kg' => round($item->balance, 3),
                'balance_bags' => $item->balance_bags,
                'is_low' => $item->is_low,
            ]);
        })->values();

        return $this->success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'from_display' => AppCalendar::date($from),
            'to_display' => AppCalendar::date($to),
            'items' => $items,
        ]);
    }

    /**
     * Production efficiency: chane produced and dough weight per flour bag.
     */
    public function efficiency(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $bags = (int) DoughEntry::whereBetween('created_at', [$from, $to])->sum('bag_count');
        $chane = ChaneEntry::whereBetween('created_at', [$from, $to]);
        $chaneCount = (int) $chane->sum('chane_count');
        // Efficiency measures real output, so nanino is excluded.
        $totalWeight = (float) $chane->sum('normal_weight_kg');

        return $this->success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'total_bags' => $bags,
            'total_chane' => $chaneCount,
            'total_weight_kg' => round($totalWeight, 2),
            'chane_per_bag' => $bags > 0 ? round($chaneCount / $bags, 2) : 0,
            'weight_per_bag_kg' => $bags > 0 ? round($totalWeight / $bags, 2) : 0,
        ]);
    }

    /**
     * Staff attendance report — this is where the admin sees check-in times.
     */
    public function attendance(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        // recordedBy comes along so the admin reading the sheet can tell a
        // tick someone made for themselves from one the seller entered.
        $records = Attendance::with(['user:id,name', 'recordedBy:id,name'])
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->when($request->query('user_id'), fn ($q, $id) => $q->where('user_id', $id))
            ->orderByDesc('date')
            ->orderByDesc('checked_in_at')
            ->paginate(50);

        return $this->success($records);
    }

    /**
     * Attendance coverage for a period, counting only the days the bakery
     * was actually open — a closed day is not an absence.
     */
    /**
     * What each bench got out of a sack, against the formula.
     *
     * The envelope carries the rules as well as the rows, because a
     * figure about a person read without them is read as a verdict: the
     * minimum sample, and that shared batches count for nobody.
     */
    public function staffYield(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $rows = StaffYield::between($from, $to);

        return $this->success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'from_jalali' => Jalali::date($from),
            'to_jalali' => Jalali::date($to),
            'min_bags' => StaffYield::MIN_BAGS,
            // Said on the screen, not just honoured here — «چرا اسم فلانی
            // نیست» has one answer and it should be on the same page.
            'note' => 'فقط خمیرهایی که یک نفر تنها چانه گرفته، و دست‌کم '
                .TodayAnswer::digits((int) StaffYield::MIN_BAGS).' کیسه.',
            'rows' => $rows->values(),
        ]);
    }

    public function attendanceSummary(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $holidays = Holiday::whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('date')
            ->get();

        // `to` is the end of its day, so compare whole days to avoid a
        // fractional difference counting as an extra day.
        $totalDays = (int) $from->copy()->startOfDay()
            ->diffInDays($to->copy()->startOfDay()) + 1;
        $workingDays = max($totalDays - $holidays->count(), 0);

        $activeStaff = User::ofCurrentBakery()->where('is_active', true)->count();
        $expected = $workingDays * $activeStaff;

        $actual = Attendance::whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->whereNotIn('date', $holidays->pluck('date')->map->toDateString())
            ->count();

        return $this->success([
            'from_display' => AppCalendar::date($from),
            'to_display' => AppCalendar::date($to),
            'total_days' => $totalDays,
            'holiday_count' => $holidays->count(),
            'working_days' => $workingDays,
            'active_staff' => $activeStaff,
            'expected_check_ins' => $expected,
            'actual_check_ins' => $actual,
            'coverage_percent' => $expected > 0 ? round($actual / $expected * 100, 1) : 0,
            'holidays' => $holidays->map(fn (Holiday $h) => [
                'date_display' => $h->date_display,
                'title' => $h->title,
                'type_label' => $h->type_label,
            ]),
        ]);
    }

    /**
     * Income (sales) against expenses (recorded costs + paid salaries),
     * with the resulting profit.
     */
    /**
     * The whole statement on one page, in the order that explains it.
     *
     * The panel has had this since «سود و زیان» was written; the phone had
     * the halves — income on one screen, expenses on another, profit in a
     * widget — and never the sum.
     *
     * Every figure comes from `Ledger`, the same calls the panel makes, so
     * there is one implementation of each number rather than two. That is
     * not tidiness: on 2026-08-16 the dashboard and the report disagreed
     * about profit by 164,640,000 Rial because flour was counted both as
     * cost of goods and as an expense, and two screens each showing half a
     * sum is how that survived. Recomputing any of this here would be
     * building the second screen again.
     *
     * The shop's own rule — «پول اول پرداخت می‌شه» — puts a cost on the day
     * the money leaves, so the headline is income less everything paid out.
     * The accrual view sits beneath it, labelled, rather than competing.
     */
    public function profitAndLoss(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $income = Ledger::totalIncome($from, $to);
        $flour = Ledger::flourPurchases($from, $to);
        $wages = Ledger::paidSalaries($from, $to);
        $other = Ledger::operatingExpenses($from, $to);
        $expenses = Ledger::totalExpenses($from, $to);
        $profit = Ledger::profit($from, $to);
        $cogs = Ledger::costOfGoodsSold($from, $to);
        $gross = Ledger::grossProfit($from, $to);

        return $this->success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'from_jalali' => Jalali::date($from),
            'to_jalali' => Jalali::date($to),

            'income' => Ledger::incomeBreakdown($from, $to),
            'income_total' => Money::convert($income),
            'income_total_formatted' => Money::format($income),

            // Named in the shape the owner thinks in — flour, wages, the
            // rest — rather than by the categories the expense table
            // happens to have.
            'costs' => [
                ['label' => 'خرید آرد', 'amount' => Money::convert($flour),
                    'amount_formatted' => Money::format($flour)],
                ['label' => 'حقوق پرداخت‌شده', 'amount' => Money::convert($wages),
                    'amount_formatted' => Money::format($wages)],
                ['label' => 'سایر هزینه‌ها', 'amount' => Money::convert($other),
                    'amount_formatted' => Money::format($other)],
            ],
            'expense_total' => Money::convert($expenses),
            'expense_total_formatted' => Money::format($expenses),

            'profit' => Money::convert($profit),
            'profit_formatted' => Money::format($profit),

            // Beside the profit, never instead of it. Cost of goods counts
            // flour as it is baked rather than as it is bought, which
            // answers a different question and disagrees with the headline
            // in any period where the two do not line up.
            'cogs' => Money::convert($cogs),
            'cogs_formatted' => Money::format($cogs),
            'gross_profit' => Money::convert($gross),
            'gross_profit_formatted' => Money::format($gross),
        ]);
    }

    public function financial(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        // Income is read from the ledger so bread, flour and miscellaneous
        // receipts are all counted, and counted the same way everywhere.
        $incomeBreakdown = Ledger::incomeBreakdown($from, $to);
        $income = $incomeBreakdown['total'];

        $expensesByCategory = Expense::whereBetween('spent_on', [$from->toDateString(), $to->toDateString()])
            ->get()
            ->groupBy('category')
            ->map(fn ($group, $category) => [
                'category' => $category,
                'label' => Expense::categoryLabels()[$category] ?? $category,
                'amount' => round((float) $group->sum('amount'), 2),
                'amount_formatted' => Money::format($group->sum('amount')),
                'count' => $group->count(),
            ])
            ->values();

        // Read through the Ledger, like every other figure, so this report
        // cannot drift from the trend chart or the profit split if what
        // counts as a cost ever changes.
        $recordedExpenses = Ledger::recordedExpenses($from, $to);

        // Salaries are tracked separately so they are not double-counted with
        // an "expense" row unless the admin also entered one.
        $paidSalaries = Ledger::paidSalaries($from, $to);

        $unpaidSalaries = (float) SalaryPayment::unpaid()->sum('net_amount');

        // Purchase invoices are spending too. They were left out here
        // while the panel's profit page, this response's own comparison and
        // the partners' split all counted them, so the phone showed Mehr
        // 1405 almost 16 million toman better than it was.
        $purchases = Ledger::purchases($from, $to);

        $totalExpenses = Ledger::totalExpenses($from, $to);
        $profit = $income - $totalExpenses;

        // The flour the sold bread was baked from, costed as it is consumed
        // rather than on whatever day a purchase was recorded.
        $costOfGoods = Ledger::costOfGoodsSold($from, $to);

        // Flour bought is the same money as flour baked, recognised at a
        // different moment; adding both charges the shop twice for one
        // sack. The arithmetic lives in Ledger so this screen and the
        // dashboard cannot answer the same question differently — which
        // they did, until they were made to share it.
        $flourPurchases = Ledger::flourPurchases($from, $to);
        $operatingExpenses = Ledger::operatingExpenses($from, $to);
        $grossProfit = Ledger::grossProfit($from, $to);
        $netProfit = round($grossProfit - $operatingExpenses, 2);

        return $this->success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'from_jalali' => Jalali::date($from),
            'to_jalali' => Jalali::date($to),
            'currency' => Money::currency(),
            'currency_label' => Money::label(),
            'income' => array_merge($incomeBreakdown, [
                // Kept for the mobile app, which reads `sales` as the total.
                'sales' => round($income, 2),
                'sales_formatted' => Money::format($income),
                'sales_count' => Sale::whereBetween('created_at', [$from, $to])->count(),
                'flour_sales_count' => FlourSale::whereBetween('sold_on', [
                    $from->toDateString(), $to->toDateString(),
                ])->count(),
            ]),
            // Empty while nothing is drawn against the shares, which the
            // app already reads as "do not draw this section" — the two
            // brothers' holding is real, but showing each of them owed a
            // share of a profit nobody has taken, out of a profit with no
            // wages in it, is two wrong numbers in one row.
            'profit_split' => config('bakery.partner_drawings')
                ? BakeryShare::splitFor($from, $to)
                : ['holders' => [], 'total' => 0],
            'expenses' => [
                'recorded' => round($recordedExpenses, 2),
                'recorded_formatted' => Money::format($recordedExpenses),
                'salaries_paid' => round($paidSalaries, 2),
                'salaries_paid_formatted' => Money::format($paidSalaries),
                'purchases' => round($purchases, 2),
                'purchases_formatted' => Money::format($purchases),
                'total' => round($totalExpenses, 2),
                'total_formatted' => Money::format($totalExpenses),
                'by_category' => $expensesByCategory,
            ],
            'profit' => [
                'amount' => round($profit, 2),
                'formatted' => Money::format($profit),
                'is_positive' => $profit >= 0,
                'margin_percent' => $income > 0 ? round($profit / $income * 100, 1) : 0,
            ],
            // The proper statement, beside the cash figure rather than in
            // its place. `profit` above is money in less money out, and the
            // partners' split is paid on it — changing what it means is the
            // owner's call, not a report's. This block adds what that figure
            // never knew: the flour the bread was baked from.
            'profit_and_loss' => [
                'income' => round($income, 2),
                'income_formatted' => Money::format($income),
                'cost_of_goods' => round($costOfGoods, 2),
                'cost_of_goods_formatted' => Money::format($costOfGoods),
                'gross_profit' => round($grossProfit, 2),
                'gross_profit_formatted' => Money::format($grossProfit),
                'gross_margin_percent' => $income > 0 ? round($grossProfit / $income * 100, 1) : 0,
                'operating_expenses' => round($operatingExpenses, 2),
                'operating_expenses_formatted' => Money::format($operatingExpenses),
                // Shown so the difference from the cash figure above is
                // legible rather than mysterious: this is the flour that
                // moved out of overheads and into cost of goods.
                'flour_purchases_excluded' => $flourPurchases,
                'flour_purchases_excluded_formatted' => Money::format($flourPurchases),
                'net_profit' => round($netProfit, 2),
                'net_profit_formatted' => Money::format($netProfit),
                'net_margin_percent' => $income > 0 ? round($netProfit / $income * 100, 1) : 0,
                'is_positive' => $netProfit >= 0,
            ],
            'outstanding_salaries' => [
                'amount' => round($unpaidSalaries, 2),
                'formatted' => Money::format($unpaidSalaries),
                'count' => SalaryPayment::unpaid()->count(),
            ],
            // A figure on its own says nothing about whether the shop is
            // doing better or worse. The same span immediately before is
            // the comparison the owner makes in their head anyway.
            'compared_to_previous' => $this->comparison($from, $to),
        ]);
    }

    /**
     * The same length of time immediately before this window, and how the
     * headline figures moved between them.
     *
     * A month is compared against the month before, a week against the week
     * before, and a single day against yesterday — whatever range was asked
     * for, shifted back by its own length.
     */
    private function comparison(Carbon $from, Carbon $to): array
    {
        // Whole days, counted from midnight to midnight: `to` is the end of
        // its day, so measuring it directly gives 1.99… for a single day and
        // a window one day too long. Inclusive, so one day counts as one.
        $days = (int) $from->copy()->startOfDay()
            ->diffInDays($to->copy()->startOfDay()) + 1;

        $previousTo = $from->copy()->subDay()->endOfDay();
        $previousFrom = $previousTo->copy()->subDays($days - 1)->startOfDay();

        $income = Ledger::totalIncome($previousFrom, $previousTo);
        $expenses = Ledger::totalExpenses($previousFrom, $previousTo);
        $profit = $income - $expenses;

        $nowIncome = Ledger::totalIncome($from, $to);
        $nowExpenses = Ledger::totalExpenses($from, $to);
        $nowProfit = $nowIncome - $nowExpenses;

        return [
            'from' => $previousFrom->toDateString(),
            'to' => $previousTo->toDateString(),
            'from_jalali' => Jalali::date($previousFrom),
            'to_jalali' => Jalali::date($previousTo),
            'days' => $days,
            'income' => $this->movement($nowIncome, $income),
            'expenses' => $this->movement($nowExpenses, $expenses),
            'profit' => $this->movement($nowProfit, $profit),
        ];
    }

    /**
     * One figure against its predecessor.
     *
     * The percentage is left null rather than shown as a jump from nothing
     * when the previous period was empty: a first week of trading has not
     * improved by infinity, and saying so would be nonsense on the screen.
     */
    private function movement(float $now, float $before): array
    {
        $change = round($now - $before, 2);

        return [
            'now' => round($now, 2),
            'now_formatted' => Money::format($now),
            'before' => round($before, 2),
            'before_formatted' => Money::format($before),
            'change' => $change,
            'change_formatted' => Money::format(abs($change)),
            'percent' => abs($before) > 0.01
                ? round($change / abs($before) * 100, 1)
                : null,
            'direction' => match (true) {
                $change > 0.01 => 'up',
                $change < -0.01 => 'down',
                default => 'flat',
            },
        ];
    }

    /**
     * Money owed to the bakery, split into what this Jalali month created and
     * what was carried in from earlier months — an old debt needs chasing in
     * a way this month's does not.
     */
    public function debts(Request $request): JsonResponse
    {
        [$monthStart, $monthEnd] = Jalali::currentMonthRange();

        $outstanding = Sale::outstanding()
            ->with(['customer:id,name,type', 'user:id,name'])
            ->orderBy('created_at')
            ->get();

        $thisMonth = $outstanding->filter(
            fn (Sale $s) => $s->created_at->between($monthStart, $monthEnd)
        );
        $previous = $outstanding->reject(
            fn (Sale $s) => $s->created_at->between($monthStart, $monthEnd)
        );

        return $this->success([
            'currency_label' => Money::label(),
            'month_label' => Jalali::monthLabel($monthStart),
            'total' => [
                'amount' => round((float) $outstanding->sum('amount'), 2),
                'formatted' => Money::format($outstanding->sum('amount')),
                'count' => $outstanding->count(),
            ],
            'this_month' => [
                'amount' => round((float) $thisMonth->sum('amount'), 2),
                'formatted' => Money::format($thisMonth->sum('amount')),
                'count' => $thisMonth->count(),
            ],
            'previous_months' => [
                'amount' => round((float) $previous->sum('amount'), 2),
                'formatted' => Money::format($previous->sum('amount')),
                'count' => $previous->count(),
                // The oldest debt is the one most worth chasing.
                'oldest_date' => AppCalendar::date($previous->first()?->created_at),
            ],
            'by_customer' => $outstanding
                ->groupBy(fn (Sale $s) => $s->customer_id ?? 0)
                ->map(fn ($group) => [
                    'customer' => $group->first()->customer?->name ?? 'بدون مشتری',
                    'count' => $group->count(),
                    'amount' => round((float) $group->sum('amount'), 2),
                    'formatted' => Money::format($group->sum('amount')),
                    'oldest_date' => AppCalendar::date($group->first()->created_at),
                ])
                ->sortByDesc('amount')
                ->values(),
        ]);
    }

    /**
     * Day-by-day income and expense series, for charting a trend.
     */
    public function financialTrend(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $days = collect();
        $cursor = $from->copy()->startOfDay();

        // Guard against an unbounded range blowing up the response.
        while ($cursor->lte($to) && $days->count() < 120) {
            $date = $cursor->toDateString();

            [$income, $expense] = Ledger::dailyTotals($cursor);

            $days->push([
                'date' => $date,
                'date_jalali' => Jalali::date($cursor),
                'income' => round($income, 2),
                'expense' => round($expense, 2),
                'profit' => round($income - $expense, 2),
            ]);

            $cursor->addDay();
        }

        return $this->success([
            'currency_label' => Money::label(),
            'days' => $days,
        ]);
    }

    /**
     * Payroll summary for a period: who is owed what, and what has been paid.
     */
    public function payroll(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $payments = SalaryPayment::with('user:id,name')
            ->whereBetween('period_start', [$from->toDateString(), $to->toDateString()])
            ->get();

        return $this->success([
            'from_jalali' => Jalali::date($from),
            'to_jalali' => Jalali::date($to),
            'currency_label' => Money::label(),
            'total_net' => round((float) $payments->sum('net_amount'), 2),
            'total_net_formatted' => Money::format($payments->sum('net_amount')),
            'paid' => round((float) $payments->where('paid_on', '!=', null)->sum('net_amount'), 2),
            'unpaid' => round((float) $payments->where('paid_on', null)->sum('net_amount'), 2),
            'by_employee' => $payments->groupBy('user_id')->map(fn ($group) => [
                'employee' => $group->first()->user?->name,
                'periods' => $group->count(),
                'net_amount' => round((float) $group->sum('net_amount'), 2),
                'net_amount_formatted' => Money::format($group->sum('net_amount')),
                'unpaid' => round((float) $group->where('paid_on', null)->sum('net_amount'), 2),
            ])->values(),
        ]);
    }

    /**
     * Income and cost read a day, a week or a month at a time.
     *
     * The same figures the financial report totals, only cut into the
     * buckets the admin asked for, so a run of days can be read as a
     * trend instead of re-running the report date by date.
     */
    public function financialSeries(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $granularity = PeriodBuckets::normalise($request->query('granularity'));

        $rows = ReportSeries::financial($from, $to, $granularity);

        return $this->success([
            'granularity' => $granularity,
            'granularity_label' => PeriodBuckets::label($granularity),
            'from_jalali' => Jalali::date($from),
            'to_jalali' => Jalali::date($to),
            'currency_label' => Money::label(),
            'totals' => [
                'income' => round((float) $rows->sum('income'), 2),
                'expense' => round((float) $rows->sum('expense'), 2),
                'profit' => round((float) $rows->sum('profit'), 2),
            ],
            'rows' => $rows,
        ]);
    }

    /**
     * What the shop got through, a day, a week or a month at a time.
     */
    public function consumptionSeries(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $granularity = PeriodBuckets::normalise($request->query('granularity'));

        $rows = ReportSeries::consumption($from, $to, $granularity);

        return $this->success([
            'granularity' => $granularity,
            'granularity_label' => PeriodBuckets::label($granularity),
            'from_jalali' => Jalali::date($from),
            'to_jalali' => Jalali::date($to),
            'totals' => [
                'bags_kneaded' => round((float) $rows->sum('bags_kneaded'), 2),
                'flour_used_kg' => round((float) $rows->sum('flour_used_kg'), 3),
                'flour_sold_kg' => round((float) $rows->sum('flour_sold_kg'), 3),
                // آرد در اپ فقط به کیسه نشان داده می‌شود.
                'flour_used_bags' => self::flourBags((float) $rows->sum('flour_used_kg')),
                'flour_sold_bags' => self::flourBags((float) $rows->sum('flour_sold_kg')),
                'salt_kg' => round((float) $rows->sum('salt_kg'), 3),
                'flour_production_kg' => round((float) $rows->sum('flour_production_kg'), 3),
                'flour_spray_kg' => round((float) $rows->sum('flour_spray_kg'), 3),
                'flour_production_bags' => self::flourBags((float) $rows->sum('flour_production_kg')),
                'flour_spray_bags' => self::flourBags((float) $rows->sum('flour_spray_kg')),
            ],
            'rows' => $rows->map(fn (array $row) => $row + [
                'flour_production_bags' => self::flourBags((float) $row['flour_production_kg']),
                'flour_spray_bags' => self::flourBags((float) $row['flour_spray_kg']),
                'flour_used_bags' => self::flourBags((float) $row['flour_used_kg']),
            ])->values(),
        ]);
    }

    /**
     * Accepts Jalali (۱۴۰۵/۰۵/۰۳) or Gregorian dates; defaults to today.
     */
    private function range(Request $request): array
    {
        $from = $this->parseDate($request->query('from'))?->startOfDay()
            ?? now()->startOfDay();

        $to = $this->parseDate($request->query('to'))?->endOfDay()
            ?? now()->endOfDay();

        return [$from, $to];
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        return Jalali::parseFlexible($value);
    }

    private function flourBalance(): float
    {
        return InventoryItem::ofKey(InventoryItem::FLOUR)->balance;
    }

    /** کیلوگرم آرد به کیسه با وزن کیسهٔ نانوایی. */
    private static function flourBags(float $kg): float
    {
        $bagWeight = DoughFormula::fromBakery()->bagWeightKg;

        return $bagWeight > 0 ? round($kg / $bagWeight, 2) : 0.0;
    }

    /**
     * Profit day by day for the last week: sales − flour baked − a day's
     * wages − other spending.
     */
    public function dailyProfit(Request $request): JsonResponse
    {
        $to = Jalali::parseFlexible($request->query('to')) ?? now();
        $days = min(31, max(1, (int) $request->query('days', 7)));
        $rows = collect(ShopChecks::dailyProfit($to, $days))->map(fn ($r) => [
            'date' => $r['date'],
            'date_label' => Jalali::date(Carbon::parse($r['date'])),
            'income' => Money::convert($r['income']),
            'income_formatted' => Money::format($r['income']),
            'flour' => Money::convert($r['flour']),
            'flour_formatted' => Money::format($r['flour']),
            'wages' => Money::convert($r['wages']),
            'wages_formatted' => Money::format($r['wages']),
            'expenses' => Money::convert($r['expenses']),
            'expenses_formatted' => Money::format($r['expenses']),
            'profit' => Money::convert($r['profit']),
            'profit_formatted' => Money::format($r['profit']),
        ]);
        $total = collect(ShopChecks::dailyProfit($to, $days))->sum('profit');

        return $this->success([
            'days' => $rows->values(),
            'total' => Money::convert($total),
            'total_formatted' => Money::format($total),
            'rule' => 'سود روز = فروش − آرد مصرف‌شده − حقوق یک روز (حقوق ماهانه ÷ ۳۰) − سایر هزینه‌ها',
            'currency_label' => Money::label(),
        ]);
    }
}
