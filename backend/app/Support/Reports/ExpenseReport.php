<?php

namespace App\Support\Reports;

use App\Models\Expense;
use App\Support\Jalali;
use App\Support\Ledger;

/**
 * هزینه به دسته و بازه، با جدا کردن برداشت مالک.
 *
 * هیچ ردیفی خودکار «شخصی» حساب نمی‌شود. ردیف‌های «سایر» به عنوان گروه
 * می‌شوند تا مالک ببیند و اگر چیزی شخصی است، دسته‌اش را خودش به
 * «برداشت مالک» عوض کند.
 */
class ExpenseReport extends Report
{
    public static function key(): string
    {
        return 'expenses';
    }

    public static function title(): string
    {
        return 'هزینه‌ها';
    }

    public static function subtitle(): string
    {
        return 'هزینه به دسته و بازه؛ برداشت مالک جدا از هزینهٔ نانوایی.';
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $doc = self::doc($period, $compare);
        $prev = $compare ? $period->previous() : null;
        [$f, $t] = [$period->from, $period->to];
        $m = Figures::money($f, $t);
        $pm = $prev ? Figures::money($prev->from, $prev->to) : null;
        $cats = Figures::expensesByCategory($f, $t);
        $pcats = $prev ? Figures::expensesByCategory($prev->from, $prev->to) : [];
        $other = $cats['other']['total'] ?? 0;

        $doc->kpi('کل هزینه', Fa::money($m['expenses']), $m['expenses'], $pm['expenses'] ?? null, false)
            ->kpi('هزینه‌های ثبت‌شده', Fa::money($m['recorded']), $m['recorded'], $pm['recorded'] ?? null, false)
            ->kpi('حقوق پرداختی', Fa::money($m['wages']), $m['wages'], $pm['wages'] ?? null, false)
            ->kpi('فاکتورهای خرید', Fa::money($m['purchases']), $m['purchases'], $pm['purchases'] ?? null, false)
            ->kpi('دستهٔ «سایر»', Fa::money($other), $other, $pcats['other']['total'] ?? null, false,
                $m['recorded'] > 0 ? Fa::percent(round($other / $m['recorded'] * 100, 1)).' هزینه‌های ثبت‌شده' : null, $other > 0 ? Cell::WARN : null)
            ->kpi('برداشت مالک', Fa::money($m['owner_drawing']), null, null, true, 'از سود کم نمی‌شود');

        // دسته × بازه.
        $granularity = $period->days() > 62 ? 'month' : ($period->days() > 14 ? 'week' : 'day');
        $buckets = Figures::buckets($f, $t, $granularity);
        $byBucket = [];
        foreach ($buckets as $i => $b) {
            $byBucket[$i] = Figures::expensesByCategory($b['from'], $b['to']) + [
                '__wages' => ['total' => Ledger::paidSalaries($b['from'], $b['to'])],
                '__purchases' => ['total' => Ledger::purchases($b['from'], $b['to'])],
            ];
        }
        $labels = Expense::categoryLabels();
        unset($labels[Expense::OWNER_DRAWING]);
        $labels += ['__wages' => 'حقوق پرداختی', '__purchases' => 'فاکتورهای خرید'];
        $rows = [];
        foreach ($labels as $key => $label) {
            $values = array_map(fn ($x) => (float) ($x[$key]['total'] ?? 0), $byBucket);
            if (array_sum($values) <= 0) {
                continue;
            }
            $rows[] = array_merge([Cell::text($label)], array_map(fn ($v) => Cell::money($v), $values), [Cell::money(array_sum($values))]);
        }
        $totals = array_map(fn ($x) => array_sum(array_map(fn ($k) => (float) ($x[$k]['total'] ?? 0), array_keys($labels))), $byBucket);
        $doc->section('هزینه به دسته و بازه', array_merge(['دسته'], array_column($buckets, 'label_fa'), ['جمع']), $rows,
            array_merge([Cell::text('جمع')], array_map(fn ($v) => Cell::money($v), $totals), [Cell::money(array_sum($totals))]),
            'هر خانه به تومانِ ذخیره‌شده × ۱۰ (ریال) نمایش داده می‌شود.', count($buckets) > 1 ? [
                'type' => 'bars', 'stacked' => true,
                'labels' => array_column($buckets, 'label_fa'),
                'series' => [
                    ['name' => 'ثبت‌شده', 'values' => array_map(fn ($x) => Fa::moneyRaw(array_sum(array_map(fn ($k) => str_starts_with($k, '__') ? 0 : (float) ($x[$k]['total'] ?? 0), array_keys($labels)))), $byBucket)],
                    ['name' => 'حقوق', 'values' => array_map(fn ($x) => Fa::moneyRaw($x['__wages']['total']), $byBucket)],
                    ['name' => 'خرید', 'values' => array_map(fn ($x) => Fa::moneyRaw($x['__purchases']['total']), $byBucket)],
                ],
            ] : null);

        // دسته با دورهٔ قبل.
        $rows = [];
        foreach (Expense::categoryLabels() as $key => $label) {
            $now = $cats[$key]['total'] ?? 0;
            $before = $pcats[$key]['total'] ?? 0;
            if ($now <= 0 && $before <= 0) {
                continue;
            }
            $rows[] = [Cell::text($label), Cell::number($cats[$key]['count'] ?? 0), Cell::money($now),
                $prev ? Cell::money($before) : Cell::text('—'), $prev ? Cell::change($now, $before, false) : Cell::text('—')];
        }
        $doc->section('دسته‌ها در برابر دورهٔ قبل', ['دسته', 'تعداد ردیف', 'این دوره', 'دورهٔ قبل', 'تغییر'], $rows);

        // ردیف‌های «سایر»، گروه‌شده به عنوان، برای بازبینی مالک.
        $groups = Expense::query()->where('category', 'other')
            ->whereBetween('spent_on', [$f->toDateString(), $t->toDateString()])
            ->selectRaw('title, count(*) n, sum(amount) a, min(spent_on) first_on, max(spent_on) last_on')
            ->groupBy('title')->orderByDesc('a')->limit(40)->toBase()->get();
        $doc->section('ردیف‌های «سایر» برای بازبینی', ['عنوان', 'تعداد', 'جمع', 'اولین', 'آخرین'],
            $groups->map(fn ($g) => [
                Cell::text($g->title ?: '(بی‌عنوان)'), Cell::number($g->n), Cell::money($g->a),
                Cell::text(Fa::digits((string) Jalali::date($g->first_on))),
                Cell::text(Fa::digits((string) Jalali::date($g->last_on))),
            ])->all(), null,
            'هیچ ردیفی خودکار شخصی حساب نشده است. اگر ردیفی برداشت شخصی است، در «هزینه‌ها» دسته‌اش را به «برداشت مالک» تغییر دهید تا از سود نانوایی جدا شود.');

        $drawings = Expense::query()->where('category', Expense::OWNER_DRAWING)
            ->whereBetween('spent_on', [$f->toDateString(), $t->toDateString()])->orderBy('spent_on')->get();
        if ($drawings->isNotEmpty()) {
            $doc->section('برداشت مالک', ['تاریخ', 'عنوان', 'مبلغ'], $drawings->map(fn (Expense $e) => [
                Cell::text(Fa::digits((string) Jalali::date($e->spent_on))), Cell::text($e->title), Cell::money($e->amount),
            ])->all(), [Cell::text('جمع'), Cell::text(''), Cell::money($m['owner_drawing'])]);
        }

        $bags = (float) Ledger::flourSplit($f, $t)['dough_bags'];
        if ($bags > 0) {
            $doc->section('هزینه به ازای هر کیسهٔ خمیرشده', ['', 'مبلغ'], [
                [Cell::text('کل هزینه ÷ کیسه'), Cell::money($m['expenses'] / $bags)],
                [Cell::text('بدون فاکتور خرید ÷ کیسه'), Cell::money(($m['expenses'] - $m['purchases']) / $bags)],
            ], null, Fa::bags($bags).' خمیر شده.');
        }

        return $doc->toArray();
    }
}
