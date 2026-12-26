<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceAdsDaily;
use App\Models\Store;
use App\Services\Marketplace\TikTokShop\TikTokWalletAdCostService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MarketplaceIncomeAdSpendService
{
    public function summary(Request $request, bool $includeBreakdown = false): array
    {
        $useOrderDates = $request->filled('order_date_from') || $request->filled('order_date_to');
        $from = $request->input($useOrderDates ? 'order_date_from' : 'settlement_date_from');
        $to = $request->input($useOrderDates ? 'order_date_to' : 'settlement_date_to');
        $rate = (float) config('marketplace.ads_vat_percent', 11) / 100;

        $stores = Store::query()
            ->when($request->filled('store_id') && $request->input('store_id') !== 'all',
                fn ($q) => $q->whereKey($request->input('store_id')))
            ->when($request->filled('platform') && $request->input('platform') !== 'all',
                fn ($q) => $q->whereHas('channel', fn ($c) => $c->forMarketplacePlatform((string) $request->input('platform'))))
            ->pluck('id');
        $tiktokIds = Store::query()->whereIn('id', $stores)
            ->whereHas('channel', fn ($c) => $c->forMarketplacePlatform('tiktok'))->pluck('id');

        // Ads Daily is before tax. Resolve one source per store/day.
        $daily = MarketplaceAdsDaily::query()->whereIn('store_id', $stores)
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to))
            ->selectRaw('store_id, date, SUM(spend) as spend')
            ->groupBy('store_id', 'date')->get()
            ->keyBy(fn ($r) => $r->store_id.'|'.substr((string) $r->date, 0, 10));

        $settlements = collect();
        if ($tiktokIds->isNotEmpty() && Schema::hasColumn('marketplace_order_settlements', 'ad_cost')) {
            $dateExpr = $useOrderDates ? 'COALESCE(mo.ordered_at, mo.order_date)'
                : 'ms.settlement_time';
            // With no date filters, use the same order-day basis as the analytics view.
            if (! $from && ! $to) {
                $dateExpr = 'COALESCE(mo.ordered_at, mo.order_date)';
            }
            $settlementQuery = DB::table('marketplace_order_settlements as ms')
                ->join('marketplace_orders as mo', 'mo.id', '=', 'ms.order_id')
                ->whereIn('mo.store_id', $tiktokIds)->where('ms.ad_cost', '>', 0);
            $dateRange = static function ($q, string $column) use ($from, $to): void {
                if ($from) {
                    $q->where($column, '>=', $from);
                }
                if ($to) {
                    $q->where($column, '<=', $to.' 23:59:59.999999');
                }
            };
            if ($dateExpr === 'COALESCE(mo.ordered_at, mo.order_date)') {
                if ($from || $to) {
                    $settlementQuery->where(function ($q) use ($dateRange) {
                        $q->where(fn ($ordered) => $dateRange($ordered, 'mo.ordered_at'))
                            ->orWhere(function ($fallback) use ($dateRange) {
                                $fallback->whereNull('mo.ordered_at');
                                $dateRange($fallback, 'mo.order_date');
                            });
                    });
                }
            } else {
                $dateRange($settlementQuery, 'ms.settlement_time');
            }
            $settlements = $settlementQuery
                ->whereRaw($dateExpr.' IS NOT NULL')
                ->selectRaw('ms.store_id, mo.store_id as order_store_id, DATE('.$dateExpr.') as day, SUM(ms.ad_cost) as spend')
                ->groupBy('ms.store_id', 'mo.store_id', DB::raw('DATE('.$dateExpr.')'))->get()
                ->filter(fn ($row) => (int) $row->store_id === (int) $row->order_store_id)
                ->keyBy(fn ($r) => $r->store_id.'|'.$r->day);
        }

        $wallet = collect();
        if ($tiktokIds->isNotEmpty() && Schema::hasTable('marketplace_tiktok_financial_transactions')) {
            $bounds = DB::table('marketplace_tiktok_financial_transactions')->whereIn('store_id', $tiktokIds)
                ->when($from, fn ($q) => $q->whereDate('transaction_created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('transaction_created_at', '<=', $to))
                ->selectRaw('MIN(transaction_created_at) as first_at, MAX(transaction_created_at) as last_at')->first();
            if ($bounds->first_at && $bounds->last_at) {
                $wallet = app(TikTokWalletAdCostService::class)->storeDaily(
                    $tiktokIds->all(), null, substr($bounds->first_at, 0, 10), substr($bounds->last_at, 0, 10)
                )->mapWithKeys(function (float $cost, string $key): array {
                    [$day, $storeId] = explode('|', $key, 2);
                    return [$storeId.'|'.$day => $cost];
                });
            }
        }

        // A store with orders but no advertising source has unknown spend.
        // A recorded daily zero is valid evidence of zero spend.
        if ($useOrderDates || (! $from && ! $to)) {
            $countOrders = static function ($query) {
                return $query->selectRaw('mo.store_id as store_id, COUNT(*) as total')
                    ->groupBy('mo.store_id')->pluck('total', 'store_id');
            };
            $ordered = DB::table('marketplace_orders as mo')->whereIn('mo.store_id', $stores)
                ->whereNotNull('mo.ordered_at')
                ->when($from, fn ($q) => $q->where('mo.ordered_at', '>=', $from))
                ->when($to, fn ($q) => $q->where('mo.ordered_at', '<=', $to.' 23:59:59.999999'));
            $fallback = DB::table('marketplace_orders as mo')->whereIn('mo.store_id', $stores)
                ->whereNull('mo.ordered_at')
                ->when($from, fn ($q) => $q->where('mo.order_date', '>=', $from))
                ->when($to, fn ($q) => $q->where('mo.order_date', '<=', $to.' 23:59:59.999999'));
            $orderCounts = $countOrders($ordered);
            foreach ($countOrders($fallback) as $storeId => $count) {
                $orderCounts[$storeId] = ($orderCounts[$storeId] ?? 0) + $count;
            }
        } else {
            $orderCounts = DB::table('marketplace_order_settlements as ms')->whereIn('ms.store_id', $stores)
                ->when($from, fn ($q) => $q->where('ms.settlement_time', '>=', $from))
                ->when($to, fn ($q) => $q->where('ms.settlement_time', '<=', $to.' 23:59:59.999999'))
                ->selectRaw('ms.store_id as store_id, COUNT(DISTINCT ms.order_id) as total')
                ->groupBy('ms.store_id')->pluck('total', 'store_id');
        }
        $expectedStores = $orderCounts->keys();
        $spendByStore = [];
        $coveredStores = collect();
        $spend = 0.0;
        $hasData = false;
        foreach ($daily->keys()->merge($settlements->keys())->merge($wallet->keys())->unique() as $key) {
            $storeId = (int) explode('|', (string) $key, 2)[0];
            $dailySpend = (float) ($daily->get($key)->spend ?? 0);
            $settlementSpend = (float) ($settlements->get($key)->spend ?? 0);
            $walletSpend = (float) $wallet->get($key, 0);
            $dailyKnown = is_numeric($daily->get($key)->spend ?? null);
            if ($dailySpend > 0 || ($dailyKnown && $settlementSpend <= 0 && $walletSpend == 0)) {
                $spend += $dailySpend;
                $spendByStore[$storeId] = ($spendByStore[$storeId] ?? 0) + $dailySpend;
                $hasData = true;
                $coveredStores->push($storeId);
            } elseif ($settlementSpend > 0 || $walletSpend != 0) {
                // Finance and wallet amounts already include tax.
                $netSpend = ($settlementSpend > 0 ? $settlementSpend : $walletSpend) / (1 + $rate);
                $spend += $netSpend;
                $spendByStore[$storeId] = ($spendByStore[$storeId] ?? 0) + $netSpend;
                $hasData = true;
                $coveredStores->push($storeId);
            }
        }

        $result = [
            'kpi_ads_spend' => round($spend, 2),
            'kpi_ads_has_data' => $hasData,
            'kpi_ads_missing_store_count' => $expectedStores->map(fn ($id) => (int) $id)->diff($coveredStores)->count(),
            'kpi_ads_vat_percent' => $rate * 100,
            'kpi_ads_date_basis' => $useOrderDates ? 'order' : (($from || $to) ? 'settlement' : 'all'),
        ];
        if ($includeBreakdown) {
            $result['spend_by_store'] = $spendByStore;
            $result['order_counts_by_store'] = $orderCounts->map(fn ($n) => (int) $n)->all();
        }
        return $result;
    }

    public function tiktokStoreIds(): array
    {
        return Store::query()->whereHas('channel', fn ($c) => $c->forMarketplacePlatform('tiktok'))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function selectedOrderCounts(iterable $settlements): array
    {
        return collect($settlements)->filter(fn ($s) => $s->order_id !== null)
            ->unique('order_id')->groupBy('store_id')->map->count()->all();
    }

    /**
     * Fallback only when the selected period has no usable cost per order.
     * Use recorded Ads Daily spend and orders in the preceding 30 days.
     */
    private function historicalCostPerOrder(Request $request, array $storeIds): ?float
    {
        if (! $storeIds) {
            return null;
        }
        $anchor = $request->input('order_date_from') ?: $request->input('settlement_date_from')
            ?: $request->input('order_date_to') ?: $request->input('settlement_date_to') ?: now()->toDateString();
        $end = \Carbon\CarbonImmutable::parse($anchor)->startOfDay();
        $start = $end->subDays(30);
        $spend = MarketplaceAdsDaily::query()->whereIn('store_id', $storeIds)
            ->where('date', '>=', $start->toDateString())->where('date', '<', $end->toDateString())
            ->whereNotNull('spend')->selectRaw('store_id, SUM(spend) as spend')
            ->groupBy('store_id')->pluck('spend', 'store_id');
        if ($spend->isEmpty()) {
            return null;
        }
        $orders = DB::table('marketplace_orders')->whereIn('store_id', $spend->keys())
            ->whereRaw('COALESCE(ordered_at, order_date) >= ?', [$start->toDateTimeString()])
            ->whereRaw('COALESCE(ordered_at, order_date) < ?', [$end->toDateTimeString()])
            ->selectRaw('store_id, COUNT(*) as total')->groupBy('store_id')->pluck('total', 'store_id');
        $matchedSpend = $spend->only($orders->keys())->sum();
        return $orders->sum() > 0 ? (float) $matchedSpend / $orders->sum() : null;
    }

    public function profitSummary(
        Request $request, float $profitBeforeAds, float $embeddedAds = 0, ?array $selectedOrderCounts = null
    ): array {
        $ads = $this->summary($request, true);
        $spendByStore = $ads['spend_by_store'];
        $orderCounts = $ads['order_counts_by_store'];
        unset($ads['spend_by_store'], $ads['order_counts_by_store']);
        // TikTok final income already deducts GMV Max. Add it back before
        // subtracting the chosen advertising source once.
        $profitBeforeAds = round($profitBeforeAds + $embeddedAds, 2);
        $rate = (float) config('marketplace.ads_vat_percent', 11) / 100;
        $adsTotal = $ads['kpi_ads_has_data'] ? round($ads['kpi_ads_spend'] * (1 + $rate), 2) : null;

        // Daily store spend cannot be attributed to a status, search or mapping subset.
        $tab = (string) $request->input('tab', '');
        $partialScope = ! in_array($tab, ['', 'semua', 'produk'], true)
            || ($request->filled('sub_tab') && in_array($tab, ['semua', 'belum_cair'], true))
            || $request->filled('search')
            || $request->boolean('cogs_zero')
            || $request->filled('ad_cost_filter')
            || $request->filled('settlement_status')
            || $request->filled('status')
            || (($request->filled('order_date_from') || $request->filled('order_date_to'))
                && ($request->filled('settlement_date_from') || $request->filled('settlement_date_to')));

        $missingStores = array_diff_key($orderCounts, $spendByStore);
        $needsEstimate = $partialScope || count($missingStores) > 0;
        $appliedSpend = $adsTotal;
        $estimateMethod = null;
        $afterAdsReason = null;

        if ($needsEstimate) {
            // Allocate each store's spend by its share of orders in the
            // advertising period. Missing stores use the observed cost/order.
            $knownOrders = 0;
            $knownSpend = 0.0;
            foreach ($orderCounts as $storeId => $count) {
                if (array_key_exists($storeId, $spendByStore) && $count > 0) {
                    $knownOrders += $count;
                    $knownSpend += $spendByStore[$storeId];
                }
            }
            $historical = $knownOrders === 0
                ? $this->historicalCostPerOrder($request, array_keys($orderCounts)) : null;
            if (($knownOrders === 0 && $historical === null) || ($partialScope && $selectedOrderCounts === null)) {
                $appliedSpend = null;
                $afterAdsReason = 'no_estimation_basis';
            } else {
                $average = $knownOrders > 0 ? $knownSpend / $knownOrders : $historical;
                $estimatedNet = $partialScope ? 0.0 : (float) $ads['kpi_ads_spend'];
                $counts = $partialScope ? $selectedOrderCounts : $missingStores;
                foreach ($counts as $storeId => $selectedCount) {
                    $totalCount = $orderCounts[$storeId] ?? 0;
                    if ($selectedCount <= 0) {
                        continue;
                    }
                    if ($totalCount <= 0 || $selectedCount > $totalCount) {
                        $afterAdsReason = 'no_estimation_basis';
                        break;
                    }
                    $storeSpend = $spendByStore[$storeId] ?? ($average * $totalCount);
                    $estimatedNet += $storeSpend * ($selectedCount / $totalCount);
                }
                $appliedSpend = $afterAdsReason ? null : round($estimatedNet * (1 + $rate), 2);
                $estimateMethod = $knownOrders === 0 ? 'historical_order_average'
                    : (count($missingStores) ? 'order_share_and_average' : 'order_share');
            }
        }
        if ($appliedSpend === null && $afterAdsReason === null) {
            $afterAdsReason = 'no_estimation_basis';
        }

        return $ads + [
            'kpi_ads_total_with_tax' => $adsTotal,
            'kpi_ads_applied_with_tax' => $appliedSpend,
            'kpi_profit_after_ads_is_estimate' => $needsEstimate && $appliedSpend !== null,
            'kpi_ads_estimate_method' => $estimateMethod,
            'kpi_ads_scope' => $partialScope
                ? ($appliedSpend !== null ? 'allocated_estimate' : 'store_info_only')
                : ($needsEstimate && $appliedSpend !== null ? 'estimated' : 'applied'),
            'kpi_ads_embedded_addback' => round($embeddedAds, 2),
            'kpi_profit_before_ads' => $profitBeforeAds,
            'kpi_profit_after_ads_reason' => $afterAdsReason,
            'kpi_profit_after_ads' => $appliedSpend === null ? null : round($profitBeforeAds - $appliedSpend, 2),
        ];
    }

    public function originalAllOrdersAdsSummary(Request $request): array
    {
        // Belanja iklan tersedia per toko dan tanggal, tanpa status order.
        $useOrderDates = $request->filled('order_date_from') || $request->filled('order_date_to');
        $from = $request->input($useOrderDates ? 'order_date_from' : 'settlement_date_from');
        $to = $request->input($useOrderDates ? 'order_date_to' : 'settlement_date_to');

        $query = MarketplaceAdsDaily::query()
            ->when($request->filled('store_id'), fn ($q) => $q->where('store_id', $request->input('store_id')))
            ->when($request->filled('platform'), fn ($q) => $q->whereHas('store.channel', fn ($channel) => $channel->forMarketplacePlatform((string) $request->input('platform'))))
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to));
        $totals = $query->selectRaw('COUNT(*) as row_count, COALESCE(SUM(spend), 0) as spend')->first();

        return [
            'kpi_ads_spend' => (float) $totals->spend,
            'kpi_ads_has_data' => (int) $totals->row_count > 0,
            'kpi_ads_date_basis' => $useOrderDates ? 'order' : (($from || $to) ? 'settlement' : 'all'),
        ];
    }

    public function originalAllOrdersProfitSummary(Request $request, float $profitBeforeAds): array
    {
        $ads = $this->originalAllOrdersAdsSummary($request);
        // Mengikuti perhitungan Profit Marketplace yang memakai PPN iklan 11%.
        $adsTotal = $ads['kpi_ads_has_data'] ? round($ads['kpi_ads_spend'] * 1.11, 2) : null;

        return $ads + [
            'kpi_ads_total_with_tax' => $adsTotal,
            'kpi_profit_before_ads' => $profitBeforeAds,
            'kpi_profit_after_ads' => $adsTotal === null ? null : round($profitBeforeAds - $adsTotal, 2),
        ];
    }
}
