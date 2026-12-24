<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceReturn;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketplaceRevenueCasesTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_delivery_and_returns_are_available_separately(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'CASES', 'name' => 'Cases', 'status' => 'active', 'is_active' => true]);
        $date = '2026-12-20';
        foreach (['FAILED-1' => 'FAILED_DELIVERY', 'FAILED-2' => 'UNDELIVERED', 'CANCEL-1' => 'CANCELLED'] as $reference => $status) {
            MarketplaceOrder::create([
                'store_id' => $store->id, 'channel_order_id' => $reference, 'external_order_id' => $reference,
                'order_status' => $status, 'status' => $status, 'total_amount' => 100000,
                'shipping_awb_no' => 'AWB-'.$reference,
                'ordered_at' => $date.' 10:00:00', 'order_date' => $date.' 10:00:00', 'raw_json' => [],
            ]);
        }
        foreach ([
            ['return_sn' => 'RTS-1', 'order_sn' => 'FAILED-1', 'reason_text_code' => 'RTS'],
            ['return_sn' => 'REFUND-1', 'order_sn' => 'OTHER', 'reason_text_code' => 'DAMAGED'],
        ] as $row) {
            MarketplaceReturn::create($row + [
                'store_id' => $store->id, 'status' => 'REQUESTED', 'return_solution' => 0,
                'amount_before_discount' => 50000, 'create_time' => strtotime($date.' 12:00:00'),
            ]);
        }
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'REVENUE-CASES']);
        $query = http_build_query(['store_id' => $store->id, 'platform' => 'shopee', 'date_from' => $date, 'date_to' => $date]);
        $failed = $this->actingAs($user)->getJson('/api/marketplace/analytics-return-orders?'.$query.'&type=failed_delivery');
        $failed->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('summary.amount', 150000);
        $this->assertEqualsCanonicalizing(['FAILED-1', 'FAILED-2'], collect($failed->json('data'))->pluck('order_sn')->all());

        $this->actingAs($user)->getJson('/api/marketplace/analytics-return-orders?'.$query.'&type=return_refund')
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->actingAs($user)->getJson('/api/marketplace/analytics-return-orders?'.$query.'&type=invalid')
            ->assertUnprocessable();
        $this->actingAs($user)->get('/marketplace/analytics?view=revenue')
            ->assertOk()->assertSee('data-revenue-panel="cases"', false)
            ->assertSee('Pengiriman gagal')->assertSee('Retur &amp; Kendala', false);
    }
}
