<?php

namespace Tests\Feature;

use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\MarketplaceFinanceController;
use App\Models\Channel;
use App\Models\Item;
use App\Models\MarketplaceAdsDaily;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class MarketplaceIncomeProfitAuditTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(array $orderValues = [], array $settlementValues = []): array
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'AUD', 'name' => 'Audit', 'is_active' => true]);
        $item = Item::create(['code' => 'AUD', 'name' => 'Audit']);
        $order = MarketplaceOrder::create(array_merge([
            'store_id' => $store->id, 'channel_order_id' => 'AUD-1', 'external_order_id' => 'AUD-1',
            'order_status' => 'RETURNED', 'order_date' => '2026-11-10', 'ordered_at' => '2026-11-10',
            'subtotal_items' => 200000,
        ], $orderValues));
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id, 'order_id' => $order->id, 'internal_item_id' => $item->id,
            'qty' => 2, 'hpp_snapshot' => 60000, 'hpp_total_snapshot' => 120000,
        ]);
        $settlement = MarketplaceOrderSettlement::create(array_merge([
            'store_id' => $store->id, 'order_id' => $order->id, 'channel_order_id' => 'AUD-1',
            'buyer_payment_amount' => 200000, 'final_income' => 95000, 'drc_adjustable_refund' => 100000,
            'settlement_time' => '2026-11-12',
        ], $settlementValues));

        return compact('store', 'order', 'settlement');
    }

    private function requestFor(Store $store, array $filters = []): Request
    {
        return Request::create('/', 'GET', array_merge([
            'tab' => 'semua', 'store_id' => $store->id,
            'order_date_from' => '2026-11-01', 'order_date_to' => '2026-11-30',
        ], $filters));
    }

    private function meta(Request $request): array
    {
        return app(MarketplaceController::class)->settlements($request)->getData(true)['meta'];
    }

    public function test_failed_shopee_logistics_keeps_cost_until_review(): void
    {
        $f = $this->fixture([
            'order_status' => 'CANCELLED', 'delivery_failed' => false,
            'raw_json' => ['package_list' => [['logistics_status' => 'LOGISTICS_DELIVERY_FAILED']]],
        ], ['final_income' => 190000, 'drc_adjustable_refund' => 0]);
        $request = $this->requestFor($f['store']);
        $meta = $this->meta($request);
        $products = app(MarketplaceFinanceController::class)->incomeProducts($request)->getData(true)['meta'];
        $this->assertEquals(0, $meta['kpi_net']);
        $this->assertEquals(120000, $meta['kpi_cogs']);
        $this->assertEquals(120000, $meta['kpi_return_cogs_pending_review']);
        $this->assertEquals(120000, $products['total_cogs']);
        $this->assertTrue($meta['kpi_profit_is_provisional']);
    }

    public function test_refund_without_final_settlement_is_reported_separately(): void
    {
        $f = $this->fixture([], ['settlement_time' => null, 'final_income' => -8000]);
        $meta = $this->meta($this->requestFor($f['store']));
        $this->assertEquals(0, $meta['kpi_net']);
        $this->assertEquals(100000, $meta['kpi_return_refund_unsettled']);
        $this->assertEquals(1, $meta['kpi_return_unsettled_count']);
        $this->assertTrue($meta['kpi_profit_is_provisional']);
    }

    public function test_failed_tracking_is_in_return_tab_even_without_settlement(): void
    {
        $f = $this->fixture([
            'order_status' => 'SHIPPED', 'tracking_status' => 'LOGISTICS_DELIVERY_FAILED',
        ], ['drc_adjustable_refund' => 0]);
        $request = $this->requestFor($f['store'], ['tab' => 'batal_return']);
        $this->assertEquals(1, $this->meta($request)['kpi_count']);
        $f['settlement']->delete();
        $meta = $this->meta($request);
        $this->assertEquals(1, $meta['kpi_count']);
        $this->assertEquals(120000, $meta['kpi_return_cogs_pending_review']);
    }

    public function test_status_and_search_subsets_do_not_deduct_store_ads(): void
    {
        config(['marketplace.ads_vat_percent' => 11]);
        $f = $this->fixture();
        MarketplaceAdsDaily::create(['store_id' => $f['store']->id, 'date' => '2026-11-10', 'spend' => 10000]);
        $all = $this->meta($this->requestFor($f['store']));
        $returns = $this->meta($this->requestFor($f['store'], ['tab' => 'batal_return']));
        $search = $this->meta($this->requestFor($f['store'], ['search' => 'AUD-1']));
        $this->assertEquals('applied', $all['kpi_ads_scope']);
        $this->assertEquals($all['kpi_profit_before_ads'] - 11100, $all['kpi_profit_after_ads']);
        foreach ([$returns, $search] as $partial) {
            $this->assertEquals('store_info_only', $partial['kpi_ads_scope']);
            $this->assertEquals(10000, $partial['kpi_ads_spend']);
            $this->assertNull($partial['kpi_profit_after_ads']);
        }
    }

    public function test_known_reconciliation_mismatch_excludes_net_in_both_views(): void
    {
        $f = $this->fixture();
        $f['settlement']->forceFill([
            'data_quality_flags' => ['income_import_reconciliation' => ['status' => 'mismatch']],
        ])->saveQuietly();
        $request = $this->requestFor($f['store']);
        $meta = $this->meta($request);
        $products = app(MarketplaceFinanceController::class)->incomeProducts($request)->getData(true)['meta'];
        $this->assertEquals(0, $meta['kpi_net']);
        $this->assertEquals(1, $meta['kpi_settlement_mismatch_count']);
        $this->assertTrue($meta['kpi_profit_is_provisional']);
        $this->assertEquals(1, $products['settlement_mismatch_count']);
        $this->assertTrue($products['profit_is_provisional']);
        $this->assertEquals(-120000, $products['total_profit']);
    }

    public function test_quality_refresh_preserves_and_rechecks_import_reconciliation(): void
    {
        $f = $this->fixture();
        $settlement = $f['settlement'];
        $settlement->forceFill([
            'data_quality_flags' => ['income_import_reconciliation' => [
                'imported_net_payout' => 80000, 'status' => 'mismatch',
            ]],
        ])->saveQuietly();
        $quality = app(\App\Services\Marketplace\MarketplaceFinancialDataQualityService::class);
        $quality->refreshSettlement($settlement);
        $this->assertSame('mismatch', $settlement->fresh()->data_quality_flags['income_import_reconciliation']['status']);
        $settlement->forceFill(['final_income' => 80000])->saveQuietly();
        $quality->refreshSettlement($settlement);
        $this->assertSame('matched', $settlement->fresh()->data_quality_flags['income_import_reconciliation']['status']);
        $meta = $this->meta($this->requestFor($f['store']));
        $this->assertEquals(80000, $meta['kpi_net']);
        $this->assertEquals(0, $meta['kpi_settlement_mismatch_count']);
    }
}
