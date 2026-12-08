<?php

namespace App\Support\Records\Types;

use App\Models\ConsignmentFlour;
use App\Models\Customer;
use App\Models\FlourSale;
use App\Models\Income;
use App\Models\Sale;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;

class CustomerType extends RecordType
{
    public static function key(): string
    {
        return 'customer';
    }

    public function label(): string
    {
        return 'مشتری‌ها و همکاران';
    }

    public function group(): string
    {
        return 'اشخاص';
    }

    public function icon(): string
    {
        return 'people';
    }

    public function model(): string
    {
        return Customer::class;
    }

    public function dateColumn(): ?string
    {
        return null;
    }

    public function fields(Model $record): array
    {
        return [
            Field::text('name', 'نام'),
            Field::select('type', 'نوع', Customer::TYPES),
            Field::text('contact_name', 'نام رابط')->nullable(),
            Field::text('phone', 'تلفن')->nullable(),
            Field::text('address', 'نشانی')->nullable(),
            Field::money('credit_limit', 'سقف بدهی')->nullable(),
            Field::bool('is_active', 'فعال'),
            Field::note(),
        ];
    }

    public function deleteBlock(Model $record): ?string
    {
        $id = $record->getKey();
        $used = Sale::where('customer_id', $id)->exists()
            || FlourSale::where('customer_id', $id)->exists()
            || Income::where('customer_id', $id)->exists()
            || ConsignmentFlour::where('customer_id', $id)->exists();

        return $used ? 'این شخص سابقه دارد و حذفش دفترها را ناقص می‌کند. به‌جای حذف، «فعال» را خاموش کنید.' : null;
    }

    public function row(Model $record): array
    {
        return [
            'title' => (string) $record->name,
            'subtitle' => (Customer::TYPES[$record->type] ?? $record->type).($record->is_active ? '' : ' · غیرفعال'),
            'amount' => null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'مشتری '.$record->name;
    }
}
