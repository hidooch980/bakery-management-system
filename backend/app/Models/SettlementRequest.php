<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use App\Models\Concerns\RecordsAudit;
use App\Support\AppCalendar;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/**
 * A seller's claim that they have handed their account over, and the
 * admin's answer to it.
 *
 * Sellers cannot clear their own debt — recording it would mean nothing if
 * they could — but they are the ones who know when the money actually
 * changed hands, so the request comes from them and the confirmation from
 * the admin.
 */
class SettlementRequest extends Model
{
    use BelongsToBakery, RecordsAudit;

    protected $fillable = [
        'user_id',
        'amount',
        'cash_amount',
        'difference_amount',
        'shortfall_amount',
        'paid_cash',
        'paid_card',
        'paid_breakdown',
        'sale_ids',
        'bank_account_id',
        'note',
        'confirmed_at',
        'confirmed_by',
        'rejected_at',
        'rejection_reason',
        'pos_device_report_id',
        'device_photo_path',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'cash_amount' => 'decimal:2',
            'difference_amount' => 'decimal:2',
            'shortfall_amount' => 'decimal:2',
            'paid_cash' => 'decimal:2',
            'paid_card' => 'decimal:2',
            'paid_breakdown' => 'array',
            // Null means the whole account, which is what every request
            // made before partial settlement existed meant.
            'sale_ids' => 'array',
            'confirmed_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * What this handover put into an account.
     *
     * The card share has always written one. The cash share did not, and
     * this is how the repair tells a request it has already put right from
     * one it has not.
     */
    public function bankTransactions()
    {
        return $this->morphMany(BankTransaction::class, 'source');
    }

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function confirmedBy()
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /** Requests still waiting on an answer. */
    public function scopePending($query)
    {
        return $query->whereNull('confirmed_at')->whereNull('rejected_at');
    }

    public function getIsPendingAttribute(): bool
    {
        return $this->confirmed_at === null && $this->rejected_at === null;
    }

    public function getIsConfirmedAttribute(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function getIsRejectedAttribute(): bool
    {
        return $this->rejected_at !== null;
    }

    public function getStatusLabelAttribute(): string
    {
        return match (true) {
            $this->is_confirmed => 'تأیید شده',
            $this->is_rejected => 'رد شده',
            default => 'در انتظار تأیید مدیر',
        };
    }

    public function getAmountFormattedAttribute(): string
    {
        return Money::format((float) $this->amount);
    }

    public function getRequestedOnDisplayAttribute(): ?string
    {
        return $this->created_at ? AppCalendar::dateTime($this->created_at) : null;
    }

    /**
     * How this row names itself in the trail.
     *
     * The log outlives the record: once the row is gone its id points at
     * nothing, and this sentence is all that is left to argue from.
     */
    public function auditSubject(): ?string
    {
        return trim('تسویهٔ فروشنده '.($this->user?->name ?? ''));
    }
}
