<?php

namespace App\Support\Reports;

/**
 * یک خانهٔ جدول گزارش: متنِ آمادهٔ نمایش، عدد خام برای اکسل، و رنگ.
 *
 * هر گزارش خانه‌هایش را با این‌ها می‌سازد تا پنل، اپ، اکسل و PDF یک
 * متن را نشان دهند و اکسل در عین حال عدد قابل جمع داشته باشد.
 */
final class Cell
{
    public const POS = 'pos';

    public const NEG = 'neg';

    public const WARN = 'warn';

    public const MUTED = 'muted';

    public static function text(?string $text, ?string $tone = null): array
    {
        return ['text' => $text ?? '—', 'raw' => null, 'tone' => $tone];
    }

    public static function money(float|int|string|null $toman, ?string $tone = null): array
    {
        return ['text' => Fa::money($toman, false), 'raw' => Fa::moneyRaw($toman), 'tone' => $tone];
    }

    public static function number(float|int|string|null $value, int $decimals = 0, ?string $tone = null, string $suffix = ''): array
    {
        return ['text' => Fa::number($value, $decimals).$suffix, 'raw' => round((float) $value, $decimals), 'tone' => $tone];
    }

    public static function bags(float|int|string|null $bags, ?string $tone = null): array
    {
        return ['text' => Fa::bags($bags, false), 'raw' => round((float) $bags, 2), 'tone' => $tone];
    }

    public static function percent(?float $value, ?string $tone = null): array
    {
        return ['text' => Fa::percent($value), 'raw' => $value, 'tone' => $tone];
    }

    /** تغییر نسبت به قبل؛ $upIsGood برای هزینه و کسری false است. */
    public static function change(float $now, float $before, bool $upIsGood = true): array
    {
        $pct = Fa::change($now, $before);

        if ($pct === null) {
            return self::text('—', self::MUTED);
        }

        $tone = abs($pct) < 0.05 ? self::MUTED : (($pct > 0) === $upIsGood ? self::POS : self::NEG);

        return ['text' => ($pct > 0 ? '▲ ' : ($pct < 0 ? '▼ ' : '')).Fa::percent(abs($pct)), 'raw' => $pct, 'tone' => $tone];
    }

    /** مبلغ مثبت سبز و منفی قرمز. */
    public static function signedMoney(float $toman): array
    {
        return self::money($toman, $toman < 0 ? self::NEG : ($toman > 0 ? self::POS : null));
    }
}
