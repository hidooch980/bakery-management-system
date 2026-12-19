<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\BankAccount;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\InventoryItem;
use App\Models\SalaryPayment;
use App\Models\SellerSettlementRecord;
use App\Models\StaffAdvance;
use App\Models\User;
use App\Support\Jalali;
use App\Support\Money;
use App\Support\SellerSettlement;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * «تسویهٔ بدهی فروشنده از این حقوق»: فقط فروشنده، پیش‌فرض خاموش؛ بعد از
 * کسر مساعده کم می‌شود، خالص منفی نمی‌شود و باقی برای حقوق بعد می‌ماند.
 */
class SalarySettlesSellerDebtTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $seller;

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        [, $monthEnd] = Jalali::currentMonthRange();
        Carbon::setTestNow($monthEnd->copy()->setTime(12, 0));

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update(['currency' => 'rial', 'bread_price' => 5000]);
        Money::forgetCache();

        foreach ([InventoryItem::FLOUR, InventoryItem::SALT, InventoryItem::YEAST_DRY] as $key) {
            InventoryItem::ofKey($key)->move('in', 5000, 'purchase');
        }

        $this->owner = User::factory()->create(['is_active' => true]);
        $this->owner->assignRole('admin');
        $this->seller = User::factory()->create(['is_active' => true, 'monthly_salary' => 2_000_000]);
        $this->seller->assignRole('seller');
        $this->account = BankAccount::create([
            'title' => 'حساب', 'opening_balance' => 100_000_000, 'is_default' => true, 'is_active' => true,
        ]);
    }

    /** بدهی فروشنده: نان نقدی فروخته و پولش را تحویل نداده. */
    private function debt(int $loaves): float
    {
        $dough = DoughEntry::create(['user_id' => $this->seller->id, 'bag_count' => 1]);
        $entry = ChaneEntry::create([
            'dough_entry_id' => $dough->id, 'user_id' => $this->seller->id, 'chane_count' => $loaves,
            'normal_weight_kg' => $loaves * 0.85, 'nanino_weight_kg' => 0, 'spray_flour_kg' => 0,
        ]);
        $this->actingAs($this->seller, 'sanctum')->postJson('/api/v1/sales', [
            'chane_entry_id' => $entry->id, 'payment_type' => 'cash',
            'bread_count' => $loaves, 'amount' => $loaves * 5000,
        ])->assertSuccessful();

        return $this->balance();
    }

    private function balance(): float
    {
        return (float) SellerSettlement::runningBalanceFor($this->seller->fresh())['balance'];
    }

    private function pay(array $extra = [], ?User $who = null): array
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/salaries', array_merge([
            'user_id' => ($who ?? $this->seller)->id,
            'period_start' => '1405/09/01',
            'base_amount' => 20_000_000,
            'paid_on' => '1405/09/30',
            'bank_account_id' => $this->account->id,
        ], $extra))->assertCreated()->json('data');
    }

    public function test_پیش‌فرض_خاموش_است_و_بدهی_دست_نمی‌خورد(): void
    {
        $before = $this->debt(100);

        $slip = $this->pay();

        $this->assertFalse($slip['recover_seller_debt']);
        $this->assertEqualsWithDelta(0, $slip['seller_debt_deduction'], 0.01);
        $this->assertEqualsWithDelta($before, $this->balance(), 0.01);
        $this->assertSame(0, SellerSettlementRecord::where('kind', 'salary')->count());
    }

    public function test_روشن_باشد_بدهی_از_حقوق_کم_و_از_حساب_فروشنده_کم_می‌شود(): void
    {
        $before = $this->debt(100); // ۵۰۰٬۰۰۰ ریال
        $this->assertGreaterThan(0, $before);

        $slip = $this->pay(['recover_seller_debt' => true]);
        $payment = SalaryPayment::findOrFail($slip['id']);

        $this->assertEqualsWithDelta($before, (float) $payment->seller_debt_deduction, 0.01);
        $this->assertEqualsWithDelta(Money::toToman(20_000_000) - $before, (float) $payment->net_amount, 0.01);
        $this->assertEqualsWithDelta(0, $this->balance(), 0.01);
        $this->assertSame(1, SellerSettlementRecord::where('kind', 'salary')->where('salary_payment_id', $payment->id)->count());
    }

    public function test_بعد_از_مساعده_کم_می‌شود_و_خالص_منفی_نمی‌شود_و_باقی_می‌ماند(): void
    {
        $before = $this->debt(1000); // ۵٬۰۰۰٬۰۰۰ ریال
        StaffAdvance::create([
            'user_id' => $this->seller->id, 'amount' => Money::toToman(1_500_000),
            'paid_on' => now()->toDateString(), 'recorded_by' => $this->owner->id,
        ]);

        $slip = $this->pay(['base_amount' => 3_000_000, 'recover_advances' => true, 'recover_seller_debt' => true]);
        $payment = SalaryPayment::findOrFail($slip['id']);

        $this->assertEqualsWithDelta(Money::toToman(1_500_000), (float) $payment->advance_deduction, 0.01);
        $this->assertEqualsWithDelta(Money::toToman(1_500_000), (float) $payment->seller_debt_deduction, 0.01);
        $this->assertEqualsWithDelta(0, (float) $payment->net_amount, 0.01);
        // باقی‌مانده برای حقوق بعد در حساب فروشنده می‌ماند.
        $this->assertEqualsWithDelta($before - Money::toToman(1_500_000), $this->balance(), 0.01);
    }

    public function test_حذف_فیش_بدهی_را_برمی‌گرداند(): void
    {
        $before = $this->debt(100);
        $slip = $this->pay(['recover_seller_debt' => true]);
        $this->assertEqualsWithDelta(0, $this->balance(), 0.01);

        SalaryPayment::findOrFail($slip['id'])->delete();

        $this->assertEqualsWithDelta($before, $this->balance(), 0.01);
        $this->assertSame(0, SellerSettlementRecord::where('kind', 'salary')->count());
    }

    public function test_خاموش_کردن_در_ویرایش_کسر_را_برمی‌گرداند(): void
    {
        $before = $this->debt(100);
        $slip = $this->pay(['recover_seller_debt' => true]);

        Sanctum::actingAs($this->owner);
        $this->putJson("/api/v1/salaries/{$slip['id']}", ['recover_seller_debt' => false])->assertOk();

        $this->assertEqualsWithDelta(0, (float) SalaryPayment::findOrFail($slip['id'])->seller_debt_deduction, 0.01);
        $this->assertEqualsWithDelta($before, $this->balance(), 0.01);
    }

    public function test_برای_غیر_فروشنده_اثری_ندارد(): void
    {
        $baker = User::factory()->create(['is_active' => true]);
        $baker->assignRole('dough_maker');

        $slip = $this->pay(['recover_seller_debt' => true], $baker);

        $this->assertFalse($slip['recover_seller_debt']);
        $this->assertEqualsWithDelta(0, $slip['seller_debt_deduction'], 0.01);
    }

    public function test_تسویه_از_حقوق_سود_ماه_را_کم_نمی‌کند(): void
    {
        $this->debt(100);
        $slip = $this->pay(['recover_seller_debt' => true]);
        $payment = SalaryPayment::findOrFail($slip['id']);

        // هزینهٔ حقوق همان حقوق کامل است؛ کسر بدهی فقط راه پرداخت را عوض کرده.
        $this->assertEqualsWithDelta(
            (float) $payment->net_amount + (float) $payment->seller_debt_deduction,
            (float) $payment->base_amount - (float) $payment->advance_deduction - (float) $payment->bread_deduction,
            0.01,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
