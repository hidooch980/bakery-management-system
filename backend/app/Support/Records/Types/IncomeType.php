<?php

namespace App\Support\Records\Types;

use App\Models\BankAccount;
use App\Models\Income;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\Field;
use App\Support\Records\Options;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class IncomeType extends RecordType
{
    public static function key(): string
    {
        return 'income';
    }

    public function label(): string
    {
        return 'درآمدها';
    }

    public function model(): string
    {
        return Income::class;
    }

    public function icon(): string
    {
        return 'money_in';
    }

    public function dateColumn(): ?string
    {
        return 'received_on';
    }

    public function fields(Model $record): array
    {
        return [
            Field::text('title', 'عنوان'),
            Field::money('amount', 'مبلغ'),
            Field::select('category', 'دسته', Income::CATEGORIES),
            Field::date('received_on', 'تاریخ'),
            Field::select('customer_id', 'مشتری', Options::customers())->nullable(),
            Field::bool('by_card', 'با کارتخوان دریافت شد')
                ->reads(fn (Income $i) => $i->bank_account_id !== null && $i->bank_account_id === BankAccount::cardAccount()?->id)
                ->writes(function (Income $i, $byCard, array $all) {
                    if (array_key_exists('bank_account_id', $all)) {
                        return; // حسابی که صریحاً انتخاب شده مقدم است.
                    }
                    $i->update(['bank_account_id' => $byCard
                        ? (BankAccount::cardAccount()?->id ?? $i->bank_account_id)
                        : (BankAccount::cashBox()?->id ?? BankAccount::defaultAccount()?->id)]);
                }),
            Field::account('bank_account_id', 'واریز به حساب'),
            Field::note(),
        ];
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        parent::apply($record, $values, $request);
    }

    public function row(Model $record): array
    {
        return [
            'title' => (string) $record->title,
            'subtitle' => AppCalendar::date($record->received_on).' · '.$record->category_label.($record->bankAccount ? ' · '.$record->bankAccount->title : ''),
            'amount' => Money::format($record->amount),
            'tone' => 'in',
        ];
    }

    public function subject(Model $record): string
    {
        return 'درآمد «'.$record->title.'»';
    }
}
