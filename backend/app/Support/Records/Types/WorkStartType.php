<?php

namespace App\Support\Records\Types;

use App\Models\WorkStart;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** شروع کار. ساعت تازه، تأخیر و جریمهٔ خودکار را از نو می‌سنجد. */
class WorkStartType extends RecordType
{
    public static function key(): string
    {
        return 'work-start';
    }

    public function label(): string
    {
        return 'شروع کار';
    }

    public function group(): string
    {
        return 'کارکنان';
    }

    public function icon(): string
    {
        return 'clock';
    }

    public function model(): string
    {
        return WorkStart::class;
    }

    public function query(): \Illuminate\Database\Eloquent\Builder
    {
        return WorkStart::query()->with('user:id,name');
    }

    public function dateColumn(): ?string
    {
        return 'date';
    }

    public function fields(Model $record): array
    {
        return [
            Field::time('started_at', 'ساعت شروع', 'date')
                ->writes(fn (WorkStart $w, $at) => $w->retime($at))
                ->help('تأخیر و جریمهٔ خودکار دوباره حساب می‌شود.'),
            Field::note(),
        ];
    }

    public function row(Model $record): array
    {
        return [
            'title' => $record->type_label.' — '.($record->user?->name ?? ''),
            'subtitle' => AppCalendar::date($record->date).' · '.$record->started_at_time
                .($record->is_late ? ' · '.$record->late_minutes.' دقیقه تأخیر' : ''),
            'amount' => (float) $record->penalty_amount > 0 ? Money::format($record->penalty_amount) : null,
            'tone' => 'out',
        ];
    }

    public function subject(Model $record): string
    {
        return $record->type_label.' '.AppCalendar::date($record->date);
    }
}
