<?php

namespace App\Support\Reports;

/**
 * نمودار سند گزارش به SVG، بی‌جاوااسکریپت؛ همان یک تصویر در پنل، چاپ و PDF.
 *
 * راست‌به‌چپ: اولین برچسب سمت راست است، همان‌طور که جدول خوانده می‌شود.
 */
final class ChartSvg
{
    public const COLORS = ['#d97706', '#2563eb', '#16a34a', '#9333ea', '#dc2626', '#0891b2'];

    public static function render(?array $chart, int $width = 720, int $height = 220): string
    {
        if (! $chart || empty($chart['labels']) || empty($chart['series'])) {
            return '';
        }

        $labels = array_values($chart['labels']);
        $series = array_values($chart['series']);
        $n = count($labels);
        $stacked = (bool) ($chart['stacked'] ?? false);
        $isLine = ($chart['type'] ?? 'bars') === 'line';
        $ref = isset($chart['reference']) ? (float) $chart['reference'] : null;

        $all = [];
        foreach ($series as $s) {
            foreach ($s['values'] as $v) {
                $all[] = (float) $v;
            }
        }
        if ($stacked) {
            $all = array_map(fn ($i) => array_sum(array_map(fn ($s) => (float) ($s['values'][$i] ?? 0), $series)), range(0, $n - 1));
        }
        if ($ref !== null) {
            $all[] = $ref;
        }
        $max = max(1e-9, max($all ?: [0]));
        $min = min(0, min($all ?: [0]));
        $span = $max - $min ?: 1;

        $padTop = 18;
        $padBottom = 34;
        $padSide = 12;
        $plotH = $height - $padTop - $padBottom;
        $plotW = $width - 2 * $padSide;
        $slot = $plotW / max(1, $n);
        $y = fn (float $v) => $padTop + $plotH - ($v - $min) / $span * $plotH;
        // راست به چپ: ستون i از سمت راست.
        $xCenter = fn (int $i) => $width - $padSide - ($i + 0.5) * $slot;

        $out = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$width.'" height="'.$height.'" viewBox="0 0 '.$width.' '.$height.'" font-family="Vazirmatn, sans-serif" font-size="10">';
        $out .= '<line x1="'.$padSide.'" x2="'.($width - $padSide).'" y1="'.$y(0).'" y2="'.$y(0).'" stroke="#d1d5db"/>';

        $every = max(1, (int) ceil($n / 14));
        foreach ($labels as $i => $label) {
            if ($i % $every === 0) {
                $out .= '<text x="'.round($xCenter($i), 1).'" y="'.($height - 12).'" text-anchor="middle" fill="#6b7280">'.e(self::shortLabel((string) $label)).'</text>';
            }
        }

        if ($isLine) {
            foreach ($series as $k => $s) {
                $color = self::COLORS[$k % count(self::COLORS)];
                $pts = [];
                foreach (array_values($s['values']) as $i => $v) {
                    $pts[] = round($xCenter($i), 1).','.round($y((float) $v), 1);
                }
                $out .= '<polyline fill="none" stroke="'.$color.'" stroke-width="2.5" points="'.implode(' ', $pts).'"/>';
                foreach (array_values($s['values']) as $i => $v) {
                    $out .= '<circle cx="'.round($xCenter($i), 1).'" cy="'.round($y((float) $v), 1).'" r="3" fill="'.$color.'"/>';
                    if ($n <= 16) {
                        $out .= '<text x="'.round($xCenter($i), 1).'" y="'.round($y((float) $v) - 7, 1).'" text-anchor="middle" fill="#374151">'.e(self::short((float) $v)).'</text>';
                    }
                }
            }
        } else {
            $groups = $stacked ? 1 : count($series);
            $barW = max(2, $slot * 0.7 / $groups);
            foreach (range(0, $n - 1) as $i) {
                $base = 0.0;
                foreach ($series as $k => $s) {
                    $v = (float) ($s['values'][$i] ?? 0);
                    $color = self::COLORS[$k % count(self::COLORS)];
                    $x = $stacked
                        ? $xCenter($i) - $barW / 2
                        : $xCenter($i) + $slot * 0.35 - ($k + 1) * $barW;
                    $top = $y($stacked ? $base + $v : $v);
                    $bottom = $y($stacked ? $base : 0);
                    $out .= '<rect x="'.round($x, 1).'" y="'.round(min($top, $bottom), 1).'" width="'.round($barW - 1, 1).'" height="'.round(abs($bottom - $top), 1).'" fill="'.$color.'" rx="2"/>';
                    $base += $v;
                }
            }
        }

        if ($ref !== null) {
            $out .= '<line x1="'.$padSide.'" x2="'.($width - $padSide).'" y1="'.round($y($ref), 1).'" y2="'.round($y($ref), 1).'" stroke="#dc2626" stroke-dasharray="5 4"/>';
            $out .= '<text x="'.($padSide + 2).'" y="'.round($y($ref) - 4, 1).'" fill="#dc2626">'.e(($chart['reference_label'] ?? '').' '.self::short($ref)).'</text>';
        }

        return $out.'</svg>';
    }

    /** راهنمای رنگ‌ها. */
    public static function legend(?array $chart): array
    {
        return collect($chart['series'] ?? [])->values()
            ->map(fn ($s, $k) => ['name' => $s['name'], 'color' => self::COLORS[$k % count(self::COLORS)]])->all();
    }

    /** ۱٫۲ میلیارد، ۳۴۵ میلیون، ۱۲٫۵ — کوتاه برای روی نمودار. */
    public static function short(float $v): string
    {
        $a = abs($v);

        return match (true) {
            $a >= 1e9 => Fa::number($v / 1e9, 1).' میلیارد',
            $a >= 1e6 => Fa::number($v / 1e6, 0).' م',
            $a >= 1e4 => Fa::number($v / 1e3, 0).' هزار',
            default => Fa::number($v, 1),
        };
    }

    private static function shortLabel(string $label): string
    {
        // «۱۴۰۵/۰۸/۰۵ تا ۱۴۰۵/۰۸/۱۱» ← «۰۸/۰۵»
        if (preg_match('/^[۰-۹]{4}\/([۰-۹]{2}\/[۰-۹]{2})/u', $label, $m)) {
            return $m[1];
        }

        return mb_substr($label, 0, 12);
    }
}
