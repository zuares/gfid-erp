<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Store;
use App\Jobs\SyncMarketplaceReturns;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SyncMarketplaceReturnsCommand extends Command
{
    protected $signature = 'marketplace:sync-returns
        {--store= : Hanya toko tertentu (stores.id)}
        {--full : Sinkron ulang histori 12 bulan untuk memperbaiki data tersimpan}';
    protected $description = 'Sinkronisasi retur dari semua toko marketplace aktif';

    public function handle()
    {
        $storeId = $this->option('store');
        if ($storeId !== null && (! ctype_digit((string) $storeId) || (int) $storeId < 1)) {
            $this->error('--store harus berisi ID toko yang valid.');
            return self::FAILURE;
        }
        if ($this->option('full') && $storeId === null) {
            $this->error('--full memerlukan --store agar backfill hanya berjalan pada satu toko.');
            return self::FAILURE;
        }

        $this->info('Memulai sinkronisasi retur marketplace...');

        $stores = Store::with('channel')
            ->where('is_active', true)
            ->whereHas('channel', fn ($query) => $query->whereRaw(
                'LOWER(code) IN (?, ?, ?, ?, ?, ?)',
                ['shopee', 'shp', 'tiktok', 'tt', 'ttk', 'tkt']
            ))
            ->when($storeId, fn ($query) => $query->whereKey((int) $storeId))
            ->get();
        $queued = 0;
        $skipped = 0;

        foreach ($stores as $store) {
            try {
                if (blank($store->credential('access_token'))) {
                    $skipped++;
                    continue;
                }

                $statusKey = 'marketplace:returns:auto-sync:'.$store->id;
                $previousStatus = Cache::get($statusKey, []);
                Cache::put($statusKey, [
                    'state' => 'queued',
                    'queued_at' => now()->toISOString(),
                    'started_at' => null,
                    'finished_at' => null,
                    'last_success_at' => is_array($previousStatus) ? ($previousStatus['last_success_at'] ?? null) : null,
                    'error' => null,
                ], now()->addDays(7));
                SyncMarketplaceReturns::dispatch($store, null, null, (bool) $this->option('full'));
                $queued++;
            } catch (\Throwable $e) {
                $skipped++;
                $statusKey = 'marketplace:returns:auto-sync:'.$store->id;
                $previousStatus = Cache::get($statusKey, []);
                Cache::put($statusKey, [
                    'state' => 'failed',
                    'queued_at' => null,
                    'started_at' => null,
                    'finished_at' => now()->toISOString(),
                    'last_success_at' => is_array($previousStatus) ? ($previousStatus['last_success_at'] ?? null) : null,
                    'error' => mb_substr($e->getMessage(), 0, 500),
                ], now()->addDays(7));
                Log::warning('Could not queue scheduled marketplace return sync.', [
                    'store_id' => $store->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $this->info("{$queued} toko masuk antrean sinkronisasi retur; {$skipped} toko dilewati.");
        return self::SUCCESS;
    }
}
