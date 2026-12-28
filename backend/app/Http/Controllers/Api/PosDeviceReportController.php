<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PosDeviceReport;
use App\Models\Sale;
use App\Support\CurrentBakery;
use App\Support\Money;
use App\Support\NaninoReconciliation;
use App\Support\PosDeviceReports;
use App\Support\PosPhotoOcr;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * گزارش روز قبل دستگاه کارتخوان («گزارش از سامانه»).
 *
 * فروشنده هر صبح عکس صفحهٔ دستگاه، تعداد نان تافتون و مبلغ خیرات را
 * می‌فرستد؛ مدیر هر روز آن را کنار نان کارتخوانِ ثبت‌شدهٔ ما می‌بیند.
 * همهٔ مبلغ‌های ورودی و خروجی این کنترلر به تومان‌اند (واحد ذخیره).
 */
class PosDeviceReportController extends Controller
{
    use ApiResponse;

    /** تاریخ‌های ثبت‌شدهٔ چند روز اخیر برای «ارسال چندتایی» (حدود دو ماه). */
    public const SUBMITTED_DATES_DAYS = 62;

    /** روز هدف و اینکه گزارشش آمده یا نه. نان کارتخوانِ ثبت ما اینجا نمی‌آید. */
    public function status(): JsonResponse
    {
        $target = PosDeviceReports::targetDate();
        $report = PosDeviceReport::query()->whereDate('report_date', $target->toDateString())->first();

        // خیرات چند روز اخیر، تا اپ جمع ۵ روزه را برای هر تاریخ زنده حساب کند.
        $recent = PosDeviceReport::query()
            ->whereDate('report_date', '>=', $target->copy()->subDays(14)->toDateString())
            ->orderBy('report_date')
            ->get(['report_date', 'charity_amount'])
            ->map(fn ($r) => ['report_date' => $r->report_date->toDateString(), 'charity_amount' => (int) $r->charity_amount])
            ->values();

        return $this->success([
            'target_date' => $target->toDateString(),
            'submitted' => $report !== null,
            'report' => $report ? PosDeviceReports::sellerJson($report) : null,
            'bread_price' => PosDeviceReports::breadPrice(),
            'recent_charity' => $recent,
            // برای «ارسال چندتایی»: فقط تاریخ‌هایی که گزارش دارند، بدون هیچ عددی از ثبت ما.
            'submitted_dates' => PosDeviceReport::query()
                ->whereDate('report_date', '>=', $target->copy()->subDays(self::SUBMITTED_DATES_DAYS)->toDateString())
                ->orderBy('report_date')
                ->pluck('report_date')
                ->map(fn ($d) => $d->toDateString())
                ->values(),
            'currency' => Money::currency(),
        ]);
    }

    /** خواندن خودکار تاریخ، تعداد نان و خیرات از روی عکس صفحهٔ دستگاه. */
    public function parsePhoto(Request $request): JsonResponse
    {
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
        ], [
            'photo.required' => 'عکس صفحهٔ «گزارش از سامانه» لازم است.',
        ]);

        return $this->success(PosPhotoOcr::parse($request->file('photo')));
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['report_date' => ['required', 'date', 'before:today']]);
        $date = Carbon::parse($request->input('report_date'))->toDateString();
        $existing = PosDeviceReport::query()->whereDate('report_date', $date)->first();

        $data = $request->validate([
            'report_date' => ['required', 'date', 'before:today'],
            'bread_count' => ['required', 'integer', 'min:0', 'max:50000'],
            'charity_amount' => ['nullable', 'integer', 'min:0'],
            // مبلغ و تعداد تراکنش خود دستگاه، از عکس یا اصلاح دستی.
            'device_amount' => ['nullable', 'numeric', 'min:0'],
            'transaction_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'seller_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('bakery_id', CurrentBakery::id())],
            'photo' => [$existing ? 'nullable' : 'required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'photo.required' => 'عکس صفحهٔ «گزارش از سامانه» لازم است.',
            'report_date.before' => 'گزارش فقط برای روزهای گذشته فرستاده می‌شود.',
        ]);

        $bakeryId = CurrentBakery::id();
        $oldPhoto = null;
        $report = $existing ?? new PosDeviceReport(['bakery_id' => $bakeryId, 'report_date' => $date]);

        if ($request->hasFile('photo')) {
            $file = $request->file('photo');
            $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
            $path = $file->storeAs('pos-device-reports/'.$bakeryId, $date.'-'.Str::uuid().'.'.$ext, 'local');
            $oldPhoto = $existing?->photo_path;
            $report->photo_path = $path;
        }

        $report->fill([
            'device_amount' => isset($data['device_amount']) ? (float) $data['device_amount'] : $report->device_amount,
            'transaction_count' => $data['transaction_count'] ?? $report->transaction_count,
            'seller_id' => $request->has('seller_id') ? ($data['seller_id'] ?? null) : $report->seller_id,
            'bread_count' => (int) $data['bread_count'],
            'charity_amount' => (int) ($data['charity_amount'] ?? 0),
            'note' => $data['note'] ?? null,
            'submitted_by' => $request->user()->id,
            'submitted_at' => now(),
            // هر ویرایش، تأیید قبلی مدیر را باطل می‌کند تا گزارش
            // تغییرکرده همچنان «تأییدشده» نماند.
            'approved_by' => null,
            'approved_at' => null,
        ])->save();

        if ($oldPhoto && $oldPhoto !== $report->photo_path) {
            Storage::disk('local')->delete($oldPhoto);
        }

        $reconciliation = NaninoReconciliation::store($report->refresh());

        return $this->success(
            PosDeviceReports::sellerJson($report->refresh()) + ['reconciliation' => $reconciliation],
            'گزارش دستگاه ثبت شد.',
            $existing ? 200 : 201,
        );
    }

    /** عکس خصوصی؛ فقط برای همان نانوایی. */
    public function photo(int $posDeviceReport): StreamedResponse|JsonResponse
    {
        $report = PosDeviceReport::query()->acrossBakeries()->findOrFail($posDeviceReport);
        if ((int) $report->bakery_id !== (int) CurrentBakery::id()) {
            return $this->error('به این گزارش دسترسی ندارید.', 403);
        }

        $disk = Storage::disk('local');
        // عکس بعد از ۳ ماه پاک می‌شود؛ عددها می‌مانند.
        if ($report->photo_path === null || ! $disk->exists($report->photo_path)) {
            return $this->error('عکس پیدا نشد.', 404);
        }

        return $disk->response($report->photo_path, null, [
            'Content-Type' => $disk->mimeType($report->photo_path) ?: 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** مغایرت‌گیری یک گزارش با فروش کارتخوانِ همان شیفت. */
    public function reconciliation(PosDeviceReport $posDeviceReport): JsonResponse
    {
        return $this->success(NaninoReconciliation::store($posDeviceReport));
    }

    /** تأیید مدیر برای بستن شیفت مغایرت‌دار. */
    public function approve(Request $request, PosDeviceReport $posDeviceReport): JsonResponse
    {
        $result = NaninoReconciliation::store($posDeviceReport);
        $posDeviceReport->forceFill([
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'reconciliation_status' => $result['status'] === 'matched' ? 'matched' : 'approved',
        ])->saveQuietly();

        return $this->success(
            NaninoReconciliation::reconcile($posDeviceReport->refresh()),
            'مغایرت این شیفت با تأیید مدیر بسته شد.',
        );
    }

    /** مقایسهٔ روزانهٔ گزارش دستگاه با نان کارتخوانِ ثبت ما، برای مدیر. */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'seller_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('bakery_id', CurrentBakery::id())],
        ]);

        $to = $request->filled('to') ? Carbon::parse($request->input('to'))->startOfDay() : PosDeviceReports::targetDate();
        $from = $request->filled('from') ? Carbon::parse($request->input('from'))->startOfDay() : $to->copy()->subDays(13);
        if ($from->diffInDays($to) > 120) {
            $from = $to->copy()->subDays(120);
        }

        $reports = PosDeviceReport::query()
            ->whereBetween('report_date', [$from->toDateString(), $to->toDateString()])
            ->get()->keyBy(fn ($r) => $r->report_date->toDateString());
        $card = PosDeviceReports::cardBreadByDay($from, $to);
        $chane = PosDeviceReports::chaneByDay($from, $to);

        $days = [];
        $sum = ['bread' => 0, 'payout' => 0.0, 'charity' => 0, 'bad' => 0, 'over' => 0];
        for ($d = $to->copy(); $d->gte($from); $d->subDay()) {
            $key = $d->toDateString();
            $recorded = $card[$key] ?? 0;
            $chaneCount = $chane[$key] ?? 0;
            $r = $reports[$key] ?? null;
            if ($r === null && $recorded === 0) {
                continue; // روز بی‌فروش و بی‌گزارش: احتمالاً بسته بوده.
            }
            if ($r === null) {
                $sum['bad']++;
                $days[] = [
                    'report_date' => $key, 'status' => 'missing', 'id' => null,
                    'bread_count' => null, 'card_bread_count' => $recorded, 'chane_count' => $chaneCount,
                    'over_chane' => false, 'diff' => null,
                    'total_amount' => null, 'charity_amount' => null, 'baker_payout' => null,
                    'photo_url' => null, 'note' => null, 'submitted_at' => null,
                ];

                continue;
            }
            $bread = (int) $r->bread_count;
            $charity = (int) $r->charity_amount;
            $payout = PosDeviceReports::bakerPayout($bread, $charity);
            $diff = $bread - $recorded;
            $sum['bread'] += $bread;
            $sum['payout'] += $payout;
            $sum['charity'] += $charity;
            $sum['bad'] += $diff === 0 ? 0 : 1;
            $sum['over'] += $bread > $chaneCount ? 1 : 0;
            $days[] = [
                'report_date' => $key,
                'status' => $diff === 0 ? 'matched' : 'mismatch',
                'id' => $r->id,
                'bread_count' => $bread,
                'card_bread_count' => $recorded,
                // کل چانهٔ ثبت‌شدهٔ همان روز؛ نان دستگاه بیشتر از آن یعنی چیزی جا افتاده.
                'chane_count' => $chaneCount,
                'over_chane' => $bread > $chaneCount,
                'diff' => $diff,
                'total_amount' => PosDeviceReports::totalAmount($bread),
                'charity_amount' => $charity,
                'baker_payout' => $payout,
                'photo_url' => $r->photo_url,
                'note' => $r->note,
                'submitted_at' => $r->submitted_at?->toIso8601String(),
                'device_amount' => $r->device_amount !== null ? (float) $r->device_amount : null,
                'transaction_count' => $r->transaction_count,
                'reconciliation_status' => $r->reconciliation_status,
                'difference_amount' => $r->difference_amount !== null ? (float) $r->difference_amount : null,
                'difference_count' => $r->difference_count,
                'reason_breakdown' => $r->reason_breakdown,
                'approved_at' => $r->approved_at?->toIso8601String(),
            ];
        }

        $windowFrom = $to->copy()->subDays(PosDeviceReports::CHARITY_WINDOW_DAYS - 1)->toDateString();
        $last5 = (int) PosDeviceReport::query()
            ->whereBetween('report_date', [$windowFrom, $to->toDateString()])
            ->sum('charity_amount');

        $sellerId = $request->filled('seller_id') ? (int) $request->input('seller_id') : null;
        $cardSales = Sale::query()
            ->where('payment_type', 'card')
            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->when($sellerId !== null, fn ($q) => $q->where('user_id', $sellerId))
            ->get(['amount', 'bread_count']);

        return $this->success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'bread_price' => PosDeviceReports::breadPrice(),
            'currency' => Money::currency(),
            'recorded_card_summary' => [
                'seller_id' => $sellerId,
                'amount' => round((float) $cardSales->sum('amount'), 2),
                'bread_count' => (int) $cardSales->sum('bread_count'),
                'transactions' => $cardSales->count(),
            ],
            'days' => $days,
            'summary' => [
                'total_device_bread' => $sum['bread'],
                'total_baker_payout' => round($sum['payout'], 2),
                'total_charity_amount' => $sum['charity'],
                'last_5_days_charity_amount' => $last5,
                'missing_or_mismatch_days' => $sum['bad'],
                'over_chane_days' => $sum['over'],
            ],
        ]);
    }
}
