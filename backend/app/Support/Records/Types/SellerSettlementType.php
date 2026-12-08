<?php

namespace App\Support\Records\Types;

use App\Models\SellerSettlementRecord;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\EditRefused;
use App\Support\Records\RecordType;
use App\Support\SellerLedger;
use App\Support\SellerSettlement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * تسویهٔ فروشنده. ویرایش ندارد؛ «حذف» آن همان ابطالِ موجود است که
 * پول را از همان راهی که آمده برمی‌گرداند و بدهی فروشنده را باز می‌کند.
 */
class SellerSettlementType extends RecordType
{
    public static function key(): string
    {
        return 'seller-settlement';
    }

    public function label(): string
    {
        return 'تسویهٔ فروشنده‌ها';
    }

    public function group(): string
    {
        return 'فروش';
    }

    public function icon(): string
    {
        return 'handover';
    }

    public function model(): string
    {
        return SellerSettlementRecord::class;
    }

    public function query(): Builder
    {
        return SellerSettlementRecord::query()->with('seller:id,name');
    }

    public function canEdit(): bool
    {
        return false;
    }

    public function deleteLabel(): string
    {
        return 'ابطال تسویه';
    }

    public function fields(Model $record): array
    {
        return [];
    }

    public function lock(Model $record): ?array
    {
        if ($record->is_reversed) {
            return ['message' => 'این تسویه قبلاً ابطال شده است.'];
        }

        if (in_array($record->kind, SellerLedger::NOT_MONEY, true)) {
            return ['message' => 'این ردیف فقط برای ثبت سابقه است و پولی جابه‌جا نکرده است.'];
        }

        return null;
    }

    public function deleteWarning(Model $record): ?string
    {
        return 'با ابطال، پول تسویه از همان حسابی که رسیده برمی‌گردد و بدهی فروشنده دوباره باز می‌شود.';
    }

    public function delete(Model $record, Request $request): void
    {
        $fresh = SellerSettlementRecord::query()->lockForUpdate()->findOrFail($record->id);

        if ($fresh->is_reversed) {
            throw new EditRefused('این تسویه قبلاً ابطال شده است.', 409, 'locked');
        }

        SellerSettlement::reverse($fresh, $request->user(), (string) $request->input('edit_reason'));
    }

    public function row(Model $record): array
    {
        $total = (float) $record->paid_cash + (float) $record->paid_card;

        return [
            'title' => 'تسویه — '.($record->seller?->name ?? ''),
            'subtitle' => AppCalendar::dateTime($record->created_at).($record->is_reversed ? ' · ابطال‌شده' : ''),
            'amount' => Money::format($total),
            'tone' => 'in',
        ];
    }

    public function subject(Model $record): string
    {
        return 'تسویهٔ '.($record->seller?->name ?? '');
    }
}
