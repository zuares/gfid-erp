<?php

namespace Tests\Feature\Sales;

use App\Models\Channel;
use App\Models\Item;
use App\Models\MarketplaceOrder;
use App\Models\ShipmentReturn;
use App\Models\ShipmentReturnLine;
use App\Models\ShipmentReturnOrderScan;
use App\Models\Store;
use App\Models\User;
use App\Services\Marketplace\ShipmentReturnStoreResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShipmentReturnStoreResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_scanning_an_order_finds_and_saves_its_store(): void
    {
        [$store, $other] = $this->stores();
        $this->order($store, 'RET-1');
        $return = ShipmentReturn::create(['code' => 'RET-AUTO', 'date' => now()->toDateString(), 'status' => 'draft']);
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'RET-AUTO']);
        $this->actingAs($user)->postJson(route('sales.shipment_returns.scan_order', $return), ['order_number' => 'ret-1'])
            ->assertOk()->assertJsonPath('store.code', 'JJJ');
        $this->assertSame($store->id, $return->fresh()->store_id);

        $this->order($other, 'RET-2');
        $this->postJson(route('sales.shipment_returns.scan_order', $return), ['order_number' => 'RET-2'])->assertOk();
        $this->assertSame($store->id, $return->fresh()->store_id);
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
            ->assertOk()->assertSee('JJJ')->assertSee('Terdeteksi dari nomor order');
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

    private function order(Store $store, string $number): void
    {
        MarketplaceOrder::create([
            'store_id' => $store->id, 'channel_order_id' => $number, 'external_order_id' => $number,
            'order_status' => 'TO_RETURN', 'order_date' => now()->toDateString(),
        ]);
    }
}
