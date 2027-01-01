<?php

namespace App\Console\Commands\Marketplace;

use App\Models\Store;
use App\Models\TikTokBusinessAuthorization;
use App\Services\Marketplace\Ads\TikTokGmvMaxReportService;
use App\Services\Marketplace\Ads\TikTokGmvMaxSyncException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class SyncTikTokGmvMaxCommand extends Command
{
    protected $signature = 'marketplace:sync-tiktok-gmv-max
        {--store= : ID toko lokal}
        {--from= : Tanggal mulai YYYY-MM-DD}
        {--to= : Tanggal akhir YYYY-MM-DD}
        {--days=8 : Jumlah hari terakhir jika --from tidak diisi}';

    protected $description = 'Sinkronkan biaya GMV Max dari TikTok Business API';

    public function handle(TikTokGmvMaxReportService $service): int
    {
        $connections = config('tiktok_business.connections', []);
        if ($connections === []) {
            $this->error('Koneksi TikTok Business belum dikonfigurasi.');

            return self::FAILURE;
        }
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT);
        if (! $days || $days < 1 || $days > 366) {
            $this->error('Jumlah hari harus antara 1 dan 366.');

            return self::FAILURE;
        }
        $from = $this->option('from') ?: now()->subDays($days - 1)->toDateString();
        $to = $this->option('to') ?: now()->toDateString();
        try {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $from);
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $to);
            if (! $start || ! $end || $start->toDateString() !== $from || $end->toDateString() !== $to || $start->gt($end)) {
                throw new \InvalidArgumentException;
            }
        } catch (Throwable) {
            $this->error('Rentang tanggal tidak valid.');

            return self::FAILURE;
        }
        $failed = false;
        foreach ($connections as $storeId => $connection) {
            if ($this->option('store') && (string) $storeId !== (string) $this->option('store')) {
                continue;
            }
            try {
                $store = Store::findOrFail($storeId);
                if (! empty($connection['authorization_id'])) {
                    $authorization = TikTokBusinessAuthorization::find($connection['authorization_id']);
                    $advertiserIds = array_map('strval', $authorization?->advertiser_ids ?? []);
                    if (! $authorization || $authorization->status !== 'connected'
                        || ! $authorization->access_token
                        || ! in_array((string) ($connection['advertiser_id'] ?? ''), $advertiserIds, true)) {
                        throw new TikTokGmvMaxSyncException('Koneksi TikTok Business atau Advertiser ID tidak valid.');
                    }
                    $connection['access_token'] = $authorization->access_token;
                }
                $count = $service->sync($store, $connection, $start, $end);
                $this->info("Toko {$storeId}: {$count} hari disinkronkan.");
            } catch (TikTokGmvMaxSyncException $e) {
                $failed = true;
                $this->error("Toko {$storeId}: ".$e->getMessage());
            } catch (Throwable $e) {
                $failed = true;
                $this->error("Toko {$storeId}: sinkronisasi gagal (".get_class($e).').');
            }
        }
        if ($this->option('store') && ! isset($connections[$this->option('store')])) {
            $this->error('Toko belum dikonfigurasi untuk TikTok Business.');

            return self::FAILURE;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
