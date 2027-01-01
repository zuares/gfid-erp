<?php

namespace App\Console\Commands\Marketplace;

use App\Jobs\ShopeeAdsSyncJob;
use App\Models\Store;
use App\Services\Marketplace\Ads\MarketplaceAdsSyncHealthService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class AdsSyncHealthCommand extends Command
{
    protected $signature = 'marketplace:ads-sync-health
        {--days=3 : Jumlah hari termasuk hari ini, maksimal 7}
        {--store= : Batasi satu toko}
        {--repair : Antrekan sinkronisasi untuk tanggal yang perlu diperbaiki}
        {--refresh-daily : Segarkan total harian Shopee hari ini dan kemarin setiap jam}';

    protected $description = 'Periksa cakupan sinkronisasi iklan Shopee dan TikTok per toko dan tanggal.';

    public function handle(MarketplaceAdsSyncHealthService $health): int
    {
        $days = (int) $this->option('days');
        if ($days < 1 || $days > 7) {
            $this->error('--days harus antara 1 dan 7.');

            return self::INVALID;
        }
        if ($this->option('store') !== null && (! ctype_digit((string) $this->option('store')) || (int) $this->option('store') < 1)) {
            $this->error('--store harus berupa ID toko yang valid.');

            return self::INVALID;
        }

        $to = now()->toDateString();
        $from = now()->subDays($days - 1)->toDateString();
        $stores = Store::query()->with('channel')
            ->where('status', 'active')->where('is_active', true)
            ->when($this->option('store'), fn ($query, $id) => $query->whereKey((int) $id))
            ->get();
        $unhealthy = false;
        $rows = [];
        $sourcesChecked = 0;

        foreach ($stores as $store) {
            $sourceList = match (strtolower(trim((string) $store->channel?->code))) {
                'shopee', 'shp' => [MarketplaceAdsSyncHealthService::SHOPEE_DAILY, MarketplaceAdsSyncHealthService::SHOPEE_GMS, MarketplaceAdsSyncHealthService::SHOPEE_WALLET],
                'tiktok', 'ttk', 'tkt', 'tt' => [MarketplaceAdsSyncHealthService::TIKTOK_FINANCE, MarketplaceAdsSyncHealthService::TIKTOK_GMV_MAX],
                default => [],
            };

            foreach ($sourceList as $source) {
                $sourcesChecked++;
                $coverage = $health->coverage($store->id, $source, $from, $to);
                $retryDates = [];
                foreach ($coverage as $date => $day) {
                    if ($day['state'] !== 'healthy') {
                        $unhealthy = true;
                        $rows[] = [$store->id, $source, $date, $day['state'], $day['error_type'] ?? '—', $day['last_attempt_at'] ?? '—'];
                        if ($day['retryable']) {
                            $retryDates[] = $date;
                        }
                    } elseif ($this->option('refresh-daily')
                        && in_array($source, [MarketplaceAdsSyncHealthService::SHOPEE_DAILY, MarketplaceAdsSyncHealthService::SHOPEE_GMS], true)
                        && $date >= now()->subDay()->toDateString()
                        && $day['last_attempt_at'] !== null
                        && Carbon::parse($day['last_attempt_at'])->lte(now()->subHour())) {
                        // Refresh only the shop total. Campaigns and balances
                        // remain on the regular daily sync schedule.
                        $retryDates[] = $date;
                    }
                }

                if (! $this->option('repair') || $retryDates === []) {
                    continue;
                }

                // One contiguous window per store/source per pass limits API load.
                $windowFrom = $windowTo = array_shift($retryDates);
                foreach ($retryDates as $date) {
                    if (Carbon::parse($windowTo)->addDay()->toDateString() !== $date) {
                        break;
                    }
                    $windowTo = $date;
                }
                $key = "marketplace:ads-health:repair:{$store->id}:{$source}";
                if (! Cache::add($key, true, MarketplaceAdsSyncHealthService::RETRY_COOLDOWN_MINUTES * 60)) {
                    continue;
                }

                try {
                    if ($source === MarketplaceAdsSyncHealthService::SHOPEE_DAILY) {
                        ShopeeAdsSyncJob::dispatch($store, Carbon::parse($windowFrom), Carbon::parse($windowTo), false, true, true);
                    } elseif ($source === MarketplaceAdsSyncHealthService::SHOPEE_GMS) {
                        ShopeeAdsSyncJob::dispatch($store, Carbon::parse($windowFrom), Carbon::parse($windowTo), false, true, false, true);
                    } elseif ($source === MarketplaceAdsSyncHealthService::TIKTOK_GMV_MAX) {
                        if (Artisan::call('marketplace:sync-tiktok-gmv-max', [
                            '--store' => (string) $store->id, '--from' => $windowFrom, '--to' => $windowTo,
                        ]) !== self::SUCCESS) {
                            throw new \RuntimeException('Sinkronisasi GMV Max gagal.');
                        }
                    } else {
                        $command = $source === MarketplaceAdsSyncHealthService::SHOPEE_WALLET
                            ? 'marketplace:sync-shopee-wallet-transactions'
                            : 'marketplace:sync-tiktok-financial-transactions';
                        $options = ['--from' => $windowFrom, '--to' => $windowTo, '--store_id' => (string) $store->id];
                        if ($source === MarketplaceAdsSyncHealthService::TIKTOK_FINANCE) {
                            $options['--source'] = 'all';
                        }
                        if (Artisan::call($command, $options) !== self::SUCCESS) {
                            throw new \RuntimeException('Perintah antre sinkronisasi gagal.');
                        }
                        if (! str_contains(Artisan::output(), 'SUMMARY queued=1')) {
                            $this->line("Pemulihan toko {$store->id} {$source} dilewati karena antrean aktif atau toko tidak cocok.");
                            continue;
                        }
                    }
                    $this->line("Antrean pemulihan toko {$store->id} {$source} {$windowFrom} s/d {$windowTo}.");
                } catch (\Throwable $exception) {
                    Cache::forget($key);
                    Log::warning('Antrean pemulihan iklan gagal', [
                        'store_id' => $store->id, 'source' => $source, 'exception' => class_basename($exception),
                    ]);
                    $this->error("Antrean pemulihan toko {$store->id} {$source} gagal.");
                }
            }
        }

        if ($sourcesChecked === 0) {
            $this->warn('Tidak ada toko Shopee atau TikTok aktif yang cocok.');

            return self::FAILURE;
        }

        foreach ($health->queueHealth() as $queue => $queueState) {
            if ($queueState['stale']) {
                $unhealthy = true;
                $this->warn("Antrean {$queue} tertunda {$queueState['oldest_minutes']} menit ({$queueState['pending']} job).");
                Log::warning('Antrean sinkronisasi iklan tertunda', ['queue' => $queue] + $queueState);
            }
        }

        if ($rows !== []) {
            $this->table(['Toko', 'Sumber', 'Tanggal', 'Status', 'Jenis masalah', 'Percobaan terakhir'], $rows);
            Log::warning('Cakupan sinkronisasi iklan belum lengkap', ['period_from' => $from, 'period_to' => $to, 'days_count' => count($rows)]);
        } elseif (! $unhealthy) {
            $this->info('Cakupan sinkronisasi iklan sehat untuk periode yang diperiksa.');
        }

        return $unhealthy ? self::FAILURE : self::SUCCESS;
    }
}
