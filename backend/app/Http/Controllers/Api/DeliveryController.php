<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Support\CurrentBakery;
use App\Support\Jalali;
use Illuminate\Support\Str;
use App\Support\SellerDelivery;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «ثبت تحویل بار»: فروشنده مقدار را می‌نویسد، مدیر قیمت را کامل می‌کند.
 * منطق در SellerDelivery است؛ اینجا فقط درخواست خوانده و جواب داده می‌شود.
 */
class DeliveryController extends Controller
{
    use ApiResponse;

    public function options(Request $request): JsonResponse
    {
        return $this->success(SellerDelivery::options($request->user()));
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'item' => ['nullable', Rule::in([...array_keys(SellerDelivery::GOODS), SellerDelivery::DIESEL])],
        ]);

        return $this->success(SellerDelivery::history($request->user(), $data['item'] ?? null));
    }

    public function store(Request $request): JsonResponse
    {
        $rules = [
            'received_on' => ['nullable', 'string', 'max:20'],
            'diesel' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'docket_number' => ['nullable', 'string', 'max:50'],
            'factory_name' => ['nullable', 'string', 'max:255'],
            'receipt_photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
        ];
        foreach (array_keys(SellerDelivery::GOODS) as $key) {
            $rules[$key] = ['nullable', 'numeric', 'min:0', 'max:5000'];
        }
        $data = $request->validate($rules);

        $bags = [];
        foreach (array_keys(SellerDelivery::GOODS) as $key) {
            $bags[$key] = (float) ($data[$key] ?? 0);
        }
        $litres = (float) ($data['diesel'] ?? 0);

        if (array_sum($bags) <= 0 && $litres <= 0) {
            return $this->error('دست‌کم مقدار یکی از بارها را بنویسید.', 422);
        }

        $on = now();
        if (filled($data['received_on'] ?? null)) {
            $parsed = Jalali::parseFlexible($data['received_on']);
            if ($parsed === null) {
                throw ValidationException::withMessages([
                    'received_on' => ['تاریخ نامعتبر است. قالب درست: ۱۴۰۵/۰۹/۱۷'],
                ]);
            }
            $on = Carbon::parse($parsed);
        }

        $saved = SellerDelivery::record($request->user(), $bags, $litres, $data['docket_number'] ?? null, $on);

        // عکس رسید تحویل و نام کارخانه روی همان سندهای ورود می‌نشیند.
        $photoPath = null;
        if ($request->hasFile('receipt_photo')) {
            $file = $request->file('receipt_photo');
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            $photoPath = $file->storeAs(
                'delivery-receipts/'.CurrentBakery::id(),
                'delivery-'.Str::uuid().'.'.$ext,
                'local',
            );
        }
        if ($photoPath !== null || ! empty($data['factory_name'])) {
            Purchase::query()
                ->whereIn('id', collect($saved['purchases'])->pluck('id'))
                ->update([
                    'receipt_photo_path' => $photoPath,
                    'factory_name' => $data['factory_name'] ?? null,
                ]);
        }

        return $this->success([
            'purchase_ids' => collect($saved['purchases'])->pluck('id')->values(),
            'diesel_id' => $saved['diesel']?->id,
            'pending_count' => SellerDelivery::pendingCount(),
            'receipt_photo_path' => $photoPath,
            'factory_name' => $data['factory_name'] ?? null,
        ], 'تحویل ثبت شد. قیمت را مدیر کامل می‌کند.', 201);
    }

    public function pending(): JsonResponse
    {
        return $this->success(SellerDelivery::pending());
    }

    public function complete(Request $request): JsonResponse
    {
        $data = $request->validate([
            'purchases' => ['nullable', 'array'],
            'purchases.*.id' => ['required', 'integer', 'exists:purchases,id'],
            'purchases.*.supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'purchases.*.lines' => ['nullable', 'array'],
            'purchases.*.lines.*.id' => ['required', 'integer'],
            'purchases.*.lines.*.price_per_bag' => ['nullable', 'numeric', 'min:0'],
            'diesel' => ['nullable', 'array'],
            'diesel.*.id' => ['required', 'integer', 'exists:diesel_deliveries,id'],
            'diesel.*.amount' => ['nullable', 'numeric', 'min:0'],
            'diesel.*.docket_number' => ['nullable', 'string', 'max:50'],
        ]);

        SellerDelivery::complete($data['purchases'] ?? [], $data['diesel'] ?? []);

        return $this->success(
            ['pending_count' => SellerDelivery::pendingCount()],
            'قیمت تحویل ثبت شد.'
        );
    }
}
