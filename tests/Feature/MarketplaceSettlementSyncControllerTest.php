<?php

namespace Tests\Feature;

use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\MarketplaceFinanceController;
use App\Models\Channel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderIncomeEstimate;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Models\MarketplaceSyncLog;
use App\Models\Store;
use App\Models\User;
use App\Services\Channels\Shopee\ShopeeChannel;
use App\Services\MarketplaceSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\TestCase;

class MarketplaceSettlementSyncControllerTest extends TestCase
{
    use RefreshDatabase;

    private Channel $shopee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shopee = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $this->withoutMiddleware();
    }

    private function createStore(): Store
    {
        $store = Store::create([
            'channel_id' => $this->shopee->id,
            'code' => 'S-'.rand(1000, 9999),
            'name' => 'Test Store',
            'status' => 'active',
            'is_active' => true,
            'external_shop_id' => 'EXT-'.rand(100000, 999999),
            'credentials' => ['access_token' => 'dummy-token'],
            'token_expires_at' => now()->addDay(),
        ]);

        $this->mirrorLegacyMarketplaceStore($store);

        return $store;
    }

    private function mirrorLegacyMarketplaceStore(Store $store): void
    {
        $channelId = DB::table('marketplace_channels')->where('code', $this->shopee->code)->value('id');

        if (! $channelId) {
            $channelId = DB::table('marketplace_channels')->insertGetId([
                'code' => $this->shopee->code,
                'name' => $this->shopee->name,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('marketplace_stores')->updateOrInsert(
            ['id' => $store->id],
            [
                'channel_id' => $channelId,
                'external_store_id' => $store->external_shop_id,
                'name' => $store->name,
                'short_code' => 'MKT-'.$store->id,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function test_backfill_tiga_bulan_meneruskan_range_ke_service()
    {
        Carbon::setTestNow(Carbon::parse('2026-07-28 10:00:00', config('app.timezone')));
        $store = $this->createStore();

        $expectedFrom = now()->subMonthsNoOverflow(3)->startOfDay()->timestamp;
        $expectedTo = now()->endOfDay()->timestamp;

        $this->mock(MarketplaceSyncService::class, function (MockInterface $mock) use ($store, $expectedFrom, $expectedTo) {
            $mock->shouldReceive('syncSettlementsBackfill')
                ->once()
                ->withArgs(function ($argStore, $timeFrom, $timeTo) use ($store, $expectedFrom, $expectedTo) {
                    return $argStore->id === $store->id
                        && $timeFrom === $expectedFrom
                        && $timeTo === $expectedTo;
                })
                ->andReturn([
                    'found' => 12,
                    'processed' => 12,
                    'synced' => 12,
                    'new' => 12,
                    'updated' => 0,
                    'skipped' => 0,
                    'errors' => 0,
                    'batches' => 1,
                    'last_processed_id' => 12,
                    'failed_order_ids' => [],
                    'message' => 'ok',
                    'status' => 'success',
                ]);
        });

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements', 'POST', [
            'backfill_months' => 3,
        ]);

        $response = app(MarketplaceController::class)->syncSettlements($request, $store);

        $this->assertSame(200, $response->getStatusCode());

        $payload = $response->getData(true);

        $this->assertSame('backfill', $payload['mode']);
        $this->assertSame(3, $payload['backfill_months']);
        $this->assertSame(12, $payload['synced']);
        $this->assertSame(1, $payload['batches']);
    }

    public function test_backfill_months_di_luar_batas_ditolak()
    {
        $store = $this->createStore();

        $this->mock(MarketplaceSyncService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('syncSettlementsBackfill');
            $mock->shouldNotReceive('syncSettlements');
        });

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements', 'POST', [
            'backfill_months' => 4,
        ]);

        $response = app(MarketplaceController::class)->syncSettlements($request, $store);

        $this->assertSame(422, $response->getStatusCode());

        $payload = $response->getData(true);
        $this->assertSame('backfill_months hanya boleh 1, 2, atau 3.', $payload['message']);
    }

    public function test_owner_bisa_menghapus_semua_data_settlement()
    {
        $owner = User::factory()->create(['role' => 'owner', 'employee_code' => 'OWN']);
        $store = $this->createStore();
        MarketplaceOrderSettlement::create(['channel_order_id' => 'SN-001']);
        MarketplaceOrderSettlement::create(['channel_order_id' => 'SN-002']);
        MarketplaceSyncLog::create([
            'store_id' => $store->id,
            'action' => 'sync_settlements',
            'status' => 'success',
            'message' => 'Settlement log',
            'payload' => ['found' => 2],
        ]);
        MarketplaceSyncLog::create([
            'store_id' => $store->id,
            'action' => 'sync_orders',
            'status' => 'success',
            'message' => 'Order log',
            'payload' => ['found' => 2],
        ]);
        MarketplaceOrder::create([
            'store_id' => $store->id,
            'channel_order_id' => 'ORD-001',
            'external_order_id' => 'ORD-001',
            'order_date' => now(),
            'status' => 'completed',
            'order_status' => 'COMPLETED',
            'buyer_username' => 'test-buyer',
            'payment_method' => 'COD',
            'shipping_carrier' => 'J&T',
            'total_amount' => 10000,
            'currency' => 'IDR',
            'ordered_at' => now(),
            'synced_at' => now(),
            'raw_json' => [],
            'settlement_sync_error_code' => 'order_not_found',
            'settlement_sync_failed_at' => now(),
        ]);
        Cache::put('marketplace:settlement_sync_progress:'.$store->id, [
            'status' => 'queued',
            'percent' => 2,
            'label' => 'Settlement sync untuk Greatfit.id sedang antre…',
            'store_id' => $store->id,
            'store_name' => $store->name,
        ], 1800);

        $this->actingAs($owner)
            ->postJson('/api/marketplace/settlements/purge', [
                'confirm' => 'HAPUS SEMUA SETTLEMENT',
            ])
            ->assertOk()
            ->assertJsonPath('deleted', 2);

        $this->assertSame(0, MarketplaceOrderSettlement::count());
        $this->assertNull(Cache::get('marketplace:settlement_sync_progress:'.$store->id));
        $this->assertSame(0, MarketplaceSyncLog::where('action', 'sync_settlements')->count());
        $this->assertSame(1, MarketplaceSyncLog::where('action', 'sync_orders')->count());
        $this->assertNull(\DB::table('marketplace_orders')->where('channel_order_id', 'ORD-001')->value('settlement_sync_error_code'));
        $this->assertNull(\DB::table('marketplace_orders')->where('channel_order_id', 'ORD-001')->value('settlement_sync_failed_at'));
    }

    public function test_owner_bisa_menghapus_semua_data_marketplace_untuk_toko_ini_tanpa_menghapus_order_utama()
    {
        $owner = User::factory()->create(['role' => 'owner', 'employee_code' => 'OWN']);
        $store = $this->createStore();
        $otherStore = $this->createStore();

        MarketplaceSyncLog::create([
            'store_id' => $store->id,
            'action' => 'sync_orders',
            'status' => 'success',
            'message' => 'Protected order log',
            'payload' => ['keep' => true],
        ]);
        MarketplaceSyncLog::create([
            'store_id' => $store->id,
            'action' => 'sync_finance',
            'status' => 'success',
            'message' => 'Protected finance log',
            'payload' => ['keep' => true],
        ]);
        MarketplaceSyncLog::create([
            'store_id' => $store->id,
            'action' => 'sync_settlements',
            'status' => 'success',
            'message' => 'Delete me',
            'payload' => ['keep' => false],
        ]);
        MarketplaceSyncLog::create([
            'store_id' => $otherStore->id,
            'action' => 'sync_ads',
            'status' => 'success',
            'message' => 'Other store must stay',
            'payload' => [],
        ]);

        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-ORDER-001',
            'channel_order_id' => 'ORDER-001',
            'order_date' => now(),
            'order_status' => 'COMPLETED',
            'ordered_at' => now(),
            'buyer_username' => 'buyer-a',
            'payment_method' => 'COD',
            'shipping_carrier' => 'J&T',
            'total_amount' => 150000,
            'currency' => 'IDR',
            'synced_at' => now(),
            'raw_json' => [],
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $otherStore->id,
            'channel_order_id' => 'ORDER-OTHER',
        ]);

        DB::table('marketplace_order_items')->insert([
            'order_id' => $order->id,
            'line_no' => 1,
            'external_item_id' => 'ITEM-1',
            'external_sku' => 'SKU-1',
            'qty' => 2,
            'price_original' => 50000,
            'price_after_discount' => 45000,
            'line_discount' => 5000,
            'line_gross_amount' => 100000,
            'line_net_amount' => 90000,
            'hpp_unit_snapshot' => 20000,
            'hpp_total_snapshot' => 40000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('order_fulfillments')->insert([
            'marketplace_order_id' => $order->id,
            'status' => 'confirmed',
            'notes' => 'Keep order, delete fulfillment',
            'confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $conversationId = DB::table('marketplace_conversations')->insertGetId([
            'store_id' => $store->id,
            'conversation_id' => 'CONV-001',
            'buyer_username' => 'buyer-a',
            'last_message_type' => 'text',
            'last_message_text' => 'Halo',
            'last_message_at' => now(),
            'unread_count' => 1,
            'is_answered' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_chat_messages')->insert([
            'marketplace_conversation_id' => $conversationId,
            'store_id' => $store->id,
            'external_message_id' => 'MSG-001',
            'from_role' => 'buyer',
            'message_type' => 'text',
            'text' => 'Halo',
            'sent_at' => now(),
            'is_read' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $returnId = DB::table('marketplace_returns')->insertGetId([
            'store_id' => $store->id,
            'return_sn' => 'RET-001',
            'order_sn' => 'ORDER-001',
            'status' => 'RETURNED',
            'reason' => 'Damaged',
            'amount_before_discount' => 50000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_return_items')->insert([
            'marketplace_return_id' => $returnId,
            'item_name' => 'Item A',
            'variation_name' => 'Default',
            'return_item_quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_bookings')->insert([
            'store_id' => $store->id,
            'booking_sn' => 'BOOK-001',
            'order_sn' => 'ORDER-001',
            'booking_status' => 'PENDING',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = DB::table('marketplace_products')->insertGetId([
            'store_id' => $store->id,
            'item_id' => 'ITEM-001',
            'item_name' => 'Product A',
            'item_sku' => 'SKU-001',
            'item_status' => 'NORMAL',
            'stock_total' => 10,
            'has_model' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_product_models')->insert([
            'marketplace_product_id' => $productId,
            'model_id' => 'MODEL-001',
            'model_name' => 'Default',
            'stock' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_product_dailies')->insert([
            'store_id' => $store->id,
            'marketplace_product_id' => $productId,
            'date' => now()->toDateString(),
            'item_status' => 'NORMAL',
            'stock_total' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $campaignId = DB::table('marketplace_ad_campaigns')->insertGetId([
            'store_id' => $store->id,
            'channel_campaign_id' => 'CAMP-001',
            'campaign_name' => 'Campaign A',
            'campaign_type' => 'SEARCH_ADS',
            'status' => 'ONGOING',
            'spend' => 15000,
            'impressions' => 100,
            'clicks' => 5,
            'gmv' => 50000,
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_ads_campaign_items')->insert([
            'campaign_id' => $campaignId,
            'channel_item_id' => 'ITEM-001',
            'product_name' => 'Product A',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_ad_campaign_dailies')->insert([
            'store_id' => $store->id,
            'channel_campaign_id' => 'CAMP-001',
            'date' => now()->toDateString(),
            'ad_type' => 'product',
            'impressions' => 100,
            'clicks' => 5,
            'expense' => 15000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_ads_dailies')->insert([
            'store_id' => $store->id,
            'date' => now()->toDateString(),
            'impressions' => 100,
            'clicks' => 5,
            'spend' => 15000,
            'orders' => 1,
            'gmv' => 50000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_ads_balance_logs')->insert([
            'store_id' => $store->id,
            'balance' => 250000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_ads_item_dailies')->insert([
            'store_id' => $store->id,
            'channel_campaign_id' => 'CAMP-001',
            'channel_item_id' => 'ITEM-001',
            'date' => now()->toDateString(),
            'impressions' => 50,
            'clicks' => 2,
            'expense' => 7000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_ads_hourly_performances')->insert([
            'store_id' => $store->id,
            'campaign_id' => $campaignId,
            'channel_campaign_id' => 'CAMP-001',
            'performance_date' => now()->toDateString(),
            'performance_hour' => 10,
            'impression' => 50,
            'clicks' => 2,
            'expense' => 7000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_ads_sync_runs')->insert([
            'store_id' => $store->id,
            'sync_type' => 'campaign',
            'status' => 'success',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_ads_settings')->insert([
            'store_id' => $store->id,
            'target_roas' => 2.5,
            'notes' => 'Test settings',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_boost_schedules')->insert([
            'store_id' => $store->id,
            'marketplace_product_id' => $productId,
            'boost_time' => '08:00:00',
            'priority' => 1,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_boost_pool')->insert([
            'store_id' => $store->id,
            'marketplace_product_id' => $productId,
            'is_active' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('marketplace_boost_logs')->insert([
            'store_id' => $store->id,
            'marketplace_product_id' => $productId,
            'source' => 'manual',
            'success' => true,
            'boosted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('mp_incomes')->insert([
            'store_id' => $store->id,
            'channel' => 'shopee',
            'platform_order_id' => 'ORDER-001',
            'net_payout_actual' => 100000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Cache::put('marketplace:settlement_sync_progress:'.$store->id, [
            'status' => 'queued',
            'percent' => 2,
            'label' => 'Settlement sync untuk '.$store->name.' sedang antre…',
            'store_id' => $store->id,
            'store_name' => $store->name,
        ], 1800);

        Cache::put('marketplace:sync_progress:'.$store->id, [
            'status' => 'running',
            'percent' => 42,
            'label' => 'Sync orders berjalan…',
            'store_id' => $store->id,
            'store_name' => $store->name,
        ], 1800);

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/purge-marketplace-data', 'POST', [
            'confirm' => 'HAPUS SEMUA DATA MARKETPLACE',
        ]);
        $request->setUserResolver(fn () => $owner);

        $response = app(MarketplaceController::class)->purgeMarketplaceData($request, $store);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame($store->id, $payload['store_id'] ?? null);
        $this->assertSame(1, $payload['deleted']['settlements'] ?? null);
        $this->assertSame(1, $payload['deleted']['sync_logs'] ?? null);
        $this->assertSame(1, $payload['deleted']['order_items'] ?? null);
        $this->assertSame(1, $payload['deleted']['fulfillments'] ?? null);
        $this->assertSame(1, $payload['deleted']['products'] ?? null);
        $this->assertSame(1, $payload['deleted']['ad_campaigns'] ?? null);
        $this->assertSame(1, $payload['deleted']['boost_logs'] ?? null);
        $this->assertSame(1, $payload['deleted']['mp_incomes'] ?? null);

        $this->assertSame(1, MarketplaceOrder::count(), 'Order utama harus tetap ada.');
        $this->assertSame(0, DB::table('marketplace_order_items')->count());
        $this->assertSame(0, DB::table('order_fulfillments')->count());
        $this->assertSame(0, MarketplaceOrderSettlement::where('store_id', $store->id)->count());
        $this->assertSame(0, MarketplaceSyncLog::where('store_id', $store->id)->whereNotIn('action', ['sync_orders', 'sync_finance'])->count());
        $this->assertSame(2, MarketplaceSyncLog::where('store_id', $store->id)->whereIn('action', ['sync_orders', 'sync_finance'])->count());
        $this->assertSame(1, MarketplaceSyncLog::where('store_id', $otherStore->id)->count());
        $this->assertSame(0, DB::table('marketplace_chat_messages')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_conversations')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_returns')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_return_items')->count());
        $this->assertSame(0, DB::table('marketplace_bookings')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_products')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_product_models')->count());
        $this->assertSame(0, DB::table('marketplace_product_dailies')->count());
        $this->assertSame(0, DB::table('marketplace_ads_dailies')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_ads_balance_logs')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_ads_item_dailies')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_ads_hourly_performances')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_ads_sync_runs')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_ads_settings')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_ad_campaigns')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_ads_campaign_items')->count());
        $this->assertSame(0, DB::table('marketplace_ad_campaign_dailies')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_boost_schedules')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_boost_pool')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('marketplace_boost_logs')->where('store_id', $store->id)->count());
        $this->assertSame(0, DB::table('mp_incomes')->where('store_id', $store->id)->count());
        $this->assertNull(Cache::get('marketplace:settlement_sync_progress:'.$store->id));
        $this->assertNull(Cache::get('marketplace:sync_progress:'.$store->id));
        $this->assertSame(1, MarketplaceOrderSettlement::where('store_id', $otherStore->id)->count());
    }

    public function test_non_owner_tidak_bisa_menghapus_data_settlement()
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM']);

        MarketplaceOrderSettlement::create(['channel_order_id' => 'SN-003']);
        MarketplaceOrderSettlement::create(['channel_order_id' => 'SN-004']);

        $this->actingAs($admin)
            ->postJson('/api/marketplace/settlements/purge', [
                'confirm' => 'HAPUS SEMUA SETTLEMENT',
            ])
            ->assertStatus(403);

        $this->assertSame(2, MarketplaceOrderSettlement::count());
    }

    public function test_halaman_rincian_penghasilan_bisa_dibuka()
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM-DETAIL']);

        $this->actingAs($admin)
            ->get(route('marketplace.income-detail'))
            ->assertStatus(200)
            ->assertSee('Rincian Penghasilan')
            ->assertSee('Tgl Order')
            ->assertSee('Tgl Cair')
            ->assertSee('Perbarui Estimasi')
            ->assertSee('ESTIMASI BELUM TERSEDIA')
            ->assertSee('Komisi Affiliate')
            ->assertSee('Rincian');
    }

    public function test_halaman_settlement_menampilkan_pemisahan_dana_final_dan_estimasi(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM-SETTLEMENT-UI']);

        $this->actingAs($admin)
            ->get(route('marketplace.settlement'))
            ->assertOk()
            ->assertSee('Dana Cair (Final)')
            ->assertSee('Perbarui Estimasi')
            ->assertSee('Auto-sync aktif')
            ->assertSee('Lihat detail')
            ->assertSee('ESTIMASI BELUM TERSEDIA')
            ->assertSee('Rincian tersedia setelah settlement.')
            ->assertSee('Biaya Platform')
            ->assertSee('Biaya Administrasi')
            ->assertSee('Biaya Layanan')
            ->assertDontSee('Biaya ongkir')
            ->assertDontSee('Ongkir balik')
            ->assertDontSee('Selisih Ongkir')
            ->assertDontSee('Biaya logistik')
            ->assertSee("params.append('include_meta', 0)", false)
            ->assertSee("params.set('summary_only', '1')", false)
            ->assertSee('function fmtSettlementDate(value)', false)
            ->assertDontSee('function fmtDate(value)', false)
            ->assertSee('Menghitung ringkasan…');
    }

    public function test_detail_order_menampilkan_estimasi_bila_income_belum_ada()
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM-ORDER']);
        $store = $this->createStore();

        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'channel_order_id' => 'ORDER-EST-001',
            'external_order_id' => 'ORDER-EST-001',
            'order_status' => 'READY_TO_SHIP',
            'status' => 'new',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 112000,
            'voucher_discount' => 5000,
            'other_discount' => 0,
            'platform_fee_total' => 0,
            'net_payout_estimated' => 0,
            'raw_json' => [],
        ]);

        $this->actingAs($admin)
            ->get(route('marketplace.orders.show', $order))
            ->assertStatus(200)
            ->assertSee('Estimasi Penghasilan Akhir')
            ->assertSee('Berdasarkan rata-rata fee historis toko ini')
            ->assertSee('Estimasi Fee Marketplace');
    }

    public function test_detail_order_menampilkan_rincian_fee_platform_dinamis()
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM-FEE']);
        $store = $this->createStore();

        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'channel_order_id' => 'ORDER-FEE-001',
            'external_order_id' => 'ORDER-FEE-001',
            'order_status' => 'COMPLETED',
            'status' => 'completed',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 112000,
            'voucher_discount' => 5000,
            'other_discount' => 0,
            'platform_fee_total' => 0,
            'net_payout_estimated' => 0,
            'payment_method' => 'COD',
            'shipping_carrier' => 'J&T',
            'total_amount' => 112000,
            'currency' => 'IDR',
            'synced_at' => now(),
            'raw_json' => [],
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'commission_fee' => 8081,
            'service_fee' => 9306,
            'transaction_fee' => 0,
            'affiliate_fee' => 0,
            'seller_voucher' => 0,
            'seller_coin_cash_back' => 0,
            'actual_shipping_fee' => 0,
            'shipping_fee_subsidy' => 0,
            'reverse_shipping_fee' => 0,
            'shipping_insurance_fee' => 0,
            'activity_fee' => 4754,
            'drc_adjustable_refund' => 0,
            'escrow_tax' => 0,
            'ad_cost' => 0,
            'final_income' => 0,
            'raw_json' => [
                'commission_fee' => 8081,
                'service_fee' => 9306,
                'seller_order_processing_fee' => 1250,
                'order_ams_commission_fee' => 4754,
            ],
        ]);

        $html = view('marketplace.orders.show', [
            'order' => $order->load(['store.channel', 'settlement']),
            'estimatedFeeRatio' => 0.15,
            'estimatedFeePct' => 15,
        ])->render();

        $this->assertStringContainsString('Rincian Biaya Marketplace', $html);
        $this->assertStringContainsString('Biaya Administrasi', $html);
        $this->assertStringContainsString('Biaya Layanan', $html);
        $this->assertStringContainsString('Biaya Proses Pesanan', $html);
        $this->assertStringContainsString('Biaya Komisi AMS', $html);
        $this->assertStringContainsString('Rp8.081', $html);
        $this->assertStringContainsString('Rp9.306', $html);
        $this->assertStringContainsString('Rp1.250', $html);
        $this->assertStringContainsString('Rp4.754', $html);
    }

    public function test_detail_order_menampilkan_voucher_platform_dan_toko_dari_field_spesifik()
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM-VOUCHER']);
        $store = $this->createStore();

        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'channel_order_id' => 'ORDER-VOUCHER-001',
            'external_order_id' => 'ORDER-VOUCHER-001',
            'order_status' => 'COMPLETED',
            'status' => 'completed',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 97950,
            'total_paid_customer' => 79872,
            'voucher_discount' => 99999,
            'other_discount' => 99999,
            'platform_fee_total' => 2000,
            'net_payout_estimated' => 0,
            'payment_method' => 'COD',
            'shipping_carrier' => 'J&T',
            'total_amount' => 79872,
            'currency' => 'IDR',
            'synced_at' => now(),
            'raw_json' => [
                'order_sn' => 'ORDER-VOUCHER-001',
                'income_details' => [
                    'buyer_total_amount' => 79872,
                    'voucher_from_shopee' => 4099,
                    'voucher_from_seller' => 15979,
                    'buyer_paid_shipping_fee' => 0,
                    'buyer_transaction_fee' => 2000,
                    'coin' => 0,
                    'order_discounted_price' => 97950,
                ],
            ],
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'seller_voucher' => 15979,
            'buyer_payment_amount' => 79872,
            'commission_fee' => 0,
            'service_fee' => 0,
            'transaction_fee' => 0,
            'affiliate_fee' => 0,
            'seller_coin_cash_back' => 0,
            'actual_shipping_fee' => 0,
            'shipping_fee_subsidy' => 0,
            'reverse_shipping_fee' => 0,
            'shipping_insurance_fee' => 0,
            'activity_fee' => 0,
            'drc_adjustable_refund' => 0,
            'escrow_tax' => 0,
            'ad_cost' => 0,
            'final_income' => 0,
            'raw_json' => [
                'voucher_from_seller' => 15979,
            ],
        ]);

        $html = view('marketplace.orders.show', [
            'order' => $order->load(['store.channel', 'settlement']),
            'estimatedFeeRatio' => 0.15,
            'estimatedFeePct' => 15,
        ])->render();

        $this->assertStringContainsString('Voucher Platform', $html);
        $this->assertStringContainsString('Rp4.099', $html);
        $this->assertStringContainsString('Voucher Toko', $html);
        $this->assertStringContainsString('Rp15.979', $html);
        $this->assertStringContainsString('Total Pembayaran Pembeli', $html);
        $this->assertStringContainsString('Rp79.872', $html);
    }

    public function test_background_sync_seeds_progress_cache_and_returns_queued()
    {
        $store = $this->createStore();

        Artisan::shouldReceive('queue')
            ->once()
            ->andReturn(new class
            {
                public function onConnection($connection)
                {
                    return $this;
                }

                public function onQueue($queue)
                {
                    return $this;
                }
            });

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements-background', 'POST');

        $response = app(MarketplaceController::class)->syncSettlementsBackground($request, $store);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame('queued', $payload['status']);
        $this->assertSame('regular', $payload['mode']);

        $progress = Cache::get('marketplace:settlement_sync_progress:'.$store->id);
        $this->assertSame('queued', $progress['status'] ?? null);
        $this->assertSame('regular', $progress['mode'] ?? null);
    }

    public function test_background_sync_menolak_run_ganda_sebelum_membuat_job_baru()
    {
        $store = $this->createStore();
        Cache::put('marketplace:settlement_sync_active:'.$store->id, [
            'run_id' => 'existing-run',
            'store_id' => $store->id,
        ], 3600);

        Artisan::shouldReceive('queue')->never();

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements-background', 'POST');
        $response = app(MarketplaceController::class)->syncSettlementsBackground($request, $store);

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('SETTLEMENT_SYNC_BUSY', $response->getData(true)['code']);
    }

    public function test_settlement_sync_mendukung_channel_tiktok_finance()
    {
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'TT-'.rand(1000, 9999),
            'name' => 'TikTok Test Store',
            'status' => 'active',
            'is_active' => true,
            'credentials' => ['access_token' => 'dummy-token'],
            'token_expires_at' => now()->addDay(),
        ]);

        Artisan::shouldReceive('queue')
            ->once()
            ->with('marketplace:sync-finance', \Mockery::on(function (array $options) use ($store): bool {
                return ($options['--store_id'] ?? null) === $store->id
                    && ($options['--channel'] ?? null) === 'tiktok'
                    && ($options['--mode'] ?? null) === 'missing';
            }))
            ->andReturn(new class
            {
                public function onConnection($connection)
                {
                    return $this;
                }

                public function onQueue($queue)
                {
                    return $this;
                }
            });

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements-background', 'POST');
        $response = app(MarketplaceController::class)->syncSettlementsBackground($request, $store);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('queued', $response->getData(true)['status']);
        $this->assertSame('queued', Cache::get('marketplace:settlement_sync_progress:'.$store->id)['status'] ?? null);
    }

    public function test_endpoint_sync_tiktok_reguler_dialihkan_ke_queue_background()
    {
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'TT-BLOCKING-'.rand(1000, 9999),
            'name' => 'TikTok Blocking Guard Test',
            'status' => 'active',
            'is_active' => true,
            'credentials' => ['access_token' => 'dummy-token'],
            'token_expires_at' => now()->addDay(),
        ]);

        Artisan::shouldReceive('queue')
            ->once()
            ->with('marketplace:sync-finance', \Mockery::on(function (array $options) use ($store): bool {
                return ($options['--store_id'] ?? null) === $store->id
                    && ($options['--channel'] ?? null) === 'tiktok'
                    && ($options['--mode'] ?? null) === 'missing';
            }))
            ->andReturn(new class
            {
                public function onConnection($connection)
                {
                    return $this;
                }

                public function onQueue($queue)
                {
                    return $this;
                }
            });

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements', 'POST');
        $response = app(MarketplaceController::class)->syncSettlements($request, $store);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('queued', $response->getData(true)['status']);
        $this->assertSame('regular', $response->getData(true)['mode']);
    }

    public function test_backfill_tiktok_finance_menggunakan_mode_full()
    {
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'TT-BF-'.rand(1000, 9999),
            'name' => 'TikTok Backfill Test',
            'status' => 'active',
            'is_active' => true,
            'credentials' => ['access_token' => 'dummy-token'],
            'token_expires_at' => now()->addDay(),
        ]);

        Artisan::shouldReceive('queue')
            ->once()
            ->with('marketplace:sync-finance', \Mockery::on(function (array $options) use ($store): bool {
                return ($options['--store_id'] ?? null) === $store->id
                    && ($options['--channel'] ?? null) === 'tiktok'
                    && ($options['--mode'] ?? null) === 'full'
                    && isset($options['--from'], $options['--to']);
            }))
            ->andReturn(new class
            {
                public function onConnection($connection)
                {
                    return $this;
                }

                public function onQueue($queue)
                {
                    return $this;
                }
            });

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements-background', 'POST', [
            'backfill_months' => 3,
        ]);
        $response = app(MarketplaceController::class)->syncSettlementsBackground($request, $store);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('backfill', $response->getData(true)['mode']);
    }

    public function test_settlement_sync_menolak_toko_nonaktif_sebelum_membuat_progress()
    {
        $store = $this->createStore();
        $store->update(['is_active' => false]);

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements-background', 'POST');
        $response = app(MarketplaceController::class)->syncSettlementsBackground($request, $store->fresh());

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('STORE_INACTIVE', $response->getData(true)['code']);
        $this->assertNull(Cache::get('marketplace:settlement_sync_progress:'.$store->id));
    }

    public function test_sync_settlement_reguler_menyimpan_status_terminal_di_progress()
    {
        $store = $this->createStore();

        $this->mock(MarketplaceSyncService::class, function (MockInterface $mock) {
            $mock->shouldReceive('syncSettlements')
                ->once()
                ->andReturn([
                    'found' => 1,
                    'processed' => 1,
                    'synced' => 0,
                    'new' => 0,
                    'updated' => 0,
                    'skipped' => 1,
                    'errors' => 0,
                    'last_processed_id' => 1,
                    'failed_order_ids' => [],
                    'message' => 'skipped',
                ]);
        });

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements', 'POST');
        $response = app(MarketplaceController::class)->syncSettlements($request, $store);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('warn', Cache::get('marketplace:settlement_sync_progress:'.$store->id)['status']);
    }

    public function test_riwayat_settlement_hanya_mengembalikan_log_toko_yang_diminta()
    {
        $store = $this->createStore();
        $otherStore = $this->createStore();

        MarketplaceSyncLog::create([
            'store_id' => $store->id,
            'action' => 'sync_settlements',
            'status' => 'success',
            'message' => 'Store A',
            'payload' => [],
        ]);
        MarketplaceSyncLog::create([
            'store_id' => $otherStore->id,
            'action' => 'sync_settlements',
            'status' => 'success',
            'message' => 'Store B',
            'payload' => [],
        ]);

        $request = Request::create('/api/marketplace/sync-logs', 'GET', [
            'action' => 'sync_settlements',
            'store_id' => $store->id,
        ]);
        $response = app(MarketplaceController::class)->syncLogs($request);

        $payload = $response->getData(true);
        $this->assertCount(1, $payload);
        $this->assertSame('Store A', $payload[0]['message']);

        $emptyRequest = Request::create('/api/marketplace/sync-logs', 'GET', [
            'action' => 'sync_settlements',
        ]);
        $this->assertSame([], app(MarketplaceController::class)->syncLogs($emptyRequest)->getData(true));

        $allRequest = Request::create('/api/marketplace/sync-logs', 'GET', [
            'action' => 'sync_settlements',
            'all' => '1',
        ]);
        $allPayload = app(MarketplaceController::class)->syncLogs($allRequest)->getData(true);
        $this->assertCount(2, $allPayload);
    }

    public function test_backfill_settlement_background_menggunakan_mode_backfill()
    {
        $store = $this->createStore();

        Artisan::shouldReceive('queue')
            ->once()
            ->andReturn(new class
            {
                public function onConnection($connection)
                {
                    return $this;
                }

                public function onQueue($queue)
                {
                    return $this;
                }
            });

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements-background', 'POST', [
            'backfill_months' => 2,
        ]);

        $response = app(MarketplaceController::class)->syncSettlementsBackground($request, $store);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame('queued', $payload['status']);
        $this->assertSame('backfill', $payload['mode']);
        $this->assertSame('marketplace:settlement_sync_progress:'.$store->id, $payload['progress_key'] ?? null);

        $progress = Cache::get('marketplace:settlement_sync_progress:'.$store->id);
        $this->assertSame('queued', $progress['status'] ?? null);
        $this->assertSame('backfill', $progress['mode'] ?? null);
        $this->assertSame(2, $progress['backfill_months'] ?? null);
    }

    public function test_background_sync_tidak_memaksa_refresh_token_di_request_path()
    {
        $store = $this->createStore();
        $store->update([
            'token_expires_at' => now()->subMinute(),
        ]);

        $shopee = \Mockery::mock(ShopeeChannel::class);
        $shopee->shouldNotReceive('refreshToken');
        app()->instance(ShopeeChannel::class, $shopee);

        Artisan::shouldReceive('queue')
            ->once()
            ->andReturn(new class
            {
                public function onConnection($connection)
                {
                    return $this;
                }

                public function onQueue($queue)
                {
                    return $this;
                }
            });

        $request = Request::create('/api/marketplace/stores/'.$store->id.'/sync-settlements-background', 'POST');

        $response = app(MarketplaceController::class)->syncSettlementsBackground($request, $store);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame('queued', $payload['status']);
    }

    public function test_settlement_progress_endpoint_returns_cached_state()
    {
        $store = $this->createStore();

        Cache::put('marketplace:settlement_sync_progress:'.$store->id, [
            'status' => 'running',
            'percent' => 42,
            'label' => 'Memproses settlement 42%',
            'store_id' => $store->id,
            'store_name' => $store->name,
        ], 1800);

        $response = app(MarketplaceController::class)->syncSettlementsProgress($store);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame('running', $payload['status']);
        $this->assertSame(42, $payload['percent']);
    }

    public function test_settlements_endpoint_mengembalikan_persentase_fee()
    {
        $store = $this->createStore();

        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-FEE-PCT',
            'channel_order_id' => 'ORDER-FEE-PCT',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 100000,
            'commission_fee' => 5000,
            'service_fee' => 6000,
            'transaction_fee' => 3500,
            'affiliate_fee' => 425,
            'seller_voucher' => 10000,
            'seller_coin_cash_back' => 0,
            'actual_shipping_fee' => 0,
            'shipping_fee_subsidy' => 0,
            'reverse_shipping_fee' => 0,
            'shipping_insurance_fee' => 1200,
            'activity_fee' => 300,
            'drc_adjustable_refund' => 0,
            'escrow_tax' => 0,
            'ad_cost' => 0,
            'final_income' => 83675,
            'synced_at' => now(),
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'page' => 1,
            'per_page' => 50,
        ]);

        $response = app(MarketplaceController::class)->settlements($request);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);

        $this->assertEquals(15225.0, (float) $payload['paginator']['data'][0]['fee_total']);
        $this->assertEquals(90000.0, (float) $payload['paginator']['data'][0]['gross_after_voucher']);
        $this->assertEquals(16.9, (float) $payload['paginator']['data'][0]['fee_percent']);
        $this->assertEquals(16.9, (float) $payload['meta']['kpi_fee_pct']);

        $listOnly = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            [
                'store_id' => $store->id,
                'page' => 1,
                'per_page' => 50,
                'include_meta' => 0,
            ],
        ))->getData(true);
        $this->assertCount(1, $listOnly['paginator']['data']);
        $this->assertNull($listOnly['meta']);

        $summaryOnly = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            [
                'store_id' => $store->id,
                'page' => 1,
                'summary_only' => 1,
            ],
        ))->getData(true);
        $this->assertNull($summaryOnly['paginator']);
        $this->assertEquals(16.9, (float) $summaryOnly['meta']['kpi_fee_pct']);
    }

    public function test_order_cancelled_has_zero_gross_and_net_settlement(): void
    {
        $store = $this->createStore();
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-CANCELLED-GROSS',
            'channel_order_id' => 'ORDER-CANCELLED-GROSS',
            'order_status' => 'CANCELLED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 100000,
            'final_income' => 90000,
            'settlement_time' => now(),
            'raw_json' => ['cost_of_goods_sold' => 100000, 'order_selling_price' => 100000],
        ]);

        $payload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            ['store_id' => $store->id, 'page' => 1, 'per_page' => 50],
        ))->getData(true);
        $row = $payload['paginator']['data'][0];

        $this->assertSame(0.0, (float) $row['gross_amount']);
        $this->assertSame(0.0, (float) $row['gross_after_voucher']);
        $this->assertSame(0.0, (float) $row['final_income']);
        $this->assertSame(0.0, (float) $payload['meta']['kpi_gross']);
        $this->assertSame(0.0, (float) $payload['meta']['kpi_net']);
    }

    public function test_tiktok_pending_exposes_unsettled_reason_and_cancelled_marker(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'TTK-PENDING-'.rand(1000, 9999),
            'name' => 'TikTok Pending Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'TT-PENDING-001',
            'channel_order_id' => 'TT-PENDING-001',
            'order_status' => 'CANCELLED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'data_status' => 'incomplete',
            'final_income' => 0,
            'raw_json' => [
                'source' => 'tiktok_finance_202501_order_statement_transactions',
                'sku_transactions' => [],
            ],
        ]);
        MarketplaceOrderIncomeEstimate::create([
            'store_id' => $store->id,
            'marketplace_order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'estimated_escrow_amount' => 0,
            'status_description' => 'ORDER_DELIVERED_AND_AWAITING_SETTLEMENT',
            'synced_at' => now(),
        ]);

        $payload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            ['store_id' => $store->id, 'page' => 1, 'per_page' => 50],
        ))->getData(true);
        $row = $payload['paginator']['data'][0];

        $this->assertSame('ORDER_DELIVERED_AND_AWAITING_SETTLEMENT', $row['finance_pending_reason']);
        $this->assertTrue($row['finance_pending_cancelled']);
        $this->assertFalse($row['is_finance_final']);
    }

    public function test_tiktok_daily_statement_time_is_exposed_as_date_only(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'TTK-DATE-ONLY-'.rand(1000, 9999),
            'name' => 'TikTok Date Only Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'TT-DATE-ONLY-001',
            'channel_order_id' => 'TT-DATE-ONLY-001',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'data_status' => 'complete',
            'final_income' => 90000,
            'settlement_time' => Carbon::create(2026, 10, 27, 7, 0, 0, config('app.timezone')),
            'raw_json' => [
                'source' => 'tiktok_finance_202501_order_statement_transactions',
                'tiktok_statement' => [
                    'payment_status' => 'SETTLED',
                    'statement_time' => 1793059200,
                ],
            ],
        ]);

        $payload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            ['store_id' => $store->id, 'page' => 1, 'per_page' => 50],
        ))->getData(true);
        $row = $payload['paginator']['data'][0];

        $this->assertSame('statement_time', $row['settlement_time_source']);
        $this->assertSame('date', $row['settlement_time_precision']);
        $this->assertStringContainsString(
            'TIKTOK • JAM TIDAK DISEDIAKAN',
            app(MarketplaceFinanceController::class)->settlement()->render(),
        );
    }

    public function test_tiktok_gross_sales_berasal_dari_revenue_breakdown_dan_refund_mengurangi_gross(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'TTK-GROSS-'.rand(1000, 9999),
            'name' => 'TikTok Gross Sales Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'TT-GROSS-001',
            'channel_order_id' => 'TT-GROSS-001',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 99999,
            'total_paid_customer' => 99999,
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 99999,
            'final_income' => 85000,
            'settlement_time' => now(),
            'data_status' => 'complete',
            'raw_json' => [
                'source' => 'tiktok_finance_202501_statement_transactions',
                'revenue_amount' => '85000',
                'sku_transactions' => [
                    [
                        'revenue_breakdown' => [
                            'subtotal_before_discount_amount' => '100000',
                            'seller_discount_amount' => '-17628',
                            'refund_subtotal_before_discount_amount' => '-10000',
                        ],
                        'supplementary_component' => [
                            'platform_discount_amount' => '14506',
                        ],
                    ],
                    [
                        'revenue_breakdown' => [
                            'subtotal_before_discount_amount' => '20000',
                            'refund_subtotal_before_discount_amount' => '0',
                        ],
                    ],
                ],
            ],
        ]);

        $payload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            ['store_id' => $store->id, 'page' => 1, 'per_page' => 50],
        ))->getData(true);
        $row = $payload['paginator']['data'][0] ?? [];

        $this->assertSame(110000.0, (float) ($row['gross_amount'] ?? -1));
        $this->assertSame(85000.0, (float) ($row['net_sales_amount'] ?? -1));
        $this->assertSame('tiktok_finance', $row['gross_sales_source'] ?? null);
        $this->assertSame(17628.0, (float) ($row['tiktok_seller_discount_amount'] ?? -1));
        $this->assertSame(14506.0, (float) ($row['tiktok_platform_discount_amount'] ?? -1));
        $this->assertSame(17628.0, (float) ($row['voucher_toko_total'] ?? -1));
        $this->assertSame(14506.0, (float) ($row['voucher_platform_total'] ?? -1));
        $this->assertSame(32134.0, (float) ($row['voucher_total'] ?? -1));
        $this->assertSame(92372.0, (float) ($row['gross_after_voucher_toko'] ?? -1));
        $this->assertSame(77866.0, (float) ($row['gross_after_voucher'] ?? -1));
        $this->assertSame(110000.0, (float) ($payload['meta']['kpi_gross'] ?? -1));
    }

    public function test_tiktok_voucher_discount_fallback_ke_order_payment_saat_sku_transactions_kosong(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'TTK-VOUCHER-FALLBACK-'.rand(1000, 9999),
            'name' => 'TikTok Voucher Fallback Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'TT-VOUCHER-FALLBACK-001',
            'channel_order_id' => 'TT-VOUCHER-FALLBACK-001',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 224850,
            'total_paid_customer' => 226716,
            'raw_json' => [
                'payment' => [
                    'seller_discount' => '17628',
                    'platform_discount' => '14506',
                ],
            ],
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 226716,
            'final_income' => 166451,
            'settlement_time' => now(),
            'data_status' => 'complete',
            'raw_json' => [
                'source' => 'tiktok_finance_202501_statement_transactions',
                'revenue_amount' => '207222',
                'seller_discount' => 32134,
                'sku_transactions' => [],
            ],
        ]);

        $payload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            ['store_id' => $store->id, 'page' => 1, 'per_page' => 50],
        ))->getData(true);
        $row = $payload['paginator']['data'][0] ?? [];

        $this->assertSame(224850.0, (float) ($row['gross_amount'] ?? -1));
        $this->assertSame(207222.0, (float) ($row['gross_after_voucher_toko'] ?? -1));
        $this->assertSame(192716.0, (float) ($row['gross_after_voucher'] ?? -1));
        $this->assertSame(17628.0, (float) ($row['tiktok_seller_discount_amount'] ?? -1));
        $this->assertSame(14506.0, (float) ($row['tiktok_platform_discount_amount'] ?? -1));
    }

    public function test_tiktok_voucher_discount_fallback_fills_only_missing_side_when_transactions_partial(): void
    {
        $channel = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $channel->id,
            'code' => 'TTK-VOUCHER-PARTIAL-'.rand(1000, 9999),
            'name' => 'TikTok Partial Voucher Store',
            'status' => 'active',
            'is_active' => true,
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'TT-VOUCHER-PARTIAL-001',
            'channel_order_id' => 'TT-VOUCHER-PARTIAL-001',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 94500,
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 94500,
            'final_income' => 80000,
            'settlement_time' => now(),
            'data_status' => 'complete',
            'raw_json' => [
                'source' => 'tiktok_finance_202501_statement_transactions',
                'platform_discount_amount' => '-3000',
                'sku_transactions' => [[
                    'revenue_breakdown' => ['seller_discount_amount' => '-2500'],
                ]],
            ],
        ]);

        $row = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            ['store_id' => $store->id, 'page' => 1, 'per_page' => 50],
        ))->getData(true)['paginator']['data'][0] ?? [];

        $this->assertSame(2500.0, (float) ($row['voucher_toko_total'] ?? -1));
        $this->assertSame(3000.0, (float) ($row['voucher_platform_total'] ?? -1));
        $this->assertSame(5500.0, (float) ($row['voucher_total'] ?? -1));
    }

    public function test_settlements_endpoint_mengembalikan_rincian_potongan_dinamis()
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM-BREAKDOWN']);
        $store = $this->createStore();

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'channel_order_id' => 'ORDER-BD-001',
            'buyer_payment_amount' => 112000,
            'commission_fee' => 8081,
            'service_fee' => 9306,
            'transaction_fee' => 1250,
            'affiliate_fee' => 0,
            'seller_voucher' => 5000,
            'seller_coin_cash_back' => 0,
            'actual_shipping_fee' => 0,
            'shipping_fee_subsidy' => 0,
            'reverse_shipping_fee' => 0,
            'shipping_insurance_fee' => 0,
            'activity_fee' => 4754,
            'drc_adjustable_refund' => 0,
            'escrow_tax' => 0,
            'ad_cost' => 0,
            'final_income' => 0,
            'synced_at' => now(),
            'raw_json' => [
                'seller_order_processing_fee' => 1250,
                'order_ams_commission_fee' => 4754,
                'net_service_fee_info_list' => [
                    'fee_amount' => 2200,
                    'rule_display_name' => 'Biaya Logistik',
                    'category' => 'logistics',
                ],
                'campaign_fee' => 750,
                'shipping_seller_protection_fee_amount' => 500,
            ],
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'page' => 1,
            'per_page' => 50,
        ]);
        $request->setUserResolver(fn () => $admin);

        $response = app(MarketplaceController::class)->settlements($request);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $row = $payload['paginator']['data'][0] ?? [];
        $labels = array_column($row['fee_breakdown'] ?? [], 'label');
        $categories = array_column($row['fee_breakdown'] ?? [], 'category');

        $this->assertSame(1250.0, (float) ($row['seller_order_processing_fee'] ?? -1));
        $this->assertSame(4754.0, (float) ($row['order_ams_commission_fee'] ?? -1));
        $this->assertSame(0.0, (float) ($row['affiliate_display'] ?? -1));
        $this->assertSame(0.0, (float) ($row['affiliate_percent'] ?? -1));
        $this->assertSame(25391.0, (float) ($row['marketplace_fee_after_affiliate'] ?? -1));
        $this->assertSame(23.7, (float) ($row['marketplace_fee_percent'] ?? -1));
        $this->assertContains('Biaya Komisi AMS', $labels);
        $this->assertSame([], $row['shopee_service_fee_breakdown'] ?? []);
        $this->assertSame(0.0, (float) ($row['shopee_service_fee_breakdown_total'] ?? -1));
        $this->assertNull($row['shopee_service_fee_breakdown_difference'] ?? null);
        $otherLabels = array_column($row['shopee_other_fee_breakdown'] ?? [], 'label');
        $this->assertContains('Biaya Program Campaign', $otherLabels);
        $this->assertNotContains('Biaya Logistik / Proteksi', $otherLabels);
        $this->assertContains('Voucher Toko', $labels);
        $this->assertContains('voucher', $categories);
        $this->assertSame(5000.0, (float) ($row['voucher_total'] ?? -1));
        $this->assertSame(0.0, (float) ($row['platform_burden_total'] ?? -1));
        $this->assertSame(30391.0, (float) ($row['total_burden_total'] ?? -1));
    }

    public function test_settlements_endpoint_mengurangkan_voucher_platform_dan_toko_dari_gross_setelah_voucher()
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM-VOUCHER-GROSS']);
        $store = $this->createStore();

        MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-VOUCHER-GROSS',
            'channel_order_id' => 'ORDER-VOUCHER-GROSS',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 80000,
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'channel_order_id' => 'ORDER-VOUCHER-GROSS',
            'buyer_payment_amount' => 80000,
            'commission_fee' => 0,
            'service_fee' => 0,
            'transaction_fee' => 0,
            'affiliate_fee' => 0,
            'seller_voucher' => 10000,
            'seller_coin_cash_back' => 0,
            'actual_shipping_fee' => 0,
            'shipping_fee_subsidy' => 0,
            'reverse_shipping_fee' => 0,
            'shipping_insurance_fee' => 0,
            'activity_fee' => 0,
            'drc_adjustable_refund' => 0,
            'escrow_tax' => 0,
            'ad_cost' => 0,
            'final_income' => 0,
            'synced_at' => now(),
            'raw_json' => [
                'voucher_from_shopee' => 4099,
                'voucher_from_seller' => 10000,
                'voucher_from_external_party' => 2500,
                'escrow_amount' => 55901,
                'order_selling_price' => 97950,
            ],
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'page' => 1,
            'per_page' => 50,
        ]);
        $request->setUserResolver(fn () => $admin);

        $response = app(MarketplaceController::class)->settlements($request);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $row = $payload['paginator']['data'][0] ?? [];

        $this->assertSame(4099.0, (float) ($row['voucher_platform_total'] ?? -1));
        $this->assertSame(10000.0, (float) ($row['voucher_toko_total'] ?? -1));
        $this->assertSame(2500.0, (float) ($row['voucher_external_total'] ?? -1));
        $this->assertSame(55901.0, (float) ($row['escrow_amount'] ?? -1));
        $this->assertSame(97950.0, (float) ($row['order_selling_price'] ?? -1));
        $this->assertSame(14099.0, (float) ($row['voucher_total'] ?? -1));
        $this->assertSame(65901.0, (float) ($row['gross_after_voucher'] ?? -1));
        $this->assertSame(70000.0, (float) ($row['gross_after_voucher_toko'] ?? -1));
    }

    public function test_owner_bisa_mengisi_data_testing_settlement_di_order_detail()
    {
        $owner = User::factory()->create(['role' => 'owner', 'employee_code' => 'OWN-TEST-SETTLEMENT']);
        $store = $this->createStore();

        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-TEST-SETTLEMENT',
            'channel_order_id' => 'ORDER-TEST-SETTLEMENT',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 97950,
            'total_paid_customer' => 79872,
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 97950,
            'commission_fee' => 8081,
            'service_fee' => 9306,
            'transaction_fee' => 1250,
            'affiliate_fee' => 0,
            'seller_voucher' => 0,
            'seller_coin_cash_back' => 0,
            'actual_shipping_fee' => 0,
            'shipping_fee_subsidy' => 0,
            'reverse_shipping_fee' => 0,
            'shipping_insurance_fee' => 0,
            'activity_fee' => 0,
            'drc_adjustable_refund' => 0,
            'escrow_tax' => 0,
            'ad_cost' => 0,
            'final_income' => 74559,
            'synced_at' => now(),
            'raw_json' => [
                'voucher_from_shopee' => 0,
                'voucher_from_seller' => 0,
            ],
        ]);

        $request = Request::create('/marketplace/orders/'.$order->id.'/test-settlement-fields', 'POST', [
            'order_ams_commission_fee' => 4754,
            'voucher_from_shopee' => 20078,
            'voucher_from_seller' => 0,
        ], [], [], [
            'HTTP_REFERER' => route('marketplace.orders.show', $order, false),
        ]);
        $request->setUserResolver(fn () => $owner);

        $response = app(\App\Http\Controllers\Marketplace\MarketplaceOrderController::class)
            ->updateSettlementTestFields($request, $order);

        $this->assertSame(302, $response->getStatusCode());

        $settlement = MarketplaceOrderSettlement::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('4754.00', (string) $settlement->activity_fee);
        $this->assertSame('0.00', (string) $settlement->seller_voucher);
        $this->assertSame(4754.0, (float) ($settlement->raw_json['order_ams_commission_fee'] ?? -1));
        $this->assertSame(20078.0, (float) ($settlement->raw_json['voucher_from_shopee'] ?? -1));
        $this->assertSame(0.0, (float) ($settlement->raw_json['voucher_from_seller'] ?? -1));
    }

    public function test_settlements_endpoint_memasukkan_biaya_layanan_logistik_tiktok_ke_rincian_potongan(): void
    {
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'TTK-LOGISTICS-FEE-'.rand(1000, 9999),
            'name' => 'TikTok Logistics Fee Store',
            'status' => 'active',
            'is_active' => true,
            'credentials' => ['access_token' => 'dummy-token'],
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'channel_order_id' => 'TTK-LOGISTICS-FEE-001',
            'buyer_payment_amount' => 100000,
            'commission_fee' => 5000,
            'service_fee' => 0,
            'transaction_fee' => 0,
            'affiliate_fee' => 0,
            'actual_shipping_fee' => 0,
            'shipping_fee_subsidy' => 0,
            'shipping_insurance_fee' => 0,
            'final_income' => 95000,
            'settlement_time' => now(),
            'data_status' => 'complete',
            'raw_json' => [
                'source' => 'tiktok_finance_202501_statement_transactions',
                'tiktok_fee_breakdown' => [
                    'fees' => [
                        'platform_commission_fee' => -3750,
                        'shipping_fee_guarantee_service_fee' => -1250,
                    ],
                    'taxes' => [],
                ],
            ],
        ]);

        $row = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            ['store_id' => $store->id, 'page' => 1, 'per_page' => 50],
        ))->getData(true)['paginator']['data'][0] ?? [];

        $logisticsRows = array_values(array_filter(
            $row['fee_breakdown'] ?? [],
            fn (array $fee): bool => ($fee['label'] ?? null) === 'Biaya Layanan Logistik',
        ));

        $this->assertCount(1, $logisticsRows);
        $this->assertSame(1250.0, (float) $logisticsRows[0]['amount']);
        $this->assertSame('tiktok_fee_breakdown.fees.shipping_fee_guarantee_service_fee', $logisticsRows[0]['source'] ?? null);
        $this->assertSame(5000.0, (float) ($row['seller_burden_total'] ?? -1));
        $this->assertSame(5000.0, (float) ($row['fee_total'] ?? -1));
    }

    public function test_settlements_endpoint_mengecualikan_biaya_logistik_dan_buyer_side_dari_potongan_seller()
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM-NOLOGI']);
        $store = $this->createStore();

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'channel_order_id' => 'ORDER-NOLOGI-001',
            'buyer_payment_amount' => 112000,
            'commission_fee' => 8081,
            'service_fee' => 9306,
            'transaction_fee' => 0,
            'affiliate_fee' => 0,
            'seller_voucher' => 5000,
            'seller_coin_cash_back' => 0,
            'actual_shipping_fee' => 11000,
            'shipping_fee_subsidy' => 6000,
            'reverse_shipping_fee' => 0,
            'shipping_insurance_fee' => 0,
            'activity_fee' => 4754,
            'drc_adjustable_refund' => 0,
            'escrow_tax' => 0,
            'ad_cost' => 0,
            'final_income' => 0,
            'synced_at' => now(),
            'raw_json' => [
                'seller_order_processing_fee' => 1250,
                'order_ams_commission_fee' => 4754,
                'actual_shipping_fee' => 11000,
                'estimated_shipping_fee' => 16000,
                'credit_card_transaction_fee' => 1000,
                'shipping_fee_subsidy' => 6000,
            ],
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'page' => 1,
            'per_page' => 50,
        ]);
        $request->setUserResolver(fn () => $admin);

        $response = app(MarketplaceController::class)->settlements($request);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $row = $payload['paginator']['data'][0] ?? [];
        $labels = array_column($row['fee_breakdown'] ?? [], 'label');
        $categories = array_column($row['fee_breakdown'] ?? [], 'category');

        $this->assertSame(23391.0, (float) ($row['fee_total'] ?? -1));
        $this->assertSame(23391.0, (float) ($row['seller_burden_total'] ?? -1));
        $this->assertSame(1000.0, (float) ($row['buyer_burden_total'] ?? -1));
        $this->assertSame(0.0, (float) ($row['platform_burden_total'] ?? -1));
        $this->assertSame(11000.0, (float) ($row['actual_shipping_fee_amount'] ?? -1));
        $this->assertSame(6000.0, (float) ($row['shipping_fee_discount_amount'] ?? -1));
        $this->assertNull($row['shipping_fee_customer'] ?? null);
        $this->assertSame(5000.0, (float) ($row['voucher_total'] ?? -1));
        $this->assertSame(29391.0, (float) ($row['total_burden_total'] ?? -1));
        $this->assertContains('Biaya Proses Pesanan', $labels);
        $this->assertContains('Biaya Komisi AMS', $labels);
        $this->assertNotContains('Ongkos Kirim Dibayar Pembeli', $labels);
        $this->assertContains('Biaya Pembayaran Pembeli', $labels);
        $this->assertNotContains('Subsidi Ongkir Platform', $labels);
        $this->assertContains('Voucher Toko', $labels);
        $this->assertContains('voucher', $categories);
        $this->assertContains('buyer', $categories);
        $this->assertNotContains('platform', $categories);
    }

    public function test_settlements_endpoint_mengkategorikan_ongkir_balik_sebagai_adjustment(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM-REVERSE-SHIPPING']);
        $store = $this->createStore();

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'channel_order_id' => 'ORDER-REVERSE-SHIPPING-001',
            'buyer_payment_amount' => 100000,
            'commission_fee' => 5000,
            'reverse_shipping_fee' => 4200,
            'drc_adjustable_refund' => 1000,
            'final_income' => 89800,
            'synced_at' => now(),
            'raw_json' => [
                'reverse_shipping_fee' => 4200,
            ],
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'page' => 1,
            'per_page' => 50,
        ]);
        $request->setUserResolver(fn () => $admin);

        $payload = app(MarketplaceController::class)->settlements($request)->getData(true);
        $row = $payload['paginator']['data'][0] ?? [];
        $reverseRows = array_values(array_filter(
            $row['fee_breakdown'] ?? [],
            fn (array $fee): bool => ($fee['label'] ?? null) === 'Ongkir balik',
        ));

        $this->assertCount(0, $reverseRows);
        $this->assertSame(5000.0, (float) ($row['seller_burden_total'] ?? -1));
        $this->assertSame(1000.0, (float) ($row['adjustment_total'] ?? -1));
        $this->assertSame(6000.0, (float) ($row['total_burden_total'] ?? -1));
    }

    public function test_settlements_endpoint_memetakan_breakdown_ongkir_tiktok_per_order(): void
    {
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'TTK-SHIPPING-'.rand(1000, 9999),
            'name' => 'TikTok Shipping Test Store',
            'status' => 'active',
            'is_active' => true,
            'credentials' => ['access_token' => 'dummy-token'],
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'channel_order_id' => 'TTK-SHIPPING-001',
            'external_order_id' => 'TTK-SHIPPING-001',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 170000,
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 170000,
            'actual_shipping_fee' => 50000,
            'shipping_fee_subsidy' => 0,
            'final_income' => 50000,
            'settlement_time' => now(),
            'data_status' => 'complete',
            'raw_json' => [
                'source' => 'tiktok_finance_202501_statement_transactions',
                'shipping_cost_amount' => '0',
                'sku_transactions' => [[
                    'shipping_cost_breakdown' => [
                        'actual_shipping_fee_amount' => '-50000',
                        'shipping_fee_customer' => '70000',
                        'shipping_fee_discount_amount' => '50000',
                    ],
                ]],
            ],
        ]);

        $payload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            ['store_id' => $store->id, 'page' => 1, 'per_page' => 50],
        ))->getData(true);
        $row = $payload['paginator']['data'][0] ?? [];

        $this->assertSame(50000.0, (float) ($row['actual_shipping_fee_amount'] ?? -1));
        $this->assertSame(0.0, (float) ($row['shipping_cost_amount'] ?? -1));
        $this->assertSame(50000.0, (float) ($row['shipping_fee_discount_amount'] ?? -1));
        $this->assertSame(70000.0, (float) ($row['shipping_fee_customer'] ?? -1));
    }

    public function test_settlements_endpoint_does_not_infer_tiktok_shipping_breakdown_from_total(): void
    {
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'TTK-SHIPPING-TOTAL-'.rand(1000, 9999),
            'name' => 'TikTok Shipping Total Test Store',
            'status' => 'active',
            'is_active' => true,
            'credentials' => ['access_token' => 'dummy-token'],
        ]);
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'channel_order_id' => 'TTK-SHIPPING-TOTAL-001',
            'external_order_id' => 'TTK-SHIPPING-TOTAL-001',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 100000,
            'shipping_cost_amount' => -2220,
            'actual_shipping_fee' => 0,
            'shipping_fee_subsidy' => 0,
            'final_income' => 100000,
            'settlement_time' => now(),
            'data_status' => 'complete',
            'raw_json' => [
                'source' => 'tiktok_finance_202501_statement_transactions',
                'shipping_cost_amount' => '-2220',
                'sku_transactions' => [],
                'tiktok_shipping_breakdown' => [
                    'actual_shipping_fee_amount' => null,
                    'shipping_fee_discount_amount' => null,
                    'shipping_fee_customer' => null,
                    'has_breakdown' => false,
                ],
            ],
        ]);

        $payload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            ['store_id' => $store->id, 'page' => 1, 'per_page' => 50],
        ))->getData(true);
        $row = $payload['paginator']['data'][0] ?? [];

        $this->assertSame(2220.0, (float) ($row['shipping_cost_amount'] ?? -1));
        $shippingRows = array_values(array_filter(
            $row['fee_breakdown'] ?? [],
            fn (array $fee): bool => ($fee['source'] ?? null) === 'shipping_cost_amount',
        ));
        $this->assertCount(0, $shippingRows);
        $this->assertSame(0.0, (float) ($row['seller_burden_total'] ?? -1));
        $this->assertSame(0.0, (float) ($row['fee_total'] ?? -1));
        $this->assertSame(100000.0, (float) ($row['final_income'] ?? -1));
        $this->assertNull($row['actual_shipping_fee_amount'] ?? null);
        $this->assertNull($row['shipping_fee_discount_amount'] ?? null);
        $this->assertNull($row['shipping_fee_customer'] ?? null);
    }

    public function test_settlements_endpoint_mendukung_pencarian_nama_produk_dan_sku_item()
    {
        $admin = User::factory()->create(['role' => 'admin', 'employee_code' => 'ADM-SEARCH']);
        $store = $this->createStore();

        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-SEARCH-001',
            'channel_order_id' => 'ORDER-SEARCH-001',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 120000,
            'total_paid_customer' => 120000,
        ]);

        MarketplaceOrderItem::create([
            'order_id' => $order->id,
            'marketplace_order_id' => $order->id,
            'item_name' => 'Kemeja Linen Navy',
            'variant_name' => 'XL',
            'item_sku' => 'SKU-LINEN-001',
            'model_sku' => 'MODEL-LINEN',
            'qty' => 1,
            'price' => 120000,
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 120000,
            'commission_fee' => 0,
            'service_fee' => 0,
            'transaction_fee' => 0,
            'affiliate_fee' => 0,
            'seller_voucher' => 0,
            'seller_coin_cash_back' => 0,
            'actual_shipping_fee' => 0,
            'shipping_fee_subsidy' => 0,
            'reverse_shipping_fee' => 0,
            'shipping_insurance_fee' => 0,
            'activity_fee' => 0,
            'drc_adjustable_refund' => 0,
            'escrow_tax' => 0,
            'ad_cost' => 0,
            'final_income' => 120000,
            'synced_at' => now(),
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'search' => 'linen',
            'page' => 1,
            'per_page' => 50,
        ]);
        $request->setUserResolver(fn () => $admin);

        $response = app(MarketplaceController::class)->settlements($request);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);

        $this->assertSame(1, (int) $payload['paginator']['total']);
        $this->assertSame('ORDER-SEARCH-001', $payload['paginator']['data'][0]['channel_order_id']);
    }

    public function test_filter_belum_cair_mencakup_record_pending_dan_order_tanpa_record_settlement()
    {
        $store = $this->createStore();

        $pendingOrder = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-PENDING-SETTLEMENT',
            'channel_order_id' => 'ORDER-PENDING-SETTLEMENT',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDays(2),
            'order_date' => now()->subDays(2),
            'subtotal_items' => 125000,
            'total_paid_customer' => 125000,
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $pendingOrder->id,
            'channel_order_id' => $pendingOrder->channel_order_id,
            'buyer_payment_amount' => 125000,
            'final_income' => 0,
            'settlement_time' => null,
        ]);

        $missingOrder = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-MISSING-SETTLEMENT',
            'channel_order_id' => 'ORDER-MISSING-SETTLEMENT',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 99000,
            'total_paid_customer' => 99000,
        ]);

        MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-CANCELLED-NO-SETTLEMENT',
            'channel_order_id' => 'ORDER-CANCELLED-NO-SETTLEMENT',
            'order_status' => 'CANCELLED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 50000,
            'total_paid_customer' => 50000,
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'settlement_status' => 'belum_cair',
            'status' => 'COMPLETED',
            'page' => 1,
            'per_page' => 50,
        ]);

        $response = app(MarketplaceController::class)->settlements($request);
        $payload = $response->getData(true);
        $rows = $payload['paginator']['data'];

        $this->assertSame(2, $payload['paginator']['total']);
        $this->assertSame(2, $payload['meta']['kpi_count_unsettled']);
        $this->assertEqualsCanonicalizing([
            'ORDER-PENDING-SETTLEMENT',
            'ORDER-MISSING-SETTLEMENT',
        ], array_column($rows, 'channel_order_id'));
        $this->assertContains($missingOrder->id, array_column(array_column($rows, 'order'), 'id'));
        $this->assertContains(null, array_column($rows, 'settlement_time'));

        $cairRequest = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'settlement_status' => 'cair',
            'page' => 1,
            'per_page' => 50,
        ]);

        $cairPayload = app(MarketplaceController::class)->settlements($cairRequest)->getData(true);
        $this->assertSame(0, $cairPayload['paginator']['total']);
    }

    public function test_booking_only_tidak_mendapat_estimasi_dan_tidak_masuk_kpi_penghasilan(): void
    {
        $store = $this->createStore();
        $bookingSn = '260823AASA3PIA4H25M';

        MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => $bookingSn,
            'channel_order_id' => $bookingSn,
            'booking_sn' => $bookingSn,
            'order_status' => 'READY_TO_SHIP',
            'ordered_at' => now()->subHour(),
            'order_date' => now()->subHour(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'tab' => 'belum_cair',
            'page' => 1,
            'per_page' => 50,
        ]);

        $payload = app(MarketplaceController::class)->settlements($request)->getData(true);
        $row = $payload['paginator']['data'][0] ?? [];

        $this->assertSame(1, $payload['paginator']['total']);
        $this->assertSame($bookingSn, $row['booking_sn']);
        $this->assertTrue($row['is_booking_only']);
        $this->assertFalse($row['financial_data_available']);
        $this->assertNull($row['estimated_escrow_amount']);
        $this->assertFalse($row['is_estimated_income']);
        $this->assertSame(0.0, (float) $row['final_income']);
        $this->assertSame(0, $payload['meta']['kpi_count']);
        $this->assertSame(0.0, (float) $payload['meta']['kpi_net']);
        $this->assertSame(0, $payload['meta']['estimate_manual_count']);
        $this->assertSame(0, $payload['meta']['estimate_shopee_count']);
    }

    public function test_order_kilat_yang_sudah_match_tetap_memakai_estimasi_dan_menampilkan_booking(): void
    {
        $store = $this->createStore();
        $orderSn = '260823AASA3PIA4H25M-ORDER';
        $bookingSn = '260823AASA3PIA4H25M';

        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => $orderSn,
            'channel_order_id' => $orderSn,
            'booking_sn' => $bookingSn,
            'order_status' => 'SHIPPED',
            'ordered_at' => now()->subHour(),
            'order_date' => now()->subHour(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);

        MarketplaceOrderIncomeEstimate::create([
            'store_id' => $store->id,
            'marketplace_order_id' => $order->id,
            'channel_order_id' => $orderSn,
            'income_status' => 2,
            'estimated_escrow_amount' => 76000,
            'estimated_payout_at' => now()->addDay(),
            'synced_at' => now(),
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'tab' => 'belum_cair',
            'page' => 1,
            'per_page' => 50,
        ]);

        $payload = app(MarketplaceController::class)->settlements($request)->getData(true);
        $row = $payload['paginator']['data'][0] ?? [];

        $this->assertSame($orderSn, $row['channel_order_id']);
        $this->assertSame($bookingSn, $row['booking_sn']);
        $this->assertFalse($row['is_booking_only']);
        $this->assertTrue($row['financial_data_available']);
        $this->assertSame(76000.0, (float) $row['estimated_escrow_amount']);
        $this->assertSame('estimated_escrow', $row['income_estimation_source']);
        $this->assertSame(1, $payload['meta']['kpi_count']);
    }

    public function test_tab_belum_cair_mencakup_order_tanpa_settlement_dan_estimasi_nol_tetap_valid(): void
    {
        $store = $this->createStore();
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-TAB-PENDING',
            'channel_order_id' => 'ORDER-TAB-PENDING',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'tab' => 'belum_cair',
            'page' => 1,
            'per_page' => 50,
        ]);

        $payload = app(MarketplaceController::class)->settlements($request)->getData(true);
        $this->assertSame(1, $payload['paginator']['total']);
        $this->assertSame($order->channel_order_id, $payload['paginator']['data'][0]['channel_order_id']);
        $this->assertSame('manual_24', $payload['paginator']['data'][0]['income_estimation_source']);

        MarketplaceOrderIncomeEstimate::create([
            'store_id' => $store->id,
            'marketplace_order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'income_status' => 2,
            'estimated_escrow_amount' => 0,
            'estimated_payout_at' => now()->addDay()->startOfHour(),
            'synced_at' => now(),
        ]);

        $payload = app(MarketplaceController::class)->settlements($request)->getData(true);
        $row = $payload['paginator']['data'][0];
        $this->assertSame(0.0, (float) $row['estimated_escrow_amount']);
        $this->assertSame(0.0, (float) $row['final_income']);
        $this->assertTrue($row['is_estimated_income']);
        $this->assertSame('estimated_escrow', $row['income_estimation_source']);
        $this->assertNotNull($row['estimated_payout_at']);

        $highOrder = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-TAB-HIGH',
            'channel_order_id' => 'ORDER-TAB-HIGH',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $highOrder->id,
            'channel_order_id' => $highOrder->channel_order_id,
            'buyer_payment_amount' => 100000,
            'final_income' => 0,
            'settlement_time' => null,
            'raw_json' => [
                '_income_detail' => ['estimated_escrow_amount' => 99999],
            ],
        ]);

        $sortRequest = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'tab' => 'semua',
            'sort_by' => 'final_income',
            'sort_dir' => 'desc',
            'page' => 1,
            'per_page' => 50,
        ]);
        $sorted = app(MarketplaceController::class)->settlements($sortRequest)->getData(true);
        $this->assertSame('ORDER-TAB-HIGH', $sorted['paginator']['data'][0]['channel_order_id']);
    }

    public function test_income_products_memakai_estimasi_shopee_dan_mencakup_pending_tanpa_settlement(): void
    {
        $store = $this->createStore();
        $estimatedOrder = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-PRODUCT-EST',
            'channel_order_id' => 'ORDER-PRODUCT-EST',
            'order_status' => 'SHIPPED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        MarketplaceOrderItem::create([
            'order_id' => $estimatedOrder->id,
            'marketplace_order_id' => $estimatedOrder->id,
            'item_name' => 'Produk Estimasi',
            'variant_name' => 'Default',
            'item_sku' => 'SKU-EST',
            'qty' => 1,
            'price' => 100000,
        ]);
        MarketplaceOrderIncomeEstimate::create([
            'store_id' => $store->id,
            'marketplace_order_id' => $estimatedOrder->id,
            'channel_order_id' => $estimatedOrder->channel_order_id,
            'income_status' => 2,
            'estimated_escrow_amount' => 54321,
            'synced_at' => now(),
        ]);

        $missingOrder = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-PRODUCT-MISSING',
            'channel_order_id' => 'ORDER-PRODUCT-MISSING',
            'order_status' => 'SHIPPED',
            'ordered_at' => now()->subDay(),
            'order_date' => now()->subDay(),
            'subtotal_items' => 200000,
            'total_paid_customer' => 200000,
        ]);
        MarketplaceOrderItem::create([
            'order_id' => $missingOrder->id,
            'marketplace_order_id' => $missingOrder->id,
            'item_name' => 'Produk Pending',
            'variant_name' => 'Default',
            'item_sku' => 'SKU-PENDING',
            'qty' => 1,
            'price' => 200000,
        ]);

        $request = Request::create('/marketplace/penghasilan/produk', 'GET', [
            'store_id' => $store->id,
        ]);
        $payload = app(MarketplaceFinanceController::class)->incomeProducts($request)->getData(true);

        $this->assertSame(2, $payload['meta']['total_unsettled_order_count']);
        $this->assertEqualsWithDelta(206321.0, (float) $payload['meta']['total_income_belum_cair'], 0.01);
    }

    public function test_subtab_sedang_dikemas_hanya_mengembalikan_order_belum_dikirim(): void
    {
        $store = $this->createStore();
        foreach ([
            ['id' => 'ORDER-PACKED', 'status' => 'READY_TO_SHIP', 'payment_method' => 'COD'],
            ['id' => 'ORDER-PROCESSED', 'status' => 'PROCESSED'],
            ['id' => 'ORDER-SHIPPED', 'status' => 'SHIPPED'],
        ] as $row) {
            MarketplaceOrder::create([
                'store_id' => $store->id,
                'external_order_id' => 'EXT-'.$row['id'],
                'channel_order_id' => $row['id'],
                'order_status' => $row['status'],
                'payment_method' => $row['payment_method'] ?? null,
                'ordered_at' => now()->subDay(),
                'order_date' => now()->subDay(),
                'subtotal_items' => 100000,
                'total_paid_customer' => 100000,
            ]);
        }

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'tab' => 'belum_cair',
            'sub_tab' => 'packed',
            'page' => 1,
            'per_page' => 50,
        ]);
        $payload = app(MarketplaceController::class)->settlements($request)->getData(true);
        $ids = collect($payload['paginator']['data'])->pluck('channel_order_id')->all();

        $this->assertSame(['ORDER-PACKED', 'ORDER-PROCESSED'], $ids);
        $this->assertSame('COD', $payload['paginator']['data'][0]['payment_method']);
    }

    public function test_filter_tanggal_belum_cair_memakai_estimated_payout_at(): void
    {
        Carbon::setTestNow('2026-08-26 10:00:00');
        $store = $this->createStore();

        $inside = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-EST-IN',
            'channel_order_id' => 'ORDER-EST-IN',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDays(5),
            'order_date' => now()->subDays(5),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        $outside = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-EST-OUT',
            'channel_order_id' => 'ORDER-EST-OUT',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDays(4),
            'order_date' => now()->subDays(4),
            'subtotal_items' => 200000,
            'total_paid_customer' => 200000,
        ]);

        MarketplaceOrderIncomeEstimate::create([
            'store_id' => $store->id,
            'marketplace_order_id' => $inside->id,
            'channel_order_id' => $inside->channel_order_id,
            'income_status' => 2,
            'estimated_escrow_amount' => 76000,
            'estimated_payout_at' => Carbon::parse('2026-08-28 12:00:00'),
            'synced_at' => Carbon::parse('2026-08-26 09:00:00'),
        ]);
        MarketplaceOrderIncomeEstimate::create([
            'store_id' => $store->id,
            'marketplace_order_id' => $outside->id,
            'channel_order_id' => $outside->channel_order_id,
            'income_status' => 2,
            'estimated_escrow_amount' => 152000,
            'estimated_payout_at' => Carbon::parse('2026-09-03 12:00:00'),
            'synced_at' => Carbon::parse('2026-08-26 08:00:00'),
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'tab' => 'belum_cair',
            'settlement_date_from' => '2026-08-27',
            'settlement_date_to' => '2026-08-31',
            'page' => 1,
            'per_page' => 50,
        ]);

        $payload = app(MarketplaceController::class)->settlements($request)->getData(true);

        $this->assertSame(1, $payload['paginator']['total']);
        $this->assertSame('ORDER-EST-IN', $payload['paginator']['data'][0]['channel_order_id']);
        $this->assertFalse($payload['paginator']['data'][0]['fee_is_final']);
        $this->assertNotNull($payload['paginator']['data'][0]['income_estimate_synced_at']);
        $this->assertSame(1, $payload['meta']['estimate_shopee_count']);
        $this->assertSame(0, $payload['meta']['estimate_manual_count']);
        $this->assertNotNull($payload['meta']['estimate_last_synced_at']);
    }

    public function test_tiktok_complete_tanpa_settlement_time_tetap_belum_cair(): void
    {
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'TTK-DATE-FILTER',
            'name' => 'TikTok Date Filter Test',
            'status' => 'active',
            'is_active' => true,
            'credentials' => ['access_token' => 'dummy-token'],
        ]);

        $inside = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-TTK-DATE-IN',
            'channel_order_id' => 'ORDER-TTK-DATE-IN',
            'order_status' => 'COMPLETED',
            'ordered_at' => Carbon::parse('2026-09-23 10:00:00'),
            'order_date' => Carbon::parse('2026-09-23 10:00:00'),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        $outside = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-TTK-DATE-OUT',
            'channel_order_id' => 'ORDER-TTK-DATE-OUT',
            'order_status' => 'COMPLETED',
            'ordered_at' => Carbon::parse('2026-10-03 10:00:00'),
            'order_date' => Carbon::parse('2026-10-03 10:00:00'),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);

        foreach ([$inside, $outside] as $order) {
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id,
                'order_id' => $order->id,
                'channel_order_id' => $order->channel_order_id,
                'buyer_payment_amount' => 100000,
                'final_income' => 80000,
                'settlement_time' => $order->is($inside)
                    ? Carbon::parse('2026-09-25 08:00:00')
                    : null,
                'data_status' => 'complete',
                'raw_json' => ['source' => 'tiktok_finance_202501_order_statement_transactions'],
            ]);
        }

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'settlement_status' => 'cair',
            'settlement_date_from' => '2026-09-01',
            'settlement_date_to' => '2026-09-30',
            'page' => 1,
            'per_page' => 50,
        ]);

        $payload = app(MarketplaceController::class)->settlements($request)->getData(true);
        $ids = collect($payload['paginator']['data'])->pluck('channel_order_id')->all();

        $this->assertSame(['ORDER-TTK-DATE-IN'], $ids);
        $this->assertTrue($payload['paginator']['data'][0]['is_finance_final']);
        $this->assertNotNull($payload['paginator']['data'][0]['settlement_time']);

        $pendingPayload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            [
                'store_id' => $store->id,
                'settlement_status' => 'belum_cair',
                'page' => 1,
                'per_page' => 50,
            ],
        ))->getData(true);

        $this->assertSame(['ORDER-TTK-DATE-OUT'], collect($pendingPayload['paginator']['data'])->pluck('channel_order_id')->all());
        $this->assertFalse($pendingPayload['paginator']['data'][0]['is_finance_final']);
        $this->assertFalse($pendingPayload['paginator']['data'][0]['fee_is_final']);
        $this->assertSame('belum_cair', $pendingPayload['paginator']['data'][0]['settlement_status']);
    }

    public function test_filter_tanggal_order_memakai_order_date_sebagai_fallback(): void
    {
        $store = $this->createStore();
        $inside = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-ORDER-DATE-FALLBACK-IN',
            'channel_order_id' => 'ORDER-DATE-FALLBACK-IN',
            'order_status' => 'COMPLETED',
            'ordered_at' => null,
            'order_date' => Carbon::parse('2026-09-15 10:00:00'),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        $outside = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-ORDER-DATE-FALLBACK-OUT',
            'channel_order_id' => 'ORDER-DATE-FALLBACK-OUT',
            'order_status' => 'COMPLETED',
            'ordered_at' => null,
            'order_date' => Carbon::parse('2026-10-15 10:00:00'),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);

        foreach ([$inside, $outside] as $order) {
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id,
                'order_id' => $order->id,
                'channel_order_id' => $order->channel_order_id,
                'buyer_payment_amount' => 100000,
                'final_income' => 80000,
                'settlement_time' => Carbon::parse('2026-10-20 10:00:00'),
            ]);
        }

        $payload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            [
                'store_id' => $store->id,
                'settlement_status' => 'cair',
                'order_date_from' => '2026-09-01',
                'order_date_to' => '2026-09-30',
                'page' => 1,
                'per_page' => 50,
            ],
        ))->getData(true);

        $this->assertSame(['ORDER-DATE-FALLBACK-IN'], collect($payload['paginator']['data'])->pluck('channel_order_id')->all());
    }

    public function test_filter_tanggal_cair_semua_dana_memakai_tanggal_final_atau_estimasi(): void
    {
        $store = $this->createStore();
        $finalOutside = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-CASH-DATE-FINAL-OUT',
            'channel_order_id' => 'ORDER-CASH-DATE-FINAL-OUT',
            'order_status' => 'COMPLETED',
            'ordered_at' => Carbon::parse('2026-09-20 10:00:00'),
            'order_date' => Carbon::parse('2026-09-20 10:00:00'),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        $pendingInside = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-CASH-DATE-PENDING-IN',
            'channel_order_id' => 'ORDER-CASH-DATE-PENDING-IN',
            'order_status' => 'SHIPPED',
            'ordered_at' => Carbon::parse('2026-09-20 10:00:00'),
            'order_date' => Carbon::parse('2026-09-20 10:00:00'),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        $pendingWithoutEstimate = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-CASH-DATE-PENDING-NO-EST',
            'channel_order_id' => 'ORDER-CASH-DATE-PENDING-NO-EST',
            'order_status' => 'SHIPPED',
            'ordered_at' => Carbon::parse('2026-09-20 10:00:00'),
            'order_date' => Carbon::parse('2026-09-20 10:00:00'),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);

        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $finalOutside->id,
            'channel_order_id' => $finalOutside->channel_order_id,
            'buyer_payment_amount' => 100000,
            'final_income' => 80000,
            'settlement_time' => Carbon::parse('2026-10-05 10:00:00'),
        ]);
        foreach ([$pendingInside, $pendingWithoutEstimate] as $order) {
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id,
                'order_id' => $order->id,
                'channel_order_id' => $order->channel_order_id,
                'buyer_payment_amount' => 100000,
                'final_income' => 0,
                'settlement_time' => null,
                'data_status' => 'incomplete',
            ]);
        }
        MarketplaceOrderIncomeEstimate::create([
            'store_id' => $store->id,
            'marketplace_order_id' => $pendingInside->id,
            'channel_order_id' => $pendingInside->channel_order_id,
            'income_status' => 2,
            'estimated_escrow_amount' => 76000,
            'estimated_payout_at' => Carbon::parse('2026-09-25 12:00:00'),
            'synced_at' => Carbon::parse('2026-09-20 09:00:00'),
        ]);

        $payload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            [
                'store_id' => $store->id,
                'settlement_date_from' => '2026-09-24',
                'settlement_date_to' => '2026-09-26',
                'page' => 1,
                'per_page' => 50,
            ],
        ))->getData(true);

        $this->assertSame(['ORDER-CASH-DATE-PENDING-IN'], collect($payload['paginator']['data'])->pluck('channel_order_id')->all());
    }

    public function test_filter_biaya_iklan_hanya_mengembalikan_settlement_yang_memiliki_ad_cost(): void
    {
        $tiktok = Channel::create(['code' => 'tiktok', 'name' => 'TikTok Shop']);
        $store = Store::create([
            'channel_id' => $tiktok->id,
            'code' => 'TTK-AD-FILTER',
            'name' => 'TikTok Ad Filter Test',
            'status' => 'active',
            'is_active' => true,
            'credentials' => ['access_token' => 'dummy-token'],
        ]);

        foreach ([['id' => 'WITH-AD', 'ad_cost' => 12500], ['id' => 'WITHOUT-AD', 'ad_cost' => 0]] as $fixture) {
            $order = MarketplaceOrder::create([
                'store_id' => $store->id,
                'external_order_id' => 'EXT-'.$fixture['id'],
                'channel_order_id' => 'ORDER-'.$fixture['id'],
                'order_status' => 'COMPLETED',
                'ordered_at' => now(),
                'order_date' => now(),
                'subtotal_items' => 100000,
                'total_paid_customer' => 100000,
            ]);
            MarketplaceOrderSettlement::create([
                'store_id' => $store->id,
                'order_id' => $order->id,
                'channel_order_id' => $order->channel_order_id,
                'buyer_payment_amount' => 100000,
                'final_income' => 80000,
                'ad_cost' => $fixture['ad_cost'],
                'settlement_time' => now(),
            ]);
        }

        $payload = app(MarketplaceController::class)->settlements(Request::create(
            '/api/marketplace/settlements',
            'GET',
            ['store_id' => $store->id, 'ad_cost_filter' => 'with', 'page' => 1, 'per_page' => 50],
        ))->getData(true);

        $this->assertSame(['ORDER-WITH-AD'], collect($payload['paginator']['data'])->pluck('channel_order_id')->all());
        $this->assertSame(12500.0, (float) $payload['meta']['kpi_ad_cost']);
    }

    public function test_kpi_cair_tidak_memakai_estimasi_lama_sebagai_settlement_final(): void
    {
        $store = $this->createStore();
        $order = MarketplaceOrder::create([
            'store_id' => $store->id,
            'external_order_id' => 'EXT-FINAL-WITH-OLD-ESTIMATE',
            'channel_order_id' => 'ORDER-FINAL-WITH-OLD-ESTIMATE',
            'order_status' => 'COMPLETED',
            'ordered_at' => now()->subDays(3),
            'order_date' => now()->subDays(3),
            'subtotal_items' => 100000,
            'total_paid_customer' => 100000,
        ]);
        MarketplaceOrderIncomeEstimate::create([
            'store_id' => $store->id,
            'marketplace_order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'income_status' => 2,
            'estimated_escrow_amount' => 76000,
            'estimated_payout_at' => now()->subDay(),
            'synced_at' => now()->subDays(2),
        ]);
        MarketplaceOrderSettlement::create([
            'store_id' => $store->id,
            'order_id' => $order->id,
            'channel_order_id' => $order->channel_order_id,
            'buyer_payment_amount' => 100000,
            'final_income' => 81234,
            'settlement_time' => now(),
        ]);

        $request = Request::create('/api/marketplace/settlements', 'GET', [
            'store_id' => $store->id,
            'settlement_status' => 'cair',
            'page' => 1,
            'per_page' => 50,
        ]);
        $payload = app(MarketplaceController::class)->settlements($request)->getData(true);

        $this->assertSame(81234.0, (float) $payload['meta']['kpi_net']);
        $this->assertSame(0, $payload['meta']['estimate_shopee_count']);
        $this->assertTrue($payload['paginator']['data'][0]['fee_is_final']);
        $this->assertNull($payload['paginator']['data'][0]['estimated_payout_at']);
    }

    public function test_manual_sync_income_detail_memanggil_service_dengan_status_pending(): void
    {
        $store = $this->createStore();

        $this->mock(MarketplaceSyncService::class, function (MockInterface $mock) use ($store) {
            $mock->shouldReceive('syncIncomeDetails')
                ->once()
                ->withArgs(fn (Store $argStore, int $status, int $pageSize) => $argStore->is($store)
                    && $status === 2
                    && $pageSize === 50)
                ->andReturn([
                    'found' => 3,
                    'updated' => 2,
                    'created' => 1,
                    'unmatched' => 0,
                    'pages' => 1,
                    'errors' => 0,
                    'message' => 'ok',
                ]);
        });

        $response = app(MarketplaceController::class)->syncIncomeDetails(
            Request::create('/api/marketplace/stores/'.$store->id.'/sync-income-details', 'POST', [
                'page_size' => 50,
            ]),
            $store,
        );
        $payload = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($payload['success']);
        $this->assertSame(3, $payload['found']);
        $this->assertNotNull($payload['synced_at']);
    }
}
