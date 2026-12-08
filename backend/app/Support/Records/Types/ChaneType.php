<?php

namespace App\Support\Records\Types;

use App\Models\ChaneEntry;
use App\Models\Sale;
use App\Support\AppCalendar;
use App\Support\Records\EditRefused;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use App\Support\WhatDeletingCosts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** ثبت چانه. اسپری آرد با `reconcileStock` خود مدل انبار را جابه‌جا می‌کند. */
class ChaneType extends RecordType
{
    public static function key(): string
    {
        return 'chane';
    }

    public function label(): string
    {
        return 'چانه';
    }

    public function group(): string
    {
        return 'تولید';
    }

    public function icon(): string
    {
        return 'chane';
    }

    public function model(): string
    {
        return ChaneEntry::class;
    }

    public function query(): Builder
    {
        return ChaneEntry::query()->with('user:id,name');
    }

    public function fields(Model $record): array
    {
        return [
            Field::int('chane_count', 'تعداد چانه', 'چانه')->min(1),
            Field::int('tray_count', 'تعداد سینی', 'سینی')->nullable(),
            Field::decimal('normal_weight_kg', 'وزن چانه معمولی', 'کیلو')->nullable(),
            Field::decimal('nanino_weight_kg', 'وزن چانه نانینو', 'کیلو')->nullable(),
            Field::decimal('spray_flour_kg', 'آرد پاششی', 'کیلو')->nullable()->help('تغییرش موجودی آرد انبار را هم اصلاح می‌کند.'),
        ];
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        if (isset($values['chane_count'])) {
            $sold = (int) Sale::query()->where('chane_entry_id', $record->id)->sum('bread_count');
            if ((int) $values['chane_count'] < $sold) {
                throw new EditRefused(sprintf('برای این دسته %s نان فروش ثبت شده؛ تعداد چانه کمتر از آن نمی‌شود.', number_format($sold)), 422, 'invalid');
            }
        }

        parent::apply($record, $values, $request);
    }

    public function deleteWarning(Model $record): ?string
    {
        return WhatDeletingCosts::warningFor($record) ?? 'آرد پاششی این دسته به انبار برمی‌گردد و دستهٔ خمیر دوباره «در انتظار» می‌شود.';
    }

    public function row(Model $record): array
    {
        return [
            'title' => number_format((int) $record->chane_count).' چانه'.($record->tray_count ? ' · '.$record->tray_count.' سینی' : ''),
            'subtitle' => ($record->user?->name ?? '').' · '.AppCalendar::dateTime($record->created_at),
            'amount' => null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'چانه #'.$record->id;
    }
}
