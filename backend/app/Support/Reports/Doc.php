<?php

namespace App\Support\Reports;

use App\Support\Jalali;
use App\Support\Money;

/**
 * سندِ یک گزارش: کارت‌های عدد، یادداشت‌ها و بخش‌های جدول/نمودار.
 *
 * هر گزارش یکی از این‌ها می‌سازد و همان یک سند در پنل، اپ مدیر، اکسل،
 * PDF و چاپ نشان داده می‌شود؛ پس عددی که در پنل هست و در اکسل نیست، یا
 * برعکس، ممکن نیست.
 */
final class Doc
{
    private array $kpis = [];

    private array $notes = [];

    private array $sections = [];

    private array $options = [];

    public function __construct(
        private readonly string $key,
        private readonly string $title,
        private readonly ReportPeriod $period,
        private readonly ?ReportPeriod $previous,
        private readonly string $subtitle = '',
    ) {}

    /**
     * یک کارت عدد. $now و $before خام‌اند تا درصد تغییر حساب شود؛
     * $upIsGood برای هزینه، کسری و ضایعات false است.
     */
    public function kpi(string $label, string $value, ?float $now = null, ?float $before = null, bool $upIsGood = true, ?string $note = null, ?string $tone = null): self
    {
        $change = ($this->previous && $now !== null && $before !== null)
            ? Cell::change($now, $before, $upIsGood) + ['before' => $before]
            : null;

        $this->kpis[] = compact('label', 'value', 'note', 'tone') + ['change' => $change];

        return $this;
    }

    /** @param 'info'|'warn'|'bad' $kind */
    public function note(string $text, string $kind = 'info'): self
    {
        $this->notes[] = ['kind' => $kind, 'text' => $text];

        return $this;
    }

    /**
     * یک بخش جدول. ستون‌ها رشته‌اند؛ هر ردیف آرایه‌ای از خانه‌های Cell یا
     * رشتهٔ ساده. نمودار اختیاری: ['type' => 'bars'|'line', 'labels' => [],
     * 'series' => [['name' => '', 'values' => []]], 'reference' => ?float].
     */
    public function section(string $title, array $columns, array $rows, ?array $foot = null, ?string $note = null, ?array $chart = null, ?string $key = null): self
    {
        $normalise = fn (array $row) => array_map(
            fn ($cell) => is_array($cell) ? $cell + ['raw' => null, 'tone' => null] : Cell::text((string) $cell),
            array_values($row),
        );

        $this->sections[] = [
            'key' => $key,
            'title' => $title,
            'note' => $note,
            'columns' => array_values($columns),
            'rows' => array_map($normalise, array_values($rows)),
            'foot' => $foot === null ? null : $normalise($foot),
            'chart' => $chart,
        ];

        return $this;
    }

    /** فقط نمودار، بدون جدول. */
    public function chart(string $title, array $chart, ?string $note = null): self
    {
        return $this->section($title, [], [], null, $note, $chart);
    }

    /** گزینه‌های صفحه (مثلاً فهرست همکاران برای انتخاب). */
    public function options(array $options): self
    {
        $this->options = $options + $this->options;

        return $this;
    }

    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'period' => $this->period->toArray(),
            'previous' => $this->previous?->toArray(),
            'currency' => Money::label(),
            'generated_at' => Fa::digits((string) Jalali::dateTime(now())),
            'kpis' => $this->kpis,
            'notes' => $this->notes,
            'sections' => $this->sections,
            'options' => $this->options,
        ];
    }
}
