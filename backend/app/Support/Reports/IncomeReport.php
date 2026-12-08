<?php

namespace App\Support\Reports;

use App\Models\FlourSale;
use App\Models\Income;
use App\Models\Sale;
use App\Support\ReportSeries;

/** درآمد: نان به نوع پرداخت، فروش آرد، درآمد متفرقه، و روند. */
class IncomeReport extends Report
{
    public static function key(): string
    {
        return 'income';
    }

    public static function title(): string
    {
        return 'درآمد';
    }

    public static function subtitle(): string
    {
        return 'از کجا پول آمد: نان به نوع پرداخت، آرد و درآمد متفرقه.';
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $doc = self::doc($period, $compare);
        $prev = $compare ? $period->previous() : null;
        [$f, $t] = [$period->from, $period->to];
        $m = Figures::money($f, $t);
        $pm = $prev ? Figures::money($prev->from, $prev->to) : null;
        $days = max(1, $period->elapsedDays());

        $doc->kpi('کل درآمد', Fa::money($m['income']), $m['income'], $pm['income'] ?? null)
            ->kpi('فروش نان', Fa::money($m['bread']), $m['bread'], $pm['bread'] ?? null)
            ->kpi('فروش آرد', Fa::money($m['flour']), $m['flour'], $pm['flour'] ?? null)
            ->kpi('درآمد متفرقه', Fa::money($m['other']), $m['other'], $pm['other'] ?? null)
            ->kpi('میانگین روزانه', Fa::money($m['income'] / $days), null, null, true, Fa::number($days).' روز');

        $sales = Figures::salesByType($f, $t);
        $total = max(0.01, array_sum(array_column($sales, 'amount')));
        $outstanding = Sale::query()->outstanding()->whereBetween('created_at', [$f, $t])
            ->selectRaw('payment_type, sum(amount) a')->groupBy('payment_type')->pluck('a', 'payment_type');
        $where = [
            'card' => 'مستقیم به حساب بانک', 'cash' => 'نزد فروشنده تا تسویه', 'credit' => 'بدهی مشتری',
            'schools' => 'بدهی مدارس و ادارات', 'home' => 'از حقوق کم می‌شود', 'charity' => 'بی‌پول',
            'shortfall' => 'بدهی فروشنده', 'waste' => 'بی‌پول', 'other' => '—',
        ];
        $rows = [];
        foreach ($sales as $type => $row) {
            if ($row['loaves'] === 0 && $row['amount'] == 0) {
                continue;
            }
            $open = (float) ($outstanding[$type] ?? 0);
            $rows[] = [
                Cell::text($row['label']), Cell::number($row['loaves']), Cell::money($row['amount']),
                Cell::percent(round($row['amount'] / $total * 100, 1)),
                Cell::text($where[$type] ?? '—'), $open > 0 ? Cell::money($open, Cell::WARN) : Cell::text('—'),
            ];
        }
        $doc->section('نان به نوع پرداخت', ['نوع', 'نان', 'مبلغ', 'سهم', 'پولش کجاست', 'وصول‌نشده'], $rows,
            [Cell::text('جمع'), Cell::number(Figures::totalLoaves($sales)), Cell::money($total), Cell::text(''), Cell::text(''),
                Cell::money(array_sum($outstanding->all()))]);

        $flourSales = FlourSale::query()->whereBetween('sold_on', [$f->toDateString(), $t->toDateString()]);
        $other = Income::query()->whereBetween('received_on', [$f->toDateString(), $t->toDateString()])
            ->selectRaw('category, count(*) n, sum(amount) a')->groupBy('category')->toBase()->get();
        $rows = [[Cell::text('فروش آرد'), Cell::number((clone $flourSales)->count()), Cell::money((float) (clone $flourSales)->sum('amount'))]];
        foreach ($other as $r) {
            $rows[] = [Cell::text(Income::CATEGORIES[$r->category] ?? $r->category), Cell::number($r->n), Cell::money($r->a)];
        }
        $doc->section('آرد و درآمد متفرقه', ['منبع', 'تعداد', 'مبلغ'], $rows);

        $granularity = $period->days() > 31 ? ($period->days() > 120 ? 'month' : 'week') : 'day';
        $series = ReportSeries::financial($f, $t, $granularity);
        $rows = $series->map(fn ($b) => [
            Cell::text(Fa::digits($b['label'])), Cell::money($b['income_bread']), Cell::money($b['income_flour']),
            Cell::money($b['income_other']), Cell::money($b['income']),
        ])->all();
        $doc->section('روند درآمد', ['بازه', 'نان', 'آرد', 'متفرقه', 'جمع'], $rows, null, null, $series->count() > 1 ? [
            'type' => 'bars',
            'labels' => $series->pluck('label')->map(fn ($l) => Fa::digits($l))->all(),
            'series' => [
                ['name' => 'نان', 'values' => $series->pluck('income_bread')->map(fn ($v) => Fa::moneyRaw($v))->all()],
                ['name' => 'آرد', 'values' => $series->pluck('income_flour')->map(fn ($v) => Fa::moneyRaw($v))->all()],
                ['name' => 'متفرقه', 'values' => $series->pluck('income_other')->map(fn ($v) => Fa::moneyRaw($v))->all()],
            ],
        ] : null);

        return $doc->toArray();
    }
}
