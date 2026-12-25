<?php

namespace App\Console\Commands\Marketplace;

use Illuminate\Console\Command;

class SyncAdsDailyCommand extends Command
{
    protected $signature = 'marketplace:sync-ads-daily {--days=3 : Jumlah hari termasuk hari ini, maksimal 180}';

    protected $description = 'Antrekan sinkronisasi iklan harian Shopee melalui jalur CPC dan GMV Max.';

    public function handle(): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT);
        if ($days === false || $days < 1 || $days > 180) {
            $this->error('--days harus antara 1 dan 180.');

            return self::INVALID;
        }

        return $this->call('marketplace:sync-ads', [
            '--from' => now()->subDays($days - 1)->toDateString(),
            '--to' => now()->toDateString(),
            '--backfill' => true,
        ]);
    }
}
