<?php

namespace App\Services\Marketplace;

/**
 * Read-only reconciliation of the sales report and its independently loaded detail.
 * Agreement checks consistency, not whether the marketplace has finalized its data.
 */
final class MarketplaceSalesReconciliationService
{
    public function __construct(private MarketplaceAnalyticsSummaryService $analytics) {}

    public function audit(string $date, ?int $storeId = null): array
    {
        $filters = ['date_from' => $date, 'date_to' => $date, 'store_id' => $storeId];
        $snapshot = $this->analytics->salesReconciliationSnapshot($filters);
        $kpi = $snapshot['kpi'];
        $day = $snapshot['day'];
        // Bypass the report row and ledger cache to check a fresh detail.
        $detail = $this->analytics->salesDaySnapshot($filters, null, true);

        if ($day === null) {
            return ['status' => 'no_data', 'checks' => [], 'estimated' => true];
        }

        $pairs = [
            'net_sales' => [$day['net_sales'], $kpi['net_order_revenue'], $detail['net_order_revenue']],
            'payout' => [$day['payout'], $kpi['estimated_payout'], $detail['estimated_payout']],
            'cogs' => [$day['hpp'], $kpi['hpp_total'], $detail['hpp_total']],
            'gross_profit' => [$day['gross_profit'], $kpi['estimated_gross_profit'], $detail['estimated_gross_profit']],
            'ads' => [$day['ad_cost'], $kpi['ad_cost'], $detail['ad_cost']],
            'net_profit' => [$day['operating_profit'], $kpi['estimated_net_profit'], $detail['estimated_net_profit']],
        ];
        $checks = [];
        foreach ($pairs as $field => [$daily, $total, $drilldown]) {
            $checks[$field] = [
                'daily' => (float) $daily,
                'kpi' => (float) $total,
                'detail' => (float) $drilldown,
                'ok' => max(abs($daily - $total), abs($daily - $drilldown)) <= 0.01,
            ];
        }
        $checks['profit_formula'] = [
            'ok' => abs((float) $day['operating_profit'] - ((float) $day['payout'] - (float) $day['hpp'] - (float) $day['ad_cost'])) <= 0.02,
        ];
        $source = $this->analytics->salesAdsSourceTotal($filters);
        $checks['ads_source'] = [
            'daily' => (float) $day['ad_cost'],
            'kpi' => $source['total'],
            'detail' => (float) $detail['ad_cost'],
            'ok' => abs((float) $day['ad_cost'] - $source['total']) <= 0.01
                && abs((float) $day['ad_cost_before_tax'] - $source['before_tax']) <= 0.01
                && abs((float) $day['ad_cost_vat'] - $source['tax']) <= 0.01,
        ];
        $estimated = (bool) ($day['sales_profit_quality']['is_estimated'] ?? true);
        $matches = ! in_array(false, array_column($checks, 'ok'), true);

        return ['status' => $matches ? ($estimated ? 'estimated' : 'consistent') : 'mismatch',
            'checks' => $checks, 'estimated' => $estimated];
    }
}
