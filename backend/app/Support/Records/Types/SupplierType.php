<?php

namespace App\Support\Records\Types;

use App\Models\Supplier;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;

class SupplierType extends RecordType
{
    public static function key(): string
    {
        return 'supplier';
    }

    public function label(): string
    {
        return 'تأمین‌کننده‌ها';
    }

    public function group(): string
    {
        return 'اشخاص';
    }

    public function icon(): string
    {
        return 'store';
    }

    public function model(): string
    {
        return Supplier::class;
    }

    public function dateColumn(): ?string
    {
        return null;
    }

    public function fields(Model $record): array
    {
        return [
            Field::text('name', 'نام'),
            Field::text('kind', 'نوع کالا')->nullable(),
            Field::text('phone', 'تلفن')->nullable(),
            Field::bool('is_active', 'فعال'),
            Field::note(),
        ];
    }

    public function deleteBlock(Model $record): ?string
    {
        return $record->purchases()->exists() || $record->payments()->exists()
            ? 'این تأمین‌کننده خرید یا پرداخت ثبت‌شده دارد. به‌جای حذف، «فعال» را خاموش کنید.'
            : null;
    }

    public function row(Model $record): array
    {
        return [
            'title' => (string) $record->name,
            'subtitle' => trim(($record->kind ?? '').($record->is_active ? '' : ' · غیرفعال'), ' ·'),
            'amount' => null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'تأمین‌کننده '.$record->name;
    }
}
