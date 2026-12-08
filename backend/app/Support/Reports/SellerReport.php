<?php

namespace App\Support\Reports;

use App\Models\Sale;
use App\Models\SettlementRequest;
use App\Models\User;
use App\Support\SellerSettlement;
use Illuminate\Support\Carbon;

/** عملکرد فروشنده: فروش، کسری، تسویه و پولی که هنوز نزد اوست. */
class SellerReport extends Report
{
    public static function key(): string
    {
        return 'sellers';
    }

    public static function title(): string
    {
        return 'فروشندگان';
    }

    public static function subtitle(): string
    {
        return 'هر فروشنده: نان، مبلغ، کسری، تسویه و ماندهٔ حساب.';
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $doc = self::doc($period, $compare);
        $prev = $compare ? $period->previous() : null;
        [$f, $t] = [$period->from, $period->to];

        $ids = Sale::query()->whereBetween('created_at', [$f, $t])->distinct()->pluck('user_id')
            ->merge(User::role('seller')->where('is_active', true)->pluck('id'))->filter()->unique();
        $sellers = User::query()->whereIn('id', $ids)->orderBy('name')->get();

        $rows = [];
        $types = [];
        $tot = ['loaves' => 0, 'amount' => 0.0, 'short' => 0, 'shortAmt' => 0.0, 'settled' => 0.0, 'balance' => 0.0];
        $ptot = ['loaves' => 0, 'amount' => 0.0, 'short' => 0];
        foreach ($sellers as $s) {
            $r = self::seller($s, $f, $t);
            $p = $prev ? self::seller($s, $prev->from, $prev->to) : null;
            $balance = (float) (SellerSettlement::balanceFor($s)['balance'] ?? 0);
            foreach (['loaves', 'amount', 'short', 'shortAmt', 'settled'] as $k) {
                $tot[$k] += $r[$k];
            }
            $tot['balance'] += $balance;
            if ($p) {
                foreach (['loaves', 'amount', 'short'] as $k) {
                    $ptot[$k] += $p[$k];
                }
            }
            $rows[] = [
                Cell::text($s->name), Cell::number($r['days']), Cell::number($r['loaves']),
                Cell::number($r['days'] ? $r['loaves'] / $r['days'] : 0), Cell::money($r['amount']),
                Cell::number($r['short'], 0, $r['short'] > 0 ? Cell::WARN : null),
                Cell::percent($r['loaves'] ? round($r['short'] / $r['loaves'] * 100, 1) : null),
                Cell::money($r['shortAmt']), Cell::money($r['settled']),
                Cell::money($balance, $balance > 0 ? Cell::WARN : null),
                $p ? Cell::change($r['loaves'], $p['loaves']) : Cell::text('—'),
                $p ? Cell::change($r['short'], $p['short'], false) : Cell::text('—'),
            ];
            $by = $r['by'];
            $types[] = array_merge([Cell::text($s->name)], array_map(fn ($type) => Cell::number($by[$type]['loaves']), array_keys(Sale::PAYMENT_LABELS)));
        }

        $doc->kpi('نان فروخته‌شده', Fa::number($tot['loaves']), $tot['loaves'], $prev ? $ptot['loaves'] : null)
            ->kpi('مبلغ فروش', Fa::money($tot['amount']), $tot['amount'], $prev ? $ptot['amount'] : null)
            ->kpi('کسری', Fa::number($tot['short']).' نان', $tot['short'], $prev ? $ptot['short'] : null, false, Fa::money($tot['shortAmt']))
            ->kpi('تسویه در دوره', Fa::money($tot['settled']))
            ->kpi('ماندهٔ حساب فروشندگان (امروز)', Fa::money($tot['balance']), null, null, true, 'نقد و کسریِ تحویل‌نشده', $tot['balance'] > 0 ? Cell::WARN : null);

        $doc->section('فروشندگان در این دوره', ['فروشنده', 'روز', 'نان', 'نان در روز', 'مبلغ', 'کسری', 'کسری ٪', 'مبلغ کسری', 'تسویه در دوره', 'ماندهٔ امروز', 'تغییر نان', 'تغییر کسری'], $rows, null,
            'ماندهٔ امروز همان ماندهٔ «حساب فروشنده» است: نقد و کسری‌ای که هنوز تحویل نشده.');
        $doc->section('نان به نوع فروش', array_merge(['فروشنده'], array_values(Sale::PAYMENT_LABELS)), $types);

        return $doc->toArray();
    }

    private static function seller(User $s, Carbon $f, Carbon $t): array
    {
        $by = Figures::salesByType($f, $t, $s->id);

        return [
            'by' => $by,
            'days' => (int) Sale::query()->where('user_id', $s->id)->whereBetween('created_at', [$f, $t])->selectRaw('count(distinct date(created_at)) d')->value('d'),
            'loaves' => Figures::totalLoaves($by),
            'amount' => round(array_sum(array_column($by, 'amount')), 2),
            'short' => Figures::shortfallLoaves($by),
            'shortAmt' => round((float) Sale::query()->where('user_id', $s->id)->whereBetween('created_at', [$f, $t])->sum('shortfall_amount'), 2),
            'settled' => round((float) SettlementRequest::query()->where('user_id', $s->id)->whereNotNull('confirmed_at')
                ->whereBetween('confirmed_at', [$f, $t])->sum('amount'), 2),
        ];
    }
}
