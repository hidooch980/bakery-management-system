<?php

namespace App\Support\Reports;

use App\Support\FlourDieselReportData;

/** نسخهٔ اکسل/چاپ گزارش کامل آرد و گازوئیل، از همان عددهای صفحهٔ اپ. */
class FlourDieselReport extends Report
{
    public static function key(): string
    {
        return 'flour-diesel';
    }

    public static function title(): string
    {
        return 'گزارش کامل آرد و گازوئیل';
    }

    public static function subtitle(): string
    {
        return 'موجودی، مصرف امروز و ماه، شیفت، هزینه هر نان و هشدارها';
    }

    public static function permission(): string
    {
        return 'view-all-reports';
    }

    public static function ignoresPeriod(): bool
    {
        return true;
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $d = FlourDieselReportData::build();
        $f = $d['flour'];
        $g = $d['diesel'];
        $doc = self::doc($period, false);
        $doc->kpi('آرد موجود', Fa::bags($f['stock_bags']))
            ->kpi('گازوئیل موجود', Fa::number($g['tank_litres'], 1).' لیتر')
            ->kpi('مصرف امروز آرد', Fa::bags($f['today_bags']))
            ->kpi('مصرف امروز گازوئیل', Fa::number($g['today_litres'], 1).' لیتر');
        foreach ($d['alerts'] as $alert) {
            $doc->note($alert['text'], 'warn');
        }
        $row = fn (string $label, ?string $value) => [Cell::text($label), Cell::text(Fa::digits($value ?? 'ثبت نشده'))];
        $money = fn ($v) => $v === null ? null : Fa::money($v);
        $doc->section('آرد', ['مورد', 'مقدار'], [
            $row('موجودی انبار', Fa::bags($f['stock_bags']).' ('.Fa::number($f['stock_kg']).' کیلوگرم)'),
            $row('مصرف این ماه', Fa::bags($f['month_bags'])),
            $row('نان هر کیسه (میانگین ماه)', $f['bread_per_bag'] === null ? null : Fa::number($f['bread_per_bag'], 1).' نان'),
            $row('سهمیه مانده سامانه آرد', Fa::number($f['quota_remaining_kg']).' کیلوگرم'),
            $row('آخرین ورود آرد', $f['last_in'] ? ($f['last_in']['date_label'].'، '.Fa::bags($f['last_in']['bags']).($f['last_in']['factory'] ? '، '.$f['last_in']['factory'] : '')) : null),
            $row('هزینه آرد هر نان', $money($f['cost_per_bread'])),
            $row('سود هر کیسه آرد', $money($f['profit_per_bag'])),
        ]);
        $doc->section('گازوئیل', ['مورد', 'مقدار'], [
            $row('موجودی مخزن (برآورد)', Fa::number($g['tank_litres'], 1).' لیتر'.($g['tank_days_left'] !== null ? '، حدود '.$g['tank_days_left'].' روز' : '')),
            $row('مصرف این ماه', Fa::number($g['month_litres'], 1).' لیتر'),
            $row('مصرف هر کیسه آرد', Fa::number($g['litres_per_bag'], 1).' لیتر'),
            $row('مصرف هر ۱٬۰۰۰ نان', $g['per_1000_bread'] === null ? null : Fa::number($g['per_1000_bread'], 1).' لیتر'),
            $row('آخرین خرید گازوئیل', $g['last_in'] ? ($g['last_in']['date_label'].'، '.Fa::number($g['last_in']['litres']).' لیتر') : null),
            $row('این ماه نسبت به ماه قبل', $g['month_vs_prev_percent'] === null ? null : Fa::percent($g['month_vs_prev_percent'])),
            $row('مصرف غیرعادی امروز', $g['abnormal_today'] ? 'دیده شد' : 'دیده نشد'),
        ]);
        $doc->section('مصرف ۷ روز اخیر', ['روز', 'آرد (کیسه)', 'گازوئیل (لیتر)'],
            collect($d['series_7_days'])->map(fn ($r) => [
                Cell::text(Fa::digits($r['date_label'])), Cell::number($r['flour_bags'], 2), Cell::number($r['diesel_litres'], 1),
            ])->all(), null, $d['note']);

        return $doc->toArray();
    }
}
