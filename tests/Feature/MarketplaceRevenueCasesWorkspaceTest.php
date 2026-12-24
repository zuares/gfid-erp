<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\MarketplaceReturn;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketplaceRevenueCasesWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_cases_filter_and_reconcile_recorded_refunds_without_counting_requests_as_cash(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'CASES2', 'name' => 'Cases', 'status' => 'active', 'is_active' => true]);
        $date = '2026-12-20';
        $orders = [];
        foreach (['FAIL' => 'FAILED_DELIVERY', 'CANCEL' => 'CANCELLED', 'REFUND' => 'COMPLETED', 'PENDING' => 'COMPLETED', 'REVERSAL' => 'COMPLETED'] as $ref => $status) {
            $orders[$ref] = MarketplaceOrder::create([
                'store_id' => $store->id, 'channel_order_id' => $ref, 'external_order_id' => $ref,
                'order_status' => $status, 'status' => $status, 'total_amount' => 100000,
                'shipping_awb_no' => 'AWB-'.$ref, 'ordered_at' => $date.' 10:00:00',
                'order_date' => $date.' 10:00:00', 'raw_json' => [],
            ]);
        }
        foreach ([['FAIL', 'RTS', 0], ['REFUND', 'DAMAGED', 1]] as [$ref, $reason, $solution]) {
            MarketplaceReturn::create([
                'store_id' => $store->id, 'return_sn' => 'R-'.$ref, 'order_sn' => $ref,
                'status' => 'REQUESTED', 'reason_text_code' => $reason, 'return_solution' => $solution,
                'amount_before_discount' => 90000, 'create_time' => strtotime($date.' 12:00:00'),
            ]);
        }
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $orders['FAIL']->id, 'order_id' => $orders['FAIL']->id,
            'qty' => 2, 'hpp_snapshot' => 15000, 'data_status' => 'valid',
        ]);
        foreach ([
            ['REFUND', 'refunded', 70000, $date.' 15:00:00'],
            ['PENDING', 'return_requested', 40000, null],
            ['REVERSAL', 'settlement_reversal', 20000, $date.' 16:00:00'],
        ] as [$ref, $status, $amount, $settled]) {
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id, 'order_id' => $orders[$ref]->id, 'channel_order_id' => $ref,
                'return_refund_status' => $status, 'drc_adjustable_refund' => $amount, 'settlement_time' => $settled,
            ]);
        }
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'CASES-WORKSPACE']);
        $query = http_build_query(['store_id' => $store->id, 'platform' => 'shopee', 'date_from' => $date, 'date_to' => $date]);
        $url = '/api/marketplace/analytics-revenue-cases?'.$query;
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($user)->getJson($url)->assertOk()
            ->assertJsonPath('summary.failed_count', 1)->assertJsonPath('summary.return_count', 2)
            ->assertJsonPath('summary.refund_amount', 70000);
        $this->actingAs($user)->getJson($url.'&type=failed')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.order_sn', 'FAIL')
            ->assertJsonPath('data.0.cogs', 30000)->assertJsonPath('data.0.cogs_incomplete', false);
        $this->actingAs($user)->getJson($url.'&summary_only=1')->assertOk()
            ->assertJsonPath('summary.refund_amount', 70000)->assertJsonCount(0, 'data');
        $this->actingAs($user)->getJson($url.'&type=refund')->assertOk()
            ->assertJsonPath('summary.refund_amount', 70000);
        $this->actingAs($user)->getJson($url.'&type=invalid')->assertUnprocessable();
        $this->actingAs($user)->get('/marketplace/analytics?view=revenue')->assertOk()
            ->assertSee('Retur &amp; Kendala', false)->assertSee('data-revenue-case-filter="refund"', false);
    }
}
