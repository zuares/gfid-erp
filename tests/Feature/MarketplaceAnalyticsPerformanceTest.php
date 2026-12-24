<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketplaceAnalyticsPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_kpis_and_summary_share_work_for_the_same_scope(): void
    {
        config(['cache.default' => 'array']);
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'PERF', 'name' => 'Performance', 'status' => 'active', 'is_active' => true]);
        for ($i = 1; $i <= 20; $i++) {
            $order = MarketplaceOrder::create([
                'store_id' => $store->id, 'external_order_id' => 'PERF-'.$i, 'channel_order_id' => 'PERF-'.$i,
                'order_status' => 'COMPLETED', 'status' => 'completed', 'total_amount' => 100000,
                'total_paid_customer' => 100000, 'subtotal_items' => 100000,
                'order_date' => '2026-12-20 10:00:00', 'ordered_at' => '2026-12-20 10:00:00', 'raw_json' => [],
            ]);
            MarketplaceOrderItem::create(['marketplace_order_id' => $order->id, 'order_id' => $order->id, 'qty' => 1, 'hpp_snapshot' => 20000, 'data_status' => 'valid']);
            MarketplaceOrderSettlement::create(['store_id' => $store->id, 'order_id' => $order->id, 'channel_order_id' => 'PERF-'.$i, 'settlement_time' => '2026-12-21 10:00:00', 'final_income' => 80000, 'data_status' => 'complete']);
        }
        $filters = ['store_id' => $store->id, 'platform' => 'tiktok', 'date_from' => '2026-12-01', 'date_to' => '2026-12-24', 'compare_mode' => 'prev_month'];
        $service = app(MarketplaceAnalyticsSummaryService::class);
        DB::enableQueryLog();
        $start = hrtime(true);
        $kpis = $service->kpis($filters);
        $kpiMs = (hrtime(true) - $start) / 1e6;
        $kpiQueries = count(DB::getQueryLog());
        DB::flushQueryLog();
        $start = hrtime(true);
        $summary = $service->summary($filters);
        $summaryMs = (hrtime(true) - $start) / 1e6;
        $summaryQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        if (getenv('ANALYTICS_PROFILE')) {
            fwrite(STDOUT, sprintf("\nKPI %d queries %.1f ms; summary %d queries %.1f ms\n", $kpiQueries, $kpiMs, $summaryQueries, $summaryMs));
        }
        $this->assertLessThan($kpiQueries, $summaryQueries, 'Summary should reuse the KPI snapshots.');
        $this->assertArrayNotHasKey('_profit_ledger_days', $kpis['current']);
        $this->assertEquals($kpis['current']['profit_ledger'], $summary['current']['profit_ledger']);
        $differentRange = $service->kpis(array_merge($filters, ['date_from' => '2026-11-01', 'date_to' => '2026-11-02']));
        $this->assertEquals(0, $differentRange['current']['profit_ledger']['net_sales']);
    }

    public function test_snapshot_expires_and_order_date_fallback_preserves_precedence(): void
    {
        config(['cache.default' => 'array']);
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'TTL', 'name' => 'TTL', 'status' => 'active', 'is_active' => true]);
        $orders = [];
        foreach ([
            ['id' => 'FALLBACK', 'ordered_at' => null, 'order_date' => '2026-12-20 10:00:00'],
            ['id' => 'OUTSIDE', 'ordered_at' => '2026-11-20 10:00:00', 'order_date' => '2026-12-20 10:00:00'],
        ] as $row) {
            $orders[] = MarketplaceOrder::create([
                'store_id' => $store->id, 'external_order_id' => $row['id'], 'channel_order_id' => $row['id'],
                'order_status' => 'PROCESSED', 'status' => 'processed', 'total_amount' => 100000,
                'total_paid_customer' => 100000, 'subtotal_items' => 100000,
                'ordered_at' => $row['ordered_at'], 'order_date' => $row['order_date'], 'raw_json' => [],
            ]);
        }
        $filters = ['store_id' => $store->id, 'date_from' => '2026-12-20', 'date_to' => '2026-12-20'];
        $first = app(MarketplaceAnalyticsSummaryService::class)->kpis($filters);
        $this->assertEquals(100000, $first['current']['profit_ledger']['net_sales']);
        $orders[0]->update(['order_status' => 'CANCELLED']);
        $cached = app(MarketplaceAnalyticsSummaryService::class)->kpis($filters);
        $this->assertEquals(100000, $cached['current']['profit_ledger']['net_sales']);
        $this->travel(21)->seconds();
        $fresh = app(MarketplaceAnalyticsSummaryService::class)->kpis($filters);
        $this->assertEquals(0, $fresh['current']['profit_ledger']['net_sales']);
        $this->travelBack();
    }

}
