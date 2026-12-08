<?php

namespace App\Support\Records\Types;

use App\Http\Controllers\Api\UserManagementController;
use App\Models\User;
use App\Support\Jalali;
use App\Support\Money;
use App\Support\Records\EditRefused;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * اطلاعات کارکنان. نقش و رمز همچنان در صفحهٔ کاربران عوض می‌شود؛ حذف
 * کاربر از اپ نیست، غیرفعال کردن جای آن است.
 */
class UserType extends RecordType
{
    public static function key(): string
    {
        return 'user';
    }

    public function label(): string
    {
        return 'کارکنان';
    }

    public function group(): string
    {
        return 'کارکنان';
    }

    public function icon(): string
    {
        return 'person';
    }

    public function model(): string
    {
        return User::class;
    }

    public function dateColumn(): ?string
    {
        return null;
    }

    public function canDelete(): bool
    {
        return false;
    }

    public function query(): Builder
    {
        return User::ofCurrentBakery()->with('roles:id,name');
    }

    public function fields(Model $record): array
    {
        return [
            Field::text('name', 'نام'),
            Field::text('phone', 'موبایل')->nullable(),
            Field::money('monthly_salary', 'حقوق ماهانه')->nullable(),
            Field::bool('is_active', 'فعال')->help('غیرفعال‌شده دیگر وارد اپ نمی‌شود.'),
        ];
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        if (($values['is_active'] ?? true) === false && $request->user()?->is($record)) {
            throw new EditRefused('حساب خودتان را نمی‌توانید غیرفعال کنید.', 422, 'invalid');
        }

        if (isset($values['phone'])) {
            $phone = preg_replace('/\D+/', '', Jalali::toLatinDigits((string) $values['phone']));
            if (User::query()->where('phone', $phone)->whereKeyNot($record->getKey())->exists()) {
                throw new EditRefused('این شماره برای کاربر دیگری ثبت است.', 422, 'invalid');
            }
            $values['phone'] = $phone;
        }

        parent::apply($record, $values, $request);

        if (($values['is_active'] ?? true) === false) {
            $record->tokens()->delete();
        }
    }

    public function row(Model $record): array
    {
        $phone = (string) $record->phone;

        return [
            'title' => (string) $record->name,
            'subtitle' => $record->getRoleNames()->map(fn ($r) => UserManagementController::ROLE_LABELS[$r] ?? $r)->implode('، ')
                .($phone ? ' · ••••'.substr($phone, -4) : '').($record->is_active ? '' : ' · غیرفعال'),
            'amount' => $record->monthly_salary ? Money::format($record->monthly_salary) : null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'کاربر '.$record->name;
    }
}
