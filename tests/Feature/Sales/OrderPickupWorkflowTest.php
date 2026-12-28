<?php

namespace Tests\Feature\Sales;

use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\OrderPickup;
use App\Models\Shipment;
use App\Models\ShipmentOrderScan;
use App\Models\ShipmentWave;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrderPickupWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_open_pickup_list(): void
    {
        $this->get(route('sales.order_pickups.index'))->assertRedirect();
    }

    public function test_authorized_user_can_create_a_pickup_session_with_valid_details(): void
    {
        $user = $this->owner();
        $this->actingAs($user)->post(route('sales.order_pickups.store'), [
            'handoff_mode' => 'employee_dropoff',
            'employee_id' => $user->id,
        ])->assertRedirect();

        $pickup = OrderPickup::firstOrFail();
        $this->assertSame(OrderPickup::DRAFT, $pickup->status);
        $this->assertSame($user->id, $pickup->employee_id);
        $this->assertNull($pickup->carrier_name);
        $this->assertStringStartsWith('PU-', $pickup->code);
    }

    public function test_pickup_scans_posted_order_and_rejects_duplicate_package(): void
    {
        $user = $this->owner();
        $scan = $this->shipmentScan('ORDER-101', 'posted');
        $pickup = $this->pickup($user);

        $this->actingAs($user)
            ->postJson(route('sales.order_pickups.scans.store', $pickup), [
                'package_code' => 'LABEL-101-A', 'order_no' => $scan->order_no,
            ])->assertCreated()->assertJsonPath('summary.total', 1)->assertJsonPath('carrier_name', 'JNE');

        $this->assertDatabaseHas('order_pickup_packages', [
            'order_pickup_id' => $pickup->id,
            'shipment_order_scan_id' => $scan->id,
            'package_code' => 'LABEL-101-A',
            'carrier_name' => 'JNE',
            'status' => 'ready',
        ]);

        $this->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => 'LABEL-101-A', 'order_no' => $scan->order_no,
        ])->assertUnprocessable()->assertJsonValidationErrors('package_code');

        $this->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => 'LABEL-101-B', 'order_no' => $scan->order_no,
        ])->assertCreated()->assertJsonPath('summary.total', 2);
    }

    public function test_unposted_order_is_not_accepted(): void
    {
        $user = $this->owner();
        $this->shipmentScan('ORDER-DRAFT', 'draft');
        $pickup = $this->pickup($user);

        $this->actingAs($user)->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => 'ORDER-DRAFT',
        ])->assertUnprocessable()->assertJsonValidationErrors('order_no');
        $this->assertDatabaseCount('order_pickup_packages', 0);
    }

    public function test_posted_daily_wave_can_be_scanned_while_shipment_is_open(): void
    {
        $user = $this->owner();
        $scan = $this->shipmentScan('ORDER-WAVE', 'draft');
        $wave = ShipmentWave::create([
            'shipment_id' => $scan->shipment_id,
            'sequence' => 1,
            'code' => 'WAVE-PU-1',
            'status' => ShipmentWave::STATUS_POSTED,
            'posted_at' => now(),
        ]);
        $scan->update(['shipment_wave_id' => $wave->id]);
        $pickup = $this->pickup($user);

        $this->actingAs($user)->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => $scan->order_no,
        ])->assertCreated();
    }

    public function test_resi_lookup_uses_linked_marketplace_order_and_blocks_cancelled_order(): void
    {
        $user = $this->owner();
        $scan = $this->shipmentScan('ORDER-AWB', 'posted');
        $order = $scan->marketplaceOrders()->firstOrFail();
        $order->update(['shipping_awb_no' => 'RESI-AWB-01']);
        $pickup = $this->pickup($user);

        $this->actingAs($user)->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => 'RESI-AWB-01',
        ])->assertCreated();
        $this->assertDatabaseHas('order_pickup_packages', [
            'package_code' => 'RESI-AWB-01', 'order_no' => 'ORDER-AWB',
        ]);

        $order->update(['status' => 'cancelled']);
        $this->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => 'RESI-AWB-02', 'order_no' => 'ORDER-AWB',
        ])->assertUnprocessable()->assertJsonValidationErrors('order_no');
    }

    public function test_carrier_is_found_by_order_lookup_when_shipment_link_is_missing(): void
    {
        $user = $this->owner();
        $scan = $this->shipmentScan('ORDER-LOOKUP', 'posted');
        $scan->marketplaceOrders()->detach();
        $pickup = $this->pickup($user);

        $this->actingAs($user)->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => 'ORDER-LOOKUP',
        ])->assertCreated()->assertJsonPath('carrier_name', 'JNE');
        $this->assertSame('JNE', $pickup->fresh()->carrier_name);

        MarketplaceOrder::where('external_order_id', 'ORDER-LOOKUP')->update(['status' => 'cancelled']);
        $this->post(route('sales.order_pickups.dispatch', $pickup))->assertSessionHasErrors('packages');
    }

    public function test_missing_or_different_carrier_cannot_enter_the_session(): void
    {
        $user = $this->owner();
        $first = $this->shipmentScan('ORDER-JNE', 'posted');
        $second = $this->shipmentScan('ORDER-SPX', 'posted');
        $second->marketplaceOrders()->firstOrFail()->update(['shipping_carrier' => 'SPX']);
        $pickup = $this->pickup($user);

        $this->actingAs($user)->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => $first->order_no,
        ])->assertCreated();
        $this->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => $second->order_no,
        ])->assertUnprocessable()->assertJsonValidationErrors('order_no');
        $this->assertSame('JNE', $pickup->fresh()->carrier_name);
        $this->assertSame(1, $pickup->packages()->count());

        $first->marketplaceOrders()->firstOrFail()->update(['shipping_carrier' => null]);
        $newPickup = $this->pickup($user);
        $this->postJson(route('sales.order_pickups.scans.store', $newPickup), [
            'package_code' => 'LABEL-WITHOUT-CARRIER', 'order_no' => $first->order_no,
        ])->assertUnprocessable()->assertJsonValidationErrors('order_no');
        $this->assertNull($newPickup->fresh()->carrier_name);

        $first->marketplaceOrders()->firstOrFail()->update(['shipping_courier_code' => 'JNE']);
        $this->postJson(route('sales.order_pickups.scans.store', $newPickup), [
            'package_code' => 'LABEL-CARRIER-CODE', 'order_no' => $first->order_no,
        ])->assertCreated()->assertJsonPath('carrier_name', 'JNE');
    }

    public function test_removing_last_package_clears_auto_carrier(): void
    {
        $user = $this->owner();
        $scan = $this->shipmentScan('ORDER-REMOVE', 'posted');
        $pickup = $this->pickup($user);
        $this->actingAs($user)->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => $scan->order_no,
        ])->assertCreated();

        $this->delete(route('sales.order_pickups.scans.destroy', [$pickup, $pickup->packages()->firstOrFail()]))
            ->assertRedirect();
        $this->assertNull($pickup->fresh()->carrier_name);
    }

    public function test_changed_order_status_is_checked_again_before_dispatch_and_handover(): void
    {
        $user = $this->owner();
        $scan = $this->shipmentScan('ORDER-CHANGED', 'posted');
        $order = $scan->marketplaceOrders()->firstOrFail();
        $pickup = $this->pickup($user);
        $this->actingAs($user)->postJson(route('sales.order_pickups.scans.store', $pickup), [
            'package_code' => 'ORDER-CHANGED',
        ])->assertCreated();

        $order->update(['status' => 'cancelled']);
        $this->post(route('sales.order_pickups.dispatch', $pickup))->assertSessionHasErrors('packages');
        $this->assertSame(OrderPickup::DRAFT, $pickup->fresh()->status);

        $order->update(['status' => 'new']);
        $this->post(route('sales.order_pickups.dispatch', $pickup))->assertRedirect();
        $order->update(['status' => 'cancelled']);
        $this->post(route('sales.order_pickups.handover', $pickup), [
            'receiver_name' => 'Petugas Kurir', 'received_count' => 1,
        ])->assertSessionHasErrors('packages');

        $package = $pickup->packages()->firstOrFail();
        $this->post(route('sales.order_pickups.scans.exception', [$pickup, $package]), [
            'exception_reason' => 'Order dibatalkan',
        ])->assertRedirect();
        $this->post(route('sales.order_pickups.handover', $pickup), [
            'receiver_name' => 'Petugas Kurir', 'received_count' => 0,
        ])->assertRedirect();
        $this->assertSame(OrderPickup::HANDED_OVER, $pickup->fresh()->status);
    }

    public function test_handover_requires_matching_count_and_records_exception(): void
    {
        $user = $this->owner();
        $this->shipmentScan('ORDER-201', 'posted');
        $this->shipmentScan('ORDER-202', 'posted');
        $pickup = $this->pickup($user);
        $this->actingAs($user);
        foreach (['ORDER-201', 'ORDER-202'] as $code) {
            $this->postJson(route('sales.order_pickups.scans.store', $pickup), ['package_code' => $code])->assertCreated();
        }

        $this->post(route('sales.order_pickups.dispatch', $pickup))->assertRedirect();
        $this->postJson(route('sales.order_pickups.scans.store', $pickup), ['package_code' => 'ORDER-203'])
            ->assertUnprocessable();

        $handover = ['receiver_name' => 'Petugas Kurir', 'received_count' => 1];
        $this->post(route('sales.order_pickups.handover', $pickup), $handover)
            ->assertSessionHasErrors('received_count');

        $package = $pickup->packages()->where('order_no', 'ORDER-202')->firstOrFail();
        $this->post(route('sales.order_pickups.scans.exception', [$pickup, $package]), [
            'exception_reason' => 'Ditolak kurir',
        ])->assertRedirect();

        $this->post(route('sales.order_pickups.handover', $pickup), $handover)->assertRedirect();
        $this->assertSame(OrderPickup::HANDED_OVER, $pickup->fresh()->status);
        $this->assertSame(1, $pickup->fresh()->received_count);
        $this->assertDatabaseHas('order_pickup_packages', ['id' => $package->id, 'status' => 'exception']);
        $this->assertDatabaseHas('order_pickup_packages', ['order_no' => 'ORDER-201', 'status' => 'handed_over']);
    }

    public function test_pickup_pages_render(): void
    {
        $user = $this->owner();
        $pickup = $this->pickup($user);
        $this->actingAs($user)->get(route('sales.order_pickups.index'))->assertOk()
            ->assertSee('Menunggu scan pertama');
        $this->get(route('sales.order_pickups.create'))->assertOk()
            ->assertSee('Cara serah terima')->assertDontSee('name="carrier_name"', false);
        $this->get(route('sales.order_pickups.show', $pickup))->assertOk()
            ->assertSee('Scan paket')->assertSee('Jasa kirim menunggu scan pertama');
    }

    public function test_proof_is_private_and_available_to_authorized_sales_user(): void
    {
        Storage::fake('local');
        $user = $this->owner();
        $this->shipmentScan('ORDER-PROOF', 'posted');
        $pickup = $this->pickup($user);
        $this->actingAs($user)
            ->postJson(route('sales.order_pickups.scans.store', $pickup), ['package_code' => 'ORDER-PROOF'])
            ->assertCreated();
        $this->post(route('sales.order_pickups.dispatch', $pickup))->assertRedirect();
        $this->post(route('sales.order_pickups.handover', $pickup), [
            'receiver_name' => 'Petugas Kurir',
            'received_count' => 1,
            'proof' => UploadedFile::fake()->createWithContent(
                'bukti.png',
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/tJ8AAAAASUVORK5CYII=')
            ),
        ])->assertRedirect();

        $path = $pickup->fresh()->proof_path;
        $this->assertNotNull($path);
        Storage::disk('local')->assertExists($path);
        $this->get(route('sales.order_pickups.proof', $pickup))->assertOk();
        auth()->logout();
        $this->get(route('sales.order_pickups.proof', $pickup))->assertRedirect();
    }

    private function owner(): User
    {
        return User::factory()->create(['role' => 'owner', 'employee_code' => 'PU-OWNER']);
    }

    private function pickup(User $user): OrderPickup
    {
        return OrderPickup::create([
            'code' => 'PU-TEST-'.random_int(1000, 9999),
            'handoff_mode' => 'employee_dropoff',
            'employee_id' => $user->id,
            'created_by' => $user->id,
            'status' => OrderPickup::DRAFT,
        ]);
    }

    private function shipmentScan(string $orderNo, string $status): ShipmentOrderScan
    {
        $channel = Channel::firstOrCreate(['code' => 'SHOPEE'], ['name' => 'Shopee']);
        $store = Store::firstOrCreate(['code' => 'PU-STORE'], [
            'channel_id' => $channel->id, 'name' => 'Pickup Store',
        ]);
        $shipment = Shipment::create([
            'code' => 'SHP-PU-'.str_replace('ORDER-', '', $orderNo),
            'store_id' => $store->id,
            'date' => now()->toDateString(),
            'status' => $status,
            'posted_at' => $status === 'posted' ? now() : null,
        ]);

        $scan = ShipmentOrderScan::create([
            'shipment_id' => $shipment->id,
            'order_no' => $orderNo,
            'status' => 'pending',
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => $orderNo,
            'order_date' => now(),
            'shipping_carrier' => 'JNE',
            'status' => 'new',
        ]);
        $scan->marketplaceOrders()->attach($order->id);

        return $scan;
    }
}
