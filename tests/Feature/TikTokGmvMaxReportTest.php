<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\MarketplaceAdsDaily;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderSettlement;
use App\Models\Store;
use App\Services\Marketplace\Ads\MarketplaceAdsSyncHealthService;
use App\Services\Marketplace\Ads\TikTokGmvMaxReportService;
use App\Services\Marketplace\MarketplaceIncomeAdSpendService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class TikTokGmvMaxReportTest extends TestCase
{
    use RefreshDatabase;

    private function store(): Store
    {
        $channel = Channel::firstOrCreate(['code' => 'tiktok'], ['name' => 'TikTok']);

        return Store::create(['channel_id' => $channel->id, 'code' => 'TT-ADS', 'name' => 'TikTok', 'is_active' => true, 'status' => 'active']);
    }

    private function connection(): array
    {
        return ['access_token' => 'test-token', 'advertiser_id' => '123', 'shop_id' => '456', 'cost_includes_tax' => true];
    }

    public function test_sync_uses_shop_overview_and_normalizes_tax(): void
    {
        $store = $this->store();
        Http::fake([
            'business-api.tiktok.com/*' => Http::response([
                'code' => 0, 'data' => [
                    'list' => [['dimensions' => ['stat_time_day' => '2026-11-10 00:00:00'],
                        'metrics' => ['cost' => '11100', 'currency' => 'IDR', 'orders' => '2', 'gross_revenue' => '50000']]],
                    'page_info' => ['total_page' => 1],
                ],
            ]),
        ]);
        $service = app(TikTokGmvMaxReportService::class);
        $date = CarbonImmutable::parse('2026-11-10');
        $this->assertSame(1, $service->sync($store, $this->connection(), $date, $date));
        $this->assertSame(1, $service->sync($store, $this->connection(), $date, $date));
        $this->assertDatabaseCount('marketplace_ads_dailies', 1);
        $this->assertEquals(10000, MarketplaceAdsDaily::firstOrFail()->spend);
        $health = app(MarketplaceAdsSyncHealthService::class);
        $this->assertSame('healthy', $health->coverage($store->id, $health::TIKTOK_GMV_MAX,
            '2026-11-10', '2026-11-10')['2026-11-10']['state']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/open_api/v2.0/gmv_max/report/get/')
            && $r->hasHeader('Access-Token', 'test-token')
            && json_decode($r['store_ids'], true) === ['456']
            && $r['report_type'] === 'OVERVIEW');
    }

    public function test_complete_empty_report_replaces_stale_spend_with_verified_zero(): void
    {
        $store = $this->store();
        MarketplaceAdsDaily::create(['store_id' => $store->id, 'date' => '2026-11-10', 'spend' => 5000,
            'raw_json' => ['source' => 'tiktok_business_gmv_max']]);
        Http::fake(['business-api.tiktok.com/*' => Http::response([
            'code' => 0, 'data' => ['list' => [], 'page_info' => ['total_page' => 1]],
        ])]);

        $day = CarbonImmutable::parse('2026-11-10');
        $this->assertSame(1, app(TikTokGmvMaxReportService::class)->sync($store, $this->connection(), $day, $day));
        $this->assertEquals(0, MarketplaceAdsDaily::firstOrFail()->spend);
        $health = app(MarketplaceAdsSyncHealthService::class);
        $this->assertSame('healthy', $health->coverage($store->id, $health::TIKTOK_GMV_MAX,
            '2026-11-10', '2026-11-10')['2026-11-10']['state']);
    }

    public function test_non_idr_report_does_not_overwrite_data(): void
    {
        $store = $this->store();
        Http::fake(['business-api.tiktok.com/*' => Http::response([
            'code' => 0, 'data' => ['list' => [
                ['dimensions' => ['stat_time_day' => '2026-11-10'], 'metrics' => ['cost' => '10', 'currency' => 'USD']],
            ], 'page_info' => ['total_page' => 1]],
        ])]);
        $this->expectException(RuntimeException::class);
        app(TikTokGmvMaxReportService::class)->sync($store, $this->connection(),
            CarbonImmutable::parse('2026-11-10'), CarbonImmutable::parse('2026-11-10'));
    }

    public function test_income_uses_finance_fallback_without_adding_daily_twice(): void
    {
        config(['marketplace.ads_vat_percent' => 11]);
        $store = $this->store();
        $order = MarketplaceOrder::create([
            'store_id' => $store->id, 'external_order_id' => 'TT-1', 'channel_order_id' => 'TT-1',
            'ordered_at' => '2026-11-10 12:00:00', 'order_date' => '2026-11-10',
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id, 'order_id' => $order->id, 'channel_order_id' => 'TT-1',
            'ad_cost' => 11100, 'settlement_time' => '2026-11-12 12:00:00',
        ]);
        $request = Request::create('/', 'GET', ['platform' => 'tiktok', 'store_id' => $store->id,
            'order_date_from' => '2026-11-10', 'order_date_to' => '2026-11-10']);
        $service = app(MarketplaceIncomeAdSpendService::class);
        $this->assertEquals(10000, $service->summary($request)['kpi_ads_spend']);
        $summary = $service->profitSummary($request, 50000, 11100);
        $this->assertEquals(11100, $summary['kpi_ads_total_with_tax']);
        $this->assertEquals(61100, $summary['kpi_profit_before_ads']);
        $this->assertEquals(50000, $summary['kpi_profit_after_ads']);
        MarketplaceAdsDaily::create(['store_id' => $store->id, 'date' => '2026-11-10', 'spend' => 12000]);
        $this->assertEquals(12000, $service->summary($request)['kpi_ads_spend']);
    }
}
