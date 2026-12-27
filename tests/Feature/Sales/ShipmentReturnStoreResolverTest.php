<?php

namespace Tests\Feature\Sales;

use App\Models\Channel;
use App\Jobs\SyncMarketplaceReturns;
use App\Models\Item;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceReturn;
use App\Models\ShipmentReturn;
use App\Models\ShipmentReturnLine;
use App\Models\ShipmentReturnOrderScan;
use App\Models\Store;
use App\Models\User;
use App\Services\Marketplace\ShipmentReturnStoreResolver;
use App\Services\Marketplace\ShipmentReturnReviewComparison;
use App\Services\Marketplace\MarketplaceReturnProfitService;
use App\Services\Marketplace\MarketplaceReturnWarehouseReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShipmentReturnStoreResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_return_sync_preserves_tracking_when_list_payload_omits_it(): void
    {
        [$store] = $this->stores();
        $job = new class($store) extends SyncMarketplaceReturns {
            public function saveReturn(array $data): MarketplaceReturn
            {
                return $this->processReturn($data, false);
            }
        };
        $job->saveReturn(['return_sn' => 'SN-TRACK', 'order_sn' => 'ORDER-X', 'return_tracking_number' => 'TRACK-X']);
        $return = $job->saveReturn(['return_sn' => 'SN-TRACK', 'order_sn' => 'ORDER-X', 'tracking_number' => '']);
        $this->assertSame('TRACK-X', $return->tracking_number);
    }

    public function test_return_tracking_and_return_number_resolve_to_the_order_and_store(): void
    {
        [$store] = $this->stores();
        $order = $this->order($store, 'ORDER-1');
        $item = Item::create(['code' => 'TRACK-A', 'name' => 'Item A', 'type' => 'finished_good']);
        $orderItem = MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id, 'order_id' => $order->id,
            'internal_item_id' => $item->id, 'qty' => 2,
        ]);
        MarketplaceReturn::create([
            'store_id' => $store->id, 'order_sn' => 'ORDER-1', 'return_sn' => 'RET-SN-1',
            'tracking_number' => 'ID267761321142U', 'status' => 'REQUESTED',
        ]);
        $return = ShipmentReturn::create(['code' => 'RET-TRACK', 'date' => now()->toDateString(), 'status' => 'draft']);
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'RET-TRACK']);
        $this->actingAs($user)->postJson(route('sales.shipment_returns.scan_order', $return), [
            'order_number' => 'ID267761321142U',
        ])->assertOk()->assertJsonPath('store.code', 'JJJ');
        $this->postJson(route('sales.shipment_returns.scan_item', $return), [
            'order_number' => 'ID267761321142U', 'scan_code' => 'TRACK-A', 'qty' => 2,
        ])->assertOk();
        $comparison = app(ShipmentReturnReviewComparison::class)->compare($return->fresh());
        $this->assertSame('ORDER-1', $comparison[0]['order_number']);
        $this->assertSame('Sesuai', $comparison[0]['status']);
        $rows = [['order' => $order, 'items' => collect([$orderItem])]];
        $receipt = app(MarketplaceReturnWarehouseReceiptService::class)->forReviewRows($rows)[$order->id];
        $this->assertSame(0, $receipt['received_qty']);
        $this->assertSame(2, $receipt['pending_qty']);
        $return->update(['status' => 'posted']);
        $receipt = app(MarketplaceReturnWarehouseReceiptService::class)->forReviewRows($rows)[$order->id];
        $this->assertSame(2, $receipt['received_qty']);
        $this->assertSame(0, $receipt['pending_qty']);
        $this->assertSame(2, app(MarketplaceReturnProfitService::class)->dispositions([$order])[$order->id][$item->id][0]['qty']);

        $other = ShipmentReturn::create(['code' => 'RET-SN', 'date' => now()->toDateString(), 'status' => 'draft']);
        ShipmentReturnOrderScan::create(['shipment_return_id' => $other->id, 'order_number' => 'RET-SN-1']);
        $this->assertSame($store->id, app(ShipmentReturnStoreResolver::class)->assign($other)->id);
    }

    public function test_scanning_orders_detects_stores_without_restricting_the_document(): void
    {
        [$store, $other] = $this->stores();
        $this->order($store, 'RET-1');
        $return = ShipmentReturn::create(['code' => 'RET-AUTO', 'date' => now()->toDateString(), 'status' => 'draft']);
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'RET-AUTO']);
        $this->actingAs($user)->postJson(route('sales.shipment_returns.scan_order', $return), ['order_number' => 'ret-1'])
            ->assertOk()->assertJsonPath('store.code', 'JJJ');
        $this->assertNull($return->fresh()->store_id);

        $this->order($other, 'RET-2');
        $this->postJson(route('sales.shipment_returns.scan_order', $return), ['order_number' => 'RET-2'])->assertOk();
        $this->assertNull($return->fresh()->store_id);
        $this->assertSame('OTHER', collect(app(ShipmentReturnReviewComparison::class)->compare($return->fresh()))->firstWhere('number', 'RET-2')['store']['code']);
    }

    public function test_receipt_from_another_store_is_linked_even_when_legacy_header_has_a_store(): void
    {
        [$first, $second] = $this->stores();
        $order = $this->order($second, 'SECOND-ORDER');
        $item = Item::create(['code' => 'SECOND-ITEM', 'name' => 'Second item', 'type' => 'finished_good']);
        $orderItem = MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id, 'order_id' => $order->id,
            'internal_item_id' => $item->id, 'qty' => 1,
        ]);
        $return = ShipmentReturn::create([
            'code' => 'RET-MIXED-LEGACY', 'store_id' => $first->id,
            'date' => now()->toDateString(), 'status' => 'draft',
        ]);
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'RET-MIXED-LEGACY']);
        $this->actingAs($user)->postJson(route('sales.shipment_returns.scan_order', $return), [
            'order_number' => 'SECOND-ORDER',
        ])->assertOk();
        $this->postJson(route('sales.shipment_returns.scan_item', $return), [
            'order_number' => 'SECOND-ORDER', 'scan_code' => 'SECOND-ITEM',
        ])->assertOk();

        $comparison = app(ShipmentReturnReviewComparison::class)->compare($return->fresh());
        $this->assertSame('OTHER', $comparison[0]['store']['code']);
        $this->assertSame('Sesuai', $comparison[0]['status']);
        $return->update(['status' => 'posted']);
        $receipt = app(MarketplaceReturnWarehouseReceiptService::class)
            ->forReviewRows([['order' => $order, 'items' => collect([$orderItem])]])[$order->id];
        $this->assertSame(1, $receipt['received_qty']);
    }

    public function test_same_order_number_in_two_stores_is_not_attributed_to_the_header_store(): void
    {
        [$first, $second] = $this->stores();
        $firstOrder = $this->order($first, 'SHARED-ORDER');
        $this->order($second, 'SHARED-ORDER');
        $item = Item::create(['code' => 'SHARED-ITEM', 'name' => 'Shared item', 'type' => 'finished_good']);
        $orderItem = MarketplaceOrderItem::create([
            'marketplace_order_id' => $firstOrder->id, 'order_id' => $firstOrder->id,
            'internal_item_id' => $item->id, 'qty' => 1,
        ]);
        $return = ShipmentReturn::create([
            'code' => 'RET-SHARED', 'store_id' => $first->id,
            'date' => now()->toDateString(), 'status' => 'draft',
        ]);
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'RET-SHARED']);
        $this->actingAs($user)->postJson(route('sales.shipment_returns.scan_order', $return), [
            'order_number' => 'SHARED-ORDER',
        ])->assertOk();
        $this->postJson(route('sales.shipment_returns.scan_item', $return), [
            'order_number' => 'SHARED-ORDER', 'scan_code' => 'SHARED-ITEM',
        ])->assertOk();

        $this->assertSame('Nomor order / resi ambigu', app(ShipmentReturnReviewComparison::class)->compare($return->fresh())[0]['status']);
        $return->update(['status' => 'posted']);
        $this->assertSame([], app(MarketplaceReturnWarehouseReceiptService::class)
            ->forReviewRows([['order' => $firstOrder, 'items' => collect([$orderItem])]]));
    }

    public function test_existing_draft_can_detect_store_and_ambiguous_orders_are_not_assigned(): void
    {
        [$store, $other] = $this->stores();
        $this->order($store, 'SHARED');
        $this->order($other, 'SHARED');
        $this->order($store, 'UNIQUE');
        $return = ShipmentReturn::create(['code' => 'RET-EXISTING', 'date' => now()->toDateString(), 'status' => 'draft']);
        ShipmentReturnOrderScan::create(['shipment_return_id' => $return->id, 'order_number' => 'SHARED']);
        $resolver = app(ShipmentReturnStoreResolver::class);
        $this->assertNull($resolver->assign($return));
        $this->assertNull($return->fresh()->store_id);

        ShipmentReturnOrderScan::create(['shipment_return_id' => $return->id, 'order_number' => 'UNIQUE']);
        $item = Item::create(['code' => 'AUTO-A', 'name' => 'Item A', 'type' => 'finished_good']);
        ShipmentReturnLine::create(['shipment_return_id' => $return->id, 'item_id' => $item->id, 'qty' => 1, 'remarks' => 'UNIQUE']);
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'RET-EXISTING']);
        $this->actingAs($user)->get(route('sales.shipment_returns.show', $return))
            ->assertOk()->assertSee('JJJ')->assertSee('Toko asal order / resi');
        $this->assertNull($return->fresh()->store_id);
        $this->post(route('sales.shipment_returns.submit', $return))->assertRedirect(route('sales.shipment_returns.show', $return));
        $this->assertSame($store->id, $return->fresh()->store_id);
    }

    private function stores(): array
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        return [
            Store::create(['channel_id' => $channel->id, 'code' => 'JJJ', 'name' => 'Toko JJJ']),
            Store::create(['channel_id' => $channel->id, 'code' => 'OTHER', 'name' => 'Toko Lain']),
        ];
    }

    private function order(Store $store, string $number): MarketplaceOrder
    {
        return MarketplaceOrder::create([
            'store_id' => $store->id, 'channel_order_id' => $number, 'external_order_id' => $number,
            'order_status' => 'TO_RETURN', 'order_date' => now()->toDateString(),
        ]);
    }
}
