<?php

namespace App\Filament\Pages\Reports;

use App\Models\Customer;
use App\Models\User;
use App\Support\Jalali;
use App\Support\Reports\ReportCatalog;
use App\Support\Reports\ReportPeriod;
use Filament\Pages\Page;

/**
 * پایهٔ همهٔ صفحه‌های گزارشِ تازه: یک انتخاب دورهٔ مشترک (روز، هفته،
 * ماه شمسی، دورهٔ سهمیه، بازهٔ دلخواه)، قبلی و بعدی، مقایسه با دورهٔ قبل،
 * و خروجی اکسل، PDF و چاپ. هر زیرکلاس فقط کلید گزارشش را می‌گوید.
 */
abstract class ReportPage extends Page
{
    protected static ?string $navigationGroup = 'گزارش‌ها';

    protected static string $view = 'filament.pages.report-page';

    /** کلید گزارش در ReportCatalog. */
    protected static string $reportKey;

    public string $kind = ReportPeriod::QUOTA;

    public ?string $anchor = null;

    public ?string $from = null;

    public ?string $to = null;

    public bool $compare = true;

    public ?int $partner = null;

    public ?int $person = null;

    public int $weeks = 4;

    protected $queryString = ['kind', 'anchor', 'from', 'to', 'compare', 'partner', 'person', 'weeks'];

    public static function getNavigationLabel(): string
    {
        return ReportCatalog::find(static::$reportKey)::title();
    }

    public function getTitle(): string
    {
        return ReportCatalog::find(static::$reportKey)::title();
    }

    public function getSubheading(): ?string
    {
        return ReportCatalog::find(static::$reportKey)::subtitle();
    }

    public static function canAccess(): bool
    {
        return ReportCatalog::allows(auth()->user(), static::$reportKey);
    }

    public function mount(): void
    {
        if ($this->kind !== ReportPeriod::CUSTOM && $this->anchor === null) {
            $this->anchor = today()->toDateString();
        }
    }

    public function period(): ReportPeriod
    {
        return ReportPeriod::fromInput([
            'kind' => $this->kind, 'anchor' => $this->anchor, 'from' => $this->from, 'to' => $this->to,
        ]);
    }

    public function setKind(string $kind): void
    {
        if (! array_key_exists($kind, ReportPeriod::KINDS)) {
            return;
        }
        $current = $this->period();
        $this->kind = $kind;
        if ($kind === ReportPeriod::CUSTOM) {
            $this->from = Jalali::toLatinDigits((string) Jalali::date($current->from));
            $this->to = Jalali::toLatinDigits((string) Jalali::date($current->to));
        } else {
            $this->anchor = ($current->isCurrent() ? today() : $current->from)->toDateString();
        }
    }

    public function shift(int $direction): void
    {
        $p = $direction < 0 ? $this->period()->previous() : $this->period()->next();
        $this->applyPeriod($p);
    }

    public function thisPeriod(): void
    {
        $this->applyPeriod(ReportPeriod::of($this->kind === ReportPeriod::CUSTOM ? ReportPeriod::QUOTA : $this->kind));
    }

    private function applyPeriod(ReportPeriod $p): void
    {
        $this->kind = $p->kind;
        if ($p->kind === ReportPeriod::CUSTOM) {
            $this->from = Jalali::toLatinDigits((string) Jalali::date($p->from));
            $this->to = Jalali::toLatinDigits((string) Jalali::date($p->to));
        } else {
            $this->anchor = $p->from->toDateString();
        }
    }

    public function options(): array
    {
        return array_filter([
            'partner' => $this->partner, 'person' => $this->person, 'weeks' => $this->weeks,
        ], fn ($v) => $v !== null);
    }

    public function exportUrl(string $format): string
    {
        return route('filament.admin.reports.export', ['key' => static::$reportKey, 'format' => $format]
            + $this->period()->query() + ['compare' => (int) $this->compare] + $this->options());
    }

    protected function getViewData(): array
    {
        $class = ReportCatalog::find(static::$reportKey);

        return [
            'doc' => ReportCatalog::build(static::$reportKey, $this->period(), $this->compare, $this->options()),
            'kinds' => ReportPeriod::KINDS,
            'ignoresPeriod' => $class::ignoresPeriod(),
            'reportKey' => static::$reportKey,
            'people' => static::$reportKey === 'staff'
                ? User::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all() : [],
            'partners' => static::$reportKey === 'partners'
                ? Customer::query()->partners()->orderBy('name')->pluck('name', 'id')->all() : [],
        ];
    }
}
