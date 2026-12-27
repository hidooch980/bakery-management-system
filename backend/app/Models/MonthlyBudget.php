<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use Illuminate\Database\Eloquent\Model;

/** بودجهٔ ماهانهٔ هزینه‌ها؛ خالی‌بودن دسته یعنی بودجهٔ کل ماه. */
class MonthlyBudget extends Model
{
    use BelongsToBakery;

    protected $fillable = ['month_start', 'category', 'amount', 'created_by'];

    protected function casts(): array
    {
        return ['month_start' => 'date', 'amount' => 'decimal:2'];
    }
}
