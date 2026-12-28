<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use App\Models\Concerns\PostsToBankAccount;
use App\Models\Concerns\RecordsAudit;
use App\Support\SaleRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class Sale extends Model
{
    use BelongsToBakery, PostsToBankAccount, RecordsAudit;

    /**
     * Every payment type that has ever existed, so an older row still
     * reads as words.
     *
     * Lives here rather than on SaleResource because it is a fact about a
     * sale, not about a table in the panel, and the API needs it too. The
     * resource keeps its own name for it, pointing at this, so the ten
     * call sites across the panel did not have to be disturbed to say the
     * same thing they already said.
     */
    public const PAYMENT_LABELS = [
        'cash' => 'نقد',
        'card' => 'کارتخوان',
        'credit' => 'نسیه',
        'home' => 'منزل',
        'schools' => 'مدارس',
        'charity' => 'خیرات و کمک',
        'shortfall' => 'کسری نان',
        'waste' => 'ضایعات',
        'other' => 'سایر',
    ];

    protected $fillable = [
        'chane_entry_id',
        'user_id',
        // Who ate it, when bread leaves without money. Never the same as
        // user_id, which is who handed it over.
        'consumed_by_user_id',
        'payment_type',
        'bread_count',
        'shortfall_count',
        'shortfall_amount',
        'shortfall_settled_on',
        'consumed_amount',
        'amount_difference',
        'cash_settled_on',
        'customer_id',
        'amount',
        'settled_on',
        'bank_account_id',
        'note',
        'due_on',
        'voided_at',
        'void_reason',
        'voided_by',
    ];

    /** Payment types that leave money owed until it is collected. */
    public const DEBT_TYPES = ['credit', 'schools'];

    /**
     * Bread that leaves without money: donated, or taken home by the staff.
     *
     * No payment is expected for either, so they are left out of the
     * money-gap check and never land on the seller's account. Counting
     * them would put the price of every loaf given away onto the person
     * who handed it over, as though they had pocketed it.
     */
    public const GIVEAWAY_TYPES = ['charity', 'home', 'waste'];

    /**
     * Bread that was destroyed: burnt, dropped, or left until it stopped
     * being bread.
     *
     * A giveaway as far as money is concerned — nobody owes for it, and
     * it stays off the seller's account — but deliberately not filed
     * under charity, because those are opposite facts to the person
     * reading the books. Charity is a decision he made; waste is a
     * problem he has, and a month where one grew is not a month where
     * the other did.
     *
     * Before this existed the seller closing a burnt batch could either
     * take it as کسری, paying for the oven out of their wages, or call
     * it خیرات, which was untrue and spoiled the giving figure too.
     *
     * **It costs nobody, which is what makes it worth watching.** That is
     * the obvious way to cover a theft, so it is never silent: reported
     * beside every other payment type, and raised by the issue scanner
     * once it passes what an ordinary week loses. The answer to the risk
     * is daylight, not making somebody pay for burnt bread.
     */
    public const WASTE_TYPE = 'waste';

    /**
     * Bread a worker took home.
     *
     * Still a giveaway as far as the seller is concerned — it never lands
     * on their account, which is the whole point of the list above. What
     * changed on 1405/06/10 is that it is no longer owed by *nobody*: the
     * seller names who took it, and that person's payslip settles it at
     * month end. Charity stays owed by nobody, because it is a gift.
     */
    public const HOME_TYPE = 'home';

    /**
     * Bread the seller cannot account for. No money is expected, so it is
     * outside the money-gap check like the giveaways — but unlike them it
     * lands on the seller's account, because the loaves left and nothing
     * came back for them.
     */
    public const SHORTFALL_TYPES = ['shortfall'];

    /**
     * Payment types whose money reaches the bank on its own. A card
     * payment is taken by the reader and settled to the account without
     * anyone carrying it, so it is posted when the sale is recorded —
     * otherwise it sits in neither the seller's hands nor the bank.
     */
    public const BANKED_TYPES = ['card'];

    /**
     * Payment types where the seller physically holds the money until they
     * hand it over. Card payments reach the bank on their own, credit and
     * school sales are the customer's debt rather than the seller's, and
     * bread taken home was never paid for at all.
     */
    public const CASH_TYPES = ['cash'];

    protected function casts(): array
    {
        return [
            'settled_on' => 'date',
            'shortfall_settled_on' => 'date',
            'shortfall_amount' => 'decimal:2',
            'consumed_amount' => 'decimal:2',
            'cash_settled_on' => 'date',
            'amount_difference' => 'decimal:2',
            'due_on' => 'date',
            'voided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // فروش برگشت‌خورده از همهٔ جمع‌ها بیرون است؛ ردیفش با دلیل
        // می‌ماند تا دفتر بی‌صدا کوتاه نشود و مغایرت‌گیری برگشتی‌ها
        // را ببیند (withVoided).
        static::addGlobalScope('not_voided', function ($query) {
            // پیش از اجرای مایگریشن موج صف، ستون هنوز نیست و خود
            // مایگریشن‌های قدیمی فروش را می‌خوانند.
            static $columnKnown = false;
            if (! $columnKnown) {
                $columnKnown = Schema::hasColumn('sales', 'voided_at');
                if (! $columnKnown) {
                    return;
                }
            }
            $query->whereNull('sales.voided_at');
        });

        // The batch's shortfall is derived from every row's bread count,
        // so any edit to one of them can leave it wrong. Only on update
        // and delete: a new row arrives through SaleRecorder, which is the
        // one place that decides where the figure rides.
        //
        // See SaleRecorder::refreshBatchShortfall() for what went wrong
        // without this.
        static::updated(function (self $sale) {
            if ($sale->wasChanged('bread_count') && $sale->chaneEntry) {
                SaleRecorder::refreshBatchShortfall($sale->chaneEntry);
            }
        });

        static::deleted(function (self $sale) {
            if ($sale->chaneEntry) {
                SaleRecorder::refreshBatchShortfall($sale->chaneEntry);
            }
        });

        // Bread charged to a worker has to keep agreeing with the row it
        // is charged for.
        //
        // The count stays editable on a recorded sale, and nothing kept
        // `consumed_amount` in step with it: ten loaves corrected to four
        // left the worker owing ten at month end, quietly. That is the
        // same shape as the consignment row whose stock never moved on
        // update — a write that does not move the thing it should.
        //
        // The price is still frozen. What is recomputed is the count, at
        // whatever the loaf cost on the day, so a later price change
        // still cannot rewrite an old debt.
        static::saving(function (self $sale) {
            // No longer bread that went home, or nobody named: nothing is
            // owed, and a leftover figure here would be charged to
            // somebody at month end.
            if ($sale->payment_type !== self::HOME_TYPE) {
                $sale->consumed_by_user_id = null;
                $sale->consumed_amount = null;

                return;
            }

            if ($sale->consumed_by_user_id === null) {
                $sale->consumed_amount = null;

                return;
            }

            $wasCount = (int) $sale->getOriginal('bread_count');
            $wasAmount = (float) $sale->getOriginal('consumed_amount');

            // Only an existing row with something to hold the price at.
            // A new one arrives priced by SaleRecorder, which is the one
            // place that knows the day's rate.
            if (! $sale->exists || $wasCount <= 0 || $wasAmount <= 0) {
                return;
            }

            if (! $sale->isDirty('bread_count')) {
                return;
            }

            $frozenLoafPrice = $wasAmount / $wasCount;

            $sale->consumed_amount = round((int) $sale->bread_count * $frozenLoafPrice, 2);
        });
    }

    public function chaneEntry()
    {
        return $this->belongsTo(ChaneEntry::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** The employee who took the bread, not the seller who handed it over. */
    public function consumer()
    {
        return $this->belongsTo(User::class, 'consumed_by_user_id');
    }

    public function breadRecoveries()
    {
        return $this->hasMany(SalaryBreadRecovery::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }

    /** Sales that created a debt and have not been collected yet. */
    public function scopeOutstanding($query)
    {
        return $query->whereIn('payment_type', self::DEBT_TYPES)
            ->whereNull('settled_on');
    }

    /**
     * Sales where the seller accounted for fewer loaves than the batch
     * held — a temporary debt against the seller, separate from the
     * customer-owed debt above, until it's reconciled or written off.
     */
    /** فروش‌های برگشت‌خورده هم دیده شوند؛ فقط برای مغایرت‌گیری و حسابرسی. */
    public function scopeWithVoided($query)
    {
        return $query->withoutGlobalScope('not_voided');
    }

    public function scopeShortfallOutstanding($query)
    {
        return $query->where('shortfall_count', '>', 0)
            ->whereNull('shortfall_settled_on');
    }

    // -------------------------------------------- bread a worker took home

    /**
     * Bread charged to an employee that a payslip has not yet absorbed.
     *
     * Never stored as a running figure — it is derived from the recoveries
     * against it, the same way an advance is, so a deleted payslip hands
     * back exactly what it took without anything having to remember.
     */
    public function scopeStaffBreadOutstanding($query)
    {
        return $query->whereNotNull('consumed_by_user_id')
            ->where('consumed_amount', '>', 0)
            ->whereRaw(
                'consumed_amount > (select coalesce(sum(amount), 0) from salary_bread_recoveries where sale_id = sales.id)'
            );
    }

    public function getConsumedRecoveredAttribute(): float
    {
        return round((float) $this->breadRecoveries()->sum('amount'), 2);
    }

    public function getConsumedOutstandingAttribute(): float
    {
        return round(max(0, (float) $this->consumed_amount - $this->consumed_recovered), 2);
    }

    /**
     * What an employee still owes for bread they took home.
     *
     * `$ignoringSalaryId` sets one payslip's own recoveries aside so that
     * re-saving it recomputes from the same starting point instead of
     * compounding — the same guard `StaffAdvance::outstandingFor()` needs,
     * for the same reason.
     */
    public static function staffBreadOutstandingFor(int $userId, ?int $ignoringSalaryId = null): float
    {
        // One query, not one per sale. The payroll page asks this for
        // every employee at once, and the per-sale version of it would
        // have put a query on the page for every loaf anybody ever took
        // home — the shape that once added 320 queries to every panel
        // page through a sidebar badge.
        $recovered = 'select coalesce(sum(amount), 0) from salary_bread_recoveries'
            .' where salary_bread_recoveries.sale_id = sales.id'
            .($ignoringSalaryId === null ? '' : ' and salary_payment_id <> ?');

        $total = static::where('consumed_by_user_id', $userId)
            ->where('consumed_amount', '>', 0)
            ->selectRaw(
                "coalesce(sum(greatest(consumed_amount - ({$recovered}), 0)), 0) as total",
                $ignoringSalaryId === null ? [] : [$ignoringSalaryId],
            )
            ->value('total');

        return round((float) $total, 2);
    }

    public function getIsDebtAttribute(): bool
    {
        return in_array($this->payment_type, self::DEBT_TYPES, true);
    }

    public function getIsSettledAttribute(): bool
    {
        return $this->settled_on !== null;
    }

    public function getHasShortfallAttribute(): bool
    {
        return (int) $this->shortfall_count > 0;
    }

    // ------------------------------------------- the seller's own account

    /**
     * Sales still sitting on a seller's temporary account. Four things can
     * put one there, and a sale may carry more than one at once:
     *
     *   - cash they are still holding
     *   - money that did not match the bread it moved
     *   - bread the batch held that no payment line accounted for
     *   - credit they handed out, until the customer pays
     *
     * The first three the seller settles themselves; credit clears when the
     * customer settles, which is why they are tracked by separate dates.
     */
    public function scopeSellerAccountOutstanding($query)
    {
        return $query->where(function ($q) {
            $q->where(function ($cash) {
                $cash->whereNull('cash_settled_on')
                    ->where(function ($inner) {
                        $inner->whereIn('payment_type', self::CASH_TYPES)
                            ->orWhere('amount_difference', '!=', 0);
                    });
            })
                ->orWhere(function ($short) {
                    $short->whereNull('shortfall_settled_on')
                        ->where('shortfall_count', '>', 0);
                })
                ->orWhere(function ($credit) {
                    $credit->whereNull('settled_on')
                        ->whereIn('payment_type', self::DEBT_TYPES);
                });
        });
    }

    public function getIsCashAttribute(): bool
    {
        return in_array($this->payment_type, self::CASH_TYPES, true);
    }

    /** Cash the seller is holding for this sale, before any discrepancy. */
    public function getCashHeldAttribute(): float
    {
        return $this->is_cash && $this->cash_settled_on === null
            ? (float) $this->amount
            : 0.0;
    }

    /** The money gap, while it is still unsettled. */
    public function getOpenDifferenceAttribute(): float
    {
        return $this->cash_settled_on === null
            ? (float) $this->amount_difference
            : 0.0;
    }

    /** Value of the bread this batch held but nobody paid for. */
    public function getOpenShortfallAttribute(): float
    {
        return $this->has_shortfall && $this->shortfall_settled_on === null
            ? (float) $this->shortfall_amount
            : 0.0;
    }

    /** Credit handed out and not yet collected from the customer. */
    public function getOpenCreditAttribute(): float
    {
        return $this->is_debt && ! $this->is_settled ? (float) $this->amount : 0.0;
    }

    /**
     * What this sale puts on the seller's own account: cash in hand and
     * bread nobody paid for; a sale that took less money than its bread was
     * worth adds the gap.
     *
     * Credit handed to a customer (schools, نسیه) is not here. That money is
     * with the customer, clears when the customer pays, and no handover by
     * the seller ever closes it — counting it here is what used to spend a
     * seller's payment on a sale that then stayed open for ever.
     */
    public function getSellerAccountAmountAttribute(): float
    {
        return round(
            $this->cash_held
            + $this->open_shortfall
            - $this->open_difference,
            2
        );
    }

    public function getIsSellerAccountSettledAttribute(): bool
    {
        return $this->cash_settled_on !== null;
    }

    // ------------------------------------------------- bank posting

    public function bankPostingAccountId(): ?int
    {
        return $this->bank_account_id;
    }

    public function bankPostingAmount(): float
    {
        // فروش برگشتی از جمع فروش حذف است؛ در بانک هم نباید بماند.
        return $this->voided_at !== null ? 0.0 : (float) $this->amount;
    }

    public function bankPostingReason(): string
    {
        return 'sale';
    }

    public function bankPostingDate()
    {
        return $this->created_at ?? now();
    }
}
