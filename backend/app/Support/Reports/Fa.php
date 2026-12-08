<?php

namespace App\Support\Reports;

use App\Support\Jalali;
use App\Support\Money;

/**
 * قالب‌بندی یکسان اعداد گزارش‌ها: ارقام فارسی، جداکنندهٔ «،»، اعشار «٫».
 *
 * مبلغ همیشه از تومانِ ذخیره‌شده با Money تبدیل می‌شود، پس اگر واحد
 * نانوایی ریال باشد ×۱۰ می‌شود و برچسب «ریال» می‌گیرد — همان خطایی که
 * اسکریپت قدیمی بله داشت (تومان را با برچسب ریال می‌نوشت) اینجا راه ندارد.
 */
final class Fa
{
    public static function digits(int|float|string|null $value): string
    {
        return strtr((string) $value, [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ]);
    }

    public static function number(float|int|string|null $value, int $decimals = 0): string
    {
        $value = (float) ($value ?? 0);
        $text = number_format(abs($value), $decimals, '٫', Money::GROUP_SEPARATOR);

        if ($decimals > 0) {
            $text = rtrim(rtrim($text, '0'), '٫');
        }

        return ($value < 0 && $text !== '0' ? '−' : '').self::digits($text);
    }

    /** مبلغ از تومانِ ذخیره‌شده، به واحد نانوایی (معمولاً ریال). */
    public static function money(float|int|string|null $toman, bool $unit = true): string
    {
        $shown = Money::convert($toman);
        $text = self::number($shown);

        return $unit ? $text.' '.Money::label() : $text;
    }

    /** مبلغ به واحد نمایش، برای ستون عددی اکسل. */
    public static function moneyRaw(float|int|string|null $toman): float
    {
        return round(Money::convert($toman), 0);
    }

    public static function bags(float|int|string|null $bags, bool $unit = true): string
    {
        return self::number($bags, 1).($unit ? ' کیسه' : '');
    }

    public static function percent(?float $value, int $decimals = 1): string
    {
        return $value === null ? '—' : self::number($value, $decimals).'٪';
    }

    /** درصد تغییر نسبت به دورهٔ قبل؛ null وقتی دورهٔ قبل صفر است. */
    public static function change(float $now, float $before): ?float
    {
        return abs($before) < 0.0001 ? null : round(($now - $before) / abs($before) * 100, 1);
    }

    /** شماره تلفن یا حساب، فقط دو رقم اول و آخر: ۰۹*****۴۷ (ستاره، چون «•» با صفر فارسی «۰» اشتباه می‌شود). */
    public static function mask(?string $value, int $keepStart = 2, int $keepEnd = 2): string
    {
        $digits = preg_replace('/\D/', '', Jalali::toLatinDigits((string) $value));
        if ($digits === '' || $digits === null) {
            return '—';
        }
        if (strlen($digits) <= $keepStart + $keepEnd) {
            return str_repeat('*', strlen($digits));
        }

        // در متن راست‌به‌چپ، ستاره‌های بین دو عدد جای اول و آخر را عوض
        // می‌کنند (۶۷***۰۹). با جاسازی چپ‌به‌راست (LRE … PDF) ترتیب درست می‌ماند.
        return "\u{202A}".self::digits(substr($digits, 0, $keepStart).str_repeat('*', strlen($digits) - $keepStart - $keepEnd).substr($digits, -$keepEnd))."\u{202C}";
    }
}
