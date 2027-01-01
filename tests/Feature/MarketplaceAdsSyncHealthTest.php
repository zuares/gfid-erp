<?php

namespace Tests\Feature;

use App\Jobs\ShopeeAdsSyncJob;
use App\Jobs\SyncShopeeWalletTransactionsJob;
use App\Jobs\SyncTikTokFinancialTransactionsJob;
use App\Models\Channel;
use App\Models\Store;
use App\Models\MarketplaceAdsSyncRun;
use App\Services\Marketplace\Ads\ShopeeAdsApiService;
use App\Services\Marketplace\Ads\MarketplaceAdsSyncHealthService;
use App\Services\Marketplace\Ads\ShopeeAdsSyncService;
use App\Services\Marketplace\Shopee\ShopeeWalletTransactionStorageService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MarketplaceAdsSyncHealthTest extends TestCase
{
    use RefreshDatabase;

    private function store(string $code): Store
    {
        $channel = Channel::firstOrCreate(['code' => $code], ['name' => $code]);

        return Store::create([
            'channel_id' => $channel->id, 'code' => 'HEALTH-'.$code,
            'name' => $code, 'status' => 'active', 'is_active' => true,
        ]);
    }

    public function test_coverage_distinguishes_empty_success_partial_failure_and_stale_days(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 12:00:00'));
        $store = $this->store('shopee');
        $health = app(MarketplaceAdsSyncHealthService::class);
        $source = MarketplaceAdsSyncHealthService::SHOPEE_DAILY;
        $health->track($store->id, $source, '2026-12-22', '2026-12-22', fn () => []);
        $health->track($store->id, $source, '2026-12-23', '2026-12-23', fn () => ['truncated' => true]);
        try {
            $health->track($store->id, $source, '2026-12-24', '2026-12-24', fn () => throw new \RuntimeException('private'));
            $this->fail('Exception harus diteruskan.');
        } catch (\RuntimeException) {
        }
        $coverage = $health->coverage($store->id, $source, '2026-12-21', '2026-12-24');
        $this->assertSame('missing', $coverage['2026-12-21']['state']);
        $this->assertSame('healthy', $coverage['2026-12-22']['state']);
        $this->assertSame('partial', $coverage['2026-12-23']['state']);
        $this->assertSame('error', $coverage['2026-12-24']['state']);
        $this->assertFalse($coverage['2026-12-24']['retryable']);
        $this->assertDatabaseHas('marketplace_ads_sync_health_runs', ['status' => 'error', 'error_type' => 'RuntimeException']);

        $health->track($store->id, $source, '2026-12-24', '2026-12-24', fn () => []);
        $this->assertSame('healthy', $health->coverage($store->id, $source, '2026-12-24', '2026-12-24')['2026-12-24']['state']);
        $this->travel(121)->minutes();
        $this->assertSame('stale', $health->coverage($store->id, $source, '2026-12-24', '2026-12-24')['2026-12-24']['state']);
    }

    public function test_a_day_synced_before_midnight_requires_a_final_refresh(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 23:00:00'));
        $store = $this->store('tiktok');
        $health = app(MarketplaceAdsSyncHealthService::class);
        $source = MarketplaceAdsSyncHealthService::TIKTOK_FINANCE;
        $health->track($store->id, $source, '2026-12-23', '2026-12-23', fn () => []);
        $this->travelTo(Carbon::parse('2026-12-24 01:00:00'));
        $day = $health->coverage($store->id, $source, '2026-12-23', '2026-12-23')['2026-12-23'];
        $this->assertSame('stale', $day['state']);
        $this->assertTrue($day['retryable']);
    }

    public function test_repair_queues_each_source_once_and_respects_channel_aliases(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 12:00:00'));
        Cache::flush();
        Queue::fake();
        Store::query()->update(['is_active' => false]);
        $this->store('SHP');
        $this->store('TTK');
        $this->assertSame(1, Artisan::call('marketplace:ads-sync-health', ['--days' => 3, '--repair' => true]));
        Queue::assertPushed(ShopeeAdsSyncJob::class, 2);
        Queue::assertPushed(SyncShopeeWalletTransactionsJob::class, 1);
        Queue::assertPushed(SyncTikTokFinancialTransactionsJob::class, 1);
        Artisan::call('marketplace:ads-sync-health', ['--days' => 3, '--repair' => true]);
        Queue::assertPushed(ShopeeAdsSyncJob::class, 2);
        Queue::assertPushed(SyncShopeeWalletTransactionsJob::class, 1);
        Queue::assertPushed(SyncTikTokFinancialTransactionsJob::class, 1);
        $this->assertSame(0, DB::table('marketplace_ads_sync_health_runs')->count());
    }

    public function test_scheduled_daily_refresh_only_queues_after_an_hour_and_is_deduplicated(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25 10:00:00'));
        Cache::flush();
        Queue::fake();
        Store::query()->update(['is_active' => false]);
        $store = $this->store('shopee');
        $health = app(MarketplaceAdsSyncHealthService::class);
        foreach ([MarketplaceAdsSyncHealthService::SHOPEE_DAILY, MarketplaceAdsSyncHealthService::SHOPEE_GMS, MarketplaceAdsSyncHealthService::SHOPEE_WALLET] as $source) {
            $health->track($store->id, $source, '2026-12-23', '2026-12-25', fn () => []);
        }
        $this->travel(59)->minutes();
        $options = ['--days' => 3, '--repair' => true, '--refresh-daily' => true];
        Artisan::call('marketplace:ads-sync-health', $options);
        Queue::assertNotPushed(ShopeeAdsSyncJob::class);

        $this->travel(2)->minutes();
        Artisan::call('marketplace:ads-sync-health', $options);
        Queue::assertPushed(ShopeeAdsSyncJob::class, 2);
        Artisan::call('marketplace:ads-sync-health', $options);
        Queue::assertPushed(ShopeeAdsSyncJob::class, 2);
    }

    public function test_jobs_record_completed_daily_and_partial_wallet_coverage(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 12:00:00'));
        $store = $this->store('shopee');
        $ads = \Mockery::mock(ShopeeAdsSyncService::class);
        $ads->shouldReceive('syncShopDailyPerformance')->once();
        $ads->shouldNotReceive('syncCampaignDailyPerformance');
        $ads->shouldNotReceive('syncGmsDailyPerformance');
        (new ShopeeAdsSyncJob($store, now()->subDay(), now(), false, true, true))->handle($ads);
        $this->assertDatabaseHas('marketplace_ads_sync_health_runs', [
            'store_id' => $store->id, 'source' => MarketplaceAdsSyncHealthService::SHOPEE_DAILY, 'status' => 'success',
        ]);

        $wallet = \Mockery::mock(ShopeeWalletTransactionStorageService::class);
        $wallet->shouldReceive('sync')->once()->andReturn(['stored' => 0, 'truncated' => true]);
        (new SyncShopeeWalletTransactionsJob($store->id, '2026-12-23', '2026-12-24'))->handle($wallet);
        $this->assertDatabaseHas('marketplace_ads_sync_health_runs', [
            'store_id' => $store->id, 'source' => MarketplaceAdsSyncHealthService::SHOPEE_WALLET, 'status' => 'partial',
        ]);
    }

    public function test_daily_sync_preserves_known_spend_when_response_is_incomplete(): void
    {
        $store = $this->store('shopee');
        DB::table('marketplace_ads_dailies')->insert(['store_id' => $store->id, 'date' => '2026-12-23', 'spend' => 12345]);
        $api = \Mockery::mock(ShopeeAdsApiService::class);
        $api->shouldReceive('getAdsShopDailyPerformance')->once()->andReturn(['response' => [
            ['date' => '2026-12-23', 'impression' => 10],
            ['date' => '24-12-2026', 'expense' => 20000],
            ['date' => '31-02-2026', 'expense' => 99999],
        ]]);
        $run = MarketplaceAdsSyncRun::create(['store_id' => $store->id, 'sync_type' => 'test']);
        $result = (new ShopeeAdsSyncService($api))->syncShopDailyPerformance($store, '2026-12-23', '2026-12-24', $run);
        $this->assertTrue($result['partial']);
        $this->assertDatabaseHas('marketplace_ads_dailies', ['store_id' => $store->id, 'date' => '2026-12-23', 'spend' => 12345]);
        $this->assertDatabaseHas('marketplace_ads_dailies', ['store_id' => $store->id, 'date' => '2026-12-24', 'spend' => 20000]);
        $this->assertDatabaseCount('marketplace_ads_dailies', 2);
    }

    public function test_partial_sync_preserves_coverage_of_verified_days(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25 12:00:00'));
        $store = $this->store('shopee');
        $health = app(MarketplaceAdsSyncHealthService::class);
        $health->track($store->id, $health::SHOPEE_DAILY, '2026-12-23', '2026-12-24', fn () => [
            'partial' => true, 'covered_dates' => ['2026-12-24'],
        ]);
        $coverage = $health->coverage($store->id, $health::SHOPEE_DAILY, '2026-12-23', '2026-12-24');
        $this->assertSame('partial', $coverage['2026-12-23']['state']);
        $this->assertSame('healthy', $coverage['2026-12-24']['state']);
    }

    public function test_gms_daily_can_sync_without_local_campaigns(): void
    {
        $store = $this->store('shopee');
        $api = \Mockery::mock(ShopeeAdsApiService::class);
        $api->shouldReceive('getGmsCampaignPerformance')->once()->andReturn(['response' => ['report' => ['expense' => 15000]]]);
        $api->shouldNotReceive('getGmsItemPerformance');
        $run = MarketplaceAdsSyncRun::create(['store_id' => $store->id, 'sync_type' => 'test']);
        $this->assertTrue((new ShopeeAdsSyncService($api))->syncGmsDailyPerformance($store, '2026-12-23', '2026-12-23', $run, false));
        $this->assertDatabaseHas('marketplace_ad_campaign_dailies', [
            'store_id' => $store->id, 'channel_campaign_id' => 'GMS-'.$store->id, 'date' => '2026-12-23', 'expense' => 15000,
        ]);
    }

    public function test_daily_backfill_splits_requests_into_supported_windows(): void
    {
        $store = $this->store('shopee');
        $api = \Mockery::mock(ShopeeAdsApiService::class);
        $api->shouldReceive('getAdsShopDailyPerformance')->once()->andReturnUsing(function ($store, $from, $to) {
            $rows = [];
            for ($day = Carbon::parse($from); $day->lte(Carbon::parse($to)); $day->addDay()) {
                $rows[] = ['date' => $day->format('d-m-Y'), 'expense' => 100];
            }

            return ['response' => $rows];
        });
        $api->shouldReceive('getAdsShopHourlyPerformance')->once()->andReturn([
            'response' => [['date' => '01-10-2026', 'hour' => 0, 'expense' => 100]],
        ]);
        $run = MarketplaceAdsSyncRun::create(['store_id' => $store->id, 'sync_type' => 'test']);
        $result = (new ShopeeAdsSyncService($api))->syncShopDailyPerformance($store, '2026-09-01', '2026-10-01', $run);
        $this->assertFalse($result['partial']);
        $this->assertCount(31, $result['covered_dates']);
        $this->assertDatabaseCount('marketplace_ads_dailies', 31);
    }

    public function test_database_queue_health_detects_old_relevant_jobs(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert([
            'queue' => 'heavy', 'payload' => json_encode(['displayName' => SyncTikTokFinancialTransactionsJob::class]),
            'attempts' => 0, 'available_at' => now()->timestamp, 'created_at' => now()->subMinutes(100)->timestamp,
        ]);
        $queues = app(MarketplaceAdsSyncHealthService::class)->queueHealth();
        $this->assertTrue($queues['heavy']['stale']);
        $this->assertSame(1, $queues['heavy']['pending']);
    }

    public function test_failure_categories_do_not_store_provider_messages_and_retry_after_cooldown(): void
    {
        $store = $this->store('tiktok');
        $health = app(MarketplaceAdsSyncHealthService::class);
        try {
            $health->track($store->id, MarketplaceAdsSyncHealthService::TIKTOK_FINANCE, now()->toDateString(), now()->toDateString(),
                fn () => throw new \RuntimeException('429 token=private'));
            $this->fail('Exception harus diteruskan.');
        } catch (\RuntimeException) {
        }
        $run = DB::table('marketplace_ads_sync_health_runs')->latest('id')->first();
        $this->assertSame('rate_limited', $run->error_type);
        $today = now()->toDateString();
        $this->assertFalse($health->coverage($store->id, MarketplaceAdsSyncHealthService::TIKTOK_FINANCE, $today, $today)[$today]['retryable']);
        $this->travel(61)->minutes();
        $this->assertTrue($health->coverage($store->id, MarketplaceAdsSyncHealthService::TIKTOK_FINANCE, $today, $today)[$today]['retryable']);
    }
}
