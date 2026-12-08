<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\OwnerHome;
use Illuminate\Http\JsonResponse;

/**
 * خانهٔ مدیر برای اپ: همان آرایه‌ای که داشبورد پنل می‌کشد.
 * فقط خواندنی است و فقط مدیر (نقش admin) آن را می‌بیند.
 */
class OwnerHomeController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => OwnerHome::build(),
        ]);
    }
}
