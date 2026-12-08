<?php

namespace App\Support\Records\Types;

use App\Models\BankTransaction;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * ثبت دستی در حساب (واریز یا برداشت بدون سند).
 *
 * گردش‌هایی که از یک سند آمده‌اند (فروش، هزینه، …) از همان سند اصلاح
 * می‌شوند و اینجا نیستند؛ انتقال بین حساب‌ها هم دو طرف دارد و نیست.
 */
class BankTransactionType extends RecordType
{
    public static function key(): string
    {
        return 'bank-transaction';
    }

    public function label(): string
    {
        return 'ثبت‌های دستی حساب';
    }

    public function group(): string
    {
        return 'مالی';
    }

    public function icon(): string
    {
        return 'ledger';
    }

    public function model(): string
    {
        return BankTransaction::class;
    }

    public function dateColumn(): ?string
    {
        return 'occurred_on';
    }

    public function query(): Builder
    {
        return BankTransaction::query()->with('account')->where('reason', 'manual')->whereNull('source_type');
    }

    public function fields(Model $record): array
    {
        return [
            Field::select('direction', 'نوع', ['in' => 'واریز', 'out' => 'برداشت']),
            Field::money('amount', 'مبلغ')->min(1),
            Field::date('occurred_on', 'تاریخ'),
            Field::account('bank_account_id', 'حساب'),
            Field::note(),
        ];
    }

    public function row(Model $record): array
    {
        return [
            'title' => ($record->direction === 'in' ? 'واریز به ' : 'برداشت از ').($record->account?->title ?? ''),
            'subtitle' => AppCalendar::date($record->occurred_on).($record->note ? ' · '.$record->note : ''),
            'amount' => Money::format($record->amount),
            'tone' => $record->direction === 'in' ? 'in' : 'out',
        ];
    }

    public function subject(Model $record): string
    {
        return 'ثبت دستی حساب #'.$record->id;
    }
}
