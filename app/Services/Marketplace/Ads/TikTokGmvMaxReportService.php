<?php

namespace App\Services\Marketplace\Ads;

use App\Models\MarketplaceAdsDaily;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class TikTokGmvMaxReportService
{
    private const ENDPOINT = 'https://business-api.tiktok.com/open_api/v2.0/gmv_max/report/get/';

    public function __construct(private MarketplaceAdsSyncHealthService $health) {}

    /**
     * Sync an authorized shop's overview in the ad account's day and currency.
     * The caller must explicitly specify whether cost includes tax.
     */
    public function sync(Store $store, array $connection, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $store->loadMissing('channel');
        if (! $store->is_active || ! $store->channel()
            ->forMarketplacePlatform('tiktok')->exists()) {
            throw new TikTokGmvMaxSyncException('Toko harus TikTok aktif.');
        }
        foreach (['access_token', 'advertiser_id', 'shop_id', 'cost_includes_tax'] as $key) {
            if (! array_key_exists($key, $connection) || $connection[$key] === '') {
                throw new TikTokGmvMaxSyncException('Konfigurasi TikTok Business belum lengkap: '.$key);
            }
        }
        if (! is_bool($connection['cost_includes_tax']) || $from->gt($to)) {
            throw new TikTokGmvMaxSyncException('Basis pajak atau rentang tanggal tidak valid.');
        }

        $updated = 0;
        for ($start = $from->startOfDay(); $start->lte($to); $start = $end->addDay()) {
            $end = $start->addDays(29)->min($to)->startOfDay();
            $this->health->track($store->id, MarketplaceAdsSyncHealthService::TIKTOK_GMV_MAX,
                $start->toDateString(), $end->toDateString(), function () use ($store, $start, $end, $connection, &$updated): int {
                    $rows = [];
                    $page = 1;
                    do {
                        $response = Http::acceptJson()->withHeaders(['Access-Token' => $connection['access_token']])
                            ->timeout(30)->get(self::ENDPOINT, [
                                'advertiser_id' => (string) $connection['advertiser_id'],
                                'store_ids' => json_encode([(string) $connection['shop_id']]),
                                'report_type' => 'OVERVIEW',
                                'start_date' => $start->toDateString(),
                                'end_date' => $end->toDateString(),
                                'dimensions' => json_encode(['advertiser_id', 'stat_time_day']),
                                'metrics' => json_encode(['cost', 'currency', 'orders', 'gross_revenue']),
                                'page' => $page,
                                'page_size' => 1000,
                            ]);
                        $body = $response->json();
                        if (! $response->successful() || ! is_array($body) || (string) ($body['code'] ?? '') !== '0') {
                            // Never include tokens or raw request URLs in errors.
                            throw new TikTokGmvMaxSyncException('TikTok GMV Max API gagal (HTTP '.$response->status().', code '.($body['code'] ?? 'unknown').').');
                        }
                        $list = data_get($body, 'data.list');
                        $totalPages = data_get($body, 'data.page_info.total_page');
                        if (! is_array($list) || ! is_numeric($totalPages) || $totalPages < 0 || $totalPages > 1000) {
                            throw new TikTokGmvMaxSyncException('Respons GMV Max tidak memiliki pagination yang valid.');
                        }
                        foreach ($list as $row) {
                            $day = substr((string) data_get($row, 'dimensions.stat_time_day'), 0, 10);
                            $cost = data_get($row, 'metrics.cost');
                            $currency = strtoupper((string) data_get($row, 'metrics.currency'));
                            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day < $start->toDateString()
                                || $day > $end->toDateString() || ! is_numeric($cost) || (float) $cost < 0
                                || $currency !== 'IDR' || isset($rows[$day])) {
                                throw new TikTokGmvMaxSyncException('Data GMV Max tidak valid, duplikat, atau mata uang bukan IDR.');
                            }
                            $rows[$day] = $row;
                        }
                        $page++;
                    } while ($page <= (int) $totalPages);

                    // A complete overview response may omit days with no spend. Persist
                    // those days explicitly, and clear an older positive snapshot if
                    // TikTok now reports zero for it.
                    for ($dayCursor = $start; $dayCursor->lte($end); $dayCursor = $dayCursor->addDay()) {
                        $rows[$dayCursor->toDateString()] ??= null;
                    }
                    $rate = (float) config('marketplace.ads_vat_percent', 11) / 100;
                    DB::transaction(function () use ($store, $rows, $connection, $rate, &$updated): void {
                        foreach ($rows as $day => $row) {
                            $record = MarketplaceAdsDaily::where('store_id', $store->id)->whereDate('date', $day)->lockForUpdate()->first();
                            $cost = (float) data_get($row, 'metrics.cost');
                            $spend = $connection['cost_includes_tax'] ? $cost / (1 + $rate) : $cost;
                            $values = [
                                'spend' => round($spend, 2),
                                'orders' => max(0, (int) data_get($row, 'metrics.orders', 0)),
                                'gmv' => max(0, (float) data_get($row, 'metrics.gross_revenue', 0)),
                                'raw_json' => ['source' => 'tiktok_business_gmv_max', 'report' => $row],
                            ];
                            if ($record) {
                                $record->update($values);
                            } else {
                                MarketplaceAdsDaily::create($values + ['store_id' => $store->id, 'date' => $day]);
                            }
                            $updated++;
                        }
                    });

                    return count($rows);
                });
        }

        return $updated;
    }
}
