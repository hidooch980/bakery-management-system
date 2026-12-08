<?php

namespace App\Support\Records;

use App\Models\ConsignmentFlourReturn;
use App\Models\PurchaseItem;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** فهرست بخش‌هایی که مدیر از اپ ویرایش می‌کند، به ترتیب نمایش در هاب. */
final class Registry
{
    /** @var array<int, class-string<RecordType>> */
    public const TYPES = [
        // مالی
        Types\ExpenseType::class,
        Types\IncomeType::class,
        Types\BankTransactionType::class,
        Types\BankAccountType::class,
        Types\LoanPaymentType::class,
        Types\ShareType::class,
        // فروش
        Types\SaleType::class,
        Types\FlourSaleType::class,
        Types\SellerSettlementType::class,
        // تولید
        Types\DoughType::class,
        Types\ChaneType::class,
        // انبار
        Types\PurchaseType::class,
        Types\SupplierPaymentType::class,
        Types\StockMovementType::class,
        Types\ConsignmentType::class,
        Types\FlourAllocationType::class,
        Types\DieselDeliveryType::class,
        // کارکنان
        Types\SalaryType::class,
        Types\StaffAdvanceType::class,
        Types\StaffAdjustmentType::class,
        Types\AttendanceType::class,
        Types\WorkStartType::class,
        Types\UserType::class,
        Types\HolidayType::class,
        // اشخاص
        Types\CustomerType::class,
        Types\SupplierType::class,
    ];

    public const GROUPS = ['مالی', 'فروش', 'تولید', 'انبار', 'کارکنان', 'اشخاص'];

    /** @var array<string, RecordType> */
    private static array $made = [];

    /** @return array<string, RecordType> */
    public static function all(): array
    {
        $out = [];
        foreach (self::TYPES as $class) {
            $out[$class::key()] = self::$made[$class] ??= new $class;
        }

        return $out;
    }

    public static function get(string $key): RecordType
    {
        return self::all()[$key] ?? throw (new ModelNotFoundException)->setModel(RecordType::class, [$key]);
    }

    public static function forModel(?string $model): ?RecordType
    {
        foreach (self::all() as $type) {
            if ($type->model() === $model) {
                return $type;
            }
        }

        return null;
    }

    public static function keyForModel(?string $model): ?string
    {
        return self::forModel($model)?->key();
    }

    public static function labelForModel(?string $model): string
    {
        return self::forModel($model)?->label() ?? match ($model) {
            PurchaseItem::class => 'قلم خرید',
            ConsignmentFlourReturn::class => 'بازگشت آرد امانی',
            default => $model ? class_basename($model) : '—',
        };
    }
}
