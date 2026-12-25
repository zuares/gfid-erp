<?php

namespace Tests\Feature;

use App\Http\Controllers\MarketplaceController;
use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderIncomeEstimate;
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
            ['handover', 'READY_TO_HANDOVER', false],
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
            '' => ['paid', 'pending', 'packed', 'handover', 'confirm', 'returning', 'cancelled', 'refunded'],
            'cair' => ['paid', 'packed'],
            'belum_cair' => ['pending', 'handover', 'confirm', 'returning'],
            'packed' => ['packed', 'handover'],
            'shipped' => ['pending'],
            'to_confirm' => ['confirm'],
            'completed' => ['paid'],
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

    public function test_operational_subtabs_use_order_date_only_when_payout_date_is_missing(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id, 'code' => 'DATES',
            'name' => 'Dates', 'status' => 'active', 'is_active' => true,
        ]);
        foreach ([
            ['fallback', 'SHIPPED', '2026-11-15', null, false],
            ['outside', 'SHIPPED', '2026-10-15', null, false],
            ['estimate-in', 'TO_CONFIRM_RECEIVE', '2026-10-15', '2026-11-20', false],
            ['estimate-out', 'TO_CONFIRM_RECEIVE', '2026-11-15', '2026-12-01', false],
            ['paid-in', 'TO_CONFIRM_RECEIVE', '2026-10-15', '2026-10-20', true],
        ] as [$sn, $status, $orderDate, $estimateDate, $paid]) {
            $order = MarketplaceOrder::create([
                'store_id' => $store->id, 'channel_order_id' => $sn,
                'external_order_id' => $sn, 'order_status' => $status,
                'ordered_at' => $orderDate, 'order_date' => $orderDate, 'subtotal_items' => 100000,
            ]);
            if ($estimateDate) {
                MarketplaceOrderIncomeEstimate::create([
                    'store_id' => $store->id, 'marketplace_order_id' => $order->id,
                    'channel_order_id' => $sn, 'estimated_payout_at' => $estimateDate, 'synced_at' => now(),
                ]);
            }
            if ($paid) {
                MarketplaceOrderSettlement::create([
                    'store_id' => $store->id, 'order_id' => $order->id,
                    'channel_order_id' => $sn, 'buyer_payment_amount' => 100000,
                    'final_income' => 80000, 'settlement_time' => '2026-11-25',
                ]);
            }
        }

        foreach ([
            ['belum_cair', 'shipped', ['fallback']],
            ['semua', 'shipped', ['fallback']],
            ['belum_cair', 'to_confirm', ['estimate-in']],
            ['semua', 'to_confirm', ['estimate-in', 'paid-in']],
        ] as [$tab, $subTab, $expected]) {
            $request = Request::create('/', 'GET', [
                'tab' => $tab, 'sub_tab' => $subTab, 'store_id' => $store->id,
                'settlement_date_from' => '2026-11-01', 'settlement_date_to' => '2026-11-30',
            ]);
            $payload = app(MarketplaceController::class)->settlements($request)->getData(true);
            $this->assertEqualsCanonicalizing($expected, collect($payload['paginator']['data'])->pluck('channel_order_id')->all());
        }
    }
}
