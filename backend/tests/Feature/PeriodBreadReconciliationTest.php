<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\FlourAllocation;
use App\Models\Sale;
use App\Models\User;
use App\Support\Jalali;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A delivery period's quota, restated as loaves, against what the card
 * reader sold.
 *
 * Nanino is the measure because the reader is wired into it, so its loaf
 * is the one counted outside the shop: a period of 115 sacks at 64 loaves
 * a sack is 7,360 loaves, whatever shape they were actually baked in.
 */
class PeriodBreadReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);

        // 40kg sacks, 0.6 water, 1kg nanino loaves: 64.6kg of dough a sack,
        // which is 64 whole loaves.
        Bakery::first()->update([
            'flour_bag_weight_kg' => 40,
            'water_ratio' => 0.6,
            'salt_ratio' => 0.015,
            'dough_loss_ratio' => 0,
            // Proving is measured in ProofGainTest; here the
            // formula's own arithmetic is what is under test.
            'proof_gain_ratio' => 0,
            'nanino_chane_weight_kg' => 1,
            'normal_chane_weight_kg' => 0.85,
            'currency' => 'toman',
        ]);
        Money::forgetCache();

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    private function allocationOf(float $bags): FlourAllocation
    {
        // The *Jalali* month, not `now()->startOfMonth()`, which is the
        // Gregorian one. The periods run 5th→4th of the Shamsi month, so a
        // quota built from 1 August covers days that may not include
        // today — and `/flour-allocations/current`, which looks for the
        // period containing today, then finds nothing.
        //
        // That is why this test failed on 1405/06/08 and passed on the
        // days either side of it. It is the fourth time in this project
        // that a Gregorian month start has been used where the shop means
        // a Shamsi one.
        //
        // The Shamsi month was not enough either. On the first four days
        // of one, the quota covering today is the *previous* month's —
        // periods run 25th to the 4th — so «this month» built a quota
        // with no period containing today, and the file failed again on
        // the one day of the month when that is true. The rule now has a
        // name of its own rather than a fifth restatement here.
        $monthStart = FlourAllocation::monthStartFor(now());

        $allocation = FlourAllocation::create([
            'month_start' => $monthStart,
            'month_label' => Jalali::monthLabel($monthStart) ?? '',
            'total_bags' => $bags,
        ]);

        $allocation->syncPeriods();

        return $allocation->fresh('periods');
    }

    public function test_a_sack_of_flour_comes_to_sixty_four_loaves(): void
    {
        // Three periods of 115 sacks each, so one period is 115 sacks.
        $allocation = $this->allocationOf(345);
        $period = $allocation->periods->first();

        $this->assertSame(115.0, $allocation->bagsForPeriod($period));
        $this->assertSame(7360, $period->allocated_bread_count);
    }

    public function test_the_remainder_is_the_quota_less_what_the_reader_sold(): void
    {
        $allocation = $this->allocationOf(3);
        $period = $allocation->periods->first();

        // One sack a period: 64 loaves.
        $this->assertSame(64, $period->allocated_bread_count);

        $this->sellOnCard(55, within: $period->starts_on);

        $period = $period->fresh();
        $this->assertSame(55, $period->card_bread_count);
        $this->assertSame(9, $period->bread_remainder);
    }

    public function test_only_card_sales_count_towards_the_reader(): void
    {
        $allocation = $this->allocationOf(3);
        $period = $allocation->periods->first();

        $this->sellOnCard(20, within: $period->starts_on);
        $this->sell('cash', 30, within: $period->starts_on);
        $this->sell('charity', 5, within: $period->starts_on);

        $period = $period->fresh();

        // Only the reader's own count is the outside measure.
        $this->assertSame(20, $period->card_bread_count);
        $this->assertSame(44, $period->bread_remainder);
    }

    public function test_sales_outside_the_window_are_not_counted(): void
    {
        $allocation = $this->allocationOf(3);
        $period = $allocation->periods->first();

        $this->sellOnCard(10, within: $period->ends_on->copy()->addDays(3));

        $this->assertSame(0, $period->fresh()->card_bread_count);
    }

    public function test_the_card_turnover_is_reported(): void
    {
        $allocation = $this->allocationOf(3);
        $period = $allocation->periods->first();

        $this->sellOnCard(10, within: $period->starts_on, amount: 250_000);
        $this->sellOnCard(5, within: $period->starts_on, amount: 125_000);

        $this->assertSame(375_000.0, $period->fresh()->card_amount);
    }

    public function test_the_last_day_of_a_period_still_belongs_to_it(): void
    {
        $allocation = $this->allocationOf(3);
        $period = $allocation->periods->first();

        // The dates are stored at midnight, so a moment later in the day
        // used to fall outside the period it plainly belongs to — and the
        // quota screen said none was running.
        $lastDay = $period->ends_on->copy()->setTime(14, 30);

        $this->assertNotNull($allocation->periodFor($lastDay));
        $this->assertSame($period->id, $allocation->periodFor($lastDay)->id);
    }

    public function test_the_figures_reach_the_api(): void
    {
        $allocation = $this->allocationOf(3);
        $period = $allocation->periods->first();

        $this->sellOnCard(55, within: $period->starts_on);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/flour-allocations/current')
            ->assertOk()
            ->assertJsonPath('data.periods.0.allocated_bread_count', 64)
            ->assertJsonPath('data.periods.0.card_bread_count', 55)
            ->assertJsonPath('data.periods.0.bread_remainder', 9);
    }

    public function test_whole_period_returns_cumulative_totals_status_and_breakdown(): void
    {
        // Three periods of 10 sacks each => 640 loaves per period, 1920 total.
        $allocation = $this->allocationOf(30);
        $periods = $allocation->periods->sortBy('period_number')->values();

        // Period 1: sold 440 => +200 remaining
        $this->sellOnCard(440, within: $periods[0]->starts_on);
        // Period 2: sold 690 => -50 over quota
        $this->sellOnCard(690, within: $periods[1]->starts_on);
        // Period 3: sold 640 => 0 exact
        $this->sellOnCard(640, within: $periods[2]->starts_on);

        // Net: 1920 allowed - 1770 baked = +150 remaining.
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/flour-allocations/current')
            ->assertOk()
            ->assertJsonPath('data.whole_period.allocated_bread_count', 1920)
            ->assertJsonPath('data.whole_period.card_bread_count', 1770)
            ->assertJsonPath('data.whole_period.bread_remainder', 150)
            ->assertJsonPath('data.whole_period.status', 'remaining')
            ->assertJsonCount(3, 'data.whole_period.breakdown')
            ->assertJsonPath('data.whole_period.breakdown.0.bread_remainder', 200)
            ->assertJsonPath('data.whole_period.breakdown.1.bread_remainder', -50)
            ->assertJsonPath('data.whole_period.breakdown.2.bread_remainder', 0);
    }

    public function test_whole_period_status_turns_over_when_baked_exceeds_quota(): void
    {
        $allocation = $this->allocationOf(3); // 64 loaves per period, 192 total
        $periods = $allocation->periods->sortBy('period_number')->values();

        $this->sellOnCard(100, within: $periods[0]->starts_on);
        $this->sellOnCard(100, within: $periods[1]->starts_on);
        $this->sellOnCard(42, within: $periods[2]->starts_on);

        // 192 - 242 = -50 => over
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/flour-allocations/current')
            ->assertOk()
            ->assertJsonPath('data.whole_period.allocated_bread_count', 192)
            ->assertJsonPath('data.whole_period.card_bread_count', 242)
            ->assertJsonPath('data.whole_period.bread_remainder', -50)
            ->assertJsonPath('data.whole_period.status', 'over');
    }

    // ---------------------------------------------------------- helpers

    private function sellOnCard(int $breadCount, $within, float $amount = 100_000): void
    {
        $this->sell('card', $breadCount, $within, $amount);
    }

    private function sell(string $type, int $breadCount, $within, float $amount = 100_000): void
    {
        $dough = DoughEntry::create([
            'user_id' => $this->admin->id,
            'bag_count' => 1,
            'status' => 'processed',
        ]);

        $chane = ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => $this->admin->id,
            'chane_count' => $breadCount,
            'normal_weight_kg' => 0,
            'nanino_weight_kg' => 0,
            'spray_flour_kg' => 0,
            'status' => 'sold',
        ]);

        $sale = Sale::create([
            'chane_entry_id' => $chane->id,
            'user_id' => $this->admin->id,
            'payment_type' => $type,
            'bread_count' => $breadCount,
            'amount' => $amount,
        ]);

        // Sales are stamped by their creation time, so a row that belongs
        // to another day has to be moved there explicitly.
        $sale->forceFill(['created_at' => $within->copy()->addHours(9)])->saveQuietly();
    }
}
