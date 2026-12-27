<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use Illuminate\Database\Eloquent\Model;

/** درخواست مرخصی کارمند و تصمیم مدیر روی همان ردیف. */
class LeaveRequest extends Model
{
    use BelongsToBakery;

    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected $fillable = [
        'user_id', 'from_date', 'to_date', 'reason', 'status', 'decided_by', 'decided_at',
    ];

    protected function casts(): array
    {
        return ['from_date' => 'date', 'to_date' => 'date', 'decided_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
