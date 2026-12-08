<?php

namespace App\Support\Records\Types;

use App\Models\Attendance;
use App\Support\AppCalendar;
use App\Support\Records\EditRefused;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AttendanceType extends RecordType
{
    public static function key(): string
    {
        return 'attendance';
    }

    public function label(): string
    {
        return 'حضور و غیاب';
    }

    public function group(): string
    {
        return 'کارکنان';
    }

    public function icon(): string
    {
        return 'attendance';
    }

    public function model(): string
    {
        return Attendance::class;
    }

    public function query(): Builder
    {
        return Attendance::query()->with('user:id,name');
    }

    public function dateColumn(): ?string
    {
        return 'date';
    }

    public function fields(Model $record): array
    {
        return [
            Field::time('checked_in_at', 'ساعت ورود', 'date'),
            Field::time('checked_out_at', 'ساعت خروج', 'date')->nullable()->help('خالی یعنی هنوز خارج نشده.'),
        ];
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        $in = $values['checked_in_at'] ?? $record->checked_in_at;
        $out = array_key_exists('checked_out_at', $values) ? $values['checked_out_at'] : $record->checked_out_at;

        if ($in && $out && $out->lte($in)) {
            throw new EditRefused('ساعت خروج باید بعد از ساعت ورود باشد.', 422, 'invalid');
        }

        parent::apply($record, $values, $request);
    }

    public function editWarning(Model $record): ?string
    {
        return 'ساعت‌ها در حساب کارکرد و تأخیر این شخص اثر دارند.';
    }

    public function row(Model $record): array
    {
        $in = $record->checked_in_at?->timezone(config('app.timezone'))->format('H:i');
        $out = $record->checked_out_at?->timezone(config('app.timezone'))->format('H:i');

        return [
            'title' => (string) ($record->user?->name ?? ''),
            'subtitle' => AppCalendar::date($record->date).' · ورود '.($in ?? '—').' · خروج '.($out ?? '—'),
            'amount' => null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'حضور '.($record->user?->name ?? '').' '.AppCalendar::date($record->date);
    }
}
