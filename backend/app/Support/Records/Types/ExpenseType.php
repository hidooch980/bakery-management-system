<?php

namespace App\Support\Records\Types;

use App\Models\Expense;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;

class ExpenseType extends RecordType
{
    public static function key(): string
    {
        return 'expense';
    }

    public function label(): string
    {
        return 'هزینه‌ها';
    }

    public function model(): string
    {
        return Expense::class;
    }

    public function icon(): string
    {
        return 'money_out';
    }

    public function dateColumn(): ?string
    {
        return 'spent_on';
    }

    public function fields(Model $record): array
    {
        return [
            Field::text('title', 'عنوان'),
            Field::money('amount', 'مبلغ'),
            Field::select('category', 'دسته', Expense::categoryLabels()),
            Field::date('spent_on', 'تاریخ'),
            Field::account('bank_account_id', 'پرداخت از حساب')->help('خالی یعنی از هیچ حسابی کم نشود.'),
            Field::note(),
        ];
    }

    public function row(Model $record): array
    {
        return [
            'title' => (string) $record->title,
            'subtitle' => AppCalendar::date($record->spent_on).' · '.$record->category_label.($record->bankAccount ? ' · '.$record->bankAccount->title : ''),
            'amount' => Money::format($record->amount),
            'tone' => 'out',
        ];
    }

    public function subject(Model $record): string
    {
        return 'هزینه «'.$record->title.'»';
    }
}
