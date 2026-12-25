<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\MarketplaceBooking;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\MarketplaceTikTokFinancialTransaction;
use App\Models\Store;
use App\Models\User;
use App\Http\Controllers\MarketplaceController;
use App\Services\Marketplace\MarketplaceAnalyticsDailyDetailService;
use Illuminate\Http\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketplaceAnalyticsEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_detail_preserves_displayed_sales_snapshot_after_ads_sync(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'SNAPSHOT']);
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'SNAP-A', 'name' => 'A', 'status' => 'active', 'is_active' => true]);
        $other = Store::create(['channel_id' => $channel->id, 'code' => 'SNAP-B', 'name' => 'B', 'status' => 'active', 'is_active' => true]);
        DB::table('marketplace_ads_dailies')->insert(['store_id' => $store->id, 'date' => '2026-12-24', 'spend' => 100000]);
        $query = ['store_id' => $store->id, 'platform' => 'shopee', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31'];
        $summary = $this->actingAs($user)->getJson('/api/marketplace/analytics-summary?'.http_build_query($query))->assertOk()->json();
        $token = $summary['sales_snapshot'];
        $this->assertEquals(111000, collect($summary['daily'])->firstWhere('date', '2026-12-24')['ad_cost']);
        DB::table('marketplace_ads_dailies')->where('store_id', $store->id)->update(['spend' => 200000]);
        $this->actingAs($user)->get('/marketplace/analytics/daily/2026-12-24?'.http_build_query([
            'store_id' => $store->id, 'platform' => 'shopee', 'sales_snapshot' => $token,
        ]))->assertOk()->assertViewHas('data', fn ($data) => $data['snapshot']['ad_cost'] == 111000 && ! $data['snapshot_expired']);
        $this->actingAs($user)->get('/marketplace/analytics/daily/2026-12-24?'.http_build_query([
            'store_id' => $other->id, 'platform' => 'shopee', 'sales_snapshot' => $token,
        ]))->assertOk()->assertViewHas('data', fn ($data) => $data['snapshot_expired'] && $data['snapshot']['ad_cost'] != 111000);
    }

    public function test_daily_sales_detail_renders_scoped_orders_and_navigation(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'DAILY-DETAIL']);
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'DAY-A', 'name' => 'Toko A', 'status' => 'active', 'is_active' => true]);
        $other = Store::create(['channel_id' => $channel->id, 'code' => 'DAY-B', 'name' => 'Toko B', 'status' => 'active', 'is_active' => true]);
        $tiktokChannel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok']);
        $tiktokStore = Store::create(['channel_id' => $tiktokChannel->id, 'code' => 'DAY-T', 'name' => 'Toko TikTok', 'status' => 'active', 'is_active' => true]);
        foreach ([$store, $other] as $shop) {
            $order = MarketplaceOrder::create([
                'store_id' => $shop->id, 'channel_order_id' => 'DAY-'.$shop->code,
                'external_order_id' => 'DAY-'.$shop->code, 'order_status' => 'COMPLETED',
                'status' => 'completed', 'total_amount' => 100000, 'subtotal_items' => 100000,
                'ordered_at' => '2026-09-17 10:00:00', 'order_date' => '2026-09-17', 'raw_json' => [],
            ]);
            MarketplaceOrderItem::create([
                'marketplace_order_id' => $order->id, 'order_id' => $order->id,
                'item_name' => 'Produk '.$shop->code, 'model_sku' => 'SKU-'.$shop->code,
                'qty' => 2, 'hpp_snapshot' => 20000, 'data_status' => 'valid',
            ]);
        }
        $query = http_build_query(['store_id' => $store->id, 'platform' => 'shopee',
            'return_from' => '2026-09-01', 'return_to' => '2026-09-30']);
        $this->actingAs($user)->get('/marketplace/analytics/daily/2026-09-17?'.$query)
            ->assertOk()->assertViewIs('marketplace.analytics_daily_detail')
            ->assertSee('Detail Penjualan Harian')->assertSee('SKU-DAY-A')->assertDontSee('Produk DAY-A')
            ->assertSee('dailySelectedDate')->assertSee('an-sales-kpi-grid')
            ->assertSee('dailyPlatform')->assertSee('dailyStore')->assertSee('Toko TikTok')
            ->assertDontSee('SKU-DAY-B')->assertSee('Kembali ke penjualan')
            ->assertSee('2026-09-16')->assertSee('2026-09-18');
        $this->actingAs($user)->get('/marketplace/analytics/daily/2026-09-17?'.$query.'&selected_date=2026-09-18&page=2')
            ->assertRedirect(route('marketplace.analytics.daily', [
                'date' => '2026-09-18', 'store_id' => $store->id, 'platform' => 'shopee',
                'return_from' => '2026-09-01', 'return_to' => '2026-09-30',
            ]));
        $this->actingAs($user)->getJson('/marketplace/analytics/daily/2026-09-17?selected_date=2026-02-31')
            ->assertUnprocessable();
        $this->actingAs($user)->getJson('/marketplace/analytics/daily/2026-02-31')->assertUnprocessable();
        $this->actingAs($user)->getJson('/marketplace/analytics/daily/2026-09-17?store_id='.$store->id.'&platform=tiktok')
            ->assertUnprocessable();
        $this->actingAs($user)->get('/marketplace/analytics/daily/2026-09-17?'.http_build_query([
            'filter_form' => 1, 'platform' => 'tiktok', 'store_id' => $store->id, 'page' => 2,
        ]))->assertRedirect(route('marketplace.analytics.daily', ['date' => '2026-09-17', 'platform' => 'tiktok']));
        $this->actingAs($user)->get('/marketplace/analytics/daily/2026-09-17?'.http_build_query([
            'filter_form' => 1, 'platform' => 'tiktok', 'store_id' => $tiktokStore->id,
        ]))->assertRedirect(route('marketplace.analytics.daily', [
            'date' => '2026-09-17', 'store_id' => $tiktokStore->id, 'platform' => 'tiktok',
        ]));
    }

    public function test_daily_order_income_matches_penghasilan_for_final_and_pending_orders(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'INCOME', 'name' => 'Income', 'status' => 'active', 'is_active' => true]);
        foreach (['FINAL', 'PENDING'] as $number) {
            $order = MarketplaceOrder::create([
                'store_id' => $store->id, 'channel_order_id' => $number, 'external_order_id' => $number,
                'order_status' => 'COMPLETED', 'status' => 'completed', 'subtotal_items' => 100000,
                'total_paid_customer' => 100000, 'total_amount' => 100000,
                'ordered_at' => '2026-09-17 10:00:00', 'order_date' => '2026-09-17', 'raw_json' => [],
            ]);
            MarketplaceOrderItem::create([
                'marketplace_order_id' => $order->id, 'order_id' => $order->id, 'item_name' => 'Long product title',
                'marketplace_sku' => 'MP-'.$number, 'qty' => 2, 'hpp_snapshot' => 20000, 'data_status' => 'valid',
            ]);
            if ($number === 'FINAL') {
                MarketplaceOrderSettlement::create([
                    'store_id' => $store->id, 'order_id' => $order->id, 'channel_order_id' => $number,
                    'buyer_payment_amount' => 100000, 'final_income' => 80000, 'commission_fee' => 20000,
                    'settlement_time' => '2026-09-20 10:00:00', 'raw_json' => [],
                ]);
            }
        }
        $controller = app(MarketplaceController::class);
        $final = $controller->settlements(Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id, 'include_meta' => 0,
        ]))->getData(true)['paginator']['data'][0];
        $pending = $controller->settlements(Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id, 'tab' => 'belum_cair', 'include_meta' => 0,
        ]))->getData(true)['paginator']['data'][0];
        $daily = app(MarketplaceAnalyticsDailyDetailService::class)->day([
            'date_from' => '2026-09-17', 'date_to' => '2026-09-17', 'store_id' => $store->id,
        ], 1);
        $rows = collect($daily['orders']['data'])->keyBy('channel_order_id');
        foreach (['FINAL' => $final, 'PENDING' => $pending] as $number => $expected) {
            $this->assertSame('MP-'.$number, $rows[$number]['items'][0]['sku']);
            foreach (['gross_amount', 'gross_after_voucher_toko', 'buyer_paid_amount', 'final_income', 'cogs', 'gross_profit', 'affiliate_display', 'marketplace_fee_after_affiliate', 'seller_burden_total', 'income_estimation_source'] as $key) {
                $this->assertEquals($expected[$key], $rows[$number]['income'][$key], $number.' '.$key);
            }
        }
    }

    public function test_hpp_audit_lists_partial_missing_items_and_scopes_orders(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'HPP-AUDIT']);
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'HPP-A', 'name' => 'A', 'status' => 'active', 'is_active' => true]);
        $other = Store::create(['channel_id' => $channel->id, 'code' => 'HPP-B', 'name' => 'B', 'status' => 'active', 'is_active' => true]);
        $makeOrder = fn ($shop, $number, $status = 'COMPLETED') => MarketplaceOrder::create([
            'store_id' => $shop->id, 'channel_order_id' => $number, 'external_order_id' => $number,
            'order_status' => $status, 'status' => strtolower($status), 'total_amount' => 100000,
            'subtotal_items' => 100000, 'ordered_at' => '2026-09-17 10:00:00',
            'order_date' => '2026-09-17', 'raw_json' => [],
        ]);
        $order = $makeOrder($store, 'PARTIAL');
        foreach ([['GOOD', 40000, 'valid'], ['BAD', 0, 'incomplete']] as [$sku, $hpp, $status]) {
            MarketplaceOrderItem::create([
                'marketplace_order_id' => $order->id, 'order_id' => $order->id, 'item_name' => $sku,
                'model_sku' => $sku, 'qty' => 2, 'hpp_snapshot' => $hpp, 'data_status' => $status,
            ]);
        }
        $makeOrder($store, 'NO-ITEMS', 'SHIPPED');
        $makeOrder($store, 'CANCELLED', 'CANCELLED');
        $makeOrder($other, 'OTHER');
        $response = $this->actingAs($user)->getJson('/api/marketplace/analytics-hpp-audit?'.http_build_query([
            'store_id' => $store->id, 'platform' => 'shopee', 'date_from' => '2026-09-17', 'date_to' => '2026-09-17',
        ]));
        $response->assertOk()->assertJsonPath('total', 2)->assertJsonPath('eligible_orders', 2)->assertJsonPath('coverage_pct', 0);
        $partial = collect($response->json('data'))->firstWhere('order_number', 'PARTIAL');
        $this->assertCount(1, $partial['items']);
        $this->assertSame('BAD', $partial['items'][0]['sku']);
        $this->assertSame(2, $partial['items'][0]['qty']);
        $this->assertSame([], collect($response->json('data'))->firstWhere('order_number', 'NO-ITEMS')['items']);
        $this->actingAs($user)->getJson('/api/marketplace/analytics-hpp-audit?date_from=2026-09-18&date_to=2026-09-17')
            ->assertUnprocessable();
    }

    public function test_analytics_page_and_kpi_endpoint_are_available_from_the_split_controller(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-ENDPOINT']);

        $page = $this->actingAs($user)->get('/marketplace/analytics?date_from=2099-01-01&date_to=2099-01-31');

        $page->assertOk()->assertViewIs('marketplace.analytics')
            ->assertSee('Filter toko')
            ->assertDontSee('Executive command center untuk omzet, pencairan, biaya, dan profit.')
            ->assertSee('Pesanan')
            ->assertSee('Masih dikirim')
            ->assertSee('Dana belum cair')
            ->assertSee('Sudah cair')
            ->assertSee('Disimpan di Gudang Shopee')
            ->assertSee('Menunggu konfirmasi')
            ->assertSee('Dibatalkan')
            ->assertSee('Return / Refund')
            ->assertSee('Fee Marketplace')
            ->assertSee('data-an-tab="fees"', false)
            ->assertSee('feeOrdersBody', false)
            ->assertSee('<th>COGS</th>', false)
            ->assertSee('Adm fee')
            ->assertSee('<th>Biaya iklan</th>', false);

        $response = $this->actingAs($user)->getJson('/api/marketplace/analytics-kpis?date_from=2099-01-01&date_to=2099-01-31');

        $response->assertOk()->assertJsonStructure(['current']);

        foreach ([
            '/api/marketplace/analytics-summary',
            '/api/marketplace/analytics-stores',
            '/api/marketplace/analytics-products',
            '/api/marketplace/analytics-cohort-options',
            '/api/marketplace/analytics-cash-orders',
            '/api/marketplace/analytics-return-orders',
        ] as $endpoint) {
            $this->actingAs($user)
                ->getJson($endpoint . '?date_from=2099-01-01&date_to=2099-01-31')
                ->assertOk();
        }
    }

    public function test_store_filter_returns_active_stores_and_scopes_them_by_platform(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-STORES']);
        $shopee = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        Store::create([
            'channel_id' => $shopee->id,
            'code' => 'ACTIVE-SHOPEE',
            'name' => 'Active Shopee',
            'status' => 'active',
            'is_active' => true,
        ]);
        Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'ACTIVE-TIKTOK',
            'name' => 'Active TikTok',
            'status' => 'active',
            'is_active' => true,
        ]);
        Store::create([
            'channel_id' => $shopee->id,
            'code' => 'INACTIVE-SHOPEE',
            'name' => 'Inactive Shopee',
            'status' => 'inactive',
            'is_active' => false,
        ]);

        $this->actingAs($user)
            ->getJson('/api/marketplace/stores?active_only=1')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Active Shopee'])
            ->assertJsonFragment(['name' => 'Active TikTok'])
            ->assertJsonMissing(['name' => 'Inactive Shopee']);

        $this->actingAs($user)
            ->getJson('/api/marketplace/stores?active_only=1&platform=shopee')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Active Shopee'])
            ->assertJsonMissing(['name' => 'Active TikTok'])
            ->assertJsonMissing(['name' => 'Inactive Shopee']);

        $this->actingAs($user)
            ->getJson('/api/marketplace/stores?active_only=1&platform=tiktok')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Active TikTok'])
            ->assertJsonMissing(['name' => 'Active Shopee'])
            ->assertJsonMissing(['name' => 'Inactive Shopee']);
    }

    public function test_cohort_endpoint_keeps_customer_retention_across_months(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-COHORT']);
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'COHORT-TEST',
            'name' => 'Cohort Test Store',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->order($store, 'buyer-a', '2026-06-10', 'COHORT-JUN-A');
        $this->order($store, 'buyer-b', '2026-06-15', 'COHORT-JUN-B');
        $this->order($store, 'buyer-a', '2026-07-10', 'COHORT-JUL-A');

        $response = $this->actingAs($user)->getJson('/api/marketplace/analytics-cohort?' . http_build_query([
            'mode' => 'customer',
            'metric' => 'retention_pct',
            'store_id' => $store->id,
            'date_from' => '2026-06-01',
            'date_to' => '2026-07-31',
        ]));

        $response->assertOk();

        $juneCohort = collect($response->json('rows'))
            ->firstWhere('cohort_month', '2026-06');

        $this->assertNotNull($juneCohort);
        $this->assertSame(2, $juneCohort['cohort_size']);
        $this->assertSame(100.0, (float) $juneCohort['periods'][0]['retention_pct']);
        $this->assertSame(50.0, (float) $juneCohort['periods'][1]['retention_pct']);
        $this->assertSame(1, $juneCohort['periods'][1]['active_customers']);
    }

    public function test_product_cohort_can_group_products_by_master_item_category(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-PRODUCT-GROUP']);
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'PRODUCT-GROUP-TEST',
            'name' => 'Product Group Test Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $category = ItemCategory::create(['code' => 'JACKET', 'name' => 'Jaket', 'active' => true]);
        $firstItem = Item::create(['code' => 'JACKET-1', 'name' => 'Jaket Navy', 'unit' => 'pcs', 'type' => 'finished', 'item_category_id' => $category->id, 'active' => true]);
        $secondItem = Item::create(['code' => 'JACKET-2', 'name' => 'Jaket Black', 'unit' => 'pcs', 'type' => 'finished', 'item_category_id' => $category->id, 'active' => true]);

        $firstOrder = $this->order($store, 'buyer-a', '2026-06-10', 'PRODUCT-GROUP-A');
        $secondOrder = $this->order($store, 'buyer-b', '2026-06-15', 'PRODUCT-GROUP-B');
        MarketplaceOrderItem::create(['order_id' => $firstOrder->id, 'internal_item_id' => $firstItem->id, 'item_name_snapshot' => $firstItem->name, 'item_code_snapshot' => $firstItem->code, 'qty' => 1, 'line_net_amount' => 100000]);
        MarketplaceOrderItem::create(['order_id' => $secondOrder->id, 'internal_item_id' => $secondItem->id, 'item_name_snapshot' => $secondItem->name, 'item_code_snapshot' => $secondItem->code, 'qty' => 1, 'line_net_amount' => 100000]);

        $response = $this->actingAs($user)->getJson('/api/marketplace/analytics-cohort?' . http_build_query([
            'mode' => 'product',
            'group_by' => 'category',
            'metric' => 'revenue',
            'store_id' => $store->id,
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
        ]));

        $response->assertOk()->assertJsonPath('group_by', 'category');
        $rows = collect($response->json('rows'));
        $this->assertCount(1, $rows);
        $this->assertSame('Jaket', $rows->first()['category']);
        $this->assertSame(2, $rows->first()['product_count']);
        $this->assertSame(200000.0, (float) $rows->first()['periods'][0]['revenue']);
    }

    public function test_cash_orders_exposes_payment_method_and_waiting_confirmation_tab(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-CASH']);
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'CASH-TEST',
            'name' => 'Cash Test Store',
            'status' => 'active',
            'is_active' => true,
        ]);

        MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'CASH-CONFIRM-1',
            'channel_order_id' => 'CASH-CONFIRM-1',
            'order_status' => 'TO_CONFIRM_RECEIVE',
            'status' => 'to_confirm_receive',
            'payment_method' => 'COD',
            'total_amount' => 150000,
            'total_paid_customer' => 150000,
            'subtotal_items' => 150000,
            'order_date' => '2026-09-20 10:00:00',
            'ordered_at' => '2026-09-20 10:00:00',
            'raw_json' => [],
        ]);

        $response = $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?' . http_build_query([
            'store_id' => $store->id,
            'date_from' => '2026-09-01',
            'date_to' => '2026-09-30',
            'settlement' => 'confirm',
        ]));

        $response->assertOk()
            ->assertJsonPath('data.0.payment_method', 'COD')
            ->assertJsonPath('data.0.status_group', 'confirm')
            ->assertJsonPath('data.0.status_group_label', 'Menunggu konfirmasi');
    }

    public function test_cash_orders_exposes_internal_item_category_in_fee_drilldown(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-CATEGORY']);
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'CATEGORY-TEST',
            'name' => 'Category Test Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'CATEGORY-ORDER-1',
            'channel_order_id' => 'CATEGORY-ORDER-1',
            'order_status' => 'COMPLETED',
            'status' => 'completed',
            'total_amount' => 150000,
            'total_paid_customer' => 150000,
            'subtotal_items' => 150000,
            'order_date' => '2026-09-20 10:00:00',
            'ordered_at' => '2026-09-20 10:00:00',
            'raw_json' => [],
        ]);
        $category = ItemCategory::create(['code' => 'OUTERWEAR', 'name' => 'Outerwear', 'active' => true]);
        $item = Item::create([
            'code' => 'JACKET-CATEGORY-1',
            'name' => 'Jaket Category Test',
            'unit' => 'pcs',
            'type' => 'finished',
            'item_category_id' => $category->id,
            'active' => true,
        ]);
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id,
            'order_id' => $order->id,
            'internal_item_id' => $item->id,
            'item_name_snapshot' => $item->name,
            'qty' => 2,
            'line_net_amount' => 150000,
            'hpp_snapshot' => 40000,
            'data_status' => 'valid',
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'settlement_time' => '2026-09-21 10:00:00',
            'data_status' => 'complete',
            'final_income' => 150000,
            'raw_json' => ['source' => 'tiktok_finance_202501_order_statement_transactions'],
        ]);
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'TT-FEE-KPI-ADS-1',
            'source' => 'statement_transactions',
            'transaction_type' => 'GMV_PAYMENT_FOR_TIKTOK_ADS',
            'amount' => 111000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-09-21 12:00:00',
            'source_payload' => [],
        ]);

        $this->actingAs($user)
            ->getJson('/api/marketplace/analytics-cash-orders?' . http_build_query([
                'store_id' => $store->id,
                'date_from' => '2026-09-01',
                'date_to' => '2026-09-30',
                'settlement' => 'settled',
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.internal_category', 'OUTERWEAR')
            ->assertJsonPath('data.0.internal_categories.0', 'OUTERWEAR')
            ->assertJsonPath('data.0.internal_item_qty', 2)
            ->assertJsonPath('data.0.cogs', 80000)
            ->assertJsonPath('data.0.gross_profit', 70000)
            ->assertJsonPath('data.0.margin_before_ads', 46.67)
            ->assertJsonPath('data.0.target_net_margin', 15)
            ->assertJsonPath('data.0.bep_ad_budget', 70000)
            ->assertJsonPath('data.0.bep_acos', 46.67)
            ->assertJsonPath('data.0.bep_roas', 2.14)
            ->assertJsonPath('data.0.target_ad_budget', 47500)
            ->assertJsonPath('data.0.target_roas', 3.16)
            ->assertJsonPath('fee_kpis.net_sales', 150000)
            ->assertJsonPath('fee_kpis.payout', 150000)
            ->assertJsonPath('fee_kpis.hpp', 80000)
            ->assertJsonPath('fee_kpis.ad_cost', 111000)
            ->assertJsonPath('fee_kpis.actual_roas', 1.35)
            ->assertJsonPath('fee_kpis.actual_acos', 74)
            ->assertJsonPath('fee_kpis.target_roas', 3.16)
            ->assertJsonPath('fee_kpis.break_even_roas', 2.14)
            ->assertJsonPath('fee_kpis.net_profit_after_ads', -41000)
            ->assertJsonPath('fee_kpis.margin_after_ads', -27.33)
            ->assertJsonPath('fee_kpis.is_blended_roas', true);
    }

    public function test_cash_orders_shipped_tab_includes_ready_to_ship_and_processed_orders(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-SHIPPED']);
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'SHIPPED-TEST',
            'name' => 'Shipped Test Store',
            'status' => 'active',
            'is_active' => true,
        ]);

        foreach (['READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'READY_TO_HANDOVER'] as $index => $status) {
            MarketplaceOrder::create([
                'store_id' => $store->id,
                'external_order_id' => "SHIPPED-{$index}",
                'channel_order_id' => "SHIPPED-{$index}",
                'order_status' => $status,
                'status' => strtolower($status),
                'total_amount' => 100000,
                'total_paid_customer' => 100000,
                'subtotal_items' => 100000,
                'order_date' => '2026-09-20 10:00:00',
                'ordered_at' => '2026-09-20 10:00:00',
                'raw_json' => [],
            ]);
        }

        $response = $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?' . http_build_query([
            'store_id' => $store->id,
            'date_from' => '2026-09-01',
            'date_to' => '2026-09-30',
            'settlement' => 'shipped',
        ]));

        $response->assertOk()->assertJsonPath('meta.total', 4);
        $this->assertSame(['shipped', 'shipped', 'shipped', 'shipped'], collect($response->json('data'))->pluck('status_group')->all());
        $this->assertSame(['Masih dikirim', 'Masih dikirim', 'Masih dikirim', 'Masih dikirim'], collect($response->json('data'))->pluck('status_group_label')->all());

        $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?' . http_build_query([
            'store_id' => $store->id,
            'date_from' => '2026-09-01',
            'date_to' => '2026-09-30',
            'settlement' => 'unsettled',
        ]))->assertOk()->assertJsonPath('meta.total', 4);
    }

    public function test_cash_orders_cancelled_tab_keeps_operational_count_without_counting_revenue(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-CANCELLED']);
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'CANCELLED-TEST',
            'name' => 'Cancelled Test Store',
            'status' => 'active',
            'is_active' => true,
        ]);

        MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'CANCELLED-1',
            'channel_order_id' => 'CANCELLED-1',
            'order_status' => 'CANCELLED',
            'status' => 'cancelled',
            'total_amount' => 125000,
            'total_paid_customer' => 125000,
            'subtotal_items' => 125000,
            'order_date' => '2026-09-20 10:00:00',
            'ordered_at' => '2026-09-20 10:00:00',
            'raw_json' => [],
        ]);

        $response = $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?' . http_build_query([
            'store_id' => $store->id,
            'date_from' => '2026-09-01',
            'date_to' => '2026-09-30',
            'settlement' => 'cancelled',
        ]));

        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('summary.cash_order_count', 1)
            ->assertJsonPath('summary.cash_gross_sales', 125000)
            ->assertJsonPath('summary.cash_order_revenue', 0);
    }

    public function test_fee_analysis_follows_platform_and_store_filters(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-FEE-FILTER']);
        $shopee = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $shopeeStore = Store::create([
            'channel_id' => $shopee->id,
            'code' => 'FEE-FILTER-SHOPEE',
            'name' => 'Fee Filter Shopee',
            'status' => 'active',
            'is_active' => true,
        ]);
        $tiktokStore = Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'FEE-FILTER-TIKTOK',
            'name' => 'Fee Filter TikTok',
            'status' => 'active',
            'is_active' => true,
        ]);
        $shopeeOrder = $this->order($shopeeStore, 'fee-seller-a', '2026-09-10', 'FEE-FILTER-SHOPEE-1');
        $tiktokOrder = $this->order($tiktokStore, 'fee-seller-b', '2026-09-11', 'FEE-FILTER-TIKTOK-1');
        foreach ([[$shopeeStore, $shopeeOrder, 10000], [$tiktokStore, $tiktokOrder, 20000]] as [$store, $order, $commission]) {
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id,
                'order_id' => $order->id,
                'channel_order_id' => $order->channel_order_id,
                'commission_fee' => $commission,
                'settlement_time' => '2026-09-12 10:00:00',
                'data_status' => 'complete',
                'final_income' => 100000 - $commission,
                'raw_json' => $store->id === $tiktokStore->id
                    ? [
                        'source' => 'tiktok_finance_202501_order_statement_transactions',
                        'shipping_cost_amount' => -2500,
                    ]
                    : ['order_selling_price' => 100000],
            ]);
        }

        $query = [
            'date_from' => '2026-09-01',
            'date_to' => '2026-09-30',
            'settlement' => 'settled',
        ];
        $all = $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?'.http_build_query($query));
        $all->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertCount(1, $all->json('fee_by_store'));
        $this->assertSame(0.0, (float) collect($all->json('fee_by_type'))
            ->where('code', 'shipping_cost')
            ->where('burden', 'seller')
            ->sum('amount'));

        $filtered = $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?'.http_build_query(array_merge($query, [
            'platform' => 'shopee',
            'store_id' => $shopeeStore->id,
        ])));
        $filtered->assertOk()->assertJsonPath('meta.total', 1);
        $filtered->assertJsonPath('data.0.net_sales', 100000);
        $this->assertSame(['Fee Filter Shopee'], collect($filtered->json('fee_by_store'))->pluck('store_name')->unique()->values()->all());
        $this->assertSame(10000.0, (float) collect($filtered->json('fee_by_type'))->firstWhere('code', 'platform_commission')['amount']);
    }

    public function test_analytics_rejects_store_and_platform_mismatch(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-SCOPE']);
        $shopee = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $shopee->id,
            'code' => 'SCOPE-SHOPEE',
            'name' => 'Scope Shopee',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->getJson('/api/marketplace/analytics-kpis?' . http_build_query([
                'store_id' => $store->id,
                'platform' => 'tiktok',
                'date_from' => '2026-09-01',
                'date_to' => '2026-09-30',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['store_id']);
    }

    public function test_tiktok_finance_refund_is_visible_without_marketplace_return_feed(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-TIKTOK-REFUND']);
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'TIKTOK-REFUND-TEST',
            'name' => 'TikTok Refund Test',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'TT-REFUND-ANALYTICS-1',
            'channel_order_id' => 'TT-REFUND-ANALYTICS-1',
            'order_status' => 'COMPLETED',
            'status' => 'completed',
            'total_amount' => 100000,
            'total_paid_customer' => 100000,
            'subtotal_items' => 100000,
            'order_date' => '2026-10-05 10:00:00',
            'ordered_at' => '2026-10-05 10:00:00',
            'raw_json' => [],
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 100000,
            'drc_adjustable_refund' => 70000,
            'final_income' => 30000,
            'settlement_time' => null,
            'data_status' => 'complete',
            'raw_json' => [
                'source' => 'tiktok_finance_202501_order_statement_transactions',
                'sku_transactions' => [[
                    'revenue_breakdown' => [
                        'refund_subtotal_before_discount_amount' => '-70000',
                    ],
                ]],
            ],
        ]);

        $query = http_build_query([
            'store_id' => $store->id,
            'platform' => 'tiktok',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
        ]);

        $cash = $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?'.$query.'&settlement=return_refund');
        $cash->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('summary.cash_refund', 70000);

        $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?'.$query.'&settlement=unsettled')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('summary.cash_order_count', 0);

        $returns = $this->actingAs($user)->getJson('/api/marketplace/analytics-return-orders?'.$query);
        $returns->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.source', 'tiktok_finance')
            ->assertJsonPath('data.0.amount', 70000);

        $this->actingAs($user)->getJson('/api/marketplace/analytics-kpis?'.$query)
            ->assertOk()
            ->assertJsonPath('current.return_refund_amount', 70000);
    }

    public function test_tiktok_return_requested_reversal_is_in_return_refund_without_fake_refund_amount(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-TIKTOK-REVERSAL']);
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'TIKTOK-REVERSAL-TEST',
            'name' => 'TikTok Reversal Test',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => '586671188923679969',
            'channel_order_id' => '586671188923679969',
            'order_status' => 'COMPLETED',
            'status' => 'completed',
            'total_amount' => 102573,
            'total_paid_customer' => 103599,
            'subtotal_items' => 102573,
            'order_date' => '2026-10-19 15:59:56',
            'ordered_at' => '2026-10-19 15:59:56',
            'raw_json' => [
                'has_return_request' => true,
                'dispute_reason' => 'Produk tidak sesuai deskripsi (BUYER)',
            ],
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'drc_adjustable_refund' => 0,
            'reversal_amount' => 70007,
            'return_refund_status' => MarketplaceOrderSettlement::RETURN_STATUS_REVERSAL,
            'reversal_source' => 'tiktok_finance_statement',
            'final_income' => -70007,
            'settlement_time' => '2026-10-29 08:22:32',
            'data_status' => 'complete',
            'raw_json' => [
                'source' => 'tiktok_finance_202501_statement_transactions',
                'revenue_amount' => '0',
                'settlement_amount' => '-70007',
            ],
        ]);

        $response = $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?' . http_build_query([
            'store_id' => $store->id,
            'platform' => 'tiktok',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
            'settlement' => 'return_refund',
        ]));

        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.channel_order_id', '586671188923679969')
            ->assertJsonPath('data.0.status_group', 'return_refund')
            ->assertJsonPath('data.0.return_refund_status', MarketplaceOrderSettlement::RETURN_STATUS_REVERSAL)
            ->assertJsonPath('data.0.refund', 0)
            ->assertJsonPath('data.0.reversal_amount', 70007)
            ->assertJsonPath('summary.cash_refund', 0);
    }

    public function test_cash_orders_exposes_shopee_warehouse_tab_for_kilat_booking(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANALYTICS-WAREHOUSE']);
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'WAREHOUSE-TEST',
            'name' => 'Warehouse Test Store',
            'status' => 'active',
            'is_active' => true,
        ]);

        MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => '260915AASADZEU6ZP7ZP7',
            'channel_order_id' => '260915AASADZEU6ZP7ZP7',
            'booking_sn' => '260915AASADZEU6ZP7ZP7',
            'order_status' => 'SHIPPED',
            'status' => 'shipped',
            'payment_method' => 'COD',
            'total_amount' => 175000,
            'total_paid_customer' => 175000,
            'subtotal_items' => 175000,
            'order_date' => '2026-09-20 10:00:00',
            'ordered_at' => '2026-09-20 10:00:00',
            'raw_json' => [],
        ]);

        MarketplaceBooking::create([
            'store_id' => $store->id,
            'booking_sn' => '260915AASADZEU6ZP7ZP7',
            'order_sn' => '260915AASADZEU6ZP7ZP7',
            'booking_status' => 'SHIPPED',
            'tracking_number' => 'SPXID067342336109',
        ]);

        $response = $this->actingAs($user)->getJson('/api/marketplace/analytics-cash-orders?' . http_build_query([
            'store_id' => $store->id,
            'date_from' => '2026-09-01',
            'date_to' => '2026-09-30',
            'settlement' => 'warehouse',
        ]));

        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.channel_order_id', '260915AASADZEU6ZP7ZP7')
            ->assertJsonPath('data.0.status_group', 'warehouse')
            ->assertJsonPath('data.0.status_group_label', 'Disimpan di Gudang Shopee');
    }

    private function order(Store $store, string $buyer, string $date, string $externalId): MarketplaceOrder
    {
        return MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => $externalId,
            'channel_order_id' => $externalId,
            'order_status' => 'COMPLETED',
            'status' => 'completed',
            'buyer_username' => $buyer,
            'total_amount' => 100000,
            'total_paid_customer' => 100000,
            'subtotal_items' => 100000,
            'order_date' => $date . ' 10:00:00',
            'ordered_at' => $date . ' 10:00:00',
            'raw_json' => [],
        ]);
    }
}
