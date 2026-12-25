<?php

namespace App\Services\Marketplace\Ads;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MarketplaceAdsDataQualityService
{
    private const MAX_CHECKED_DAYS = 366;

    public function __construct(private MarketplaceAdsSyncHealthService $health) {}

    /**
     * Assess each store/day using the selected spend fact and sync coverage.
     * Missing coverage never establishes a verified zero.
     *
     * @return array{total:array,days:array,stores:array}
     */
    public function evaluate(array $filters, array $facts): array
    {
        $ids = $filters['store_ids'];
        $from = Carbon::parse($filters['date_from'])->startOfDay();
        $to = Carbon::parse($filters['date_to'])->startOfDay();
        $checkedFrom = $to->copy()->subDays(self::MAX_CHECKED_DAYS - 1);
        if ($checkedFrom->lt($from)) {
            $checkedFrom = $from->copy();
        }
        $omitted = (int) $from->diffInDays($checkedFrom);
        $stores = DB::table('stores as st')->leftJoin('channels as ch', 'ch.id', '=', 'st.channel_id')
            ->whereIn('st.id', $ids)->pluck('ch.code', 'st.id');
        $factsByDay = [];
        foreach ($facts as $fact) {
            $factsByDay[$fact['store_id']][$fact['date']] = $fact;
        }
        $coverage = [];
        $needed = [];
        foreach ($stores as $id => $channel) {
            $needed[$id] = match (strtolower(trim((string) $channel))) {
                'shopee', 'shp' => [MarketplaceAdsSyncHealthService::SHOPEE_DAILY, MarketplaceAdsSyncHealthService::SHOPEE_GMS, MarketplaceAdsSyncHealthService::SHOPEE_WALLET],
                'tiktok', 'ttk', 'tkt', 'tt' => [MarketplaceAdsSyncHealthService::TIKTOK_FINANCE],
                default => [],
            };
        }
        $dayCount = (int) $checkedFrom->diffInDays($to) + 1;
        $covered = [];
        if ($ids !== [] && Schema::hasTable('marketplace_ads_sync_health_runs')) {
            // Repeated attempts for the same range only need their latest run.
            $latest = DB::table('marketplace_ads_sync_health_runs')->whereIn('store_id', $ids)
                ->where('date_from', '<=', $to->toDateString())
                ->where('date_to', '>=', $checkedFrom->toDateString())
                ->whereIn('source', [
                    MarketplaceAdsSyncHealthService::SHOPEE_DAILY,
                    MarketplaceAdsSyncHealthService::SHOPEE_GMS,
                    MarketplaceAdsSyncHealthService::SHOPEE_WALLET,
                    MarketplaceAdsSyncHealthService::TIKTOK_FINANCE,
                ])
                ->groupBy('store_id', 'source', 'date_from', 'date_to')
                ->selectRaw('MAX(id) AS id');
            $runs = DB::table('marketplace_ads_sync_health_runs as runs')
                ->joinSub($latest, 'latest', 'latest.id', '=', 'runs.id')
                ->select('runs.*')->orderByDesc('runs.id')->cursor();
            foreach ($runs as $run) {
                if (! in_array($run->source, $needed[$run->store_id] ?? [], true)
                    || ($covered[$run->store_id][$run->source] ?? 0) >= $dayCount) {
                    continue;
                }
                $start = Carbon::parse($run->date_from)->startOfDay();
                $end = Carbon::parse($run->date_to)->startOfDay();
                if ($start->lt($checkedFrom)) {
                    $start = $checkedFrom->copy();
                }
                if ($end->gt($to)) {
                    $end = $to->copy();
                }
                for ($day = $start; $day->lte($end); $day->addDay()) {
                    $date = $day->toDateString();
                    if (! isset($coverage[$run->store_id][$run->source][$date])) {
                        $coverage[$run->store_id][$run->source][$date] = $this->health->stateForDate($run, $date);
                        $covered[$run->store_id][$run->source] = ($covered[$run->store_id][$run->source] ?? 0) + 1;
                    }
                }
            }
        }

        $total = $this->counts();
        $days = [];
        $byStore = [];
        foreach ($stores as $id => $channel) {
            $byStore[$id] = $this->counts();
            $byStore[$id]['missing'] += $omitted;
            $total['missing'] += $omitted;
        }
        for ($day = $checkedFrom->copy(); $day->lte($to); $day->addDay()) {
            $date = $day->toDateString();
            $days[$date] = $this->counts();
            foreach ($stores as $id => $channel) {
                $state = $this->cellState(
                    strtolower(trim((string) $channel)),
                    $date,
                    $factsByDay[$id][$date] ?? null,
                    $coverage[$id] ?? [],
                );
                $days[$date][$state]++;
                $byStore[$id][$state]++;
                $total[$state]++;
            }
            $days[$date] = $this->finish($days[$date]);
        }

        return [
            'total' => $this->finish($total) + ['checked_from' => $checkedFrom->toDateString(), 'truncated' => $omitted > 0],
            'days' => $days,
            'stores' => array_map(fn (array $counts): array => $this->finish($counts), $byStore),
        ];
    }

    private function cellState(string $channel, string $date, ?array $fact, array $coverage): string
    {
        $daily = $coverage[MarketplaceAdsSyncHealthService::SHOPEE_DAILY][$date] ?? 'missing';
        $gms = $coverage[MarketplaceAdsSyncHealthService::SHOPEE_GMS][$date] ?? 'missing';
        $wallet = $coverage[MarketplaceAdsSyncHealthService::SHOPEE_WALLET][$date] ?? 'missing';
        $finance = $coverage[MarketplaceAdsSyncHealthService::TIKTOK_FINANCE][$date] ?? 'missing';
        $todayOrFuture = $date >= now()->toDateString();

        if ($fact !== null) {
            if (($fact['is_estimate'] ?? false) || $todayOrFuture) {
                return 'estimated';
            }
            $healthy = in_array($channel, ['shopee', 'shp'], true) ? $daily === 'healthy' && $gms === 'healthy' : $finance === 'healthy';

            return $healthy && ($fact['source'] ?? '') !== 'settlement_fallback' ? 'available' : 'estimated';
        }
        $checked = match ($channel) {
            'shopee', 'shp' => $daily === 'healthy' && $gms === 'healthy' && $wallet === 'healthy',
            'tiktok', 'ttk', 'tkt', 'tt' => $finance === 'healthy',
            default => false,
        };
        if (! $checked) {
            return 'missing';
        }

        return $todayOrFuture ? 'estimated' : 'zero';
    }

    private function counts(): array
    {
        return ['available' => 0, 'zero' => 0, 'estimated' => 0, 'missing' => 0];
    }

    private function finish(array $counts): array
    {
        $known = $counts['available'] + $counts['zero'] + $counts['estimated'];
        $status = match (true) {
            $known === 0 => 'unavailable',
            $counts['missing'] > 0 => 'partial',
            $counts['estimated'] > 0 => 'estimated',
            $counts['available'] === 0 => 'zero',
            default => 'complete',
        };

        return $counts + ['status' => $status, 'has_data' => $known > 0, 'is_complete' => in_array($status, ['complete', 'zero'], true)];
    }
}
