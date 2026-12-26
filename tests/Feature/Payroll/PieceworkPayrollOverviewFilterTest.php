<?php

namespace Tests\Feature\Payroll;

use App\Models\PieceworkPayrollPeriod;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PieceworkPayrollOverviewFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_defaults_to_draft_periods(): void
    {
        $this->travelTo(Carbon::parse('2026-10-02 10:00:00', 'Asia/Jakarta'));
        $user = User::factory()->create([
            'role' => 'owner',
            'employee_code' => 'PAYROLL-OVERVIEW-FILTER',
        ]);
        $draft = $this->makePeriod('2026-10-01', 'draft');
        $final = $this->makePeriod('2026-10-02', 'final');

        $response = $this->actingAs($user)->get(route('payroll.piecework.overview'));

        $response->assertOk()
            ->assertSee('ID #' . $draft->id)
            ->assertDontSee('ID #' . $final->id)
            ->assertSee('value="draft" selected', false);
    }

    public function test_overview_can_filter_final_and_paid_periods(): void
    {
        $user = User::factory()->create([
            'role' => 'owner',
            'employee_code' => 'PAYROLL-OVERVIEW-FILTER-2',
        ]);
        $draft = $this->makePeriod('2026-10-01', 'draft');
        $final = $this->makePeriod('2026-10-08', 'final');
        $paid = $this->makePeriod('2026-10-15', 'final', true);

        $finalResponse = $this->actingAs($user)->get(route('payroll.piecework.overview', [
            'status' => 'final',
            'from' => '2026-10-01',
            'to' => '2026-10-15',
        ]));
        $finalResponse->assertOk()
            ->assertDontSee('ID #' . $draft->id)
            ->assertSee('ID #' . $final->id)
            ->assertSee('ID #' . $paid->id);

        $paidResponse = $this->actingAs($user)->get(route('payroll.piecework.overview', [
            'status' => 'paid',
            'from' => '2026-10-01',
            'to' => '2026-10-15',
        ]));
        $paidResponse->assertOk()
            ->assertDontSee('ID #' . $draft->id)
            ->assertDontSee('ID #' . $final->id)
            ->assertSee('ID #' . $paid->id);
    }

    public function test_default_date_range_is_yesterday_and_today_and_can_be_overridden(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 00:15:00', 'Asia/Jakarta'));
        $user = User::factory()->create([
            'role' => 'owner',
            'employee_code' => 'PAYROLL-OVERVIEW-DATES',
        ]);
        $older = $this->makePeriod('2026-12-30', 'draft');
        $yesterday = $this->makePeriod('2026-12-31', 'draft');
        $today = $this->makePeriod('2027-01-01', 'draft');
        $tomorrow = $this->makePeriod('2027-01-02', 'draft');

        $this->actingAs($user)->get(route('payroll.piecework.overview'))
            ->assertOk()
            ->assertViewHas('filterFrom', '2026-12-31')
            ->assertViewHas('filterTo', '2027-01-01')
            ->assertSee('ID #' . $yesterday->id)
            ->assertSee('ID #' . $today->id)
            ->assertDontSee('ID #' . $older->id)
            ->assertDontSee('ID #' . $tomorrow->id);

        $this->get(route('payroll.piecework.overview', [
            'from' => '2026-12-30',
            'to' => '2026-12-30',
        ]))->assertOk()
            ->assertViewHas('filterFrom', '2026-12-30')
            ->assertViewHas('filterTo', '2026-12-30')
            ->assertSee('ID #' . $older->id)
            ->assertDontSee('ID #' . $today->id);
    }

    private function makePeriod(string $start, string $status, bool $paid = false): PieceworkPayrollPeriod
    {
        return PieceworkPayrollPeriod::create([
            'module' => 'cutting',
            'period_start' => $start,
            'period_end' => $start,
            'status' => $status,
            'total_amount' => 0,
            'paid_at' => $paid ? '2026-10-16 10:00:00' : null,
        ]);
    }
}
