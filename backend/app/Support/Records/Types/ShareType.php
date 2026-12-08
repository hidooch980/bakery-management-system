<?php

namespace App\Support\Records\Types;

use App\Models\BakeryShare;
use App\Support\Records\EditRefused;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** سهم شرکا (دانگ). جمع دانگ‌های فعال از شش بیشتر نمی‌شود. */
class ShareType extends RecordType
{
    public static function key(): string
    {
        return 'share';
    }

    public function label(): string
    {
        return 'سهم شرکا';
    }

    public function group(): string
    {
        return 'مالی';
    }

    public function icon(): string
    {
        return 'pie';
    }

    public function model(): string
    {
        return BakeryShare::class;
    }

    public function dateColumn(): ?string
    {
        return null;
    }

    public function canDelete(): bool
    {
        return false;
    }

    public function fields(Model $record): array
    {
        return [
            Field::text('name', 'نام'),
            Field::decimal('dang', 'سهم', 'دانگ')->max(BakeryShare::FULL_DANG),
            Field::bool('is_active', 'فعال'),
            Field::note(),
        ];
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        $dang = (float) ($values['dang'] ?? $record->dang);
        $active = (bool) ($values['is_active'] ?? $record->is_active);
        $others = (float) BakeryShare::query()->where('is_active', true)->whereKeyNot($record->getKey())->sum('dang');

        if ($active && $others + $dang > BakeryShare::FULL_DANG + 0.0001) {
            throw new EditRefused('جمع سهم شرکای فعال از ۶ دانگ بیشتر می‌شود.', 422, 'invalid');
        }

        parent::apply($record, $values, $request);
    }

    public function row(Model $record): array
    {
        return [
            'title' => (string) $record->name,
            'subtitle' => rtrim(rtrim(number_format((float) $record->dang, 3, '.', ''), '0'), '.').' دانگ'.($record->is_active ? '' : ' · غیرفعال'),
            'amount' => null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'سهم '.$record->name;
    }
}
