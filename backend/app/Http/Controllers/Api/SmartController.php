<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\CurrentBakery;
use App\Support\SmartOverview;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/** موج هوشمندسازی: پیش‌بینی فردا، هشدارها، پیشنهاد شیفت، گزارش مدیر. */
class SmartController extends Controller
{
    use ApiResponse;

    public function overview(): JsonResponse
    {
        // گزارش سنگین است و دقیقه‌ای یک بار تازه‌اش کافی است؛ کش
        // کوتاه‌عمر روی هاست ارزان همان کار صف را برای خواندن می‌کند.
        $data = Cache::remember(
            'smart-overview:'.CurrentBakery::id().':'.today()->toDateString(),
            60,
            fn () => SmartOverview::overview(),
        );

        return $this->success($data);
    }
}
