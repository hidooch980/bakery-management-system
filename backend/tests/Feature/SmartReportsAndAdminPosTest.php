<?php

namespace Tests\Feature;

use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Loan;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\WorkStart;
use App\Support\ManagerAlert;
use App\Support\Reports\CashFlowReport;
use App\Support\Reports\ReportPeriod;
use App\Support\Reports\StaffReport;
use App\Support\Reports\SummaryReport;
use App\Support\Reports\WarehouseReport;
use App\Support\Reports\YieldReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BakesAReportMonth;
use Tests\TestCase;

/**
 * آزمون نسخهٔ ۵.۵۵.۱۳: تحلیل هوشمند گزارش‌ها، گازوئیل به ازای هر کیسه آرد،
 * جمع‌بندی طلب/بدهی/وام‌ها و ثبت گزارش کارتخوان توسط مدیر.
 */
class SmartReportsAndAdminPosTest extends TestCase
{
    use BakesAReportMonth;
    use RefreshDatabase;

    private ReportPeriod $period;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        ManagerAlert::fake();
        Storage::fake('local');
        $this->bakeAMonth();
        $this->period = ReportPeriod::of(ReportPeriod::MONTH);
    }

    public function test_خلاصهٔ_دوره_تحلیل_هوشمند_و_بخش_طلب_و_بدهی_و_وام‌ها_را_دارد(): void
    {
        // هزینهٔ «سایر» بزرگ برای تحریک هشدار دسته‌بندی و رشد هزینه نسبت به دورهٔ قبل.
        Expense::create([
            'title' => 'هزینهٔ متفرقهٔ بزرگ',
            'category' => 'other',
            'amount' => 50000000,
            'spent_on' => $this->period->from->copy()->addDays(2)->toDateString(),
            'user_id' => $this->owner->id,
        ]);

        // یک تأمین‌کننده با خرید پرداخت‌نشده و یک وام فعال.
        $supplier = Supplier::create(['name' => 'تأمین‌کنندهٔ تست']);
        Purchase::create([
            'supplier_id' => $supplier->id,
            'user_id' => $this->owner->id,
            'purchased_on' => $this->period->from->copy()->addDays(3)->toDateString(),
            'total_amount' => 12000000,
            'paid_amount' => 2000000,
            'payment_method' => 'credit',
        ]);
        Loan::create([
            'title' => 'وام بانک تست',
            'lender' => 'بانک سپه',
            'principal' => 30000000,
            'instalment_amount' => 5000000,
            'instalments_paid' => 1,
            'first_due_on' => $this->period->from->copy()->toDateString(),
        ]);

        // دورهٔ جاری برای فعال شدن میانگین روزانه و پیش‌بینی پایان دوره.
        $this->travelTo($this->period->from->copy()->addDays(5)->setHour(12));

        $doc = SummaryReport::build($this->period, true);
        $notesText = collect($doc['notes'])->pluck('text')->implode("\n");

        $this->assertStringContainsString('تحلیل هوشمند:', $notesText);
        $this->assertStringContainsString('بیشترین رشد هزینه', $notesText);
        $this->assertStringContainsString('هشدار دسته‌بندی:', $notesText);
        $this->assertStringContainsString('میانگین روزانه', $notesText);
        $this->assertStringContainsString('پیش‌بینی پایان دوره', $notesText);

        $posSection = collect($doc['sections'])->first(
            fn ($s) => str_starts_with($s['title'], 'طلب، بدهی و وام‌ها')
        );
        $this->assertNotNull($posSection, 'بخش طلب، بدهی و وام‌ها در گزارش خلاصه وجود ندارد');
        $rowLabels = collect($posSection['rows'])->map(fn ($r) => $r[0]['text'])->all();
        $this->assertSame(['طلب از مشتریان', 'بدهی به تأمین‌کنندگان', 'ماندهٔ وام‌ها'], $rowLabels);
        $this->assertSame('خالص طلب و تعهدات', $posSection['foot'][0]['text']);
    }

    public function test_گزارش_انبار_مصرف_گازوئیل_به_ازای_هر_کیسه_و_هشدار_کمبود_دارد(): void
    {
        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
        $flour->update(['low_threshold' => 999999]);

        $doc = WarehouseReport::build($this->period, false);

        $notesText = collect($doc['notes'])->pluck('text')->implode("\n");
        $this->assertStringContainsString('هشدار کمبود موجودی:', $notesText);

        $dieselSection = collect($doc['sections'])->first(
            fn ($s) => str_starts_with($s['title'], 'گازوئیل')
        );
        $this->assertNotNull($dieselSection, 'بخش گازوئیل در گزارش انبار نیست');
        $dieselLabels = collect($dieselSection['rows'])->map(fn ($r) => $r[0]['text'])->all();
        $this->assertContains('مصرف گازوئیل به ازای هر کیسه آرد', $dieselLabels);

        $kpiLabels = collect($doc['kpis'])->pluck('label')->all();
        $this->assertContains('گازوئیل به ازای هر کیسه آرد', $kpiLabels);
    }

    public function test_گزارش_بازده_افت_چانه_نسبت_به_فرمول_را_هشدار_می‌دهد(): void
    {
        // یک دسته خمیر بزرگ با چانهٔ خیلی کم تا نسبت بازده زیر ۹۰٪ بیاید.
        $day = $this->period->from->copy()->addDays(4)->setHour(9);
        $dough = DoughEntry::create(['user_id' => $this->owner->id, 'bag_count' => 20]);
        $dough->forceFill(['created_at' => $day])->saveQuietly();
        $chane = ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => $this->owner->id,
            'chane_count' => 200,
            'normal_weight_kg' => 0,
            'nanino_weight_kg' => 0,
            'spray_flour_kg' => 0,
            'status' => 'sold',
        ]);
        $chane->forceFill(['created_at' => $day])->saveQuietly();

        $doc = YieldReport::build($this->period, false);
        $notesText = collect($doc['notes'])->pluck('text')->implode("\n");
        $this->assertStringContainsString('افت بازده', $notesText);
    }

    public function test_گزارش_کارکنان_و_جریان_نقد_یادداشت_هوشمند_می‌دهند(): void
    {
        WorkStart::create([
            'user_id' => $this->seller->id,
            'date' => $this->period->from->copy()->addDay()->toDateString(),
            'type' => WorkStart::CHANE,
            'started_at' => $this->period->from->copy()->addDay()->setTime(6, 30),
            'is_late' => true,
            'late_minutes' => 30,
        ]);

        $staffDoc = StaffReport::build($this->period, false);
        $staffNotes = collect($staffDoc['notes'])->pluck('text')->implode("\n");
        $this->assertStringContainsString('تحلیل هوشمند کارکنان:', $staffNotes);

        // قسط وام سنگین تا موجودی پیش‌بینی‌شدهٔ نقدینگی منفی شود.
        Loan::create([
            'title' => 'وام سنگین تست',
            'lender' => 'بانک سپه',
            'principal' => 900000000,
            'instalment_amount' => 900000000,
            'instalments_paid' => 0,
            'first_due_on' => today()->toDateString(),
        ]);

        $cashDoc = CashFlowReport::build($this->period, false, ['weeks' => 4]);
        $cashNotes = collect($cashDoc['notes'])->pluck('text')->implode("\n");
        $this->assertStringContainsString('هشدار نقدینگی:', $cashNotes);
    }

    public function test_مدیر_می‌تواند_گزارش_کارتخوان_و_عکس_آن_را_ثبت_و_ویرایش_کند(): void
    {
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));

        $this->actingAs($this->owner)->getJson('/api/v1/pos-device-reports/status')
            ->assertOk()
            ->assertJsonPath('data.submitted', false);

        $photo = UploadedFile::fake()->image('pos-receipt.jpg', 600, 1000);
        $this->actingAs($this->owner)->post('/api/v1/pos-device-reports', [
            'report_date' => '2026-12-07',
            'bread_count' => 812,
            'charity_amount' => 150000,
            'photo' => $photo,
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.bread_count', 812)
            ->assertJsonPath('data.charity_amount', 150000);

        // ویرایش همان روز بدون اجبار به عکس مجدد.
        $this->actingAs($this->owner)->post('/api/v1/pos-device-reports', [
            'report_date' => '2026-12-07',
            'bread_count' => 820,
            'charity_amount' => 160000,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.bread_count', 820);
    }
}
