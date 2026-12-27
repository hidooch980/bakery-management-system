<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use Illuminate\Database\Eloquent\Model;

/** ردیف همگام‌سازی آفلاین؛ شناسهٔ گوشی قفل تکرارنشدن است. */
class OfflineSyncItem extends Model
{
    use BelongsToBakery;

    protected $fillable = [
        'user_id', 'uuid', 'type', 'payload', 'status', 'result_id', 'message', 'client_created_at',
    ];

    protected function casts(): array
    {
        return ['payload' => 'array', 'client_created_at' => 'datetime'];
    }
}
