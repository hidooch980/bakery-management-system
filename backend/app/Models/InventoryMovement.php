<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;

class InventoryMovement extends Model
{
    use BelongsToBakery, RecordsAudit;

    /**
     * Any row written here makes every remembered balance out of date.
     *
     * The balance is a SUM over this table held on the item object, and
     * the same item exists as several objects in a request. Putting the
     * invalidation on the model that does the writing means it cannot be
     * forgotten: `InventoryItem::move` is the ordinary way in, but a
     * seeder, a fix-up command or a test writing a movement straight is
     * covered by the same hook rather than by a comment asking it to
     * remember. One of those tests is how this was found.
     */
    protected static function booted(): void
    {
        static::created(fn () => InventoryItem::forgetBalances());
        static::updated(fn () => InventoryItem::forgetBalances());
        static::deleted(fn () => InventoryItem::forgetBalances());
    }

    public const REASONS = [
        'manual' => 'ثبت دستی',
        'purchase' => 'خرید',
        'production' => 'مصرف در تولید',
        'spray' => 'آرد پاششی',
        'waste' => 'ضایعات',
        // Both of these were written by the application and left out of
        // this list, so twelve flour sales and five opening balances have
        // been showing the owner the raw English key wherever a movement
        // is named. It went unseen until «آرد کجا رفت» put the reasons in
        // a column of their own and one line read «flour_sale».
        'flour_sale' => 'فروش آرد',
        // Stock that was found to be there, or not there, outside any
        // record — an opening balance, or a figure repaired by hand.
        // «شمارش انبار» below is the narrower case where somebody counted.
        'correction' => 'اصلاح موجودی',
        'consignment_in' => 'دریافت امانی',
        'consignment_out' => 'تحویل امانی',
        // Written when a production entry or flour sale is deleted, so the
        // stock it moved comes back with the reason visible in the ledger.
        'production_reversal' => 'ابطال ثبت تولید',
        'flour_sale_reversal' => 'ابطال فروش آرد',
        // A purchase line corrected downwards, or the whole invoice
        // deleted: the sacks it brought in go back out again, and
        // «خرید» on an outgoing line would read as a second delivery.
        'purchase_reversal' => 'ابطال خرید',
        // Written when consignment flour is handed back, or the record of it
        // is deleted — either way the sack physically moves the other way.
        'consignment_return' => 'بازگشت آرد امانی',
        // What the shelf actually held on a day somebody counted it.
        //
        // Deliberately its own reason rather than «ثبت دستی» or a nameless
        // correction: the shop once carried a 702,926,025 Rial expense row
        // titled «اختلاف» that existed only to make the books balance, and
        // it hid 57% of the shop's apparent costs. A line that says what it
        // is can be argued with. A line that says nothing cannot.
        'stocktake' => 'شمارش انبار',
    ];

    protected $fillable = [
        'inventory_item_id',
        'user_id',
        'direction',
        'quantity',
        'reason',
        'source_type',
        'source_id',
        'note',
        'reverses_movement_id',
        'factory_name',
        'received_on',
        'receipt_photo_path',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3'];
    }

    public function item()
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function source()
    {
        return $this->morphTo();
    }

    public function getReasonLabelAttribute(): string
    {
        // Only a production line can read differently by item, so only it
        // pays for the lookup.
        return self::labelFor(
            $this->reason,
            $this->reason === 'production' ? $this->item?->key : null,
        );
    }

    /**
     * Flour leaves for the bread two ways, kneaded into dough and dusted
     * on the bench, and the owner reads them as «آرد خمیرگیری» and «آرد
     * پاششی». «مصرف در تولید» is right for salt and yeast; for flour it
     * hid which of the two it was.
     */
    public static function labelFor(string $reason, ?string $itemKey = null): string
    {
        if ($itemKey === InventoryItem::FLOUR && $reason === 'production') {
            return 'آرد خمیرگیری';
        }

        return self::REASONS[$reason] ?? $reason;
    }

    /** The movement this one undoes, when it is a reversal. */
    public function reverses()
    {
        return $this->belongsTo(self::class, 'reverses_movement_id');
    }

    /** فقط حرکت دستی انبار ثبت می‌شود؛ بقیه از رکورد اصلی‌شان ردگیری دارند. */
    protected function shouldAudit(): bool
    {
        return $this->source_type === null
            && in_array($this->reason, self::HAND_WRITTEN, true);
    }

    /** دلیل‌هایی که کاربر با دست می‌نویسد (ورودی، ضایعات، اصلاح). */
    public const HAND_WRITTEN = ['manual', 'waste', 'correction'];

    public function auditSubject(): ?string
    {
        return 'حرکت انبار '.($this->item?->name ?? '');
    }
}
