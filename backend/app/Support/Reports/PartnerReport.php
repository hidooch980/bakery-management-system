<?php

namespace App\Support\Reports;

use App\Models\Customer;
use App\Support\Jalali;
use App\Support\PartnerStatement;

/** همکاران: مانده در ابتدا و انتهای بازه، و صورت‌حساب یک همکار با ماندهٔ در جریان. */
class PartnerReport extends Report
{
    public static function key(): string
    {
        return 'partners';
    }

    public static function title(): string
    {
        return 'همکاران';
    }

    public static function subtitle(): string
    {
        return 'آرد امانی هر همکار در بازه، و صورت‌حساب با ماندهٔ در جریان.';
    }

    public static function permission(): string
    {
        return 'view-all-reports';
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $doc = self::doc($period, false);
        [$f, $t] = [$period->from, $period->to];

        $partners = Customer::query()->partners()->orderBy('name')->get();
        $rows = [];
        $sum = ['open' => 0.0, 'lent' => 0.0, 'borrowed' => 0.0, 'close' => 0.0];
        $selected = null;
        $wanted = (int) ($options['partner'] ?? 0);
        foreach ($partners as $p) {
            $st = PartnerStatement::for($p, $f, $t);
            $lent = (float) $st->rows->where('delta', '>', 0)->sum('delta');
            $borrowed = (float) -$st->rows->where('delta', '<', 0)->sum('delta');
            $sum['open'] += $st->opening;
            $sum['lent'] += $lent;
            $sum['borrowed'] += $borrowed;
            $sum['close'] += $st->closing;
            $rows[] = [Cell::text(trim($p->name)), self::balanceCell($st->opening), Cell::bags($lent), Cell::bags($borrowed), self::balanceCell($st->closing),
                Cell::number($st->rows->count())];
            if ($wanted === $p->id || ($wanted === 0 && $selected === null && $st->rows->isNotEmpty())) {
                $selected = $st;
            }
        }

        $doc->kpi('طلب ما در پایان بازه', Fa::bags(max(0, $sum['close'])), null, null, true, 'خالص همهٔ همکاران', $sum['close'] > 0 ? Cell::POS : null)
            ->kpi('دادیم در بازه', Fa::bags($sum['lent']))
            ->kpi('گرفتیم در بازه', Fa::bags($sum['borrowed']))
            ->kpi('همکاران', Fa::number($partners->count()));

        $doc->section('همهٔ همکاران', ['همکار', 'ماندهٔ اول بازه', 'دادیم', 'گرفتیم', 'ماندهٔ آخر بازه', 'ردیف'], $rows,
            [Cell::text('جمع'), self::balanceCell($sum['open']), Cell::bags($sum['lent']), Cell::bags($sum['borrowed']), self::balanceCell($sum['close']), Cell::text('')],
            'مثبت = طلب ما (آرد نزد اوست)، منفی = بدهی ما. به کیسه.');

        if ($selected) {
            $p = $selected->partner;
            $list = [[Cell::text('—'), Cell::text('ماندهٔ اول بازه'), Cell::text(''), Cell::text(''), self::balanceCell($selected->opening), Cell::text('')]];
            foreach ($selected->rows as $r) {
                $list[] = [
                    Cell::text(Fa::digits((string) Jalali::date($r['date']))),
                    Cell::text($r['label']),
                    $r['delta'] > 0 ? Cell::bags($r['delta']) : Cell::text(''),
                    $r['delta'] < 0 ? Cell::bags(-$r['delta']) : Cell::text(''),
                    self::balanceCell($r['balance']),
                    Cell::text($r['note'] ?: '', Cell::MUTED),
                ];
            }
            $doc->section('صورت‌حساب — '.trim($p->name).' • تلفن '.Fa::mask($p->phone),
                ['تاریخ', 'شرح', 'دادیم', 'گرفتیم', 'مانده', 'یادداشت'], $list,
                [Cell::text('پایان بازه'), Cell::text(''), Cell::text(''), Cell::text(''), self::balanceCell($selected->closing), Cell::text('')],
                'ماندهٔ امروز: '.Fa::digits(PartnerStatement::headline($selected->current)['label']), null, 'statement');
        }

        return $doc->options([
            'partners' => $partners->map(fn (Customer $c) => ['id' => $c->id, 'name' => trim($c->name)])->values()->all(),
            'partner' => $selected?->partner->id,
        ])->toArray();
    }

    private static function balanceCell(float $bags): array
    {
        if (abs($bags) < 0.001) {
            return ['text' => 'تسویه', 'raw' => 0.0, 'tone' => Cell::MUTED];
        }

        return ['text' => ($bags > 0 ? 'طلب ما ' : 'بدهی ما ').Fa::bags(abs($bags), false), 'raw' => round($bags, 2), 'tone' => $bags > 0 ? Cell::POS : Cell::NEG];
    }
}
