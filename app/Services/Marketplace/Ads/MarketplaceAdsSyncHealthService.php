<?php

namespace App\Services\Marketplace\Ads;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class MarketplaceAdsSyncHealthService
{
    public const SHOPEE_DAILY = 'shopee_ads_daily';
    public const SHOPEE_GMS = 'shopee_gms_daily';
    public const SHOPEE_WALLET = 'shopee_wallet';
    public const TIKTOK_FINANCE = 'tiktok_finance';
    public const TIKTOK_GMV_MAX = 'tiktok_gmv_max';
    public const TODAY_STALE_MINUTES = 120;
    public const RETRY_COOLDOWN_MINUTES = 60;
    public const RUN_STALE_MINUTES = 90;

    /**
     * Record the requested range even when the provider returns no transactions.
     * A truncated response never establishes complete coverage.
     */
    public function track(int $storeId, string $source, string $from, string $to, callable $callback): mixed
    {
        $id = DB::table('marketplace_ads_sync_health_runs')->insertGetId([
            'store_id' => $storeId,
            'source' => $source,
            'date_from' => $from,
            'date_to' => $to,
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $result = $callback();
            $partial = $result === false || (is_array($result) && (($result['truncated'] ?? false) || ($result['partial'] ?? false)));
            $status = $partial ? 'partial' : 'success';
            DB::table('marketplace_ads_sync_health_runs')->where('id', $id)->update([
                'status' => $status,
                'error_type' => $partial ? (is_array($result) && ($result['truncated'] ?? false) ? 'pagination_truncated' : 'component_incomplete') : null,
                'finished_at' => now(),
            ]);
            if ($partial && is_array($result) && ! empty($result['covered_dates'])) {
                // Keep verified days healthy even when the provider omitted
                // other dates in the same response.
                $rows = [];
                foreach (array_unique($result['covered_dates']) as $date) {
                    if ($date < $from || $date > $to) {
                        continue;
                    }
                    $rows[] = [
                        'store_id' => $storeId, 'source' => $source, 'date_from' => $date, 'date_to' => $date,
                        'status' => 'success', 'started_at' => now(), 'finished_at' => now(),
                    ];
                }
                foreach (array_chunk($rows, 100) as $chunk) {
                    DB::table('marketplace_ads_sync_health_runs')->insert($chunk);
                }
            }

            return $result;
        } catch (\Throwable $exception) {
            $errorType = $this->errorType($exception);
            DB::table('marketplace_ads_sync_health_runs')->where('id', $id)->update([
                'status' => 'error',
                'error_type' => $errorType,
                'finished_at' => now(),
            ]);
            Log::warning('Sinkronisasi iklan gagal', [
                'store_id' => $storeId, 'source' => $source, 'date_from' => $from,
                'date_to' => $to, 'error_type' => $errorType,
            ]);

            throw $exception;
        }
    }

    private function errorType(\Throwable $exception): string
    {
        $message = strtolower($exception->getMessage());
        if (preg_match('/429|rate.?limit|too many requests|throttl/', $message)) {
            return 'rate_limited';
        }
        if (preg_match('/401|403|unauthori[sz]ed|forbidden|(?:token|credential).*(?:expired|invalid|kedaluwarsa)/', $message)) {
            return 'authentication';
        }

        return class_basename($exception);
    }

    /** @return array<string, array{state:string,last_attempt_at:?string,error_type:?string,retryable:bool}> */
    public function coverage(int $storeId, string $source, string $from, string $to): array
    {
        $runs = DB::table('marketplace_ads_sync_health_runs')
            ->where('store_id', $storeId)->where('source', $source)
            ->where('date_from', '<=', $to)->where('date_to', '>=', $from)
            ->orderByDesc('id')->get();
        $days = [];
        for ($day = Carbon::parse($from)->startOfDay(); $day->toDateString() <= $to; $day->addDay()) {
            $date = $day->toDateString();
            $run = $runs->first(fn ($row) => $row->date_from <= $date && $row->date_to >= $date);
            $started = $run ? Carbon::parse($run->started_at) : null;
            $state = $this->stateForDate($run, $date);
            $cooldown = $started && $started->gt(now()->subMinutes(self::RETRY_COOLDOWN_MINUTES));
            $days[$date] = [
                'state' => $state,
                'last_attempt_at' => $started?->toDateTimeString(),
                'error_type' => $run?->error_type,
                'retryable' => ! in_array($state, ['healthy', 'running'], true) && ! $cooldown,
            ];
        }

        return $days;
    }

    public function stateForDate(?object $run, string $date): string
    {
        if (! $run) {
            return 'missing';
        }
        $started = Carbon::parse($run->started_at);
        $finished = $run->finished_at ? Carbon::parse($run->finished_at) : null;

        return match ($run->status) {
            'running' => $started->lt(now()->subMinutes(self::RUN_STALE_MINUTES)) ? 'stale' : 'running',
            'error' => 'error',
            'partial' => 'partial',
            'success' => $this->isFresh($date, now()->toDateString(), $finished) ? 'healthy' : 'stale',
            default => 'error',
        };
    }

    private function isFresh(string $date, string $today, ?Carbon $finished): bool
    {
        if (! $finished) {
            return false;
        }
        if ($date === $today) {
            return $finished->gte(now()->subMinutes(self::TODAY_STALE_MINUTES));
        }

        // A run made during the day needs one refresh after midnight.
        return $finished->gte(Carbon::parse($date)->addDay()->startOfDay());
    }

    /** @return array<string, array{pending:int,oldest_minutes:int,stale:bool}> */
    public function queueHealth(): array
    {
        $queues = [];
        foreach (['ads' => config('queue.default'), 'heavy' => 'heavy'] as $queue => $connection) {
            $config = config("queue.connections.{$connection}", []);
            if (($config['driver'] ?? null) !== 'database') {
                continue;
            }
            $database = $config['connection'] ?? config('database.default');
            $table = $config['table'] ?? 'jobs';
            if (! Schema::connection($database)->hasTable($table)) {
                continue;
            }
            $row = DB::connection($database)->table($table)->where('queue', $queue)
                ->where(function ($query): void {
                    $query->where('payload', 'like', '%ShopeeAdsSyncJob%')
                        ->orWhere('payload', 'like', '%SyncShopeeWalletTransactionsJob%')
                        ->orWhere('payload', 'like', '%SyncTikTokFinancialTransactionsJob%');
                })
                ->selectRaw('COUNT(*) AS pending, MIN(created_at) AS oldest')->first();
            $age = $row->oldest ? max(0, (int) floor((now()->timestamp - (int) $row->oldest) / 60)) : 0;
            $queues[$queue] = ['pending' => (int) $row->pending, 'oldest_minutes' => $age, 'stale' => $age >= self::RUN_STALE_MINUTES];
        }

        return $queues;
    }
}
