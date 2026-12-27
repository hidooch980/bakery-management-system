<?php

namespace App\Support\Reports;

use App\Support\StaffYield;

/** بازده و ضایعات: چانه در هر کیسه در برابر فرمول، و نانی که پول نشد. */
class YieldReport extends Report
{
    public static function key(): string
    {
        return 'yield';
    }

    public static function title(): string
    {
        return 'بازده و ضایعات';
    }

    public static function subtitle(): string
    {
        return 'چانه در هر کیسه در برابر فرمول، کسری، منزل، خیرات و ضایعات.';
    }

    public static function permission(): string
    {
        return 'view-all-reports';
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $doc = self::doc($period, $compare);
        $prev = $compare ? $period->previous() : null;
        [$f, $t] = [$period->from, $period->to];
        $prod = Figures::production($f, $t);
        $pp = $prev ? Figures::production($prev->from, $prev->to) : null;
        $sales = Figures::salesByType($f, $t);
        $ps = $prev ? Figures::salesByType($prev->from, $prev->to) : null;
        $short = Figures::shortfallLoaves($sales);
        $unpaid = $short + $sales['home']['loaves'] + $sales['charity']['loaves'] + $sales['waste']['loaves'];
        $baked = max(1, $prod['chane']);
        $punpaid = $ps ? Figures::shortfallLoaves($ps) + $ps['home']['loaves'] + $ps['charity']['loaves'] + $ps['waste']['loaves'] : null;

        $doc->kpi('کیسهٔ خمیرشده', Fa::bags($prod['bags']), $prod['bags'], $pp['bags'] ?? null)
            ->kpi('چانه', Fa::number($prod['chane']), $prod['chane'], $pp['chane'] ?? null)
            ->kpi('چانه در هر کیسه', $prod['per_bag'] === null ? '—' : Fa::number($prod['per_bag'], 1), $prod['per_bag'], $pp['per_bag'] ?? null, true,
                'فرمول: '.Fa::number($prod['expected']), ($prod['ratio'] ?? 100) < 90 ? Cell::WARN : null)
            ->kpi('چانهٔ کمتر از فرمول', Fa::number($prod['missing_chane'] ?? 0), (float) ($prod['missing_chane'] ?? 0), $pp ? (float) ($pp['missing_chane'] ?? 0) : null, false)
            ->kpi('کسری نان', Fa::number($short), $short, $ps ? Figures::shortfallLoaves($ps) : null, false)
            ->kpi('ضایعات', Fa::number($sales['waste']['loaves']), $sales['waste']['loaves'], $ps['waste']['loaves'] ?? null, false)
            ->kpi('نان بی‌پول از پخت', Fa::percent(round($unpaid / $baked * 100, 1)), $unpaid, $punpaid, false, 'کسری + منزل + خیرات + ضایعات');

        if ($sales['waste']['loaves'] === 0 && $prod['chane'] > 0) {
            $doc->note('در این دوره هیچ ضایعاتی ثبت نشده است. اگر نان سوخته یا خراب شده، با نوع «ضایعات» ثبت شود تا اینجا دیده شود.', 'warn');
        }

        $granularity = $period->days() > 62 ? 'month' : ($period->days() > 10 ? 'week' : 'day');
        $buckets = Figures::buckets($f, $t, $granularity);
        $rows = [];
        $perBag = [];
        $lowBuckets = [];
        foreach ($buckets as $b) {
            $p = Figures::production($b['from'], $b['to']);
            $s = Figures::salesByType($b['from'], $b['to']);
            $perBag[] = $p['per_bag'] ?? 0;
            if ($p['bags'] > 0 && $p['ratio'] !== null && $p['ratio'] < 90) {
                $lowBuckets[] = $b['label_fa'].' ('.Fa::number($p['per_bag'], 1).')';
            }
            $rows[] = [
                Cell::text($b['label_fa']), Cell::bags($p['bags']), Cell::number($p['chane']),
                Cell::number($p['per_bag'] ?? 0, 1, ($p['ratio'] ?? 100) < 90 ? Cell::WARN : null),
                Cell::percent($p['ratio']), Cell::number(Figures::shortfallLoaves($s), 0, Figures::shortfallLoaves($s) > 0 ? Cell::WARN : null),
                Cell::number($s['home']['loaves']), Cell::number($s['charity']['loaves']), Cell::number($s['waste']['loaves']),
            ];
        }

        if ($prod['per_bag'] !== null && $prod['ratio'] !== null && $prod['ratio'] < 90) {
            $doc->note(
                'افت بازده نسبت به فرمول: میانگین چانه در هر کیسه '.Fa::number($prod['per_bag'], 1)
                .' در برابر فرمول '.Fa::number($prod['expected']).' ('.Fa::percent($prod['ratio']).') است و '
                .Fa::number($prod['missing_chane'] ?? 0).' چانه کمتر از انتظار ثبت شده.',
                'warn'
            );
        } elseif ($lowBuckets !== []) {
            $sample = implode('، ', array_slice($lowBuckets, 0, 3));
            $doc->note(
                'افت بازده در '.Fa::number(count($lowBuckets)).' بازه زیر ۹۰٪ فرمول ('.Fa::number($prod['expected']).' چانه/کیسه): '.$sample.'.',
                'warn'
            );
        }

        $doc->section('روند بازده', ['بازه', 'کیسه', 'چانه', 'چانه/کیسه', 'نسبت به فرمول', 'کسری', 'منزل', 'خیرات', 'ضایعات'], $rows, null, null,
            count($buckets) > 1 ? ['type' => 'line', 'labels' => array_column($buckets, 'label_fa'),
                'series' => [['name' => 'چانه در هر کیسه', 'values' => $perBag]], 'reference' => $prod['expected'],
                'reference_label' => 'فرمول'] : null);

        $people = StaffYield::between($f, $t);
        $doc->section('بازده به ثبت‌کنندهٔ چانه', ['ثبت‌کننده', 'کیسه', 'دسته', 'چانه/کیسه', 'نسبت به فرمول'],
            $people->map(fn ($r) => [
                Cell::text($r['user']), Cell::bags($r['bags']), Cell::number($r['batches']),
                Cell::number($r['perBag'], 1, $r['isLow'] ? Cell::NEG : null), Cell::percent(round($r['ratio'] * 100, 1)),
            ])->all(), null,
            'چانه به نام کسی ثبت می‌شود که آن را در اپ وارد کرده؛ اگر فروشنده به‌جای چانه‌گیر ثبت کند، این جدول بازدهِ واقعیِ هر نفر نیست. فقط نفراتی با دست‌کم '.Fa::number(StaffYield::MIN_BAGS).' کیسه.');

        $doc->section('نان از تنور تا پول', ['', 'نان', 'سهم از پخت'], array_map(fn ($r) => [
            Cell::text($r[0]), Cell::number($r[1]), Cell::percent(round($r[1] / $baked * 100, 1)),
        ], [
            ['پخت (چانه)', $prod['chane']],
            ['کارتخوان', $sales['card']['loaves']],
            ['نقد و نسیه و مدارس', $sales['cash']['loaves'] + $sales['credit']['loaves'] + $sales['schools']['loaves'] + $sales['other']['loaves']],
            ['منزل کارکنان', $sales['home']['loaves']],
            ['خیرات', $sales['charity']['loaves']],
            ['کسری', $short],
            ['ضایعات', $sales['waste']['loaves']],
        ]));

        return $doc->toArray();
    }
}
