<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Store;
use App\Jobs\SyncMarketplaceReturns;
use Illuminate\Support\Facades\Log;

class SyncMarketplaceReturnsCommand extends Command
{
    protected $signature = 'marketplace:sync-returns';
    protected $description = 'Sinkronisasi retur dari semua toko marketplace aktif';

    public function handle()
    {
        $this->info('Memulai sinkronisasi retur marketplace...');

        $stores = Store::with('channel')
            ->where('is_active', true)
            ->whereHas('channel', fn ($query) => $query->whereRaw(
                'LOWER(code) IN (?, ?, ?, ?, ?, ?)',
                ['shopee', 'shp', 'tiktok', 'tt', 'ttk', 'tkt']
            ))
            ->get();
        $queued = 0;
        $skipped = 0;

        foreach ($stores as $store) {
            try {
                if (blank($store->credential('access_token'))) {
                    $skipped++;
                    continue;
                }

                SyncMarketplaceReturns::dispatch($store);
                $queued++;
            } catch (\Throwable $e) {
                $skipped++;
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
