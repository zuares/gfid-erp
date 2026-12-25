<?php

namespace Tests\Feature;

use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\MarketplaceFinanceController;
use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class MarketplaceIncomePlatformFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_aliases_include_all_registered_stores(): void
    {
        $stores = [];
        foreach ([
            ['SHP', 'Shopee'], ['shopee', 'Shopee'],
            ['TTK', 'TikTok Shop'], ['tiktok', 'TikTok Shop'],
        ] as $index => [$code, $name]) {
            $channel = Channel::firstOrCreate(['code' => $code], ['name' => $name]);
            $store = Store::create([
                'channel_id' => $channel->id, 'code' => 'ALIAS'.$index,
                'name' => 'Store '.$index, 'status' => 'active', 'is_active' => $index !== 1,
            ]);
            $stores[] = $store;
            $order = MarketplaceOrder::create([
                'store_id' => $store->id, 'channel_order_id' => 'ORDER'.$index,
                'external_order_id' => 'ORDER'.$index, 'order_status' => 'COMPLETED',
                'ordered_at' => now(), 'order_date' => now(), 'subtotal_items' => 100000,
            ]);
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id, 'order_id' => $order->id,
                'channel_order_id' => 'ORDER'.$index, 'buyer_payment_amount' => 100000,
                'final_income' => 80000, 'settlement_time' => now(),
            ]);
        }

        foreach ([
            [['platform' => 'shopee'], 2],
            [['platform' => 'SHP'], 2],
            [['platform' => 'tiktok'], 2],
            [['platform' => 'shopee', 'store_id' => $stores[1]->id], 1],
            [['platform' => 'shopee', 'store_id' => $stores[2]->id], 0],
        ] as [$filters, $count]) {
            $request = Request::create('/', 'GET', $filters + ['tab' => 'cair']);
            $result = app(MarketplaceController::class)->settlements($request)->getData(true);
            $this->assertSame($count, $result['paginator']['total']);
            $request = Request::create('/', 'GET', $filters);
            $result = app(MarketplaceFinanceController::class)->incomeProducts($request)->getData(true);
            $this->assertSame($count, $result['meta']['total_settled_order_count']);
        }
    }

    public function test_platform_and_store_filters_apply_to_settlements_and_products(): void
    {
        $shopee = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $stores = [];

        foreach ([$shopee, $shopee, $tiktok] as $index => $channel) {
            $store = Store::create([
                'channel_id' => $channel->id, 'code' => 'STORE'.$index,
                'name' => 'Store '.$index, 'status' => 'active', 'is_active' => true,
            ]);
            $stores[] = $store;
            foreach (['COMPLETED', 'SHIPPED'] as $status) {
                $sn = $index.'-'.$status;
                $order = MarketplaceOrder::create([
                    'store_id' => $store->id, 'channel_order_id' => $sn,
                    'external_order_id' => $sn, 'order_status' => $status,
                    'ordered_at' => now(), 'order_date' => now(),
                    'subtotal_items' => 100000, 'total_paid_customer' => 100000,
                ]);
                MarketplaceOrderItem::create([
                    'marketplace_order_id' => $order->id, 'order_id' => $order->id,
                    'item_name' => 'Product '.$sn, 'qty' => 1, 'price' => 100000,
                ]);
                if ($status === 'COMPLETED') {
                    MarketplaceOrderSettlement::create([
                        'store_id' => $store->id, 'order_id' => $order->id,
                        'channel_order_id' => $sn, 'buyer_payment_amount' => 100000,
                        'final_income' => 80000, 'settlement_time' => now(),
                    ]);
                }
            }
        }

        foreach ([
            [[], 3, 3],
            [['platform' => 'shopee'], 2, 2],
            [['platform' => 'tiktok'], 1, 1],
            [['platform' => 'shopee', 'store_id' => $stores[0]->id], 1, 1],
            [['platform' => 'shopee', 'store_id' => $stores[2]->id], 0, 0],
        ] as [$filters, $settled, $pending]) {
            $request = Request::create('/', 'GET', $filters + ['tab' => 'cair']);
            $result = app(MarketplaceController::class)->settlements($request)->getData(true);
            $this->assertCount($settled, $result['paginator']['data']);

            $request = Request::create('/', 'GET', $filters + ['tab' => 'belum_cair']);
            $result = app(MarketplaceController::class)->settlements($request)->getData(true);
            $this->assertCount($pending, $result['paginator']['data']);

            $request = Request::create('/', 'GET', $filters);
            $result = app(MarketplaceFinanceController::class)->incomeProducts($request)->getData(true);
            $this->assertSame($settled, $result['meta']['total_settled_order_count']);
            $this->assertSame($pending, $result['meta']['total_unsettled_order_count']);
        }
    }
}
