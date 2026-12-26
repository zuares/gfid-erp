<?php

namespace App\Services\Marketplace\Ads;

use App\Models\MarketplaceAdCampaign;
use App\Models\MarketplaceAdsBalanceLog;
use App\Models\MarketplaceAdsCampaignItem;
use App\Models\MarketplaceAdsDaily;
use App\Models\MarketplaceAdCampaignDaily;
use App\Models\MarketplaceAdsHourlyPerformance;
use App\Models\MarketplaceAdsSyncRun;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ShopeeAdsSyncService
{
    /**
     * Shopee accepts at most 50 campaign IDs for the product campaign
     * performance endpoint. Keep this in one place so the daily and legacy
     * sync paths cannot silently drift back to an oversized request.
     */
    private const CAMPAIGN_PERFORMANCE_CHUNK_SIZE = 50;

    protected ShopeeAdsApiService $api;

    public function __construct(ShopeeAdsApiService $api)
    {
        $this->api = $api;
    }

    public function syncBalance(Store $store, MarketplaceAdsSyncRun $run): void
    {
        $run->total_requests++;
        $res = $this->api->getAdsTotalBalance($store);
        
        if (!empty($res['error'])) {
            throw new \Exception("Gagal mengambil saldo: " . ($res['message'] ?? $res['error']));
        }
        
        $run->total_received++;
        $bal = data_get($res, 'response.total_balance');
        if ($bal !== null) {
            MarketplaceAdsBalanceLog::create(['store_id' => $store->id, 'balance' => $bal]);
            $run->total_inserted++;
        }
    }

    public function syncCampaignsAndSettings(Store $store, MarketplaceAdsSyncRun $run): void
    {
        // 1. Ambil daftar Campaign ID
        $pageNo = 1;
        $campaignIds = [];
        
        do {
            $run->total_requests++;
            $res = $this->api->getCampaignIdList($store, $pageNo, 100);
            
            if (!empty($res['error'])) {
                throw new \Exception("Gagal mengambil campaign id list: " . ($res['message'] ?? $res['error']));
            }
            
            $list = data_get($res, 'response.campaign_list', []);
            $rawIdList = data_get($res, 'response.campaign_id_list', []);
            $extractedIds = $list !== []
                ? array_map(function ($c) { return $c['campaign_id'] ?? null; }, $list)
                : array_map(function ($c) { return is_array($c) ? ($c['campaign_id'] ?? null) : $c; }, $rawIdList);
            $extractedIds = array_filter($extractedIds); // remove nulls
            $campaignIds = array_merge($campaignIds, $extractedIds);
            
            $pageInfo = data_get($res, 'response.page_info');
            $hasMore = $pageInfo['has_more'] ?? false;
            $pageNo++;
        } while ($hasMore);

        $run->total_received += count($campaignIds);

        // Hemat kuota: kampanye yang SUDAH tutup/berakhir dan settingnya pernah
        // tersimpan tidak perlu di-fetch ulang — settingnya tidak akan berubah.
        // (Toko dengan ratusan kampanye lama turun dari ~5 call jadi ~1 call.)
        $knownClosed = MarketplaceAdCampaign::where('store_id', $store->id)
            ->whereIn('campaign_status', ['closed', 'ended', 'deleted'])
            ->whereNotNull('setting_synced_at')
            ->pluck('channel_campaign_id')
            ->map(fn ($v) => (string) $v)
            ->all();

        $idsToFetch = array_values(array_diff(
            array_map('strval', $campaignIds),
            $knownClosed
        ));

        // 2. Ambil Settings per chunk (API max 100) — kembalikan ke int untuk API
        $chunks = array_chunk(array_map('intval', $idsToFetch), 100);
        foreach ($chunks as $chunk) {
            $retry = 0;
            $res = null;
            while ($retry < 3) {
                $run->total_requests++;
                $res = $this->api->getCampaignSettingInfo($store, $chunk);
                
                if (!empty($res['error']) && $res['error'] === 'error_rate_limit') {
                    Log::warning("[ShopeeAdsSync] Rate limit hit for setting info chunk. Retrying in 2s...");
                    sleep(2);
                    $retry++;
                    continue;
                }
                break;
            }
            
            if (!empty($res['error'])) {
                Log::warning("[ShopeeAdsSync] Error sync setting info chunk: " . ($res['message'] ?? $res['error']));
                continue;
            }
            
            $settingsList = data_get($res, 'response.campaign_list', []);
            
            foreach ($settingsList as $setting) {
                $channelCampaignId = $setting['campaign_id'] ?? null;
                if (!$channelCampaignId) continue;
                
                $common = $setting['common_info'] ?? [];
                $manual = $setting['manual_bidding_info'] ?? [];
                $auto = $setting['auto_bidding_info'] ?? [];
                $hasTargetRoas = array_key_exists('roas_target', $auto) || array_key_exists('target_roas', $auto);
                $rawTargetRoas = array_key_exists('roas_target', $auto)
                    ? $auto['roas_target']
                    : ($auto['target_roas'] ?? null);
                // Shopee can represent Auto as 0 or null. Store an explicit
                // Auto value as 0 so a later Seller Center edit can be
                // detected against it without treating the first sync as a
                // change event.
                $targetRoas = $hasTargetRoas
                    ? (($rawTargetRoas === null || $rawTargetRoas === '') ? 0.0 : (float) $rawTargetRoas)
                    : null;
                $previousCampaign = MarketplaceAdCampaign::query()
                    ->where('store_id', $store->id)
                    ->where('channel_campaign_id', $channelCampaignId)
                    ->first();
                $previousTargetRoas = $previousCampaign?->target_roas !== null
                    ? (float) $previousCampaign->target_roas
                    : null;
                $canDetectTargetRoasChange = $hasTargetRoas
                    && $previousCampaign?->setting_synced_at !== null
                    && $previousTargetRoas !== null;
                
                $campaignPayload = [
                    'campaign_name' => $common['ad_name'] ?? $common['campaign_name'] ?? null,
                    'campaign_type' => $common['campaign_type'] ?? null,
                    'status' => $common['status'] ?? null,
                    'ad_type' => $common['ad_type'] ?? null,
                    'bidding_method' => $common['bidding_method'] ?? null,
                    'campaign_status' => match($common['campaign_status'] ?? null) {
                        1 => 'normal',
                        2 => 'ended',
                        3 => 'paused',
                        4 => 'abnormal',
                        5 => 'deleted',
                        // API juga bisa return string langsung
                        'normal', 'ongoing', 'closed', 'paused', 'ended', 'abnormal', 'deleted' => $common['campaign_status'],
                        default => $common['campaign_status'] ?? null,
                    },
                    'campaign_placement' => $common['campaign_placement'] ?? null,
                    'campaign_budget' => $common['campaign_budget'] ?? $common['budget'] ?? null,
                    'started_at' => isset($common['campaign_duration']['start_time']) && $common['campaign_duration']['start_time'] > 0 ? Carbon::createFromTimestamp($common['campaign_duration']['start_time']) : (isset($common['start_time']) && $common['start_time'] > 0 ? Carbon::createFromTimestamp($common['start_time']) : null),
                    'ended_at' => isset($common['campaign_duration']['end_time']) && $common['campaign_duration']['end_time'] > 0 ? Carbon::createFromTimestamp($common['campaign_duration']['end_time']) : (isset($common['end_time']) && $common['end_time'] > 0 ? Carbon::createFromTimestamp($common['end_time']) : null),
                    'raw_setting_payload' => $setting,
                    'setting_synced_at' => now(),
                ];
                if ($hasTargetRoas) {
                    $campaignPayload['target_roas'] = $targetRoas;
                }

                $campaign = MarketplaceAdCampaign::updateOrCreate(
                    [
                        'store_id' => $store->id,
                        'channel_campaign_id' => $channelCampaignId,
                    ],
                    $campaignPayload,
                );
                
                $run->total_updated++;

                // Item list: simpan item yang terhubung ke kampanye
                $itemIdList = $common['item_id_list'] ?? [];
                if (!empty($itemIdList)) {
                    // Simpan item pertama langsung di campaign (untuk join cepat)
                    $campaign->update(['channel_item_id' => $itemIdList[0]]);
                    
                    foreach ($itemIdList as $itemId) {
                        MarketplaceAdsCampaignItem::updateOrCreate(
                            ['campaign_id' => $campaign->id, 'channel_item_id' => $itemId],
                            ['status' => $common['campaign_status'] ?? null]
                        );
                    }
                }
                // Fallback: cek product_ads_info (format lama)
                if (empty($itemIdList) && isset($setting['product_ads_info']['item_list'])) {
                    foreach ($setting['product_ads_info']['item_list'] as $item) {
                        MarketplaceAdsCampaignItem::updateOrCreate(
                            ['campaign_id' => $campaign->id, 'channel_item_id' => $item['item_id']],
                            ['status' => $item['status'] ?? null]
                        );
                    }
                }

                if ($canDetectTargetRoasChange && abs($previousTargetRoas - $targetRoas) > 0.0001) {
                    try {
                        app(AdsExperimentService::class)->recordTargetRoasChange(
                            store: $store,
                            channelCampaignId: (string) $channelCampaignId,
                            channelItemId: $campaign->channel_item_id !== null
                                ? (string) $campaign->channel_item_id
                                : null,
                            oldTargetRoas: $previousTargetRoas,
                            newTargetRoas: $targetRoas,
                            changedAt: now(),
                            changeSource: 'seller_center',
                        );
                    } catch (\Throwable $e) {
                        Log::warning('[ShopeeAdsSync] failed to record Seller Center target ROAS change', [
                            'store_id' => $store->id,
                            'campaign_id' => $channelCampaignId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }
    }

    public function syncShopDailyPerformance(Store $store, string $dateFrom, string $dateTo, MarketplaceAdsSyncRun $run): array
    {
        $start = Carbon::parse($dateFrom)->startOfDay();
        $end = Carbon::parse($dateTo)->startOfDay();
        if ($start->gt($end)) {
            throw new \InvalidArgumentException('Tanggal awal iklan melewati tanggal akhir.');
        }
        // Shopee rejects equal start_date/end_date on the daily endpoint.
        // Its single-date hourly endpoint supplies the same CPC metrics.
        if ($start->eq($end)) {
            $run->total_requests++;
            $res = $this->api->getAdsShopHourlyPerformance($store, $start->format('d-m-Y'));
            if (! empty($res['error'])) {
                throw new \RuntimeException("Gagal mengambil shop hourly: " . ($res['message'] ?? $res['error']));
            }

            $list = $this->hourlyRows($res);
            $hours = [];
            foreach ($list as $row) {
                if (! is_array($row) || ! isset($row['hour']) || ! is_numeric($row['hour'])
                    || (int) $row['hour'] < 0 || (int) $row['hour'] > 23
                    || ! is_numeric($row['expense'] ?? null)
                    || (isset($row['date']) && $this->normalizeAdsMetricDate($row['date']) !== $start->toDateString())
                    || isset($hours[(int) $row['hour']])) {
                    return ['partial' => true, 'covered_dates' => []];
                }
                $hours[(int) $row['hour']] = $row;
            }

            if ($hours === []) {
                return ['partial' => true, 'covered_dates' => []];
            }

            $run->total_received += count($hours);
            $sum = fn (string $key) => array_sum(array_map(fn ($row) => (float) ($row[$key] ?? 0), $hours));
            $spend = $sum('expense');
            $gmv = $sum('broad_gmv');
            $record = MarketplaceAdsDaily::where('store_id', $store->id)
                ->whereDate('date', $start->toDateString())->first()
                ?? new MarketplaceAdsDaily(['store_id' => $store->id, 'date' => $start->toDateString()]);
            // A temporarily empty set of metrics must not erase a known total.
            if ($record->exists && $sum('impression') == 0 && $sum('clicks') == 0
                && $spend == 0 && $sum('broad_order') == 0 && $gmv == 0
                && ((float) $record->spend > 0 || (int) $record->impressions > 0
                    || (int) $record->clicks > 0 || (int) $record->orders > 0 || (float) $record->gmv > 0)) {
                return ['partial' => true, 'covered_dates' => []];
            }

            $record->fill([
                'impressions' => (int) $sum('impression'),
                'clicks' => (int) $sum('clicks'),
                'orders' => (int) $sum('broad_order'),
                'spend' => max(0, $spend),
                'gmv' => $gmv,
                'ctr' => $sum('impression') > 0 ? $sum('clicks') / $sum('impression') : null,
                'roas' => $spend > 0 ? $gmv / $spend : null,
                'raw_json' => ['source' => 'hourly', 'hours' => array_values($hours)],
            ]);
            $record->updated_at = now();
            $record->save();
            $run->total_updated++;

            return ['partial' => false, 'covered_dates' => [$start->toDateString()]];
        }

        if ($start->diffInDays($end) >= 30) {
            $covered = [];
            $partial = false;
            for ($day = $start->copy(); $day->lte($end); $day->addDays(30)) {
                $chunkEnd = $day->copy()->addDays(29)->min($end);
                $result = $this->syncShopDailyPerformance($store, $day->toDateString(), $chunkEnd->toDateString(), $run);
                $covered = array_merge($covered, $result['covered_dates']);
                $partial = $partial || $result['partial'];
            }

            return ['partial' => $partial, 'covered_dates' => $covered];
        }
        $run->total_requests++;
        $res = $this->api->getAdsShopDailyPerformance($store, Carbon::parse($dateFrom)->format('d-m-Y'), Carbon::parse($dateTo)->format('d-m-Y'));
        
        if (!empty($res['error'])) {
            throw new \Exception("Gagal mengambil shop daily: " . ($res['message'] ?? $res['error']));
        }
        
        $list = data_get($res, 'response.day_list') ?? data_get($res, 'response.daily_performance') ?? (is_array($res['response'] ?? null) && array_is_list($res['response']) ? $res['response'] : null);
        if (! is_array($list)) {
            throw new \RuntimeException('Respons Shopee Ads Daily tidak memiliki daftar harian yang valid.');
        }
        $run->total_received += count($list);
        
        $seen = [];
        $covered = [];
        $invalid = false;
        foreach ($list as $d) {
            $date = is_array($d) ? $this->normalizeAdsMetricDate($d['date'] ?? null) : null;
            if (! $date || $date < $dateFrom || $date > $dateTo || isset($seen[$date])) {
                $invalid = true;
                continue;
            }
            $seen[$date] = true;
            $dateObj = Carbon::parse($date);
            $record = MarketplaceAdsDaily::where('store_id', $store->id)
                ->whereDate('date', $dateObj)
                ->first();
                
            $payload = [
                'impressions' => $d['impression'] ?? $d['impressions'] ?? 0,
                'clicks'      => $d['clicks'] ?? $d['click'] ?? 0,
                'ctr'         => $d['ctr'] ?? null,
                'orders'      => $d['broad_order'] ?? $d['direct_order'] ?? $d['orders'] ?? 0,
                'gmv'         => $d['broad_gmv'] ?? $d['gmv'] ?? 0,
                'roas'        => $d['broad_roas'] ?? $d['broad_roi'] ?? $d['roas'] ?? null,
                'cpc'         => $d['cpc'] ?? null,
                'cvr'         => $d['conversion_rate'] ?? null,
                'raw_json'    => $d,
            ];
            if (is_numeric($d['expense'] ?? $d['spend'] ?? null)) {
                $payload['spend'] = max(0, (float) ($d['expense'] ?? $d['spend']));
                $covered[] = $date;
            } else {
                // A missing metric must not erase a previously synced spend.
                $invalid = true;
                if (! $record) {
                    continue;
                }
            }
            
            if ($record) {
                $record->fill($payload);
                $record->updated_at = now();
                $record->save();
            } else {
                MarketplaceAdsDaily::create(array_merge([
                    'store_id' => $store->id,
                    'date' => $dateObj->format('Y-m-d')
                ], $payload));
            }
            
            $run->total_updated++;
        }

        $expected = (int) Carbon::parse($dateFrom)->diffInDays(Carbon::parse($dateTo)) + 1;

        return ['partial' => $invalid || count($covered) < $expected, 'covered_dates' => $covered];
    }

    public function syncCampaignDailyPerformance(Store $store, string $dateFrom, string $dateTo, MarketplaceAdsSyncRun $run): bool
    {
        // PENTING: buang pseudo-ID non-numerik (mis. 'GMS-5' milik GMV Max)
        // dan deduplicate ID sebelum membuat request. Satu ID non-numerik
        // membuat Shopee menolak seluruh request.
        $campaigns = MarketplaceAdCampaign::where('store_id', $store->id)
            ->pluck('channel_campaign_id')
            ->map(fn ($id) => trim((string) $id))
            ->filter(fn ($id) => preg_match('/^\d+$/', $id) === 1 && (int) $id > 0)
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->toArray();
        if (empty($campaigns)) return true;

        $chunks = array_chunk($campaigns, self::CAMPAIGN_PERFORMANCE_CHUNK_SIZE);
        $hasFailure = false;

        $start = Carbon::parse($dateFrom)->startOfDay();
        $end = Carbon::parse($dateTo)->startOfDay();
        for ($day = $start; $day->lte($end); $day->addDays(30)) {
            $chunkEnd = $day->copy()->addDays(29)->min($end)->toDateString();
            foreach ($chunks as $chunk) {
                usleep(250000); // Rate limiter: 0.25 detik

                if (! $this->syncCampaignDailyChunk($store, $chunk, $day->toDateString(), $chunkEnd, $run)) {
                    $hasFailure = true;
                }
            }
        }

        return ! $hasFailure;
    }

    /**
     * Sync one CPC request. Invalid-parameter responses are retried with
     * smaller batches so one stale campaign ID cannot discard the other
     * campaigns in the same request.
     */
    private function syncCampaignDailyChunk(
        Store $store,
        array $campaignIds,
        string $dateFrom,
        string $dateTo,
        MarketplaceAdsSyncRun $run
    ): bool {
        $run->total_requests++;

        try {
            $singleDate = $dateFrom === $dateTo;
            $res = $singleDate
                ? $this->api->getCampaignHourlyPerformance($store, $campaignIds, Carbon::parse($dateFrom)->format('d-m-Y'))
                : $this->api->getCampaignDailyPerformance(
                    $store,
                    $campaignIds,
                    Carbon::parse($dateFrom)->format('d-m-Y'),
                    Carbon::parse($dateTo)->format('d-m-Y')
                );
        } catch (\App\Exceptions\ShopeeAdsRateLimitException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->recordCpcFailure($run, $store, $dateFrom, $dateTo, $campaignIds, $e->getMessage());
        }

        if (! empty($res['error'])) {
            if ($this->shouldSplitCpcRequest($res, $campaignIds)) {
                return $this->splitAndRetryCpcChunk($store, $campaignIds, $dateFrom, $dateTo, $run);
            }

            $message = (string) ($res['message'] ?? $res['error']);
            $httpStatus = data_get($res, '_meta.http_status');
            if ($httpStatus !== null) {
                $message .= " (HTTP {$httpStatus})";
            }

            return $this->recordCpcFailure($run, $store, $dateFrom, $dateTo, $campaignIds, $message, [
                'http_status' => $httpStatus,
                'error_code' => $res['error'],
            ]);
        }

        $response = $res['response'] ?? null;
        $list = data_get($res, 'response.campaign_list');
        if (! is_array($list) && is_array($response) && array_is_list($response)) {
            $list = [];
            foreach ($response as $entry) {
                if (isset($entry['campaign_list']) && is_array($entry['campaign_list'])) {
                    array_push($list, ...$entry['campaign_list']);
                } elseif (isset($entry['campaign_id'])) {
                    $list[] = $entry;
                }
            }
        }
        if (! is_array($list)) {
            return $this->recordCpcFailure($run, $store, $dateFrom, $dateTo, $campaignIds, 'Respons campaign tidak valid.');
        }

        $run->total_received += count($list);

        foreach ($list as $camp) {
            $channelCampaignId = trim((string) ($camp['campaign_id'] ?? ''));
            if ($channelCampaignId === '') {
                continue;
            }

            $adType = $camp['ad_type'] ?? null;
            // API returns metrics_list instead of daily_performance.
            $dailyList = $camp['metrics_list'] ?? $camp['daily_performance'] ?? [];
            if (! is_array($dailyList)) {
                continue;
            }

            if ($singleDate && $dailyList !== []) {
                // Hourly metrics are separate buckets, not daily totals.
                $aggregate = ['date' => $dateFrom];
                foreach (['impression', 'clicks', 'expense', 'broad_order', 'broad_order_amount', 'broad_gmv', 'direct_order', 'direct_order_amount', 'direct_gmv'] as $metric) {
                    $aggregate[$metric] = 0;
                }
                $seenHours = [];
                foreach ($dailyList as $hour) {
                    $h = $hour['hour'] ?? null;
                    if (! is_numeric($h) || (int) $h < 0 || (int) $h > 23 || isset($seenHours[(int) $h])
                        || ! is_numeric($hour['expense'] ?? null)
                        || (isset($hour['date']) && $this->normalizeAdsMetricDate($hour['date']) !== $dateFrom)) {
                        return $this->recordCpcFailure($run, $store, $dateFrom, $dateTo, $campaignIds, 'Metrik hourly campaign tidak valid.');
                    }
                    $seenHours[(int) $h] = true;
                    foreach (array_keys($aggregate) as $metric) {
                        if ($metric !== 'date') {
                            $aggregate[$metric] += (float) ($hour[$metric] ?? 0);
                        }
                    }
                }
                $dailyList = [$aggregate];
            }

            foreach ($dailyList as $d) {
                $date = $this->normalizeAdsMetricDate($d['date'] ?? $d['report_date'] ?? null);
                if ($date === null) {
                    continue;
                }

                $clicks = max(0, (int) ($d['clicks'] ?? $d['click'] ?? 0));
                $expense = max(0, (float) ($d['expense'] ?? $d['spend'] ?? 0));
                $apiCpc = $d['cpc'] ?? null;
                // CPC kanonik = spend / clicks. Nilai API hanya dipakai bila
                // clicks tidak tersedia; beberapa response Shopee mengirim
                // cpc=0/null walaupun expense dan clicks sudah terisi.
                $cpc = $clicks > 0
                    ? round($expense / $clicks, 4)
                    : (is_numeric($apiCpc) && (float) $apiCpc >= 0 ? round((float) $apiCpc, 4) : null);

                MarketplaceAdCampaignDaily::updateOrCreate(
                    [
                        'store_id' => $store->id,
                        'channel_campaign_id' => $channelCampaignId,
                        'date' => $date,
                    ],
                    [
                        'ad_type'      => $adType,
                        'impressions'  => max(0, (int) ($d['impression'] ?? $d['impressions'] ?? 0)),
                        'clicks'       => $clicks,
                        'expense'      => $expense,
                        'broad_order'  => max(0, (int) ($d['broad_order'] ?? 0)),
                        // broad_order_amount = JUMLAH ITEM TERJUAL (pcs), bukan rupiah
                        'broad_order_amount'  => max(0, (int) ($d['broad_order_amount'] ?? 0)),
                        'direct_order_amount' => max(0, (int) ($d['direct_order_amount'] ?? 0)),
                        'broad_gmv'    => max(0, (float) ($d['broad_gmv'] ?? 0)),
                        'direct_order' => max(0, (int) ($d['direct_order'] ?? 0)),
                        'direct_gmv'   => max(0, (float) ($d['direct_gmv'] ?? (isset($d['expense'], $d['direct_roi']) ? $d['expense'] * $d['direct_roi'] : 0))),
                        'cpc'          => $cpc,
                        'raw_json'     => $d,
                    ]
                );
                $run->total_updated++;
            }
        }

        return true;
    }

    private function shouldSplitCpcRequest(array $response, array $campaignIds): bool
    {
        if (count($campaignIds) <= 1) {
            return false;
        }

        $error = strtolower((string) ($response['error'] ?? ''));
        $message = strtolower((string) ($response['message'] ?? ''));

        return str_contains($error, 'param')
            || str_contains($error, 'invalid')
            || str_contains($message, 'campaign_id_list')
            || str_contains($message, 'campaign id')
            || str_contains($message, 'invalid parameter');
    }

    private function splitAndRetryCpcChunk(
        Store $store,
        array $campaignIds,
        string $dateFrom,
        string $dateTo,
        MarketplaceAdsSyncRun $run
    ): bool {
        $parts = array_chunk($campaignIds, (int) ceil(count($campaignIds) / 2));
        $hasFailure = false;

        foreach ($parts as $part) {
            if (! $this->syncCampaignDailyChunk($store, $part, $dateFrom, $dateTo, $run)) {
                $hasFailure = true;
            }
        }

        return ! $hasFailure;
    }

    private function recordCpcFailure(
        MarketplaceAdsSyncRun $run,
        Store $store,
        string $dateFrom,
        string $dateTo,
        array $campaignIds,
        string $message,
        array $extra = []
    ): bool {
        $message = \Illuminate\Support\Str::limit($message, 500);
        $this->recordComponentError($run, 'CPC', $dateFrom === $dateTo ? 'get_product_campaign_hourly_performance' : 'get_product_campaign_daily_performance', $message, array_merge([
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'campaign_count' => count($campaignIds),
            'campaign_ids_sample' => array_slice($campaignIds, 0, 5),
        ], $extra));
        Log::warning('[ShopeeAdsSync] CPC campaign daily sync failed', [
            'store_id' => $store->id,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'campaign_count' => count($campaignIds),
            'error' => $message,
        ]);

        return false;
    }

    private function normalizeAdsMetricDate(mixed $value): ?string
    {
        if ($value instanceof Carbon) {
            return $value->toDateString();
        }

        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        foreach (['d-m-Y', 'Y-m-d', 'd/m/Y', 'Y/m/d'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
                if ($date && $date->format($format) === $value) {
                    return $date->toDateString();
                }
            } catch (\Throwable) {
                // Coba format API berikutnya.
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $value)) {
            try {
                return Carbon::parse($value)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * Simpan detail kegagalan per komponen tanpa menaruh credential atau raw
     * response Shopee ke database. Detail ini dipakai oleh sync run dan UI.
     */
    private function recordComponentError(
        MarketplaceAdsSyncRun $run,
        string $component,
        string $endpoint,
        string $message,
        array $context = []
    ): void {
        $metadata = is_array($run->metadata) ? $run->metadata : [];
        $componentErrors = data_get($metadata, 'component_errors', []);
        $errors = (array) data_get($componentErrors, $component, []);

        $errors[] = array_merge([
            'endpoint' => $endpoint,
            'message' => \Illuminate\Support\Str::limit($message, 500),
            'at' => now()->toISOString(),
        ], $context);

        $componentErrors[$component] = array_slice($errors, -10);
        $metadata['component_errors'] = $componentErrors;
        $run->metadata = $metadata;
    }

    private function hourlyRows(array $response): array
    {
        $body = $response['response'] ?? null;
        $rows = data_get($response, 'response.hourly_performance')
            ?? data_get($response, 'response.performance_list')
            ?? data_get($response, 'response.data')
            ?? (is_array($body) && array_is_list($body) ? $body : null);

        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new \RuntimeException('Respons Shopee Ads Hourly tidak memiliki daftar per jam yang valid.');
        }

        return $rows;
    }

    public function syncShopHourlyPerformance(Store $store, string $date, MarketplaceAdsSyncRun $run): void
    {
        $run->total_requests++;
        $res = $this->api->getAdsShopHourlyPerformance($store, Carbon::parse($date)->format('d-m-Y'));
        
        if (!empty($res['error'])) {
            throw new \Exception("Gagal mengambil shop hourly: " . ($res['message'] ?? $res['error']));
        }
        
        $list = $this->hourlyRows($res);
        $run->total_received += count($list);
        
        foreach ($list as $d) {
            $hour = is_array($d) ? ($d['hour'] ?? null) : null;
            if (! is_numeric($hour) || (int) $hour < 0 || (int) $hour > 23
                || (isset($d['date']) && $this->normalizeAdsMetricDate($d['date']) !== $date)) {
                continue;
            }
            
            MarketplaceAdsHourlyPerformance::updateOrCreate(
                [
                    'store_id' => $store->id,
                    'campaign_id' => null,
                    'channel_campaign_id' => '-',
                    'performance_date' => Carbon::parse($date)->format('Y-m-d 00:00:00'),
                    'performance_hour' => (int) $hour,
                ],
                [
                    'impression' => $d['impression'] ?? 0,
                    'clicks'     => $d['clicks'] ?? $d['click'] ?? 0,
                    'ctr'        => $d['ctr'] ?? null,
                    'expense'    => $d['expense'] ?? 0,
                    'broad_gmv'  => $d['broad_gmv'] ?? $d['broad_order_amount'] ?? 0,
                    'broad_order'=> $d['broad_order'] ?? 0,
                    'broad_roi'  => $d['broad_roi'] ?? null,
                    'conversion_rate' => $d['conversion_rate'] ?? null,
                    'cpc'        => $d['cpc'] ?? null,
                    'direct_gmv' => $d['direct_gmv'] ?? 0,
                    'direct_roi' => $d['direct_roi'] ?? null,
                    'raw_response'=> $d,
                    'synced_at'   => now(),
                ]
            );
            $run->total_updated++;
        }
    }

    public function syncGmsDailyPerformance(Store $store, string $dateFrom, string $dateTo, MarketplaceAdsSyncRun $run, bool $includeItems = true): bool
    {
        // The store-level endpoint also covers campaigns that have ended or
        // have not yet been discovered locally. It needs no campaign ID.
        Log::info("[ShopeeAdsSync] GMS sync for store {$store->id}: {$dateFrom} to {$dateTo}.");
        
        $start = Carbon::parse($dateFrom);
        $end = Carbon::parse($dateTo);
        $days = $start->diffInDays($end) + 1;
        $hasFailure = false;
        
        for ($i = 0; $i < $days; $i++) {
            $currentCarbon = $start->copy()->addDays($i);
            // Endpoint GMS menerima format DD-MM-YYYY.
            $dCurrent = $currentCarbon->format('d-m-Y');
            $dbCurrent = $currentCarbon->format('Y-m-d');

            // Resume-aware: hari historis yang BARU SAJA ditarik (≤2 jam lalu)
            // dilewati — retry setelah rate limit tidak mengulang dari nol.
            // 7 hari terakhir selalu ditarik (jendela revisi atribusi Shopee).
            if ($currentCarbon->lt(now()->subDays(7)->startOfDay())) {
                $freshGms = MarketplaceAdCampaignDaily::where('store_id', $store->id)
                    ->where('channel_campaign_id', 'GMS-' . $store->id)
                    ->where('date', $dbCurrent)
                    ->where('updated_at', '>=', now()->subHours(2))
                    ->exists();
                if ($freshGms) {
                    continue;
                }
            }

            usleep(120000); // jeda kecil antar hari (pace utama sudah di ShopeeAdsApiService)
            
            // 1. Campaign Performance (1 API call per day for global GMS)
            try {
                // campaign_id bersifat opsional untuk mengambil performa GMS tingkat toko.
                $run->total_requests++;
                $res = $this->api->getGmsCampaignPerformance($store, null, $dCurrent, $dCurrent);
                
                if (!empty($res['error'])) {
                    $hasFailure = true;
                    Log::warning("[ShopeeAdsSync] GMS Campaign API error: " . ($res['message'] ?? $res['error']));
                } elseif (data_get($res, 'response.report') === []) {
                    $hasFailure = $hasFailure || MarketplaceAdCampaignDaily::where('store_id', $store->id)
                        ->where('channel_campaign_id', 'GMS-'.$store->id)->where('date', $dbCurrent)->where('expense', '>', 0)->exists();
                } elseif (! is_array(data_get($res, 'response.report')) || ! is_numeric(data_get($res, 'response.report.expense'))) {
                    // An absent report cannot prove that a previously stored
                    // GMS spend is zero. Preserve it and retry via health.
                    $hasFailure = true;
                    Log::warning('[ShopeeAdsSync] GMS daily report incomplete', ['store_id' => $store->id, 'date' => $dbCurrent]);
                } else {
                    $report = $res['response']['report'];
                    
                    // Pastikan ada parent campaign untuk GMS agar muncul di Daftar Kampanye
                    \App\Models\MarketplaceAdCampaign::updateOrCreate(
                        ['store_id' => $store->id, 'channel_campaign_id' => 'GMS-' . $store->id],
                        [
                            'campaign_name' => 'GMV Max (Semua Produk)',
                            'bidding_method' => 'auto',
                            'status' => 'ONGOING',
                            'synced_at' => now(),
                        ]
                    );
                    
                    // Simpan per hari dengan ID dummy untuk global GMS
                    MarketplaceAdCampaignDaily::updateOrCreate(
                        [
                            'store_id' => $store->id,
                            'channel_campaign_id' => 'GMS-' . $store->id,
                            'date' => $dbCurrent,
                        ],
                        [
                            'impressions'  => $report['impression'] ?? 0,
                            'clicks'       => $report['clicks'] ?? $report['click'] ?? 0,
                            'expense'      => $report['expense'] ?? 0,
                            'broad_order'  => $report['broad_order'] ?? 0,
                            'broad_order_amount'  => $report['broad_order_amount'] ?? 0,
                            'direct_order_amount' => $report['direct_order_amount'] ?? 0,
                            'broad_gmv'    => $report['broad_gmv'] ?? 0,
                            'direct_order' => $report['direct_order'] ?? 0,
                            'direct_gmv'   => $report['direct_gmv'] ?? (isset($report['expense'], $report['direct_roi']) ? $report['expense'] * $report['direct_roi'] : 0),
                            'cpc'          => $report['cpc'] ?? null,
                            'raw_json'     => $report,
                        ]
                    );
                }
            } catch (\App\Exceptions\ShopeeAdsRateLimitException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $hasFailure = true;
                Log::warning("[ShopeeAdsSync] GMS Campaign Sync failed: " . $e->getMessage());
            }

            if (! $includeItems) {
                continue;
            }

            // 2. Item Performance
            usleep(120000);
            try {
                $run->total_requests++;
                $resItem = $this->api->getGmsItemPerformance($store, null, $dCurrent, $dCurrent);
                
                if (!empty($resItem['error'])) {
                    $hasFailure = true;
                    Log::warning("[ShopeeAdsSync] GMS Item API error: " . ($resItem['message'] ?? $resItem['error']));
                } elseif (!empty($resItem['response']['result_list'])) {
                    $itemList = $resItem['response']['result_list'];
                    
                    foreach ($itemList as $item) {
                        $channelItemId = $item['item_id'] ?? null;
                        $report = $item['report'] ?? [];
                        
                        if (empty($channelItemId) || empty($report)) continue;
                        
                        \App\Models\MarketplaceAdsItemDaily::updateOrCreate(
                            [
                                'store_id' => $store->id,
                                'channel_campaign_id' => 'GMS-' . $store->id,
                                'channel_item_id' => $channelItemId,
                                'date' => $dbCurrent,
                            ],
                            [
                                'impressions'  => $report['impression'] ?? 0,
                                'clicks'       => $report['clicks'] ?? $report['click'] ?? 0,
                                'expense'      => $report['expense'] ?? 0,
                                'broad_order'  => $report['broad_order'] ?? 0,
                                'broad_gmv'    => $report['broad_gmv'] ?? $report['broad_order_amount'] ?? 0,
                                'direct_order' => $report['direct_order'] ?? 0,
                                'direct_gmv'   => $report['direct_gmv'] ?? (isset($report['expense'], $report['direct_roi']) ? $report['expense'] * $report['direct_roi'] : ($report['direct_order_amount'] ?? 0)),
                                'cpc'          => $report['cpc'] ?? null,
                                'raw_json'     => $report,
                            ]
                        );
                    }
                }
            } catch (\App\Exceptions\ShopeeAdsRateLimitException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $hasFailure = true;
                Log::warning("[ShopeeAdsSync] GMS Item Sync failed: " . $e->getMessage());
            }
        }

        return ! $hasFailure;
    }
}
