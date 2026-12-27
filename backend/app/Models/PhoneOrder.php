<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use Illuminate\Database\Eloquent\Model;

/** سفارش تلفنی با ساعت مشخص و وضعیت پیامک آماده‌شدن. */
class PhoneOrder extends Model
{
    use BelongsToBakery;

    public const STATUSES = ['pending', 'ready', 'done', 'cancelled'];

    protected $fillable = [
        'customer_id', 'customer_name', 'phone', 'bread_count', 'scheduled_at',
        'note', 'status', 'reminded_at', 'sms_status', 'created_by',
    ];

    protected function casts(): array
    {
        return ['scheduled_at' => 'datetime', 'reminded_at' => 'datetime', 'bread_count' => 'integer'];
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
