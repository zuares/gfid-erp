<?php

namespace Tests\Feature;

use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\MarketplaceFinanceController;
use App\Models\Channel;
use App\Models\MarketplaceAdsDaily;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceIncomeAdSpendService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class MarketplaceIncomeAdSpendTest extends TestCase
{
    use RefreshDatabase;

    public function test_ad_spend_follows_store_platform_and_order_dates(): void
    {
        $stores = [];
        foreach (['SHP', 'shopee', 'tiktok'] as $index => $code) {
            $channel = Channel::firstOrCreate(['code' => $code], ['name' => $code]);
            $stores[] = Store::create([
                'channel_id' => $channel->id, 'code' => 'ADS'.$index,
                'name' => 'Store '.$index, 'is_active' => true,
            ]);
        }
        foreach ([
            [$stores[0]->id, '2026-11-10', 10000],
            [$stores[1]->id, '2026-11-11', 20000],
            [$stores[2]->id, '2026-11-10', 90000],
            [$stores[0]->id, '2026-12-01', 50000],
        ] as [$storeId, $date, $spend]) {
            MarketplaceAdsDaily::create(['store_id' => $storeId, 'date' => $date, 'spend' => $spend]);
        }
        $filters = [
            'platform' => 'shopee', 'order_date_from' => '2026-11-01', 'order_date_to' => '2026-11-30',
            'settlement_date_from' => '2026-12-01', 'settlement_date_to' => '2026-12-31',
        ];
        $request = Request::create('/', 'GET', $filters + ['tab' => 'semua']);
        $meta = app(MarketplaceController::class)->settlements($request)->getData(true)['meta'];
        $this->assertEquals(30000, $meta['kpi_ads_spend']);
        $this->assertTrue($meta['kpi_ads_has_data']);
        $this->assertSame('order', $meta['kpi_ads_date_basis']);
        $this->assertEquals(33300, $meta['kpi_ads_total_with_tax']);
        $this->assertEquals($meta['kpi_profit_before_ads'] - 33300, $meta['kpi_profit_after_ads']);
        $meta = app(MarketplaceFinanceController::class)->incomeProducts($request)->getData(true)['meta'];
        $this->assertEquals(30000, $meta['kpi_ads_spend']);
        $this->assertEquals($meta['total_profit'] - 33300, $meta['kpi_profit_after_ads']);

        $request = Request::create('/', 'GET', $filters + ['store_id' => $stores[0]->id]);
        $this->assertEquals(10000, app(MarketplaceIncomeAdSpendService::class)->summary($request)['kpi_ads_spend']);
        $request = Request::create('/', 'GET', ['settlement_date_from' => '2026-12-01', 'settlement_date_to' => '2026-12-31']);
        $this->assertEquals(50000, app(MarketplaceIncomeAdSpendService::class)->summary($request)['kpi_ads_spend']);
        $request = Request::create('/', 'GET', ['order_date_from' => '2027-01-01']);
        $this->assertFalse(app(MarketplaceIncomeAdSpendService::class)->summary($request)['kpi_ads_has_data']);
        $summary = app(MarketplaceIncomeAdSpendService::class)->profitSummary($request, 100000);
        $this->assertNull($summary['kpi_profit_after_ads']);
        $this->assertEquals(100000, $summary['kpi_profit_before_ads']);
    }

    public function test_profit_subtracts_ads_and_tax_once_without_flooring_losses(): void
    {
        $channel = Channel::firstOrCreate(['code' => 'shopee'], ['name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'LOSS', 'name' => 'Loss', 'is_active' => true]);
        MarketplaceAdsDaily::create(['store_id' => $store->id, 'date' => '2026-11-10', 'spend' => 30000]);
        $request = Request::create('/', 'GET', ['store_id' => $store->id, 'order_date_from' => '2026-11-01', 'order_date_to' => '2026-11-30']);
        $summary = app(MarketplaceIncomeAdSpendService::class)->profitSummary($request, 10000);
        $this->assertEquals(33300, $summary['kpi_ads_total_with_tax']);
        $this->assertEquals(-23300, $summary['kpi_profit_after_ads']);
    }
}
