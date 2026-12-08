<?php

namespace App\Support\Records\Types;

use App\Models\ConsignmentFlour;
use App\Models\Customer;
use App\Support\AppCalendar;
use App\Support\Records\Field;
use App\Support\Records\Options;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * آرد امانی. اصلاح کیسه یا جهت، انبار را با `reconcileStock` خود مدل
 * هم‌حساب می‌کند. اگر کلید پیام همکار روشن باشد، مثل امروز یک رویداد
 * «اصلاحیه» به تاریخ امروز ثبت می‌شود؛ چیزی از اینجا فرستاده نمی‌شود.
 */
class ConsignmentType extends RecordType
{
    public static function key(): string
    {
        return 'consignment';
    }

    public function label(): string
    {
        return 'آرد امانی';
    }

    public function group(): string
    {
        return 'انبار';
    }

    public function icon(): string
    {
        return 'swap';
    }

    public function model(): string
    {
        return ConsignmentFlour::class;
    }

    public function dateColumn(): ?string
    {
        return 'occurred_on';
    }

    public function query(): Builder
    {
        return ConsignmentFlour::query()->with('partner:id,name');
    }

    public function fields(Model $record): array
    {
        return [
            Field::select('customer_id', 'همکار', Options::customers([Customer::PARTNER_TYPE])),
            Field::select('direction', 'جهت', ConsignmentFlour::DIRECTIONS),
            Field::bags('bags', 'تعداد کیسه')->min(0.01)->help('موجودی آرد انبار هم اصلاح می‌شود.'),
            Field::date('occurred_on', 'تاریخ'),
            Field::note(),
        ];
    }

    public function editWarning(Model $record): ?string
    {
        return 'اگر پیام همکار روشن باشد، اصلاحیه به تاریخ امروز ثبت می‌شود (فرستادنش با زمان‌بندی معمول است).';
    }

    public function deleteBlock(Model $record): ?string
    {
        return method_exists($record, 'returns') && $record->returns()->exists()
            ? 'برای این ردیف بازگشت آرد ثبت شده؛ اول آن را حذف کنید.'
            : null;
    }

    public function row(Model $record): array
    {
        return [
            'title' => $record->direction_label.' · '.$record->partner_label,
            'subtitle' => AppCalendar::date($record->occurred_on).' · '.rtrim(rtrim(number_format((float) $record->bags, 2, '.', ''), '0'), '.').' کیسه'.($record->settled_on ? ' · تسویه‌شده' : ''),
            'amount' => null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'آرد امانی '.$record->partner_label;
    }
}
