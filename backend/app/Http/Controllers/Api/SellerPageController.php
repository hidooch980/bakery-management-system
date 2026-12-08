<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SellerPage;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** گزارش فروشنده (طرح ۲) برای اپ مدیر؛ همان آرایه‌ای که صفحهٔ «فروشنده» پنل می‌کشد. */
class SellerPageController extends Controller
{
    use ApiResponse;

    public function show(Request $request): JsonResponse
    {
        $sellers = SellerPage::sellers();
        $id = $request->integer('seller') ?: null;
        // فقط فروشندهٔ همین نانوایی.
        $seller = $id ? $sellers->firstWhere('id', $id) : ($sellers->firstWhere('is_active', true) ?? $sellers->first());

        if ($id && ! $seller) {
            return $this->error('فروشنده پیدا نشد.', 404);
        }

        return $this->success([
            'sellers' => $sellers->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values(),
            'page' => $seller ? SellerPage::build($seller) : null,
        ]);
    }
}
