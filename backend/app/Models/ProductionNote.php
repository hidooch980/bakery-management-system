<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use Illuminate\Database\Eloquent\Model;

/** یادداشت سریع شاطر دربارهٔ کیفیت آرد و آب و نمک. */
class ProductionNote extends Model
{
    use BelongsToBakery;

    protected $fillable = ['user_id', 'context', 'note'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
