<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketplaceAdsSourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_shopee_uses_daily_then_deduplicated_usage_and_refunds_per_day(): void
    {
        $channel = Channel::create(['code' => 'shopee', 'name' => 'Shopee']);
        $store = Store::create([
            'channel_id' => $channel->id, 'code' => 'ADS-SOURCE',
            'name' => 'Ads Source', 'status' => 'active', 'is_active' => true,
        ]);
        DB::table('marketplace_ads_dailies')->insert([
            'store_id' => $store->id, 'date' => '2026-12-20', 'spend' => 200000,
        ]);
        $transactions = [
            ['id' => 'DAILY-DUP', 'type' => '450', 'amount' => -111000, 'day' => '2026-12-20'],
            ['id' => 'CHARGE', 'type' => '450', 'amount' => -111000, 'day' => '2026-12-21'],
            ['id' => 'REFUND', 'type' => 'paid_ads_refund', 'amount' => 11100, 'day' => '2026-12-21'],
            ['id' => 'REFUND-ONLY', 'type' => '451', 'amount' => 11100, 'day' => '2026-12-22'],
            ['id' => 'TOPUP', 'type' => 'SPM_DEDUCT', 'amount' => -555000, 'day' => '2026-12-23'],
            ['id' => 'ZERO-CHARGE', 'type' => 'paid-ads-charge', 'amount' => -11100, 'day' => '2026-12-24'],
            ['id' => 'ZERO-REFUND', 'type' => '451', 'amount' => 11100, 'day' => '2026-12-24'],
        ];
        foreach ($transactions as $transaction) {
            $row = [
                'store_id' => $store->id, 'external_transaction_id' => $transaction['id'],
                'transaction_type' => $transaction['type'], 'amount' => $transaction['amount'],
                'transaction_created_at' => $transaction['day'].' 12:00:00',
            ];
            DB::table('marketplace_shopee_wallet_transactions')->insert($row);
            if ($transaction['id'] === 'CHARGE') {
                DB::table('marketplace_ad_wallet_transactions')->insert($row);
            }
        }

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'platform' => 'shopee', 'store_id' => $store->id,
            'date_from' => '2026-12-20', 'date_to' => '2026-12-24',
        ]);
        $days = collect($summary['daily'])->keyBy('date');
        $this->assertEquals(222000, $days['2026-12-20']['ad_cost']);
        $this->assertFalse($days['2026-12-20']['ad_cost_is_estimate']);
        $this->assertEquals(99900, $days['2026-12-21']['ad_cost']);
        $this->assertTrue($days['2026-12-21']['ad_cost_is_estimate']);
        $this->assertEquals(-11100, $days['2026-12-22']['ad_cost']);
        $this->assertEquals(0, $days->get('2026-12-23')['ad_cost'] ?? 0);
        $this->assertEquals(0, $days['2026-12-24']['ad_cost']);
        $this->assertTrue($days['2026-12-24']['ad_cost_is_estimate']);
        $this->assertEquals(310800, $summary['current']['ad_cost']);
        $this->assertTrue($summary['current']['ad_cost_is_estimate']);
        $this->assertEquals(310800, $summary['stores'][0]['ad_cost']);
        $this->assertTrue($summary['stores'][0]['ad_cost_is_estimate']);
    }
}
