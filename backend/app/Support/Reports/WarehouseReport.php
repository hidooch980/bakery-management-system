<?php

namespace App\Support\Reports;

use App\Models\InventoryItem;
use App\Models\StockCount;
use App\Support\DieselLedger;
use App\Support\Jalali;
use App\Support\ReportSeries;

/**
 * انبار: اول دوره، ورود، خروج و آخر دوره برای هر کالا؛ اصلاحِ شمارش جدا.
 *
 * شمارش انبار و اصلاح موجودی ورود و خروج واقعی نیستند — نشان می‌دهند
 * ثبتی جا افتاده — پس در ستون خودشان می‌آیند، نه قاطی خرید و مصرف.
 */
class WarehouseReport extends Report
{
    private const ADJUSTMENTS = ['stocktake', 'correction'];

    public static function key(): string
    {
        return 'warehouse';
    }

    public static function title(): string
    {
        return 'انبار';
    }

    public static function subtitle(): string
    {
        return 'آرد، نمک، خمیرمایه و گازوئیل: اول دوره، ورود، خروج، آخر دوره؛ اصلاح شمارش جدا.';
    }

    public static function permission(): string
    {
        return 'view-all-reports';
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $doc = self::doc($period, $compare);
        [$f, $t] = [$period->from, $period->to];

        $rows = [];
        $flourKpi = null;
        $lowStockItems = [];
        $negativeStockItems = [];
        foreach (InventoryItem::query()->orderBy('id')->get() as $item) {
            $j = ReportSeries::itemJourney($item, $f, $t);
            $bw = $item->bagWeightKg();
            $show = fn (float $kg) => $bw > 0 ? Fa::bags($kg / $bw) : Fa::number($kg, 2).' '.($item->unit ?: 'کیلو');
            $raw = fn (float $kg) => $bw > 0 ? round($kg / $bw, 2) : round($kg, 2);

            $flowIn = array_values(array_filter($j['in'], fn ($r) => ! in_array($r['reason'], self::ADJUSTMENTS, true)));
            $flowOut = array_values(array_filter($j['out'], fn ($r) => ! in_array($r['reason'], self::ADJUSTMENTS, true)));
            $adjust = array_sum(array_map(fn ($r) => $r['kg'], array_filter($j['in'], fn ($r) => in_array($r['reason'], self::ADJUSTMENTS, true))))
                - array_sum(array_map(fn ($r) => $r['kg'], array_filter($j['out'], fn ($r) => in_array($r['reason'], self::ADJUSTMENTS, true))));
            $inKg = array_sum(array_column($flowIn, 'kg'));
            $outKg = array_sum(array_column($flowOut, 'kg'));

            if ($j['opening_kg'] == 0 && $j['closing_kg'] == 0 && $inKg == 0 && $outKg == 0 && $adjust == 0) {
                continue;
            }
            $detail = fn (array $list) => implode('، ', array_map(fn ($r) => $r['label'].': '.$show($r['kg']), $list)) ?: '—';

            $rows[] = [
                Cell::text($item->name),
                ['text' => $show($j['opening_kg']), 'raw' => $raw($j['opening_kg']), 'tone' => null],
                ['text' => $show($inKg), 'raw' => $raw($inKg), 'tone' => null],
                Cell::text($detail($flowIn), Cell::MUTED),
                ['text' => $show($outKg), 'raw' => $raw($outKg), 'tone' => null],
                Cell::text($detail($flowOut), Cell::MUTED),
                ['text' => abs($adjust) < 0.001 ? '—' : ($adjust > 0 ? '+' : '−').$show(abs($adjust)), 'raw' => $raw($adjust), 'tone' => abs($adjust) < 0.001 ? null : Cell::WARN],
                ['text' => $show($j['closing_kg']), 'raw' => $raw($j['closing_kg']), 'tone' => $j['closing_kg'] < 0 ? Cell::NEG : null],
            ];

            if ($j['closing_kg'] < 0) {
                $negativeStockItems[] = $item->name.' ('.$show($j['closing_kg']).')';
            } elseif ((float) ($item->low_threshold ?? 0) > 0 && $j['closing_kg'] <= (float) $item->low_threshold) {
                $lowStockItems[] = $item->name.' ('.$show($j['closing_kg']).')';
            }

            if ($item->key === InventoryItem::FLOUR) {
                $flourKpi = compact('j', 'inKg', 'outKg', 'adjust', 'bw');
            }
        }

        if ($flourKpi) {
            $bw = max(0.001, $flourKpi['bw']);
            $doc->kpi('آرد اول دوره', Fa::bags($flourKpi['j']['opening_kg'] / $bw))
                ->kpi('ورود آرد', Fa::bags($flourKpi['inKg'] / $bw), null, null, true, 'بدون اصلاح شمارش')
                ->kpi('خروج آرد', Fa::bags($flourKpi['outKg'] / $bw))
                ->kpi('اصلاح شمارش', (abs($flourKpi['adjust']) < 0.001 ? '' : ($flourKpi['adjust'] > 0 ? '+' : '−')).Fa::bags(abs($flourKpi['adjust']) / $bw), null, null, true,
                    'جدا از ورود و خروج', abs($flourKpi['adjust']) > 0.001 ? Cell::WARN : null)
                ->kpi('آرد آخر دوره', Fa::bags($flourKpi['j']['closing_kg'] / $bw));

            $adjustBags = abs($flourKpi['adjust']) / $bw;
            if ($adjustBags >= 5) {
                $doc->note('هشدار انحراف آرد: در این دوره '.Fa::bags($adjustBags).' اصلاح شمارش آرد ثبت شده؛ تطبیق ورودی‌ها و خمیرگیری پیشنهاد می‌شود.', 'warn');
            }
        }

        if ($negativeStockItems !== []) {
            $doc->note('موجودی منفی در پایان دوره: '.implode('، ', $negativeStockItems).' — احتمالاً ورود بار ثبت نشده است.', 'bad');
        }
        if ($lowStockItems !== []) {
            $doc->note('هشدار کمبود موجودی: '.implode('، ', $lowStockItems).' به آستانهٔ سفارش رسیده است.', 'warn');
        }

        $doc->section('گردش انبار (بدون اصلاح شمارش)', ['کالا', 'اول دوره', 'ورود', 'جزئیات ورود', 'خروج', 'جزئیات خروج', 'اصلاح شمارش', 'آخر دوره'], $rows, null,
            'کالاهای کیسه‌ای به کیسه، بقیه به واحد خودشان.');

        $counts = StockCount::query()->with('item')
            ->whereBetween('counted_at', [$f, $t])->orderBy('counted_at')->get();
        $doc->section('اصلاح‌های شمارش انبار — جدا از گردش', ['تاریخ', 'کالا', 'موجودی سیستم', 'شمارش‌شده', 'اختلاف', ''],
            $counts->map(function (StockCount $c) {
                $bw = $c->item?->bagWeightKg() ?: 0;
                $conv = fn ($kg) => $bw > 0 ? (float) $kg / $bw : (float) $kg;
                $diff = $conv($c->counted_quantity) - $conv($c->expected_quantity);
                $big = $bw > 0 ? abs($diff) >= 10 : false;

                return [
                    Cell::text(Fa::digits((string) Jalali::date($c->counted_at))),
                    Cell::text($c->item?->name ?? '—'),
                    Cell::number($conv($c->expected_quantity), 1),
                    Cell::number($conv($c->counted_quantity), 1),
                    Cell::number($diff, 1, $diff > 0 ? Cell::POS : ($diff < 0 ? Cell::NEG : null)),
                    $big ? Cell::text('بزرگ — بررسی شود', Cell::NEG) : Cell::text(''),
                ];
            })->all(), null, 'آرد به کیسه. هر اختلاف بزرگ یعنی ثبتی جا افتاده است.');

        try {
            $d = DieselLedger::month((string) Jalali::format($f, 'Y/m'));
        } catch (\Throwable) {
            $d = null;
        }
        if ($d) {
            $bagsBaked = (float) ($d['bags_baked'] ?? 0);
            $consumedLitres = (float) ($d['consumed_litres'] ?? 0);
            $deliveredLitres = (float) ($d['delivered_litres'] ?? 0);
            $litresPerBag = $bagsBaked > 0 && $consumedLitres > 0
                ? round($consumedLitres / $bagsBaked, 2)
                : (float) ($d['litres_per_bag'] ?? 0);

            if ($bagsBaked > 0 && ($consumedLitres > 0 || $deliveredLitres > 0)) {
                $kpiNote = $deliveredLitres > 0
                    ? 'تحویل/کیسه: '.Fa::number($deliveredLitres / $bagsBaked, 1).' لیتر ('.Fa::number($bagsBaked).' کیسه)'
                    : 'بر پایهٔ '.Fa::number($bagsBaked).' کیسه پخت';
                $doc->kpi('گازوئیل به ازای هر کیسه آرد', Fa::number($litresPerBag, 1).' لیتر', null, null, false, $kpiNote);
            }

            $line = fn (string $label, $v, ?string $tone = null) => [Cell::text($label), Cell::number($v, 1, $tone)];
            $dieselRows = [
                $line('ماندهٔ سهمیه از قبل', $d['quota_opening_litres']),
                $line('سهمیهٔ ماه', $d['quota_litres']),
                $line('تحویل‌گرفته', $d['delivered_litres']),
                $line('ماندهٔ سهمیهٔ قابل دریافت', $d['quota_closing_litres']),
                $line('مصرف برآوردی ('.Fa::number($d['bags_baked']).' کیسه × '.Fa::number($d['litres_per_bag'], 1).')', $d['consumed_litres']),
                $line('مصرف گازوئیل به ازای هر کیسه آرد', $litresPerBag),
                $line('باک اول ماه (برآورد)', max(0, $d['tank_opening_litres']), $d['tank_opening_litres'] < 0 ? Cell::NEG : null),
                $line('باک آخر ماه (برآورد)', max(0, $d['tank_closing_litres']), $d['tank_closing_litres'] < 0 ? Cell::NEG : null),
            ];
            $doc->section('گازوئیل — '.Fa::digits((string) $d['month_label']).' ('.Fa::digits($d['from_label']).' تا '.Fa::digits($d['to_label']).')', ['', 'لیتر'], $dieselRows, null, 'مصرف و باک برآورد از خمیرِ ثبت‌شده‌اند، نه اندازه‌گیری واقعی.');
            if ($d['tank_closing_litres'] < 0 || $d['tank_opening_litres'] < 0) {
                $doc->note('برآورد باک گازوئیل با ثبت‌ها نمی‌خواند و صفر نشان داده شده است: سطح واقعی باک ثبت شود تا مبنا درست شود.', 'bad');
            }
        }

        return $doc->toArray();
    }
}
