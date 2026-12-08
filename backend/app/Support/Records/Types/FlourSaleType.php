<?php

namespace App\Support\Records\Types;

use App\Models\FlourSale;
use App\Models\Sale;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\EditRefused;
use App\Support\Records\Field;
use App\Support\Records\Options;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * فروش آرد. مقدار و قیمت ویرایش می‌شوند؛ وزن و مبلغ را خود مدل از
 * آن‌ها می‌سازد و انبار را هم‌حساب می‌کند.
 */
class FlourSaleType extends RecordType
{
    public static function key(): string
    {
        return 'flour-sale';
    }

    public function label(): string
    {
        return 'فروش آرد';
    }

    public function group(): string
    {
        return 'فروش';
    }

    public function icon(): string
    {
        return 'bag';
    }

    public function model(): string
    {
        return FlourSale::class;
    }

    public function dateColumn(): ?string
    {
        return 'sold_on';
    }

    public function fields(Model $record): array
    {
        /** @var FlourSale $record */
        $bags = $record->unit === FlourSale::BAG;
        $types = collect(Sale::PAYMENT_LABELS)->only(['cash', 'card', 'credit', 'schools', 'home', 'charity', 'other'])->all();

        return [
            ($bags ? Field::bags('quantity', 'مقدار (کیسه)') : Field::decimal('quantity', 'مقدار (کیلو)', 'کیلو'))->min(0.01),
            Field::money('unit_price', $bags ? 'قیمت هر کیسه' : 'قیمت هر کیلو')->help('مبلغ کل خودکار حساب می‌شود.'),
            Field::select('payment_type', 'نوع پرداخت', $types),
            Field::select('customer_id', 'خریدار', Options::customers())->nullable(),
            Field::account('bank_account_id', 'حساب'),
            Field::date('sold_on', 'تاریخ'),
            Field::bool('settled', 'بدهی وصول شده')
                ->reads(fn (FlourSale $s) => $s->settled_on !== null)
                ->writes(fn (FlourSale $s, $v) => $s->update(['settled_on' => $v ? ($s->settled_on ?? now()) : null])),
            Field::note(),
        ];
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        $type = $values['payment_type'] ?? $record->payment_type;
        $customer = array_key_exists('customer_id', $values) ? $values['customer_id'] : $record->customer_id;

        if (in_array($type, FlourSale::DEBT_TYPES, true) && $customer === null) {
            throw new EditRefused('برای فروش نسیه، خریدار را انتخاب کنید.', 422, 'invalid');
        }

        parent::apply($record, $values, $request);
    }

    public function row(Model $record): array
    {
        /** @var FlourSale $record */
        $qty = rtrim(rtrim(number_format((float) $record->quantity, 2, '.', ''), '0'), '.');

        return [
            'title' => 'فروش آرد · '.$qty.' '.(FlourSale::UNITS[$record->unit] ?? '').($record->customer ? ' ('.$record->customer->name.')' : ''),
            'subtitle' => AppCalendar::date($record->sold_on).' · '.(Sale::PAYMENT_LABELS[$record->payment_type] ?? $record->payment_type),
            'amount' => Money::format($record->amount),
            'tone' => 'in',
        ];
    }

    public function subject(Model $record): string
    {
        return 'فروش آرد #'.$record->id;
    }
}
