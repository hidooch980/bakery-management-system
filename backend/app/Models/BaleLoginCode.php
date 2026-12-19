<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;

/**
 * کد یک‌بارمصرف ۶ رقمی برای ورود بدون رمز از طریق پیام‌رسان بله.
 *
 * جدول جداگانه از بازیابی رمز دارد تا کد ورود هرگز به جای کد تغییر رمز
 * (و برعکس) قابل استفاده نباشد. کد به شکل هش‌شده نگهداری می‌شود.
 */
class BaleLoginCode extends Model
{
    public const MAX_ATTEMPTS = 5;

    public const EXPIRES_MINUTES = 5;

    public const MAX_PER_HOUR = 5;

    protected $fillable = [
        'phone',
        'user_id',
        'code_hash',
        'expires_at',
        'used_at',
        'attempts',
        'requested_ip',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** هنوز مصرف نشده، منقضی نشده و سهم حدسش تمام نشده است. */
    public function scopeUsable($query)
    {
        return $query->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', self::MAX_ATTEMPTS);
    }

    public function matches(string $code): bool
    {
        return Hash::check($code, $this->code_hash);
    }
}
