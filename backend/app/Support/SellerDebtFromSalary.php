<?php

namespace App\Support;

use App\Models\SalaryPayment;
use App\Models\Sale;
use App\Models\SellerAccountCredit;
use App\Models\SellerSettlementRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * «تسویهٔ بدهی فروشنده از این حقوق».
 *
 * فقط برای فروشنده و فقط وقتی مدیر روی همان فیش روشنش کند. بعد از کسر
 * مساعده (و نان برده‌شده) و از آنچه آن‌ها باقی گذاشتند کم می‌شود؛ پس خالص
 * هیچ‌وقت منفی نمی‌شود و آنچه جا نشد برای حقوق بعد در حساب فروشنده می‌ماند.
 *
 * کم شدن از حساب فروشنده همان مسیر یک پرداخت است (قدیمی‌ترین بدهی اول،
 * باقی‌مانده اعتبار)، با یک ردیف «کسر از حقوق» که به فیش اشاره می‌کند تا
 * اصلاح یا حذف فیش آن را دقیقاً برگرداند. پولی وارد صندوق نمی‌شود: پول
 * همان حقوقی است که پرداخت نشد.
 */
final class SellerDebtFromSalary
{
    public static function isSeller(?User $user): bool
    {
        return $user !== null && $user->hasRole('seller');
    }

    /** چقدر از این فیش برای بدهی حساب فروشنده کم می‌شود (تومان). */
    public static function toRecover(SalaryPayment $payment): float
    {
        if (! $payment->recover_seller_debt || ! $payment->user_id) {
            return 0.0;
        }
        if (! self::isSeller($payment->user)) {
            return 0.0;
        }

        $available = (float) $payment->base_amount
            + (float) $payment->bonus
            - (float) $payment->deduction
            - (float) $payment->advance_deduction
            - (float) $payment->bread_deduction;

        if ($available <= 0) {
            return 0.0;
        }

        return round(min(self::outstandingFor($payment->user, $payment), $available), 2);
    }

    /**
     * ماندهٔ حساب فروشنده، با کنار گذاشتن کسر خودِ همین فیش تا ذخیرهٔ
     * دوباره از همان نقطه حساب کند و روی هم انباشته نشود.
     */
    public static function outstandingFor(User $seller, ?SalaryPayment $except = null): float
    {
        $balance = (float) SellerSettlement::runningBalanceFor($seller)['balance'];
        if ($except?->exists) {
            $balance += (float) SellerSettlementRecord::query()
                ->where('salary_payment_id', $except->id)
                ->whereNull('reversed_at')
                ->sum('amount');
        }

        return round(max(0.0, $balance), 2);
    }

    /** ردیف «کسر از حقوق» را با مبلغ تازهٔ فیش هماهنگ می‌کند. */
    public static function apply(SalaryPayment $payment): void
    {
        if (! $payment->user_id) {
            return;
        }

        $existing = self::recordOf($payment);
        $amount = round((float) $payment->seller_debt_deduction, 2);

        if ($existing && abs((float) $existing->amount - $amount) < 0.01) {
            return;
        }

        DB::transaction(function () use ($payment, $existing, $amount) {
            if ($existing) {
                self::undo($existing);
            }
            if ($amount <= 0) {
                return;
            }

            $seller = $payment->user;
            $applied = SellerSettlement::applyPayment($seller, $amount);

            SellerSettlementRecord::create([
                'user_id' => $seller->id,
                'settled_by' => auth()->id() ?? $seller->id,
                'salary_payment_id' => $payment->id,
                'kind' => 'salary',
                'paid_cash' => 0,
                'paid_card' => 0,
                'amount' => $amount,
                'sale_ids' => $applied['settled'],
                'credit_ids' => $applied['credit_ids'],
                'note' => 'کسر از حقوق '.($payment->period_label ?: ''),
            ]);
        });
    }

    /**
     * فیش حذف می‌شود: آنچه از حساب فروشنده کم کرده بود برمی‌گردد. پیش از
     * حذف صدا زده می‌شود، چون کلید خارجی پیوند را با حذف فیش خالی می‌کند.
     */
    public static function release(SalaryPayment $payment): void
    {
        $existing = self::recordOf($payment);

        if ($existing) {
            DB::transaction(fn () => self::undo($existing));
        }
    }

    private static function recordOf(SalaryPayment $payment): ?SellerSettlementRecord
    {
        return SellerSettlementRecord::query()
            ->where('salary_payment_id', $payment->id)
            ->whereNull('reversed_at')
            ->first();
    }

    /**
     * فروش‌هایی که این کسر بسته بود باز می‌شوند و اعتباری که گذاشته بود
     * برداشته می‌شود؛ ردیف پاک می‌شود چون پولی جابه‌جا نکرده بود.
     */
    private static function undo(SellerSettlementRecord $record): void
    {
        $saleIds = $record->sale_ids ?? [];
        if ($saleIds !== []) {
            Sale::query()->whereIn('id', $saleIds)->update([
                'cash_settled_on' => null,
                'shortfall_settled_on' => null,
            ]);
        }
        foreach ($record->credit_ids ?? [] as $creditId) {
            SellerAccountCredit::query()->whereKey($creditId)->delete();
        }
        $record->delete();
    }
}
