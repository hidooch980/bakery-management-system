<?php

namespace App\Support\Records;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Income;
use App\Models\InventoryItem;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Support\AppCalendar;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * ردِ تغییر به زبانی که مدیر می‌خواند: برچسب فارسی، مبلغ به واحد نمایش،
 * تاریخ شمسی، نام به‌جای شماره، و شمارهٔ تلفن پوشیده.
 */
final class AuditPresenter
{
    public const MONEY = [
        'amount', 'paid_amount', 'base_amount', 'bonus', 'deduction', 'advance_deduction', 'bread_deduction',
        'net_amount', 'consumed_amount', 'shortfall_amount', 'unit_price', 'amount_difference', 'opening_balance',
        'credit_limit', 'monthly_salary', 'penalty_amount', 'counted_amount', 'expected_amount', 'difference',
        'paid_cash', 'paid_card', 'principal', 'installment_amount',
    ];

    public const LABELS = [
        'amount' => 'مبلغ', 'title' => 'عنوان', 'category' => 'دسته', 'note' => 'یادداشت', 'spent_on' => 'تاریخ',
        'received_on' => 'تاریخ', 'paid_on' => 'تاریخ پرداخت', 'sold_on' => 'تاریخ', 'purchased_on' => 'تاریخ',
        'occurred_on' => 'تاریخ', 'received_on' => 'تاریخ', 'date' => 'تاریخ', 'bank_account_id' => 'حساب',
        'customer_id' => 'مشتری', 'supplier_id' => 'تأمین‌کننده', 'user_id' => 'کاربر', 'consumed_by_user_id' => 'مصرف‌کننده',
        'payment_type' => 'نوع پرداخت', 'bread_count' => 'تعداد نان', 'chane_count' => 'تعداد چانه', 'tray_count' => 'تعداد سینی',
        'normal_weight_kg' => 'وزن چانه معمولی', 'nanino_weight_kg' => 'وزن چانه نانینو', 'spray_flour_kg' => 'آرد پاششی',
        'bag_count' => 'تعداد کیسه', 'yeast_type' => 'خمیرمایه', 'checked_in_at' => 'ساعت ورود', 'checked_out_at' => 'ساعت خروج',
        'started_at' => 'ساعت شروع', 'is_late' => 'تأخیر', 'late_minutes' => 'دقیقهٔ تأخیر', 'quantity' => 'مقدار',
        'unit_price' => 'قیمت واحد', 'weight_kg' => 'وزن', 'settled_on' => 'تاریخ تسویه', 'bags' => 'کیسه',
        'direction' => 'جهت', 'total_bags' => 'سهمیه (کیسه)', 'carryover_bags' => 'انتقالی (کیسه)', 'carryover_note' => 'توضیح انتقالی',
        'litres' => 'لیتر', 'docket_number' => 'شماره حواله', 'invoice_no' => 'شماره فاکتور', 'paid_amount' => 'پرداخت‌شده',
        'base_amount' => 'حقوق پایه', 'bonus' => 'پاداش', 'deduction' => 'کسورات', 'net_amount' => 'خالص',
        'advance_deduction' => 'کسر مساعده', 'bread_deduction' => 'کسر نان', 'recover_advances' => 'کسر مساعده',
        'recover_bread' => 'کسر نان', 'reason' => 'شرح', 'days' => 'روز', 'kind' => 'نوع', 'basis' => 'مبنا',
        'name' => 'نام', 'phone' => 'تلفن', 'is_active' => 'فعال', 'type' => 'نوع', 'contact_name' => 'رابط',
        'address' => 'نشانی', 'credit_limit' => 'سقف نسیه', 'kind' => 'نوع', 'is_default' => 'پیش‌فرض',
        'bank_name' => 'بانک', 'dang' => 'دانگ', 'monthly_salary' => 'حقوق ماهانه', 'repeats_monthly' => 'تکرار ماهانه',
        'cash_settled_on' => 'تسویهٔ نقدی', 'shortfall_settled_on' => 'تسویهٔ کسری', 'shortfall_count' => 'کسری نان',
        'status' => 'وضعیت', 'reversed_at' => 'ابطال', 'reversal_reason' => 'دلیل ابطال', 'period_label' => 'دوره',
        'waived_at' => 'بخشودگی', 'salary_payment_id' => 'فیش', 'email' => 'ایمیل',
    ];

    private const SKIP = ['id', 'bakery_id', 'created_at', 'updated_at', 'deleted_at', 'tray_counts', 'source_type',
        'source_id', 'reverses_movement_id', 'sale_ids', 'credit_ids', 'deadline', 'late_sequence'];

    /** @var array<string, array<int, string>> */
    private static array $names = [];

    /** @return array<string, mixed> */
    public static function entry(AuditLog $log): array
    {
        return [
            'id' => $log->id,
            'event' => $log->event,
            'event_label' => AuditLog::EVENT_LABELS[$log->event] ?? $log->event,
            'section' => Registry::labelForModel($log->auditable_type),
            'type' => Registry::keyForModel($log->auditable_type),
            'record_id' => $log->auditable_id,
            'subject' => $log->subject,
            'user_name' => $log->user_name,
            'at' => AppCalendar::dateTime($log->created_at),
            'reason' => $log->reason ?? null,
            'rows' => self::rows($log),
        ];
    }

    /** @return array<int, array{key: string, label: string, before: ?string, after: ?string}> */
    public static function rows(AuditLog $log): array
    {
        $before = $log->before ?? [];
        $after = $log->after ?? [];
        $keys = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
        $rows = [];

        foreach ($keys as $key) {
            if (in_array($key, self::SKIP, true)) {
                continue;
            }

            $rows[] = [
                'key' => $key,
                'label' => self::LABELS[$key] ?? $key,
                'before' => array_key_exists($key, $before) ? self::value($log->auditable_type, $key, $before[$key]) : null,
                'after' => array_key_exists($key, $after) ? self::value($log->auditable_type, $key, $after[$key]) : null,
            ];
        }

        return $rows;
    }

    public static function value(string $model, string $key, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (in_array($key, self::MONEY, true) && is_numeric($value)) {
            return Money::format($value);
        }

        if ($key === 'phone' || $key === 'partner_phone') {
            return self::maskPhone((string) $value);
        }

        if (in_array($key, ['is_active', 'is_default', 'recover_advances', 'recover_bread', 'is_late', 'repeats_monthly', 'is_cash_box'], true)) {
            return $value ? 'بله' : 'خیر';
        }

        if (str_ends_with($key, '_at') && is_string($value)) {
            return AppCalendar::dateTime(Carbon::parse($value));
        }

        if ((str_ends_with($key, '_on') || $key === 'date' || $key === 'period_start' || $key === 'month_start') && is_string($value)) {
            return AppCalendar::date(Carbon::parse($value));
        }

        return match ($key) {
            'bank_account_id' => self::name(BankAccount::class, 'title', $value),
            'customer_id' => self::name(Customer::class, 'name', $value),
            'supplier_id' => self::name(Supplier::class, 'name', $value),
            'user_id', 'consumed_by_user_id', 'recorded_by', 'reversed_by', 'waived_by' => self::name(User::class, 'name', $value),
            'inventory_item_id' => self::name(InventoryItem::class, 'name', $value),
            'payment_type' => Sale::PAYMENT_LABELS[$value] ?? (string) $value,
            'category' => ($model === Expense::class ? Expense::categoryLabels() : ($model === Income::class ? Income::CATEGORIES : []))[$value] ?? (string) $value,
            'direction' => ['in' => 'ورود', 'out' => 'خروج', 'borrowed' => 'دریافتی از همکار', 'lent' => 'تحویلی به همکار'][$value] ?? (string) $value,
            default => is_scalar($value) ? self::number((string) $value) : json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }

    private static function number(string $value): string
    {
        return is_numeric($value) && str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    private static function name(string $class, string $column, mixed $id): string
    {
        $id = (int) $id;

        if (! isset(self::$names[$class][$id])) {
            self::$names[$class][$id] = (string) ($class::query()->withoutGlobalScopes()->whereKey($id)->value($column) ?? '#'.$id);
        }

        return self::$names[$class][$id];
    }

    public static function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return strlen($digits) > 4 ? str_repeat('•', max(0, strlen($digits) - 4)).substr($digits, -4) : $phone;
    }

    public static function forget(): void
    {
        self::$names = [];
    }
}
