<?php

namespace App\Support\Records\Types;

use App\Models\BankAccount;
use App\Models\Sale;
use App\Models\SellerSettlementRecord;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\EditRefused;
use App\Support\Records\Field;
use App\Support\Records\Options;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * فروش نان.
 *
 * فروشی که با فروشنده تسویه شده پولش جابه‌جا شده؛ ویرایش مستقیمش دفتر
 * صندوق را با واقعیت ناهماهنگ می‌کند. پس قفل است و راهش «ابطال تسویه»
 * (همان جریان موجود، با دلیل) است.
 */
class SaleType extends RecordType
{
    public static function key(): string
    {
        return 'sale';
    }

    public function label(): string
    {
        return 'فروش نان';
    }

    public function group(): string
    {
        return 'فروش';
    }

    public function icon(): string
    {
        return 'bread';
    }

    public function model(): string
    {
        return Sale::class;
    }

    public function query(): Builder
    {
        return Sale::query()->with(['user:id,name', 'customer:id,name']);
    }

    public function fields(Model $record): array
    {
        return [
            Field::select('payment_type', 'نوع پرداخت', Sale::PAYMENT_LABELS),
            Field::int('bread_count', 'تعداد نان', 'نان')->min(1),
            Field::money('amount', 'مبلغ'),
            Field::select('customer_id', 'مشتری', Options::customers())->nullable()
                ->help('برای نسیه و مدارس لازم است.'),
            Field::select('consumed_by_user_id', 'مصرف‌کننده (نان منزل)', Options::staff())->nullable(),
            Field::note(),
        ];
    }

    public function lock(Model $record): ?array
    {
        /** @var Sale $record */
        if ($record->cash_settled_on !== null || $record->shortfall_settled_on !== null) {
            $settlement = $this->settlementOf($record);

            return [
                'message' => 'این فروش با فروشنده تسویه شده است. برای ویرایش، اول تسویه را با دلیل ابطال کنید؛ بعد ویرایش کنید و دوباره تسویه کنید.',
                'action' => $settlement ? [
                    'kind' => 'reverse',
                    'type' => 'seller-settlement',
                    'id' => $settlement->id,
                    'label' => 'ابطال تسویه…',
                ] : null,
            ];
        }

        if ($record->settled_on !== null && $record->is_debt) {
            return ['message' => 'بدهی این فروش از مشتری وصول شده است؛ برای ویرایش، اول وصول را در پنل بردارید.'];
        }

        if ($record->breadRecoveries()->exists()) {
            $salaryId = $record->breadRecoveries()->value('salary_payment_id');

            return [
                'message' => 'این نان در فیش حقوقی کسر شده است؛ اول فیش مرتبط را اصلاح کنید.',
                'action' => $salaryId ? ['kind' => 'open', 'type' => 'salary', 'id' => $salaryId, 'label' => 'رفتن به فیش'] : null,
            ];
        }

        return null;
    }

    public function settlementOf(Sale $sale): ?SellerSettlementRecord
    {
        return SellerSettlementRecord::query()
            ->whereNull('reversed_at')
            ->where(fn ($q) => $q->whereJsonContains('sale_ids', $sale->id)
                ->orWhereJsonContains('sale_ids', (string) $sale->id))
            ->latest('id')
            ->first();
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        /** @var Sale $record */
        $type = $values['payment_type'] ?? $record->payment_type;
        $customer = array_key_exists('customer_id', $values) ? $values['customer_id'] : $record->customer_id;

        if (in_array($type, Sale::DEBT_TYPES, true) && $customer === null) {
            throw new EditRefused('برای فروش نسیه یا مدارس، مشتری را انتخاب کنید.', 422, 'invalid');
        }

        if (isset($values['bread_count']) && $batch = $record->chaneEntry()->lockForUpdate()->first()) {
            $others = (int) Sale::query()->where('chane_entry_id', $batch->id)->whereKeyNot($record->id)->sum('bread_count');
            if ($others + (int) $values['bread_count'] > (int) $batch->chane_count) {
                throw new EditRefused(sprintf(
                    'مجموع نان این دسته از تعداد چانه (%s) بیشتر می‌شود.',
                    number_format((int) $batch->chane_count)
                ), 422, 'invalid');
            }
        }

        // پرداخت کارتخوانی به حساب کارتخوان می‌نشیند و بقیه به هیچ حسابی؛
        // همان قاعدهٔ ثبت فروش.
        if (array_key_exists('payment_type', $values)) {
            $values['bank_account_id'] = in_array($type, Sale::BANKED_TYPES, true)
                ? ($record->bank_account_id ?? BankAccount::cardAccount()?->id)
                : null;
        }

        $record->update($values);
    }

    public function deleteWarning(Model $record): ?string
    {
        return $record->chane_entry_id ? 'کسری دستهٔ چانهٔ این فروش دوباره حساب می‌شود.' : null;
    }

    public function row(Model $record): array
    {
        /** @var Sale $record */
        $who = $record->customer?->name;

        return [
            'title' => number_format((int) $record->bread_count).' نان · '.(Sale::PAYMENT_LABELS[$record->payment_type] ?? $record->payment_type).($who ? ' ('.$who.')' : ''),
            'subtitle' => trim(($record->user?->name ?? '').' · '.AppCalendar::dateTime($record->created_at), ' ·'),
            'amount' => Money::format($record->amount),
            'tone' => 'in',
        ];
    }

    public function subject(Model $record): string
    {
        return 'فروش نان #'.$record->id;
    }
}
