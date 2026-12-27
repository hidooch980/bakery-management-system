<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * گزارش روز قبل دستگاه کارتخوان، یکی برای هر روز هر نانوایی.
 *
 * charity_amount به تومان است، مثل همهٔ مبلغ‌های ذخیره‌شده.
 */
class PosDeviceReport extends Model
{
    use BelongsToBakery;

    protected $fillable = [
        'bakery_id',
        'report_date',
        'bread_count',
        'charity_amount',
        'photo_path',
        'submitted_by',
        'submitted_at',
        'note',
        'device_amount',
        'transaction_count',
        'seller_id',
        'reconciliation_status',
        'difference_amount',
        'difference_count',
        'reason_breakdown',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'report_date' => 'date',
            'bread_count' => 'integer',
            'charity_amount' => 'integer',
            'submitted_at' => 'datetime',
            'device_amount' => 'decimal:2',
            'transaction_count' => 'integer',
            'difference_amount' => 'decimal:2',
            'difference_count' => 'integer',
            'reason_breakdown' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** نشانی عکس؛ فقط با توکن ورود باز می‌شود. عکس پاک‌شده (بعد از ۳ ماه) null. */
    public function getPhotoUrlAttribute(): ?string
    {
        if ($this->photo_path === null || $this->photo_path === '') {
            return null;
        }

        return url('/api/v1/pos-device-reports/'.$this->id.'/photo');
    }
}
