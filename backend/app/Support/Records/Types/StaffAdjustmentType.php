<?php

namespace App\Support\Records\Types;

use App\Models\StaffAdjustment;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StaffAdjustmentType extends RecordType
{
    public static function key(): string
    {
        return 'staff-adjustment';
    }

    public function label(): string
    {
        return 'پاداش و جریمه';
    }

    public function group(): string
    {
        return 'کارکنان';
    }

    public function icon(): string
    {
        return 'adjustment';
    }

    public function model(): string
    {
        return StaffAdjustment::class;
    }

    public function query(): Builder
    {
        return StaffAdjustment::query()->with('user:id,name');
    }

    public function dateColumn(): ?string
    {
        return 'occurred_on';
    }

    public function fields(Model $record): array
    {
        return [
            Field::money('amount', 'مبلغ')
                ->reads(fn (StaffAdjustment $a) => $a->value)
                ->writes(fn (StaffAdjustment $a, $v) => $a->update([
                    'basis' => StaffAdjustment::BY_AMOUNT,
                    'amount' => $v,
                    'days' => null,
                ])),
            Field::date('occurred_on', 'تاریخ'),
            Field::text('reason', 'شرح'),
        ];
    }

    public function lock(Model $record): ?array
    {
        if ($record->isAutomatic()) {
            return ['message' => 'این مورد خودکار است (مثلاً جریمهٔ تأخیر) و از روی ساعت‌ها ساخته می‌شود؛ ساعت شروع کار را اصلاح کنید یا آن را ببخشید.'];
        }

        if ($record->salary_payment_id !== null) {
            return [
                'message' => 'این مورد در فیش حقوقی لحاظ شده است؛ اول فیش مرتبط را اصلاح کنید.',
                'action' => ['kind' => 'open', 'type' => 'salary', 'id' => $record->salary_payment_id, 'label' => 'رفتن به فیش'],
            ];
        }

        return null;
    }

    public function row(Model $record): array
    {
        return [
            'title' => $record->kind_label.' — '.($record->user?->name ?? ''),
            'subtitle' => AppCalendar::date($record->occurred_on).' · '.$record->reason,
            'amount' => Money::format($record->value),
            'tone' => $record->is_reward ? 'in' : 'out',
        ];
    }

    public function subject(Model $record): string
    {
        return $record->kind_label.' '.($record->user?->name ?? '');
    }
}
