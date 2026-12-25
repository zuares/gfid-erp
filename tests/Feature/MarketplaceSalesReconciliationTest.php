<?php

namespace Tests\Feature;

use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use App\Services\Marketplace\MarketplaceSalesReconciliationService;
use Mockery;
use Tests\TestCase;

class MarketplaceSalesReconciliationTest extends TestCase
{
    public function test_audit_flags_a_detail_or_source_difference(): void
    {
        $day = [
            'date' => '2026-12-24', 'net_sales' => 100000, 'payout' => 80000,
            'hpp' => 40000, 'gross_profit' => 40000, 'ad_cost' => 11100,
            'ad_cost_before_tax' => 10000, 'ad_cost_vat' => 1100,
            'operating_profit' => 28900, 'sales_profit_quality' => ['is_estimated' => false],
        ];
        $kpi = [
            'net_order_revenue' => 100000, 'estimated_payout' => 80000, 'hpp_total' => 40000,
            'estimated_gross_profit' => 40000, 'ad_cost' => 11100, 'estimated_net_profit' => 28900,
        ];
        $detail = array_merge($kpi, ['ad_cost' => 9999]);
        $analytics = Mockery::mock(MarketplaceAnalyticsSummaryService::class);
        $analytics->shouldReceive('salesReconciliationSnapshot')->once()->andReturn(['day' => $day, 'kpi' => $kpi]);
        $analytics->shouldReceive('salesDaySnapshot')->once()->andReturn($detail);
        $analytics->shouldReceive('salesAdsSourceTotal')->once()->andReturn([
            'before_tax' => 10000, 'tax' => 1100, 'total' => 11100,
        ]);

        $result = (new MarketplaceSalesReconciliationService($analytics))->audit('2026-12-24', 5);
        $this->assertSame('mismatch', $result['status']);
        $this->assertFalse($result['checks']['ads']['ok']);
    }

    public function test_command_rejects_invalid_dates_and_conflicting_scopes(): void
    {
        $this->artisan('marketplace:audit-sales-reconciliation', ['--date' => '2026-02-31'])->assertExitCode(2);
        $this->artisan('marketplace:audit-sales-reconciliation', ['--store' => 5, '--all-stores' => true])->assertExitCode(2);
    }
}
