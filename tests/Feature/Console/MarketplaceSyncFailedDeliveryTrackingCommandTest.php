<?php

namespace Tests\Feature\Console;

use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\Store;
use App\Services\Channels\ChannelManager;
use App\Services\Channels\TikTokShop\TikTokShopChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class MarketplaceSyncFailedDeliveryTrackingCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_option_is_available_and_handles_empty_batch(): void
    {
        $this->artisan('marketplace:sync-failed-deliveries', [
            '--backfill' => true,
            '--from' => '2026-08-01',
            '--to' => '2026-08-28',
            '--apply' => true,
        ])
            ->expectsOutput('Backfill selesai; tidak ada batch berikutnya.')
            ->assertExitCode(0);
    }

    public function test_cancelled_tiktok_order_with_awb_is_checked_for_failed_delivery(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id, 'code' => 'TT-FAILED', 'name' => 'TikTok Failed',
            'is_active' => true, 'status' => 'active', 'credentials' => ['access_token' => 'test-token'],
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id, 'channel_order_id' => 'TT-ORDER-FAILED',
            'external_order_id' => 'TT-ORDER-FAILED', 'order_status' => 'CANCELLED',
            'status' => 'cancelled', 'ordered_at' => now(), 'order_date' => now(),
            'shipping_awb_no' => 'JY-FAILED-001',
        ]);

        $driver = Mockery::mock(TikTokShopChannel::class);
        $driver->shouldReceive('getTrackingInfo')->once()->andReturn([
            'response' => ['tracking_info' => [[
                'action_code' => 41901,
                'description' => 'This package can no longer be delivered and will be returned to the seller.',
                'update_time_millis' => now()->getTimestampMs(),
            ]]],
        ]);
        $manager = Mockery::mock(ChannelManager::class);
        $manager->shouldReceive('driver')->once()->andReturn($driver);
        app()->instance(ChannelManager::class, $manager);

        $this->artisan('marketplace:sync-failed-deliveries', [
            '--store' => $store->id, '--order' => $order->channel_order_id, '--apply' => true,
        ])->assertExitCode(0);

        $this->assertTrue($order->fresh()->delivery_failed);
        $this->assertSame('LOGISTICS_DELIVERY_FAILED', $order->fresh()->tracking_status);
    }

    public function test_tiktok_cancelled_sweep_is_not_blocked_by_newer_shipped_orders(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id, 'code' => 'TT-SWEEP', 'name' => 'TikTok Sweep',
            'is_active' => true, 'status' => 'active', 'credentials' => ['access_token' => 'test-token'],
        ]);
        $cancelled = MarketplaceOrder::create([
            'store_id' => $store->id, 'channel_order_id' => 'TT-CANCELLED-OLD',
            'external_order_id' => 'TT-CANCELLED-OLD', 'order_status' => 'CANCELLED',
            'status' => 'cancelled', 'ordered_at' => now()->subDays(10),
            'order_date' => now()->subDays(10), 'shipping_awb_no' => 'AWB-OLD',
            'shipped_at' => now()->subDays(9),
        ]);
        for ($i = 0; $i < 31; $i++) {
            MarketplaceOrder::create([
                'store_id' => $store->id, 'channel_order_id' => 'TT-NEW-'.$i,
                'external_order_id' => 'TT-NEW-'.$i, 'order_status' => 'SHIPPED',
                'status' => 'shipped', 'ordered_at' => now()->subDay(),
                'order_date' => now()->subDay(), 'shipped_at' => now()->subDay(),
            ]);
        }

        $driver = Mockery::mock(TikTokShopChannel::class);
        $driver->shouldReceive('getTrackingInfo')->once()->withArgs(
            fn ($actualStore, $orderSn) => $actualStore->id === $store->id && $orderSn === 'TT-CANCELLED-OLD'
        )
            ->andReturn(['response' => ['tracking_info' => [[
                'action_code' => 41901, 'update_time_millis' => now()->getTimestampMs(),
            ]]]]);
        $manager = Mockery::mock(ChannelManager::class);
        $manager->shouldReceive('driver')->once()->andReturn($driver);
        app()->instance(ChannelManager::class, $manager);

        $this->artisan('marketplace:sync-failed-deliveries', [
            '--store' => $store->id, '--limit' => 1,
            '--tiktok-cancelled' => true, '--apply' => true,
        ])->assertExitCode(0);

        $this->assertTrue($cancelled->fresh()->delivery_failed);
    }
}
