<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Bakery;
use App\Models\BakeryShare;
use App\Models\BankAccount;
use App\Models\ChaneEntry;
use App\Models\ConsignmentFlour;
use App\Models\Customer;
use App\Models\DieselDelivery;
use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\FlourAllocation;
use App\Models\FlourSale;
use App\Models\Holiday;
use App\Models\Income;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\NotificationSetting;
use App\Models\PartnerFlourChange;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SellerSettlementRecord;
use App\Models\StaffAdjustment;
use App\Models\StaffAdvance;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\WorkStart;
use App\Support\Jalali;
use App\Support\Money;
use App\Support\Records\Registry;
use App\Support\Sms;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * «ویرایش سوابق»: مدیر از اپ ویرایش و حذف می‌کند.
 *
 * شرط‌های مالک: دلیل برای هر ویرایش و حذف، تأیید جدا برای ماه گذشته،
 * پیش‌نمایش قبل/بعد و اثر مالی، فروش تسویه‌شده فقط پس از ابطال تسویه،
 * و هیچ پیامکی یا پیام بله‌ای از این مسیر فرستاده نمی‌شود.
 */
class TheManagerEditsFromTheAppTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        Sms::fake();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update(['bread_price' => 5000, 'currency' => 'toman', 'flour_bag_weight_kg' => 40]);
        Money::forgetCache();

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');

        $this->seller = User::factory()->create(['is_active' => true]);
        $this->seller->assignRole('seller');

        $this->account = BankAccount::create([
            'title' => 'حساب اصلی', 'is_default' => true, 'is_active' => true, 'opening_balance' => 1_000_000,
        ]);
    }

    protected function tearDown(): void
    {
        Sms::stopFaking();
        parent::tearDown();
    }

    private function expense(array $extra = []): Expense
    {
        return Expense::create([
            'user_id' => $this->admin->id, 'category' => 'fuel', 'title' => 'گازوئیل', 'amount' => 200_000,
            'spent_on' => now()->toDateString(), 'bank_account_id' => $this->account->id, ...$extra,
        ]);
    }

    private function edit(string $type, int $id, array $values, array $extra = [])
    {
        return $this->actingAs($this->admin, 'sanctum')->putJson("/api/v1/records/{$type}/{$id}", [
            'values' => $values, 'edit_reason' => 'رقم فاکتور اشتباه بود', ...$extra,
        ]);
    }

    public function test_بدون_دلیل_ویرایش_ذخیره_نمی‌شود(): void
    {
        $expense = $this->expense();

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/records/expense/{$expense->id}", ['values' => ['amount' => 150_000]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('edit_reason');

        $this->assertEqualsWithDelta(200_000, (float) $expense->fresh()->amount, 0.01);
    }

    public function test_پیش‌نمایش_قبل_و_بعد_و_اثر_را_می‌گوید_و_چیزی_عوض_نمی‌کند(): void
    {
        $expense = $this->expense();
        $logs = AuditLog::count();

        $data = $this->edit('expense', $expense->id, ['amount' => 150_000], ['preview' => true])
            ->assertOk()->json('data');

        $this->assertTrue($data['preview']);
        $this->assertEqualsWithDelta(200_000, (float) $expense->fresh()->amount, 0.01);
        $this->assertEqualsWithDelta(800_000, $this->account->fresh()->balance, 0.01);
        $this->assertSame($logs, AuditLog::count());

        $row = collect($data['changes'][0]['rows'])->firstWhere('key', 'amount');
        $this->assertNotNull($row);
        $this->assertNotEmpty($data['effects']);
        $this->assertStringContainsString('حساب اصلی', implode(' ', $data['effects']));
    }

    public function test_ویرایش_با_دلیل_ذخیره_و_دلیلش_در_تاریخچه_می‌ماند(): void
    {
        $expense = $this->expense();

        $this->edit('expense', $expense->id, ['amount' => 150_000])->assertOk();

        $this->assertEqualsWithDelta(150_000, (float) $expense->fresh()->amount, 0.01);
        $this->assertEqualsWithDelta(850_000, $this->account->fresh()->balance, 0.01);

        $log = AuditLog::where('auditable_type', Expense::class)->where('event', 'updated')->latest('id')->first();
        $this->assertSame('رقم فاکتور اشتباه بود', $log->reason);
        $this->assertSame($this->admin->id, $log->user_id);

        $history = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/audit-logs?type=expense&id={$expense->id}")
            ->assertOk()->json('data.items');
        $this->assertSame('رقم فاکتور اشتباه بود', $history[0]['reason']);

        $this->assertTrue($this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/records/expense')->json('data.items.0.edited'));
    }

    public function test_فقط_مدیر_ویرایش_سوابق_را_دارد(): void
    {
        $expense = $this->expense();

        $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/records')->assertForbidden();
        $this->actingAs($this->seller, 'sanctum')
            ->putJson("/api/v1/records/expense/{$expense->id}", ['values' => ['amount' => 1], 'edit_reason' => 'آزمایش'])
            ->assertForbidden();
        $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/audit-logs')->assertForbidden();
    }

    public function test_ماه_گذشته_بدون_تأیید_جدا_ذخیره_نمی‌شود(): void
    {
        [$monthStart] = Jalali::currentMonthRange();
        $expense = $this->expense(['spent_on' => $monthStart->copy()->subDays(3)->toDateString()]);

        $this->edit('expense', $expense->id, ['amount' => 150_000])
            ->assertStatus(409)
            ->assertJsonPath('code', 'needs_past_confirmation');
        $this->assertEqualsWithDelta(200_000, (float) $expense->fresh()->amount, 0.01);

        $this->edit('expense', $expense->id, ['amount' => 150_000], ['preview' => true])
            ->assertOk()->assertJsonPath('data.needs_past_confirmation', true);

        $this->edit('expense', $expense->id, ['amount' => 150_000], ['confirm_past' => true])->assertOk();
        $this->assertEqualsWithDelta(150_000, (float) $expense->fresh()->amount, 0.01);
    }

    public function test_رکوردی_که_در_این_فاصله_عوض_شده_بی‌خبر_بازنویسی_نمی‌شود(): void
    {
        $expense = $this->expense();
        $seen = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/records/expense/{$expense->id}")->assertOk()->json('data.updated_at');

        $this->travel(5)->seconds();
        $expense->update(['title' => 'گازوئیل ماه']);

        $this->edit('expense', $expense->id, ['amount' => 150_000], ['expected_updated_at' => $seen])
            ->assertStatus(409)->assertJsonPath('code', 'stale');
    }

    public function test_حذف_با_دلیل_پول_را_به_حساب_برمی‌گرداند(): void
    {
        $expense = $this->expense();

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/records/expense/{$expense->id}", ['edit_reason' => 'دو بار ثبت شده بود'])
            ->assertOk();

        $this->assertNull(Expense::find($expense->id));
        $this->assertEqualsWithDelta(1_000_000, $this->account->fresh()->balance, 0.01);
        $this->assertSame('دو بار ثبت شده بود', AuditLog::where('event', 'deleted')
            ->where('auditable_type', Expense::class)->first()->reason);
    }

    public function test_حذف_بدون_دلیل_انجام_نمی‌شود(): void
    {
        $expense = $this->expense();

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/records/expense/{$expense->id}")
            ->assertStatus(422);

        $this->assertNotNull(Expense::find($expense->id));
    }

    private function sale(int $bread = 100, float $amount = 500_000): Sale
    {
        $dough = DoughEntry::create(['user_id' => $this->seller->id, 'bag_count' => 1, 'status' => 'processed']);
        $chane = ChaneEntry::create([
            'dough_entry_id' => $dough->id, 'user_id' => $this->seller->id, 'chane_count' => $bread,
            'normal_weight_kg' => 0, 'nanino_weight_kg' => 0, 'spray_flour_kg' => 0, 'status' => 'sold',
        ]);

        return Sale::create([
            'chane_entry_id' => $chane->id, 'user_id' => $this->seller->id, 'payment_type' => 'cash',
            'bread_count' => $bread, 'amount' => $amount,
        ]);
    }

    public function test_فروش_تسویه‌شده_تا_ابطال_تسویه_قفل_است(): void
    {
        BankAccount::create(['title' => 'صندوق', 'is_cash_box' => true, 'is_active' => true]);
        $sale = $this->sale();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/seller-accounts/{$this->seller->id}/settle", ['paid_cash' => 500_000])
            ->assertOk();
        $record = SellerSettlementRecord::first();

        $this->edit('sale', $sale->id, ['amount' => 450_000])
            ->assertStatus(409)
            ->assertJsonPath('code', 'locked')
            ->assertJsonPath('action.type', 'seller-settlement')
            ->assertJsonPath('action.id', $record->id);

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/records/seller-settlement/{$record->id}", ['edit_reason' => 'پای فروشندهٔ دیگر بود'])
            ->assertOk();

        $this->assertNull($sale->fresh()->cash_settled_on);
        $this->edit('sale', $sale->id, ['amount' => 450_000])->assertOk();
        $this->assertEqualsWithDelta(450_000, (float) $sale->fresh()->amount, 0.01);
    }

    public function test_تعداد_نان_از_چانهٔ_دسته_بیشتر_نمی‌شود(): void
    {
        $sale = $this->sale(100);

        $this->edit('sale', $sale->id, ['bread_count' => 150])->assertStatus(422);
        $this->assertSame(100, (int) $sale->fresh()->bread_count);
    }

    public function test_اصلاح_کیسهٔ_خمیر_انبار_را_هم_اصلاح_می‌کند(): void
    {
        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
        foreach ([InventoryItem::FLOUR, InventoryItem::SALT, InventoryItem::YEAST_DRY] as $key) {
            InventoryItem::ofKey($key)->move('in', 400, 'purchase');
        }
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/dough-entries', ['bag_count' => 2])->assertSuccessful();
        $dough = DoughEntry::latest('id')->first();
        InventoryItem::forgetBalances();
        $before = (float) $flour->fresh()->balance;

        $data = $this->edit('dough', $dough->id, ['bag_count' => 3])->assertOk()->json('data');

        InventoryItem::forgetBalances();
        $this->assertEqualsWithDelta($before - 40, (float) $flour->fresh()->balance, 0.01);
        $this->assertStringContainsString('کیسه', implode(' ', $data['effects']));
    }

    public function test_ساعت_خروج_قبل_از_ورود_پذیرفته_نمی‌شود(): void
    {
        $at = Attendance::create([
            'user_id' => $this->seller->id, 'date' => now()->toDateString(),
            'checked_in_at' => now()->setTime(7, 0), 'checked_out_at' => now()->setTime(14, 0),
        ]);

        $this->edit('attendance', $at->id, ['checked_out_at' => '06:30'])->assertStatus(422);
        $this->edit('attendance', $at->id, ['checked_out_at' => '15:10'])->assertOk();
        $this->assertSame('15:10', $at->fresh()->checked_out_at->timezone(config('app.timezone'))->format('H:i'));
    }

    public function test_اصلاح_ساعت_شروع_تأخیر_را_از_نو_می‌سنجد(): void
    {
        $start = WorkStart::create([
            'type' => WorkStart::CHANE, 'user_id' => $this->seller->id, 'date' => now()->toDateString(),
            'started_at' => now()->setTime(4, 0), 'deadline' => '05:00', 'is_late' => false,
            'late_minutes' => 0, 'late_sequence' => 0, 'penalty_amount' => 0,
        ]);

        $this->edit('work-start', $start->id, ['started_at' => '05:40'])->assertOk();

        $start->refresh();
        $this->assertTrue((bool) $start->is_late);
        $this->assertSame(40, (int) $start->late_minutes);
    }

    public function test_حرکت_دستی_انبار_با_ردیف_معکوس_ابطال_می‌شود(): void
    {
        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
        $movement = $flour->move('in', 80, 'manual', $this->admin->id, null, 'ورودی اشتباه');

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/records/stock-movement/{$movement->id}", ['edit_reason' => 'دو بار زده شد'])
            ->assertOk();

        $this->assertNotNull(InventoryMovement::find($movement->id));
        $this->assertTrue(InventoryMovement::where('reverses_movement_id', $movement->id)->exists());
        InventoryItem::forgetBalances();
        $this->assertEqualsWithDelta(0, (float) $flour->fresh()->balance, 0.01);

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/records/stock-movement/{$movement->id}", ['edit_reason' => 'دوباره'])
            ->assertStatus(409)->assertJsonPath('code', 'locked');
    }

    public function test_اصلاح_آرد_همکار_فقط_ثبت_می‌شود_و_چیزی_فرستاده_نمی‌شود(): void
    {
        InventoryItem::ofKey(InventoryItem::FLOUR)->move('in', 8000, 'purchase');
        NotificationSetting::current()->update(['partner_flow_enabled' => true]);
        $partner = Customer::create([
            'name' => 'همکار', 'type' => Customer::PARTNER_TYPE, 'phone' => '09120000000', 'is_active' => true,
        ]);
        $this->actingAs($this->admin);
        $record = ConsignmentFlour::create([
            'customer_id' => $partner->id, 'direction' => 'lent', 'bags' => 5, 'occurred_on' => now()->toDateString(),
        ]);
        $events = PartnerFlourChange::count();

        $this->edit('consignment', $record->id, ['bags' => 7])->assertOk();

        $this->assertSame($events + 1, PartnerFlourChange::count());
        Http::assertNothingSent();
        $this->assertSame([], Sms::sent());
    }

    public function test_مدیر_حساب_خودش_را_غیرفعال_نمی‌کند(): void
    {
        $this->edit('user', $this->admin->id, ['is_active' => false])->assertStatus(422);
        $this->assertTrue((bool) $this->admin->fresh()->is_active);
    }

    public function test_همهٔ_بخش‌ها_فهرست_و_فرم_دارند(): void
    {
        $this->expense();
        $this->sale();

        $hub = $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/records')->assertOk()->json('data.groups');
        $this->assertCount(count(Registry::TYPES), collect($hub)->flatMap(fn ($g) => $g['types']));

        foreach (array_keys(Registry::all()) as $key) {
            $items = $this->actingAs($this->admin, 'sanctum')->getJson("/api/v1/records/{$key}")
                ->assertOk()->json('data.items');

            foreach (array_slice($items, 0, 2) as $item) {
                $this->actingAs($this->admin, 'sanctum')->getJson("/api/v1/records/{$key}/{$item['id']}")
                    ->assertOk()->assertJsonStructure(['data' => ['fields', 'record', 'updated_at']]);
            }
        }
    }

    public function test_هر_بخش_پیش‌نمایش_ویرایش_و_حذف_را_بی‌خطا_می‌دهد(): void
    {
        foreach ([InventoryItem::FLOUR, InventoryItem::SALT, InventoryItem::YEAST_DRY] as $key) {
            InventoryItem::ofKey($key)->move('in', 4000, 'purchase');
        }
        $this->actingAs($this->admin);
        $today = now()->toDateString();
        $customer = Customer::create(['name' => 'مدرسه', 'type' => 'school', 'is_active' => true]);
        $partner = Customer::create(['name' => 'همکار', 'type' => Customer::PARTNER_TYPE, 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'آسیاب', 'is_active' => true]);

        $this->expense();
        $this->sale();
        Income::create(['user_id' => $this->admin->id, 'category' => 'other', 'title' => 'اجاره', 'amount' => 50_000, 'received_on' => $today, 'bank_account_id' => $this->account->id]);
        FlourSale::create(['user_id' => $this->admin->id, 'unit' => 'bag', 'quantity' => 2, 'unit_price' => 100_000, 'payment_type' => 'cash', 'sold_on' => $today]);
        StaffAdvance::create(['user_id' => $this->seller->id, 'recorded_by' => $this->admin->id, 'amount' => 30_000, 'paid_on' => $today, 'bank_account_id' => $this->account->id]);
        StaffAdjustment::create(['user_id' => $this->seller->id, 'recorded_by' => $this->admin->id, 'kind' => 'reward', 'basis' => StaffAdjustment::BY_AMOUNT, 'amount' => 20_000, 'occurred_on' => $today, 'reason' => 'کار خوب']);
        $purchase = Purchase::create(['supplier_id' => $supplier->id, 'user_id' => $this->admin->id, 'purchased_on' => $today, 'paid_amount' => 0]);
        $purchase->items()->create(['inventory_item_id' => InventoryItem::ofKey(InventoryItem::FLOUR)->id, 'bags' => 2, 'amount' => 400_000]);
        SupplierPayment::create(['supplier_id' => $supplier->id, 'user_id' => $this->admin->id, 'amount' => 10_000, 'paid_on' => $today, 'bank_account_id' => $this->account->id]);
        InventoryItem::ofKey(InventoryItem::FLOUR)->move('in', 40, 'manual', $this->admin->id);
        ConsignmentFlour::create(['customer_id' => $partner->id, 'direction' => 'lent', 'bags' => 1, 'occurred_on' => $today]);
        DieselDelivery::create(['user_id' => $this->admin->id, 'received_on' => $today, 'litres' => 100, 'amount' => 0]);
        FlourAllocation::create(['month_start' => Jalali::currentMonthRange()[0]->toDateString(), 'month_label' => 'این ماه', 'total_bags' => 90, 'carryover_bags' => 0]);
        Attendance::create(['user_id' => $this->seller->id, 'date' => $today, 'checked_in_at' => now()->setTime(7, 0)]);
        Holiday::create(['date' => $today, 'title' => 'تعطیل', 'type' => 'shop']);
        BakeryShare::create(['name' => 'شریک', 'dang' => 3, 'is_active' => true]);
        $this->account->record('in', 5_000, 'manual', $this->admin->id, null, 'دستی', now());

        foreach (array_keys(Registry::all()) as $key) {
            $items = $this->actingAs($this->admin, 'sanctum')->getJson("/api/v1/records/{$key}")->assertOk()->json('data.items');

            foreach (array_slice($items, 0, 1) as $item) {
                $form = $this->getJson("/api/v1/records/{$key}/{$item['id']}")->assertOk()->json('data');
                $text = collect($form['fields'])->first(fn ($f) => in_array($f['type'], ['text', 'textarea'], true) && ! $f['readonly']);

                if ($item['editable'] && $text) {
                    $this->putJson("/api/v1/records/{$key}/{$item['id']}", [
                        'values' => [$text['key'] => ($text['value'] ?? '').' اصلاح'],
                        'edit_reason' => 'آزمایش همهٔ بخش‌ها', 'preview' => true,
                    ])->assertOk();
                }

                if ($item['deletable']) {
                    $this->postJson("/api/v1/records/{$key}/{$item['id']}/delete", [
                        'edit_reason' => 'آزمایش همهٔ بخش‌ها', 'preview' => true,
                    ])->assertOk();
                }
            }
        }

        $this->assertNotNull(Expense::first());
    }

    public function test_دلیل_اصلاح_مساعده_یادداشت_خود_رکورد_را_پاک_نمی‌کند(): void
    {
        $advance = StaffAdvance::create([
            'user_id' => $this->seller->id, 'recorded_by' => $this->admin->id, 'amount' => 300,
            'paid_on' => now()->toDateString(), 'bank_account_id' => $this->account->id, 'note' => 'برای اجاره خانه',
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson('/api/v1/staff-account-entries/advance/'.$advance->id, ['amount' => 200, 'note' => 'اصلاح: مبلغ اشتباه بود'])
            ->assertOk();

        $this->assertSame('برای اجاره خانه', $advance->fresh()->note);
        $this->assertSame('مبلغ اشتباه بود', AuditLog::where('auditable_type', StaffAdvance::class)
            ->where('event', 'updated')->latest('id')->first()->reason);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson('/api/v1/staff-account-entries/advance/'.$advance->id, ['amount' => 150, 'edit_reason' => 'دوباره شمردیم'])
            ->assertOk();
        $this->assertSame('برای اجاره خانه', $advance->fresh()->note);
    }

    public function test_اصلاح_درآمد_کارتخوان_بودن_را_دور_نمی‌اندازد(): void
    {
        $till = BankAccount::create(['title' => 'صندوق', 'is_cash_box' => true, 'is_active' => true]);
        $card = BankAccount::cardAccount() ?? $this->account;
        $income = Income::create([
            'user_id' => $this->admin->id, 'category' => 'other', 'title' => 'اجاره', 'amount' => 50_000,
            'received_on' => now()->toDateString(), 'bank_account_id' => $till->id,
        ]);
        $payload = ['category' => 'other', 'title' => 'اجاره', 'amount' => 50_000];

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/incomes/{$income->id}", $payload + ['by_card' => true])->assertOk();
        $this->assertSame($card->id, $income->fresh()->bank_account_id);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/incomes/{$income->id}", $payload + ['by_card' => false])->assertOk();
        $this->assertSame($till->id, $income->fresh()->bank_account_id);
    }
}
