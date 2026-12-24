<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketplaceAnnualReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_annual_page_and_month_validation(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANNUAL-REPORT']);
        $this->actingAs($user)->get('/marketplace/analytics?report=annual&year='.now()->year.'&platform=shopee')
            ->assertOk()->assertViewIs('marketplace.analytics_annual')
            ->assertSee('Rincian bulanan')->assertSee('Export Excel');
        $this->actingAs($user)->getJson('/api/marketplace/analytics-annual-month?year=1999&month=13')
            ->assertUnprocessable()->assertJsonValidationErrors(['year', 'month']);
    }

    public function test_export_returns_an_excel_workbook(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANNUAL-EXPORT']);
        $rows = array_map(fn ($month) => [
            'month' => $month, 'status' => 'complete',
            'current' => ['gmv' => 100, 'orders' => 2, 'payout' => 80, 'fees' => 20, 'profit' => 10],
            'previous' => ['gmv' => 50, 'orders' => 1, 'payout' => 40, 'fees' => 10, 'profit' => 5],
        ], range(1, 12));
        $response = $this->actingAs($user)->post('/api/marketplace/analytics-annual-export', [
            'year' => now()->year, 'rows' => json_encode($rows),
        ]);
        $response->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringStartsWith('PK', $response->streamedContent());
    }
}
