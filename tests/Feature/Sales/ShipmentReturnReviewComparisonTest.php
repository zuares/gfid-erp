<?php

namespace Tests\Feature\Sales;

use App\Models\Channel;
use App\Models\Item;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\ShipmentReturn;
use App\Models\ShipmentReturnLine;
use App\Models\ShipmentReturnOrderScan;
use App\Models\Store;
use App\Models\User;
use App\Services\Marketplace\ShipmentReturnReviewComparison;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShipmentReturnReviewComparisonTest extends TestCase
{
    use RefreshDatabase;

    public function test_check_matches_review_orders_across_stores_and_compares_quantities(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'S1', 'name' => 'Store 1']);
        $otherStore = Store::create(['channel_id' => $channel->id, 'code' => 'S2', 'name' => 'Store 2']);
        $a = Item::create(['code' => 'A', 'name' => 'Item A', 'type' => 'finished_good']);
        $b = Item::create(['code' => 'B', 'name' => 'Item B', 'type' => 'finished_good']);
        $c = Item::create(['code' => 'C', 'name' => 'Item C', 'type' => 'finished_good']);
        $order = MarketplaceOrder::create(['store_id' => $store->id, 'channel_order_id' => 'RET-1', 'external_order_id' => 'RET-1', 'order_status' => 'TO_RETURN', 'order_date' => now()->toDateString()]);
        MarketplaceOrderItem::create(['marketplace_order_id' => $order->id, 'order_id' => $order->id, 'internal_item_id' => $a->id, 'qty' => 3]);
        MarketplaceOrderItem::create(['marketplace_order_id' => $order->id, 'order_id' => $order->id, 'internal_item_id' => $b->id, 'qty' => 1]);
        $otherOrder = MarketplaceOrder::create(['store_id' => $otherStore->id, 'channel_order_id' => 'OTHER', 'external_order_id' => 'OTHER', 'order_status' => 'TO_RETURN', 'order_date' => now()->toDateString()]);
        MarketplaceOrderItem::create(['marketplace_order_id' => $otherOrder->id, 'order_id' => $otherOrder->id, 'internal_item_id' => $b->id, 'qty' => 1]);
        MarketplaceOrder::create(['store_id' => $store->id, 'channel_order_id' => 'DONE', 'external_order_id' => 'DONE', 'order_status' => 'COMPLETED', 'order_date' => now()->toDateString()]);
        $return = ShipmentReturn::create(['code' => 'RET-CHECK', 'store_id' => $store->id, 'date' => now()->toDateString(), 'status' => 'draft']);
        foreach (['RET-1', 'OTHER', 'DONE'] as $number) {
            ShipmentReturnOrderScan::create(['shipment_return_id' => $return->id, 'order_number' => $number]);
        }
        foreach ([[$a, 2, 'RET-1'], [$c, 1, 'RET-1'], [$b, 1, 'OTHER']] as [$item, $qty, $number]) {
            ShipmentReturnLine::create(['shipment_return_id' => $return->id, 'item_id' => $item->id, 'qty' => $qty, 'remarks' => $number]);
        }

        $results = collect(app(ShipmentReturnReviewComparison::class)->compare($return))->keyBy('number');
        $items = collect($results['RET-1']['items'])->keyBy('code');
        $this->assertSame('Qty kurang', $items['A']['status']);
        $this->assertSame('Belum discan', $items['B']['status']);
        $this->assertSame('Item di luar order', $items['C']['status']);
        $this->assertSame('Perlu diperiksa', $results['RET-1']['status']);
        $this->assertSame('Store 1', $results['RET-1']['store']['name']);
        $this->assertSame('S1', $results['RET-1']['store']['code']);
        $this->assertSame('Sesuai', $results['OTHER']['status']);
        $this->assertSame('S2', $results['OTHER']['store']['code']);
        $this->assertSame('Tidak ditemukan di peninjauan return', $results['DONE']['status']);
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'RET-CHECK']);
        $this->actingAs($user)->get(route('sales.shipment_returns.show', $return))
            ->assertOk()->assertSee('Pemeriksaan peninjauan return')->assertSee('Store 1')->assertSee('Store 2')->assertSee('Qty kurang');
        $this->getJson(route('sales.shipment_returns.review_preview', $return))
            ->assertOk()->assertJsonFragment(['name' => 'Store 1'])->assertJsonFragment(['name' => 'Store 2'])
            ->assertJsonFragment(['item_id' => $a->id, 'status' => 'Qty kurang'])
            ->assertJsonFragment(['item_id' => $b->id, 'status' => 'Belum discan'])
            ->assertJsonFragment(['item_id' => $c->id, 'status' => 'Item di luar order']);
        $this->assertSame('draft', $return->fresh()->status);

        ShipmentReturnLine::where('shipment_return_id', $return->id)->where('item_id', $c->id)->delete();
        ShipmentReturnLine::where('shipment_return_id', $return->id)->where('item_id', $a->id)->update(['qty' => 3]);
        ShipmentReturnLine::create(['shipment_return_id' => $return->id, 'item_id' => $b->id, 'qty' => 1, 'remarks' => 'RET-1']);
        $results = collect(app(ShipmentReturnReviewComparison::class)->compare($return->fresh()))->keyBy('number');
        $this->assertSame('Sesuai', $results['RET-1']['status']);

        $return->update(['store_id' => null]);
        $results = collect(app(ShipmentReturnReviewComparison::class)->compare($return->fresh()))->keyBy('number');
        $this->assertSame('Sesuai', $results['RET-1']['status']);
        $this->assertSame('Sesuai', $results['OTHER']['status']);
    }
}
