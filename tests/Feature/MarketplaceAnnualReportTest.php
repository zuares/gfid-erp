<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use App\Services\Marketplace\MarketplaceAnnualReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketplaceAnnualReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_grouped_overview_and_financials_match_monthly_analytics(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'ANNUAL', 'name' => 'Annual', 'status' => 'active', 'is_active' => true]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id, 'external_order_id' => 'ANNUAL-1', 'channel_order_id' => 'ANNUAL-1',
            'order_status' => 'COMPLETED', 'status' => 'completed', 'total_amount' => 100000,
            'total_paid_customer' => 100000, 'subtotal_items' => 100000,
            'ordered_at' => '2024-02-15 10:00:00', 'order_date' => '2024-02-15 10:00:00', 'raw_json' => [],
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id, 'order_id' => $order->id, 'channel_order_id' => 'ANNUAL-1',
            'buyer_payment_amount' => 100000, 'final_income' => 80000, 'commission_fee' => 15000,
            'affiliate_fee' => 5000, 'settlement_time' => '2024-02-16 12:00:00',
        ]);
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $order->id, 'order_id' => $order->id, 'item_name' => 'Produk',
            'qty' => 1, 'hpp_snapshot' => 40000, 'data_status' => 'valid',
        ]);
        $analytics = app(MarketplaceAnalyticsSummaryService::class);
        $report = app(MarketplaceAnnualReportService::class);
        $snapshot = $analytics->reportSnapshot(['store_id' => $store->id, 'date_from' => '2024-02-01', 'date_to' => '2024-02-29']);
        $row = $report->year(2024, ['store_id' => $store->id])[1]['current'];
        $financial = $report->financialYear(2024, ['store_id' => $store->id])['2024-02'];
        $this->assertEquals($financial, $report->financialYear(2024, ['store_id' => $store->id], false, 2)['2024-02']);
        $this->assertEquals($financial, $report->financialYear(2025, ['store_id' => $store->id], true, 2)['2024-02']);
        $this->assertSame([], $report->financialYear(2024, ['store_id' => $store->id], false, 3));
        $this->assertEquals($snapshot['gmv'], $row['gmv']);
        $this->assertEquals($snapshot['placed_order_count'], $row['orders']);
        $this->assertSame(1, $row['sold']);
        $this->assertEquals($snapshot['cash_payout'], $row['payout']);
        $this->assertEquals($snapshot['marketplace_fees_actual'] + $snapshot['affiliate_fees_actual'], $row['fees']);
        $this->assertEquals($snapshot['hpp_total'], $financial['cogs']);
        $this->assertEquals($snapshot['gross_profit'], $financial['gross_profit']);
        $this->assertEquals($snapshot['net_profit_after_ads'], $financial['profit']);
        $detail = $report->monthDetail(2024, 2, ['store_id' => $store->id]);
        $this->assertEquals($snapshot['hpp_total'], $detail['current']['hpp_total']);
        $this->assertEquals($snapshot['margin_after_ads'], $detail['current']['margin_after_ads']);
        $days = collect($detail['days'])->keyBy('date');
        $this->assertTrue($days->has('2024-02-15'));
        $this->assertFalse($days->has('2024-02-16'));
        $this->assertEquals(100000, $days['2024-02-15']['gmv']);
        $this->assertEquals(1, $days['2024-02-15']['orders']);
        $this->assertEquals($snapshot['hpp_total'], $days->sum('cogs'));
        $this->assertEquals($snapshot['profit_ledger']['net_sales'], $days->sum('net_sales'));
        $this->assertEquals($snapshot['gross_profit'], $days->sum('gross_profit'));
        $this->assertEquals($snapshot['net_profit_after_ads'], $days->sum('profit'));
    }

    public function test_annual_page_and_month_validation(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANNUAL-REPORT']);
        $this->actingAs($user)->get('/marketplace/analytics?report=annual&year='.now()->year.'&platform=shopee')
            ->assertOk()->assertViewIs('marketplace.analytics_annual')
            ->assertSee('Rincian bulanan')->assertSee('Export Excel');
        $this->actingAs($user)->getJson('/api/marketplace/analytics-annual-month?year=1999&month=13')
            ->assertUnprocessable()->assertJsonValidationErrors(['year', 'month']);
        $this->actingAs($user)->getJson('/api/marketplace/analytics-annual-month-detail?year=1999&month=13')
            ->assertUnprocessable()->assertJsonValidationErrors(['year', 'month']);
        $this->actingAs($user)->getJson('/api/marketplace/analytics-annual-financials?year=2024&month=13')
            ->assertUnprocessable()->assertJsonValidationErrors(['month']);
    }

    public function test_sold_units_use_valid_items_and_fall_back_to_raw_order_items(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'UNITS', 'name' => 'Units', 'status' => 'active', 'is_active' => true]);
        $makeOrder = fn (string $id, array $raw) => MarketplaceOrder::create([
            'store_id' => $store->id, 'external_order_id' => $id, 'channel_order_id' => $id,
            'order_status' => 'COMPLETED', 'status' => 'completed', 'total_amount' => 10000,
            'ordered_at' => '2024-02-15 10:00:00', 'order_date' => '2024-02-15 10:00:00', 'raw_json' => $raw,
        ]);
        $local = $makeOrder('UNITS-1', ['item_list' => [['quantity_purchased' => 99]]]);
        MarketplaceOrderItem::create([
            'marketplace_order_id' => $local->id, 'order_id' => $local->id,
            'item_name' => 'Produk', 'qty' => 3, 'data_status' => 'valid',
        ]);
        $makeOrder('UNITS-2', ['item_list' => [['model_quantity_purchased' => 2]]]);
        $report = app(MarketplaceAnnualReportService::class);
        $this->assertSame(5, $report->year(2024, ['store_id' => $store->id])[1]['current']['sold']);
        $this->assertSame(5, $report->monthDetail(2024, 2, ['store_id' => $store->id])['days'][0]['sold']);
    }

    public function test_daily_ads_are_visible_even_when_sync_coverage_is_incomplete(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'ADS-DAY', 'name' => 'Ads', 'status' => 'active', 'is_active' => true]);
        \Illuminate\Support\Facades\DB::table('marketplace_ads_dailies')->insert([
            'store_id' => $store->id, 'date' => '2024-02-15', 'spend' => 222000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $days = app(MarketplaceAnnualReportService::class)->monthDetail(2024, 2, ['store_id' => $store->id])['days'];
        $day = collect($days)->keyBy('date')['2024-02-15'];
        $this->assertSame(246420.0, $day['ads']);
        $this->assertFalse($day['ads_complete']);
        $this->assertTrue($day['ads_estimated']);
    }

    public function test_daily_profit_estimates_zero_and_unsettled_payouts_using_this_months_settled_fees(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create(['channel_id' => $channel->id, 'code' => 'PENDING', 'name' => 'Pending', 'status' => 'active', 'is_active' => true]);
        foreach ([
            ['OLD', '2024-01-15', 50000, 50000, 0],
            ['PAID', '2024-02-20', 100000, 80000, 15000],
            ['ZERO', '2024-02-15', 100000, 0, 0],
            ['PENDING', '2024-02-15', 100000, null, 0],
        ] as [$id, $date, $sales, $payout, $fee]) {
            $order = MarketplaceOrder::create([
                'store_id' => $store->id, 'external_order_id' => $id, 'channel_order_id' => $id,
                'order_status' => 'COMPLETED', 'status' => 'completed', 'total_amount' => $sales,
                'total_paid_customer' => $sales, 'subtotal_items' => $sales,
                'ordered_at' => $date.' 10:00:00', 'order_date' => $date.' 10:00:00', 'raw_json' => [],
            ]);
            MarketplaceOrderItem::create([
                'marketplace_order_id' => $order->id, 'order_id' => $order->id,
                'item_name' => 'Produk', 'qty' => 1, 'hpp_snapshot' => 40000, 'data_status' => 'valid',
            ]);
            if ($payout !== null) {
                MarketplaceOrderSettlement::create([
                    'store_id' => $store->id, 'order_id' => $order->id, 'channel_order_id' => $id,
                    'buyer_payment_amount' => $sales, 'final_income' => $payout, 'commission_fee' => $fee,
                    'settlement_time' => $date.' 12:00:00',
                ]);
            }
        }
        \Illuminate\Support\Facades\DB::table('marketplace_ads_dailies')->insert([
            'store_id' => $store->id, 'date' => '2024-02-15', 'spend' => 10000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $days = collect(app(MarketplaceAnnualReportService::class)->monthDetail(2024, 2, ['store_id' => $store->id])['days'])->keyBy('date');
        // February's settled fee is 15%. Both pending orders use that rate.
        $this->assertEquals(170000, $days['2024-02-15']['payout_estimated']);
        $this->assertEquals(78900, $days['2024-02-15']['profit']);
        $this->assertEquals(39.45, $days['2024-02-15']['margin_after_ads']);
        $this->assertTrue($days['2024-02-15']['profit_estimated']);
    }

    public function test_export_returns_an_excel_workbook(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'employee_code' => 'ANNUAL-EXPORT']);
        $rows = array_map(fn ($month) => [
            'month' => $month, 'status' => 'complete',
            'current' => ['gmv' => 100, 'orders' => 2, 'payout' => 80, 'fees' => 20, 'net_sales' => 100,
                'cogs' => 40, 'gross_profit' => 30, 'ads' => 20, 'profit' => 10],
            'previous' => ['gmv' => 50, 'orders' => 1, 'payout' => 40, 'fees' => 10, 'profit' => 5],
        ], range(1, 12));
        $response = $this->actingAs($user)->post('/api/marketplace/analytics-annual-export', [
            'year' => now()->year, 'rows' => json_encode($rows),
        ]);
        $response->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $content = $response->streamedContent();
        $this->assertStringStartsWith('PK', $content);
        $file = tempnam(sys_get_temp_dir(), 'annual-test-');
        try {
            file_put_contents($file, $content);
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($file);
            $sheet = $book->getActiveSheet();
            $this->assertEquals(20, $sheet->getCell('G2')->getValue());
            $this->assertEquals(40, $sheet->getCell('H2')->getValue());
            $this->assertEquals(30, $sheet->getCell('J2')->getValue());
            $this->assertEquals(10, $sheet->getCell('M2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }
}
