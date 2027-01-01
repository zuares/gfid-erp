<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\MarketplaceReturn;
use App\Models\MarketplaceShopeeWalletTransaction;
use App\Models\MarketplaceTikTokFinancialTransaction;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceFinancialDataQualityService;
use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketplaceAnalyticsSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_selected_store_scopes_daily_sales_fees_and_ads(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $stores = [];
        foreach (['A' => 100000, 'B' => 300000] as $code => $sales) {
            $store = Store::create([
                'channel_id' => $channel->id, 'code' => 'FILTER-'.$code,
                'name' => $code, 'status' => 'active', 'is_active' => true,
            ]);
            $stores[$code] = $store;
            $order = $this->order($store, 'COMPLETED', $sales);
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id, 'order_id' => $order->id,
                'channel_order_id' => $order->channel_order_id, 'final_income' => $sales * .8,
                'commission_fee' => $sales * .2, 'settlement_time' => '2026-09-18 10:00:00',
            ]);
            DB::table('marketplace_ads_dailies')->insert([
                'store_id' => $store->id, 'date' => '2026-09-17', 'spend' => $sales / 10,
            ]);
        }
        $service = app(MarketplaceAnalyticsSummaryService::class);
        foreach (['A' => 100000, 'B' => 300000] as $code => $sales) {
            $summary = $service->summary([
                'store_id' => $stores[$code]->id, 'platform' => 'shopee',
                'date_from' => '2026-09-17', 'date_to' => '2026-09-17',
            ]);
            $day = $summary['daily'][0];
            $this->assertEquals($sales, $summary['current']['gmv']);
            $this->assertEquals($sales, $day['net_sales']);
            $this->assertEquals($sales * .2, $day['marketplace_fees']);
            $this->assertEquals($sales * .111, $day['ad_cost']);
            $this->assertSame([$code], collect($summary['stores'])->pluck('store_name')->all());
        }
    }

    public function test_daily_sales_exposes_marketplace_fees_for_all_revenue_orders(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id, 'code' => 'DAILY-FEE',
            'name' => 'Daily Fee', 'status' => 'active', 'is_active' => true,
        ]);
        $order = $this->order($store, 'COMPLETED', 100000);
        $this->order($store, 'SHIPPED', 100000);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id, 'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id, 'buyer_payment_amount' => 100000,
            'final_income' => 80000, 'commission_fee' => 15000, 'affiliate_fee' => 5000,
            'settlement_time' => '2026-09-18 10:00:00',
        ]);
        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'store_id' => $store->id, 'date_from' => '2026-09-17', 'date_to' => '2026-09-17',
        ]);
        $day = $summary['daily'][0];
        $this->assertEquals(200000, $day['net_sales']);
        $this->assertEquals(15000, $day['marketplace_fees']);
        $this->assertSame(1, $day['marketplace_fee_orders']);
        $this->assertEquals(5000, $day['affiliate_fees']);
        $this->assertSame(1, $day['affiliate_fee_orders']);
        $this->assertSame(2, $day['orders']);
    }

    public function test_daily_profit_uses_settled_payout_and_deducts_pending_fees_only_once(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'PROFIT-FIX', 'name' => 'Profit', 'status' => 'active', 'is_active' => true]);
        foreach (['COMPLETED' => true, 'SHIPPED' => false] as $status => $settled) {
            $order = $this->order($store, $status, 100000);
            $order->update(['net_payout_estimated' => 95000]);
            MarketplaceOrderItem::create([
                'marketplace_order_id' => $order->id, 'order_id' => $order->id,
                'item_name' => 'Produk', 'qty' => 1, 'hpp_snapshot' => 40000, 'data_status' => 'valid',
            ]);
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id, 'order_id' => $order->id,
                'channel_order_id' => $order->channel_order_id, 'final_income' => $settled ? 80000 : 0,
                'commission_fee' => 15000, 'affiliate_fee' => 5000,
                'settlement_time' => $settled ? '2026-09-18 10:00:00' : null,
            ]);
        }
        DB::table('marketplace_ads_dailies')->insert(['store_id' => $store->id, 'date' => '2026-09-17', 'spend' => 10000]);
        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'store_id' => $store->id, 'date_from' => '2026-09-17', 'date_to' => '2026-09-17',
        ]);
        $day = $summary['daily'][0];
        $this->assertEquals(160000, $day['payout']);
        $this->assertEquals(80000, $day['gross_profit']);
        $this->assertEquals(68900, $day['operating_profit']);
    }

    public function test_sales_day_detail_matches_sales_rows_for_pending_payout_and_ads(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'DAY-MATCH', 'name' => 'Day Match', 'status' => 'active', 'is_active' => true]);
        $order = $this->order($store, 'SHIPPED', 100000);
        $order->update(['net_payout_estimated' => 95000]);
        DB::table('marketplace_order_income_estimates')->insert([
            'store_id' => $store->id, 'marketplace_order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id, 'estimated_escrow_amount' => 90000,
            'synced_at' => '2026-09-17 12:00:00',
        ]);
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id, 'order_id' => $order->id,
            'item_name' => 'Produk', 'qty' => 1, 'hpp_snapshot' => 40000, 'data_status' => 'valid',
        ]);
        DB::table('marketplace_ads_dailies')->insert(['store_id' => $store->id, 'date' => '2026-09-17', 'spend' => 10000]);
        $service = app(MarketplaceAnalyticsSummaryService::class);
        $filters = ['store_id' => $store->id, 'date_from' => '2026-09-17', 'date_to' => '2026-09-17'];
        $row = $service->summary(array_merge($filters, ['date_from' => '2026-09-01']))['daily'][0];
        $detail = $service->salesDaySnapshot($filters);

        $this->assertEquals(11100, $row['ad_cost']);
        $this->assertEquals(50000, $row['gross_profit']);
        $this->assertEquals(38900, $row['operating_profit']);
        $this->assertEquals($row['ad_cost'], $detail['ad_cost']);
        $this->assertEquals($row['gross_profit'], $detail['estimated_gross_profit']);
        $this->assertEquals($row['operating_profit'], $detail['estimated_net_profit']);
        $kpi = $service->kpis($filters)['current'];
        $this->assertEquals($row['payout'], $kpi['estimated_payout']);
        $this->assertEquals($row['hpp'], $kpi['hpp_total']);
        $this->assertEquals($row['ad_cost'], $kpi['ad_cost']);
        $this->assertEquals($row['gross_profit'], $kpi['estimated_gross_profit']);
        $this->assertEquals($row['operating_profit'], $kpi['estimated_net_profit']);

        $audit = app(\App\Services\Marketplace\MarketplaceSalesReconciliationService::class)
            ->audit('2026-09-17', $store->id);
        $this->assertSame('estimated', $audit['status']);
        $this->assertNotContains(false, array_column($audit['checks'], 'ok'));
    }

    public function test_sales_uses_same_month_settlement_rate_and_only_valid_costs(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'MONTH-RATE', 'name' => 'Month Rate', 'status' => 'active', 'is_active' => true]);
        $pending = $this->order($store, 'SHIPPED', 100000);
        DB::table('marketplace_order_income_estimates')->insert([
            'store_id' => $store->id, 'marketplace_order_id' => $pending->id,
            'channel_order_id' => $pending->channel_order_id, 'estimated_escrow_amount' => 0,
            'synced_at' => '2026-09-17 12:00:00',
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id, 'order_id' => $pending->id,
            'channel_order_id' => $pending->channel_order_id, 'final_income' => 0,
            'settlement_time' => '2026-09-17 12:00:00',
        ]);
        foreach ([[40000, 'valid'], [99999, 'invalid']] as [$cost, $status]) {
            MarketplaceOrderItem::create([
                'marketplace_order_id' => $pending->id, 'order_id' => $pending->id,
                'item_name' => 'Produk', 'qty' => 1, 'hpp_snapshot' => $cost, 'data_status' => $status,
            ]);
        }
        $settled = $this->order($store, 'COMPLETED', 100000);
        $settled->update(['ordered_at' => '2026-09-18 10:00:00', 'order_date' => '2026-09-18']);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id, 'order_id' => $settled->id,
            'channel_order_id' => $settled->channel_order_id, 'buyer_payment_amount' => 100000,
            'final_income' => 80000, 'settlement_time' => '2026-09-19 10:00:00',
        ]);
        DB::table('marketplace_ads_dailies')->insert(['store_id' => $store->id, 'date' => '2026-09-17', 'spend' => 10000]);
        $service = app(MarketplaceAnalyticsSummaryService::class);
        $filters = ['store_id' => $store->id, 'date_from' => '2026-09-17', 'date_to' => '2026-09-17'];
        $monthFilters = array_merge($filters, ['date_from' => '2026-09-01', 'date_to' => '2026-09-30']);
        $days = collect($service->summary($monthFilters)['daily']);
        $day = $days->firstWhere('date', '2026-09-17');
        $kpi = $service->kpis($monthFilters)['current'];
        $this->assertEquals($days->sum('payout'), $kpi['estimated_payout']);
        $this->assertEquals($days->sum('hpp'), $kpi['hpp_total']);
        $this->assertEquals($days->sum('ad_cost'), $kpi['ad_cost']);
        $this->assertEquals($days->sum('gross_profit'), $kpi['estimated_gross_profit']);
        $this->assertEquals($days->sum('operating_profit'), $kpi['estimated_net_profit']);
        $detail = $service->salesDaySnapshot($filters);
        $this->assertEquals(80000, $day['payout']);
        $this->assertEquals(40000, $day['hpp']);
        $this->assertEquals(40000, $day['gross_profit']);
        $this->assertEquals(28900, $day['operating_profit']);
        $this->assertEquals(1, $day['sales_profit_quality']['missing_cogs_count']);
        $this->assertTrue($day['sales_profit_quality']['is_estimated']);
        $this->assertEquals($day['operating_profit'], $detail['estimated_net_profit']);
    }

    public function test_unpaid_and_pending_invoice_orders_are_excluded_from_omzet_for_any_period(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-TEST',
            'name' => 'Analytics Test Store',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->order($store, 'SHIPPED', 100000);
        $this->order($store, 'READY_TO_SHIP', 500000);
        $this->order($store, 'PROCESSED', 600000);
        $this->order($store, 'UNPAID', 200000);
        $this->order($store, 'INVOICE_PENDING', 300000);
        $this->order($store, 'CANCELLED_BEFORE_SHIPPING', 400000);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $current = $summary['current'];

        $this->assertSame(6, $current['placed_order_count']);
        $this->assertSame(3, $current['order_total']);
        $this->assertSame(3, $current['cash_unsettled_order_count']);
        $this->assertSame(1200000.0, (float) $current['cash_unsettled_order_revenue']);
        $this->assertSame(948000.0, (float) $current['estimated_unsettled_payout']);
        $this->assertSame(252000.0, (float) $current['marketplace_fee_estimate']);
        $this->assertSame(1200000.0, (float) $current['gmv']);
        $this->assertSame((float) $current['estimated_profit'], (float) $current['estimated_net_profit']);
        $this->assertSame((float) $current['settled_profit'], (float) $current['realized_net_profit']);
        $this->assertSame(1, $current['cancelled_count']);
        $this->assertSame(400000.0, (float) $current['cancelled_amount']);
    }

    public function test_waiting_confirmation_order_stays_in_pending_cash_scope(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-CONFIRM',
            'name' => 'Analytics Confirm Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'TO_CONFIRM_RECEIVE', 150000);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 150000,
            'final_income' => 118500,
            'settlement_time' => '2026-09-17 12:00:00',
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $current = $summary['current'];

        $this->assertSame(0, $current['cash_order_count']);
        $this->assertSame(1, $current['cash_unsettled_order_count']);
        $this->assertSame(150000.0, (float) $current['cash_unsettled_order_revenue']);
    }

    public function test_cash_sales_kpis_keep_gross_sales_at_or_above_net_sales_with_platform_discount(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-GROSS-NET',
            'name' => 'Analytics Gross Net Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'COMPLETED', 100000);
        $order->update(['financial_data_status' => MarketplaceFinancialDataQualityService::ORDER_READY]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 90000,
            'seller_voucher' => 5000,
            'final_income' => 85000,
            'settlement_time' => '2026-09-17 12:00:00',
            'data_status' => MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE,
            'raw_json' => [
                'income_details' => [
                    'order_selling_price' => 100000,
                    'voucher_from_seller' => 5000,
                ],
            ],
        ]);

        $payload = app(MarketplaceAnalyticsSummaryService::class)->cashOrders([
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'settlement' => 'settled',
        ]);

        $summary = $payload['summary'];

        $this->assertSame(100000.0, (float) $summary['cash_gross_sales']);
        $this->assertSame(95000.0, (float) $summary['cash_order_revenue']);
        $this->assertLessThanOrEqual($summary['cash_gross_sales'], $summary['cash_order_revenue']);
    }

    public function test_products_include_eligible_orders_when_hpp_is_incomplete(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-PRODUCT',
            'name' => 'Analytics Product Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'COMPLETED', 100000);

        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id,
            'order_id' => $order->id,
            'item_name' => 'Produk tanpa HPP',
            'item_sku' => 'NO-HPP-001',
            'qty' => 2,
            'price' => 50000,
            'data_status' => 'valid',
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 100000,
            'final_income' => 90000,
            'settlement_time' => '2026-09-17 12:00:00',
        ]);

        $products = app(MarketplaceAnalyticsSummaryService::class)->products([
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
        ]);

        $this->assertCount(1, $products);
        $this->assertSame('NO-HPP-001', $products[0]['sku']);
        $this->assertSame(2, $products[0]['qty']);
        $this->assertSame(100000.0, (float) $products[0]['gross_sales']);
        $this->assertSame(0.0, (float) $products[0]['hpp']);
    }

    public function test_store_ledger_includes_actual_admin_fee_for_financial_ready_orders(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-STORE-LEDGER',
            'name' => 'Analytics Store Ledger',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'COMPLETED', 100000);
        $order->update(['financial_data_status' => MarketplaceFinancialDataQualityService::ORDER_READY]);

        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id,
            'order_id' => $order->id,
            'item_name' => 'Produk ledger',
            'item_sku' => 'LEDGER-001',
            'qty' => 1,
            'price' => 100000,
            'data_status' => 'valid',
            'hpp_snapshot' => 40000,
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 100000,
            'commission_fee' => 7500,
            'final_income' => 92500,
            'settlement_time' => '2026-09-17 12:00:00',
            'data_status' => MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE,
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $storeRow = $summary['stores'][0];

        $this->assertSame(1, $storeRow['order_total']);
        $this->assertSame(100000.0, (float) $storeRow['gross_sales']);
        $this->assertSame(40000.0, (float) $storeRow['hpp']);
        $this->assertSame(40000.0, (float) $storeRow['cogs']);
        $this->assertSame(7500.0, (float) $storeRow['admin_fee_actual']);
        $this->assertSame(7.5, (float) $summary['current']['marketplace_fee_rate_on_gmv']);
    }

    public function test_store_cogs_includes_revenue_orders_before_settlement(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-COGS-READY',
            'name' => 'Analytics COGS Ready',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'READY_TO_SHIP', 100000);

        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id,
            'order_id' => $order->id,
            'item_name' => 'Produk ready',
            'item_sku' => 'COGS-READY-001',
            'qty' => 2,
            'price' => 50000,
            'data_status' => 'valid',
            'hpp_snapshot' => 30000,
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $storeRow = $summary['stores'][0];

        $this->assertSame(60000.0, (float) $storeRow['cogs']);
        $this->assertSame(0.0, (float) $storeRow['hpp']);
    }

    public function test_store_ledger_uses_platform_ad_mutation_when_ads_daily_is_empty(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-TIKTOK-ADS-FALLBACK',
            'name' => 'TikTok Ads Fallback',
            'status' => 'active',
            'is_active' => true,
        ]);

        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'TT-ADS-FALLBACK-1',
            'source' => 'statement_transactions',
            'transaction_type' => 'GMV_PAYMENT_FOR_TIKTOK_ADS',
            'amount' => 111000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-09-17 12:00:00',
            'source_payload' => [],
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'tiktok',
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $current = $summary['current'];
        $storeRow = $summary['stores'][0];

        $this->assertSame(111000.0, (float) $current['ad_cost']);
        $this->assertSame('platform_transaction_fallback', $current['ad_cost_source']);
        $this->assertSame(111000.0, (float) $storeRow['ad_cost']);
        $this->assertSame('platform_transaction_fallback', $storeRow['ad_cost_source']);
        $this->assertSame(100000.0, (float) $storeRow['ad_cost_before_tax']);
        $this->assertSame(11000.0, (float) $storeRow['ad_cost_vat']);
        $dailyRow = $summary['daily'][0];
        $this->assertSame(111000.0, (float) $dailyRow['ad_cost']);
    }

    public function test_shopee_ad_cost_prefers_ads_daily_over_wallet_mutation(): void
    {
        $channel = Channel::create(['code' => 'SHP', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-SHOPEE-ADS-FALLBACK',
            'name' => 'Shopee Ads Fallback',
            'status' => 'active',
            'is_active' => true,
        ]);

        MarketplaceShopeeWalletTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'SP-ADS-FALLBACK-1',
            'transaction_type' => 'SPM_DEDUCT',
            'amount' => -111000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-09-17 12:00:00',
            'source_payload' => [],
        ]);
        DB::table('marketplace_ad_wallet_transactions')->insert([
            [
                'store_id' => $store->id,
                'external_transaction_id' => 'SP-ADS-FALLBACK-1',
                'transaction_type' => 'SPM_DEDUCT',
                'amount' => -111000,
                'money_flow' => 'MONEY_OUT',
                'transaction_created_at' => '2026-09-17 12:00:00',
                'source_payload' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'store_id' => $store->id,
                'external_transaction_id' => 'SP-ADS-FALLBACK-LEGACY-ONLY',
                'transaction_type' => 'SPM_DEDUCT',
                'amount' => -222000,
                'money_flow' => 'MONEY_OUT',
                'transaction_created_at' => '2026-09-17 13:00:00',
                'source_payload' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('marketplace_ads_dailies')->insert([
            'store_id' => $store->id,
            'date' => '2026-09-17',
            'spend' => 222000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'shopee',
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $current = $summary['current'];
        $storeRow = $summary['stores'][0];
        $dailyRow = $summary['daily'][0];

        $this->assertSame(246420.0, (float) $current['ad_cost']);
        $this->assertSame(222000.0, (float) $current['ad_cost_before_tax']);
        $this->assertSame(24420.0, (float) $current['ad_cost_vat']);
        $this->assertSame('ads_api_or_import', $current['ad_cost_source']);
        $this->assertSame(246420.0, (float) $storeRow['ad_cost']);
        $this->assertSame('ads_api_or_import', $storeRow['ad_cost_source']);
        $this->assertSame(246420.0, (float) $dailyRow['ad_cost']);
    }

    public function test_shopee_daily_includes_cpc_and_gms_parent_without_duplicate_campaign_or_items(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'CPC-GMS', 'name' => 'Ads', 'status' => 'active', 'is_active' => true]);
        $this->order($store, 'SHIPPED', 100000);
        DB::table('marketplace_ads_dailies')->insert(['store_id' => $store->id, 'date' => '2026-09-17', 'spend' => 10000]);
        foreach ([['123', 10000], ['GMS-'.$store->id, 5000]] as [$id, $spend]) {
            DB::table('marketplace_ad_campaign_dailies')->insert([
                'store_id' => $store->id, 'date' => '2026-09-17', 'channel_campaign_id' => $id, 'expense' => $spend,
            ]);
        }
        $service = app(MarketplaceAnalyticsSummaryService::class);
        $filters = ['store_id' => $store->id, 'date_from' => '2026-09-17', 'date_to' => '2026-09-17'];
        $day = $service->summary($filters)['daily'][0];
        $this->assertEquals(15000, $day['ad_cost_before_tax']);
        $this->assertEquals(16650, $day['ad_cost']);
        $this->assertEquals($day['ad_cost'], $service->salesDaySnapshot($filters)['ad_cost']);
    }

    public function test_shopee_ads_migrated_duplicates_do_not_change_with_date_range(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'ADS-DATES', 'name' => 'Ads', 'status' => 'active', 'is_active' => true]);
        MarketplaceShopeeWalletTransaction::create([
            'store_id' => $store->id, 'external_transaction_id' => 'MIGRATED',
            'transaction_type' => 'PAID_ADS_CHARGE', 'amount' => -222000,
            'transaction_created_at' => '2026-09-18 12:00:00',
        ]);
        foreach ([['MIGRATED', -222000], ['LEGACY', -111000]] as [$id, $amount]) {
            DB::table('marketplace_ad_wallet_transactions')->insert([
                'store_id' => $store->id, 'external_transaction_id' => $id,
                'transaction_type' => 'PAID_ADS_CHARGE', 'amount' => $amount,
                'transaction_created_at' => '2026-09-17 12:00:00',
            ]);
        }
        $service = app(MarketplaceAnalyticsSummaryService::class);
        $filters = ['store_id' => $store->id, 'date_from' => '2026-09-17', 'date_to' => '2026-09-17'];
        $days = $service->summary(array_merge($filters, ['date_to' => '2026-09-18']))['daily'];
        $day = collect($days)->firstWhere('date', '2026-09-17');
        $detail = $service->salesDaySnapshot($filters);
        $this->assertEquals(111000, $day['ad_cost']);
        $this->assertEquals($day['ad_cost'], $detail['ad_cost']);
        $this->assertEquals($day['operating_profit'], $detail['estimated_net_profit']);
        $this->assertEquals(222000, collect($days)->firstWhere('date', '2026-09-18')['ad_cost']);
    }

    public function test_tiktok_ads_daily_deduplication_is_independent_of_range(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'TT-DATES', 'name' => 'Ads', 'status' => 'active', 'is_active' => true]);
        foreach (['2026-09-17', '2026-09-18'] as $date) {
            $order = $this->order($store, $date === '2026-09-17' ? 'SHIPPED' : 'COMPLETED', 100000);
            $order->update(['ordered_at' => $date.' 10:00:00', 'order_date' => $date]);
            MarketplaceTikTokFinancialTransaction::create([
                'store_id' => $store->id, 'external_transaction_id' => 'TT-'.$date,
                'adjustment_id' => 'SHARED-ADJUSTMENT', 'source' => 'statement_transactions',
                'transaction_type' => 'GMV_PAYMENT_FOR_TIKTOK_ADS', 'amount' => 111000,
                'currency' => 'IDR', 'money_flow' => 'MONEY_OUT', 'transaction_created_at' => $date.' 12:00:00',
            ]);
        }
        $service = app(MarketplaceAnalyticsSummaryService::class);
        $filters = ['store_id' => $store->id, 'date_from' => '2026-09-17', 'date_to' => '2026-09-18'];
        $days = $service->summary($filters)['daily'];
        foreach ($days as $day) {
            $detail = $service->salesDaySnapshot(array_merge($filters, ['date_from' => $day['date'], 'date_to' => $day['date']]));
            $this->assertEquals($day['date'] === '2026-09-17' ? 111000 : 0, $day['ad_cost']);
            $this->assertEquals($day['ad_cost'], $detail['ad_cost']);
        }
    }

    public function test_verified_tiktok_daily_zero_overrides_older_wallet_fallback(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'TT-ZERO', 'name' => 'Ads', 'status' => 'active', 'is_active' => true]);
        $order = $this->order($store, 'COMPLETED', 100000);
        $order->update(['ordered_at' => '2026-09-17 10:00:00', 'order_date' => '2026-09-17']);
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id, 'external_transaction_id' => 'TT-OLD-AD',
            'source' => 'statement_transactions', 'transaction_type' => 'GMV_PAYMENT_FOR_TIKTOK_ADS',
            'amount' => 111000, 'currency' => 'IDR', 'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-09-17 12:00:00',
        ]);
        DB::table('marketplace_ads_dailies')->insert([
            'store_id' => $store->id, 'date' => '2026-09-17', 'spend' => 0,
            'raw_json' => json_encode(['source' => 'tiktok_business_gmv_max']),
        ]);
        $health = app(\App\Services\Marketplace\Ads\MarketplaceAdsSyncHealthService::class);
        $health->track($store->id, $health::TIKTOK_GMV_MAX, '2026-09-17', '2026-09-17', fn () => []);

        $day = collect(app(MarketplaceAnalyticsSummaryService::class)->summary([
            'store_id' => $store->id, 'date_from' => '2026-09-17', 'date_to' => '2026-09-17',
        ])['daily'])->firstWhere('date', '2026-09-17');
        $this->assertEquals(0, $day['ad_cost']);
        $this->assertSame('zero', $day['ads_data_quality']['status']);
    }

    public function test_imported_shopee_ads_fill_missing_daily_spend_and_missing_days_are_flagged(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'ADS-IMPORT', 'name' => 'Ads', 'status' => 'active', 'is_active' => true]);
        foreach (['2024-09-16', '2024-09-17'] as $date) {
            MarketplaceOrder::create([
                'store_id' => $store->id, 'external_order_id' => 'ADS-'.$date, 'channel_order_id' => 'ADS-'.$date,
                'order_status' => 'COMPLETED', 'status' => 'completed', 'total_amount' => 100000,
                'total_paid_customer' => 100000, 'ordered_at' => $date.' 10:00:00', 'order_date' => $date.' 10:00:00',
            ]);
        }
        DB::table('marketplace_imported_ad_spends')->insert([
            'store_id' => $store->id, 'channel' => 'shopee', 'date' => '2024-09-17',
            'spend' => 100000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'store_id' => $store->id, 'date_from' => '2024-09-16', 'date_to' => '2024-09-17',
        ]);
        $days = collect($summary['daily'])->keyBy('date');
        $this->assertFalse($days['2024-09-16']['ads_available']);
        $this->assertTrue($days['2024-09-17']['ads_available']);
        $this->assertSame(['imported_spend'], $days['2024-09-17']['ads_sources']);
        $this->assertEquals(111000, $days['2024-09-17']['ad_cost']);
    }

    public function test_shopee_ad_cost_uses_ads_daily_only_without_wallet_fallback(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-SHOPEE-ADS-STRICT',
            'name' => 'Shopee Ads Strict',
            'status' => 'active',
            'is_active' => true,
        ]);

        MarketplaceShopeeWalletTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'SP-ADS-FALLBACK-STRICT-1',
            'transaction_type' => 'SPM_DEDUCT',
            'amount' => -111000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-09-17 12:00:00',
            'source_payload' => [],
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'shopee',
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $this->assertSame(0.0, (float) $summary['current']['ad_cost']);
        $this->assertSame('none', $summary['current']['ad_cost_source']);
        $this->assertSame([], $summary['daily']);
    }

    public function test_tiktok_ad_cost_falls_back_to_settlement_ad_cost_when_ads_daily_is_empty(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-TIKTOK-SETTLEMENT-ADS',
            'name' => 'TikTok Settlement Ads',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'COMPLETED', 200000);
        $order->update(['financial_data_status' => MarketplaceFinancialDataQualityService::ORDER_READY]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 200000,
            'final_income' => 178000,
            'ad_cost' => 111000,
            'settlement_time' => '2026-09-17 12:00:00',
            'data_status' => MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE,
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'tiktok',
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $current = $summary['current'];
        $storeRow = $summary['stores'][0];
        $dailyRow = $summary['daily'][0];

        $this->assertSame(111000.0, (float) $current['ad_cost']);
        $this->assertSame(100000.0, (float) $current['ad_cost_before_tax']);
        $this->assertSame(11000.0, (float) $current['ad_cost_vat']);
        $this->assertSame('settlement_fallback', $current['ad_cost_source']);
        $this->assertSame(111000.0, (float) $storeRow['ad_cost']);
        $this->assertSame('settlement_fallback', $storeRow['ad_cost_source']);
        $this->assertSame(111000.0, (float) $dailyRow['ad_cost']);
    }

    public function test_tiktok_settlement_ad_cost_is_used_by_product_and_fee_tabs(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-TIKTOK-TABS',
            'name' => 'TikTok Other Tabs',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'COMPLETED', 200000);
        $order->update(['financial_data_status' => MarketplaceFinancialDataQualityService::ORDER_READY]);

        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id,
            'order_id' => $order->id,
            'item_name' => 'Produk TikTok Ads',
            'item_sku' => 'TIKTOK-ADS-001',
            'qty' => 1,
            'price' => 200000,
            'hpp_snapshot' => 50000,
            'data_status' => 'valid',
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 200000,
            'final_income' => 178000,
            'ad_cost' => 111000,
            'settlement_time' => '2026-09-17 12:00:00',
            'data_status' => MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE,
        ]);

        $filters = [
            'platform' => 'tiktok',
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
        ];
        $service = app(MarketplaceAnalyticsSummaryService::class);
        $products = $service->products($filters);
        $fees = $service->cashOrders($filters, 1, 50, 'settled');
        $adFee = collect($fees['fee_by_store'])->firstWhere('cost_type', 'ads');

        $this->assertSame(111000.0, (float) $products[0]['ad_cost']);
        $this->assertSame(111000.0, (float) $products[0]['ad_cost_settlement']);
        $this->assertSame(111000.0, (float) ($adFee['amount'] ?? 0));
        $this->assertSame('settlement_fallback', $adFee['source'] ?? null);
    }

    public function test_estimated_net_profit_includes_hpp_and_ads_for_all_eligible_orders(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-ESTIMATED-NET-PROFIT',
            'name' => 'Estimated Net Profit',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'PAID', 100000);

        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id,
            'order_id' => $order->id,
            'item_name' => 'Produk estimasi profit',
            'item_sku' => 'ESTIMATED-NET-PROFIT-001',
            'qty' => 1,
            'price' => 100000,
            'hpp_snapshot' => 40000,
            'data_status' => 'valid',
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 100000,
            'final_income' => 0,
            'settlement_time' => null,
        ]);
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'TT-ESTIMATED-NET-PROFIT-ADS-1',
            'source' => 'statement_transactions',
            'transaction_type' => 'GMV_PAYMENT_FOR_TIKTOK_ADS',
            'amount' => 111000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-09-17 12:00:00',
            'source_payload' => [],
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'tiktok',
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $current = $summary['current'];

        $this->assertSame(40000.0, (float) $current['hpp_total']);
        $this->assertSame(0.0, (float) $current['hpp_shipped']);
        $this->assertSame(79000.0, (float) $current['estimated_payout']);
        $this->assertSame(-72000.0, (float) $current['estimated_net_profit']);
        $this->assertSame((float) $current['estimated_profit'], (float) $current['estimated_net_profit']);
        $this->assertSame(111000.0, (float) $current['ad_cost']);
        $this->assertSame(-72000.0, (float) $current['net_profit_after_ads']);
        $this->assertSame(-72.0, (float) $current['margin_after_ads']);
        $audit = $current['net_profit_after_ads_audit'];
        $this->assertSame('estimated_payout - hpp_total - ad_cost', $audit['formula']);
        $this->assertSame(79000.0, (float) $audit['estimated_payout']);
        $this->assertSame(40000.0, (float) $audit['hpp_total']);
        $this->assertSame(100000.0, (float) $audit['ad_cost_before_tax']);
        $this->assertSame(11000.0, (float) $audit['ad_cost_vat']);
        $this->assertSame(111000.0, (float) $audit['ad_cost']);
        $this->assertSame(-72000.0, (float) $audit['calculated_net_profit']);
        $this->assertSame(0.0, (float) $audit['difference']);
        $this->assertSame('matched', $audit['status']);
        $this->assertSame('estimated', $current['ads_data_quality']['status']);
        $this->assertFalse($current['ads_data_quality']['is_complete']);
    }

    public function test_store_performance_separates_refund_from_actual_eligible_orders(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-TIKTOK-REFUND',
            'name' => 'TikTok Refund Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'COMPLETED', 100000);

        MarketplaceReturn::create([
            'store_id' => $store->id,
            'return_sn' => 'RETURN-ANALYTICS-1',
            'order_sn' => $order->channel_order_id,
            'status' => 'ACCEPTED',
            'amount_before_discount' => 100000,
            'create_time' => \Carbon\Carbon::parse('2026-09-17 12:00:00')->timestamp,
            'update_time' => \Carbon\Carbon::parse('2026-09-17 12:00:00')->timestamp,
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'tiktok',
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $current = $summary['current'];
        $storeRow = $summary['stores'][0];

        $this->assertSame(1, $current['placed_order_count']);
        $this->assertSame(0, $current['order_total']);
        $this->assertSame(0, $current['completed_count']);
        $this->assertSame(1, $current['return_refund_order_count']);
        $this->assertSame(1, $storeRow['placed_order_count']);
        $this->assertSame(0, $storeRow['order_total']);
        $this->assertSame(0, $storeRow['completed_count']);
        $this->assertSame(1, $storeRow['return_refund_count']);
    }

    public function test_store_performance_exposes_gmv_that_is_not_settled_yet(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-TIKTOK-UNSETTLED',
            'name' => 'TikTok Unsettled Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'TO_CONFIRM_RECEIVE', 150000);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 150000,
            'final_income' => 0,
            'settlement_time' => null,
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'tiktok',
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $storeRow = $summary['stores'][0];

        $this->assertSame(1, $storeRow['unsettled_order_count']);
        $this->assertSame(150000.0, (float) $storeRow['unsettled_gmv']);
    }

    public function test_refund_amount_is_separate_and_not_counted_as_unsettled_gmv(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-TIKTOK-REFUND-PENDING',
            'name' => 'TikTok Pending Refund Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = $this->order($store, 'TO_CONFIRM_RECEIVE', 150000);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 150000,
            'final_income' => 0,
            'settlement_time' => null,
        ]);
        MarketplaceReturn::create([
            'store_id' => $store->id,
            'return_sn' => 'RETURN-ANALYTICS-PENDING-1',
            'order_sn' => $order->channel_order_id,
            'status' => 'ACCEPTED',
            'amount_before_discount' => 150000,
            'create_time' => \Carbon\Carbon::parse('2026-09-17 12:00:00')->timestamp,
            'update_time' => \Carbon\Carbon::parse('2026-09-17 12:00:00')->timestamp,
        ]);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'tiktok',
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $storeRow = collect($summary['stores'])->firstWhere('store_id', $store->id);

        $this->assertSame(1, $storeRow['return_refund_count']);
        $this->assertSame(150000.0, (float) $storeRow['return_refund_amount']);
        $this->assertSame(0, $storeRow['unsettled_order_count']);
        $this->assertSame(0.0, (float) $storeRow['unsettled_gmv']);
    }

    public function test_order_eligible_completed_and_cancelled_counts_are_scoped_to_active_platform_stores(): void
    {
        $shopee = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $activeShopee = Store::create([
            'channel_id' => $shopee->id,
            'code' => 'ACTIVE-SHOPEE',
            'name' => 'Active Shopee',
            'status' => 'active',
            'is_active' => true,
        ]);
        $activeTiktok = Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'ACTIVE-TIKTOK',
            'name' => 'Active TikTok',
            'status' => 'active',
            'is_active' => true,
        ]);
        $inactiveShopee = Store::create([
            'channel_id' => $shopee->id,
            'code' => 'INACTIVE-SHOPEE',
            'name' => 'Inactive Shopee',
            'status' => 'inactive',
            'is_active' => false,
        ]);

        foreach ([$activeShopee, $activeTiktok, $inactiveShopee] as $store) {
            $this->order($store, 'READY_TO_SHIP', 100000);
            $this->order($store, 'COMPLETED', 200000);
            $this->order($store, 'CANCELLED', 300000);
        }

        $service = app(MarketplaceAnalyticsSummaryService::class);
        $baseFilters = [
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ];

        $shopeeSummary = $service->summary($baseFilters + ['platform' => 'shopee']);
        $this->assertSame(2, $shopeeSummary['current']['order_total']);
        $this->assertSame(1, $shopeeSummary['current']['completed_count']);
        $this->assertSame(1, $shopeeSummary['current']['cancelled_count']);
        $this->assertSame(['Active Shopee'], collect($shopeeSummary['stores'])->pluck('store_name')->all());

        $tiktokSummary = $service->summary($baseFilters + ['platform' => 'tiktok']);
        $this->assertSame(2, $tiktokSummary['current']['order_total']);
        $this->assertSame(1, $tiktokSummary['current']['completed_count']);
        $this->assertSame(1, $tiktokSummary['current']['cancelled_count']);
        $this->assertSame(['Active TikTok'], collect($tiktokSummary['stores'])->pluck('store_name')->all());

        $allSummary = $service->summary($baseFilters);
        $this->assertSame(4, $allSummary['current']['order_total']);
        $this->assertSame(2, $allSummary['current']['completed_count']);
        $this->assertSame(2, $allSummary['current']['cancelled_count']);
        $this->assertNotContains('Inactive Shopee', collect($allSummary['stores'])->pluck('store_name')->all());
    }

    public function test_store_summary_separates_shipping_and_confirmation_orders(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'ANALYTICS-STATUS',
            'name' => 'Analytics Status Store',
            'status' => 'active',
            'is_active' => true,
        ]);

        foreach (['READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'READY_TO_HANDOVER', 'TO_CONFIRM_RECEIVE', 'COMPLETED', 'CANCELLED'] as $status) {
            $this->order($store, $status, 100000);
        }

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'tiktok',
            'store_id' => $store->id,
            'date_from' => '2026-09-17',
            'date_to' => '2026-09-17',
            'compare_mode' => 'prev_period',
        ]);

        $current = $summary['current'];
        $storeRow = collect($summary['stores'])->firstWhere('store_id', $store->id);

        $this->assertSame(4, $current['shipping_count']);
        $this->assertSame(2, $current['ready_to_ship_count']);
        $this->assertSame(2, $current['in_transit_count']);
        $this->assertSame(1, $current['confirmation_count']);
        $this->assertSame(2, $storeRow['ready_to_ship_count']);
        $this->assertSame(2, $storeRow['in_transit_count']);
        $this->assertSame(4, $storeRow['shipping_count']);
        $this->assertSame(1, $storeRow['confirmation_count']);
    }

    private function order(Store $store, string $status, float $amount): MarketplaceOrder
    {
        return MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'ANALYTICS-' . $status,
            'channel_order_id' => 'ANALYTICS-' . $status,
            'order_status' => $status,
            'status' => strtolower($status),
            'total_amount' => $amount,
            'total_paid_customer' => $amount,
            'subtotal_items' => $amount,
            'order_date' => '2026-09-17 10:00:00',
            'ordered_at' => '2026-09-17 10:00:00',
            'raw_json' => [],
        ]);
    }
}
