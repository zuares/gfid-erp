<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketplace\MarketplaceSalesDashboardController;
use App\Models\Channel;
use App\Models\Item;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MarketplaceSalesDashboardCogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_and_products_cogs_use_items_hpp_with_base_unit_cost_fallback(): void
    {
        Queue::fake();

        $channel = Channel::create(['code' => 'SHP', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'SHP-COGS-'.uniqid(),
            'name' => 'Shopee COGS Test',
            'status' => 'active',
            'is_active' => true,
        ]);
        $hppItem = Item::create([
            'code' => 'COGS-HPP-'.uniqid(),
            'name' => 'Item dengan HPP',
            'unit' => 'pcs',
            'hpp' => 25000,
            'base_unit_cost' => 30000,
        ]);
        $fallbackItem = Item::create([
            'code' => 'COGS-BASE-'.uniqid(),
            'name' => 'Item fallback base',
            'unit' => 'pcs',
            'hpp' => 0,
            'base_unit_cost' => 12000,
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'channel_order_id' => 'SHP-COGS-001',
            'external_order_id' => 'SHP-COGS-001',
            'purchase_channel' => 'shopee',
            'order_status' => 'COMPLETED',
            'status' => 'completed',
            'subtotal_items' => 100000,
            'total_amount' => 100000,
            'ordered_at' => '2026-11-15 10:00:00',
            'order_date' => '2026-11-15 10:00:00',
        ]);

        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id,
            'order_id' => $order->id,
            'item_name' => $hppItem->name,
            'item_sku' => $hppItem->code,
            'internal_item_id' => $hppItem->id,
            'qty' => 2,
            'price' => 30000,
            'data_status' => 'valid',
        ]);
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id,
            'order_id' => $order->id,
            'item_name' => $fallbackItem->name,
            'item_sku' => $fallbackItem->code,
            'internal_item_id' => $fallbackItem->id,
            'qty' => 1,
            'price' => 40000,
            'data_status' => 'valid',
        ]);

        $view = app(MarketplaceSalesDashboardController::class)->index(Request::create(
            '/marketplace/dashboard/sales',
            'GET',
            [
                'tab' => 'products',
                'date_from' => '2026-11-01',
                'date_to' => '2026-11-30',
                '_sales_comparison' => 1,
            ],
        ));
        $data = $view->getData();
        $dailyCogs = (float) collect($data['daily'])->sum('cogs');
        $productCogs = (float) collect($data['products'])
            ->sum(fn ($product) => (float) ($product->hpp_total ?? 0));

        $this->assertSame(62000.0, $dailyCogs);
        $this->assertSame($dailyCogs, $productCogs);
    }
}
