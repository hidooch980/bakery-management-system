<?php

namespace App\Support\Records\Types;

use App\Models\StaffAdvance;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StaffAdvanceType extends RecordType
{
    public static function key(): string
    {
        return 'staff-advance';
    }

    public function label(): string
    {
        return 'مساعده‌ها';
    }

    public function group(): string
    {
        return 'کارکنان';
    }

    public function icon(): string
    {
        return 'advance';
    }

    public function model(): string
    {
        return StaffAdvance::class;
    }

    public function query(): Builder
    {
        return StaffAdvance::query()->with('user:id,name');
    }

    public function dateColumn(): ?string
    {
        return 'paid_on';
    }

    public function fields(Model $record): array
    {
        return [
            Field::money('amount', 'مبلغ')->min(1),
            Field::date('paid_on', 'تاریخ'),
            Field::account('bank_account_id', 'پرداخت از حساب'),
            Field::note(),
        ];
    }

    public function lock(Model $record): ?array
    {
        if ($record->recoveries()->exists()) {
            $salaryId = $record->recoveries()->value('salary_payment_id');

            return [
                'message' => 'این مساعده در فیش حقوقی کسر و تسویه شده است؛ اول فیش مرتبط را اصلاح کنید.',
                'action' => $salaryId ? ['kind' => 'open', 'type' => 'salary', 'id' => $salaryId, 'label' => 'رفتن به فیش'] : null,
            ];
        }

        return null;
    }

    public function row(Model $record): array
    {
        return [
            'title' => 'مساعده — '.($record->user?->name ?? ''),
            'subtitle' => AppCalendar::date($record->paid_on).($record->note ? ' · '.$record->note : ''),
            'amount' => Money::format($record->amount),
            'tone' => 'out',
        ];
    }

    public function subject(Model $record): string
    {
        return 'مساعدهٔ '.($record->user?->name ?? '');
    }
}
