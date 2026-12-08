<?php

namespace App\Support\Records\Types;

use App\Models\SalaryPayment;
use App\Support\Money;
use App\Support\Records\EditRefused;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** فیش حقوقی. خالص، کسر مساعده و کسر نان را خود مدل از نو حساب می‌کند. */
class SalaryType extends RecordType
{
    public static function key(): string
    {
        return 'salary';
    }

    public function label(): string
    {
        return 'فیش‌های حقوقی';
    }

    public function group(): string
    {
        return 'کارکنان';
    }

    public function icon(): string
    {
        return 'payslip';
    }

    public function model(): string
    {
        return SalaryPayment::class;
    }

    public function query(): Builder
    {
        return SalaryPayment::query()->with('user:id,name');
    }

    public function dateColumn(): ?string
    {
        return 'period_start';
    }

    public function fields(Model $record): array
    {
        return [
            Field::money('base_amount', 'حقوق پایه'),
            Field::money('bonus', 'پاداش'),
            Field::money('deduction', 'کسورات'),
            Field::date('paid_on', 'تاریخ پرداخت')->nullable()->help('خالی یعنی هنوز پرداخت نشده.'),
            Field::account('bank_account_id', 'پرداخت از حساب'),
            Field::bool('recover_advances', 'کسر مساعده'),
            Field::bool('recover_bread', 'کسر بدهی نان'),
            Field::note(),
        ];
    }

    public function editWarning(Model $record): ?string
    {
        return $record->is_paid
            ? 'این فیش پرداخت شده است؛ اصلاح آن خالص حقوق، مانده حساب کارگر و گردش بانکی را عوض می‌کند.'
            : null;
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        $base = (float) ($values['base_amount'] ?? $record->base_amount);
        $bonus = (float) ($values['bonus'] ?? $record->bonus);
        $deduction = (float) ($values['deduction'] ?? $record->deduction);

        if ($deduction > $base + $bonus) {
            throw new EditRefused('کسورات از حقوق و پاداش بیشتر است.', 422, 'invalid');
        }

        DB::transaction(fn () => $record->update($values));
    }

    public function row(Model $record): array
    {
        return [
            'title' => 'فیش '.$record->period_label.' — '.($record->user?->name ?? ''),
            'subtitle' => $record->is_paid ? 'پرداخت‌شده' : 'پرداخت‌نشده',
            'amount' => Money::format($record->net_amount),
            'tone' => 'out',
        ];
    }

    public function subject(Model $record): string
    {
        return 'فیش '.$record->period_label.' — '.($record->user?->name ?? '');
    }
}
