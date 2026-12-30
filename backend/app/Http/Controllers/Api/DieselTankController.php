<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DieselTankReading;
use App\Support\AppCalendar;
use App\Support\DieselLedger;
use App\Support\Jalali;
use App\Support\Reports\Fa;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «باک گازوئیل»: برآورد سیستم در برابر سطح واقعی باک.
 *
 * برآوردِ منفی یعنی عدد سیستم با باک واقعی نمی‌خواند؛ هیچ‌جا به‌عنوان
 * سطح واقعی نشان داده نمی‌شود. با ثبت سطح واقعی، برآورد از آن لحظه مبنا
 * می‌گیرد و هیچ تحویل یا خمیری بازنویسی نمی‌شود.
 */
class DieselTankController extends Controller
{
    use ApiResponse;

    public function show(): JsonResponse
    {
        return $this->success(self::state());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'litres' => ['required', 'numeric', 'min:0', 'max:100000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $now = now();
        DieselTankReading::create([
            'user_id' => $request->user()->id,
            'litres' => round((float) $data['litres'], 2),
            'estimated_litres' => DieselLedger::tankAt($now),
            'measured_at' => $now,
            'note' => $data['note'] ?? null,
        ]);

        return $this->success(self::state(), 'سطح واقعی باک ثبت شد.', 201);
    }

    /** @return array<string, mixed> */
    public static function state(): array
    {
        $neg = DieselLedger::negativeSince();
        $litres = $neg['litres'];
        $last = DieselLedger::lastReading(now()->addSecond());

        return [
            'estimate_litres' => max(0.0, $litres),
            'estimate_display' => $litres < 0 ? 'نامشخص — سطح واقعی ثبت شود' : Fa::number($litres, 1).' لیتر',
            'is_negative' => $litres < 0,
            'negative_since' => $neg['since'] ? (string) Jalali::format($neg['since'], 'F') : null,
            'last_reading' => $last ? [
                'litres' => (float) $last->litres,
                'litres_display' => Fa::number((float) $last->litres, 1).' لیتر',
                'date' => Fa::digits((string) AppCalendar::date($last->measured_at)),
            ] : null,
            'note' => 'برآورد منفی یعنی عدد سیستم با باک واقعی نمی‌خواند. سطح واقعی، مبنا را درست می‌کند.',
        ];
    }
}
