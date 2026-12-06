<?php

namespace Tests\Feature;

use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\MarketplaceFinanceController;
use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderIncomeEstimate;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MarketplaceIncomeKpiShippingTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('summaryModes')]
    public function test_shipping_is_included_once_across_all_filtered_orders(
        bool $includeRawShipping,
        array $options,
    ): void {
        $store = $this->createStore('TT-KPI');
        $this->createSettlement($store, -2220, $includeRawShipping);
        $this->createSettlement($store, -990, $includeRawShipping);
        $this->createSettlement($this->createStore('TT-OTHER'), -10000);
        $outsidePeriod = $this->createSettlement($store, -20000);
        $outsidePeriod->update(['settlement_time' => now()->subMonths(2)]);

        $payload = $this->settlements($store, array_merge([
            'settlement_status' => 'cair',
            'settlement_date_from' => now()->startOfMonth()->toDateString(),
            'settlement_date_to' => now()->endOfMonth()->toDateString(),
            'per_page' => 1,
        ], $options));
        $meta = $payload['meta'];

        $this->assertSame(2, $meta['kpi_count']);
        $this->assertSame(13210.0, (float) $meta['kpi_fees']);
        $this->assertSame(13210.0, (float) $meta['kpi_seller_burden']);
        $this->assertSame(3210.0, (float) ($meta['kpi_seller_shipping'] ?? -1));
        $this->assertSame(6.6, (float) $meta['kpi_fee_pct']);
        $this->assertSame(186790.0, (float) $meta['kpi_net']);
        $this->assertSame(60000.0, (float) $meta['kpi_cogs']);
        $this->assertSame(126790.0, (float) $meta['kpi_gross_profit']);
        if ($options['summary_only'] ?? false) {
            $this->assertNull($payload['paginator']);
        } else {
            $this->assertCount(1, $payload['paginator']['data']);
        }
    }

    public static function summaryModes(): array
    {
        return [
            'raw snapshot and column' => [true, []],
            'column fallback' => [false, []],
            'summary-only raw' => [true, ['summary_only' => 1]],
            'summary-only column' => [false, ['summary_only' => 1]],
            'income sorting' => [false, ['sort_by' => 'final_income']],
            'all tab' => [false, ['tab' => 'semua', 'settlement_status' => '']],
        ];
    }

    public function test_shipping_does_not_reduce_pending_estimate_twice(): void
    {
        $store = $this->createStore('TT-PENDING');
        $settlement = $this->createSettlement($store, -2220);
        $settlement->update(['settlement_time' => null]);
        MarketplaceOrderIncomeEstimate::create([
            'store_id' => $store->id,
            'marketplace_order_id' => $settlement->order_id,
            'channel_order_id' => $settlement->channel_order_id,
            'estimated_escrow_amount' => 92780,
            'synced_at' => now(),
        ]);

        $meta = $this->settlements($store, ['tab' => 'belum_cair', 'summary_only' => 1])['meta'];

        $this->assertSame(7220.0, (float) $meta['kpi_fees']);
        $this->assertSame(2220.0, (float) ($meta['kpi_seller_shipping'] ?? -1));
        $this->assertSame(92780.0, (float) $meta['kpi_net']);
        $this->assertSame(62780.0, (float) $meta['kpi_gross_profit']);
    }

    public function test_zero_credit_and_cancelled_orders_do_not_inflate_shipping_kpi(): void
    {
        $store = $this->createStore('TT-ZERO');
        $this->createSettlement($store, 0);
        $this->createSettlement($store, 2220);
        $cancelled = $this->createSettlement($store, -990);
        $cancelled->order->update(['order_status' => 'CANCELLED']);

        $meta = $this->settlements($store, ['summary_only' => 1])['meta'];

        $this->assertSame(0.0, (float) ($meta['kpi_seller_shipping'] ?? -1));
        $this->assertSame(10000.0, (float) $meta['kpi_fees']);
        $this->assertSame(192220.0, (float) $meta['kpi_net']);
    }

    #[DataProvider('finalAmounts')]
    public function test_final_zero_or_negative_income_is_not_replaced_by_an_estimate(float $net): void
    {
        $store = $this->createStore('TT-FINAL');
        $settlement = $this->createSettlement($store, -2220);
        $settlement->update(['final_income' => $net]);

        $payload = $this->settlements($store, ['tab' => 'cair']);
        $row = $payload['paginator']['data'][0];

        $this->assertSame($net, (float) $row['final_income']);
        $this->assertFalse($row['is_estimated_income']);
        $this->assertSame($net, (float) $payload['meta']['kpi_net']);
        $this->assertSame($net - 30000, (float) $row['gross_profit']);
        $this->assertSame((float) $row['gross_profit'], (float) $payload['meta']['kpi_gross_profit']);

        $products = app(MarketplaceFinanceController::class)->incomeProducts(Request::create(
            '/marketplace/penghasilan/produk', 'GET', ['store_id' => $store->id],
        ))->getData(true);
        $this->assertSame($net, (float) $products['meta']['total_income_cair']);
        $this->assertSame($net - 30000, (float) $products['meta']['total_profit_cair']);
    }

    public static function finalAmounts(): array
    {
        return ['zero' => [0.0], 'negative' => [-2220.0]];
    }

    public function test_canceled_alias_is_consistent_in_rows_kpis_and_tabs(): void
    {
        $store = $this->createStore('TT-CANCELED');
        $settlement = $this->createSettlement($store, -2220);
        $settlement->order->update(['order_status' => 'CANCELED']);

        $payload = $this->settlements($store, ['tab' => 'semua']);
        $this->assertSame(0.0, (float) $payload['paginator']['data'][0]['final_income']);
        foreach (['kpi_net', 'kpi_cogs', 'kpi_fees', 'kpi_seller_shipping', 'kpi_gross_profit'] as $key) {
            $this->assertSame(0.0, (float) $payload['meta'][$key], $key);
        }
        $this->assertSame(1, $payload['meta']['kpi_count_batal']);
        $this->assertSame(0, $this->settlements($store, ['tab' => 'cair'])['meta']['kpi_count']);
        $this->assertSame(1, $this->settlements($store, ['tab' => 'batal_return'])['meta']['kpi_count']);
    }

    private function createStore(string $code): Store
    {
        $channel = Channel::firstOrCreate(['code' => 'tiktok'], ['name' => 'TikTok Shop']);

        return Store::create([
            'channel_id' => $channel->id,
            'code' => $code,
            'name' => $code,
            'status' => 'active',
            'is_active' => true,
        ]);
    }

    private function createSettlement(Store $store, float $shipping, bool $includeRawShipping = true): MarketplaceOrderSettlement
    {
        $orderId = $store->code.'-'.MarketplaceOrder::count();
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'channel_order_id' => $orderId,
            'external_order_id' => $orderId,
            'order_status' => 'COMPLETED',
            'ordered_at' => now(),
            'order_date' => now(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id,
            'order_id' => $order->id,
            'item_name' => 'Produk KPI',
            'qty' => 1,
            'hpp_snapshot' => 30000,
        ]);

        return MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $orderId,
            'buyer_payment_amount' => 100000,
            'commission_fee' => 5000,
            'shipping_cost_amount' => $shipping,
            'actual_shipping_fee' => 50000,
            'shipping_fee_subsidy' => 50000,
            'final_income' => 95000 + $shipping,
            'settlement_time' => now(),
            'raw_json' => array_merge(
                ['source' => 'tiktok_finance_202501_statement_transactions'],
                $includeRawShipping ? ['shipping_cost_amount' => $shipping] : [],
            ),
        ]);
    }

    private function settlements(Store $store, array $options): array
    {
        return app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            array_merge(['store_id' => $store->id, 'page' => 1], $options),
        ))->getData(true);
    }
}
