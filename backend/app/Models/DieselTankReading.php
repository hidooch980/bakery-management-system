<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;

/**
 * سطح واقعی باک گازوئیل، همان‌طور که کسی با چشم یا خط‌کش دید.
 *
 * برآورد باک (تحویل منهای مصرف تخمینی پخت) از آخرین اندازه‌گیری به بعد
 * حساب می‌شود؛ یعنی برآوردِ منفی با یک اندازه‌گیری واقعی دوباره مبنا
 * می‌گیرد، بی‌آنکه تحویل یا خمیری بازنویسی شود.
 */
class DieselTankReading extends Model
{
    use BelongsToBakery, RecordsAudit;

    protected $fillable = ['user_id', 'litres', 'estimated_litres', 'measured_at', 'note'];

    protected function casts(): array
    {
        return [
            'litres' => 'decimal:2',
            'estimated_litres' => 'decimal:2',
            'measured_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function auditSubject(): ?string
    {
        return 'سطح واقعی باک — '.(float) $this->litres.' لیتر';
    }
}
