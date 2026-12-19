<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Bakery;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\FlourAllocation;
use App\Models\InventoryItem;
use App\Models\SalaryPaymentRequest;
use App\Models\Sale;
use App\Models\SettlementRequest;
use App\Models\StaffAdvanceRequest;
use App\Models\StaffPenaltyRequest;
use App\Models\User;
use App\Support\BalanceSheet;
use App\Support\Jalali;
use App\Support\Ledger;
use App\Support\Money;
use App\Support\OwnerHome;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * خانهٔ مدیر (طرح ۴): سه عدد، مسیر آرد تا نان برای روز قبل، و حداکثر سه
 * کار امروز — بی‌آنکه عددی دو بار بیاید.
 */
class OwnerHomeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update(['bread_price' => 5000, 'currency' => 'rial', 'flour_bag_weight_kg' => 40]);
        Money::forgetCache();

        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->seller = User::factory()->create(['is_active' => true, 'name' => 'حسن فروشنده']);
        $this->seller->assignRole('seller');
    }

    /** یک روز کار: خمیر، چانه و فروش، با تاریخ همان روز. */
    private function day(int $daysAgo, float $bags, int $chane, int $sold, int $short = 0, ?User $seller = null): void
    {
        $at = now()->subDays($daysAgo)->setTime(9, 0);
        $seller ??= $this->seller;
        $dough = DoughEntry::create(['user_id' => $seller->id, 'bag_count' => $bags]);
        $dough->forceFill(['created_at' => $at])->saveQuietly();
        $entry = ChaneEntry::create([
            'dough_entry_id' => $dough->id, 'user_id' => $seller->id, 'chane_count' => $chane,
            'normal_weight_kg' => 0, 'nanino_weight_kg' => 0, 'spray_flour_kg' => 0, 'status' => 'sold',
        ]);
        $entry->forceFill(['created_at' => $at])->saveQuietly();
        foreach ([['cash', $sold, $sold * 5000], ['shortfall', $short, 0]] as [$type, $count, $amount]) {
            if ($count <= 0) {
                continue;
            }
            $sale = Sale::create([
                'chane_entry_id' => $entry->id, 'user_id' => $seller->id, 'bread_count' => $count,
                'payment_type' => $type, 'amount' => $amount, 'amount_difference' => 0,
            ]);
            $sale->forceFill(['created_at' => $at])->saveQuietly();
        }
    }

    private function flourBags(float $bags): void
    {
        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
        $delta = $bags * 40 - (float) $flour->balance;
        if (abs($delta) > 0.001) {
            $flour->move($delta > 0 ? 'in' : 'out', abs($delta), $delta > 0 ? 'purchase' : 'adjustment');
        }
        InventoryItem::forgetResolved();
    }

    private function home(): array
    {
        return $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/owner-home')->assertOk()->json('data');
    }

    public function test_فقط_سه_عدد_با_همان_تعریف_سود_و_ترازنامه(): void
    {
        $this->day(1, 10, 800, 600);
        $this->flourBags(100);
        $home = $this->home();

        $this->assertSame(['profit', 'cash_bank', 'debts'], array_column($home['figures'], 'key'));
        $this->assertSame(['سود این ماه', 'پول نقد و بانک', 'بدهی‌ها'], array_column($home['figures'], 'label'));

        [$from, $to] = Jalali::currentQuotaPeriod();
        $sheet = BalanceSheet::build();
        $bank = collect($sheet['assets'])->firstWhere('key', 'bank')['amount'] ?? 0.0;
        $this->assertEqualsWithDelta(Ledger::profit($from, $to), $home['figures'][0]['amount'], 0.01);
        $this->assertEqualsWithDelta($bank, $home['figures'][1]['amount'], 0.01);
        $this->assertEqualsWithDelta($sheet['liability_total'], $home['figures'][2]['amount'], 0.01);
        $this->assertSame('ریال', $home['figures'][0]['unit']);
        // رقم‌ها فارسی‌اند.
        $this->assertDoesNotMatchRegularExpression('/[0-9]/', $home['figures'][0]['value'].$home['date']);
        $this->assertSame('خانه مدیر', $home['title']);
        $this->assertSame('امروز', $home['today_label']);
    }

    public function test_مسیر_روز_قبل_از_آرد_تا_کسری_به_ترتیب(): void
    {
        $this->day(1, 10, 800, 600, 150);
        $path = $this->home()['path'];

        $this->assertTrue($path['has_data']);
        $this->assertSame(['flour', 'chane', 'sold', 'shortage'], array_column($path['steps'], 'key'));
        $this->assertSame(['۱۰', '۸۰۰', '۶۰۰', '۱۵۰'], array_column($path['steps'], 'value'));
        $this->assertSame('کیسه', $path['steps'][0]['unit']);
        $this->assertSame('۸۰ در کیسه', $path['steps'][1]['note']);
        $this->assertSame('bad', $path['steps'][3]['tone']);
        $this->assertTrue($path['steps'][3]['over_limit']);
    }

    public function test_جمله_از_مقایسهٔ_واقعی_دو_روز_ساخته_می‌شود(): void
    {
        $this->day(2, 8, 720, 500);
        $this->day(1, 10, 800, 600, 150);

        $sentence = $this->home()['path']['sentence'];

        $this->assertSame('روز قبل فروش بهتر شد، ولی بازده پایین آمد و کسری از حد گذشت.', $sentence['text']);
        $this->assertSame(['good', 'warn', 'bad'], array_values(array_filter(array_column($sentence['parts'], 'tone'))));
    }

    public function test_چیزی_که_رخ_نداده_در_جمله_ادعا_نمی‌شود(): void
    {
        // بدون روز پیش از آن، فروش و بازده مقایسه نمی‌شوند؛ کسری زیر حد است.
        $this->day(1, 10, 800, 600, 20);
        $text = $this->home()['path']['sentence']['text'];

        $this->assertStringNotContainsString('فروش بهتر', $text);
        $this->assertStringNotContainsString('بازده', $text);
        $this->assertStringNotContainsString('کسری', $text);
        $this->assertStringContainsString('داده‌ای نیست', $text);
    }

    public function test_بدون_دادهٔ_روز_قبل_صریح_گفته_می‌شود(): void
    {
        $this->day(3, 10, 800, 600);
        $path = $this->home()['path'];

        $this->assertFalse($path['has_data']);
        $this->assertSame([], $path['steps']);
        $this->assertSame('برای روز قبل خمیر، چانه یا فروشی ثبت نشده است.', $path['sentence']['text']);
    }

    public function test_حداکثر_سه_کار_با_دکمهٔ_جدا_و_بدون_تکرار_عدد_کسری(): void
    {
        $other = User::factory()->create(['is_active' => true, 'name' => 'رضا']);
        $other->assignRole('seller');
        $this->day(1, 10, 800, 600, 130);
        $this->day(1, 1, 80, 60, 20, $other);
        $this->flourBags(30);
        // ماه سهمیهٔ قبل: دوره‌هایش تمام شده و رقم نانینو ندارند.
        [$from] = Jalali::quotaPeriodFor(now()->subMonth());
        FlourAllocation::create(['month_start' => $from, 'month_label' => 'ماه قبل', 'total_bags' => 300, 'carryover_bags' => 0])
            ->syncPeriods();

        $home = $this->home();
        $tasks = $home['tasks'];

        $this->assertLessThanOrEqual(OwnerHome::MAX_TASKS, count($tasks));
        $this->assertSame(['shortage', 'nanino', 'flour'], array_column($tasks, 'key'));
        $this->assertSame(['بررسی', 'ثبت', 'سفارش'], array_column($tasks, 'action'));
        $this->assertSame('علت کسری را بررسی کنید', $tasks[0]['title']);
        $this->assertSame('بیشترین کسری در فروشِ حسن فروشنده', $tasks[0]['detail']);
        $this->assertSame(['type' => 'report', 'key' => 'yield', 'title' => 'بازده و ضایعات'], $tasks[0]['app']);
        $this->assertSame('warehouse', $tasks[2]['app']['key']);
        $this->assertStringContainsString('روز از پایان دوره گذشته', $tasks[1]['detail']);
        $this->assertStringStartsWith('۳۰ کیسه مانده', $tasks[2]['detail']);

        // شمار کسری (۱۵۰) فقط در مسیر است، نه در کارها.
        $shortage = collect($home['path']['steps'])->firstWhere('key', 'shortage')['value'];
        $this->assertSame('۱۵۰', $shortage);
        foreach ($tasks as $task) {
            $this->assertStringNotContainsString($shortage, $task['title'].' '.$task['detail']);
            $this->assertNotContains($task['action'], ['ببین', 'باز کن']);
        }
        // آرد باقی‌مانده فقط یک بار، در کار آرد.
        $flat = json_encode([$home['figures'], $home['path']], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('۳۰ کیسه', $flat);
    }

    public function test_وقتی_کاری_نیست_پیام_آرام_نشان_داده_می‌شود(): void
    {
        $this->day(1, 10, 800, 600, 10);
        $this->flourBags(80);
        $home = $this->home();

        $this->assertSame([], $home['tasks']);
        $this->assertSame('امروز کاری لازم نیست', $home['empty_tasks']);
    }

    public function test_حد_آرد_مالک_اگر_ثبت_شده_باشد_به_کار_می‌رود(): void
    {
        $this->flourBags(30);
        InventoryItem::ofKey(InventoryItem::FLOUR)->update(['low_threshold' => 800]); // ۲۰ کیسه
        InventoryItem::forgetResolved();
        $home = $this->home();

        $this->assertSame(20.0, (float) $home['thresholds']['flour_bags']);
        $this->assertNotContains('flour', array_column($home['tasks'], 'key'));
        $this->assertSame(['shortage_loaves'], $home['thresholds']['provisional']);
    }

    public function test_بدون_ورود_خانهٔ_مدیر_داده_نمی‌شود(): void
    {
        $this->getJson('/api/v1/owner-home')->assertUnauthorized();
    }

    public function test_فقط_مالک_خانهٔ_مدیر_را_می‌بیند(): void
    {
        $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/owner-home')->assertForbidden();

        $reader = User::factory()->create(['is_active' => true]);
        $reader->givePermissionTo('view-all-reports');
        $this->actingAs($reader, 'sanctum')->getJson('/api/v1/owner-home')->assertForbidden();
    }

    public function test_داشبورد_پنل_خانهٔ_مدیر_را_بدون_میان‌بر_گزارش_نشان_می‌دهد(): void
    {
        $this->day(2, 8, 720, 500);
        $this->day(1, 10, 800, 600, 150);

        $this->actingAs($this->admin)->get('/admin')
            ->assertOk()
            ->assertSee('خانه مدیر')
            ->assertSee('از آرد تا نان')
            ->assertSee('کارهای امروز')
            ->assertSee('سود این ماه')
            ->assertSee('پول نقد و بانک')
            ->assertSee('بدهی‌ها')
            ->assertSee('علت کسری را بررسی کنید')
            ->assertSee('/admin/reports/yield', false)
            ->assertDontSee('باز کن');
    }

    public function test_حضور_امروز_صف_کاری_و_آرد_پاششی_در_خانه_می‌آید(): void
    {
        $this->day(1, 10, 800, 600);
        // آرد پاششی روز قبل (۲۰ کیلو = ۰٫۵ کیسه ۴۰ کیلویی)
        $this->flourBags(50);
        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
        $sprayMove = $flour->move('out', 20, 'spray');
        $sprayMove->forceFill(['created_at' => now()->subDay()->setTime(10, 0)])->saveQuietly();
        // حضور امروز برای فروشنده
        Attendance::create([
            'user_id' => $this->seller->id,
            'date' => now()->toDateString(),
            'checked_in_at' => now(),
        ]);
        // خمیر دیروز چانه شده؛ فقط یک خمیر تازه در صف انتظار بماند
        DoughEntry::query()->update(['status' => 'completed']);
        DoughEntry::create(['user_id' => $this->seller->id, 'bag_count' => 2, 'status' => 'pending']);

        $home = $this->home();

        $this->assertSame(['present' => 1, 'active' => 2], $home['attendance']);
        $this->assertSame(['pending_dough' => 1, 'pending_chane' => 0], $home['queue']);
        $this->assertSame('پاششی ۰٫۵', $home['path']['steps'][0]['note']);
    }

    public function test_درخواست‌های_چهارگانه_کارکنان_به_ترتیب_قدیمی‌ترین_در_خانه_می‌آید(): void
    {
        $baker = User::factory()->create(['is_active' => true, 'name' => 'رضا شاطر']);
        $baker->assignRole('shater');

        // ۱. قدیمی‌ترین: درخواست جریمه
        $penalty = StaffPenaltyRequest::create([
            'user_id' => $baker->id,
            'requested_by' => $this->seller->id,
            'type' => StaffPenaltyRequest::FINE,
            'reason' => 'shift_hours',
            'amount' => 50000,
            'note' => 'تأخیر در تحویل نان',
            'occurred_on' => now()->subDay()->toDateString(),
            'status' => StaffPenaltyRequest::PENDING,
        ]);
        $penalty->forceFill(['created_at' => now()->subHours(6)])->saveQuietly();

        // ۲. درخواست دستمزد
        $salary = SalaryPaymentRequest::create([
            'user_id' => $baker->id,
            'period_start' => '2026-11-22',
            'period_label' => 'آذر ۱۴۰۵',
            'note' => 'درخواست پرداخت حقوق دوره',
            'status' => SalaryPaymentRequest::PENDING,
        ]);
        $salary->forceFill(['created_at' => now()->subHours(4)])->saveQuietly();

        // ۳. درخواست تسویه فروشنده
        $settlement = SettlementRequest::create([
            'user_id' => $this->seller->id,
            'amount' => 1240000,
            'paid_cash' => 1240000,
            'paid_card' => 0,
            'status' => 'pending',
        ]);
        $settlement->forceFill(['created_at' => now()->subHours(2)])->saveQuietly();

        // ۴. جدیدترین: درخواست مساعده
        $advance = StaffAdvanceRequest::create([
            'user_id' => $baker->id,
            'amount' => 500000,
            'reason' => 'برای خرید دارو',
            'status' => StaffAdvanceRequest::PENDING,
        ]);
        $advance->forceFill(['created_at' => now()->subHour()])->saveQuietly();

        // درخواست تأییدشده نباید در لیست در انتظارها بیاید
        StaffAdvanceRequest::create([
            'user_id' => $baker->id,
            'amount' => 100000,
            'reason' => 'تأییدشده قبلی',
            'status' => StaffAdvanceRequest::APPROVED,
        ]);

        $home = $this->home();

        $this->assertSame(4, $home['staff_requests']['total']);
        $this->assertSame(
            ['penalty', 'salary_payment', 'settlement', 'advance'],
            array_column($home['staff_requests']['items'], 'type')
        );
        $this->assertSame('جریمه', $home['staff_requests']['items'][0]['type_label']);
        $this->assertSame('حسن فروشنده ← رضا شاطر', $home['staff_requests']['items'][0]['title']);
        $this->assertSame('پرداخت حقوق', $home['staff_requests']['items'][1]['primary_action_label']);
        $this->assertSame('۵٬۰۰۰٬۰۰۰ ریال', str_replace('،', '٬', $home['staff_requests']['items'][3]['amount_label']));
    }
}
