<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardRepeatOrderVariantTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeat_order_displays_each_orders_variant_with_its_sku(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee', 'status' => 'active']);
        $store = Store::create([
            'channel_id' => $channel->id, 'code' => 'REPEAT-STORE', 'name' => 'Repeat Store',
            'status' => 'active', 'is_active' => true,
        ]);
        $previous = MarketplaceOrder::create([
            'store_id' => $store->id, 'external_order_id' => 'REPEAT-PREV',
            'buyer_username' => 'repeat-buyer', 'order_date' => now()->subDays(2),
            'status' => 'completed', 'order_status' => 'COMPLETED',
        ]);
        $current = MarketplaceOrder::create([
            'store_id' => $store->id, 'external_order_id' => 'REPEAT-TODAY',
            'buyer_username' => 'repeat-buyer', 'order_date' => now(),
            'status' => 'new', 'order_status' => 'READY_TO_SHIP',
        ]);
        MarketplaceOrderItem::create([
            'order_id' => $previous->id, 'external_sku' => 'SKU-OLD',
            'variant_snapshot' => 'Hitam / L', 'qty' => 1,
        ]);
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $current->id, 'order_id' => $current->id,
            'model_sku' => 'SKU-NEW', 'variant_name' => 'Biru / M', 'qty' => 2,
        ]);

        $rows = app(DashboardController::class)->shipmentWorklist()['repeat_orders'];
        $this->assertCount(1, $rows);
        $this->assertSame('Biru / M', $rows[0]['items'][0]['variant']);
        $this->assertSame('Hitam / L', $rows[0]['last_items'][0]['variant']);

        $html = view('dashboard.partials._list_repeat_orders', ['title' => 'Repeat', 'rows' => $rows])->render();
        $this->assertStringContainsString('Biru / M', $html);
        $this->assertStringContainsString('Hitam / L', $html);
    }
}
