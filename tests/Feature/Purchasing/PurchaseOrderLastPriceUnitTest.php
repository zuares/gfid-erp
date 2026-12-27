<?php

namespace Tests\Feature\Purchasing;

use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderLastPriceUnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_last_price_from_pack_po_is_normalized_to_stock_unit(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner', 'employee_code' => 'OWNER-'.uniqid()]));
        $item = $this->item('PACK', 'pack', 12);
        $supplier = $this->supplier();
        $order = PurchaseOrder::create([
            'code' => 'PO-LAST-PACK',
            'date' => '2026-12-01',
            'supplier_id' => $supplier->id,
            'status' => 'draft',
        ]);
        PurchaseOrderLine::create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'qty' => 1,
            'purchase_unit' => 'pack',
            'stock_unit' => 'pcs',
            'conversion_factor' => 12,
            'unit_price' => 1200,
            'line_total' => 1200,
        ]);
        SupplierPrice::create(['supplier_id' => $supplier->id, 'item_id' => $item->id, 'last_price' => 1200]);

        $this->getJson(route('purchasing.supplier_price', ['supplier_id' => $supplier->id, 'item_id' => $item->id]))
            ->assertOk()
            ->assertJsonPath('last_price', 1200)
            ->assertJsonPath('stock_unit_price', 100);
    }

    public function test_stock_price_from_receipt_cache_remains_per_piece(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner', 'employee_code' => 'OWNER-'.uniqid()]));
        $item = $this->item('LUSIN', 'lusin', 12);
        $supplier = $this->supplier();
        $order = PurchaseOrder::create([
            'code' => 'PO-LAST-LUSIN',
            'date' => '2026-12-01',
            'supplier_id' => $supplier->id,
            'status' => 'approved',
        ]);
        PurchaseOrderLine::create([
            'purchase_order_id' => $order->id,
            'item_id' => $item->id,
            'qty' => 1,
            'purchase_unit' => 'lusin',
            'stock_unit' => 'pcs',
            'conversion_factor' => 12,
            'unit_price' => 1200,
            'line_total' => 1200,
        ]);
        // Saat GRN diposting, cache harga supplier ditulis per pcs.
        SupplierPrice::create(['supplier_id' => $supplier->id, 'item_id' => $item->id, 'last_price' => 100]);

        $this->getJson(route('purchasing.supplier_price', ['supplier_id' => $supplier->id, 'item_id' => $item->id]))
            ->assertOk()
            ->assertJsonPath('last_price', 100)
            ->assertJsonPath('stock_unit_price', 100);
    }

    private function item(string $code, string $purchaseUnit, int $factor): Item
    {
        return Item::create([
            'code' => 'LAST-PRICE-'.$code,
            'name' => 'Last price '.$code,
            'type' => 'material',
            'unit' => 'pcs',
            'stock_unit' => 'pcs',
            'purchase_unit' => $purchaseUnit,
            'purchase_conversion_factor' => $factor,
            'active' => true,
        ]);
    }

    private function supplier(): Supplier
    {
        return Supplier::create(['code' => 'SUP-LAST-'.uniqid(), 'name' => 'Supplier harga terakhir', 'active' => true]);
    }
}
