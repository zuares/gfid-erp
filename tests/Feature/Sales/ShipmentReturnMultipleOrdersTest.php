<?php

namespace Tests\Feature\Sales;

use App\Models\Item;
use App\Models\ShipmentReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShipmentReturnMultipleOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_return_does_not_require_a_store(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'RET-ALL-STORES']);
        $this->actingAs($user)->get(route('sales.shipment_returns.create'))
            ->assertOk()->assertSee('Setiap order / resi akan dicari di semua toko.');
        $this->post(route('sales.shipment_returns.store'), [
            'date' => now()->toDateString(), 'scan_mode' => 'order_first',
        ])->assertRedirect();
        $this->assertNull(ShipmentReturn::query()->latest('id')->first()->store_id);
    }

    public function test_items_are_saved_under_each_order_in_the_same_draft(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'RET-MULTI']);
        $item = Item::create(['code' => 'RET-A', 'name' => 'Item A', 'type' => 'finished_good', 'unit' => 'pcs']);
        $other = Item::create(['code' => 'RET-B', 'name' => 'Item B', 'type' => 'finished_good', 'unit' => 'pcs']);
        $return = ShipmentReturn::create(['code' => 'RET-MULTI', 'date' => now()->toDateString(), 'status' => 'draft']);

        $this->actingAs($user);
        foreach (['ORDER-A', 'ORDER-B'] as $order) {
            $this->postJson(route('sales.shipment_returns.scan_order', $return), ['order_number' => $order])->assertOk();
        }

        foreach ([['ORDER-A', $item, 2], ['ORDER-A', $other, 1], ['ORDER-B', $item, 3]] as [$order, $product, $qty]) {
            $this->postJson(route('sales.shipment_returns.scan_item', $return), [
                'order_number' => $order, 'scan_code' => $product->code, 'qty' => $qty,
            ])->assertOk();
        }

        $this->assertDatabaseHas('shipment_return_lines', ['shipment_return_id' => $return->id, 'remarks' => 'ORDER-A', 'item_id' => $item->id, 'qty' => 2]);
        $this->assertDatabaseHas('shipment_return_lines', ['shipment_return_id' => $return->id, 'remarks' => 'ORDER-A', 'item_id' => $other->id, 'qty' => 1]);
        $this->assertDatabaseHas('shipment_return_lines', ['shipment_return_id' => $return->id, 'remarks' => 'ORDER-B', 'item_id' => $item->id, 'qty' => 3]);
        $this->assertSame(6, (int) $return->fresh()->total_qty);
        $this->get(route('sales.shipment_returns.edit', $return))
            ->assertOk()->assertSee('Tambah order')->assertSee('ORDER-A')->assertSee('ORDER-B');
    }
}
