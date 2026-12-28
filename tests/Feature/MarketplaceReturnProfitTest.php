<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Item;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\MarketplaceReturn;
use App\Models\ShipmentReturn;
use App\Models\ShipmentReturnLine;
use App\Models\ShipmentReturnOrderScan;
use App\Models\ShipmentReturnOrderScanItem;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use App\Services\Marketplace\MarketplaceReturnProfitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketplaceReturnProfitTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'RET', 'name' => 'Retur', 'is_active' => true, 'status' => 'active']);
        $item = Item::create(['code' => 'RET-ITEM', 'name' => 'Item']);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id, 'external_order_id' => 'RET-1', 'channel_order_id' => 'RET-1',
            'order_status' => 'RETURNED', 'ordered_at' => '2026-11-10 10:00:00', 'order_date' => '2026-11-10',
            'subtotal_items' => 200000, 'total_amount' => 200000,
        ]);
        $line = MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id, 'order_id' => $order->id, 'internal_item_id' => $item->id,
            'qty' => 2, 'hpp_snapshot' => 60000, 'hpp_total_snapshot' => 120000, 'data_status' => 'valid',
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id, 'order_id' => $order->id, 'channel_order_id' => 'RET-1',
            'buyer_payment_amount' => 200000, 'final_income' => 95000, 'drc_adjustable_refund' => 100000,
            'return_refund_status' => 'refunded', 'settlement_time' => '2026-11-12 10:00:00',
        ]);
        $header = ShipmentReturn::create(['code' => 'RET-WH-1', 'store_id' => $store->id, 'date' => '2026-11-12', 'status' => 'posted']);
        $receipt = ShipmentReturnLine::create(['shipment_return_id' => $header->id, 'item_id' => $item->id, 'qty' => 1, 'profit_disposition' => 'sellable']);
        $scan = ShipmentReturnOrderScan::create(['shipment_return_id' => $header->id, 'order_number' => 'RET-1']);
        ShipmentReturnOrderScanItem::create([
            'shipment_return_order_scan_id' => $scan->id, 'item_id' => $item->id,
            'shipment_return_line_id' => $receipt->id, 'qty_scanned' => 1,
        ]);
        return compact('store', 'order', 'line', 'receipt');
    }

    public function test_partial_return_recovers_only_reviewed_quantity_and_keeps_partial_payout(): void
    {
        $f = $this->fixture();
        $service = app(MarketplaceReturnProfitService::class);
        $rows = $service->dispositions([$f['order']]);
        $result = $service->recovery([$f['line']], $rows[$f['order']->id], true);
        $this->assertEquals(60000, $result['recovered']);
        $this->assertEquals(60000, $result['pending']);

        $request = \Illuminate\Http\Request::create('/', 'GET', [
            'tab' => 'semua', 'store_id' => $f['store']->id,
            'order_date_from' => '2026-11-10', 'order_date_to' => '2026-11-10',
        ]);
        $meta = app(\App\Http\Controllers\MarketplaceController::class)->settlements($request)->getData(true)['meta'];
        $this->assertEquals(95000, $meta['kpi_net']);
        $this->assertEquals(60000, $meta['kpi_cogs']);
        $this->assertEquals(35000, $meta['kpi_gross_profit']);
        $this->assertEquals(60000, $meta['kpi_return_cogs_pending_review']);
        $product = app(\App\Http\Controllers\MarketplaceFinanceController::class)->incomeProducts($request)->getData(true)['meta'];
        $this->assertEquals(60000, $product['total_cogs']);
        $this->assertEquals(35000, $product['total_profit']);
        $analytics = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'tiktok', 'store_id' => $f['store']->id,
            'date_from' => '2026-11-10', 'date_to' => '2026-11-10',
        ])['current']['profit_ledger'];
        $this->assertEquals(60000, $analytics['cogs']);
        $this->assertEquals(35000, $analytics['profit_before_ads']);
        $this->assertEquals(60000, $analytics['return_cogs_pending_review']);
    }

    public function test_damaged_receipts_restore_reviewed_value_and_posted_pending_is_accepted(): void
    {
        $f = $this->fixture();
        $service = app(MarketplaceReturnProfitService::class);
        $f['receipt']->update(['profit_disposition' => 'damaged', 'recoverable_unit_cost' => 15000]);
        $rows = $service->dispositions([$f['order']]);
        $result = $service->recovery([$f['line']], $rows[$f['order']->id], true);
        $this->assertEquals(15000, $result['recovered']);
        $this->assertEquals(45000, $result['loss']);
        $this->assertEquals(60000, $result['pending']);
        $f['receipt']->update(['profit_disposition' => 'pending', 'recoverable_unit_cost' => null]);
        $rows = $service->dispositions([$f['order']]);
        $this->assertEquals(60000, $service->recovery([$f['line']], $rows[$f['order']->id], true)['recovered']);
    }

    public function test_legacy_receipt_without_store_is_matched_only_when_order_is_globally_unique(): void
    {
        $f = $this->fixture();
        $f['receipt']->header()->update(['store_id' => null]);
        $f['receipt']->update(['profit_disposition' => 'pending']);
        $service = app(MarketplaceReturnProfitService::class);
        $rows = $service->dispositions([$f['order']]);
        $result = $service->recovery([$f['line']], $rows[$f['order']->id], true);
        $this->assertEquals(60000, $result['pending']);
        $this->assertEquals(60000, $result['recovered']);

        $other = Store::create(['channel_id' => $f['store']->channel_id, 'code' => 'OTHER', 'name' => 'Other', 'is_active' => true, 'status' => 'active']);
        MarketplaceOrder::create([
            'store_id' => $other->id, 'channel_order_id' => 'RET-1', 'external_order_id' => 'RET-1',
            'order_status' => 'RETURNED', 'order_date' => '2026-11-10',
        ]);
        $this->assertSame([], $service->dispositions([$f['order']]));
    }

    public function test_legacy_link_repair_is_dry_run_by_default_and_idempotent(): void
    {
        $f = $this->fixture();
        $f['receipt']->header()->update(['store_id' => null]);
        ShipmentReturnOrderScanItem::query()->where('shipment_return_line_id', $f['receipt']->id)->delete();
        $this->artisan('marketplace:repair-return-warehouse-links')->assertSuccessful();
        $this->assertDatabaseHas('shipment_returns', ['id' => $f['receipt']->shipment_return_id, 'store_id' => null]);
        $this->artisan('marketplace:repair-return-warehouse-links', ['--apply' => true])->assertSuccessful();
        $this->assertDatabaseHas('shipment_returns', ['id' => $f['receipt']->shipment_return_id, 'store_id' => $f['store']->id]);
        $this->assertDatabaseHas('shipment_return_order_scan_items', [
            'shipment_return_line_id' => $f['receipt']->id, 'qty_scanned' => 1,
        ]);
        $this->assertDatabaseHas('shipment_return_lines', ['id' => $f['receipt']->id, 'profit_disposition' => 'sellable']);
        $this->artisan('marketplace:repair-return-warehouse-links', ['--apply' => true])->assertSuccessful();
        $this->assertEquals(1, ShipmentReturnOrderScanItem::where('shipment_return_line_id', $f['receipt']->id)->count());
    }

    public function test_failed_delivery_awb_links_only_to_a_unique_order(): void
    {
        $f = $this->fixture();
        $f['order']->update(['shipping_awb_no' => 'SPX-TEST']);
        $f['receipt']->header()->update(['store_id' => null]);
        ShipmentReturnOrderScan::query()->where('shipment_return_id', $f['receipt']->shipment_return_id)
            ->update(['order_number' => 'SPX-TEST']);
        $service = app(MarketplaceReturnProfitService::class);
        $rows = $service->dispositions([$f['order']->fresh()]);
        $this->assertEquals(60000, $service->recovery([$f['line']], $rows[$f['order']->id], true)['recovered']);

        $other = Store::create(['channel_id' => $f['store']->channel_id, 'code' => 'AWB-OTHER', 'name' => 'Other', 'is_active' => true, 'status' => 'active']);
        MarketplaceOrder::create([
            'store_id' => $other->id, 'channel_order_id' => 'OTHER-ORDER', 'external_order_id' => 'OTHER-ORDER', 'shipping_awb_no' => 'SPX-TEST',
            'order_status' => 'RETURNED', 'order_date' => '2026-11-10',
        ]);
        $this->assertSame([], $service->dispositions([$f['order']->fresh()]));
    }

    public function test_backfill_accepts_posted_items_without_overwriting_damage_or_drafts(): void
    {
        $f = $this->fixture();
        $f['receipt']->update(['profit_disposition' => 'pending']);
        $damaged = ShipmentReturnLine::create([
            'shipment_return_id' => $f['receipt']->shipment_return_id, 'item_id' => $f['receipt']->item_id,
            'qty' => 1, 'profit_disposition' => 'damaged', 'recoverable_unit_cost' => 15000,
        ]);
        $draft = ShipmentReturn::create(['code' => 'RET-DRAFT', 'date' => '2026-11-12', 'status' => 'draft']);
        $draftLine = ShipmentReturnLine::create([
            'shipment_return_id' => $draft->id, 'item_id' => $f['receipt']->item_id, 'qty' => 1,
        ]);
        $this->artisan('marketplace:backfill-received-return-hpp')->assertSuccessful();
        $this->assertDatabaseHas('shipment_return_lines', ['id' => $f['receipt']->id, 'profit_disposition' => 'pending']);
        $this->artisan('marketplace:backfill-received-return-hpp', ['--apply' => true])->assertSuccessful();
        $this->assertDatabaseHas('shipment_return_lines', ['id' => $f['receipt']->id, 'profit_disposition' => 'sellable']);
        $this->assertDatabaseHas('shipment_return_lines', ['id' => $damaged->id, 'profit_disposition' => 'damaged', 'recoverable_unit_cost' => 15000]);
        $this->assertDatabaseHas('shipment_return_lines', ['id' => $draftLine->id, 'profit_disposition' => 'pending']);
    }

    public function test_receiving_into_wh_rts_marks_items_as_accepted(): void
    {
        $f = $this->fixture();
        $f['receipt']->header()->update(['status' => 'draft']);
        $f['receipt']->update(['profit_disposition' => 'pending']);
        \App\Models\Warehouse::create(['code' => 'WH-RTS', 'name' => 'Retur', 'active' => true]);
        $this->mock(\App\Services\Inventory\InventoryService::class, function ($mock) {
            $mock->shouldReceive('stockIn')->once()->andReturnNull();
        });
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RET-RECEIVE']);
        $this->actingAs($owner)->post(route('sales.shipment_returns.receive', $f['receipt']->shipment_return_id))->assertRedirect();
        $this->assertDatabaseHas('shipment_return_lines', ['id' => $f['receipt']->id, 'profit_disposition' => 'sellable']);
        $this->assertDatabaseHas('shipment_returns', ['id' => $f['receipt']->shipment_return_id, 'status' => 'posted']);
    }

    public function test_unconfirmed_return_does_not_use_old_positive_payout(): void
    {
        $f = $this->fixture();
        MarketplaceOrderSettlement::where('order_id', $f['order']->id)->update([
            'return_refund_status' => 'return_requested', 'drc_adjustable_refund' => 0, 'final_income' => 190000,
        ]);
        $request = \Illuminate\Http\Request::create('/', 'GET', ['tab' => 'semua', 'store_id' => $f['store']->id]);
        $meta = app(\App\Http\Controllers\MarketplaceController::class)->settlements($request)->getData(true)['meta'];
        $this->assertEquals(0, $meta['kpi_net']);
        $this->assertEquals(60000, $meta['kpi_cogs']);
    }
    public function test_reviewed_lost_remainder_keeps_cost_without_pending_review(): void
    {
        $f = $this->fixture();
        $service = app(MarketplaceReturnProfitService::class);
        $request = \Illuminate\Http\Request::create('/', 'PATCH', ['outcome' => 'lost']);
        app(\App\Http\Controllers\MarketplaceController::class)->reviewReturnRemainder($request, $f['order']);
        $order = $f['order']->fresh();
        $rows = $service->dispositions([$order]);
        $result = $service->recovery([$f['line']], $rows[$order->id], true, $order->return_remainder_outcome);
        $this->assertEquals(60000, $result['recovered']);
        $this->assertEquals(0, $result['pending']);
        $this->assertEquals(60000, $result['loss']);
        $this->assertSame('lost', $order->return_remainder_outcome);
        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'tiktok', 'store_id' => $f['store']->id,
            'date_from' => '2026-11-10', 'date_to' => '2026-11-10',
        ])['current']['profit_ledger'];
        $this->assertEquals(60000, $summary['cogs']);
        $this->assertEquals(0, $summary['return_cogs_pending_review']);
    }

    public function test_cancel_before_shipping_keeps_actual_fee_and_no_cogs(): void
    {
        $f = $this->fixture();
        $f['receipt']->header()->update(['status' => 'draft']);
        $f['order']->update(['order_status' => 'CANCELLED_BEFORE_SHIPPING']);
        MarketplaceOrderSettlement::where('order_id', $f['order']->id)->update([
            'return_refund_status' => 'none', 'drc_adjustable_refund' => 0, 'final_income' => -8000,
        ]);
        $request = \Illuminate\Http\Request::create('/', 'GET', ['tab' => 'semua', 'store_id' => $f['store']->id]);
        $meta = app(\App\Http\Controllers\MarketplaceController::class)->settlements($request)->getData(true)['meta'];
        $this->assertEquals(-8000, $meta['kpi_net']);
        $this->assertEquals(0, $meta['kpi_cogs']);
    }

    public function test_failed_delivery_keeps_cost_until_goods_are_reviewed(): void
    {
        $f = $this->fixture();
        $f['receipt']->header()->update(['status' => 'draft']);
        $f['order']->update(['order_status' => 'SHIPPED', 'delivery_failed' => true]);
        MarketplaceOrderSettlement::where('order_id', $f['order']->id)->update([
            'return_refund_status' => 'return_requested', 'drc_adjustable_refund' => 0, 'final_income' => 190000,
        ]);
        $request = \Illuminate\Http\Request::create('/', 'GET', ['tab' => 'semua', 'store_id' => $f['store']->id]);
        $meta = app(\App\Http\Controllers\MarketplaceController::class)->settlements($request)->getData(true)['meta'];
        $this->assertEquals(0, $meta['kpi_net']);
        $this->assertEquals(120000, $meta['kpi_cogs']);
        $this->assertEquals(120000, $meta['kpi_return_cogs_pending_review']);
    }

    public function test_review_page_filters_and_saves_warehouse_and_remainder_decisions(): void
    {
        $f = $this->fixture();
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-REVIEW']);
        $response = $this->actingAs($owner)->get(route('marketplace.return-review', ['store_id' => $f['store']->id]));
        $response->assertOk()->assertSee('Peninjauan Retur')->assertSee('RET-1')
            ->assertSee('HPP masih ditinjau')->assertSee('Simpan kondisi');

        $this->from(route('marketplace.return-review'))->patch(
            route('sales.shipment_returns.profit_disposition', [$f['receipt']->shipment_return_id, $f['receipt']->id]),
            ['profit_disposition' => 'damaged', 'recoverable_unit_cost' => 15000]
        )->assertRedirect();
        $this->assertDatabaseHas('shipment_return_lines', ['id' => $f['receipt']->id, 'profit_disposition' => 'damaged']);

        $this->from(route('marketplace.return-review'))->patch(
            route('marketplace.return-review.update', $f['order']), ['outcome' => 'lost']
        )->assertRedirect();
        $this->assertDatabaseHas('marketplace_orders', ['id' => $f['order']->id, 'return_remainder_outcome' => 'lost']);
        $this->get(route('marketplace.return-review', ['status' => 'reviewed']))
            ->assertOk()->assertSee('RET-1')->assertSee('Kerugian HPP retur');
        $this->get(route('marketplace.return-review', ['status' => 'pending']))
            ->assertOk()->assertDontSee('RET-1');
    }

    public function test_review_page_requires_marketplace_access(): void
    {
        $this->get(route('marketplace.return-review'))->assertRedirect();
    }

    public function test_ready_to_ship_orders_are_excluded_from_pending_review(): void
    {
        $f = $this->fixture();
        $f['order']->update(['order_status' => 'ready_to_ship']);
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-READY']);

        $this->actingAs($owner)->get(route('marketplace.return-review', [
            'status' => 'pending', 'store_id' => $f['store']->id,
        ]))->assertOk()->assertDontSee('RET-1')
            ->assertViewHas('totals', fn ($totals) => $totals['pending_count'] === 0 && $totals['pending_cogs'] == 0);

        $f['order']->update(['order_status' => 'RETURNED']);
        $this->get(route('marketplace.return-review', ['status' => 'pending', 'store_id' => $f['store']->id]))
            ->assertOk()->assertSee('RET-1');
    }

    public function test_review_only_includes_failed_delivery_and_returns(): void
    {
        $f = $this->fixture();
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-STATUS']);
        $this->actingAs($owner);

        // Existing refund and warehouse records must not admit completed or cancelled orders.
        foreach (['COMPLETED', 'cancelled', 'CANCELLED_AFTER_SHIPPING', 'BATAL', 'READY_TO_SHIP'] as $status) {
            $f['order']->update(['order_status' => $status, 'delivery_failed' => false, 'shipped_at' => now()]);
            foreach (['pending', 'reviewed', 'all'] as $tab) {
                $this->get(route('marketplace.return-review', ['status' => $tab, 'store_id' => $f['store']->id]))
                    ->assertOk()->assertDontSee('RET-1')
                    ->assertViewHas('totals', fn ($totals) => $totals['pending_count'] === 0 && $totals['reviewed_count'] === 0);
            }
        }

        MarketplaceOrderSettlement::where('order_id', $f['order']->id)->update([
            'return_refund_status' => 'none', 'drc_adjustable_refund' => 0, 'reversal_amount' => 0,
        ]);
        $f['order']->update(['order_status' => 'SHIPPED', 'delivery_failed' => false]);
        $url = route('marketplace.return-review', ['status' => 'pending', 'store_id' => $f['store']->id]);
        $this->get($url)->assertOk()->assertDontSee('RET-1');
        $f['order']->update(['delivery_failed' => true]);
        $this->get(route('marketplace.return-review', ['type' => 'failed', 'store_id' => $f['store']->id]))
            ->assertOk()->assertSee('RET-1');
        foreach (['TO_RETURN', 'RETURNING', 'RETURNED', 'REFUND', 'REFUNDED', 'FAILED_DELIVERY'] as $status) {
            $f['order']->update(['order_status' => $status, 'delivery_failed' => false]);
            $this->get($status === 'FAILED_DELIVERY' ? $url.'&type=failed' : $url)->assertOk()->assertSee('RET-1');
        }
    }

    public function test_shopee_cancelled_with_failed_logistics_is_included(): void
    {
        $f = $this->fixture();
        $shopee = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $f['store']->update(['channel_id' => $shopee->id]);
        $f['order']->update(['order_status' => 'CANCELLED', 'raw_json' => [
            'order_status' => 'CANCELLED', 'logistics_status' => 'LOGISTICS_DELIVERY_FAILED',
        ]]);
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-SHOPEE']);
        $url = route('marketplace.return-review', ['status' => 'pending', 'type' => 'failed', 'store_id' => $f['store']->id]);
        $this->actingAs($owner)->get($url)->assertOk()->assertSee('RET-1')->assertSee('Lacak pengiriman');

        $f['order']->update(['raw_json' => ['package_list' => [['logistics_status' => 'LOGISTICS_DELIVERY_FAILED']]]]);
        $this->get($url)->assertOk()->assertSee('RET-1');
        $f['order']->update(['raw_json' => ['logistics_status' => 'LOGISTICS_CANCELED']]);
        $this->get($url)->assertOk()->assertDontSee('RET-1');

        $f['store']->update(['channel_id' => Channel::where('code', 'tiktok')->firstOrFail()->id]);
        $f['order']->update(['raw_json' => ['logistics_status' => 'LOGISTICS_DELIVERY_FAILED']]);
        $this->get($url)->assertOk()->assertSee('RET-1');
        $f['order']->update(['raw_json' => [], 'delivery_failed' => false]);
        $this->get($url)->assertOk()->assertDontSee('RET-1');
        $f['order']->update(['delivery_failed' => true]);
        $this->get($url)->assertOk()->assertSee('RET-1');
    }

    public function test_review_separates_failed_deliveries_from_returns(): void
    {
        $f = $this->fixture();
        $failed = $f['order']->replicate();
        $failed->fill(['channel_order_id' => 'FAIL-2', 'external_order_id' => 'FAIL-2',
            'order_status' => 'SHIPPED', 'delivery_failed' => true])->save();
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-TABS']);
        $this->actingAs($owner);

        $this->get(route('marketplace.return-review', ['type' => 'return', 'status' => 'all']))
            ->assertOk()->assertSee('RET-1')->assertDontSee('FAIL-2')
            ->assertViewHas('type', 'return');
        $this->get(route('marketplace.return-review', ['type' => 'failed', 'status' => 'all']))
            ->assertOk()->assertSee('FAIL-2')->assertDontSee('RET-1')->assertSee('Lacak pengiriman')
            ->assertViewHas('type', 'failed');
        $this->get(route('marketplace.return-review', ['type' => 'all', 'status' => 'all']))
            ->assertOk()->assertSee('RET-1')->assertSee('FAIL-2')
            ->assertSee('Lacak retur')->assertSee('Lacak pengiriman')
            ->assertViewHas('totals', fn ($totals) => $totals['pending_count'] + $totals['reviewed_count'] === 2);
        $this->get(route('marketplace.return-review'))
            ->assertOk()->assertSee('RET-1')->assertSee('FAIL-2')->assertViewHas('type', 'all');
    }

    public function test_review_links_scanned_items_to_warehouse_return_without_posting_stock(): void
    {
        $f = $this->fixture();
        $header = $f['receipt']->header()->firstOrFail();
        $header->update(['status' => 'draft']);
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-SCAN']);
        $response = $this->actingAs($owner)->get(route('marketplace.return-review'));
        $response->assertOk()->assertSee('Menunggu posting')->assertDontSee('Diterima WH-RTS')->assertSee('Stok belum diposting')
            ->assertSee(route('sales.shipment_returns.edit', $header->id));
        $this->assertDatabaseHas('shipment_returns', ['id' => $header->id, 'status' => 'draft']);

        $f['receipt']->update(['qty' => 2]);
        ShipmentReturnOrderScanItem::where('shipment_return_line_id', $f['receipt']->id)->update(['qty_scanned' => 2]);
        $this->get(route('marketplace.return-review'))->assertOk()->assertSee('Menunggu posting')->assertDontSee('Diterima WH-RTS');

        $header->update(['status' => 'posted']);
        $this->get(route('marketplace.return-review', ['status' => 'all']))->assertOk()->assertSee('Diterima WH-RTS')
            ->assertSee('2/2 item · WH-RTS')->assertDontSee('Menunggu posting');

        $f['receipt']->update(['qty' => 1]);
        ShipmentReturnOrderScanItem::where('shipment_return_line_id', $f['receipt']->id)->update(['qty_scanned' => 1]);
        $this->get(route('marketplace.return-review', ['status' => 'all']))->assertOk()->assertSee('Sebagian diterima')
            ->assertSee('1/2 item · WH-RTS');

        ShipmentReturnOrderScanItem::where('shipment_return_line_id', $f['receipt']->id)->update(['qty_scanned' => 0]);
        $this->get(route('marketplace.return-review'))->assertOk()->assertDontSee('Diterima WH-RTS')->assertDontSee('Sebagian diterima')
            ->assertDontSee(route('sales.shipment_returns.edit', $header->id));
    }

    public function test_review_can_search_by_tracking_number_and_show_tracking_action(): void
    {
        $f = $this->fixture();
        $f['order']->update(['shipping_awb_no' => 'AWB-TEST-123', 'delivery_failed' => true]);
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-TRACK']);
        $this->actingAs($owner)->get(route('marketplace.return-review', [
            'search' => 'AWB-TEST-123', 'type' => 'failed', 'date_from' => '2026-11-10', 'date_to' => '2026-11-10',
        ]))->assertOk()->assertSee('RET-1')->assertSee('Lacak pengiriman')
            ->assertSee('aria-controls="rr-detail-'.$f['order']->id.'"', false)
            ->assertDontSee('>Periksa<', false)
            ->assertSee('/api/marketplace/stores/'.$f['store']->id.'/orders/RET-1/tracking')
            ->assertSee('id="rr-period"', false)
            ->assertSee('name="date_from"', false)->assertSee('name="date_to"', false);
        $this->get(route('marketplace.return-review', ['search' => 'AWB-OTHER']))
            ->assertOk()->assertDontSee('RET-1');
    }

    public function test_review_exposes_live_return_tracking_for_each_return(): void
    {
        $f = $this->fixture();
        MarketplaceReturn::create([
            'store_id' => $f['store']->id, 'order_sn' => 'RET-1', 'return_sn' => 'RETURN-TRACK',
            'tracking_number' => 'AWB-RETURN', 'status' => 'REQUESTED',
        ]);
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-LIVE']);
        $response = $this->actingAs($owner)->get(route('marketplace.return-review', ['type' => 'return']))
            ->assertOk()->assertSee('data-rr-tracking-url=', false)
            ->assertSee('/api/marketplace/stores/'.$f['store']->id.'/returns/RETURN-TRACK/tracking')
            ->assertSee('Memuat status…');
        $this->assertMatchesRegularExpression('/rr-status-cell[^>]*>.*?data-rr-tracking-url=/s', $response->getContent());
    }

    public function test_review_displays_marketplace_product_and_financial_details(): void
    {
        $f = $this->fixture();
        $f['line']->update([
            'item_name' => 'Produk Shopee', 'marketplace_sku' => 'SHP-VARIAN-01',
            'image_url' => 'https://example.com/product.jpg',
        ]);
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-PRODUCT']);
        $this->actingAs($owner)->get(route('marketplace.return-review'))
            ->assertOk()->assertDontSee('Produk Shopee')->assertSee('SHP-VARIAN-01')
            ->assertSee('https://example.com/product.jpg')->assertSee('HPP masih ditinjau')
            ->assertSee('HPP awal')->assertSee('HPP dipulihkan')->assertSee('Kerugian HPP')
            ->assertSee('Refund tercatat')->assertSee('Payout settlement');
    }

    public function test_review_kpis_use_recovery_and_recorded_refunds_with_selected_filters(): void
    {
        $f = $this->fixture();
        $f['receipt']->update(['profit_disposition' => 'damaged', 'recoverable_unit_cost' => 15000]);
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-KPI']);
        $response = $this->actingAs($owner)->get(route('marketplace.return-review', [
            'store_id' => $f['store']->id, 'date_from' => '2026-11-10', 'date_to' => '2026-11-10',
        ]));
        $response->assertOk()->assertSee('HPP menunggu penerimaan')->assertSee('HPP dipulihkan')
            ->assertSee('Kerugian HPP retur')->assertSee('Total refund')->assertSee('Retur belum ditinjau')
            ->assertViewHas('totals', fn ($totals) => $totals['pending_cogs'] == 60000
                && $totals['recovered_cogs'] == 15000 && $totals['loss'] == 45000
                && $totals['refund'] == 100000 && $totals['pending_count'] == 1);

        $this->get(route('marketplace.return-review', ['date_from' => '2026-11-11']))
            ->assertOk()->assertViewHas('totals', fn ($totals) => $totals['refund'] == 0
                && $totals['recovered_cogs'] == 0 && $totals['pending_count'] == 0);

        MarketplaceOrderSettlement::where('order_id', $f['order']->id)->update(['settlement_time' => null]);
        $this->get(route('marketplace.return-review'))
            ->assertOk()->assertViewHas('totals', fn ($totals) => $totals['refund'] == 0);
    }

    public function test_review_displays_and_searches_return_numbers_for_the_matching_store(): void
    {
        $f = $this->fixture();
        MarketplaceReturn::create([
            'store_id' => $f['store']->id, 'order_sn' => 'RET-1', 'return_sn' => 'RETURN-123',
            'tracking_number' => 'RETURN-AWB-123', 'status' => 'PROCESSING',
        ]);
        $otherStore = Store::create([
            'channel_id' => $f['store']->channel_id, 'code' => 'RET-OTHER', 'name' => 'Toko Lain',
            'is_active' => true, 'status' => 'active',
        ]);
        MarketplaceReturn::create([
            'store_id' => $otherStore->id, 'order_sn' => 'RET-1', 'return_sn' => 'RETURN-OTHER',
            'tracking_number' => 'OTHER-AWB', 'status' => 'PROCESSING',
        ]);
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'employee_code' => 'RETURN-RESI']);
        $this->actingAs($owner)->get(route('marketplace.return-review', ['search' => 'RETURN-AWB-123']))
            ->assertOk()->assertSee('RETURN-123')->assertSee('RET-1')->assertSee('RETURN-AWB-123')
            ->assertSee('Lacak retur')->assertSee('/api/marketplace/stores/'.$f['store']->id.'/returns/RETURN-123/tracking')
            ->assertSee('data-rr-copy="RETURN-123"', false)
            ->assertSee('data-rr-copy="RET-1"', false)
            ->assertSee('data-rr-copy="RETURN-AWB-123"', false)
            ->assertSee('id="rr-tracking-modal"', false)
            ->assertSee('js/marketplace-return-review.js', false)
            ->assertDontSee('RETURN-OTHER')->assertDontSee('OTHER-AWB');
        $this->get(route('marketplace.return-review', ['search' => 'RETURN-123']))
            ->assertOk()->assertSee('RET-1');
        foreach (['return 123', 'awb 12', 'ret1'] as $partial) {
            $this->get(route('marketplace.return-review', ['search' => $partial]))
                ->assertOk()->assertSee('RET-1')->assertDontSee('OTHER-AWB');
        }
        $this->get(route('marketplace.return-review', ['search' => '%']))
            ->assertOk()->assertDontSee('RET-1');
    }

}
