<?php

namespace App\Support\Records\Types;

use App\Models\BankAccount;
use App\Support\Money;
use App\Support\Records\EditRefused;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** مشخصات حساب. شماره حساب و کارت فقط در پنل عوض می‌شود. */
class BankAccountType extends RecordType
{
    public static function key(): string
    {
        return 'bank-account';
    }

    public function label(): string
    {
        return 'حساب‌ها';
    }

    public function group(): string
    {
        return 'مالی';
    }

    public function icon(): string
    {
        return 'bank';
    }

    public function model(): string
    {
        return BankAccount::class;
    }

    public function dateColumn(): ?string
    {
        return null;
    }

    public function fields(Model $record): array
    {
        return [
            Field::text('title', 'عنوان'),
            Field::text('bank_name', 'بانک')->nullable(),
            Field::bool('is_default', 'حساب پیش‌فرض'),
            Field::bool('is_active', 'فعال'),
            Field::note(),
        ];
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        if (($values['is_active'] ?? true) === false && ($record->is_default || ($values['is_default'] ?? false))) {
            throw new EditRefused('حساب پیش‌فرض را نمی‌شود غیرفعال کرد؛ اول حساب دیگری را پیش‌فرض کنید.', 422, 'invalid');
        }

        if (($values['is_default'] ?? false) === true) {
            BankAccount::query()->whereKeyNot($record->getKey())->where('is_default', true)->get()
                ->each(fn (BankAccount $a) => $a->update(['is_default' => false]));
        }

        parent::apply($record, $values, $request);
    }

    public function deleteBlock(Model $record): ?string
    {
        return $record->transactions()->exists() || (float) $record->opening_balance != 0.0
            ? 'این حساب گردش دارد. به‌جای حذف، «فعال» را خاموش کنید.'
            : null;
    }

    public function row(Model $record): array
    {
        return [
            'title' => (string) $record->title,
            'subtitle' => trim(($record->bank_name ?? '').($record->is_default ? ' · پیش‌فرض' : '').($record->is_active ? '' : ' · غیرفعال'), ' ·'),
            'amount' => Money::format($record->balance ?? 0),
        ];
    }

    public function subject(Model $record): string
    {
        return 'حساب '.$record->title;
    }
}
