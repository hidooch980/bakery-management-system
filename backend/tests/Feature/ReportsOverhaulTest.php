<?php

namespace Tests\Feature;

use App\Models\BaleSetting;
use App\Models\Expense;
use App\Support\BaleReport;
use App\Support\Jalali;
use App\Support\ManagerAlert;
use App\Support\Reports\Figures;
use App\Support\Reports\ReportCatalog;
use App\Support\Reports\ReportPeriod;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BakesAReportMonth;
use Tests\TestCase;

/**
 * بازطراحی گزارش‌ها: دورهٔ مشترک، ارقام هر گزارش، خروجی پنل و اپ، و بلهٔ شبانه.
 *
 * هیچ پیامی واقعاً فرستاده نمی‌شود: ManagerAlert و Http ساختگی‌اند.
 */
class ReportsOverhaulTest extends TestCase
{
    use BakesAReportMonth;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        ManagerAlert::fake();
        $this->bakeAMonth();
    }

    private function cells(array $doc): string
    {
        return json_encode($doc, JSON_UNESCAPED_UNICODE);
    }

    private function section(array $doc, string $title): array
    {
        $section = collect($doc['sections'])->first(fn ($s) => str_starts_with($s['title'], $title));
        $this->assertNotNull($section, "بخش «{$title}» نیست");

        return $section;
    }

    // --- دوره ---

    public function test_هفته_از_شنبه_شروع_و_به_جمعه_ختم_می‌شود_و_قبلی_هفت_روز_عقب‌تر_است(): void
    {
        $week = ReportPeriod::of(ReportPeriod::WEEK, Carbon::parse('2026-11-20')); // جمعه

        $this->assertSame('2026-11-14', $week->from->toDateString());
        $this->assertTrue($week->from->isSaturday());
        $this->assertSame('2026-11-20', $week->to->toDateString());
        $this->assertSame('2026-11-07', $week->previous()->from->toDateString());
        $this->assertSame('2026-11-21', $week->next()->from->toDateString());
    }

    public function test_ماه_شمسی_و_دورهٔ_سهمیه_و_بازهٔ_دلخواه_قبلی_درست_دارند(): void
    {
        $day = Carbon::parse('2026-11-20');

        $month = ReportPeriod::of(ReportPeriod::MONTH, $day);
        [$from, $to] = Jalali::monthRangeFor($day);
        $this->assertSame($from->toDateString(), $month->from->toDateString());
        $this->assertSame($to->toDateString(), $month->to->toDateString());
        $this->assertSame($from->copy()->subDay()->toDateString(), $month->previous()->to->toDateString());

        $quota = ReportPeriod::of(ReportPeriod::QUOTA, $day);
        [$qf, $qt] = Jalali::quotaPeriodFor($day);
        $this->assertSame($qf->toDateString(), $quota->from->toDateString());
        $this->assertSame($qt->toDateString(), $quota->to->toDateString());

        $custom = ReportPeriod::custom(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'));
        $this->assertSame('2026-10-22', $custom->previous()->from->toDateString());
        $this->assertSame('2026-10-31', $custom->previous()->to->toDateString());
        $this->assertSame(10, $custom->days());
    }

    public function test_دوره_از_ورودی_شمسی_ساخته_می‌شود_و_ورودی_بد_به_دورهٔ_سهمیه_برمی‌گردد(): void
    {
        $p = ReportPeriod::fromInput(['kind' => 'custom', 'from' => '1405/08/01', 'to' => '1405/08/10']);
        $this->assertSame('custom', $p->kind);
        $this->assertSame(Jalali::parse('1405/08/01')->toDateString(), $p->from->toDateString());

        $this->assertSame('quota', ReportPeriod::fromInput(['kind' => 'nonsense'])->kind);
        $this->assertDoesNotMatchRegularExpression('/[0-9]/', $p->label());
    }

    // --- ارقام ---

    public function test_برداشت_مالک_جدا_نشان_داده_می‌شود_و_از_سود_کم_نمی‌شود(): void
    {
        $before = Figures::money(today()->startOfDay(), today()->endOfDay());
        Expense::create(['title' => 'برداشت', 'category' => Expense::OWNER_DRAWING, 'amount' => 5_000_000, 'spent_on' => today()->toDateString()]);
        $after = Figures::money(today()->startOfDay(), today()->endOfDay());

        $this->assertEqualsWithDelta($before['profit'], $after['profit'], 0.01);
        $this->assertEqualsWithDelta($before['expenses'], $after['expenses'], 0.01);
        $this->assertEqualsWithDelta(5_000_000, $after['owner_drawing'], 0.01);
        $this->assertSame('برداشت مالک', Expense::CATEGORIES[Expense::OWNER_DRAWING]);
    }

    public function test_ردیف‌های_سایر_دست‌نخورده_برای_بازبینی_فهرست_می‌شوند(): void
    {
        $doc = ReportCatalog::build('expenses', ReportPeriod::of(ReportPeriod::QUOTA), true);

        $this->assertStringContainsString('خودم', $this->cells($this->section($doc, 'ردیف‌های «سایر»')));
        $this->assertSame(1, Expense::where('category', 'other')->count());
    }

    public function test_خلاصه_سود_را_با_حقوق_پرداختی_و_حقوق_همان_دوره_هر_دو_نشان_می‌دهد(): void
    {
        $doc = ReportCatalog::build('summary', ReportPeriod::of(ReportPeriod::QUOTA), true);

        $rows = $this->section($doc, 'سود با دو مبنای حقوق')['rows'];
        $this->assertCount(3, $rows);
        $this->assertStringContainsString('مالک', $this->cells($rows));
    }

    public function test_دورهٔ_ده‌روزه‌ای_که_رقم_سامانه_ندارد_با_رنگ_قرمز_علامت_می‌خورد(): void
    {
        $doc = ReportCatalog::build('card-system', ReportPeriod::of(ReportPeriod::MONTH), true);

        $this->assertStringContainsString('رقم سامانه وارد نشده', $this->cells($doc['notes']));
        $this->assertStringContainsString('"tone":"neg"', $this->cells($this->section($doc, 'سهمیه')));
    }

    public function test_اصلاح_شمارش_انبار_جدا_از_گردش_می‌آید(): void
    {
        $doc = ReportCatalog::build('warehouse', ReportPeriod::of(ReportPeriod::QUOTA), true);

        $this->assertCount(1, $this->section($doc, 'اصلاح‌های شمارش انبار')['rows']);
        $this->assertStringContainsString('بدون اصلاح شمارش', $this->section($doc, 'گردش انبار')['title']);
    }

    public function test_کارکنان_مالک_را_جدا_از_جمع_و_مساعده_را_به_نام_نشان_می‌دهد(): void
    {
        $doc = ReportCatalog::build('staff', ReportPeriod::of(ReportPeriod::QUOTA), true);

        $people = $this->cells($this->section($doc, 'هر نفر')['rows']);
        $this->assertStringNotContainsString('مالک نانوایی', $people);
        $this->assertStringContainsString('چانه‌گیر آزمون', $people);
        $this->assertStringContainsString('مالک نانوایی', $this->cells($this->section($doc, 'مالک')));
    }

    public function test_پیش‌بینی_پول_قسط_وام_را_حساب_می‌کند_و_شمارهٔ_حساب_را_می‌پوشاند(): void
    {
        $doc = ReportCatalog::build('cashflow', ReportPeriod::of(ReportPeriod::QUOTA), true);

        $this->assertStringContainsString('وام آزمون', $this->cells($this->section($doc, 'بدهی‌ها')));
        $json = $this->cells($doc);
        $this->assertStringNotContainsString('0123456789012', $json);
        $this->assertStringNotContainsString('۰۱۲۳۴۵۶۷۸۹۰۱۲', $json);
        $this->assertStringContainsString('****', $this->cells($this->section($doc, 'حساب‌ها')));
    }

    public function test_صورت‌حساب_همکار_در_بازه_مانده_دارد_و_تلفن_پوشیده_است(): void
    {
        $doc = ReportCatalog::build('partners', ReportPeriod::of(ReportPeriod::QUOTA), true, ['partner' => $this->partner->id]);

        $statement = $this->section($doc, 'صورت‌حساب');
        $this->assertStringContainsString('۰۹*******۶۷', $statement['title']);
        $this->assertStringNotContainsString('09151234567', $this->cells($doc));
        $this->assertStringNotContainsString('۰۹۱۵۱۲۳۴۵۶۷', $this->cells($doc));
    }

    // --- پنل و اپ ---

    public function test_اپ_فهرست_و_سند_گزارش_را_می‌گیرد_و_فروشنده_به_گزارش_مالی_راه_ندارد(): void
    {
        $this->actingAs($this->owner, 'sanctum')->getJson('/api/v1/reports/v2')
            ->assertOk()->assertJsonCount(count(ReportCatalog::ALL), 'data.reports')
            ->assertJsonPath('data.kinds.0.key', 'day');

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/reports/v2/summary?kind=week&anchor='.today()->toDateString())
            ->assertOk()->assertJsonPath('data.key', 'summary')->assertJsonPath('data.period.kind', 'week');

        $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/reports/v2/summary')->assertForbidden();
        $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/reports/v2/summary/export/pdf')->assertForbidden();
    }

    public function test_خروجی_اکسل_و_پی‌دی‌اف_از_اپ_و_پنل_دانلود_می‌شود(): void
    {
        $xlsx = $this->actingAs($this->owner, 'sanctum')->get('/api/v1/reports/v2/expenses/export/xlsx?kind=month');
        $xlsx->assertOk();
        $this->assertStringContainsString('spreadsheetml', $xlsx->headers->get('Content-Type'));

        $pdf = $this->actingAs($this->owner, 'sanctum')->get('/api/v1/reports/v2/staff/export/pdf?kind=quota');
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->actingAs($this->owner, 'web')->get('/admin/reports-export/summary/xlsx?kind=day')->assertOk();
        $this->actingAs($this->owner, 'web')->get('/admin/reports-export/summary/doc')->assertNotFound();
    }

    public function test_هر_صفحهٔ_گزارش_در_پنل_باز_می‌شود(): void
    {
        foreach (array_keys(ReportCatalog::ALL) as $key) {
            $this->actingAs($this->owner)->get('/admin/reports/'.$key)
                ->assertOk()->assertSee('rpt-controls', false);
        }

        $this->actingAs($this->owner)->get('/admin/reports/summary?kind=custom&from=1405/08/01&to=1405/08/10')
            ->assertOk()->assertSee('۱۴۰۵/۰۸/۰۱');
    }

    // --- بله ---

    public function test_گزارش_شبانهٔ_بله_رقم_فارسی_ریال_و_غایبان_را_به_نام_دارد(): void
    {
        $text = BaleReport::nightly(now());

        $this->assertDoesNotMatchRegularExpression('/[0-9]/', $text);
        $this->assertStringContainsString('بدون ثبت حضور', $text);
        $this->assertStringContainsString('چانه‌گیر آزمون', $text);
        $this->assertStringContainsString('فروشندهٔ آزمون — ورود ۰۷:۲۰', $text);
        $this->assertStringContainsString('سود تقریبی روز', $text);
        $this->assertStringContainsString('کارتخوان', $text);
    }

    public function test_گزارش_دیروز_ریال_ده‌برابر_و_بازده_و_کسری_دارد(): void
    {
        $text = BaleReport::nightly(now()->subDay());

        // ۸٬۰۰۰٬۰۰۰ تومان کارتخوان = ۸۰٬۰۰۰٬۰۰۰ ریال
        $this->assertStringContainsString('۸۰،۰۰۰،۰۰۰ ریال', $text);
        $this->assertStringContainsString('چانه: ۹۰۰ از ۱۲', $text);
        $this->assertStringContainsString('کسری: ۲۰ نان', $text);
    }

    public function test_گزارش_هفتگی_و_ماهانه_با_دورهٔ_قبل_مقایسه_و_خط_کارکنان_دارند(): void
    {
        foreach (['weekly', 'monthly'] as $kind) {
            $text = BaleReport::period($kind, now());
            $this->assertDoesNotMatchRegularExpression('/[0-9]/', $text);
            $this->assertStringContainsString('سود', $text);
            $this->assertStringContainsString('👥 کارکنان', $text);
            $this->assertStringContainsString('قبل:', $text);
        }
    }

    public function test_کلید_ارسال_زمان‌بندی‌شده_خاموش_است_و_تا_روشن_نشود_چیزی_نمی‌رود(): void
    {
        $this->assertFalse(BaleSetting::current()->scheduled_reports_enabled);

        $this->artisan('reports:bale', ['kind' => 'nightly', '--scheduled' => true])
            ->expectsOutputToContain('switch off')->assertSuccessful();
        $this->assertSame([], ManagerAlert::sent());

        BaleSetting::current()->update(['scheduled_reports_enabled' => true]);
        $this->artisan('reports:bale', ['kind' => 'nightly', '--scheduled' => true])->assertSuccessful();
        $this->assertCount(1, ManagerAlert::sent());
    }

    public function test_زمان‌بندی_هر_سه_گزارش_فقط_با_گزینهٔ_scheduled_ثبت_شده_است(): void
    {
        $commands = collect(app(Schedule::class)->events())->pluck('command')->filter(fn ($c) => str_contains((string) $c, 'reports:bale'));

        $this->assertCount(3, $commands);
        foreach ($commands as $command) {
            $this->assertStringContainsString('--scheduled', $command);
        }
    }

    public function test_نانوایی_بی‌ثبت_گزارش_نمی‌گیرد(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-02-10 23:00'));

        $this->artisan('reports:bale', ['kind' => 'nightly'])
            ->expectsOutputToContain('nothing recorded')->assertSuccessful();
        $this->assertSame([], ManagerAlert::sent());
    }
}
