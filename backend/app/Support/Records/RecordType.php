<?php

namespace App\Support\Records;

use App\Models\AuditLog;
use App\Support\AppCalendar;
use App\Support\Jalali;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * یک بخش از سوابق که مدیر از اپ ویرایش می‌کند.
 *
 * هر بخش فقط چیزهایی را می‌گوید که مخصوص خودش است: کدام خانه‌ها، کدام
 * قفل‌ها، کدام اثرها. اعتبارسنجی مشترک، دلیل، تأیید ماه گذشته، قفل
 * همزمانی و پیش‌نمایش یک بار در [EditSession] نوشته شده‌اند.
 */
abstract class RecordType
{
    abstract public static function key(): string;

    /** نام بخش، مثل «هزینه‌ها». */
    abstract public function label(): string;

    /** @return class-string<Model> */
    abstract public function model(): string;

    /** گروه در صفحهٔ «ویرایش سوابق». */
    public function group(): string
    {
        return 'مالی';
    }

    public function icon(): string
    {
        return 'edit';
    }

    /** @return array<int, Field> */
    abstract public function fields(Model $record): array;

    /** ستون تاریخی که فهرست بر اساسش ماه‌بندی می‌شود و «ماه گذشته» از آن سنجیده می‌شود. */
    public function dateColumn(): ?string
    {
        return 'created_at';
    }

    public function canEdit(): bool
    {
        return true;
    }

    public function canDelete(): bool
    {
        return true;
    }

    /** برچسب دکمهٔ حذف؛ برای تسویه «ابطال» است. */
    public function deleteLabel(): string
    {
        return 'حذف';
    }

    public function query(): Builder
    {
        return ($this->model())::query();
    }

    public function find(int|string $id): Model
    {
        return $this->query()->findOrFail($id);
    }

    /** فهرست بخش، با فیلتر ماه (شمسی، مثل ۱۴۰۵/۰۹). */
    public function listQuery(Request $request): Builder
    {
        $query = $this->query();
        $column = $this->dateColumn();

        if ($column !== null) {
            [$from, $to] = $this->monthRange($request);
            $query->whereBetween($column, [$from, $to])->orderByDesc($column);
        }

        return $query->orderByDesc($query->getModel()->getQualifiedKeyName());
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public function monthRange(Request $request): array
    {
        $month = Jalali::toLatinDigits((string) $request->query('month', ''));

        if (preg_match('/^(\d{4})[\/-](\d{1,2})$/', $month, $m)) {
            $start = Jalali::parse(sprintf('%04d/%02d/01', $m[1], $m[2]));
            if ($start) {
                return Jalali::monthRangeFor($start);
            }
        }

        return Jalali::currentMonthRange();
    }

    /**
     * یک ردیف فهرست.
     *
     * @return array{title: string, subtitle: ?string, amount: ?string}
     */
    abstract public function row(Model $record): array;

    /** نامی که رکورد در صفحه‌ها و تاریخچه با آن خوانده می‌شود. */
    public function subject(Model $record): string
    {
        return $this->label().' #'.$record->getKey();
    }

    /**
     * چیزی که جلوی ویرایش و حذف را می‌گیرد، اگر باشد.
     *
     * @return array{message: string, action?: array}|null
     */
    public function lock(Model $record): ?array
    {
        return null;
    }

    /** چیزی که فقط جلوی حذف را می‌گیرد. */
    public function deleteBlock(Model $record): ?string
    {
        return null;
    }

    /** هشدار اضافه پیش از حذف (مثلاً «۱۲ فروش هم پاک می‌شود»). */
    public function deleteWarning(Model $record): ?string
    {
        return null;
    }

    /** هشدار ثابتِ فرم ویرایش این رکورد. */
    public function editWarning(Model $record): ?string
    {
        return null;
    }

    /**
     * تغییرها را روی رکورد می‌نویسد. مقدارها از قبل تبدیل شده‌اند.
     *
     * @param  array<string, mixed>  $values  فقط خانه‌هایی که عوض شده‌اند
     */
    public function apply(Model $record, array $values, Request $request): void
    {
        $direct = [];

        foreach ($this->fields($record) as $field) {
            if (! array_key_exists($field->key, $values)) {
                continue;
            }

            if ($field->writer) {
                ($field->writer)($record, $values[$field->key], $values);
            } else {
                $direct[$field->key] = $values[$field->key];
            }
        }

        if ($direct !== []) {
            $record->update($direct);
        }
    }

    public function delete(Model $record, Request $request): void
    {
        $record->delete();
    }

    /** تاریخِ رکورد برای سنجش «ماه گذشته». */
    public function monthDate(Model $record): ?Carbon
    {
        $column = $this->dateColumn();
        $value = $column ? $record->getAttribute($column) : null;

        return $value ? Carbon::parse($value) : null;
    }

    /** آیا این رکورد بعد از ساخته شدن ویرایش شده؟ */
    public function wasEdited(Model $record): bool
    {
        return AuditLog::query()
            ->where('auditable_type', $record::class)
            ->where('auditable_id', $record->getKey())
            ->where('event', AuditLog::UPDATED)
            ->exists();
    }

    /** @return array<string, mixed> */
    public function present(Model $record): array
    {
        $lock = $this->lock($record);
        $row = $this->row($record);
        $date = $this->monthDate($record);
        [$monthStart] = Jalali::currentMonthRange();

        return [
            'id' => $record->getKey(),
            'type' => static::key(),
            'title' => $row['title'],
            'subtitle' => $row['subtitle'] ?? null,
            'amount' => $row['amount'] ?? null,
            'tone' => $row['tone'] ?? null,
            'date' => $date ? AppCalendar::date($date) : null,
            'past_month' => $date !== null && $date->lt($monthStart),
            'edited' => $this->wasEdited($record),
            'locked' => $lock !== null,
            'lock' => $lock,
            'editable' => $this->canEdit() && $lock === null,
            'deletable' => $this->canDelete() && $lock === null && $this->deleteBlock($record) === null,
            'delete_label' => $this->deleteLabel(),
        ];
    }
}
