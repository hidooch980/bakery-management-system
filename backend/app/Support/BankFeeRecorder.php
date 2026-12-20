<?php

namespace App\Support;

use App\Models\BankAccount;
use App\Models\Expense;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Validation\ValidationException;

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

    /** آیا کارمزد مثبتی درخواست شده است؟ */
    public static function hasFee(mixed $displayedFee): bool
    {
        if ($displayedFee === null || $displayedFee === '') {
            return false;
        }

        return Money::toToman((float) $displayedFee) > 0.0;
    }

    /**
     * بررسی مجاز بودن ثبت کارمزد بانکی روی این پرداخت.
     *
     * پرداخت نقدی، صندوق نقد، خرید نسیه بدون پرداخت، فیش حقوقی پرداخت‌نشده یا
     * تسویهٔ شریک بدون حساب بانکی نباید کارمزد بانکی ثبت کند.
     */
    public static function assertAllowed(
        mixed $displayedFee,
        ?int $bankAccountId,
        bool $paidInCash = false,
        bool $requireExplicitAccount = false,
        ?string $forbiddenReason = null,
    ): void {
        if (! self::hasFee($displayedFee)) {
            return;
        }

        if ($forbiddenReason !== null) {
            throw ValidationException::withMessages(['bank_fee' => [$forbiddenReason]]);
        }

        if ($paidInCash) {
            throw ValidationException::withMessages([
                'bank_fee' => ['برای پرداخت نقدی کارمزد بانکی قابل ثبت نیست.'],
            ]);
        }

        if ($requireExplicitAccount && $bankAccountId === null) {
            throw ValidationException::withMessages([
                'bank_fee' => ['برای ثبت کارمزد بانکی، انتخاب حساب بانکی الزامی است.'],
            ]);
        }

        $account = $bankAccountId !== null
            ? BankAccount::find($bankAccountId)
            : BankAccount::mainBank();

        if ($account === null) {
            throw ValidationException::withMessages([
                'bank_fee' => ['حساب بانکی فعالی برای ثبت کارمزد یافت نشد.'],
            ]);
        }

        if ($account->is_cash_box) {
            throw ValidationException::withMessages([
                'bank_fee' => ['برای پرداخت از صندوق نقد، کارمزد بانکی قابل ثبت نیست.'],
            ]);
        }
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
        ?Model $source = null,
    ): ?Expense {
        if (! self::hasFee($displayedFee)) {
            return null;
        }

        self::assertAllowed($displayedFee, $bankAccountId);

        $toman = Money::toToman((float) $displayedFee);
        $accountId = $bankAccountId ?? BankAccount::mainBank()?->id;

        return Expense::create([
            'user_id' => $userId,
            'category' => Expense::BANK_FEE,
            'title' => $title,
            'amount' => $toman,
            'spent_on' => $spentOn ?? now(),
            'bank_account_id' => $accountId,
            'bank_fee_source_type' => $source ? Relation::getMorphAlias($source::class) : null,
            'bank_fee_source_id' => $source?->getKey(),
            'note' => $note,
        ]);
    }

    /**
     * با حذف پرداخت اصلی، ردیف «کارمزد بانکی» متصل به آن هم پاک می‌شود تا
     * هزینهٔ یتیم در دفتر و گردش بانک باقی نماند.
     */
    public static function deleteFor(Model $source): void
    {
        if ($source instanceof Expense && $source->category === Expense::BANK_FEE) {
            return;
        }

        $key = $source->getKey();
        if ($key === null) {
            return;
        }

        Expense::where('category', Expense::BANK_FEE)
            ->where('bank_fee_source_type', Relation::getMorphAlias($source::class))
            ->where('bank_fee_source_id', $key)
            ->get()
            ->each
            ->delete();
    }
}
