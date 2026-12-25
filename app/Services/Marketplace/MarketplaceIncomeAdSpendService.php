<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceAdsDaily;
use Illuminate\Http\Request;

class MarketplaceIncomeAdSpendService
{
    public function summary(Request $request): array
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

    public function profitSummary(Request $request, float $profitBeforeAds): array
    {
        $ads = $this->summary($request);
        // Mengikuti perhitungan Profit Marketplace yang memakai PPN iklan 11%.
        $adsTotal = $ads['kpi_ads_has_data'] ? round($ads['kpi_ads_spend'] * 1.11, 2) : null;

        return $ads + [
            'kpi_ads_total_with_tax' => $adsTotal,
            'kpi_profit_before_ads' => $profitBeforeAds,
            'kpi_profit_after_ads' => $adsTotal === null ? null : round($profitBeforeAds - $adsTotal, 2),
        ];
    }
}
