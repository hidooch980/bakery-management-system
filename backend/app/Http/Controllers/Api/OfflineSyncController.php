<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\AlreadyClaimedException;
use App\Http\Controllers\Controller;
use App\Jobs\RefreshReportCache;
use App\Models\OfflineSyncItem;
use App\Support\CurrentBakery;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * همگام‌سازی آفلاین: فروش و چانه و خمیری که گوشی بدون اینترنت ثبت کرده.
 *
 * هر مورد شناسه‌ای دارد که گوشی ساخته؛ همان شناسه دوباره که بیاید
 * «تکراری» جواب می‌گیرد و دوباره ثبت نمی‌شود. تعارض — چانه‌ای که
 * دیگری فروخته، خمیری که چانه‌اش ثبت شده — گزارش می‌شود و هیچ‌وقت
 * بی‌صدا روی ثبت قبلی نوشته نمی‌شود. منطق ثبت همان کنترلرهای
 * آنلاین است، تا آفلاین و آنلاین دو قانون نداشته باشند.
 */
class OfflineSyncController extends Controller
{
    use ApiResponse;

    /** نوع مورد، اجازهٔ لازم و کنترلری که ثبتش می‌کند. */
    private const TYPES = [
        'sale' => ['permission' => 'record-sale', 'controller' => SaleController::class],
        'chane' => ['permission' => 'record-chane', 'controller' => ChaneEntryController::class],
        'dough' => ['permission' => 'record-dough', 'controller' => DoughEntryController::class],
    ];

    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.uuid' => ['required', 'string', 'max:64'],
            'items.*.type' => ['required', 'string', 'max:30'],
            'items.*.payload' => ['required', 'array'],
            'items.*.created_at' => ['nullable', 'date'],
            'items.*.client_created_at' => ['nullable', 'date'],
        ], [
            'items.required' => 'فهرست موارد همگام‌سازی لازم است.',
        ]);

        $results = [];
        $createdAny = false;
        foreach ($data['items'] as $item) {
            $result = $this->one($request, $item);
            $createdAny = $createdAny || $result['status'] === 'created';
            $results[] = $result;
        }

        if ($createdAny) {
            // گزارش‌ها بعد از همگام‌سازی در صف تازه می‌شوند، نه در
            // همان درخواستی که گوشی منتظر جوابش است.
            RefreshReportCache::dispatch(CurrentBakery::id());
        }

        return $this->success(['results' => $results], 'همگام‌سازی انجام شد.');
    }

    private function one(Request $request, array $item): array
    {
        $uuid = $item['uuid'];
        $type = $item['type'];
        $payload = $item['payload'];

        $seen = OfflineSyncItem::query()->where('uuid', $uuid)->first();
        if ($seen !== null) {
            $same = $seen->type === $type
                && $this->canonicalJson($seen->payload ?? []) === $this->canonicalJson($payload);

            return [
                'uuid' => $uuid,
                'status' => $same ? 'duplicate' : 'conflict',
                'result_id' => $seen->result_id,
                'message' => $same
                    ? 'این مورد قبلاً ثبت شده است.'
                    : 'این شناسه قبلاً با محتوای دیگری ثبت شده است؛ روی آن نوشته نمی‌شود.',
            ];
        }

        if (! isset(self::TYPES[$type])) {
            return $this->record($request, $item, 'error', null,
                'نوع «'.$type.'» برای همگام‌سازی شناخته‌شده نیست.');
        }
        if (! $request->user()->can(self::TYPES[$type]['permission'])) {
            return $this->record($request, $item, 'error', null,
                'اجازهٔ ثبت این نوع را ندارید.');
        }

        // همان کنترلر آنلاین، با همان کاربر؛ قانون ثبت یکی است.
        $sub = Request::create('/api/v1/offline-sync', 'POST', $payload);
        $sub->setUserResolver(fn () => $request->user());
        $controller = app(self::TYPES[$type]['controller']);

        try {
            $response = $controller->store($sub);
        } catch (AlreadyClaimedException $e) {
            return $this->record($request, $item, 'conflict', null, $e->getMessage());
        } catch (ValidationException $e) {
            return $this->record($request, $item, 'error', null,
                collect($e->errors())->flatten()->first() ?? 'دادهٔ این مورد معتبر نیست.');
        } catch (\Throwable $e) {
            return $this->record($request, $item, 'error', null,
                'ثبت این مورد انجام نشد: '.$e->getMessage());
        }

        $body = json_decode($response->getContent(), true) ?? [];
        if ($response->getStatusCode() >= 400) {
            $status = $response->getStatusCode() === 409 ? 'conflict' : 'error';

            return $this->record($request, $item, $status, null,
                $body['message'] ?? 'ثبت این مورد انجام نشد.');
        }

        $resultId = $body['data']['entry']['id']
            ?? $body['data']['id']
            ?? $body['data']['sales'][0]['id']
            ?? null;

        return $this->record($request, $item, 'created',
            $resultId !== null ? (int) $resultId : null,
            $body['message'] ?? 'ثبت شد.');
    }

    private function record(Request $request, array $item, string $status, ?int $resultId, string $message): array
    {
        // فقط ثبت موفق قفل می‌شود؛ مورد خطادار یا متعارض را گوشی
        // می‌تواند اصلاح کند و با همان شناسه دوباره بفرستد.
        if ($status === 'created') {
            OfflineSyncItem::query()->create([
                'user_id' => $request->user()->id,
                'uuid' => $item['uuid'],
                'type' => $item['type'],
                'payload' => $item['payload'],
                'status' => $status,
                'result_id' => $resultId,
                'message' => $message,
                'client_created_at' => $item['created_at'] ?? $item['client_created_at'] ?? null,
            ]);
        }

        return [
            'uuid' => $item['uuid'],
            'status' => $status,
            'result_id' => $resultId,
            'message' => $message,
        ];
    }

    /**
     * مرتب‌سازی بازگشتی کلیدهای آرایه برای مقایسهٔ پایدار بین MariaDB و MySQL 8
     * (MySQL ستون JSON را با ترتیب کلیدهای استاندارد ذخیره می‌کند).
     */
    private function canonicalJson(mixed $value): string
    {
        return json_encode($this->sortKeysRecursively($value)) ?: '';
    }

    private function sortKeysRecursively(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($v) => $this->sortKeysRecursively($v), $value);
    }
}
