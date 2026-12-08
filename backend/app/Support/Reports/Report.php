<?php

namespace App\Support\Reports;

/**
 * یک گزارش: کلید، عنوان، مجوزی که برای دیدنش لازم است، و سازندهٔ سند.
 */
abstract class Report
{
    abstract public static function key(): string;

    abstract public static function title(): string;

    /** یک خط زیر عنوان: این صفحه به چه پرسشی جواب می‌دهد. */
    abstract public static function subtitle(): string;

    /** مجوز Spatie برای دیدن این گزارش در پنل و API. */
    public static function permission(): string
    {
        return 'view-financial-reports';
    }

    /** گزارش‌هایی که به دوره وابسته نیستند (مثل پیش‌بینی پول) این را true می‌کنند. */
    public static function ignoresPeriod(): bool
    {
        return false;
    }

    abstract public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array;

    protected static function doc(ReportPeriod $period, bool $compare): Doc
    {
        return new Doc(static::key(), static::title(), $period, $compare ? $period->previous() : null, static::subtitle());
    }
}
