<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use Illuminate\Database\Eloquent\Model;

/** شمارش تنور: هر بار پخت با تعداد نان و ساعت خروج. */
class OvenBatch extends Model
{
    use BelongsToBakery;

    protected $fillable = ['user_id', 'bread_count', 'started_at', 'exited_at', 'note'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'exited_at' => 'datetime', 'bread_count' => 'integer'];
    }
}
