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
}
