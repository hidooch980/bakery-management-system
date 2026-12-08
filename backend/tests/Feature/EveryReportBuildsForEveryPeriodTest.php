<?php

namespace Tests\Feature;

use App\Support\Reports\ReportCatalog;
use App\Support\Reports\ReportPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BakesAReportMonth;
use Tests\TestCase;

/**
 * هر گزارش برای هر نوع دوره ساخته می‌شود و فقط ارقام فارسی نشان می‌دهد.
 */
class EveryReportBuildsForEveryPeriodTest extends TestCase
{
    use BakesAReportMonth;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bakeAMonth();
        $this->actingAs($this->owner);
    }

    public function test_هر_گزارش_برای_روز_هفته_ماه_سهمیه_و_بازهٔ_دلخواه_ساخته_می‌شود(): void
    {
        $periods = [
            ReportPeriod::of(ReportPeriod::DAY, today()->subDay()),
            ReportPeriod::of(ReportPeriod::WEEK),
            ReportPeriod::of(ReportPeriod::MONTH),
            ReportPeriod::of(ReportPeriod::QUOTA),
            ReportPeriod::custom(today()->subDays(100), today()),
        ];

        foreach (array_keys(ReportCatalog::ALL) as $key) {
            foreach ($periods as $period) {
                $doc = ReportCatalog::build($key, $period, true, []);

                $this->assertSame($key, $doc['key']);
                $this->assertNotEmpty($doc['sections'], "$key / {$period->kind} بخشی ندارد");

                $texts = collect($doc['kpis'])->pluck('value')
                    ->merge(collect($doc['sections'])->flatMap(fn ($s) => collect($s['rows'])->flatten(1)->pluck('text')));
                foreach ($texts as $text) {
                    $this->assertDoesNotMatchRegularExpression('/[0-9]/', (string) $text, "$key / {$period->kind}: رقم لاتین در «{$text}»");
                }
            }
        }
    }
}
