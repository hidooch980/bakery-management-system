<?php

namespace App\Support\Records\Types;

use App\Exceptions\InsufficientStockException;
use App\Models\InventoryMovement;
use App\Support\AppCalendar;
use App\Support\Records\EditRefused;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * حرکت دستی انبار (ورودی، ضایعات، اصلاح).
 *
 * دفتر انبار پاک نمی‌شود: «ابطال» یک ردیف معکوس با دلیل کنار ردیف اصلی
 * می‌نویسد، همان کاری که حذف تولید با انبار می‌کند. برای اصلاح عدد،
 * «شمارش انبار» موجود است.
 */
class StockMovementType extends RecordType
{
    public static function key(): string
    {
        return 'stock-movement';
    }

    public function label(): string
    {
        return 'حرکت‌های دستی انبار';
    }

    public function group(): string
    {
        return 'انبار';
    }

    public function icon(): string
    {
        return 'warehouse';
    }

    public function model(): string
    {
        return InventoryMovement::class;
    }

    public function query(): Builder
    {
        return InventoryMovement::query()
            ->with('item')
            ->whereNull('source_type')
            ->whereNull('reverses_movement_id')
            ->whereIn('reason', InventoryMovement::HAND_WRITTEN);
    }

    public function canEdit(): bool
    {
        return false;
    }

    public function deleteLabel(): string
    {
        return 'ابطال';
    }

    public function fields(Model $record): array
    {
        return [];
    }

    public function lock(Model $record): ?array
    {
        if (InventoryMovement::query()->where('reverses_movement_id', $record->id)->exists()) {
            return ['message' => 'این حرکت قبلاً ابطال شده است.'];
        }

        return null;
    }

    public function deleteWarning(Model $record): ?string
    {
        return 'ردیف اصلی در دفتر انبار می‌ماند و یک ردیف معکوس کنارش نوشته می‌شود.';
    }

    public function delete(Model $record, Request $request): void
    {
        try {
            $reversal = $record->item->move(
                $record->direction === 'out' ? 'in' : 'out',
                (float) $record->quantity,
                'correction',
                $request->user()?->id,
                null,
                'ابطال: '.trim((string) $request->input('edit_reason')),
            );
        } catch (InsufficientStockException $e) {
            throw new EditRefused('موجودی فعلی برای ابطال این ورودی کافی نیست: '.$e->getMessage(), 422, 'invalid');
        }

        $reversal->update(['reverses_movement_id' => $record->id]);
    }

    public function row(Model $record): array
    {
        $item = $record->item;
        $bag = $item?->bagWeightKg() ?? 0;
        $qty = $bag > 0
            ? rtrim(rtrim(number_format((float) $record->quantity / $bag, 2, '.', ''), '0'), '.').' کیسه'
            : rtrim(rtrim(number_format((float) $record->quantity, 2, '.', ''), '0'), '.').' کیلو';

        return [
            'title' => ($record->direction === 'in' ? 'ورود ' : 'خروج ').($item?->name ?? '').' · '.$qty,
            'subtitle' => AppCalendar::dateTime($record->created_at).' · '.(InventoryMovement::REASONS[$record->reason] ?? $record->reason).($record->note ? ' · '.$record->note : ''),
            'amount' => null,
        ];
    }

    public function subject(Model $record): string
    {
        return 'حرکت انبار #'.$record->id;
    }
}
