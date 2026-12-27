<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use BelongsToBakery, RecordsAudit;

    public const TYPES = [
        'school' => 'مدرسه',
        'office' => 'اداره',
        'dormitory' => 'خوابگاه',
        'partner' => 'همکار / نانوایی',
        'other' => 'سایر',
    ];

    /** Types that buy bread, as opposed to partner bakeries. */
    public const BUYER_TYPES = ['school', 'office', 'dormitory', 'other'];

    public const PARTNER_TYPE = 'partner';

    protected $fillable = [
        'name',
        'type',
        'contact_name',
        'phone',
        'address',
        'is_active',
        'note',
        'credit_limit',
        'daily_quota',
        'credit_due_days',
    ];

    /** شناسهٔ چت بله در پاسخ‌های برنامه بیرون نمی‌رود. */
    protected $hidden = ['bale_chat_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'credit_limit' => 'decimal:2'];
    }

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeBuyers($query)
    {
        return $query->whereIn('type', self::BUYER_TYPES);
    }

    public function scopePartners($query)
    {
        return $query->where('type', self::PARTNER_TYPE);
    }

    public function interactions()
    {
        return $this->hasMany(CustomerInteraction::class)->latest();
    }

    /** Follow-ups still owed to this customer. */
    public function openFollowUps()
    {
        return $this->hasMany(CustomerInteraction::class)->open();
    }

    /** What this customer still owes, across every unpaid sale. */
    public function getOutstandingAttribute(): float
    {
        return round((float) $this->sales()->outstanding()->sum('amount'), 2);
    }

    public function consignments()
    {
        return $this->hasMany(ConsignmentFlour::class);
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }
}
