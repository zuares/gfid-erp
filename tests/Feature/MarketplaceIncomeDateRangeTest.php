<?php

namespace Tests\Feature;

use App\Http\Controllers\MarketplaceController;
use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderSettlement;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class MarketplaceIncomeDateRangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_date_range_includes_last_day_and_uses_fallback_only_when_needed(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'DATE', 'name' => 'Date', 'is_active' => true]);
        foreach ([
            ['2026-11-01 00:00:00', '2026-11-01'],
            ['2026-11-30 23:59:59', '2026-11-30'],
            [null, '2026-11-15'],
            ['2026-12-01 00:00:00', '2026-11-30'],
            [null, '2026-10-31'],
        ] as $index => [$orderedAt, $orderDate]) {
            $order = MarketplaceOrder::create([
                'store_id' => $store->id, 'channel_order_id' => 'DATE-'.$index,
                'external_order_id' => 'DATE-'.$index, 'order_status' => 'COMPLETED',
                'ordered_at' => $orderedAt, 'order_date' => $orderDate,
            ]);
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id, 'order_id' => $order->id, 'channel_order_id' => 'DATE-'.$index,
                'final_income' => 10000, 'settlement_time' => '2026-11-30 23:59:59',
            ]);
        }

        $controller = app(MarketplaceController::class);
        $request = Request::create('/', 'GET', [
            'tab' => 'semua', 'store_id' => $store->id,
            'order_date_from' => '2026-11-01', 'order_date_to' => '2026-11-30',
        ]);
        $data = $controller->settlements($request)->getData(true);
        $this->assertEquals(3, $data['meta']['kpi_count']);
        $this->assertCount(3, $data['paginator']['data']);

        $request = Request::create('/', 'GET', [
            'tab' => 'cair', 'store_id' => $store->id,
            'settlement_date_from' => '2026-11-01', 'settlement_date_to' => '2026-11-30',
        ]);
        $this->assertEquals(5, $controller->settlements($request)->getData(true)['meta']['kpi_count']);
    }
}
