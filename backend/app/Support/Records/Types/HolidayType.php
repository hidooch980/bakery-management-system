<?php

namespace App\Support\Records\Types;

use App\Models\Holiday;
use App\Support\AppCalendar;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;

class HolidayType extends RecordType
{
    public static function key(): string
    {
        return 'holiday';
    }

    public function label(): string
    {
        return 'تعطیلات';
    }

    public function group(): string
    {
        return 'کارکنان';
    }

    public function icon(): string
    {
        return 'calendar';
    }

    public function model(): string
    {
        return Holiday::class;
    }

    public function dateColumn(): ?string
    {
        return 'date';
    }

    public function fields(Model $record): array
    {
        return [
            Field::date('date', 'تاریخ'),
            Field::text('title', 'عنوان'),
            Field::select('type', 'نوع', Holiday::TYPES),
            Field::note(),
        ];
    }

    public function editWarning(Model $record): ?string
    {
        return 'تعطیلی روی تأخیر و جریمهٔ همان روز اثر دارد؛ جریمه‌های ثبت‌شده خودکار عوض نمی‌شوند.';
    }

    public function row(Model $record): array
    {
        return [
            'title' => (string) $record->title,
            'subtitle' => AppCalendar::date($record->date).' · '.(Holiday::TYPES[$record->type] ?? $record->type),
            'amount' => null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'تعطیلی '.$record->title;
    }
}
