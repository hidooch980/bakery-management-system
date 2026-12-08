<?php

namespace App\Support\Records;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\InventoryItem;
use App\Support\AppCalendar;
use App\Support\AuditReason;
use App\Support\Jalali;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * یک ویرایش یا حذف از اپ، از اول تا آخر.
 *
 * ترتیب کار برای همهٔ بخش‌ها یکی است:
 *  ۱. قفل (تسویه‌شده، کسرشده در فیش، …) ← ۴۰۹ با راه بعدی؛
 *  ۲. دلیل الزامی (حداقل ۳ حرف)؛
 *  ۳. همزمانی: اگر رکورد از وقتی فرم باز شد عوض شده ← ۴۰۹ `stale`؛
 *  ۴. ماه گذشته: بدون `confirm_past` ذخیره نمی‌شود؛
 *  ۵. اجرا داخل تراکنش، با عکس اثر پیش و پس؛
 *  ۶. پیش‌نمایش: همهٔ آن اجرا برگردانده می‌شود (rollback) و فقط
 *     قبل/بعد و اثر برمی‌گردد — پس پیش‌نمایش دقیقاً همان کاری است که
 *     ذخیره انجام می‌دهد، نه حدسی دربارهٔ آن.
 *
 * هیچ پیامی از اینجا فرستاده نمی‌شود. تنها چیزی که بیرون از دفتر اثر
 * دارد رویداد «اصلاحیهٔ آرد همکار» است که مثل امروز فقط ثبت می‌شود و
 * فرستادنش با کلید پیام و فرمان زمان‌بندی‌شده است.
 */
final class EditSession
{
    public function __construct(private RecordType $type) {}

    /** @return array<string, mixed> */
    public function update(Model $record, Request $request): array
    {
        if (! $this->type->canEdit()) {
            throw new EditRefused('این بخش ویرایش مستقیم ندارد.', 409, 'not_editable');
        }

        $this->guardLock($record);
        $input = $this->validated($request, $record, editing: true);

        $fields = collect($this->type->fields($record))->keyBy('key');
        $values = [];

        foreach ((array) ($input['values'] ?? []) as $key => $raw) {
            $field = $fields->get($key);
            if (! $field || $field->readonly) {
                continue;
            }
            $stored = $field->toStorage($raw, $record);
            if ($field->differs($stored, $record)) {
                $values[$key] = $stored;
            }
        }

        if ($values === []) {
            throw new EditRefused('چیزی عوض نشده است.', 422, 'no_change');
        }

        $newDate = $this->newMonthDate($record, $values);
        $past = $this->pastMonths($record, $newDate);

        return $this->run(
            $request,
            $input,
            $past,
            fn () => $this->type->apply($record, $values, $request),
            $record,
            [$this->type->monthDate($record), $newDate],
        );
    }

    /** @return array<string, mixed> */
    public function destroy(Model $record, Request $request): array
    {
        if (! $this->type->canDelete()) {
            throw new EditRefused('این رکورد از اپ حذف نمی‌شود.', 409, 'not_deletable');
        }

        $this->guardLock($record);

        if ($block = $this->type->deleteBlock($record)) {
            throw new EditRefused($block, 409, 'delete_blocked');
        }

        $input = $this->validated($request, $record, editing: false);
        $past = $this->pastMonths($record, null);
        $warning = $this->type->deleteWarning($record);

        $result = $this->run(
            $request,
            $input,
            $past,
            fn () => $this->type->delete($record, $request),
            null,
            [$this->type->monthDate($record)],
        );

        return $result + ['warning' => $warning];
    }

    private function guardLock(Model $record): void
    {
        if ($lock = $this->type->lock($record)) {
            throw new EditRefused($lock['message'], 409, 'locked', $lock['action'] ?? null);
        }
    }

    private function validated(Request $request, Model $record, bool $editing): array
    {
        $validator = Validator::make($request->all(), [
            'edit_reason' => ['required', 'string', 'min:3', 'max:500'],
            'preview' => ['sometimes', 'boolean'],
            'confirm_past' => ['sometimes', 'boolean'],
            'expected_updated_at' => ['sometimes', 'nullable', 'string'],
            'values' => [$editing ? 'required' : 'sometimes', 'array'],
        ], [
            'edit_reason.required' => 'دلیل را بنویسید.',
            'edit_reason.min' => 'دلیل دست‌کم ۳ حرف باشد.',
            'values.required' => 'چیزی برای ذخیره فرستاده نشده است.',
        ]);

        if ($editing) {
            $fields = collect($this->type->fields($record))->keyBy('key');
            $rules = [];
            foreach ((array) $request->input('values', []) as $key => $_) {
                if ($field = $fields->get($key)) {
                    $rules['values.'.$key] = $field->rules();
                }
            }
            $validator->addRules($rules);
            $validator->setAttributeNames(
                $fields->mapWithKeys(fn (Field $f) => ['values.'.$f->key => '«'.$f->label.'»'])->all()
            );
        }

        $data = $validator->validate();

        $expected = $data['expected_updated_at'] ?? null;
        if ($expected && $record->getAttribute('updated_at')
            && Carbon::parse($expected)->format('Y-m-d H:i:s') !== $record->updated_at->format('Y-m-d H:i:s')) {
            throw new EditRefused(
                'این رکورد از وقتی فرم را باز کردید عوض شده است. دوباره بازش کنید تا آخرین نسخه را ببینید.',
                409,
                'stale',
            );
        }

        return $data;
    }

    private function newMonthDate(Model $record, array $values): ?Carbon
    {
        $column = $this->type->dateColumn();

        return $column && isset($values[$column]) && $values[$column] instanceof Carbon
            ? $values[$column]
            : null;
    }

    /** @return array<int, string> برچسب ماه‌های گذشته‌ای که تغییر به آن‌ها می‌رسد */
    private function pastMonths(Model $record, ?Carbon $newDate): array
    {
        [$monthStart] = Jalali::currentMonthRange();
        $labels = [];

        foreach ([$this->type->monthDate($record), $newDate] as $date) {
            if ($date && $date->lt($monthStart)) {
                $labels[] = AppCalendar::monthLabel($date);
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * @param  array<int, ?Carbon>  $months
     * @return array<string, mixed>
     */
    private function run(Request $request, array $input, array $past, callable $work, ?Model $record, array $months): array
    {
        $preview = (bool) ($input['preview'] ?? false);
        $needsPast = $past !== [] && ! ($input['confirm_past'] ?? false);

        if ($needsPast && ! $preview) {
            throw new EditRefused(
                'این تغییر به ماه گذشته ('.implode('، ', $past).') می‌رسد و گزارش آن ماه را عوض می‌کند. برای ذخیره، تأیید ماه گذشته لازم است.',
                409,
                'needs_past_confirmation',
                null,
                ['past_months' => $past],
            );
        }

        $months = array_values(array_filter($months));
        $result = null;

        DB::beginTransaction();

        try {
            $before = Effects::snapshot($months);
            $lastAudit = (int) AuditLog::query()->max('id');

            AuditReason::during($input['edit_reason'], $work);

            $after = Effects::snapshot($months);
            $logs = AuditLog::query()->where('id', '>', $lastAudit)->orderBy('id')->get();

            $result = [
                'preview' => $preview,
                'reason' => trim($input['edit_reason']),
                'changes' => $logs->map(fn (AuditLog $l) => AuditPresenter::entry($l))->values()->all(),
                'effects' => Effects::between($before, $after),
                'past_months' => $past,
                'needs_past_confirmation' => $past !== [],
                'record' => $record ? $this->type->present($record->fresh() ?? $record) : null,
            ];

            if ($preview) {
                DB::rollBack();
            } else {
                DB::commit();
            }
        } catch (ValidationException|EditRefused $e) {
            DB::rollBack();
            throw $e;
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            // دفتر و انبار جمع‌ها را در حافظه نگه می‌دارند؛ پس از
            // برگرداندن، عدد ماندهٔ پیش‌نمایش نباید به درخواست بعدی برسد.
            BankAccount::forgetLedgerTotals();
            InventoryItem::forgetBalances();
            AuditPresenter::forget();
        }

        return $result;
    }
}
