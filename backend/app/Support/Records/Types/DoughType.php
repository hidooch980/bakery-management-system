<?php

namespace App\Support\Records\Types;

use App\Models\DoughEntry;
use App\Support\AppCalendar;
use App\Support\DoughFormula;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use App\Support\WhatDeletingCosts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** ثبت خمیر. تغییر تعداد کیسه، انبار را با `reconcileStock` خود مدل اصلاح می‌کند. */
class DoughType extends RecordType
{
    public static function key(): string
    {
        return 'dough';
    }

    public function label(): string
    {
        return 'خمیر';
    }

    public function group(): string
    {
        return 'تولید';
    }

    public function icon(): string
    {
        return 'dough';
    }

    public function model(): string
    {
        return DoughEntry::class;
    }

    public function query(): Builder
    {
        return DoughEntry::query()->with('user:id,name');
    }

    public function fields(Model $record): array
    {
        return [
            Field::bags('bag_count', 'تعداد کیسهٔ آرد')->min(0.1)->help('تغییرش آرد، نمک و خمیرمایهٔ انبار را هم اصلاح می‌کند.'),
            Field::select('yeast_type', 'خمیرمایه', DoughFormula::YEAST_LABELS)->nullable(),
            Field::note(),
        ];
    }

    public function deleteWarning(Model $record): ?string
    {
        return WhatDeletingCosts::warningFor($record) ?? 'آرد و مواد این خمیر به انبار برمی‌گردد و چانه‌های آن هم پاک می‌شوند.';
    }

    public function row(Model $record): array
    {
        return [
            'title' => rtrim(rtrim(number_format((float) $record->bag_count, 2, '.', ''), '0'), '.').' کیسه خمیر',
            'subtitle' => ($record->user?->name ?? '').' · '.AppCalendar::dateTime($record->created_at),
            'amount' => null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'خمیر #'.$record->id;
    }
}
