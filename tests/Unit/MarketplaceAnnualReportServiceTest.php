<?php

namespace Tests\Unit;

use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use App\Services\Marketplace\MarketplaceAnnualReportService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class MarketplaceAnnualReportServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_year_overview_uses_grouped_totals_and_aligns_partial_comparisons(): void
    {
        CarbonImmutable::setTestNow('2026-03-12');
        $calls = [];
        $analytics = $this->createMock(MarketplaceAnalyticsSummaryService::class);
        $analytics->expects($this->exactly(3))->method('reportMonthlyTotals')
            ->willReturnCallback(function ($filters, $cash = true) use (&$calls) {
                $calls[] = [$filters, $cash];
                return ['2026-03' => ['gmv' => 120, 'orders' => 2, 'payout' => 90, 'fees' => 10],
                    '2026-02' => ['gmv' => 100], '2025-03' => ['gmv' => 80]];
            });
        $analytics->expects($this->never())->method('reportSnapshot');
        $rows = (new MarketplaceAnnualReportService($analytics))->year(2026, ['platform' => 'shopee']);
        $this->assertSame('2025-12-01', $calls[0][0]['date_from']);
        $this->assertSame('2025-03-12', $calls[1][0]['date_to']);
        $this->assertSame('2026-02-12', $calls[2][0]['date_to']);
        $this->assertFalse($calls[2][1]);
        $this->assertSame('partial', $rows[2]['status']);
        $this->assertSame(80, $rows[2]['previous']['gmv']);
        $this->assertSame('future', $rows[3]['status']);
    }

    public function test_financial_year_uses_ledger_values_for_profit(): void
    {
        CarbonImmutable::setTestNow('2026-03-12');
        $analytics = $this->createMock(MarketplaceAnalyticsSummaryService::class);
        $analytics->expects($this->once())->method('reportProfitMonths')
            ->with(['date_from' => '2025-01-01', 'date_to' => '2025-03-12'])
            ->willReturn(['2025-03' => ['net_sales' => 100, 'estimated_payout' => 80,
                'cogs' => 40, 'ad_cost' => 10, 'incomplete_days' => 1]]);
        $result = (new MarketplaceAnnualReportService($analytics))->financialYear(2026, [], true);
        $this->assertSame(40.0, $result['2025-03']['gross_profit']);
        $this->assertSame(30.0, $result['2025-03']['profit']);
        $this->assertTrue($result['2025-03']['incomplete']);
    }

    public function test_running_month_compares_equivalent_dates_and_preserves_scope(): void
    {
        CarbonImmutable::setTestNow('2026-12-24 10:00:00');
        $calls = [];
        $analytics = $this->createMock(MarketplaceAnalyticsSummaryService::class);
        $analytics->expects($this->exactly(3))->method('reportSnapshot')->willReturnCallback(function ($filters) use (&$calls) {
            $calls[] = $filters;
            return ['gmv' => 100, 'placed_order_count' => 3, 'cash_payout' => 80,
                'marketplace_fees_actual' => 12, 'affiliate_fees_actual' => 2, 'operating_profit' => 20];
        });
        $result = (new MarketplaceAnnualReportService($analytics))->month(2026, 12, ['platform' => 'shopee']);
        $this->assertSame('partial', $result['status']);
        $this->assertSame('2026-12-24', $result['date_to']);
        $this->assertSame('2025-12-24', $calls[1]['date_to']);
        $this->assertSame('2026-11-24', $calls[2]['date_to']);
        $this->assertSame('shopee', $calls[0]['platform']);
        $this->assertSame(14.0, $result['current']['fees']);
        $this->assertSame(3, $result['current']['orders']);
    }

    public function test_completed_leap_month_uses_full_previous_month(): void
    {
        CarbonImmutable::setTestNow('2025-03-01');
        $calls = [];
        $analytics = $this->createMock(MarketplaceAnalyticsSummaryService::class);
        $analytics->method('reportSnapshot')->willReturnCallback(function ($filters) use (&$calls) {
            $calls[] = $filters;
            return [];
        });
        $result = (new MarketplaceAnnualReportService($analytics))->month(2024, 2, []);
        $this->assertSame('complete', $result['status']);
        $this->assertSame('2024-02-29', $calls[0]['date_to']);
        $this->assertSame('2023-02-28', $calls[1]['date_to']);
    }

    public function test_future_month_does_not_query_analytics(): void
    {
        CarbonImmutable::setTestNow('2026-02-10');
        $analytics = $this->createMock(MarketplaceAnalyticsSummaryService::class);
        $analytics->expects($this->never())->method('reportSnapshot');
        $result = (new MarketplaceAnnualReportService($analytics))->month(2026, 3, []);
        $this->assertSame('future', $result['status']);
        $this->assertNull($result['current']);
    }

    public function test_inline_detail_loads_only_the_selected_month_and_keeps_ledger_values(): void
    {
        CarbonImmutable::setTestNow('2026-12-24');
        $analytics = $this->createMock(MarketplaceAnalyticsSummaryService::class);
        $analytics->expects($this->once())->method('reportSnapshot')
            ->with(['platform' => 'shopee', 'date_from' => '2026-12-01', 'date_to' => '2026-12-24'])
            ->willReturn([
                'gmv' => 100, 'net_profit_after_ads' => 20, 'margin_after_ads' => 20,
                'ads_data_quality' => ['is_complete' => true, 'extra' => 'unused'],
                'profit_ledger' => ['cogs' => 40, 'profit_before_ads' => 30, 'ad_cost' => 10, 'is_incomplete' => false, 'extra' => 1],
            ]);
        $report = new MarketplaceAnnualReportService($analytics);
        $result = $report->monthDetail(2026, 12, ['platform' => 'shopee']);
        $this->assertSame('partial', $result['status']);
        $this->assertSame(20, $result['current']['net_profit_after_ads']);
        $this->assertTrue($result['current']['ads_data_quality']['is_complete']);
        $this->assertArrayNotHasKey('extra', $result['current']['profit_ledger']);
    }

    public function test_inline_future_month_does_not_query_analytics(): void
    {
        CarbonImmutable::setTestNow('2026-02-10');
        $analytics = $this->createMock(MarketplaceAnalyticsSummaryService::class);
        $analytics->expects($this->never())->method('reportSnapshot');
        $result = (new MarketplaceAnnualReportService($analytics))->monthDetail(2026, 3, []);
        $this->assertSame('future', $result['status']);
        $this->assertNull($result['current']);
    }
}
