<?php

namespace App\Support\Reports;

use App\Support\Jalali;
use Illuminate\Support\Carbon;

/**
 * بازه‌ای که هر گزارش روی آن خوانده می‌شود؛ یک‌جا تعریف شده تا پنل، اپ،
 * خروجی اکسل و PDF و پیام بله هر پنج یک معنا از «این دوره» داشته باشند.
 *
 * پنج نوع دارد: روز، هفته (شنبه تا جمعه)، ماه شمسی، دورهٔ سهمیه (۵ تا ۴
 * ماه بعد) و بازهٔ دلخواه. «دورهٔ قبل» همیشه همان نوع است و درست پیش از
 * این دوره؛ برای بازهٔ دلخواه، همان تعداد روز بلافاصله قبل.
 */
final class ReportPeriod
{
    public const DAY = 'day';

    public const WEEK = 'week';

    public const MONTH = 'month';

    public const QUOTA = 'quota';

    public const CUSTOM = 'custom';

    public const KINDS = [
        self::DAY => 'روز',
        self::WEEK => 'هفته',
        self::MONTH => 'ماه شمسی',
        self::QUOTA => 'دورهٔ سهمیه',
        self::CUSTOM => 'بازهٔ دلخواه',
    ];

    public function __construct(
        public readonly string $kind,
        public readonly Carbon $from,
        public readonly Carbon $to,
    ) {}

    /** دوره‌ای از این نوع که روزِ داده‌شده در آن است. */
    public static function of(string $kind, ?Carbon $anchor = null): self
    {
        $anchor = ($anchor ?? now())->copy();

        [$from, $to] = match ($kind) {
            self::DAY => [$anchor->copy()->startOfDay(), $anchor->copy()->endOfDay()],
            self::WEEK => self::weekOf($anchor),
            self::MONTH => Jalali::monthRangeFor($anchor),
            self::QUOTA => Jalali::quotaPeriodFor($anchor),
            default => throw new \InvalidArgumentException('نوع دوره ناشناخته است: '.$kind),
        };

        return new self($kind, $from, $to);
    }

    public static function custom(Carbon $from, Carbon $to): self
    {
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }

        return new self(self::CUSTOM, $from->copy()->startOfDay(), $to->copy()->endOfDay());
    }

    /**
     * از ورودی پنل، اپ یا آدرس خروجی: kind و anchor، یا from و to برای
     * بازهٔ دلخواه. تاریخ‌ها شمسی (۱۴۰۵/۰۸/۰۱) یا میلادی (2026-10-23)
     * پذیرفته می‌شوند. ورودی نامعتبر به دورهٔ سهمیهٔ جاری برمی‌گردد.
     */
    public static function fromInput(array $input): self
    {
        $kind = (string) ($input['kind'] ?? self::QUOTA);

        if ($kind === self::CUSTOM) {
            $from = self::parseDate($input['from'] ?? null);
            $to = self::parseDate($input['to'] ?? null);

            if ($from && $to) {
                return self::custom($from, $to);
            }

            $kind = self::QUOTA;
        }

        if (! array_key_exists($kind, self::KINDS)) {
            $kind = self::QUOTA;
        }

        return self::of($kind, self::parseDate($input['anchor'] ?? null) ?? now());
    }

    public static function parseDate(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        $text = Jalali::toLatinDigits(trim((string) $value));

        try {
            if (preg_match('/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})$/', $text, $m)) {
                return (int) $m[1] < 1700
                    ? Jalali::parse($m[1].'/'.$m[2].'/'.$m[3])
                    : Carbon::create((int) $m[1], (int) $m[2], (int) $m[3]);
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    public function previous(): self
    {
        if ($this->kind === self::CUSTOM) {
            $days = $this->days();

            return self::custom($this->from->copy()->subDays($days), $this->from->copy()->subDay());
        }

        return self::of($this->kind, $this->from->copy()->subDay());
    }

    public function next(): self
    {
        if ($this->kind === self::CUSTOM) {
            $days = $this->days();

            return self::custom($this->to->copy()->addDay(), $this->to->copy()->addDays($days));
        }

        return self::of($this->kind, $this->to->copy()->addDay());
    }

    /** تعداد روزهای دوره، با هر دو سر. */
    public function days(): int
    {
        return (int) $this->from->copy()->startOfDay()->diffInDays($this->to->copy()->startOfDay()) + 1;
    }

    /** روزهای گذشتهٔ دوره تا امروز؛ برای دورهٔ جاری کمتر از کل است. */
    public function elapsedDays(): int
    {
        if ($this->from->isFuture()) {
            return 0;
        }

        $end = $this->to->isFuture() ? now() : $this->to;

        return (int) $this->from->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;
    }

    public function isCurrent(): bool
    {
        return now()->between($this->from, $this->to);
    }

    /** دانه‌بندی مناسب برای نمودار روند همین دوره. */
    public function granularity(): string
    {
        $days = $this->days();

        return match (true) {
            $days <= 45 => 'day',
            $days <= 120 => 'week',
            default => 'month',
        };
    }

    public function label(): string
    {
        $range = Fa::digits(Jalali::date($this->from)).' تا '.Fa::digits(Jalali::date($this->to));

        return match ($this->kind) {
            self::DAY => Fa::digits((string) Jalali::longDate($this->from)),
            self::WEEK => 'هفتهٔ '.$range,
            self::MONTH => Fa::digits((string) Jalali::monthLabel($this->from)).' — '.$range,
            self::QUOTA => 'دورهٔ سهمیهٔ '.Fa::digits((string) Jalali::monthLabel($this->from)).' — '.$range,
            default => $range,
        };
    }

    /** برای آدرس‌ها و فرم‌ها؛ همان چیزی که fromInput دوباره می‌خواند. */
    public function query(): array
    {
        return $this->kind === self::CUSTOM
            ? ['kind' => self::CUSTOM, 'from' => $this->from->toDateString(), 'to' => $this->to->toDateString()]
            : ['kind' => $this->kind, 'anchor' => $this->from->toDateString()];
    }

    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'kind_label' => self::KINDS[$this->kind],
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
            'from_jalali' => Fa::digits((string) Jalali::date($this->from)),
            'to_jalali' => Fa::digits((string) Jalali::date($this->to)),
            'label' => $this->label(),
            'days' => $this->days(),
            'query' => $this->query(),
            // تا اپ برای «قبلی» و «بعدی» حساب تاریخ نکند.
            'previous_query' => $this->previous()->query(),
            'next_query' => $this->next()->query(),
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} شنبه تا جمعهٔ همان هفته */
    private static function weekOf(Carbon $day): array
    {
        $start = $day->copy()->startOfDay();

        while ($start->dayOfWeek !== Carbon::SATURDAY) {
            $start->subDay();
        }

        return [$start, $start->copy()->addDays(6)->endOfDay()];
    }
}
