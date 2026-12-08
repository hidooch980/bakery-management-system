<?php

namespace App\Support\Records\Types;

use App\Models\LoanPayment;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class LoanPaymentType extends RecordType
{
    public static function key(): string
    {
        return 'loan-payment';
    }

    public function label(): string
    {
        return 'قسط وام';
    }

    public function group(): string
    {
        return 'مالی';
    }

    public function icon(): string
    {
        return 'loan';
    }

    public function model(): string
    {
        return LoanPayment::class;
    }

    public function dateColumn(): ?string
    {
        return 'paid_on';
    }

    public function query(): Builder
    {
        return LoanPayment::query()->with('loan:id,title');
    }

    public function fields(Model $record): array
    {
        return [
            Field::money('amount', 'مبلغ')->min(1),
            Field::date('paid_on', 'تاریخ پرداخت'),
            Field::account('bank_account_id', 'پرداخت از حساب'),
            Field::note(),
        ];
    }

    public function row(Model $record): array
    {
        return [
            'title' => 'قسط '.($record->loan?->title ?? 'وام'),
            'subtitle' => AppCalendar::date($record->paid_on),
            'amount' => Money::format($record->amount),
            'tone' => 'out',
        ];
    }

    public function subject(Model $record): string
    {
        return 'قسط '.($record->loan?->title ?? 'وام');
    }
}
