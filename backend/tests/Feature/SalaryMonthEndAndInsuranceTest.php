<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\BankAccount;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\SalaryPayment;
use App\Models\Sale;
use App\Models\User;
use App\Support\IssueScanner;
use App\Support\Jalali;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SalaryMonthEndAndInsuranceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $baker;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);

        Bakery::first()->update(['currency' => 'rial']);
        Money::forgetCache();

        $this->owner = User::factory()->create(['is_active' => true]);
        $this->owner->assignRole('admin');

        $this->baker = User::factory()->create([
            'is_active' => true,
            'monthly_salary' => 10_000_000,
        ]);
        $this->baker->assignRole('dough_maker');

        $this->bank = BankAccount::create([
            'title' => 'سپه',
            'opening_balance' => 500_000_000,
            'is_default' => true,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_salary_cannot_be_paid_before_last_day_of_its_jalali_month(): void
    {
        // 28 Azar 1405 (2 days before end of Azar)
        Carbon::setTestNow(Jalali::parse('1405/09/28')->setTime(12, 0));
        Sanctum::actingAs($this->owner);

        $res = $this->postJson('/api/v1/salaries', [
            'user_id' => $this->baker->id,
            'period_start' => '1405/09/01',
            'base_amount' => 100_000_000,
            'paid_on' => '1405/09/28',
            'bank_account_id' => $this->bank->id,
        ])->assertStatus(422);

        $res->assertJsonValidationErrors(['period_start']);
        $this->assertStringContainsString('روز آخر', $res->json('errors.period_start.0'));
    }

    public function test_salary_can_be_paid_on_last_day_and_normalizes_to_first_of_month(): void
    {
        // 30 Azar 1405 (last day of Azar)
        Carbon::setTestNow(Jalali::parse('1405/09/30')->setTime(12, 0));
        Sanctum::actingAs($this->owner);

        $slip = $this->postJson('/api/v1/salaries', [
            'user_id' => $this->baker->id,
            'period_start' => '1405/09/15',
            'base_amount' => 100_000_000,
            'paid_on' => '1405/09/30',
            'bank_account_id' => $this->bank->id,
        ])->assertCreated()->json('data');

        $this->assertSame('1405/09/01', $slip['period_start_jalali']);
        $this->assertSame('آذر 1405', $slip['period_label']);
        $this->assertSame('1405/09/30', $slip['paid_on_jalali']);
    }

    public function test_paying_azar_salary_on_1_dey_saves_as_azar_with_dey_paid_on(): void
    {
        // 1 Dey 1405
        Carbon::setTestNow(Jalali::parse('1405/10/01')->setTime(10, 0));
        Sanctum::actingAs($this->owner);

        $slip = $this->postJson('/api/v1/salaries', [
            'user_id' => $this->baker->id,
            'period_start' => '1405/09/01',
            'base_amount' => 100_000_000,
            'paid_on' => '1405/10/01',
            'bank_account_id' => $this->bank->id,
        ])->assertCreated()->json('data');

        $this->assertSame('1405/09/01', $slip['period_start_jalali']);
        $this->assertSame('آذر 1405', $slip['period_label']);
        $this->assertSame('1405/10/01', $slip['paid_on_jalali']);
    }

    public function test_issue_scanner_checks_period_start_for_salary_not_paid_on(): void
    {
        // Record a sale in Aban 1405 and Azar 1405
        foreach (['1405/08/10', '1405/09/10'] as $date) {
            Carbon::setTestNow(Jalali::parse($date)->setTime(12, 0));
            $dough = DoughEntry::create(['user_id' => $this->owner->id, 'bag_count' => 1]);
            $chane = ChaneEntry::create([
                'dough_entry_id' => $dough->id,
                'user_id' => $this->owner->id,
                'chane_count' => 10,
                'normal_weight_kg' => 8.5,
                'nanino_weight_kg' => 0,
                'spray_flour_kg' => 0,
            ]);
            Sale::create([
                'chane_entry_id' => $chane->id,
                'user_id' => $this->owner->id,
                'quantity_sold' => 10,
                'unit_price' => 1000,
                'total_amount' => 10000,
                'payment_method' => 'card',
            ]);
        }

        // Aban salary paid on 1 Azar (period_start = Aban, paid_on = 1 Azar)
        SalaryPayment::create([
            'user_id' => $this->baker->id,
            'period_start' => Jalali::parse('1405/08/01'),
            'period_label' => 'آبان 1405',
            'base_amount' => 10_000_000,
            'net_amount' => 10_000_000,
            'paid_on' => Jalali::parse('1405/09/01'),
        ]);

        // On 30 Azar: Aban is settled (no overdue), Azar is STILL due today (warning)!
        Carbon::setTestNow(Jalali::parse('1405/09/30')->setTime(12, 0));
        $issues = collect((new IssueScanner)->scan())
            ->filter(fn ($i) => str_starts_with($i->key, 'monthly-wages-'))
            ->values();

        $this->assertCount(1, $issues);
        $this->assertSame('monthly-wages-2026-11', $issues->first()->key);
    }

    public function test_insurance_is_separate_lump_sum_with_covered_month_and_2_month_lag(): void
    {
        // Today = 28 Azar 1405 -> 2-month lag due month is Mehr 1405 (1405/07/01)
        Carbon::setTestNow(Jalali::parse('1405/09/28')->setTime(12, 0));
        Sanctum::actingAs($this->owner);

        // Create insurance for Khordad and Tir
        $khordad = $this->postJson('/api/v1/expenses', [
            'category' => 'insurance',
            'title' => 'بیمه خرداد ۱۴۰۵',
            'amount' => 384_076_035,
            'spent_on' => '1405/05/28',
            'covered_month' => '1405/03/10', // should normalize to 1405/03/01
            'bank_account_id' => $this->bank->id,
        ])->assertCreated()->json('data');

        $this->assertSame('1405/03/01', $khordad['covered_month_jalali']);
        $this->assertSame('خرداد 1405', $khordad['covered_month_label']);

        // Edit insurance covered_month to Tir
        $updated = $this->putJson("/api/v1/expenses/{$khordad['id']}", [
            'covered_month' => '1405/04/01',
            'title' => 'بیمه تیر ۱۴۰۵',
        ])->assertOk()->json('data');

        $this->assertSame('1405/04/01', $updated['covered_month_jalali']);
        $this->assertSame('تیر 1405', $updated['covered_month_label']);

        // Check insurance summary (2-month lag: Azar -> due month is Mehr)
        $summary = $this->getJson('/api/v1/expenses/insurance-summary')
            ->assertOk()
            ->json('data');

        $this->assertSame('1405/07/01', $summary['due_month_jalali']);
        $months = collect($summary['months'])->keyBy('month_jalali');
        $this->assertSame('paid', $months['1405/04/01']['status']);
        $this->assertSame('overdue', $months['1405/05/01']['status']);
        $this->assertSame('due', $months['1405/07/01']['status']);
        $this->assertSame('upcoming', $months['1405/08/01']['status']);
        $this->assertSame('upcoming', $months['1405/09/01']['status']);

        // Insurance is NEVER deducted from salaries!
        $slip = $this->postJson('/api/v1/salaries', [
            'user_id' => $this->baker->id,
            'period_start' => '1405/08/01',
            'base_amount' => 100_000_000,
            'paid_on' => '1405/09/28',
            'bank_account_id' => $this->bank->id,
        ])->assertCreated()->json('data');

        $this->assertEquals(100_000_000, $slip['net_amount']);
        $this->assertEquals(0, $slip['deduction']);
    }

    public function test_issue_scanner_insurance_uses_covered_month_with_2_month_lag(): void
    {
        // Sale in Mehr 1405 (2 months before Azar 1405)
        Carbon::setTestNow(Jalali::parse('1405/07/10')->setTime(12, 0));
        $dough = DoughEntry::create(['user_id' => $this->owner->id, 'bag_count' => 1]);
        $chane = ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => $this->owner->id,
            'chane_count' => 10,
            'normal_weight_kg' => 8.5,
            'nanino_weight_kg' => 0,
            'spray_flour_kg' => 0,
        ]);
        Sale::create([
            'chane_entry_id' => $chane->id,
            'user_id' => $this->owner->id,
            'quantity_sold' => 10,
            'unit_price' => 1000,
            'total_amount' => 10000,
            'payment_method' => 'card',
        ]);

        // On 28 Azar (2 days left in Azar), Mehr insurance is due -> warning
        Carbon::setTestNow(Jalali::parse('1405/09/28')->setTime(12, 0));
        $before = collect((new IssueScanner)->scan())
            ->first(fn ($i) => str_starts_with($i->key, 'monthly-insurance-'));
        $this->assertNotNull($before);

        // Recording insurance with covered_month = Mehr settles it
        Expense::create([
            'user_id' => $this->owner->id,
            'category' => 'insurance',
            'title' => 'بیمه مهر ۱۴۰۵',
            'amount' => 38_500_000,
            'spent_on' => Jalali::parse('1405/09/28'),
            'covered_month' => Jalali::parse('1405/07/01'),
        ]);

        $after = collect((new IssueScanner)->scan())
            ->first(fn ($i) => str_starts_with($i->key, 'monthly-insurance-'));
        $this->assertNull($after);
    }
}
