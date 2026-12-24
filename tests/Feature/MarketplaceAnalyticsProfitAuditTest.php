<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\MarketplaceBooking;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\MarketplaceReturn;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketplaceAnalyticsProfitAuditTest extends TestCase
{
    use RefreshDatabase;

    private array $filters = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'compare_mode' => 'prev_month'];

    public function test_cash_hpp_and_store_profit_reconcile_despite_complete_pending_settlements(): void
    {
        $first = $this->store('A');
        $second = $this->store('B');
        $this->orderWithCost($first, 'COMPLETED', 40000, 70000);
        $pending = $this->orderWithCost($first, 'TO_CONFIRM_RECEIVE', 30000, 65000);
        $this->estimate($pending, 60000);
        $this->orderWithCost($second, 'COMPLETED', 20000, 90000);
        $this->orderWithCost($second, 'TO_CONFIRM_RECEIVE', 10000, 90000);
        DB::table('marketplace_ads_dailies')->insert([
            'store_id' => $first->id, 'date' => '2026-11-15', 'spend' => 10000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $service = app(MarketplaceAnalyticsSummaryService::class);
        $result = $service->summary($this->filters);
        $current = $result['current'];
        $this->assertEquals(60000, $current['hpp_settled']);
        $this->assertEquals(40000, $current['hpp_unsettled']);
        $this->assertEquals(160000, $current['cash_payout']);
        $this->assertEquals(150000, $current['estimated_unsettled_payout']);
        $this->assertEquals(198900, $current['estimated_profit']);
        $this->assertEquals(88900, $current['operating_profit']);
        $kpis = $service->kpis($this->filters)['current'];
        ksort($current);
        ksort($kpis);
        $this->assertSame($current, $kpis);
        foreach (['operating_profit', 'estimated_profit', 'hpp_settled', 'hpp_total', 'ad_cost'] as $key) {
            $this->assertEqualsWithDelta($current[$key], array_sum(array_column($result['stores'], $key)), 0.01, $key);
        }
        $this->assertFalse($current['overhead_included']);
        $this->assertFalse($current['profit_is_final']);
    }

    public function test_total_cost_snapshot_and_legacy_order_date_are_not_dropped(): void
    {
        $order = $this->orderWithCost($this->store('TOTAL'), 'COMPLETED', 20000, 80000);
        $order->update(['ordered_at' => null]);
        MarketplaceOrderItem::where('marketplace_order_id', $order->id)->update(['qty' => 2, 'hpp_total_snapshot' => 60000]);
        $current = app(MarketplaceAnalyticsSummaryService::class)->kpis($this->filters)['current'];
        $this->assertEquals(60000, $current['hpp_total']);
        $this->assertEquals(60000, $current['hpp_settled']);
        $this->assertEquals(20000, $current['estimated_profit']);
        $this->assertEquals(20000, $current['operating_profit']);
    }

    public function test_zero_placeholder_payment_does_not_erase_pending_order_revenue(): void
    {
        $order = $this->orderWithCost($this->store('ZERO'), 'SHIPPED', 40000, 0);
        MarketplaceOrderSettlement::where('order_id', $order->id)->update(['buyer_payment_amount' => 0, 'settlement_time' => null]);
        $current = app(MarketplaceAnalyticsSummaryService::class)->kpis($this->filters)['current'];
        $this->assertEquals(100000, $current['cash_unsettled_order_revenue']);
        $this->assertEquals(75000, $current['estimated_unsettled_payout']);
        $this->assertEquals(35000, $current['estimated_profit']);
    }

    public function test_partially_missing_hpp_is_reported_even_when_order_is_marked_ready(): void
    {
        $order = $this->orderWithCost($this->store('GAP'), 'COMPLETED', 40000, 80000);
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id, 'order_id' => $order->id,
            'item_name' => 'Uncosted item', 'qty' => 1, 'price' => 20000,
            'data_status' => 'incomplete', 'hpp_snapshot' => 0,
        ]);
        $current = app(MarketplaceAnalyticsSummaryService::class)->kpis($this->filters)['current'];
        $this->assertEquals(40000, $current['hpp_total']);
        $this->assertSame(1, $current['hpp_missing_order_count']);
        $this->assertFalse($current['profit_is_final']);
    }

    public function test_cancelled_return_request_does_not_remove_valid_sales(): void
    {
        $order = $this->orderWithCost($this->store('RETURN'), 'COMPLETED', 40000, 80000);
        MarketplaceReturn::create([
            'store_id' => $order->store_id, 'order_sn' => $order->channel_order_id,
            'return_sn' => 'AUDIT-CANCELLED', 'status' => 'CANCELLED',
            'create_time' => strtotime('2026-11-15'),
        ]);
        $current = app(MarketplaceAnalyticsSummaryService::class)->kpis($this->filters)['current'];
        $this->assertSame(1, $current['cash_order_count']);
        $this->assertEquals(40000, $current['estimated_profit']);
    }

    public function test_negative_provider_income_estimate_is_not_silently_clamped_to_zero(): void
    {
        $order = $this->orderWithCost($this->store('NEGATIVE'), 'TO_CONFIRM_RECEIVE', 40000, 0);
        $this->estimate($order, -500);
        $current = app(MarketplaceAnalyticsSummaryService::class)->kpis($this->filters)['current'];
        $this->assertEquals(-500, $current['estimated_unsettled_payout']);
        $this->assertEquals(-40500, $current['estimated_profit']);
    }

    public function test_discounted_price_is_not_discounted_twice_in_payout_and_profit(): void
    {
        $order = $this->orderWithCost($this->store('DISCOUNTED'), 'TO_CONFIRM_RECEIVE', 40000, 0);
        MarketplaceOrderSettlement::where('order_id', $order->id)->firstOrFail()->update([
            'seller_voucher' => 10000,
            'settlement_time' => null,
            'raw_json' => ['income_details' => [
                'order_discounted_price' => 90000,
                'voucher_from_seller' => 10000,
            ]],
        ]);

        $result = app(MarketplaceAnalyticsSummaryService::class)->summary($this->filters);
        $ledger = $result['current']['profit_ledger'];
        $this->assertEquals(90000, $ledger['net_sales']);
        $this->assertEquals(67500, $ledger['estimated_unsettled_payout']);
        $this->assertEquals(27500, $ledger['profit_before_ads']);
        $this->assertEquals(90000, collect($result['daily'])->sum('net_sales'));
        $this->assertEquals(27500, $result['current']['estimated_profit']);
    }

    public function test_seller_voucher_is_deducted_from_undiscounted_price_once(): void
    {
        $order = $this->orderWithCost($this->store('GROSS'), 'TO_CONFIRM_RECEIVE', 40000, 0);
        MarketplaceOrderSettlement::where('order_id', $order->id)->firstOrFail()->update([
            'seller_voucher' => 10000,
            'settlement_time' => null,
            'raw_json' => ['income_details' => [
                'order_selling_price' => 100000,
                'voucher_from_seller' => 10000,
            ]],
        ]);

        $current = app(MarketplaceAnalyticsSummaryService::class)->kpis($this->filters)['current'];
        $this->assertEquals(90000, $current['profit_ledger']['net_sales']);
        $this->assertEquals(67500, $current['estimated_unsettled_payout']);
        $this->assertEquals(27500, $current['estimated_profit']);
    }

    public function test_pending_returns_do_not_reuse_stale_settlement_income(): void
    {
        $store = $this->store('PENDING-RETURNS');
        $first = $this->orderWithCost($store, 'RETURNING', 40000, 80000);
        $second = $this->orderWithCost($store, 'RETURNED', 20000, 50000);
        MarketplaceOrderSettlement::whereIn('order_id', [$first->id, $second->id])
            ->update(['settlement_time' => null]);
        $this->estimate($second, -500);

        $ledger = app(MarketplaceAnalyticsSummaryService::class)->kpis($this->filters)['current']['profit_ledger'];
        $this->assertEquals(0, $ledger['cash_payout']);
        $this->assertEquals(-500, $ledger['estimated_unsettled_payout']);
        $this->assertEquals(-60500, $ledger['profit_before_ads']);
        $this->assertEquals(2, $ledger['unresolved_return_count']);
        $this->assertTrue($ledger['is_incomplete']);
    }

    public function test_marketplace_fee_estimate_is_separate_from_all_payout_deductions(): void
    {
        $store = $this->store('FEES');
        $this->orderWithCost($store, 'COMPLETED', 40000, 80000);
        $pending = $this->orderWithCost($store, 'TO_CONFIRM_RECEIVE', 40000, 0);
        $this->estimate($pending, 80000);

        $current = app(MarketplaceAnalyticsSummaryService::class)->kpis($this->filters)['current'];
        $this->assertEquals(160000, $current['estimated_payout']);
        $this->assertEquals(40000, $current['total_deductions_estimate']);
        $this->assertEquals(20000, $current['estimated_unsettled_deductions']);
        $this->assertEquals(10000, $current['estimated_unsettled_marketplace_fee']);
        $this->assertEquals(20000, $current['marketplace_fee_estimate']);
        $this->assertEquals(80000, $current['estimated_profit']);
    }

    public function test_booking_only_stub_is_marked_not_applicable_and_excluded_from_profit(): void
    {
        $store = $this->store('BOOKING');
        $bookingSn = 'BOOKING-ONLY-1';
        MarketplaceBooking::create([
            'store_id' => $store->id,
            'booking_sn' => $bookingSn,
            'order_sn' => null,
            'booking_status' => 'SHIPPED',
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'booking_sn' => $bookingSn,
            'channel_order_id' => $bookingSn,
            'external_order_id' => $bookingSn,
            'order_status' => 'SHIPPED',
            'status' => 'SHIPPED',
            'total_amount' => 0,
            'ordered_at' => '2026-11-15 10:00:00',
            'order_date' => '2026-11-15 10:00:00',
            'raw_json' => [],
        ]);
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id,
            'order_id' => $order->id,
            'item_name' => 'Booking item',
            'qty' => 1,
            'data_status' => null,
            'hpp_snapshot' => 0,
        ]);

        $assessment = app(\App\Services\Marketplace\MarketplaceFinancialDataQualityService::class)->assessOrder($order);
        $this->assertSame('not_applicable', $assessment['status']);
        $this->assertSame('booking_stub_without_sale', $assessment['reason']);

        Artisan::call('marketplace:mark-booking-stubs', [
            '--date-from' => '2026-11-01',
            '--date-to' => '2026-11-30',
            '--write' => true,
        ]);
        $this->assertDatabaseHas('marketplace_orders', [
            'id' => $order->id,
            'financial_data_status' => 'not_applicable',
            'financial_issue_reason' => 'booking_stub_without_sale',
        ]);

        $current = app(MarketplaceAnalyticsSummaryService::class)->kpis($this->filters)['current'];
        $this->assertSame(0, $current['cash_order_count']);
        $this->assertSame(0, $current['hpp_missing_order_count']);
    }

    private function store(string $code): Store
    {
        $channel = Channel::firstOrCreate(['code' => 'shopee'], ['name' => 'Shopee']);

        return Store::create(['channel_id' => $channel->id, 'code' => $code, 'name' => $code, 'status' => 'active', 'is_active' => true]);
    }

    private function orderWithCost(Store $store, string $status, float $hpp, float $payout): MarketplaceOrder
    {
        $order = MarketplaceOrder::create([
            'store_id' => $store->id, 'channel_order_id' => $store->code.'-'.$status,
            'external_order_id' => $store->code.'-'.$status, 'order_status' => $status,
            'status' => $status, 'total_amount' => 100000, 'ordered_at' => '2026-11-15 10:00:00',
            'order_date' => '2026-11-15 10:00:00', 'financial_data_status' => 'ready', 'raw_json' => [],
        ]);
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id, 'order_id' => $order->id, 'item_name' => 'Audit item',
            'qty' => 1, 'price' => 100000, 'hpp_snapshot' => $hpp, 'data_status' => 'valid',
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id, 'order_id' => $order->id, 'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 100000, 'commission_fee' => 10000, 'affiliate_fee' => 5000,
            'final_income' => $payout, 'settlement_time' => '2026-11-20 10:00:00', 'data_status' => 'complete',
        ]);

        return $order;
    }

    private function estimate(MarketplaceOrder $order, float $amount): void
    {
        DB::table('marketplace_order_income_estimates')->insert([
            'store_id' => $order->store_id, 'marketplace_order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id, 'estimated_escrow_amount' => $amount,
            'synced_at' => now(),
        ]);
    }
}
