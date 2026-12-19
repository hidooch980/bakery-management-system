<?php

namespace App\Support;

use App\Models\BankAccount;
use App\Models\Expense;

/**
 * ثبت جداگانهٔ کارمزد بانکی در پرداخت‌های خروجی.
 *
 * اصل مبلغ پرداخت به حساب شخص/تأمین‌کننده/هزینه اصلی می‌نشیند و کارمزد
 * انتقال جداگانه به‌عنوان هزینهٔ «کارمزد بانکی» از همان حساب بانکی کسر
 * می‌شود تا موجودی بانک با گردش واقعی بخواند و به پای نیرو یا طرف حساب
 * کارمزد نوشته نشود.
 */
final class BankFeeRecorder
{
    /**
     * قواعد اعتبارسنجی کارمزد بانکی برای تمام پرداخت‌های خروجی.
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'bank_fee' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * اگر کارمزد بزرگ‌تر از صفر باشد، هزینهٔ جداگانهٔ «کارمزد بانکی» روی همان
     * حساب بانکی ثبت می‌کند؛ وگرنه هیچ رکوردی نمی‌سازد.
     *
     * ورودی به واحد نمایش نانوایی (ریال یا تومان) است و مثل سایر مبالغ API با
     * Money::toToman به تومان ذخیره می‌شود.
     */
    public static function record(
        mixed $displayedFee,
        int $userId,
        ?int $bankAccountId,
        mixed $spentOn,
        string $title,
        ?string $note = null,
    ): ?Expense {
        if ($displayedFee === null || $displayedFee === '') {
            return null;
        }

        $toman = Money::toToman((float) $displayedFee);

        if ($toman <= 0.0) {
            return null;
        }

        $accountId = $bankAccountId ?? BankAccount::mainBank()?->id;

        return Expense::create([
            'user_id' => $userId,
            'category' => Expense::BANK_FEE,
            'title' => $title,
            'amount' => $toman,
            'spent_on' => $spentOn ?? now(),
            'bank_account_id' => $accountId,
            'note' => $note,
        ]);
    }
}
