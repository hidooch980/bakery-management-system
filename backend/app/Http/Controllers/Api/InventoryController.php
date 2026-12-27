<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Support\AppCalendar;
use App\Support\CurrentBakery;
use App\Support\Jalali;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    use ApiResponse;

    /** Current balance of every stocked item. */
    public function index(): JsonResponse
    {
        // Make sure the three standard items always exist for a fresh install.
        foreach (array_keys(InventoryItem::DEFAULTS) as $key) {
            InventoryItem::ofKey($key);
        }

        $items = InventoryItem::all()->map(fn (InventoryItem $item) => [
            'id' => $item->id,
            'key' => $item->key,
            'name' => $item->name,
            'unit' => $item->unit,
            'balance' => $item->balance,
            // Null only when this item has no configured bag/sack size.
            'balance_bags' => $item->balance_bags,
            // The size itself, so a client can label a sack without
            // holding its own copy of the figure. Zero means this good
            // has no fixed package and reads in kilograms only — which
            // is the shop's answer, carried on the item, not a rule in
            // the app about which goods are weighed.
            'bag_weight_kg' => $item->bagWeightKg(),
            'low_threshold' => $item->low_threshold ? (float) $item->low_threshold : null,
            'is_low' => $item->is_low,
        ]);

        return $this->success($items);
    }

    public function movements(Request $request): JsonResponse
    {
        $movements = InventoryMovement::with(['item:id,key,name,unit,bag_weight_kg', 'user:id,name'])
            ->when($request->query('item'), fn ($q, $key) => $q->whereHas(
                'item', fn ($i) => $i->where('key', $key)
            ))
            ->when($request->query('direction'), fn ($q, $d) => $q->where('direction', $d))
            // «ریز مصرف» for one day, or one stretch. The list has carried
            // the quantity, the reason and whose name is on each entry
            // since it was written, and took no dates — so reading back one
            // day meant paging through every movement the shop has made.
            //
            // Jalali or ISO, because the shop types the first and the app
            // sends the second.
            ->when(
                Jalali::parseFlexible($request->query('from')),
                fn ($q, $from) => $q->where('created_at', '>=', $from->startOfDay()),
            )
            ->when(
                Jalali::parseFlexible($request->query('to')),
                fn ($q, $to) => $q->where('created_at', '<=', $to->endOfDay()),
            )
            ->latest()
            ->paginate(30)
            ->through(fn (InventoryMovement $m) => [
                'id' => $m->id,
                'item' => $m->item?->only(['key', 'name', 'unit']),
                'direction' => $m->direction,
                'quantity' => (float) $m->quantity,
                // بستهٔ هر کالا از تنظیمات خودش خوانده می‌شود؛ اندازهٔ کیسه آرد از فرمول نانوایی است.
                'bag_weight_kg' => $m->item?->bagWeightKg(),
                'quantity_bags' => ($weight = $m->item?->bagWeightKg()) > 0
                    ? round((float) $m->quantity / $weight, 2)
                    : null,
                'reason' => $m->reason,
                'reason_label' => $m->reason_label,
                'note' => $m->note,
                'user' => $m->user?->only(['id', 'name']),
                'created_at' => $m->created_at?->toDateTimeString(),
                'created_at_display' => AppCalendar::dateTime($m->created_at),
            ]);

        return $this->success($movements);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'item' => ['required', Rule::in(array_keys(InventoryItem::DEFAULTS))],
            'direction' => ['required', 'in:in,out'],
            'quantity' => ['required_without:bags', 'numeric', 'min:0.001'],
            // Flour arrives in sacks, so the app counts sacks. The weight
            // of one is a shop setting, so the conversion belongs here
            // rather than in a client that could hold a stale figure.
            'bags' => ['nullable', 'numeric', 'min:0.001'],
            'reason' => ['nullable', Rule::in(array_keys(InventoryMovement::REASONS))],
            'note' => ['nullable', 'string', 'max:500'],
            'factory_name' => ['nullable', 'string', 'max:255'],
            'received_on' => ['nullable', 'string', 'max:20'],
            'receipt_photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
        ]);

        $item = InventoryItem::ofKey($data['item']);

        if (isset($data['bags'])) {
            // A good with no fixed package still cannot be counted in
            // sacks — the conversion would be at a figure nobody measures.
            // Which goods those are is now the shop's own answer, carried
            // on the item, rather than a list in the code that said salt
            // and yeast come loose when they arrive in sacks like the rest.
            $bagWeight = $item->bagWeightKg();

            if ($bagWeight <= 0) {
                return $this->error(
                    $item->name.' فقط به کیلوگرم ثبت می‌شود چون وزن کیسه‌اش ثبت نشده است.',
                    422
                );
            }

            $data['quantity'] = round((float) $data['bags'] * $bagWeight, 3);
        }

        $movement = $item->move(
            $data['direction'],
            (float) $data['quantity'],
            $data['reason'] ?? 'manual',
            $request->user()->id,
            null,
            $data['note'] ?? null,
        );

        if (! empty($data['factory_name']) || ! empty($data['received_on']) || $request->hasFile('receipt_photo')) {
            $photoPath = null;
            if ($request->hasFile('receipt_photo')) {
                $file = $request->file('receipt_photo');
                $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
                $photoPath = $file->storeAs(
                    'delivery-receipts/'.CurrentBakery::id(),
                    'inventory-'.Str::uuid().'.'.$ext,
                    'local',
                );
            }
            $movement->forceFill([
                'factory_name' => $data['factory_name'] ?? null,
                'received_on' => isset($data['received_on'])
                    ? Jalali::parseFlexible($data['received_on'])?->toDateString() : null,
                'receipt_photo_path' => $photoPath,
            ])->saveQuietly();
        }

        return $this->success([
            'movement_id' => $movement->id,
            'balance' => $item->fresh()->balance,
        ], 'تراکنش انبار ثبت شد.', 201);
    }

    public function updateThreshold(Request $request, string $key): JsonResponse
    {
        $data = $request->validate([
            'low_threshold' => ['nullable', 'numeric', 'min:0'],
        ]);

        $item = InventoryItem::ofKey($key);
        $item->update(['low_threshold' => $data['low_threshold']]);

        return $this->success(['low_threshold' => $item->low_threshold]);
    }
}
