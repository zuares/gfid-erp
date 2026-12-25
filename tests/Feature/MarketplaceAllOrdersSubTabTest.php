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

class MarketplaceAllOrdersSubTabTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_orders_subtabs_filter_settled_and_missing_settlements(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id, 'code' => 'SUBTAB',
            'name' => 'Subtab', 'status' => 'active', 'is_active' => true,
        ]);
        foreach ([
            ['paid', 'COMPLETED', true],
            ['pending', 'SHIPPED', false],
            ['packed', 'READY_TO_SHIP', true],
            ['confirm', 'TO_CONFIRM_RECEIVE', false],
            ['returning', 'TO_RETURN', false],
            ['cancelled', 'CANCELLED', false],
            ['refunded', 'REFUND', true],
        ] as [$sn, $status, $hasSettlement]) {
            $order = MarketplaceOrder::create([
                'store_id' => $store->id, 'channel_order_id' => $sn,
                'external_order_id' => $sn, 'order_status' => $status,
                'ordered_at' => now(), 'order_date' => now(), 'subtotal_items' => 100000,
            ]);
            if ($hasSettlement) {
                MarketplaceOrderSettlement::create([
                    'store_id' => $store->id, 'order_id' => $order->id,
                    'channel_order_id' => $sn, 'buyer_payment_amount' => 100000,
                    'final_income' => 80000, 'settlement_time' => now(),
                ]);
            }
        }

        foreach ([
            '' => ['paid', 'pending', 'packed', 'confirm', 'returning', 'cancelled', 'refunded'],
            'cair' => ['paid', 'packed'],
            'belum_cair' => ['pending', 'confirm', 'returning'],
            'packed' => ['packed'],
            'shipped' => ['pending'],
            'to_confirm' => ['paid', 'confirm'],
            'returning' => ['returning'],
            'batal_return' => ['cancelled', 'refunded'],
        ] as $subTab => $expected) {
            $request = Request::create('/', 'GET', [
                'tab' => 'semua', 'sub_tab' => $subTab, 'store_id' => $store->id,
            ]);
            $payload = app(MarketplaceController::class)->settlements($request)->getData(true);
            $actual = collect($payload['paginator']['data'])->pluck('channel_order_id')->all();
            $this->assertEqualsCanonicalizing($expected, $actual, $subTab);
        }
    }
}
