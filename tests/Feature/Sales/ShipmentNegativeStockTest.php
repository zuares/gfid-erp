<?php

namespace Tests\Feature\Sales;

use App\Models\Account;
use App\Models\InventoryMutation;
use App\Models\InventoryStock;
use App\Models\Item;
use App\Models\Shipment;
use App\Models\ShipmentLine;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShipmentNegativeStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_allowed_negative_item_can_be_submitted_with_master_hpp(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'employee_code' => 'OWN-NEGATIVE-'.uniqid(),
        ]);
        $warehouse = $this->warehouse();
        $item = Item::create([
            'code' => 'NEGATIVE-FG-001',
            'name' => 'Finished Good Minus',
            'unit' => 'pcs',
            'type' => 'finished_good',
            'item_role' => 'finished_good',
            'hpp' => 50000,
            'base_unit_cost' => 50000,
            'allow_negative' => true,
            'active' => true,
        ]);
        InventoryStock::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'qty' => 0,
            'allocated_qty' => 1,
        ]);
        $shipment = $this->shipment('SHP-NEGATIVE-POST-001');
        ShipmentLine::create([
            'shipment_id' => $shipment->id,
            'item_id' => $item->id,
            'qty_scanned' => 1,
            'allocated_qty' => 1,
        ]);
        $this->account('5101', 'Test HPP', 'expense');
        $this->account('1203', 'Test Finished Goods', 'asset');

        $response = $this->actingAs($owner)
            ->post(route('sales.shipments.submit', $shipment));

        $response->assertRedirect(route('sales.shipments.index'));
        $response->assertSessionHas('status', 'success');
        $this->assertSame('posted', $shipment->fresh()->status);
        $this->assertSame(-1.0, (float) InventoryStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('item_id', $item->id)
            ->value('qty'));
        $this->assertSame(0.0, (float) InventoryStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('item_id', $item->id)
            ->value('allocated_qty'));
        $this->assertDatabaseHas('inventory_mutations', [
            'source_type' => 'shipment',
            'source_id' => $shipment->id,
            'item_id' => $item->id,
            'qty_change' => -1,
            'unit_cost' => 50000,
            'total_cost' => -50000,
        ]);
    }

    public function test_allowed_negative_item_without_hpp_is_blocked_before_posting(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'employee_code' => 'OWN-NEGATIVE-HPP-'.uniqid(),
        ]);
        $warehouse = $this->warehouse();
        $item = Item::create([
            'code' => 'NEGATIVE-FG-002',
            'name' => 'Finished Good Without HPP',
            'unit' => 'pcs',
            'type' => 'finished_good',
            'item_role' => 'finished_good',
            'hpp' => 0,
            'base_unit_cost' => 0,
            'allow_negative' => true,
            'active' => true,
        ]);
        InventoryStock::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'qty' => 0,
            'allocated_qty' => 1,
        ]);
        $shipment = $this->shipment('SHP-NEGATIVE-HPP-001');
        ShipmentLine::create([
            'shipment_id' => $shipment->id,
            'item_id' => $item->id,
            'qty_scanned' => 1,
            'allocated_qty' => 1,
        ]);

        $response = $this->actingAs($owner)
            ->post(route('sales.shipments.submit', $shipment));

        $response->assertRedirect(route('sales.shipments.edit', $shipment));
        $response->assertSessionHas('status', 'error');
        $this->assertStringContainsString('HPP belum tersedia', (string) session('message'));
        $this->assertSame('draft', $shipment->fresh()->status);
        $this->assertSame(0.0, (float) InventoryStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('item_id', $item->id)
            ->value('qty'));
        $this->assertDatabaseMissing('inventory_mutations', [
            'source_type' => 'shipment',
            'source_id' => $shipment->id,
        ]);
    }

    public function test_regular_sales_user_cannot_clear_all_shipment_lines(): void
    {
        $staff = User::factory()->create([
            'role' => 'operating',
            'employee_code' => 'STAFF-SHIPMENT-'.uniqid(),
        ]);
        $item = Item::create([
            'code' => 'CLEAR-GUARD-001',
            'name' => 'Clear Guard Item',
            'unit' => 'pcs',
            'type' => 'finished_good',
            'active' => true,
        ]);
        $shipment = $this->shipment('SHP-CLEAR-GUARD-001');
        $line = ShipmentLine::create([
            'shipment_id' => $shipment->id,
            'item_id' => $item->id,
            'qty_scanned' => 1,
            'allocated_qty' => 0,
        ]);

        $this->actingAs($staff)
            ->post(route('sales.shipments.clear_lines', $shipment))
            ->assertForbidden();

        $this->assertDatabaseHas('shipment_lines', ['id' => $line->id]);
    }

    public function test_shipment_import_preview_rejects_negative_qty_and_imports_valid_rows(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'employee_code' => 'OWN-IMPORT-'.uniqid(),
        ]);
        $warehouse = $this->warehouse();
        $item = Item::create([
            'code' => 'IMPORT-FG-001',
            'name' => 'Import Finished Good',
            'unit' => 'pcs',
            'type' => 'finished_good',
            'active' => true,
        ]);
        InventoryStock::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'qty' => 0,
            'allocated_qty' => 0,
        ]);
        $shipment = $this->shipment('SHP-IMPORT-001');

        $response = $this->actingAs($owner)
            ->post(route('sales.shipments.import_preview', $shipment), [
                'file' => UploadedFile::fake()->createWithContent(
                    'shipment.csv',
                    "Product,Quantity\n{$item->code},2\n{$item->code},-1\n"
                ),
            ]);

        $response->assertRedirect(route('sales.shipments.edit', $shipment).'?show_preview=1');
        $preview = session('shipment_import_preview.'.$shipment->id.'.rows');
        $this->assertSame('ok', $preview[0]['status']);
        $this->assertSame('error', $preview[1]['status']);
        $this->assertStringContainsString('lebih besar dari 0', $preview[1]['error']);

        $this->actingAs($owner)
            ->post(route('sales.shipments.import_lines', $shipment), [
                'rows' => [['product_code' => $item->code, 'qty' => 2]],
            ])
            ->assertRedirect(route('sales.shipments.edit', $shipment));

        $this->assertDatabaseHas('shipment_lines', [
            'shipment_id' => $shipment->id,
            'item_id' => $item->id,
            'qty_scanned' => 2,
            'allocated_qty' => 2,
        ]);
    }

    private function warehouse(): Warehouse
    {
        return Warehouse::create([
            'code' => 'WH-RTS',
            'name' => 'Gudang RTS',
            'type' => 'ready_to_sell',
            'active' => true,
        ]);
    }

    private function shipment(string $code): Shipment
    {
        return Shipment::create([
            'code' => $code,
            'shipment_type' => Shipment::TYPE_MANUAL,
            'dispatch_mode' => Shipment::DISPATCH_SINGLE,
            'date' => now()->toDateString(),
            'status' => 'draft',
        ]);
    }

    private function account(string $code, string $name, string $type): Account
    {
        return Account::create([
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'is_active' => true,
        ]);
    }
}
