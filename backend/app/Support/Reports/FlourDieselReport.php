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
        return 'موجودی، مصرف دورهٔ انتخابی، شیفت، هزینه هر نان و هشدارها';
    }

    public static function permission(): string
    {
        return 'view-all-reports';
    }


    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $d = FlourDieselReportData::build(null, $period);
        $f = $d['flour'];
        $g = $d['diesel'];
        $doc = self::doc($period, $compare);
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
            $row('ماندهٔ سهمیهٔ قابل دریافت', $g['quota_remaining_litres'] === null ? null : Fa::number($g['quota_remaining_litres'], 1).' لیتر'),
            $row('مصرف واقعی هر کیسه (از سطح باک)', $g['real_litres_per_bag'] === null ? null : Fa::number($g['real_litres_per_bag'], 2).' لیتر'),
            $row('تحویل‌های این ماه', Fa::number($g['delivery_month_litres'], 1).' لیتر ('.Fa::number($g['delivery_month_count']).' تحویل)'),
            $row('میانگین قیمت هر لیتر این ماه', $money($g['delivery_month_avg_price'])),
            $row('تحویل بعدی تا', $g['next_delivery_label']),
        ]);
        $per = $d['period'];
        $doc->section('دورهٔ انتخابی — '.Fa::digits($per['label']), ['مورد', 'مقدار'], [
            $row('مصرف آرد دوره', Fa::bags($per['flour_bags']).' ('.Fa::number($per['flour_kg']).' کیلوگرم)'),
            $row('ورود آرد دوره', Fa::bags($per['flour_in_bags']).' ('.Fa::number($per['flour_in_kg']).' کیلوگرم)'),
            $row('مبلغ ورود آرد دوره', $money($per['flour_in_amount'])),
            $row('نان دوره', Fa::number($per['bread']).' نان'),
            $row('نان هر کیسه دوره', $per['bread_per_bag'] === null ? null : Fa::number($per['bread_per_bag'], 1).' نان'),
            $row('مصرف گازوئیل دوره (برآورد)', Fa::number($per['diesel_litres'], 1).' لیتر'),
            $row('تحویل گازوئیل دوره', Fa::number($per['diesel_delivered_litres'], 1).' لیتر ('.Fa::number($per['diesel_deliveries_count']).' تحویل)'),
            $row('مبلغ تحویل گازوئیل دوره', $money($per['diesel_amount'])),
            $row('میانگین قیمت هر لیتر دوره', $money($per['diesel_avg_price_per_litre'])),
        ]);
        $doc->section('روزبه‌روز دورهٔ انتخابی', ['روز', 'آرد (کیسه)', 'نان', 'گازوئیل (لیتر)'],
            collect($per['series'])->map(fn ($r) => [
                Cell::text(Fa::digits($r['date_label'])), Cell::number($r['flour_bags'], 2),
                Cell::number($r['bread']), Cell::number($r['diesel_litres'], 1),
            ])->all(), null, $per['series_truncated'] ? 'فقط ۹۲ روز اول دوره در جدول آمده است.' : null);
        $doc->section('مصرف ۷ روز اخیر', ['روز', 'آرد (کیسه)', 'گازوئیل (لیتر)'],
            collect($d['series_7_days'])->map(fn ($r) => [
                Cell::text(Fa::digits($r['date_label'])), Cell::number($r['flour_bags'], 2), Cell::number($r['diesel_litres'], 1),
            ])->all(), null, $d['note']);

        return $doc->toArray();
    }
}
