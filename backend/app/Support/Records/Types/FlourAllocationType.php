<?php

namespace App\Support\Records\Types;

use App\Models\FlourAllocation;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** سهمیهٔ آرد ماه. تغییر کل سهمیه دوره‌های سه‌گانه را از نو می‌سازد. */
class FlourAllocationType extends RecordType
{
    public static function key(): string
    {
        return 'flour-allocation';
    }

    public function label(): string
    {
        return 'سهمیهٔ آرد';
    }

    public function group(): string
    {
        return 'انبار';
    }

    public function icon(): string
    {
        return 'quota';
    }

    public function model(): string
    {
        return FlourAllocation::class;
    }

    public function dateColumn(): ?string
    {
        return 'month_start';
    }

    public function fields(Model $record): array
    {
        return [
            Field::bags('total_bags', 'سهمیهٔ ماه')->help('دوره‌های ده‌روزه دوباره تقسیم می‌شوند.'),
            Field::bags('carryover_bags', 'مانده از قبل'),
            Field::text('carryover_note', 'توضیح مانده')->nullable(),
            Field::note(),
        ];
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        parent::apply($record, $values, $request);

        if (array_key_exists('total_bags', $values)) {
            $record->refresh()->syncPeriods();
        }
    }

    public function editWarning(Model $record): ?string
    {
        return 'سهمیهٔ گازوئیل این ماه خودکار عوض نمی‌شود؛ اگر لازم است جدا اصلاحش کنید.';
    }

    public function row(Model $record): array
    {
        $bags = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');

        return [
            'title' => 'سهمیهٔ '.$record->month_label,
            'subtitle' => $bags($record->total_bags).' کیسه'.((float) $record->carryover_bags > 0 ? ' · مانده '.$bags($record->carryover_bags).' کیسه' : ''),
            'amount' => null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'سهمیهٔ آرد '.$record->month_label;
    }
}
