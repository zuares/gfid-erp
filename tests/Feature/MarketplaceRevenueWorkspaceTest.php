<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\Store;
use App\Models\User;
use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketplaceRevenueWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_revenue_workspace_reconciles_with_its_profit_breakdown(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'REV', 'name' => 'Revenue', 'status' => 'active', 'is_active' => true]);
        foreach ([
            ['date' => '2026-12-20', 'status' => 'COMPLETED', 'cost' => 40000, 'payout' => 80000, 'settled' => true],
            ['date' => '2026-12-21', 'status' => 'SHIPPED', 'cost' => 30000, 'payout' => 0, 'settled' => false],
        ] as $row) {
            $order = MarketplaceOrder::create([
                'store_id' => $store->id, 'channel_order_id' => $row['date'], 'external_order_id' => $row['date'],
                'order_status' => $row['status'], 'status' => $row['status'], 'total_amount' => 100000,
                'ordered_at' => $row['date'].' 10:00:00', 'order_date' => $row['date'].' 10:00:00', 'raw_json' => [],
            ]);
            MarketplaceOrderItem::create([
                'marketplace_order_id' => $order->id, 'order_id' => $order->id,
                'qty' => 1, 'hpp_snapshot' => $row['cost'], 'data_status' => 'valid',
            ]);
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id, 'order_id' => $order->id, 'channel_order_id' => $row['date'],
                'buyer_payment_amount' => 100000, 'final_income' => $row['payout'],
                'settlement_time' => $row['settled'] ? '2026-12-24 10:00:00' : null,
            ]);
        }
        DB::table('marketplace_ads_dailies')->insert(['store_id' => $store->id, 'date' => '2026-12-20', 'spend' => 10000]);
        $filters = ['store_id' => $store->id, 'date_from' => '2026-12-20', 'date_to' => '2026-12-21'];
        $service = app(MarketplaceAnalyticsSummaryService::class);
        $summary = $service->summary($filters);
        $days = collect($summary['revenue_daily'])->keyBy('date');
        $ledger = $summary['current']['profit_ledger'];
        $this->assertCount(2, $days);
        $this->assertEquals(80000, $days['2026-12-20']['cash_payout']);
        $this->assertEquals(80000, $days['2026-12-21']['estimated_unsettled_payout']);
        $this->assertEquals(11100, $days['2026-12-20']['ad_cost']);
        foreach (['net_sales', 'cash_payout', 'estimated_unsettled_payout', 'cogs', 'ad_cost', 'profit_before_ads', 'profit_after_ads'] as $field) {
            $this->assertEqualsWithDelta($ledger[$field], $days->sum($field), 0.01, $field);
        }
        $this->assertArrayNotHasKey('_revenue_daily', $summary['current']);
        $this->assertArrayNotHasKey('_revenue_daily', $service->kpis($filters)['current']);

        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'REVENUE-UI']);
        $this->actingAs($user)->get('/marketplace/analytics?view=revenue')
            ->assertOk()->assertSee('Penjualan &amp; Dana Cair', false)
            ->assertSee('revenueDailyBody', false)->assertSee('revenueProfitBreakdown', false)
            ->assertSee('data-revenue-panel="orders"', false);
    }
}
