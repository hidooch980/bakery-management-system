<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use Illuminate\Database\Eloquent\Model;

/**
 * اتصال حساب «برق من» مدیر برای استعلام خودکار خاموشی.
 * توکن با کلید برنامه رمزنگاری می‌شود و در هیچ خروجی‌ای دیده نمی‌شود.
 */
class BarghemanConnection extends Model
{
    use BelongsToBakery;

    protected $fillable = [
        'bakery_id', 'mobile', 'token', 'connected_at',
        'last_success_at', 'last_error', 'connected_by',
    ];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'connected_at' => 'datetime',
            'last_success_at' => 'datetime',
        ];
    }

    public function isConnected(): bool
    {
        return filled($this->token);
    }
}
