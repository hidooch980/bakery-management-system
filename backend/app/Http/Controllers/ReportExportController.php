<?php

namespace App\Http\Controllers;

use App\Support\Reports\Exporter;
use App\Support\Reports\ReportCatalog;
use App\Support\Reports\ReportPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * گزارش‌ها برای پنل و اپ: فهرست، سند JSON، و خروجی اکسل و PDF.
 *
 * یک کنترلر برای هر دو، تا خروجی پنل و اپ از یک سند ساخته شود.
 */
class ReportExportController extends Controller
{
    /** فهرست گزارش‌هایی که این کاربر می‌بیند، و نوع‌های دوره. */
    public function menu(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'reports' => ReportCatalog::menuFor($request->user()),
            'kinds' => collect(ReportPeriod::KINDS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
        ]]);
    }

    public function show(Request $request, string $key): JsonResponse
    {
        abort_unless(ReportCatalog::allows($request->user(), $key), 403, 'دسترسی به این گزارش ندارید.');

        return response()->json(['data' => $this->doc($request, $key)]);
    }

    public function export(Request $request, string $key, string $format): Response
    {
        abort_unless(in_array($format, ['xlsx', 'pdf'], true), 404);
        abort_unless(ReportCatalog::allows($request->user(), $key), 403, 'دسترسی به این گزارش ندارید.');

        $doc = $this->doc($request, $key);

        if ($format === 'xlsx') {
            return response()->download(Exporter::xlsx($doc), Exporter::filename($doc, 'xlsx'), [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend();
        }

        return response(Exporter::pdf($doc), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.Exporter::filename($doc, 'pdf').'"',
        ]);
    }

    private function doc(Request $request, string $key): array
    {
        $period = ReportPeriod::fromInput($request->only(['kind', 'anchor', 'from', 'to']));
        $options = array_filter([
            'partner' => $request->integer('partner') ?: null,
            'person' => $request->integer('person') ?: null,
            'weeks' => $request->integer('weeks') ?: null,
        ]);

        return ReportCatalog::build($key, $period, $request->boolean('compare', true), $options);
    }
}
