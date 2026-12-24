<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketplaceProfitLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_refund_and_daily_profit_use_the_same_order_date_ledger(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'PROFIT-LEDGER']);
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'LEDGER', 'name' => 'Ledger', 'status' => 'active', 'is_active' => true]);

        foreach ([
            ['id' => 'NORMAL', 'date' => '2026-12-20', 'cogs' => 20000, 'payout' => 80000, 'refund' => 0],
            ['id' => 'PARTIAL', 'date' => '2026-12-21', 'cogs' => 30000, 'payout' => 50000, 'refund' => 40000],
        ] as $fixture) {
            $order = MarketplaceOrder::create([
                'store_id' => $store->id, 'external_order_id' => $fixture['id'],
                'channel_order_id' => $fixture['id'], 'order_status' => 'COMPLETED',
                'status' => 'completed', 'total_amount' => 100000, 'total_paid_customer' => 100000,
                'subtotal_items' => 100000, 'order_date' => $fixture['date'].' 10:00:00',
                'ordered_at' => $fixture['date'].' 10:00:00', 'raw_json' => [],
            ]);
            MarketplaceOrderItem::create([
                'marketplace_order_id' => $order->id, 'order_id' => $order->id,
                'qty' => 1, 'hpp_snapshot' => $fixture['cogs'], 'data_status' => 'valid',
            ]);
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id, 'order_id' => $order->id,
                'channel_order_id' => $fixture['id'], 'settlement_time' => '2026-12-24 10:00:00',
                'final_income' => $fixture['payout'], 'drc_adjustable_refund' => $fixture['refund'],
                'commission_fee' => 8000, 'service_fee' => 2000, 'affiliate_fee' => 3000,
                'data_status' => 'complete',
            ]);
        }
        DB::table('marketplace_ads_dailies')->insert([
            ['store_id' => $store->id, 'date' => '2026-12-20', 'spend' => 10000],
            ['store_id' => $store->id, 'date' => '2026-12-22', 'spend' => 2000],
        ]);
        $query = http_build_query(['store_id' => $store->id, 'platform' => 'tiktok', 'date_from' => '2026-12-20', 'date_to' => '2026-12-24']);
        $kpis = $this->actingAs($user)->getJson('/api/marketplace/analytics-kpis?'.$query)->assertOk()->json('current');
        $summary = $this->actingAs($user)->getJson('/api/marketplace/analytics-summary?'.$query)->assertOk()->json();
        $ledger = $kpis['profit_ledger'];

        $this->assertEquals(160000, $ledger['net_sales']);
        $this->assertEquals(50000, $ledger['cogs']);
        $this->assertEquals(20000, $ledger['marketplace_fees_settled']);
        $this->assertEquals(130000, $ledger['net_payout']);
        $this->assertEquals(2, $ledger['marketplace_fee_order_count']);
        $daily = collect($summary['daily'])->keyBy('date');
        $this->assertEquals(10000, $daily['2026-12-20']['profit_ledger']['marketplace_fees_settled']);
        $this->assertEquals(80000, $daily['2026-12-20']['profit_ledger']['net_payout']);
        $this->assertEquals(50000, $daily['2026-12-21']['profit_ledger']['net_payout']);
        $this->assertEquals(30000, $ledger['return_cogs_pending_review']);
        $this->assertEquals(1, $ledger['return_order_count']);
        $this->assertEquals(40000, $ledger['recorded_refund']);
        $this->assertTrue($ledger['is_incomplete']);
        $this->assertEquals(80000, $ledger['profit_before_ads']);
        $this->assertEquals($ledger['estimated_payout'] - $ledger['cogs'], $ledger['profit_before_ads']);
        $this->assertEquals($ledger['profit_before_ads'] - $ledger['ad_cost'], $ledger['profit_after_ads']);
        $this->assertEquals(round($ledger['profit_after_ads'] / $ledger['net_sales'] * 100, 2), $ledger['margin_after_ads']);
        $this->assertEquals(13320, $ledger['ad_cost']);
        $this->assertEquals(66680, $kpis['net_profit_after_ads']);
        $this->assertEquals(41.68, $kpis['margin_after_ads']);
        $this->assertEquals($kpis['net_profit_after_ads'], $summary['current']['net_profit_after_ads']);
        $this->assertEquals($kpis['net_profit_after_ads'], collect($summary['daily'])->sum('estimated_profit'));
        $this->assertEquals($ledger['cogs'], collect($summary['daily'])->sum('hpp'));
        $this->assertEquals($ledger['ad_cost'], collect($summary['daily'])->sum('ad_cost'));
    }

    public function test_revenue_page_exposes_daily_and_detail_views(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'REVENUE-VIEWS']);
        $this->actingAs($user)->get('/marketplace/analytics?view=revenue')
            ->assertOk()
            ->assertSee('data-revenue-pane="daily"', false)
            ->assertSee('data-revenue-pane="profit"', false)
            ->assertSee('id="revenueProfitKpis"', false)
            ->assertSee('id="revenueProfitCalculation"', false)
            ->assertSee('data-revenue-pane="returns"', false)
            ->assertSee('data-revenue-pane="transactions"', false);
    }

    public function test_missing_cost_is_flagged_and_unsettled_status_has_no_actual_profit(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'PROFIT-MISSING']);
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'MISSING', 'name' => 'Missing', 'status' => 'active', 'is_active' => true]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id, 'external_order_id' => 'PENDING', 'channel_order_id' => 'PENDING',
            'order_status' => 'PROCESSED', 'status' => 'processed', 'total_amount' => 100000,
            'total_paid_customer' => 100000, 'subtotal_items' => 100000,
            'order_date' => '2026-12-20 10:00:00', 'ordered_at' => '2026-12-20 10:00:00', 'raw_json' => [],
        ]);
        foreach ([10000, 0] as $cost) {
            MarketplaceOrderItem::create([
                'marketplace_order_id' => $order->id, 'order_id' => $order->id,
                'qty' => 1, 'hpp_snapshot' => $cost, 'data_status' => 'valid',
            ]);
        }
        $query = http_build_query(['store_id' => $store->id, 'date_from' => '2026-12-20', 'date_to' => '2026-12-24']);
        $ledger = $this->actingAs($user)->getJson('/api/marketplace/analytics-kpis?'.$query)
            ->assertOk()->json('current.profit_ledger');
        $this->assertEquals(10000, $ledger['cogs']);
        $this->assertEquals(1, $ledger['missing_cogs_count']);
        $this->assertEquals(0, $ledger['marketplace_fee_order_count']);
        $this->assertEquals(0, $ledger['net_payout_order_count']);
        $this->assertTrue($ledger['is_incomplete']);
        $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?'.$query.'&settlement=unsettled')
            ->assertOk()->assertJsonPath('fee_kpis.is_profit_available', false)
            ->assertJsonPath('fee_kpis.net_profit_after_ads', null);
    }

}
