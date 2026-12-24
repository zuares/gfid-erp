<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketplaceAnalyticsPeriodPickerTest extends TestCase
{
    use RefreshDatabase;

    public function test_monthly_and_annual_reports_share_the_period_picker(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'PERIOD-PICKER']);

        $this->actingAs($user)->get('/marketplace/analytics?date_from=2024-02-01&date_to=2024-02-29')
            ->assertOk()
            ->assertSee('id="analytics-period-picker"', false)
            ->assertSee('data-gf-period-view="month"', false)
            ->assertSee('Februari 2024')
            ->assertSee('Tentukan rentang tanggal')
            ->assertDontSee('data-report-annual', false);

        $this->actingAs($user)->get('/marketplace/analytics?report=annual&year=2024')
            ->assertOk()
            ->assertSee('id="analytics-period-picker"', false)
            ->assertSee('data-gf-period-view="year"', false)
            ->assertSee('Berdasarkan Tahun')
            ->assertSee('Rincian bulanan')
            ->assertDontSee('data-report-monthly', false);
    }
}
