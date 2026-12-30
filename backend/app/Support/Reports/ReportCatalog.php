<?php

namespace App\Support\Reports;

use Illuminate\Contracts\Auth\Authenticatable;

/** فهرست همهٔ گزارش‌ها، به ترتیب منوی «گزارش‌ها». */
final class ReportCatalog
{
    /** @var array<string, class-string<Report>> */
    public const ALL = [
        'summary' => SummaryReport::class,
        'income' => IncomeReport::class,
        'expenses' => ExpenseReport::class,
        'yield' => YieldReport::class,
        'card-system' => CardSystemReport::class,
        'staff' => StaffReport::class,
        'warehouse' => WarehouseReport::class,
        'flour-diesel' => FlourDieselReport::class,
        'sellers' => SellerReport::class,
        'partners' => PartnerReport::class,
        'cashflow' => CashFlowReport::class,
    ];

    /** @return class-string<Report>|null */
    public static function find(string $key): ?string
    {
        return self::ALL[$key] ?? null;
    }

    public static function allows(?Authenticatable $user, string $key): bool
    {
        $class = self::find($key);

        return $class !== null && $user !== null
            && ($user->hasRole('admin') || $user->can($class::permission()));
    }

    /** برای منوی اپ: کلید، عنوان و زیرعنوانِ گزارش‌هایی که کاربر می‌بیند. */
    public static function menuFor(?Authenticatable $user): array
    {
        return collect(self::ALL)
            ->filter(fn ($class, $key) => self::allows($user, $key))
            ->map(fn ($class, $key) => [
                'key' => $key,
                'title' => $class::title(),
                'subtitle' => $class::subtitle(),
                'ignores_period' => $class::ignoresPeriod(),
            ])->values()->all();
    }

    public static function build(string $key, ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $class = self::find($key) ?? throw new \InvalidArgumentException('گزارش ناشناخته: '.$key);

        return $class::build($period, $compare, $options);
    }
}
