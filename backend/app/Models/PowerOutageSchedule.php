<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBakery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * وضعیت و ساعت خاموشی برق یک منطقه برای یک نانوایی.
 *
 * مقدار پیش‌فرض پیش از اولین بررسی همیشه unknown (بررسی نشده) است
 * تا هرگز دادهٔ ساختگی یا وضعیت «عادی» نادرست نمایش داده نشود.
 */
class PowerOutageSchedule extends Model
{
    use BelongsToBakery;

    public const STATUS_UNKNOWN = 'unknown';

    public const STATUS_NORMAL = 'normal';

    public const STATUS_SCHEDULED = 'scheduled';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_BARGHEMAN = 'bargheman';

    /** مناطق پیش‌فرض با شناسهٔ قبض واقعی هیدوچ و سیب. */
    public const DEFAULT_AREAS = [
        'hidooch' => [
            'area_name' => 'شهر هیدوچ',
            'bill_id' => '7077112309126',
        ],
        'sib' => [
            'area_name' => 'شهر سیب ۱',
            'bill_id' => '7112797409128',
        ],
        // شناسهٔ دوم سیب؛ هر دو استعلام می‌شوند و هرکدام جواب داد
        // همان به‌عنوان «شهر سیب» تأیید و نمایش داده می‌شود.
        'sib2' => [
            'area_name' => 'شهر سیب ۲',
            'bill_id' => '7030068209120',
        ],
    ];

    protected $fillable = [
        'bakery_id',
        'area_key',
        'area_name',
        'bill_id',
        'status',
        'outage_date',
        'start_time',
        'end_time',
        'reason',
        'windows',
        'last_error',
        'last_attempt_at',
        'bill_in_account',
        'source',
        'checked_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'outage_date' => 'date',
            'checked_at' => 'datetime',
            'windows' => 'array',
            'last_attempt_at' => 'datetime',
            'bill_in_account' => 'boolean',
        ];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
