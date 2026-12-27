<?php

namespace App\Support;

use App\Models\NotificationSetting;
use App\Models\PosDeviceReport;
use App\Models\Sale;

/**
 * مغایرت‌گیری کارتخوان نانینو با فروش ثبت‌شدهٔ فروشنده در همان شیفت.
 *
 * دستگاه مبلغ و تعداد تراکنش می‌گوید؛ ما فروش کارتخوانِ ثبت‌شدهٔ همان
 * فروشنده در همان روز را داریم. اختلاف با دلیل‌هایش نشان داده می‌شود:
 * نسیه‌ای که دستگاه ندیده، برگشتی که ثبت شده و فروش ثبت‌نشده‌ای که
 * دستگاه دیده و ما ندیده‌ایم. شیفتِ مغایرت‌دار فقط با تأیید صریح
 * مدیر بسته می‌شود.
 */
final class NaninoReconciliation
{
    public static function reconcile(PosDeviceReport $report): array
    {
        $date = $report->report_date->toDateString();
        // اگر فروشنده انتخاب نشده باشد، با کل فروش کارتی نانوایی در همان روز مقایسه می‌شود.
        $sellerId = $report->seller_id;

        $daySales = Sale::query()
            ->whereDate('created_at', $date)
            ->when($sellerId, fn ($q) => $q->where('user_id', $sellerId))
            ->get();
        $card = $daySales->where('payment_type', 'card');
        $credit = $daySales->whereIn('payment_type', Sale::DEBT_TYPES);
        $returns = Sale::query()->withVoided()
            ->whereDate('created_at', $date)
            ->when($sellerId, fn ($q) => $q->where('user_id', $sellerId))
            ->whereNotNull('voided_at')
            ->get();

        $deviceAmount = $report->device_amount !== null
            ? (float) $report->device_amount
            : PosDeviceReports::totalAmount((int) $report->bread_count);
        $recordedAmount = round((float) $card->sum('amount'), 2);
        $differenceAmount = round($deviceAmount - $recordedAmount, 2);

        $deviceCount = $report->transaction_count !== null
            ? (int) $report->transaction_count : null;
        $recordedCount = $card->count();
        $differenceCount = $deviceCount !== null
            ? $deviceCount - $recordedCount
            : (int) $report->bread_count - (int) $card->sum('bread_count');

        $creditAmount = round((float) $credit->sum('amount'), 2);
        $returnsAmount = round((float) $returns->sum('amount'), 2);
        // دستگاه بیشتر از ثبت ما دیده: آن بخش فروش ثبت‌نشده است، مگر
        // برگشتی که دستگاه شمرده و ما باطل کرده‌ایم توضیحش دهد.
        $unrecorded = $differenceAmount > 0
            ? round(max(0, $differenceAmount - $returnsAmount), 2) : 0.0;
        $unexplained = round($differenceAmount - $unrecorded
            - ($differenceAmount > 0 ? min($returnsAmount, $differenceAmount) : 0), 2);

        $tolerance = (float) (NotificationSetting::current()->card_reader_tolerance ?? 0);
        $matched = abs($differenceAmount) <= $tolerance && $differenceCount === 0;

        return [
            'report_id' => $report->id,
            'report_date' => $date,
            'seller_id' => $sellerId ? (int) $sellerId : null,
            'device_amount' => round($deviceAmount, 2),
            'device_bread_count' => (int) $report->bread_count,
            'device_transaction_count' => $deviceCount,
            'recorded_card_amount' => $recordedAmount,
            'recorded_card_bread_count' => (int) $card->sum('bread_count'),
            'recorded_card_transactions' => $recordedCount,
            'difference_amount' => $differenceAmount,
            'difference_count' => $differenceCount,
            'reason_breakdown' => [
                'credit' => ['amount' => $creditAmount, 'count' => $credit->count(),
                    'label' => 'نسیهٔ همان شیفت که دستگاه ندیده است'],
                'returns' => ['amount' => $returnsAmount, 'count' => $returns->count(),
                    'label' => 'فروش برگشت‌خوردهٔ ثبت‌شده'],
                'unrecorded' => ['amount' => $unrecorded,
                    'label' => 'فروشی که دستگاه دیده و در ثبت ما نیست'],
                'unexplained' => ['amount' => $unexplained,
                    'label' => 'بخش بی‌دلیل اختلاف'],
            ],
            'status' => $matched ? 'matched' : 'discrepant',
            'requires_manager_approval' => ! $matched && $report->approved_at === null,
            'approved_by' => $report->approved_by ? (int) $report->approved_by : null,
            'approved_at' => $report->approved_at?->toIso8601String(),
            'photo_url' => $report->photo_url,
            'currency' => Money::currency(),
        ];
    }

    /** نتیجهٔ مغایرت‌گیری روی خود گزارش می‌نشیند تا بعداً هم خوانا باشد. */
    public static function store(PosDeviceReport $report): array
    {
        $result = self::reconcile($report);
        $report->forceFill([
            'reconciliation_status' => $result['status'],
            'difference_amount' => $result['difference_amount'],
            'difference_count' => $result['difference_count'],
            'reason_breakdown' => $result['reason_breakdown'],
        ])->saveQuietly();

        return $result;
    }
}
