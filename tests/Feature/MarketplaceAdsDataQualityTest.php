<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\Store;
use App\Services\Marketplace\Ads\MarketplaceAdsDataQualityService;
use App\Services\Marketplace\Ads\MarketplaceAdsSyncHealthService;
use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketplaceAdsDataQualityTest extends TestCase
{
    use RefreshDatabase;

    private function store(string $code): Store
    {
        $channel = Channel::firstOrCreate(['code' => $code], ['name' => $code]);

        return Store::create([
            'channel_id' => $channel->id, 'code' => 'QUALITY-'.$code,
            'name' => $code, 'status' => 'active', 'is_active' => true,
        ]);
    }

    private function filters(array $ids, string $from, string $to): array
    {
        return ['store_ids' => $ids, 'date_from' => $from, 'date_to' => $to];
    }

    public function test_zero_requires_successful_final_sync_for_each_required_source(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 12:00:00'));
        $store = $this->store('shopee');
        $health = app(MarketplaceAdsSyncHealthService::class);
        $quality = app(MarketplaceAdsDataQualityService::class);
        $filters = $this->filters([$store->id], '2026-12-22', '2026-12-24');

        $health->track($store->id, $health::SHOPEE_DAILY, '2026-12-22', '2026-12-24', fn () => []);
        $result = $quality->evaluate($filters, []);
        $this->assertSame('unavailable', $result['total']['status']);
        $this->assertFalse($result['total']['has_data']);

        $health->track($store->id, $health::SHOPEE_WALLET, '2026-12-22', '2026-12-24', fn () => []);
        $this->assertFalse($quality->evaluate($filters, [])['days']['2026-12-22']['is_complete']);
        $health->track($store->id, $health::SHOPEE_GMS, '2026-12-22', '2026-12-24', fn () => []);
        $result = $quality->evaluate($filters, []);
        $this->assertSame('estimated', $result['total']['status']);
        $this->assertSame('zero', $result['days']['2026-12-22']['status']);
        $this->assertTrue($result['days']['2026-12-22']['is_complete']);
        $this->assertSame(1, $result['days']['2026-12-22']['zero']);
        $this->assertSame(1, $result['days']['2026-12-24']['estimated']);
        $this->assertSame('estimated', $result['days']['2026-12-24']['status']);
    }

    public function test_facts_without_coverage_and_fallbacks_remain_provisional(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 12:00:00'));
        $shopee = $this->store('shopee');
        $tiktok = $this->store('tiktok');
        $health = app(MarketplaceAdsSyncHealthService::class);
        $health->track($shopee->id, $health::SHOPEE_DAILY, '2026-12-22', '2026-12-22', fn () => []);
        $health->track($shopee->id, $health::SHOPEE_GMS, '2026-12-22', '2026-12-22', fn () => []);
        $quality = app(MarketplaceAdsDataQualityService::class);
        $result = $quality->evaluate($this->filters([$shopee->id, $tiktok->id], '2026-12-22', '2026-12-23'), [
            ['store_id' => $shopee->id, 'date' => '2026-12-22', 'spend' => 100, 'source' => 'ads_api_or_import'],
            ['store_id' => $shopee->id, 'date' => '2026-12-23', 'spend' => 50, 'source' => 'platform_transaction_fallback', 'is_estimate' => true],
            ['store_id' => $tiktok->id, 'date' => '2026-12-22', 'spend' => 20, 'source' => 'settlement_fallback'],
        ]);
        $this->assertSame(1, $result['total']['available']);
        $this->assertSame(2, $result['total']['estimated']);
        $this->assertSame(1, $result['total']['missing']);
        $this->assertSame('partial', $result['total']['status']);
        $this->assertSame('estimated', $result['stores'][$shopee->id]['status']);
        $this->assertSame('partial', $result['stores'][$tiktok->id]['status']);
    }

    public function test_latest_failed_sync_does_not_establish_zero(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 12:00:00'));
        $store = $this->store('tiktok');
        $health = app(MarketplaceAdsSyncHealthService::class);
        $health->track($store->id, $health::TIKTOK_GMV_MAX, '2026-12-22', '2026-12-22', fn () => []);
        try {
            $health->track($store->id, $health::TIKTOK_GMV_MAX, '2026-12-22', '2026-12-22', fn () => throw new \RuntimeException);
        } catch (\RuntimeException) {
        }
        $result = app(MarketplaceAdsDataQualityService::class)->evaluate($this->filters([$store->id], '2026-12-22', '2026-12-22'), []);
        $this->assertSame('unavailable', $result['total']['status']);
    }

    public function test_tiktok_finance_sync_alone_cannot_verify_zero_ad_spend(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 12:00:00'));
        $store = $this->store('tiktok');
        $health = app(MarketplaceAdsSyncHealthService::class);
        $health->track($store->id, $health::TIKTOK_FINANCE, '2026-12-22', '2026-12-22', fn () => []);

        $quality = app(MarketplaceAdsDataQualityService::class)->evaluate(
            $this->filters([$store->id], '2026-12-22', '2026-12-22'), []
        );
        $this->assertSame('unavailable', $quality['days']['2026-12-22']['status']);
        $this->assertSame(1, $quality['total']['missing']);
    }

    public function test_long_ranges_are_explicitly_incomplete_when_assessment_is_capped(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 12:00:00'));
        $store = $this->store('tiktok');
        $health = app(MarketplaceAdsSyncHealthService::class);
        $health->track($store->id, $health::TIKTOK_GMV_MAX, '2025-01-01', '2026-12-23', fn () => []);
        $result = app(MarketplaceAdsDataQualityService::class)->evaluate($this->filters([$store->id], '2025-01-01', '2026-12-23'), []);
        $this->assertTrue($result['total']['truncated']);
        $this->assertSame('partial', $result['total']['status']);
        $this->assertCount(366, $result['days']);
    }

    public function test_daily_ledger_and_fee_kpis_preserve_missing_and_verified_zero(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 12:00:00'));
        config(['cache.default' => 'array']);
        $store = $this->store('tiktok');
        foreach (['2026-12-22', '2026-12-23'] as $date) {
            MarketplaceOrder::create([
                'store_id' => $store->id, 'external_order_id' => 'QUALITY-'.$date,
                'channel_order_id' => 'QUALITY-'.$date, 'order_status' => 'PAID',
                'status' => 'paid', 'total_amount' => 100000, 'total_paid_customer' => 100000,
                'subtotal_items' => 100000, 'order_date' => $date.' 10:00:00',
                'ordered_at' => $date.' 10:00:00', 'raw_json' => [],
            ]);
        }
        $health = app(MarketplaceAdsSyncHealthService::class);
        $health->track($store->id, $health::TIKTOK_GMV_MAX, '2026-12-22', '2026-12-22', fn () => []);
        $filters = $this->filters([$store->id], '2026-12-22', '2026-12-23') + ['store_id' => $store->id];
        $service = app(MarketplaceAnalyticsSummaryService::class);
        $summary = $service->summary($filters);
        $this->assertSame('partial', $summary['current']['ads_data_quality']['status']);
        $this->assertFalse($summary['current']['ads_data_quality']['is_complete']);
        foreach (['2026-12-22' => 'zero', '2026-12-23' => 'unavailable'] as $date => $status) {
            $day = $service->kpis(array_merge($filters, ['date_from' => $date, 'date_to' => $date]));
            $this->assertSame($status, $day['current']['ads_data_quality']['status']);
        }
        $fees = $service->cashOrders(array_merge($filters, ['date_from' => '2026-12-23']), 1, 50, 'settled')['fee_kpis'];
        $this->assertFalse($fees['is_profit_available']);
        $this->assertSame('unavailable', $fees['ads_data_quality']['status']);
    }
}
