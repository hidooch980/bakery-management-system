<?php

namespace App\Support\Records\Types;

use App\Models\SupplierPayment;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SupplierPaymentType extends RecordType
{
    public static function key(): string
    {
        return 'supplier-payment';
    }

    public function label(): string
    {
        return 'پرداخت به تأمین‌کننده';
    }

    public function group(): string
    {
        return 'انبار';
    }

    public function icon(): string
    {
        return 'money_out';
    }

    public function model(): string
    {
        return SupplierPayment::class;
    }

    public function query(): Builder
    {
        return SupplierPayment::query()->with('supplier:id,name');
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

    public function row(Model $record): array
    {
        return [
            'title' => 'پرداخت به '.($record->supplier?->name ?? ''),
            'subtitle' => AppCalendar::date($record->paid_on).($record->bankAccount ? ' · '.$record->bankAccount->title : ''),
            'amount' => Money::format($record->amount),
            'tone' => 'out',
        ];
    }

    public function subject(Model $record): string
    {
        return 'پرداخت به '.($record->supplier?->name ?? '');
    }
}
