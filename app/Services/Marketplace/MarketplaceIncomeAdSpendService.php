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
    public function summary(Request $request): array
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
        $expectedStores = ($useOrderDates || (! $from && ! $to))
            ? DB::table('marketplace_orders as mo')->whereIn('mo.store_id', $stores)
                ->when($from, fn ($q) => $q->whereRaw('COALESCE(mo.ordered_at, mo.order_date) >= ?', [$from]))
                ->when($to, fn ($q) => $q->whereRaw('COALESCE(mo.ordered_at, mo.order_date) <= ?', [$to.' 23:59:59.999999']))
                ->distinct()->pluck('mo.store_id')
            : DB::table('marketplace_order_settlements as ms')->whereIn('ms.store_id', $stores)
                ->when($from, fn ($q) => $q->where('ms.settlement_time', '>=', $from))
                ->when($to, fn ($q) => $q->where('ms.settlement_time', '<=', $to.' 23:59:59.999999'))
                ->distinct()->pluck('ms.store_id');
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
                $hasData = true;
                $coveredStores->push($storeId);
            } elseif ($settlementSpend > 0 || $walletSpend != 0) {
                // Finance and wallet amounts already include tax.
                $spend += ($settlementSpend > 0 ? $settlementSpend : $walletSpend) / (1 + $rate);
                $hasData = true;
                $coveredStores->push($storeId);
            }
        }

        return [
            'kpi_ads_spend' => round($spend, 2),
            'kpi_ads_has_data' => $hasData,
            'kpi_ads_missing_store_count' => $expectedStores->map(fn ($id) => (int) $id)->diff($coveredStores)->count(),
            'kpi_ads_vat_percent' => $rate * 100,
            'kpi_ads_date_basis' => $useOrderDates ? 'order' : (($from || $to) ? 'settlement' : 'all'),
        ];
    }

    public function tiktokStoreIds(): array
    {
        return Store::query()->whereHas('channel', fn ($c) => $c->forMarketplacePlatform('tiktok'))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function profitSummary(Request $request, float $profitBeforeAds, float $embeddedAds = 0): array
    {
        $ads = $this->summary($request);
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

        $afterAdsReason = $partialScope ? 'filtered_scope'
            : ($adsTotal === null ? 'no_ads_data'
                : ($ads['kpi_ads_missing_store_count'] > 0 ? 'missing_store_data' : null));

        return $ads + [
            'kpi_ads_total_with_tax' => $adsTotal,
            'kpi_ads_scope' => $partialScope ? 'store_info_only' : 'applied',
            'kpi_ads_embedded_addback' => round($embeddedAds, 2),
            'kpi_profit_before_ads' => $profitBeforeAds,
            'kpi_profit_after_ads_reason' => $afterAdsReason,
            'kpi_profit_after_ads' => $afterAdsReason !== null ? null : round($profitBeforeAds - $adsTotal, 2),
        ];
    }
}
