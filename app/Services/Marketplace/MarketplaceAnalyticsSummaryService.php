<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceOrderSettlement;
use App\Services\Marketplace\Ads\MarketplaceAdsDataQualityService;
use App\Services\Marketplace\TikTokShop\TikTokWalletAdCostService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Small, server-side summary for the Marketplace Analytics page.
 *
 * The page should not download every order and recalculate financials in the
 * browser. This service uses the same verified settlement/HPP basis as the
 * owner profit report, but returns only aggregate rows.
 */
class MarketplaceAnalyticsSummaryService
{
    private const ESTIMATED_MARKETPLACE_FEE_RATE = 0.21;

    private const ADS_VAT_RATE = 0.11;

    /** Read-only memoization for repeated aggregates within one service instance. */
    private array $cashMemo = [];

    private array $adsFactsMemo = [];

    private array $adsQualityMemo = [];

    /** Sales report ledger, shared by KPI, daily rows and day detail in this request. */
    private array $salesLedgerMemo = [];

    private const SHOPEE_CHANNEL_CODES = ['shopee', 'shp'];

    private const TIKTOK_CHANNEL_CODES = ['tiktok', 'ttk', 'tkt', 'tt'];

    /**
     * Minimum net margin to preserve after marketplace costs and ads.
     * Returned as a percentage in the drill-down payload.
     */
    private const TARGET_NET_MARGIN_RATE = 0.15;

    private const SHOPEE_AD_CHARGE_TYPES = [
        '450',
        'paid_ads_charge',
        'paid-ads-charge',
    ];

    private const SHOPEE_AD_REFUND_TYPES = [
        '451',
        'paid_ads_refund',
        'paid-ads-refund',
    ];

    private const MARKETPLACE_FEE_FIELDS = [
        'commission_fee',
        'service_fee',
        'transaction_fee',
        'shipping_insurance_fee',
        'escrow_tax',
    ];

    private const AFFILIATE_FEE_FIELDS = [
        'affiliate_fee',
        'activity_fee',
    ];

    /**
     * Order statuses which must never contribute to omzet/GMV. Pending
     * payment is not revenue yet, even when the marketplace supplies an
     * order amount that can be used for operational display elsewhere.
     */
    private const NON_REVENUE_ORDER_STATUSES = [
        'UNPAID',
        'INVOICE_PENDING',
        'CANCELLED',
        'CANCELED',
        'CANCELLED_BEFORE_SHIPPING',
        'BATAL',
        'IN_CANCEL',
        'TO_RETURN',
        'RETURNING',
        'RETURNED',
        'REFUND',
        'REFUNDED',
    ];

    public function __construct(
        private MarketplaceProfitReportService $profitReport,
        private TikTokWalletAdCostService $tiktokWalletAdCost,
        private MarketplaceAdsDataQualityService $adsDataQuality,
    ) {}

    public function summary(array $filters): array
    {
        $filters = $this->normalizeFilters($filters);
        $previous = $this->previousRange($filters);
        $previousFilters = array_merge($filters, $previous);

        $current = $this->salesKpiSnapshot($filters);
        $previousSnapshot = $this->salesKpiSnapshot($previousFilters);
        $quality = $this->qualitySummary($filters);
        $revenueDaily = $current['_revenue_daily'] ?? [];
        unset($current['_revenue_daily'], $previousSnapshot['_revenue_daily']);

        return [
            'filters' => $filters,
            'current' => $current,
            'previous' => $previousSnapshot,
            'changes' => $this->changes($current, $previousSnapshot),
            'daily' => $this->dailyWithAdsQuality($filters),
            'revenue_daily' => $revenueDaily,
            'previous_daily' => $this->dailyWithAdsQuality($previousFilters),
            'stores' => $this->storeSummary($filters),
            'quality' => $quality,
        ];
    }

    private function dailyWithAdsQuality(array $filters, bool $freshLedger = false): array
    {
        $ads = $this->adsDaily($filters);
        $adDates = array_fill_keys(array_column($ads, 'date'), true);
        $adsByDate = array_column($ads, null, 'date');
        $quality = $this->adsQuality($filters)['days'];
        $sources = collect($this->adsFacts($filters))->groupBy('date')
            ->map(fn ($rows): array => $rows->pluck('source')->unique()->values()->all());

        $ledger = ($freshLedger
            ? $this->profitLedger($filters, [], false, true)
            : $this->salesLedger($filters))['days'];

        $adEstimates = array_column($ads, 'ad_cost_is_estimate', 'date');

        return array_map(function (array $row) use ($adDates, $adsByDate, $adEstimates, $quality, $sources, $ledger): array {
            $state = $quality[$row['date']] ?? [];
            // An absent fact is only a verified zero when sync coverage
            // confirms it for every selected store on that date.
            $row['ads_available'] = isset($adDates[$row['date']]) || ($state['status'] ?? '') === 'zero';
            $row['ads_data_quality'] = $state;
            $row['ads_sources'] = $sources->get($row['date'], []);
            $row['ad_cost'] = (float) ($adsByDate[$row['date']]['ad_cost'] ?? 0);
            $row['ad_cost_before_tax'] = (float) ($adsByDate[$row['date']]['ad_cost_before_tax'] ?? 0);
            $row['ad_cost_vat'] = (float) ($adsByDate[$row['date']]['ad_cost_vat'] ?? 0);
            $day = $ledger[$row['date']] ?? null;
            if ($day !== null) {
                $row['net_sales'] = $day['net_sales'];
                $row['payout'] = round($day['cash_payout'] + $day['estimated_unsettled_payout'], 2);
                $row['hpp'] = $day['cogs'];
                $row['gross_profit'] = $day['profit_before_ads'];
                $row['operating_profit'] = $day['profit_after_ads'];
                $row['margin_pct'] = $day['margin_after_ads'] ?? 0;
                $row['sales_profit_quality'] = [
                    'missing_cogs_count' => $day['missing_cogs_count'],
                    'estimated_cogs_count' => $day['estimated_cogs_count'],
                    'estimated_payout_count' => $day['estimated_payout_count'],
                    'unresolved_return_count' => $day['unresolved_return_count'],
                    'return_cogs_pending_review' => $day['return_cogs_pending_review'],
                    'is_estimated' => $day['is_incomplete'] || ! ($state['is_complete'] ?? false) || ($adEstimates[$row['date']] ?? false),
                ];
            }
            return $row;
        }, $this->mergeDaily($this->financialDaily($filters), $this->operationalDaily($filters), $ads));
    }

    /** Sales performance and its day detail share the same daily figures. */
    public function salesDaySnapshot(array $filters, ?array $reportDay = null, bool $freshLedger = false): array
    {
        $filters = $this->normalizeFilters($filters);
        $snapshot = $this->reportSnapshot($filters);
        $day = $reportDay ?? collect($this->dailyWithAdsQuality($filters, $freshLedger))->firstWhere('date', $filters['date_from']);
        if (! $day) {
            return $snapshot;
        }

        $netSales = (float) ($day['net_sales'] ?? 0);

        return array_merge($snapshot, [
            'order_count' => (int) ($day['orders'] ?? 0),
            'product_qty' => (int) ($day['qty'] ?? 0),
            'net_order_revenue' => $netSales,
            'estimated_payout' => (float) ($day['payout'] ?? 0),
            'sales_marketplace_fee' => ($day['marketplace_fee_orders'] ?? 0) > 0 ? (float) $day['marketplace_fees'] : null,
            'sales_affiliate_fee' => ($day['affiliate_fee_orders'] ?? 0) > 0 ? (float) $day['affiliate_fees'] : null,
            'hpp_total' => (float) ($day['hpp'] ?? 0),
            'estimated_gross_profit' => (float) ($day['gross_profit'] ?? 0),
            'estimated_net_profit' => (float) ($day['operating_profit'] ?? 0),
            'margin_before_ads' => $netSales > 0 ? round((float) $day['gross_profit'] / $netSales * 100, 2) : null,
            'ad_cost' => (float) ($day['ad_cost'] ?? 0),
            'ad_cost_before_tax' => (float) ($day['ad_cost_before_tax'] ?? 0),
            'ad_cost_vat' => (float) ($day['ad_cost_vat'] ?? 0),
            'ads_available' => (bool) ($day['ads_available'] ?? false),
            'ads_data_quality' => $day['ads_data_quality'] ?? $snapshot['ads_data_quality'],
            'sales_profit_quality' => $day['sales_profit_quality'] ?? null,
            'hpp_missing_order_count' => $day['sales_profit_quality']['missing_cogs_count'] ?? $snapshot['hpp_missing_order_count'],
            'margin_after_ads' => $netSales > 0 ? round((float) $day['operating_profit'] / $netSales * 100, 2) : null,
        ]);
    }

    /**
     * Lightweight payload for the first paint of the analytics page.
     * Deliberately excludes daily, store, product, and cohort detail rows.
     */
    public function kpis(array $filters): array
    {
        $filters = $this->normalizeFilters($filters);
        $previous = $this->previousRange($filters);
        $previousFilters = array_merge($filters, $previous);
        $current = $this->salesKpiSnapshot($filters);
        $previousSnapshot = $this->salesKpiSnapshot($previousFilters);
        unset($current['_revenue_daily'], $previousSnapshot['_revenue_daily']);

        return [
            'filters' => $filters,
            'current' => $current,
            'previous' => $previousSnapshot,
            'changes' => $this->changes($current, $previousSnapshot),
            'quality' => $this->qualitySummary($filters),
        ];
    }

    /** Current-day report inputs without loading comparison periods or store tables. */
    public function salesReconciliationSnapshot(array $filters): array
    {
        $filters = $this->normalizeFilters($filters);

        return [
            'day' => collect($this->dailyWithAdsQuality($filters))->firstWhere('date', $filters['date_from']),
            'kpi' => $this->salesKpiSnapshot($filters),
        ];
    }

    /**
     * Sales figures use the same order-date ledger as the daily table and detail.
     * Keep the other snapshot fields for the existing analytics consumers.
     */
    private function salesKpiSnapshot(array $filters): array
    {
        $snapshot = $this->kpiSnapshot($filters);
        $ledger = $this->salesLedger($filters)['total'];
        $adsDays = $this->adsDaily($filters);

        return array_merge($snapshot, $this->adsAggregate($filters), [
            'net_order_revenue' => $ledger['net_sales'],
            'estimated_payout' => $ledger['estimated_payout'],
            'hpp_total' => $ledger['cogs'],
            'ad_cost' => $ledger['ad_cost'],
            'ad_cost_before_tax' => round(array_sum(array_column($adsDays, 'ad_cost_before_tax')), 2),
            'ad_cost_vat' => round(array_sum(array_column($adsDays, 'ad_cost_vat')), 2),
            'estimated_gross_profit' => $ledger['profit_before_ads'],
            'estimated_net_profit' => $ledger['profit_after_ads'],
            'gross_profit' => $ledger['profit_before_ads'],
            'net_profit_after_ads' => $ledger['profit_after_ads'],
            'margin_before_ads' => $ledger['margin_before_ads'],
            'margin_after_ads' => $ledger['margin_after_ads'],
            'estimated_profit_margin' => $ledger['margin_after_ads'],
        ]);
    }

    private function salesLedger(array $filters): array
    {
        $key = $this->aggregateScopeKey($filters);

        return $this->salesLedgerMemo[$key] ??= Cache::remember(
            'marketplace:sales-ledger:v1:'.$key,
            now()->addSeconds(20),
            fn (): array => $this->profitLedger($filters, [], false, true),
        );
    }

    /** Selected store/day ad facts before tax, for read-only reconciliation. */
    public function salesAdsSourceTotal(array $filters): array
    {
        $filters = $this->normalizeFilters($filters);
        $facts = collect($this->adsFacts($filters));
        $beforeTax = (float) $facts->sum('spend');

        return [
            'before_tax' => round($beforeTax, 2),
            'tax' => round($beforeTax * self::ADS_VAT_RATE, 2),
            'total' => round($beforeTax * (1 + self::ADS_VAT_RATE), 2),
            'sources' => $facts->pluck('source')->unique()->values()->all(),
        ];
    }

    /** Current-period KPI basis shared with the monthly analytics dashboard. */
    public function reportSnapshot(array $filters): array
    {
        $snapshot = $this->kpiSnapshot($this->normalizeFilters($filters));
        unset($snapshot['_revenue_daily']);
        $ledger = $snapshot['profit_ledger'];

        // Annual reporting retains its ledger basis independently of Revenue.
        $snapshot['gross_profit'] = $ledger['profit_before_ads'];
        $snapshot['net_profit_after_ads'] = $ledger['profit_after_ads'];
        $snapshot['margin_before_ads'] = $ledger['margin_before_ads'];
        $snapshot['margin_after_ads'] = $ledger['margin_after_ads'];

        return $snapshot;
    }

    /**
     * Monthly sales and settled cash totals for the annual overview.
     * Avoids the item, ads, returns and profit-ledger work in a full KPI snapshot.
     */
    public function reportMonthlyTotals(array $filters, bool $includeCash = true): array
    {
        return $this->reportGroupedTotals($filters, $includeCash, false);
    }

    /** Daily rows use the same order-date ledger and cash basis as the annual report. */
    public function reportDailyLedger(array $filters): array
    {
        $filters = $this->normalizeFilters($filters);
        $totals = $this->reportGroupedTotals($filters, true, true);
        $ledger = $this->profitLedger($filters, [], true)['days'];
        $quality = $this->adsQuality($filters)['days'] ?? [];
        $ads = collect($this->adsDaily($filters))->keyBy('date');
        $verifiedDays = array_keys(array_filter($quality, fn (array $day): bool => (bool) ($day['is_complete'] ?? false)));
        $dates = array_unique(array_merge(array_keys($totals), array_keys($ledger), $verifiedDays, $ads->keys()->all()));
        sort($dates);
        $rows = [];
        foreach ($dates as $date) {
            $total = $totals[$date] ?? [];
            $day = $ledger[$date] ?? [];
            $ad = $ads->get($date);
            $adsComplete = (bool) ($quality[$date]['is_complete'] ?? false);
            $rows[] = [
                'date' => $date,
                'gmv' => (float) ($total['gmv'] ?? 0),
                'orders' => (int) ($total['orders'] ?? 0),
                'sold' => (int) ($total['sold'] ?? 0),
                'payout' => (float) ($total['payout'] ?? 0),
                'fees' => (float) ($total['fees'] ?? 0),
                'net_sales' => (float) ($day['net_sales'] ?? 0),
                'cogs' => (float) ($day['cogs'] ?? 0),
                'gross_profit' => (float) ($day['profit_before_ads'] ?? 0),
                'margin_before_ads' => $day['margin_before_ads'] ?? null,
                'ads' => $ad !== null ? (float) $ad['ad_cost'] : ($adsComplete ? 0.0 : null),
                'profit' => (float) ($day['profit_after_ads'] ?? 0),
                'margin_after_ads' => $day['margin_after_ads'] ?? null,
                'profit_estimated' => (bool) (($day['is_incomplete'] ?? false) || ! $adsComplete || ($ad['ad_cost_is_estimate'] ?? false)),
                'payout_estimated' => (float) ($day['estimated_unsettled_payout'] ?? 0),
                'incomplete' => (bool) ($day['is_incomplete'] ?? false),
                'ads_complete' => $adsComplete,
                'ads_estimated' => (bool) ($ad['ad_cost_is_estimate'] ?? false) || ($ad !== null && ! $adsComplete),
            ];
        }

        return $rows;
    }

    private function reportGroupedTotals(array $filters, bool $includeCash, bool $daily): array
    {
        $filters = $this->normalizeFilters($filters);
        $month = $daily ? 'DATE(COALESCE(mo.ordered_at, mo.order_date))' : 'SUBSTR(COALESCE(mo.ordered_at, mo.order_date), 1, 7)';
        $orders = $this->operationalBase($filters)
            ->selectRaw("{$month} AS month_key, COUNT(DISTINCT mo.id) AS orders")
            ->selectRaw('SUM(CASE WHEN '.$this->isRevenueStatus().' THEN '.$this->orderValueExpression().' ELSE 0 END) AS gmv')
            ->groupByRaw($month)->get();
        $totals = [];
        foreach ($orders as $row) {
            $totals[$row->month_key] = [
                'gmv' => round((float) $row->gmv, 2), 'orders' => (int) $row->orders, 'sold' => 0,
                'payout' => 0.0, 'fees' => 0.0, 'marketplace_fees' => 0.0, 'affiliate_fees' => 0.0, 'profit' => null,
            ];
        }
        foreach (['marketplace_order_id', 'order_id'] as $key) {
            $units = $this->operationalBase($filters)
                ->join('marketplace_order_items as oi', 'oi.'.$key, '=', 'mo.id')
                ->when($key === 'order_id', fn ($query) => $query->whereNull('oi.marketplace_order_id'))
                ->whereRaw($this->isRevenueStatus())
                ->where('oi.data_status', 'valid')
                ->selectRaw("{$month} AS month_key, SUM(CASE WHEN oi.qty > 0 THEN oi.qty ELSE 0 END) AS sold")
                ->groupByRaw($month)->get();
            foreach ($units as $row) {
                if (isset($totals[$row->month_key])) {
                    $totals[$row->month_key]['sold'] += (int) $row->sold;
                }
            }
        }
        $this->operationalBase($filters)
            ->whereRaw($this->isRevenueStatus())
            ->whereNotNull('mo.raw_json')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('marketplace_order_items as oi')
                    ->where('oi.data_status', 'valid')->whereColumn('oi.marketplace_order_id', 'mo.id');
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('marketplace_order_items as oi')
                    ->where('oi.data_status', 'valid')->whereNull('oi.marketplace_order_id')
                    ->whereColumn('oi.order_id', 'mo.id');
            })
            ->select(['mo.id as id', 'mo.raw_json'])
            ->selectRaw("{$month} AS period_key")
            ->chunkById(500, function ($orders) use (&$totals) {
                foreach ($orders as $order) {
                    $key = $order->period_key;
                    if (! isset($totals[$key])) {
                        continue;
                    }
                    $items = $this->decodeAnalyticsPayload($order->raw_json)['item_list'] ?? [];
                    foreach (is_array($items) ? $items : [] as $item) {
                        if (is_array($item)) {
                            $totals[$key]['sold'] += max(0, (int) ($item['model_quantity_purchased'] ?? $item['quantity_purchased'] ?? $item['active_qty'] ?? 0));
                        }
                    }
                }
            }, 'mo.id', 'id');
        if (!$includeCash) {
            return $totals;
        }

        $feeSum = fn ($fields) => implode(' + ', array_map(fn ($field) => "COALESCE(ms.{$field}, 0)", $fields));
        $marketplaceFees = $feeSum(self::MARKETPLACE_FEE_FIELDS);
        $affiliateFees = $feeSum(self::AFFILIATE_FEE_FIELDS);
        $cash = $this->cashBase($filters)
            ->selectRaw("{$month} AS month_key, SUM(COALESCE(ms.final_income, 0)) AS payout")
            ->selectRaw("SUM({$marketplaceFees}) AS marketplace_fees, SUM({$affiliateFees}) AS affiliate_fees")
            ->groupByRaw($month)->get();
        foreach ($cash as $row) {
            $totals[$row->month_key] ??= ['gmv' => 0.0, 'orders' => 0, 'payout' => 0.0, 'fees' => 0.0, 'profit' => null];
            $totals[$row->month_key]['payout'] = round((float) $row->payout, 2);
            $totals[$row->month_key]['marketplace_fees'] = round((float) $row->marketplace_fees, 2);
            $totals[$row->month_key]['affiliate_fees'] = round((float) $row->affiliate_fees, 2);
            $totals[$row->month_key]['fees'] = $totals[$row->month_key]['marketplace_fees'] + $totals[$row->month_key]['affiliate_fees'];
        }

        return $totals;
    }

    /** Group the same order-date profit ledger used by monthly analytics. */
    public function reportProfitMonths(array $filters): array
    {
        $filters = $this->normalizeFilters($filters);
        $ledger = $this->profitLedger($filters, $this->cashAggregate($filters));
        // Without ads coverage data, keep the financial figures marked provisional.
        $quality = method_exists($this, 'adsQuality') ? $this->adsQuality($filters) : ['days' => []];
        $months = [];
        foreach ($ledger['days'] as $date => $day) {
            $key = substr($date, 0, 7);
            $months[$key] ??= [
                'net_sales' => 0, 'cogs' => 0, 'estimated_payout' => 0, 'ad_cost' => 0,
                'missing_cogs_count' => 0, 'missing_payout_count' => 0,
                'unresolved_return_count' => 0, 'return_cogs_pending_review' => 0,
                'incomplete_days' => 0,
            ];
            foreach (array_keys($months[$key]) as $field) {
                if ($field === 'incomplete_days') {
                    continue;
                }
                $months[$key][$field] += $day[$field] ?? 0;
            }
            if (($day['is_incomplete'] ?? false) || ! ($quality['days'][$date]['is_complete'] ?? false)) {
                $months[$key]['incomplete_days']++;
            }
        }

        return $months;
    }

    /**
     * Lightweight store ledger payload used by the portfolio view. Keeping
     * this separate from the full summary prevents the store ranking from
     * waiting on daily charts, returns, and other detail aggregates.
     */
    public function stores(array $filters): array
    {
        return $this->storeSummary($this->normalizeFilters($filters));
    }

    /**
     * KPI and full summary share the same short-lived snapshot across requests.
     * The key uses resolved store IDs so equivalent scopes share work safely.
     */
    private function kpiSnapshot(array $filters): array
    {
        $key = 'marketplace:analytics:snapshot:v11:'.$this->aggregateScopeKey($filters);

        return Cache::remember($key, now()->addSeconds(20), fn (): array => $this->computeKpiSnapshot($filters));
    }

    private function aggregateScopeKey(array $filters): string
    {
        $storeIds = array_map('intval', $filters['store_ids']);
        sort($storeIds);

        return sha1(json_encode([$filters['date_from'], $filters['date_to'], $storeIds], JSON_THROW_ON_ERROR));
    }

    private function computeKpiSnapshot(array $filters): array
    {
        $financial = $this->financialAggregate($filters);
        $cash = $this->cashAggregate($filters);
        $unsettledCash = $this->cashAggregate($filters, 'unsettled');
        $unsettledEstimate = $this->estimatedUnsettledPayout($filters, $cash);
        $hpp = $this->hppAggregate($filters);
        $returnHpp = $this->returnRefundHppAggregate($filters);
        $returns = $this->returnRefundAggregate($filters);
        $productQty = $this->productQuantityAggregate($filters);
        $operational = $this->operationalAggregate($filters);
        $ads = $this->adsAggregate($filters);

        $snapshot = $this->withRates($this->applyAdCost(array_merge($financial, $cash, [
            'cash_unsettled_order_count' => $unsettledCash['cash_order_count'],
            'cash_unsettled_gross_sales' => $unsettledCash['cash_gross_sales'],
            'cash_unsettled_order_revenue' => $unsettledCash['cash_order_revenue'],
            'estimated_unsettled_payout' => $unsettledEstimate['payout'],
            'estimated_unsettled_order_count' => $unsettledEstimate['order_count'],
            'hpp_total' => $hpp['hpp_total'],
            'hpp_settled' => $hpp['hpp_settled'],
            'hpp_unsettled' => $hpp['hpp_unsettled'],
            'hpp_shipped' => $hpp['hpp_shipped'],
            'hpp_missing_order_count' => $hpp['hpp_missing_order_count'],
            'hpp_estimated' => $hpp['hpp_estimated'],
            'hpp_return_refund' => $returnHpp['total'],
            'hpp_return_refund_settled' => $returnHpp['settled'],
            'hpp_return_refund_unsettled' => $returnHpp['unsettled'],
            'return_refund_settled_order_count' => $returns['return_refund_settled_order_count'],
            'return_refund_unsettled_order_count' => $returns['return_refund_unsettled_order_count'],
            'return_refund_count' => $returns['return_refund_count'],
            'return_refund_order_count' => $returns['return_refund_order_count'],
            'return_refund_amount' => $returns['return_refund_amount'],
            'product_qty' => $productQty['total'],
            'product_qty_settled' => $productQty['settled'],
            'product_qty_unsettled' => $productQty['unsettled'],
            'product_qty_return_refund' => $productQty['return_refund'],
        ], $operational), $ads));

        // The monthly profitability overview still uses the order-date ledger.
        // Keep it separate from the Revenue snapshot's original calculations.
        $quality = $this->adsQuality($filters)['total'];
        $ledgerResult = $this->profitLedger($filters, $cash);
        $ledger = $ledgerResult['total'];
        $ledger['ads_data_quality'] = $quality;
        $ledger['is_incomplete'] = $ledger['is_incomplete'] || ! $quality['is_complete'];
        $snapshot['profit_ledger'] = $ledger;
        $snapshot['ads_data_quality'] = $quality;
        $dailyQuality = $this->adsQuality($filters)['days'];
        $snapshot['_revenue_daily'] = [];
        foreach ($ledgerResult['days'] as $date => $day) {
            $day['ads_data_quality'] = $dailyQuality[$date] ?? null;
            $snapshot['_revenue_daily'][] = array_merge(['date' => $date], $day);
        }

        return $snapshot;
    }

    private function adsQuality(array $filters): array
    {
        $key = $this->aggregateScopeKey($filters);

        return $this->adsQualityMemo[$key] ??= $this->adsDataQuality->evaluate($filters, $this->adsFacts($filters));
    }

    public function products(array $filters, int $limit = 100): array
    {
        $filters = $this->normalizeFilters($filters);
        $limit = max(1, min(200, $limit));
        $items = $this->profitReport->report([
            'store_id' => $filters['store_id'],
            'store_ids' => $filters['store_ids'],
            'date_basis' => 'ordered_at',
            'date_from' => $filters['date_from'],
            'date_to' => $filters['date_to'],
        ])['items'];

        // The profit report intentionally contains only orders which are
        // ready for final profit recognition. Analytics must still show the
        // product portfolio when an order is valid but its HPP is incomplete;
        // the UI can then label that row as "HPP belum lengkap" instead of
        // making the whole product tab look empty.
        $items = collect(array_merge($items, $this->operationalProductItems($filters)))
            ->groupBy('item_key')
            ->map(function ($rows): array {
                $merged = $rows->first();
                foreach (['qty', 'gross_sales', 'payout', 'hpp', 'ad_cost', 'ad_cost_settlement', 'gross_profit', 'operating_profit'] as $field) {
                    $merged[$field] = (float) $rows->sum(fn (array $row) => (float) ($row[$field] ?? 0));
                }

                return $merged;
            })
            ->values()
            ->all();
        $adsCost = (float) ($this->adsAggregate($filters)['ad_cost'] ?? 0);
        $adsQuality = $this->adsQuality($filters)['total'];
        $totalGrossSales = (float) collect($items)->sum(fn (array $row) => (float) ($row['gross_sales'] ?? 0));

        return collect($items)
            ->sortByDesc('gross_sales')
            ->take($limit)
            ->map(function (array $row) use ($adsCost, $totalGrossSales, $adsQuality): array {
                $grossSales = (float) ($row['gross_sales'] ?? 0);
                $payout = (float) ($row['payout'] ?? 0);
                $hpp = (float) ($row['hpp'] ?? 0);
                $allocatedAdCost = $totalGrossSales > 0 ? $adsCost * ($grossSales / $totalGrossSales) : 0.0;
                $grossProfit = $payout - $hpp;
                $operatingProfit = $grossProfit - $allocatedAdCost;

                return [
                    'product_key' => (string) ($row['item_key'] ?? ''),
                    'product_name' => (string) ($row['item_name'] ?? '-'),
                    'sku' => (string) ($row['sku'] ?? '-'),
                    'qty' => (int) ($row['qty'] ?? 0),
                    'gross_sales' => round($grossSales, 2),
                    'payout' => round($payout, 2),
                    'hpp' => round($hpp, 2),
                    'ad_cost' => round($allocatedAdCost, 2),
                    'ads_data_quality' => $adsQuality,
                    'ad_cost_settlement' => round((float) ($row['ad_cost'] ?? 0), 2),
                    'gross_profit' => round($grossProfit, 2),
                    'operating_profit' => round($operatingProfit, 2),
                    'margin_pct' => $grossSales > 0 ? round(($operatingProfit / $grossSales) * 100, 2) : 0.0,
                ];
            })->values()->all();
    }

    /**
     * Return product rows from eligible orders which are not yet ready for
     * final profit reporting. These rows intentionally carry zero HPP and
     * payout when the source does not have those facts yet.
     */
    private function operationalProductItems(array $filters): array
    {
        $gross = 'COALESCE(NULLIF(ms.buyer_payment_amount, 0), NULLIF(mo.total_amount, 0), NULLIF(mo.total_paid_customer, 0), NULLIF(mo.subtotal_items, 0), 0)';

        $query = DB::table('marketplace_order_items as oi')
            ->join('marketplace_orders as mo', 'mo.id', '=', 'oi.marketplace_order_id')
            ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
            ->whereNotNull('mo.ordered_at')
            ->whereRaw($this->isRevenueStatus())
            ->where(function ($query) {
                $query->whereNull('mo.financial_data_status')
                    ->orWhere('mo.financial_data_status', '!=', MarketplaceFinancialDataQualityService::ORDER_READY);
            })
            ->where(function ($query) {
                $query->where('oi.data_status', 'valid')
                    ->orWhereNull('oi.data_status');
            })
            ->select([
                'oi.id',
                'oi.marketplace_order_id as order_id',
                'oi.internal_item_id',
                'oi.item_name',
                'oi.item_name_snapshot',
                'oi.model_sku',
                'oi.item_sku',
                'oi.external_sku',
                'oi.qty',
                'oi.price',
                'oi.hpp_snapshot',
                'ms.final_income',
            ])
            ->selectRaw("{$gross} AS order_gross_sales");
        $rows = $this->applyDateAndStoreFilters($query, $filters, 'mo')->get();

        $productRows = [];
        foreach ($rows->groupBy('order_id') as $orderRows) {
            $lineSalesTotal = (float) $orderRows->sum(function ($row): float {
                return max((float) ($row->price ?? 0), 0) * max((int) ($row->qty ?? 0), 0);
            });
            $rowCount = max($orderRows->count(), 1);
            $orderGrossSales = (float) ($orderRows->first()->order_gross_sales ?? 0);
            $orderPayout = (float) ($orderRows->first()->final_income ?? 0);

            foreach ($orderRows as $row) {
                $qty = max((int) ($row->qty ?? 0), 0);
                $lineSales = max((float) ($row->price ?? 0), 0) * $qty;
                $share = $lineSalesTotal > 0 ? $lineSales / $lineSalesTotal : 1 / $rowCount;
                $key = (string) ($row->internal_item_id ?: $row->model_sku ?: $row->item_sku ?: $row->external_sku ?: $row->id);
                $hpp = (float) ($row->hpp_snapshot ?? 0) * $qty;

                $productRows[$key] ??= [
                    'item_key' => $key,
                    'item_name' => (string) ($row->item_name ?: $row->item_name_snapshot ?: '-'),
                    'sku' => (string) ($row->model_sku ?: $row->item_sku ?: $row->external_sku ?: '-'),
                    'qty' => 0,
                    'gross_sales' => 0.0,
                    'payout' => 0.0,
                    'hpp' => 0.0,
                    'ad_cost' => 0.0,
                    'ad_cost_settlement' => 0.0,
                    'gross_profit' => 0.0,
                    'operating_profit' => 0.0,
                    'margin_pct' => 0.0,
                ];

                $grossSales = $orderGrossSales * $share;
                $payout = $orderPayout * $share;
                $productRows[$key]['qty'] += $qty;
                $productRows[$key]['gross_sales'] += $grossSales;
                $productRows[$key]['payout'] += $payout;
                $productRows[$key]['hpp'] += $hpp;
                $productRows[$key]['gross_profit'] += $payout - $hpp;
                $productRows[$key]['operating_profit'] += $payout - $hpp;
            }
        }

        return array_values($productRows);
    }

    /**
     * Return order detail for the lazy cash-detail drawer. The all-status
     * view includes cancelled rows for audit, while its aggregate still
     * excludes cancelled orders from revenue.
     */
    public function cashOrders(array $filters, int $page = 1, int $perPage = 50, string $settlement = 'settled'): array
    {
        $filters = $this->normalizeFilters($filters);
        $page = max(1, $page);
        $perPage = max(10, min(100, $perPage));
        $settlement = in_array($settlement, ['all', 'unsettled', 'shipped', 'warehouse', 'confirm', 'cancelled', 'return_refund'], true) ? $settlement : 'settled';
        $base = match ($settlement) {
            'all' => $this->allCashBase($filters),
            'unsettled' => $this->unsettledOrdersBase($filters),
            'shipped' => $this->cashStatusBase($filters, 'shipped'),
            'warehouse' => $this->cashStatusBase($filters, 'warehouse'),
            'confirm' => $this->cashStatusBase($filters, 'confirm'),
            'cancelled' => $this->cashStatusBase($filters, 'cancelled'),
            'return_refund' => $this->returnRefundBase($filters),
            default => $this->cashBase($filters),
        };

        $paginator = $base
            ->join('stores as st', 'st.id', '=', 'mo.store_id')
            ->join('channels as ch', 'ch.id', '=', 'st.channel_id')
            ->select([
                'mo.id',
                'mo.channel_order_id',
                'mo.external_order_id',
                'mo.order_status',
                'mo.status',
                'mo.payment_method',
                'mo.ordered_at',
                'mo.total_amount',
                'mo.total_paid_customer',
                'mo.subtotal_items',
                'mo.raw_json as order_raw_json',
                'mo.store_id',
                'st.name as store_name',
                'ch.code as platform',
                'ms.data_status',
                'ms.settlement_time',
                'ms.buyer_payment_amount',
                'ms.seller_voucher',
                'ms.raw_json as settlement_raw_json',
                'ms.final_income',
                'ms.drc_adjustable_refund',
                'ms.return_refund_status',
                'ms.refund_source',
                'ms.reversal_amount',
                'ms.reversal_source',
                'ms.commission_fee',
                'ms.service_fee',
                'ms.transaction_fee',
                'ms.affiliate_fee',
                'ms.activity_fee',
                'ms.actual_shipping_fee',
                'ms.shipping_cost_amount',
                'ms.shipping_fee_subsidy',
                'ms.shipping_insurance_fee',
                'ms.escrow_tax',
                DB::raw($this->returnRefundExistsSql().' AS has_return_refund'),
                DB::raw($this->warehouseBookingExistsSql().' AS has_warehouse_booking'),
            ])
            ->orderByDesc('ms.settlement_time')
            ->orderByDesc('mo.ordered_at')
            ->paginate($perPage, ['*'], 'page', $page);

        $orderIds = collect($paginator->items())->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $internalCategoriesByOrder = $this->internalCategoriesByOrderIds($orderIds);
        $internalItemQtyByOrder = $this->internalItemQtyByOrderIds($orderIds);
        $internalItemCogsByOrder = $this->internalItemCogsByOrderIds($orderIds);

        $marketplaceFee = fn ($row): float => collect(self::MARKETPLACE_FEE_FIELDS)
            ->sum(fn (string $field) => (float) ($row->{$field} ?? 0));
        $affiliateFee = fn ($row): float => collect(self::AFFILIATE_FEE_FIELDS)
            ->sum(fn (string $field) => (float) ($row->{$field} ?? 0));

        $data = collect($paginator->items())->map(function ($row) use ($marketplaceFee, $affiliateFee, $internalCategoriesByOrder, $internalItemQtyByOrder, $internalItemCogsByOrder): array {
            $grossSales = $this->cashOrderGrossSales($row);
            $marketplaceFees = $marketplaceFee($row);
            $affiliateFees = $affiliateFee($row);
            $cashPayout = round((float) ($row->final_income ?? 0), 2);
            $cogs = round((float) ($internalItemCogsByOrder[(int) $row->id] ?? 0), 2);
            $grossProfit = round($cashPayout - $cogs, 2);
            $targetNetMargin = self::TARGET_NET_MARGIN_RATE * 100;
            $targetNetMarginAmount = $cashPayout > 0 ? $cashPayout * self::TARGET_NET_MARGIN_RATE : 0.0;
            $breakEvenAdBudget = round(max(0, $grossProfit), 2);
            $targetAdBudget = round(max(0, $grossProfit - $targetNetMarginAmount), 2);
            $statusGroup = $this->cashOrderStatusGroup($row);
            $settlement = new MarketplaceOrderSettlement;
            $settlement->setRawAttributes([
                'commission_fee' => $row->commission_fee,
                'service_fee' => $row->service_fee,
                'transaction_fee' => $row->transaction_fee,
                'affiliate_fee' => $row->affiliate_fee,
                'activity_fee' => $row->activity_fee,
                'actual_shipping_fee' => $row->actual_shipping_fee ?? null,
                'shipping_cost_amount' => $row->shipping_cost_amount ?? null,
                'shipping_fee_subsidy' => $row->shipping_fee_subsidy ?? null,
                'shipping_insurance_fee' => $row->shipping_insurance_fee,
                'escrow_tax' => $row->escrow_tax,
                'raw_json' => $row->settlement_raw_json,
            ], true);
            $buyerPayment = collect([
                $row->buyer_payment_amount ?? null,
                $row->total_amount ?? null,
                $row->total_paid_customer ?? null,
                $row->subtotal_items ?? null,
            ])->map(fn ($value) => (float) $value)->first(fn (float $value) => $value > 0) ?? $grossSales;

            return [
                'order_id' => (int) $row->id,
                'channel_order_id' => (string) ($row->channel_order_id ?: $row->external_order_id ?: "#{$row->id}"),
                'store_id' => (int) $row->store_id,
                'store_name' => (string) ($row->store_name ?: 'Tanpa toko'),
                'internal_categories' => $internalCategoriesByOrder[(int) $row->id] ?? ['Belum termapping'],
                'internal_category' => implode(', ', $internalCategoriesByOrder[(int) $row->id] ?? ['Belum termapping']),
                'internal_item_qty' => $internalItemQtyByOrder[(int) $row->id] ?? 0,
                'status' => (string) ($row->order_status ?: $row->status ?: '-'),
                'status_group' => $statusGroup['key'],
                'status_group_label' => $statusGroup['label'],
                'platform' => (string) ($row->platform ?? ''),
                'return_refund_status' => (string) ($row->return_refund_status ?: MarketplaceOrderSettlement::RETURN_STATUS_NONE),
                'refund_source' => (string) ($row->refund_source ?? ''),
                'reversal_amount' => round((float) ($row->reversal_amount ?? 0), 2),
                'reversal_source' => (string) ($row->reversal_source ?? ''),
                'payment_method' => $this->cashPaymentMethod($row),
                'settlement_status' => (string) ($row->data_status ?: 'not_settled'),
                'ordered_at' => $row->ordered_at,
                'settlement_time' => $row->settlement_time,
                'gross_sales' => round($grossSales, 2),
                'net_sales' => round($grossSales, 2),
                'buyer_payment_amount' => round($buyerPayment, 2),
                'cash_payout' => $cashPayout,
                'cogs' => $cogs,
                'gross_profit' => $grossProfit,
                'margin_before_ads' => $cashPayout > 0 ? round(($grossProfit / $cashPayout) * 100, 2) : null,
                'target_net_margin' => $targetNetMargin,
                'bep_ad_budget' => $breakEvenAdBudget,
                'bep_acos' => $cashPayout > 0 ? round(($breakEvenAdBudget / $cashPayout) * 100, 2) : null,
                'bep_roas' => $breakEvenAdBudget > 0 ? round($cashPayout / $breakEvenAdBudget, 2) : null,
                'target_ad_budget' => $targetAdBudget,
                'target_roas' => $targetAdBudget > 0 ? round($cashPayout / $targetAdBudget, 2) : null,
                'marketplace_fee' => round($marketplaceFees, 2),
                'affiliate_fee' => round($affiliateFees, 2),
                'commission_fee' => round((float) ($row->commission_fee ?? 0), 2),
                'service_fee' => round((float) ($row->service_fee ?? 0), 2),
                'transaction_fee' => round((float) ($row->transaction_fee ?? 0), 2),
                'shipping_insurance_fee' => round((float) ($row->shipping_insurance_fee ?? 0), 2),
                'escrow_tax' => round((float) ($row->escrow_tax ?? 0), 2),
                'affiliate_fee_raw' => round((float) ($row->affiliate_fee ?? 0), 2),
                'activity_fee' => round((float) ($row->activity_fee ?? 0), 2),
                'refund' => round((float) ($row->drc_adjustable_refund ?? 0), 2),
                'total_fees' => round($marketplaceFees + $affiliateFees, 2),
                'fee_breakdown' => $settlement->analyticsFeeBreakdown(),
            ];
        })->values()->all();

        $feeAnalysis = $perPage >= 50
            ? $this->canonicalFeeAnalysis($filters, $settlement)
            : ['totals' => [], 'types' => [], 'stores' => []];
        $cashSummary = $this->cashAggregate($filters, $settlement, true);

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => $cashSummary,
            'fee_kpis' => $this->feeOrderKpis($filters, $settlement, $cashSummary),
            'canonical_fee_totals' => $feeAnalysis['totals'],
            'fee_by_type' => $feeAnalysis['types'],
            'fee_by_store' => $feeAnalysis['stores'],
        ];
    }

    /**
     * KPI basis for the Fee by order drill-down. Ads are period/store facts,
     * so actual ROAS is intentionally blended across the active cash scope;
     * it must not be presented as per-order attribution.
     */
    private function feeOrderKpis(array $filters, string $settlement, array $cashSummary): array
    {
        $base = match ($settlement) {
            'all' => $this->allCashBase($filters)->whereRaw($this->isRevenueStatus()),
            'unsettled' => $this->unsettledOrdersBase($filters),
            'shipped', 'warehouse', 'confirm', 'cancelled' => $this->cashStatusBase($filters, $settlement),
            'return_refund' => $this->returnRefundBase($filters),
            default => $this->cashBase($filters),
        };
        $hppBasis = 0.0;
        $missingCogs = 0;
        $base->select('mo.id', 'mo.raw_json as order_raw_json')
            ->chunkById(250, function ($orders) use (&$hppBasis, &$missingCogs): void {
                foreach ($this->profitLedgerCogs($orders) as $cost) {
                    $hppBasis += $cost['amount'];
                    $missingCogs += (int) $cost['missing'];
                }
            }, 'mo.id', 'id');
        $ads = $this->adsAggregate($filters);
        $adsQuality = $this->adsQuality($filters)['total'];
        $netSales = max(0, (float) ($cashSummary['cash_order_revenue'] ?? 0));
        $payout = (float) ($cashSummary['cash_payout'] ?? 0);
        $adCost = max(0, (float) ($ads['ad_cost'] ?? 0));
        $grossProfit = $payout - $hppBasis;
        $breakEvenAdBudget = round(max(0, $grossProfit), 2);
        $targetNetMargin = self::TARGET_NET_MARGIN_RATE * 100;
        $targetAdBudget = round(max(0, $grossProfit - ($netSales * self::TARGET_NET_MARGIN_RATE)), 2);
        $netProfitAfterAds = round($grossProfit - $adCost, 2);
        $profitAvailable = $settlement === 'settled' && $missingCogs === 0 && $adsQuality['has_data'];

        return [
            'scope' => $settlement,
            'scope_label' => $settlement === 'settled' ? 'Order dengan payout sudah cair' : 'Scope tab aktif',
            'net_sales' => round($netSales, 2),
            'payout' => round($payout, 2),
            'hpp' => round($hppBasis, 2),
            'ad_cost' => round($adCost, 2),
            'ads_data_quality' => $adsQuality,
            'is_profit_final' => $profitAvailable && $adsQuality['is_complete'],
            'ad_cost_source' => (string) ($ads['ad_cost_source'] ?? 'none'),
            'actual_roas' => $adCost > 0 ? round($netSales / $adCost, 2) : null,
            'actual_acos' => $netSales > 0 ? round(($adCost / $netSales) * 100, 2) : null,
            'target_net_margin' => round($targetNetMargin, 2),
            'target_ad_budget' => $profitAvailable ? $targetAdBudget : null,
            'target_roas' => $profitAvailable && $targetAdBudget > 0 ? round($netSales / $targetAdBudget, 2) : null,
            'target_acos' => $profitAvailable && $netSales > 0 ? round(($targetAdBudget / $netSales) * 100, 2) : null,
            'break_even_ad_budget' => $profitAvailable ? $breakEvenAdBudget : null,
            'break_even_roas' => $profitAvailable && $breakEvenAdBudget > 0 ? round($netSales / $breakEvenAdBudget, 2) : null,
            'net_profit_after_ads' => $profitAvailable ? $netProfitAfterAds : null,
            'margin_after_ads' => $profitAvailable && $netSales > 0 ? round(($netProfitAfterAds / $netSales) * 100, 2) : null,
            'is_profit_available' => $profitAvailable,
            'basis' => 'net_sales_divided_by_ads_cost',
            'is_blended_roas' => true,
            'missing_cogs_count' => $missingCogs,
            'ads_basis' => 'store_period',
        ];
    }

    /**
     * Aggregate the canonical mapping for the active revenue table. This is
     * intentionally limited to the full-size revenue request; the eight small
     * tab-summary requests do not need to repeat the raw JSON scan.
     */
    private function canonicalFeeAnalysis(array $filters, string $settlement): array
    {
        $base = match ($settlement) {
            'all' => $this->allCashBase($filters),
            'unsettled' => $this->unsettledOrdersBase($filters),
            'shipped' => $this->cashStatusBase($filters, 'shipped'),
            'warehouse' => $this->cashStatusBase($filters, 'warehouse'),
            'confirm' => $this->cashStatusBase($filters, 'confirm'),
            'cancelled' => $this->cashStatusBase($filters, 'cancelled'),
            'return_refund' => $this->returnRefundBase($filters),
            default => $this->cashBase($filters),
        };
        if (in_array($settlement, ['all', 'cancelled'], true)) {
            $base->whereRaw($this->isRevenueStatus());
        }

        // Fee totals are sourced from settlement rows. Keep the chunk key
        // non-null because the cash bases intentionally use a left join for
        // orders that have not settled yet.
        $base->whereNotNull('ms.id');

        $totals = [];
        $burdenTotals = [];
        $stores = [];
        $base
            ->join('stores as fee_store', 'fee_store.id', '=', 'mo.store_id')
            ->select([
                'mo.store_id',
                'fee_store.name as fee_store_name',
                'ms.commission_fee',
                'ms.service_fee',
                'ms.transaction_fee',
                'ms.affiliate_fee',
                'ms.activity_fee',
                'ms.actual_shipping_fee',
                'ms.shipping_cost_amount',
                'ms.shipping_fee_subsidy',
                'ms.shipping_insurance_fee',
                'ms.escrow_tax',
                'ms.raw_json as settlement_raw_json',
            ])
            ->orderBy('ms.id')
            ->lazy(250)
            ->each(function ($row) use (&$totals, &$burdenTotals, &$stores): void {
                $settlementModel = new MarketplaceOrderSettlement;
                $settlementModel->setRawAttributes([
                    'commission_fee' => $row->commission_fee,
                    'service_fee' => $row->service_fee,
                    'transaction_fee' => $row->transaction_fee,
                    'affiliate_fee' => $row->affiliate_fee,
                    'activity_fee' => $row->activity_fee,
                    'actual_shipping_fee' => $row->actual_shipping_fee ?? null,
                    'shipping_cost_amount' => $row->shipping_cost_amount ?? null,
                    'shipping_fee_subsidy' => $row->shipping_fee_subsidy ?? null,
                    'shipping_insurance_fee' => $row->shipping_insurance_fee,
                    'escrow_tax' => $row->escrow_tax,
                    'raw_json' => $row->settlement_raw_json,
                ], true);

                foreach ($settlementModel->analyticsFeeBreakdown() as $item) {
                    $code = (string) ($item['code'] ?? 'other_fee');
                    $burden = in_array((string) ($item['burden'] ?? ''), ['seller', 'platform', 'logistics'], true)
                        ? (string) $item['burden']
                        : ($code === 'shipping_subsidy' ? 'platform' : 'seller');
                    // Selisih ongkir adalah derived seller burden. Jangan
                    // masukkan ke canonical totals karena shipping_cost
                    // dan shipping_subsidy sudah menjadi sumber totalnya.
                    if ($code !== 'shipping_difference') {
                        $totals[$code] ??= [
                            'code' => $code,
                            'label' => (string) ($item['label'] ?? $code),
                            'category' => (string) ($item['category'] ?? 'fee'),
                            'amount' => 0.0,
                            'count' => 0,
                        ];
                        $totals[$code]['amount'] += (float) ($item['amount'] ?? 0);
                        $totals[$code]['count']++;
                    }

                    $burdenKey = $burden.'|'.$code;
                    $burdenTotals[$burdenKey] ??= [
                        'code' => $code,
                        'label' => (string) ($item['label'] ?? $code),
                        'category' => (string) ($item['category'] ?? 'fee'),
                        'burden' => $burden,
                        'amount' => 0.0,
                        'count' => 0,
                        'details' => [],
                    ];
                    $burdenTotals[$burdenKey]['amount'] += (float) ($item['amount'] ?? 0);
                    $burdenTotals[$burdenKey]['count']++;
                    if ($code === 'other_fee') {
                        $detailSource = (string) ($item['source'] ?? 'settlement_fee_breakdown');
                        $detailKey = $detailSource.'|'.(string) ($item['label'] ?? $code);
                        $burdenTotals[$burdenKey]['details'][$detailKey] ??= [
                            'code' => $code,
                            'label' => (string) ($item['label'] ?? $code),
                            'source' => $detailSource,
                            'amount' => 0.0,
                            'count' => 0,
                        ];
                        $burdenTotals[$burdenKey]['details'][$detailKey]['amount'] += (float) ($item['amount'] ?? 0);
                        $burdenTotals[$burdenKey]['details'][$detailKey]['count']++;
                    }

                    $feeGroup = $code === 'affiliate_fee' || (string) ($item['category'] ?? '') === 'affiliate'
                        ? 'affiliate'
                        : $burden;

                    // Ongkir memiliki section tersendiri. Jangan campurkan
                    // biaya kirim ke performa fee per toko atau Seller fee.
                    if ($feeGroup === 'logistics') {
                        continue;
                    }

                    $storeKey = (string) ($row->store_id ?? 'unknown').'|'.$feeGroup;
                    $stores[$storeKey] ??= [
                        'store_id' => $row->store_id ?? 'unknown',
                        'store_name' => (string) ($row->fee_store_name ?: 'Toko tidak diketahui'),
                        'burden' => $burden,
                        'fee_group' => $feeGroup,
                        'cost_type' => 'fee',
                        'amount' => 0.0,
                        'count' => 0,
                    ];
                    $stores[$storeKey]['amount'] += (float) ($item['amount'] ?? 0);
                    $stores[$storeKey]['count']++;
                }
            });

        foreach ($this->adsStoreSummary($filters) as $adRow) {
            $adCost = (float) ($adRow->ad_cost ?? 0);
            if ($adCost <= 0) {
                continue;
            }

            $storeKey = (string) ($adRow->store_id ?? 'unknown').'|ads';
            $stores[$storeKey] = [
                'store_id' => $adRow->store_id ?? 'unknown',
                'store_name' => (string) ($adRow->store_name ?: 'Toko tidak diketahui'),
                'burden' => 'seller',
                'fee_group' => 'ads',
                'cost_type' => 'ads',
                'source' => (string) ($adRow->ad_cost_source ?? 'none'),
                'amount' => round($adCost, 2),
                'count' => 0,
            ];
        }

        $normalize = function (array $item): array {
            $details = collect((array) ($item['details'] ?? []))
                ->map(fn (array $detail): array => array_merge($detail, [
                    'amount' => round((float) ($detail['amount'] ?? 0), 2),
                    'count' => (int) ($detail['count'] ?? 0),
                ]))
                ->sortByDesc('amount')
                ->values()
                ->all();

            return array_merge($item, [
                'amount' => round((float) $item['amount'], 2),
                'count' => (int) $item['count'],
                'details' => $details,
            ]);
        };

        return [
            'totals' => collect($totals)
                ->map($normalize)
                ->filter(fn (array $item): bool => $item['amount'] > 0)
                ->sortByDesc('amount')
                ->values()
                ->all(),
            'types' => collect($burdenTotals)
                ->map($normalize)
                ->filter(fn (array $item): bool => $item['amount'] > 0)
                ->sortByDesc('amount')
                ->values()
                ->all(),
            'stores' => collect($stores)
                ->map($normalize)
                ->filter(fn (array $item): bool => $item['amount'] > 0)
                ->sortByDesc('amount')
                ->values()
                ->all(),
        ];
    }

    /**
     * Resolve the internal item categories for only the paginated orders shown
     * in the drill-down. Both the canonical and legacy item foreign keys are
     * supported because historical marketplace rows can use either one.
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, array<int, string>>
     */
    private function internalCategoriesByOrderIds(array $orderIds): array
    {
        $orderIds = collect($orderIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        $categories = $orderIds->mapWithKeys(fn (int $id): array => [$id => []])->all();
        if ($orderIds->isEmpty()) {
            return $categories;
        }

        $items = DB::table('marketplace_order_items as oi')
            ->leftJoin('items as i', function ($join): void {
                $join->on('i.id', '=', 'oi.internal_item_id')
                    ->orOn('i.id', '=', 'oi.item_id');
            })
            ->leftJoin('item_categories as ic', 'ic.id', '=', 'i.item_category_id')
            ->where(function ($query) use ($orderIds): void {
                $query->whereIn('oi.marketplace_order_id', $orderIds->all())
                    ->orWhereIn('oi.order_id', $orderIds->all());
            })
            ->select([
                'oi.marketplace_order_id',
                'oi.order_id',
                'ic.code as category_code',
            ])
            ->get();

        foreach ($items as $item) {
            $category = trim((string) ($item->category_code ?? ''));
            if ($category === '') {
                continue;
            }

            foreach (array_unique([(int) $item->marketplace_order_id, (int) $item->order_id]) as $orderId) {
                if ($orderId <= 0 || ! array_key_exists($orderId, $categories)) {
                    continue;
                }

                if (! in_array($category, $categories[$orderId], true)) {
                    $categories[$orderId][] = $category;
                }
            }
        }

        foreach ($categories as $orderId => $orderCategories) {
            if ($orderCategories === []) {
                $categories[$orderId] = ['Belum termapping'];
            }
        }

        return $categories;
    }

    /**
     * Sum ordered quantities for the paginated drill-down rows. The query
     * reads both canonical and legacy foreign keys, but each item row is
     * counted only once.
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, int>
     */
    private function internalItemQtyByOrderIds(array $orderIds): array
    {
        $orderIds = collect($orderIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        $quantities = $orderIds->mapWithKeys(fn (int $id): array => [$id => 0])->all();
        if ($orderIds->isEmpty()) {
            return $quantities;
        }

        $items = DB::table('marketplace_order_items as oi')
            ->where(function ($query) use ($orderIds): void {
                $query->whereIn('oi.marketplace_order_id', $orderIds->all())
                    ->orWhereIn('oi.order_id', $orderIds->all());
            })
            ->select([
                'oi.marketplace_order_id',
                'oi.order_id',
                'oi.qty',
            ])
            ->get();

        foreach ($items as $item) {
            $qty = max(0, (int) ($item->qty ?? 0));
            foreach (array_unique([(int) $item->marketplace_order_id, (int) $item->order_id]) as $orderId) {
                if ($orderId <= 0 || ! array_key_exists($orderId, $quantities)) {
                    continue;
                }

                $quantities[$orderId] += $qty;
            }
        }

        return $quantities;
    }

    /**
     * Sum the internal item cost for only the paginated drill-down rows.
     * HPP snapshots are stored per unit; when a line total snapshot exists,
     * prefer that total to avoid multiplying it twice.
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, float>
     */
    private function internalItemCogsByOrderIds(array $orderIds): array
    {
        $orderIds = collect($orderIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        $cogs = $orderIds->mapWithKeys(fn (int $id): array => [$id => 0.0])->all();
        if ($orderIds->isEmpty()) {
            return $cogs;
        }

        $items = DB::table('marketplace_order_items as oi')
            ->where(function ($query) use ($orderIds): void {
                $query->whereIn('oi.marketplace_order_id', $orderIds->all())
                    ->orWhereIn('oi.order_id', $orderIds->all());
            })
            ->select([
                'oi.marketplace_order_id',
                'oi.order_id',
                'oi.qty',
                'oi.hpp_snapshot',
                'oi.hpp_total_snapshot',
            ])
            ->get();

        foreach ($items as $item) {
            $qty = max(0, (int) ($item->qty ?? 0));
            $hppTotalSnapshot = (float) ($item->hpp_total_snapshot ?? 0);
            $hppSnapshot = (float) ($item->hpp_snapshot ?? 0);
            $lineCogs = $hppTotalSnapshot > 0 ? $hppTotalSnapshot : ($hppSnapshot * $qty);

            if ($lineCogs <= 0) {
                continue;
            }

            foreach (array_unique([(int) $item->marketplace_order_id, (int) $item->order_id]) as $orderId) {
                if ($orderId <= 0 || ! array_key_exists($orderId, $cogs)) {
                    continue;
                }

                $cogs[$orderId] += $lineCogs;
            }
        }

        return collect($cogs)
            ->map(fn (float $amount): float => round($amount, 2))
            ->all();
    }

    private function cashOrderGrossSales($row): float
    {
        $grossSales = $this->cashOrderGrossSalesBeforeSellerDiscount($row);

        return round(max(0, $grossSales - $this->cashOrderSellerDiscount($row)), 2);
    }

    private function cashOrderGrossSalesBeforeSellerDiscount($row): float
    {
        $decode = function ($value): array {
            if (is_array($value)) {
                return $value;
            }

            $decoded = json_decode((string) $value, true);

            return is_array($decoded) ? $decoded : [];
        };
        $settlement = $decode($row->settlement_raw_json ?? null);
        $order = $decode($row->order_raw_json ?? null);
        $sources = array_filter([
            $settlement['income_details'] ?? null,
            $settlement,
            $order,
        ], 'is_array');

        $grossSales = null;
        foreach ($sources as $source) {
            foreach (['order_selling_price', 'cost_of_goods_sold', 'order_discounted_price'] as $key) {
                $value = (float) ($source[$key] ?? 0);
                if ($value > 0) {
                    $grossSales = $value;
                    break 2;
                }
            }
        }

        if ($grossSales === null) {
            foreach ([
                $settlement['items'] ?? [],
                $order['item_list'] ?? [],
            ] as $items) {
                $total = collect(is_array($items) ? $items : [])->sum(function ($item): float {
                    if (! is_array($item)) {
                        return 0.0;
                    }

                    $price = (float) ($item['selling_price'] ?? $item['discounted_price'] ?? $item['model_discounted_price'] ?? 0);
                    $qty = (float) ($item['quantity_purchased'] ?? $item['model_quantity_purchased'] ?? $item['active_qty'] ?? 1);

                    return $price * max(1, $qty);
                });
                if ($total > 0) {
                    $grossSales = $total;
                    break;
                }
            }
        }

        if ($grossSales === null) {
            foreach (['buyer_payment_amount', 'total_amount', 'total_paid_customer', 'subtotal_items'] as $field) {
                if ((float) ($row->{$field} ?? 0) > 0) {
                    return round((float) $row->{$field}, 2);
                }
            }

            return 0.0;
        }

        return round($grossSales, 2);
    }

    private function cashOrderSellerDiscount($row): float
    {
        $decode = function ($value): array {
            if (is_array($value)) {
                return $value;
            }

            $decoded = json_decode((string) $value, true);

            return is_array($decoded) ? $decoded : [];
        };
        $settlement = $decode($row->settlement_raw_json ?? null);
        $order = $decode($row->order_raw_json ?? null);
        $sources = array_filter([
            $settlement['income_details'] ?? null,
            $settlement,
            $order,
        ], 'is_array');

        $sellerVoucher = max((float) ($row->seller_voucher ?? 0), 0);
        if ($sellerVoucher <= 0) {
            foreach ($sources as $source) {
                $sellerVoucher = (float) ($source['voucher_from_seller'] ?? $source['seller_voucher'] ?? 0);
                if ($sellerVoucher > 0) {
                    break;
                }
            }
        }

        return round(max(0, $sellerVoucher), 2);
    }

    private function cashPaymentMethod($row): ?string
    {
        $paymentMethod = trim((string) ($row->payment_method ?? ''));
        if ($paymentMethod !== '') {
            return $paymentMethod;
        }

        $rawOrder = $row->order_raw_json ?? null;
        if (! is_array($rawOrder)) {
            $rawOrder = json_decode((string) $rawOrder, true);
        }
        if (! is_array($rawOrder)) {
            return null;
        }

        foreach (['payment_method', 'pay_method', 'buyer_payment_method', 'payment_info.payment_method'] as $key) {
            $value = data_get($rawOrder, $key);
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    private function cashOrderStatusGroup($row): array
    {
        $status = strtoupper(trim((string) ($row->order_status ?: $row->status ?: '')));

        if (in_array((string) ($row->return_refund_status ?? ''), MarketplaceOrderSettlement::RETURN_REFUND_STATUSES, true)
            || (int) ($row->has_return_refund ?? 0) === 1
            || in_array($status, ['TO_RETURN', 'RETURNING', 'RETURNED', 'REFUND', 'REFUNDED'], true)) {
            return ['key' => 'return_refund', 'label' => 'Return / Refund'];
        }

        if (in_array($status, ['CANCELLED', 'CANCELED', 'BATAL', 'IN_CANCEL'], true)) {
            return ['key' => 'cancelled', 'label' => 'Dibatalkan'];
        }

        if ($status === 'COMPLETED') {
            return ['key' => 'completed', 'label' => 'Completed · '.(! empty($row->settlement_time) ? 'Sudah cair' : 'Belum cair')];
        }

        if ($status === 'TO_CONFIRM_RECEIVE') {
            return ['key' => 'confirm', 'label' => 'Menunggu konfirmasi'];
        }

        if ((int) ($row->has_warehouse_booking ?? 0) === 1) {
            return ['key' => 'warehouse', 'label' => 'Disimpan di Gudang Shopee'];
        }

        if (in_array($status, ['READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'READY_TO_HANDOVER', 'TO_RETURN'], true)) {
            return ['key' => 'shipped', 'label' => 'Masih dikirim'];
        }

        return ['key' => 'other', 'label' => 'Status lainnya'];
    }

    private function cashStatusBase(array $filters, string $group)
    {
        $status = "UPPER(COALESCE(NULLIF(mo.order_status, ''), mo.status, ''))";
        $base = $this->allCashBase($filters);

        return match ($group) {
            'shipped' => $base
                ->whereRaw("{$status} IN ('READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'READY_TO_HANDOVER')")
                ->whereRaw('NOT '.$this->returnRefundExistsSql()),
            'warehouse' => $base
                ->whereRaw($this->warehouseBookingExistsSql())
                ->whereRaw("{$status} NOT IN ('CANCELLED', 'CANCELED', 'CANCELLED_BEFORE_SHIPPING', 'BATAL', 'IN_CANCEL', 'TO_RETURN', 'RETURNING', 'RETURNED', 'REFUND', 'REFUNDED')")
                ->whereRaw('NOT '.$this->returnRefundExistsSql()),
            'confirm' => $base
                ->whereRaw("{$status} = 'TO_CONFIRM_RECEIVE'")
                ->whereRaw('NOT '.$this->returnRefundExistsSql()),
            'cancelled' => $base
                ->whereRaw("{$status} IN ('CANCELLED', 'CANCELED', 'CANCELLED_BEFORE_SHIPPING', 'BATAL', 'IN_CANCEL')")
                ->whereRaw('NOT '.$this->returnRefundExistsSql()),
            'return_refund' => $base->where(function ($query) use ($status) {
                $query->whereRaw($this->returnRefundExistsSql())
                    ->orWhereRaw("{$status} IN ('TO_RETURN', 'RETURNING', 'RETURNED', 'REFUND', 'REFUNDED')");
            }),
            default => $base,
        };
    }

    private function returnRefundBase(array $filters)
    {
        $status = "UPPER(COALESCE(NULLIF(mo.order_status, ''), mo.status, ''))";
        $fromTimestamp = Carbon::parse($filters['date_from'])->startOfDay()->timestamp;
        $toTimestamp = Carbon::parse($filters['date_to'])->endOfDay()->timestamp;

        return DB::table('marketplace_orders as mo')
            ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
            ->whereNotNull('mo.ordered_at')
            ->whereIn('mo.store_id', $filters['store_ids'])
            ->where(function ($query) use ($status, $filters, $fromTimestamp, $toTimestamp): void {
                $query->whereExists(function ($subQuery) use ($fromTimestamp, $toTimestamp): void {
                    $subQuery->selectRaw('1')
                        ->from('marketplace_returns as mr_event')
                        ->whereColumn('mr_event.store_id', 'mo.store_id')
                        ->where(function ($orderQuery): void {
                            $orderQuery
                                ->whereColumn('mr_event.order_sn', 'mo.channel_order_id')
                                ->orWhereColumn('mr_event.order_sn', 'mo.external_order_id');
                        })
                        ->whereBetween('mr_event.create_time', [$fromTimestamp, $toTimestamp]);
                })->orWhere(function ($financeQuery) use ($filters): void {
                    $financeQuery
                        ->where(function ($query): void {
                            $query->whereRaw('ABS(COALESCE(ms.drc_adjustable_refund, 0)) > 0')
                                ->orWhereIn('ms.return_refund_status', MarketplaceOrderSettlement::RETURN_REFUND_STATUSES);
                        })
                        ->whereExists(function ($channelQuery): void {
                            $channelQuery->selectRaw('1')
                                ->from('stores as refund_store')
                                ->join('channels as refund_channel', 'refund_channel.id', '=', 'refund_store.channel_id')
                                ->whereColumn('refund_store.id', 'mo.store_id')
                                ->whereRaw('LOWER(refund_channel.code) = ?', ['tiktok']);
                        })
                        ->whereBetween(DB::raw('COALESCE(ms.settlement_time, mo.ordered_at)'), [
                            $filters['date_from'].' 00:00:00',
                            $filters['date_to'].' 23:59:59',
                        ]);
                })->orWhere(function ($statusQuery) use ($status, $filters): void {
                    $statusQuery
                        ->whereRaw("{$status} IN ('TO_RETURN', 'RETURNING', 'RETURNED', 'REFUND', 'REFUNDED')")
                        ->whereBetween('mo.ordered_at', [
                            $filters['date_from'].' 00:00:00',
                            $filters['date_to'].' 23:59:59',
                        ]);
                });
            });
    }

    private function cashOrderRevenueAggregates(array $filters, string $settlement, bool $includePreShipment = false): array
    {
        $base = match ($settlement) {
            'all' => $this->allCashBase($filters),
            'unsettled' => $includePreShipment ? $this->unsettledOrdersBase($filters) : $this->unsettledBase($filters),
            'shipped' => $this->cashStatusBase($filters, 'shipped'),
            'warehouse' => $this->cashStatusBase($filters, 'warehouse'),
            'confirm' => $this->cashStatusBase($filters, 'confirm'),
            'cancelled' => $this->cashStatusBase($filters, 'cancelled'),
            'return_refund' => $this->returnRefundBase($filters),
            default => $this->cashBase($filters),
        };
        $netBase = clone $base;
        if (in_array($settlement, ['all', 'cancelled'], true)) {
            $netBase->whereRaw($this->isRevenueStatus());
        }
        $selectFields = [
            'mo.total_amount',
            'mo.total_paid_customer',
            'mo.subtotal_items',
            'mo.raw_json as order_raw_json',
            'ms.buyer_payment_amount',
            'ms.seller_voucher',
            'ms.raw_json as settlement_raw_json',
        ];
        $grossSales = $base
            ->select($selectFields)
            ->orderBy('mo.id')
            ->lazy(250)
            ->sum(fn ($row) => $this->cashOrderGrossSalesBeforeSellerDiscount($row));
        $netSales = $netBase
            ->select($selectFields)
            ->orderBy('mo.id')
            ->lazy(250)
            ->sum(fn ($row) => $this->cashOrderGrossSales($row));

        return [
            'gross_sales' => round((float) $grossSales, 2),
            'net_sales' => round((float) $netSales, 2),
        ];
    }

    private function hppAggregate(array $filters): array
    {
        $hppExpression = $this->itemHppExpression();
        $row = DB::table('marketplace_order_items as oi')
            ->join('marketplace_orders as mo', 'mo.id', '=', 'oi.marketplace_order_id')
            ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
            ->where('oi.data_status', 'valid')
            ->whereRaw('('.$this->itemHppExpression().') > 0')
            ->whereRaw('COALESCE(mo.ordered_at, mo.order_date) IS NOT NULL')
            ->whereRaw($this->isRevenueStatus())
            ->whereBetween(DB::raw('COALESCE(mo.ordered_at, mo.order_date)'), [
                $filters['date_from'].' 00:00:00',
                $filters['date_to'].' 23:59:59',
            ])
            ->whereIn('mo.store_id', $filters['store_ids'])
            ->selectRaw("SUM({$hppExpression}) AS hpp_total")
            ->selectRaw("SUM(CASE WHEN {$this->cashSettledSql()} THEN {$hppExpression} ELSE 0 END) AS hpp_settled")
            ->selectRaw("SUM(CASE WHEN UPPER(COALESCE(NULLIF(mo.order_status, ''), mo.status, '')) IN ('READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'READY_TO_HANDOVER', 'TO_CONFIRM_RECEIVE', 'COMPLETED') THEN {$hppExpression} ELSE 0 END) AS hpp_shipped")
            ->first();

        $rawFallback = $this->rawOrderHppAggregate($filters);
        $total = round((float) ($row->hpp_total ?? 0) + $rawFallback['total'], 2);
        $settled = round((float) ($row->hpp_settled ?? 0) + $rawFallback['settled'], 2);
        $shipped = round((float) ($row->hpp_shipped ?? 0) + $rawFallback['shipped'], 2);

        return [
            'hpp_total' => $total,
            'hpp_settled' => $settled,
            'hpp_unsettled' => round(max(0, $total - $settled), 2),
            'hpp_shipped' => $shipped,
            'hpp_estimated' => $rawFallback['total'],
            'hpp_missing_order_count' => $this->missingHppOrderCount($filters),
        ];
    }

    private function itemHppExpression(): string
    {
        return 'CASE WHEN COALESCE(oi.hpp_total_snapshot, 0) > 0 THEN oi.hpp_total_snapshot'
            .' ELSE COALESCE(oi.hpp_snapshot, 0) * CASE WHEN oi.qty > 0 THEN oi.qty ELSE 0 END END';
    }

    private function cashSettledSql(): string
    {
        return "ms.settlement_time IS NOT NULL AND UPPER(COALESCE(NULLIF(mo.order_status, ''), mo.status, '')) <> 'TO_CONFIRM_RECEIVE'";
    }

    private function missingHppItemSql(): string
    {
        return "oi.qty > 0 AND (COALESCE(oi.data_status, '') <> 'valid' OR (".$this->itemHppExpression().') <= 0)';
    }

    private function missingHppOrders(array $filters)
    {
        return $this->applyDateAndStoreFilters(DB::table('marketplace_orders as mo'), $filters, 'mo')
            ->whereRaw($this->isRevenueStatus())
            ->where(function ($query): void {
                $query->whereNotExists(function ($items): void {
                    $items->selectRaw('1')->from('marketplace_order_items as oi')
                        ->where(function ($key): void {
                            $key->whereColumn('oi.marketplace_order_id', 'mo.id')
                                ->orWhere(function ($legacy): void {
                                    $legacy->whereNull('oi.marketplace_order_id')->whereColumn('oi.order_id', 'mo.id');
                                });
                        });
                })->orWhereExists(function ($items): void {
                    $items->selectRaw('1')->from('marketplace_order_items as oi')
                        ->where(function ($key): void {
                            $key->whereColumn('oi.marketplace_order_id', 'mo.id')
                                ->orWhere(function ($legacy): void {
                                    $legacy->whereNull('oi.marketplace_order_id')->whereColumn('oi.order_id', 'mo.id');
                                });
                        })->whereRaw($this->missingHppItemSql());
                });
            });
    }

    private function missingHppOrderCount(array $filters): int
    {
        return $this->missingHppOrders($filters)->count();
    }

    /** Paginate affected orders before loading their missing item lines. */
    public function hppAudit(array $filters, int $page = 1): array
    {
        $filters = $this->normalizeFilters($filters);
        $orders = $this->missingHppOrders($filters)
            ->leftJoin('stores as s', 's.id', '=', 'mo.store_id')
            ->select('mo.id', 'mo.store_id', 'mo.channel_order_id', 'mo.external_order_id', 's.name as store_name')
            ->selectRaw('COALESCE(mo.ordered_at, mo.order_date) AS ordered_at')
            ->orderByDesc('ordered_at')->orderByDesc('mo.id')
            ->paginate(25, ['*'], 'page', $page);

        $items = DB::table('marketplace_order_items as oi')
            ->whereIn(DB::raw('COALESCE(oi.marketplace_order_id, oi.order_id)'), $orders->pluck('id')->all())
            ->whereRaw($this->missingHppItemSql())
            ->selectRaw('COALESCE(oi.marketplace_order_id, oi.order_id) AS order_key')
            ->addSelect('oi.id', 'oi.item_name', 'oi.item_name_snapshot', 'oi.marketplace_sku',
                'oi.model_sku', 'oi.item_sku', 'oi.external_sku', 'oi.item_code_snapshot',
                'oi.qty', 'oi.hpp_snapshot', 'oi.hpp_total_snapshot', 'oi.data_status', 'oi.issue_reason', 'oi.internal_item_id', 'oi.item_id')
            ->orderBy('oi.id')->get()->groupBy('order_key');

        $eligibleOrders = $this->applyDateAndStoreFilters(DB::table('marketplace_orders as mo'), $filters, 'mo')
            ->whereRaw($this->isRevenueStatus())->count();

        return [
            'data' => $orders->getCollection()->map(function ($order) use ($items): array {
                return [
                    'id' => $order->id,
                    'order_number' => $order->channel_order_id ?: $order->external_order_id,
                    'store_id' => $order->store_id,
                    'store_name' => $order->store_name,
                    'ordered_at' => $order->ordered_at,
                    'items' => $items->get($order->id, collect())->map(fn ($item) => [
                        'id' => $item->id,
                        'sku' => $item->marketplace_sku ?: $item->model_sku ?: $item->item_sku ?: $item->external_sku ?: $item->item_code_snapshot,
                        'name' => $item->item_name ?: $item->item_name_snapshot,
                        'qty' => (int) $item->qty,
                        'hpp' => (float) $item->hpp_total_snapshot > 0 && (int) $item->qty > 0
                            ? round((float) $item->hpp_total_snapshot / (int) $item->qty, 4) : (float) $item->hpp_snapshot,
                        'master_item_id' => $item->internal_item_id ?: $item->item_id,
                        'issue_reason' => $item->issue_reason,
                        'data_status' => $item->data_status,
                    ])->values()->all(),
                ];
            })->values()->all(),
            'current_page' => $orders->currentPage(),
            'last_page' => $orders->lastPage(),
            'total' => $orders->total(),
            'eligible_orders' => $eligibleOrders,
            'coverage_pct' => $eligibleOrders > 0 ? round(($eligibleOrders - $orders->total()) / $eligibleOrders * 100, 1) : null,
        ];
    }

    private function rawOrderHppAggregate(array $filters): array
    {
        $orders = DB::table('marketplace_orders as mo')
            ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
            ->whereRaw('COALESCE(mo.ordered_at, mo.order_date) IS NOT NULL')
            ->whereNotNull('mo.raw_json')
            ->whereRaw($this->isRevenueStatus())
            ->whereBetween(DB::raw('COALESCE(mo.ordered_at, mo.order_date)'), [
                $filters['date_from'].' 00:00:00',
                $filters['date_to'].' 23:59:59',
            ])
            ->whereIn('mo.store_id', $filters['store_ids'])
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('marketplace_order_items as oi')
                    ->whereColumn('oi.marketplace_order_id', 'mo.id')
                    ->where('oi.data_status', 'valid')
                    ->whereRaw('('.$this->itemHppExpression().') > 0');
            })
            ->select([
                'mo.raw_json as order_raw_json',
                'mo.order_status',
                'mo.status',
                'ms.settlement_time',
            ])
            ->get();

        if ($orders->isEmpty()) {
            return ['total' => 0.0, 'settled' => 0.0, 'shipped' => 0.0];
        }

        $decode = static function ($value): array {
            if (is_array($value)) {
                return $value;
            }

            $decoded = json_decode((string) $value, true);

            return is_array($decoded) ? $decoded : [];
        };

        $skuKeys = $orders->flatMap(function ($order) use ($decode) {
            return collect($decode($order->order_raw_json)['item_list'] ?? [])
                ->map(fn ($item) => is_array($item) ? ($item['model_sku'] ?? $item['item_sku'] ?? null) : null)
                ->filter();
        })->unique()->values();

        if ($skuKeys->isEmpty()) {
            return ['total' => 0.0, 'settled' => 0.0, 'shipped' => 0.0];
        }

        $costs = DB::table('items as i')
            ->leftJoin('item_cost_snapshots as ics', function ($join) {
                $join->on('ics.item_id', '=', 'i.id')->where('ics.is_active', true);
            })
            ->whereIn('i.code', $skuKeys->all())
            ->select([
                'i.code',
                'ics.unit_cost as active_unit_cost',
                'i.base_unit_cost',
                'i.hpp',
            ])
            ->get()
            ->keyBy('code');

        $total = 0.0;
        $settled = 0.0;
        $shipped = 0.0;
        foreach ($orders as $order) {
            $isSettled = $order->settlement_time !== null
                && strtoupper((string) ($order->order_status ?: $order->status ?: '')) !== 'TO_CONFIRM_RECEIVE';
            $status = strtoupper((string) ($order->order_status ?: $order->status ?: ''));
            $isShipped = in_array($status, ['READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'READY_TO_HANDOVER', 'TO_CONFIRM_RECEIVE', 'COMPLETED'], true);
            foreach ($decode($order->order_raw_json)['item_list'] ?? [] as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $sku = (string) ($item['model_sku'] ?? $item['item_sku'] ?? '');
                $cost = $costs->get($sku);
                if (! $cost) {
                    continue;
                }

                $unitHpp = (float) ($cost->active_unit_cost ?: $cost->base_unit_cost ?: $cost->hpp ?: 0);
                $qty = max(1, (int) ($item['model_quantity_purchased'] ?? $item['quantity_purchased'] ?? $item['active_qty'] ?? 1));
                $amount = $unitHpp * $qty;
                $total += $amount;
                if ($isSettled) {
                    $settled += $amount;
                }
                if ($isShipped) {
                    $shipped += $amount;
                }
            }
        }

        return [
            'total' => round($total, 2),
            'settled' => round($settled, 2),
            'shipped' => round($shipped, 2),
        ];
    }

    private function returnRefundHppAggregate(array $filters): array
    {
        $returns = DB::table('marketplace_returns as mr')
            ->leftJoin('marketplace_return_items as ri', 'ri.marketplace_return_id', '=', 'mr.id')
            ->whereBetween('mr.create_time', [
                Carbon::parse($filters['date_from'])->startOfDay()->timestamp,
                Carbon::parse($filters['date_to'])->endOfDay()->timestamp,
            ])
            ->whereIn('mr.store_id', $filters['store_ids'])
            ->select([
                'mr.id as return_id',
                'mr.store_id',
                'mr.order_sn',
                'ri.item_sku',
                'ri.variation_sku',
                'ri.return_item_quantity',
            ])
            ->get();

        $returnSkuKeys = $returns->flatMap(fn ($row) => [(string) ($row->variation_sku ?? ''), (string) ($row->item_sku ?? '')])
            ->filter()
            ->unique()
            ->values();
        $masterCosts = $returnSkuKeys->isEmpty()
            ? collect()
            : DB::table('items as i')
                ->leftJoin('item_cost_snapshots as ics', function ($join) {
                    $join->on('ics.item_id', '=', 'i.id')->where('ics.is_active', true);
                })
                ->whereIn('i.code', $returnSkuKeys->all())
                ->select(['i.code', 'ics.unit_cost as active_unit_cost', 'i.base_unit_cost', 'i.hpp'])
                ->get()
                ->keyBy('code');

        $orderKeys = $returns->pluck('order_sn')->filter()->unique()->values();

        $orders = $orderKeys->isEmpty()
            ? collect()
            : DB::table('marketplace_orders')
                ->where(function ($query) use ($orderKeys) {
                    $query->whereIn('channel_order_id', $orderKeys->all())
                        ->orWhereIn('external_order_id', $orderKeys->all());
                })
                ->select(['id', 'store_id', 'channel_order_id', 'external_order_id'])
                ->get();

        $ordersByKey = [];
        foreach ($orders as $order) {
            foreach ([(string) $order->channel_order_id, (string) $order->external_order_id] as $key) {
                if ($key !== '') {
                    $ordersByKey[$order->store_id.'|'.$key] = $order;
                }
            }
        }

        $orderIds = collect($orders)->pluck('id')->values();

        $settlementStatuses = $orderIds->isEmpty()
            ? collect()
            : DB::table('marketplace_order_settlements')
                ->whereIn('order_id', $orderIds->all())
                ->pluck('data_status', 'order_id');

        $items = $orderIds->isEmpty()
            ? collect()
            : DB::table('marketplace_order_items')
                ->whereIn('marketplace_order_id', $orderIds->all())
                ->where('data_status', 'valid')
                ->where('hpp_snapshot', '>', 0)
                ->select(['marketplace_order_id', 'qty', 'hpp_snapshot', 'raw_json'])
                ->get()
                ->groupBy('marketplace_order_id');

        $decode = static function ($value): array {
            if (is_array($value)) {
                return $value;
            }

            $decoded = json_decode((string) $value, true);

            return is_array($decoded) ? $decoded : [];
        };

        $fallbackAmount = function ($returnItem) use ($masterCosts): float {
            $sku = (string) ($returnItem->variation_sku ?: $returnItem->item_sku ?: '');
            $cost = $masterCosts->get($sku);
            if (! $cost) {
                return 0.0;
            }

            $unitHpp = (float) ($cost->active_unit_cost ?: $cost->base_unit_cost ?: $cost->hpp ?: 0);
            $quantity = max(1, (int) ($returnItem->return_item_quantity ?? 1));

            return $unitHpp * $quantity;
        };

        $total = 0.0;
        $settled = 0.0;
        foreach ($returns->groupBy('return_id') as $returnItems) {
            $return = $returnItems->first();
            $order = $ordersByKey[$return->store_id.'|'.(string) $return->order_sn] ?? null;
            if (! $order) {
                foreach ($returnItems as $returnItem) {
                    $total += $fallbackAmount($returnItem);
                }

                continue;
            }

            $orderItems = $items->get($order->id, collect());
            foreach ($returnItems as $returnItem) {
                $itemSku = (string) ($returnItem->item_sku ?? '');
                $variationSku = (string) ($returnItem->variation_sku ?? '');
                $matches = $orderItems->filter(function ($item) use ($decode, $itemSku, $variationSku): bool {
                    $raw = $decode($item->raw_json);
                    $rawItemSku = (string) ($raw['item_sku'] ?? '');
                    $rawVariationSku = (string) ($raw['model_sku'] ?? '');

                    return ($variationSku !== '' && $rawVariationSku === $variationSku)
                        || ($itemSku !== '' && $rawItemSku === $itemSku);
                });

                if ($matches->isEmpty() && $orderItems->count() === 1) {
                    $matches = $orderItems;
                }

                $quantity = max(1, (int) ($returnItem->return_item_quantity ?? 1));
                $amount = 0.0;
                foreach ($matches as $item) {
                    $available = max(1, (int) ($item->qty ?? 1));
                    $amount = (float) $item->hpp_snapshot * min($quantity, $available);
                    $quantity = 0;
                    break;
                }
                if ($amount <= 0) {
                    $amount = $fallbackAmount($returnItem);
                }
                $total += $amount;
                if ($settlementStatuses->get($order->id) === MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE) {
                    $settled += $amount;
                }
            }
        }

        return [
            'total' => round($total, 2),
            'settled' => round($settled, 2),
            'unsettled' => round(max(0, $total - $settled), 2),
        ];
    }

    /**
     * Lightweight operational exceptions for the Return / refund drawer.
     * Return records are read from the stored marketplace return feed; failed
     * delivery is only inferred from explicit RTS/failed-delivery markers so
     * ordinary cancellations are not presented as delivery failures.
     */
    public function returnOrders(array $filters, int $page = 1, int $perPage = 50, string $type = 'return_refund'): array
    {
        $filters = $this->normalizeFilters($filters);
        $page = max(1, $page);
        $perPage = max(10, min(100, $perPage));
        $type = $type === 'failed_delivery' ? 'failed_delivery' : 'return_refund';
        $fromTimestamp = Carbon::parse($filters['date_from'])->startOfDay()->timestamp;
        $toTimestamp = Carbon::parse($filters['date_to'])->endOfDay()->timestamp;

        $rows = collect();

        if ($type === 'return_refund') {
            $rows = DB::table('marketplace_returns as mr')
                ->join('stores as st', 'st.id', '=', 'mr.store_id')
                ->whereBetween('mr.create_time', [$fromTimestamp, $toTimestamp])
                ->whereIn('mr.store_id', $filters['store_ids'])
                ->select([
                    'mr.id',
                    'mr.store_id',
                    'st.name as store_name',
                    'mr.return_sn',
                    'mr.order_sn',
                    'mr.status',
                    'mr.reason',
                    'mr.reason_text_code',
                    'mr.return_solution',
                    'mr.amount_before_discount',
                    'mr.tracking_number',
                    'mr.create_time',
                    'mr.update_time',
                ])
                ->orderByDesc('mr.create_time')
                ->limit(1000)
                ->get()
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'reference' => (string) ($row->return_sn ?: "RETURN-{$row->id}"),
                    'order_sn' => (string) ($row->order_sn ?: '-'),
                    'store_id' => (int) $row->store_id,
                    'store_name' => (string) ($row->store_name ?: 'Tanpa toko'),
                    'status' => (string) ($row->status ?: '—'),
                    'kind' => (int) ($row->return_solution ?? 0) === 1 ? 'refund' : 'return',
                    'reason' => (string) ($row->reason_text_code ?: $row->reason ?: 'Return / refund'),
                    'amount' => round((float) ($row->amount_before_discount ?? 0), 2),
                    'tracking_number' => (string) ($row->tracking_number ?: ''),
                    'event_time' => $row->create_time,
                    'updated_at' => $row->update_time,
                    'source' => 'marketplace_returns',
                ])->values();

            // Finance statements can contain a refund adjustment even when
            // the separate return feed has no row for the TikTok shop. Once
            // the canonical settlement column is backfilled, expose that
            // financial case in the same drawer as marketplace return rows.
            $existingOrderKeys = $rows
                ->map(fn (array $row): string => $row['store_id'].'|'.(string) ($row['order_sn'] ?? ''))
                ->filter(fn (string $key): bool => ! str_ends_with($key, '|'))
                ->flip();
            $financeRows = DB::table('marketplace_orders as mo')
                ->join('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
                ->join('stores as st', 'st.id', '=', 'mo.store_id')
                ->join('channels as ch', 'ch.id', '=', 'st.channel_id')
                ->whereIn('mo.store_id', $filters['store_ids'])
                ->whereRaw('LOWER(ch.code) = ?', ['tiktok'])
                ->where(function ($query): void {
                    $query->whereRaw('ABS(COALESCE(ms.drc_adjustable_refund, 0)) > 0')
                        ->orWhereIn('ms.return_refund_status', MarketplaceOrderSettlement::RETURN_REFUND_STATUSES);
                })
                ->whereBetween(DB::raw('COALESCE(ms.settlement_time, mo.ordered_at)'), [
                    $filters['date_from'].' 00:00:00',
                    $filters['date_to'].' 23:59:59',
                ])
                ->select([
                    'mo.id as order_id',
                    'mo.store_id',
                    'st.name as store_name',
                    'mo.channel_order_id',
                    'mo.external_order_id',
                    'mo.order_status',
                    'mo.status',
                    'mo.ordered_at',
                    'ms.id as settlement_id',
                    'ms.settlement_time',
                    'ms.drc_adjustable_refund',
                    'ms.return_refund_status',
                    'ms.reversal_amount',
                ])
                ->orderByDesc('ms.settlement_time')
                ->orderByDesc('mo.ordered_at')
                ->limit(1000)
                ->get()
                ->filter(function ($row) use ($existingOrderKeys): bool {
                    $key = $row->store_id.'|'.(string) ($row->channel_order_id ?: $row->external_order_id ?: '');

                    return $key !== $row->store_id.'|' && ! $existingOrderKeys->has($key);
                })
                ->map(fn ($row): array => [
                    'id' => -1 * (int) $row->settlement_id,
                    'reference' => 'TT-REFUND-'.($row->channel_order_id ?: $row->external_order_id ?: $row->order_id),
                    'order_sn' => (string) ($row->channel_order_id ?: $row->external_order_id ?: '-'),
                    'store_id' => (int) $row->store_id,
                    'store_name' => (string) ($row->store_name ?: 'Tanpa toko'),
                    'status' => (string) ($row->order_status ?: $row->status ?: '—'),
                    'kind' => (string) $row->return_refund_status === MarketplaceOrderSettlement::RETURN_STATUS_REVERSAL ? 'reversal' : 'refund',
                    'reason' => (string) $row->return_refund_status === MarketplaceOrderSettlement::RETURN_STATUS_REVERSAL
                        ? 'TikTok Finance settlement reversal'
                        : 'TikTok Finance refund adjustment',
                    'amount' => round(max(abs((float) $row->drc_adjustable_refund), (float) ($row->reversal_amount ?? 0)), 2),
                    'tracking_number' => '',
                    'event_time' => $row->settlement_time ?: $row->ordered_at,
                    'updated_at' => $row->settlement_time ?: $row->ordered_at,
                    'source' => 'tiktok_finance',
                ]);
            $rows = $rows->concat($financeRows)->values();
        } else {
            $returnRows = DB::table('marketplace_returns as mr')
                ->join('stores as st', 'st.id', '=', 'mr.store_id')
                ->whereBetween('mr.create_time', [$fromTimestamp, $toTimestamp])
                ->whereIn('mr.store_id', $filters['store_ids'])
                ->where(function ($query) {
                    $query->whereIn('mr.reason_text_code', ['RTS', 'FAILED_DELIVERY', 'DELIVERY_FAILED', 'RETURN_TO_SELLER'])
                        ->orWhereRaw("UPPER(COALESCE(mr.reason, '')) = 'RTS'")
                        ->orWhereRaw("UPPER(COALESCE(mr.reason, '')) LIKE 'RTS %'")
                        ->orWhereRaw("UPPER(COALESCE(mr.reason, '')) LIKE '% RTS'")
                        ->orWhereRaw("UPPER(COALESCE(mr.reason, '')) LIKE '% RTS %'")
                        ->orWhereRaw("UPPER(COALESCE(mr.reason, '')) LIKE '%(RTS)%'")
                        ->orWhereRaw("UPPER(COALESCE(mr.reason, '')) LIKE '%FAILED%DELIVERY%'")
                        ->orWhereRaw("UPPER(COALESCE(mr.reason, '')) LIKE '%DELIVERY%FAIL%'")
                        ->orWhereRaw("UPPER(COALESCE(mr.reason, '')) LIKE '%RETURN%SELLER%'");
                })
                ->select([
                    'mr.id',
                    'mr.store_id',
                    'st.name as store_name',
                    'mr.return_sn',
                    'mr.order_sn',
                    'mr.status',
                    'mr.reason',
                    'mr.reason_text_code',
                    'mr.amount_before_discount',
                    'mr.tracking_number',
                    'mr.create_time',
                    'mr.update_time',
                ])
                ->orderByDesc('mr.create_time')
                ->limit(1000)
                ->get()
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'reference' => (string) ($row->return_sn ?: "RTS-{$row->id}"),
                    'order_sn' => (string) ($row->order_sn ?: '-'),
                    'store_id' => (int) $row->store_id,
                    'store_name' => (string) ($row->store_name ?: 'Tanpa toko'),
                    'status' => (string) ($row->status ?: '—'),
                    'kind' => 'failed_delivery',
                    'reason' => (string) ($row->reason_text_code ?: $row->reason ?: 'Pengiriman gagal'),
                    'amount' => round((float) ($row->amount_before_discount ?? 0), 2),
                    'tracking_number' => (string) ($row->tracking_number ?: ''),
                    'event_time' => $row->create_time,
                    'updated_at' => $row->update_time,
                    'source' => 'marketplace_returns',
                ]);

            $status = "UPPER(COALESCE(NULLIF(mo.order_status, ''), mo.status, ''))";
            $orderRows = DB::table('marketplace_orders as mo')
                ->join('stores as st', 'st.id', '=', 'mo.store_id')
                ->whereBetween('mo.ordered_at', [$filters['date_from'].' 00:00:00', $filters['date_to'].' 23:59:59'])
                ->whereIn('mo.store_id', $filters['store_ids'])
                ->whereRaw("{$status} IN ('FAILED_DELIVERY', 'DELIVERY_FAILED', 'RETURN_TO_SELLER', 'RETURNED_TO_SELLER', 'UNDELIVERED')")
                ->select([
                    'mo.id',
                    'mo.store_id',
                    'st.name as store_name',
                    'mo.channel_order_id',
                    'mo.external_order_id',
                    'mo.order_status',
                    'mo.status',
                    'mo.total_amount',
                    'mo.total_paid_customer',
                    'mo.subtotal_items',
                    'mo.shipping_awb_no',
                    'mo.ordered_at',
                ])
                ->orderByDesc('mo.ordered_at')
                ->limit(1000)
                ->get()
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'reference' => 'RTS-'.(string) ($row->channel_order_id ?: $row->external_order_id ?: $row->id),
                    'order_sn' => (string) ($row->channel_order_id ?: $row->external_order_id ?: '-'),
                    'store_id' => (int) $row->store_id,
                    'store_name' => (string) ($row->store_name ?: 'Tanpa toko'),
                    'status' => (string) ($row->order_status ?: $row->status ?: 'FAILED_DELIVERY'),
                    'kind' => 'failed_delivery',
                    'reason' => 'Pengiriman gagal / return to seller',
                    'amount' => round((float) ($row->total_amount ?: $row->total_paid_customer ?: $row->subtotal_items ?: 0), 2),
                    'tracking_number' => (string) ($row->shipping_awb_no ?: ''),
                    'event_time' => $row->ordered_at,
                    'updated_at' => null,
                    'source' => 'marketplace_orders',
                ]);

            $feedOrders = $returnRows->filter(fn (array $row): bool => $row['order_sn'] !== '-')
                ->map(fn (array $row): string => $row['store_id'].'|'.$row['order_sn'])->flip();
            $orderRows = $orderRows->reject(fn (array $row): bool => $row['order_sn'] !== '-'
                && $feedOrders->has($row['store_id'].'|'.$row['order_sn']));
            $rows = $returnRows->concat($orderRows)->unique(fn (array $row) => $row['source'].':'.$row['reference'])->values();
        }

        $rows = $rows->sortByDesc('event_time')->values();
        $total = $rows->count();
        $pageRows = $rows->forPage($page, $perPage)->values()->all();

        return [
            'data' => $pageRows,
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
            ],
            'summary' => [
                'case_count' => $total,
                'amount' => round((float) $rows->sum('amount'), 2),
            ],
        ];
    }

    private function normalizeFilters(array $filters): array
    {
        $from = $filters['date_from'] ?? now()->startOfMonth()->toDateString();
        $to = $filters['date_to'] ?? now()->toDateString();

        try {
            $from = Carbon::parse($from)->toDateString();
            $to = Carbon::parse($to)->toDateString();
        } catch (\Throwable) {
            $from = now()->startOfMonth()->toDateString();
            $to = now()->toDateString();
        }

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $storeId = ! empty($filters['store_id']) ? (int) $filters['store_id'] : null;
        $platform = strtolower(trim((string) ($filters['platform'] ?? '')));
        $platform = in_array($platform, ['shopee', 'tiktok'], true) ? $platform : null;
        $storeScope = DB::table('stores as analytics_scope_store')
            ->when($platform, function ($query) use ($platform) {
                $query->join('channels as analytics_scope_channel', 'analytics_scope_channel.id', '=', 'analytics_scope_store.channel_id')
                    ->whereIn(
                        DB::raw('LOWER(analytics_scope_channel.code)'),
                        $platform === 'shopee' ? self::SHOPEE_CHANNEL_CODES : self::TIKTOK_CHANNEL_CODES,
                    );
            })
            ->when($storeId,
                fn ($query) => $query->where('analytics_scope_store.id', $storeId),
                fn ($query) => $query->where('analytics_scope_store.is_active', true)
            )
            ->pluck('analytics_scope_store.id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        return [
            'store_id' => $storeId,
            'platform' => $platform,
            'store_ids' => $storeScope,
            'date_from' => $from,
            'date_to' => $to,
            'compare_mode' => in_array($filters['compare_mode'] ?? 'prev_month', ['prev_period', 'prev_month', 'prev_quarter', 'prev_year'], true)
                ? ($filters['compare_mode'] ?? 'prev_month')
                : 'prev_month',
        ];
    }

    private function previousRange(array $filters): array
    {
        $from = Carbon::parse($filters['date_from']);
        $to = Carbon::parse($filters['date_to']);

        if ($filters['compare_mode'] === 'prev_month') {
            // Keep the active date numbers and shift both endpoints one month
            // back; Carbon clamps dates such as 31 to the last valid day.
            return [
                'date_from' => $from->copy()->subMonthsNoOverflow()->toDateString(),
                'date_to' => $to->copy()->subMonthsNoOverflow()->toDateString(),
            ];
        }

        if ($filters['compare_mode'] === 'prev_quarter') {
            return [
                'date_from' => $from->copy()->subMonthsNoOverflow(3)->toDateString(),
                'date_to' => $to->copy()->subMonthsNoOverflow(3)->toDateString(),
            ];
        }

        if ($filters['compare_mode'] === 'prev_year') {
            return [
                'date_from' => $from->copy()->subYear()->toDateString(),
                'date_to' => $to->copy()->subYear()->toDateString(),
            ];
        }

        $days = $from->diffInDays($to) + 1;
        $previousTo = $from->copy()->subDay();

        return [
            'date_from' => $previousTo->copy()->subDays($days - 1)->toDateString(),
            'date_to' => $previousTo->toDateString(),
        ];
    }

    private function financialBase(array $filters)
    {
        $itemCosts = DB::table('marketplace_order_items as oi')
            ->join('marketplace_orders as fmo', 'fmo.id', '=', 'oi.marketplace_order_id')
            ->select('oi.marketplace_order_id')
            ->selectRaw('SUM('.$this->itemHppExpression().') AS hpp')
            ->selectRaw('SUM(CASE WHEN oi.qty > 0 THEN oi.qty ELSE 0 END) AS qty')
            ->where('oi.data_status', 'valid')
            ->whereRaw('('.$this->itemHppExpression().') > 0')
            ->where('fmo.financial_data_status', MarketplaceFinancialDataQualityService::ORDER_READY)
            ->whereRaw('COALESCE(fmo.ordered_at, fmo.order_date) IS NOT NULL')
            ->whereBetween(DB::raw('COALESCE(fmo.ordered_at, fmo.order_date)'), [
                $filters['date_from'].' 00:00:00',
                $filters['date_to'].' 23:59:59',
            ])
            ->whereIn('fmo.store_id', $filters['store_ids'])
            ->groupBy('oi.marketplace_order_id');

        $query = DB::table('marketplace_orders as mo')
            ->join('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
            ->joinSub($itemCosts, 'ic', fn ($join) => $join->on('ic.marketplace_order_id', '=', 'mo.id'))
            ->join('stores as st', 'st.id', '=', 'mo.store_id')
            ->where('mo.financial_data_status', MarketplaceFinancialDataQualityService::ORDER_READY)
            ->where('ms.data_status', MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE)
            ->whereRaw($this->isRevenueStatus())
            ->whereRaw('COALESCE(mo.ordered_at, mo.order_date) IS NOT NULL');

        return $this->applyDateAndStoreFilters($query, $filters, 'mo');
    }

    private function financialAggregate(array $filters): array
    {
        $row = $this->financialBase($filters)
            ->selectRaw($this->aggregateSelect())
            ->first();

        return $this->normalizeAggregate($row);
    }

    private function financialDaily(array $filters): array
    {
        return $this->financialBase($filters)
            ->selectRaw('DATE(COALESCE(mo.ordered_at, mo.order_date)) AS date')
            ->selectRaw($this->aggregateSelect(false))
            ->groupByRaw('DATE(COALESCE(mo.ordered_at, mo.order_date))')
            ->orderByRaw('DATE(COALESCE(mo.ordered_at, mo.order_date))')
            ->get()
            ->map(fn ($row) => array_merge(['date' => $row->date], $this->normalizeAggregate($row)))
            ->values()
            ->all();
    }

    private function cashAggregate(array $filters, string $settlement = 'settled', bool $includePreShipment = false): array
    {
        $key = $this->aggregateScopeKey($filters).'|'.$settlement.'|'.(int) $includePreShipment;

        return $this->cashMemo[$key] ??= $this->computeCashAggregate($filters, $settlement, $includePreShipment);
    }

    private function computeCashAggregate(array $filters, string $settlement, bool $includePreShipment): array
    {
        $fees = collect(self::MARKETPLACE_FEE_FIELDS)
            ->map(fn (string $field) => "COALESCE(ms.{$field}, 0)")
            ->implode(' + ');
        $affiliateFees = collect(self::AFFILIATE_FEE_FIELDS)
            ->map(fn (string $field) => "COALESCE(ms.{$field}, 0)")
            ->implode(' + ');

        $base = match ($settlement) {
            'all' => $this->allCashBase($filters),
            'unsettled' => $includePreShipment ? $this->unsettledOrdersBase($filters) : $this->unsettledBase($filters),
            'shipped' => $this->cashStatusBase($filters, 'shipped'),
            'warehouse' => $this->cashStatusBase($filters, 'warehouse'),
            'confirm' => $this->cashStatusBase($filters, 'confirm'),
            'cancelled' => $this->cashStatusBase($filters, 'cancelled'),
            'return_refund' => $this->returnRefundBase($filters),
            default => $this->cashBase($filters),
        };
        if ($settlement === 'all') {
            $base->whereRaw($this->isRevenueStatus());
        }

        $row = $base
            ->selectRaw('COUNT(DISTINCT mo.id) AS cash_order_count')
            ->selectRaw('SUM(COALESCE(ms.final_income, 0)) AS cash_payout')
            ->selectRaw("SUM({$fees}) AS cash_marketplace_fees")
            ->selectRaw("SUM({$affiliateFees}) AS cash_affiliate_fees")
            ->selectRaw('SUM(COALESCE(ms.commission_fee, 0)) AS cash_commission_fee')
            ->selectRaw('SUM(COALESCE(ms.service_fee, 0)) AS cash_service_fee')
            ->selectRaw('SUM(COALESCE(ms.transaction_fee, 0)) AS cash_transaction_fee')
            ->selectRaw('SUM(COALESCE(ms.shipping_insurance_fee, 0)) AS cash_shipping_insurance_fee')
            ->selectRaw('SUM(COALESCE(ms.escrow_tax, 0)) AS cash_escrow_tax')
            ->selectRaw('SUM(COALESCE(ms.drc_adjustable_refund, 0)) AS cash_refund')
            ->first();
        $revenueTotals = $this->cashOrderRevenueAggregates($filters, $settlement, $includePreShipment);

        return [
            'cash_order_count' => (int) ($row->cash_order_count ?? 0),
            'cash_gross_sales' => $revenueTotals['gross_sales'],
            'cash_order_revenue' => $revenueTotals['net_sales'],
            'cash_payout' => round((float) ($row->cash_payout ?? 0), 2),
            'cash_marketplace_fees' => round((float) ($row->cash_marketplace_fees ?? 0), 2),
            'cash_affiliate_fees' => round((float) ($row->cash_affiliate_fees ?? 0), 2),
            'cash_commission_fee' => round((float) ($row->cash_commission_fee ?? 0), 2),
            'cash_service_fee' => round((float) ($row->cash_service_fee ?? 0), 2),
            'cash_transaction_fee' => round((float) ($row->cash_transaction_fee ?? 0), 2),
            'cash_shipping_insurance_fee' => round((float) ($row->cash_shipping_insurance_fee ?? 0), 2),
            'cash_escrow_tax' => round((float) ($row->cash_escrow_tax ?? 0), 2),
            'cash_refund' => round((float) ($row->cash_refund ?? 0), 2),
        ];
    }

    private function returnRefundAggregate(array $filters): array
    {
        $fromTimestamp = Carbon::parse($filters['date_from'])->startOfDay()->timestamp;
        $toTimestamp = Carbon::parse($filters['date_to'])->endOfDay()->timestamp;
        $returns = DB::table('marketplace_returns')
            ->whereBetween('create_time', [$fromTimestamp, $toTimestamp])
            ->whereIn('store_id', $filters['store_ids'])
            ->select(['id', 'store_id', 'order_sn', 'amount_before_discount'])
            ->get();

        $orderKeys = $returns->pluck('order_sn')->filter()->unique()->values();
        $orders = $orderKeys->isEmpty()
            ? collect()
            : DB::table('marketplace_orders as mo')
                ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
                ->where(function ($query) use ($orderKeys) {
                    $query->whereIn('mo.channel_order_id', $orderKeys->all())
                        ->orWhereIn('mo.external_order_id', $orderKeys->all());
                })
                ->whereIn('mo.store_id', $filters['store_ids'])
                ->select([
                    'mo.id',
                    'mo.store_id',
                    'mo.channel_order_id',
                    'mo.external_order_id',
                    'ms.data_status as settlement_status',
                    'ms.drc_adjustable_refund as settlement_refund_amount',
                ])
                ->get();

        $settlementByKey = [];
        foreach ($orders as $order) {
            foreach ([(string) $order->channel_order_id, (string) $order->external_order_id] as $key) {
                if ($key !== '') {
                    $settlementByKey[$order->store_id.'|'.$key] = [
                        'status' => $order->settlement_status,
                        'refund_amount' => max(0, (float) ($order->settlement_refund_amount ?? 0)),
                    ];
                }
            }
        }

        $seenReturnOrders = [];
        $settledReturnOrders = 0;
        $unsettledReturnOrders = 0;
        $returnRefundAmount = 0.0;
        $returnRefundCount = $returns->count();
        foreach ($returns->groupBy(function ($return): string {
            $orderKey = (string) ($return->order_sn ?? '');

            return $return->store_id.'|'.($orderKey !== '' ? $orderKey : 'return:'.$return->id);
        }) as $key => $returnRows) {
            $seenReturnOrders[$key] = true;
            $settlement = $settlementByKey[$key] ?? null;
            if (($settlement['status'] ?? null) === MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE) {
                $settledReturnOrders++;
            } else {
                $unsettledReturnOrders++;
            }

            // Prefer the actual settlement refund. amount_before_discount is
            // only a fallback because it is the pre-discount item value.
            $returnRefundAmount += ($settlement['refund_amount'] ?? 0) > 0
                ? (float) $settlement['refund_amount']
                : (float) $returnRows->sum(fn ($row) => (float) ($row->amount_before_discount ?? 0));
        }

        // TikTok Finance carries refund adjustments in the order statement,
        // while the marketplace_returns feed may be unavailable or empty for
        // a shop. Use the canonical settlement amount as a fallback so the
        // analytics period still reports the financial refund.
        $financeReturns = DB::table('marketplace_orders as mo')
            ->join('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
            ->join('stores as st', 'st.id', '=', 'mo.store_id')
            ->join('channels as ch', 'ch.id', '=', 'st.channel_id')
            ->whereIn('mo.store_id', $filters['store_ids'])
            ->whereRaw('LOWER(ch.code) = ?', ['tiktok'])
            ->where(function ($query): void {
                $query->whereRaw('ABS(COALESCE(ms.drc_adjustable_refund, 0)) > 0')
                    ->orWhereIn('ms.return_refund_status', MarketplaceOrderSettlement::RETURN_REFUND_STATUSES);
            })
            ->whereBetween(DB::raw('COALESCE(ms.settlement_time, mo.ordered_at)'), [
                $filters['date_from'].' 00:00:00',
                $filters['date_to'].' 23:59:59',
            ])
            ->select([
                'mo.store_id',
                'mo.channel_order_id',
                'mo.external_order_id',
                'ms.data_status as settlement_status',
                'ms.drc_adjustable_refund as settlement_refund_amount',
            ])
            ->get();

        foreach ($financeReturns as $financeReturn) {
            $orderKey = trim((string) ($financeReturn->channel_order_id ?: $financeReturn->external_order_id ?: ''));
            if ($orderKey === '') {
                continue;
            }

            $key = $financeReturn->store_id.'|'.$orderKey;
            if (isset($seenReturnOrders[$key])) {
                continue;
            }

            $seenReturnOrders[$key] = true;
            if ($financeReturn->settlement_status === MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE) {
                $settledReturnOrders++;
            } else {
                $unsettledReturnOrders++;
            }
            $returnRefundCount++;
            $returnRefundAmount += abs((float) $financeReturn->settlement_refund_amount);
        }

        return [
            'return_refund_count' => $returnRefundCount,
            'return_refund_order_count' => count($seenReturnOrders),
            'return_refund_settled_order_count' => $settledReturnOrders,
            'return_refund_unsettled_order_count' => $unsettledReturnOrders,
            'return_refund_amount' => round($returnRefundAmount, 2),
        ];
    }

    private function cashBase(array $filters)
    {
        return $this->applyDateAndStoreFilters(
            DB::table('marketplace_orders as mo')
                ->join('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
                ->whereRaw($this->cashSettledSql())
                ->whereRaw($this->isRevenueStatus()),
            $filters,
            'mo'
        );
    }

    private function allCashBase(array $filters)
    {
        return $this->applyDateAndStoreFilters(
            DB::table('marketplace_orders as mo')
                ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
                ->whereRaw('COALESCE(mo.ordered_at, mo.order_date) IS NOT NULL'),
            $filters,
            'mo'
        );
    }

    private function unsettledBase(array $filters)
    {
        return $this->unsettledOrdersBase($filters);
    }

    private function unsettledOrdersBase(array $filters)
    {
        $status = "UPPER(COALESCE(NULLIF(mo.order_status, ''), mo.status, ''))";

        return $this->applyDateAndStoreFilters(
            DB::table('marketplace_orders as mo')
                ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
                ->whereRaw($this->isRevenueStatus())
                ->where(function ($query) use ($status) {
                    $query->whereNull('ms.settlement_time')
                        ->orWhereRaw("{$status} = 'TO_CONFIRM_RECEIVE'");
                }),
            $filters,
            'mo'
        );
    }

    private function storeSummary(array $filters): array
    {
        $financial = $this->financialBase($filters)
            ->selectRaw('mo.store_id, st.name as store_name')
            ->selectRaw($this->aggregateSelect(false))
            ->groupBy('mo.store_id', 'st.name')
            ->get()
            ->keyBy(fn ($row) => (string) $row->store_id);

        $cogs = $this->storeCogsSummary($filters)->keyBy(fn ($row) => (string) $row->store_id);
        $operational = $this->operationalStoreSummary($filters)->keyBy(fn ($row) => (string) $row->store_id);
        $ads = $this->adsStoreSummary($filters)->keyBy(fn ($row) => (string) $row->store_id);
        $adsQualityByStore = $this->adsQuality($filters)['stores'];
        $returnRefunds = $this->returnRefundStoreSummary($filters);
        $unsettled = $this->unsettledStoreSummary($filters);
        $ids = $financial->keys()
            ->merge($operational->keys())
            ->merge($cogs->keys())
            ->merge($ads->keys())
            ->merge($returnRefunds->keys())
            ->merge($unsettled->keys())
            ->unique();

        return $ids->map(function (string $id) use ($financial, $cogs, $operational, $ads, $adsQualityByStore, $returnRefunds, $unsettled, $filters) {
            $finance = $financial->get($id);
            $cogsRow = $cogs->get($id);
            $ops = $operational->get($id);
            $ad = $ads->get($id);
            $pending = $unsettled->get($id, ['order_count' => 0, 'gmv' => 0.0]);
            $returnRefund = $returnRefunds->get($id, ['count' => 0, 'amount' => 0.0]);
            $storeFilters = array_merge($filters, ['store_ids' => [(int) $id]]);
            $cash = $this->cashAggregate($storeFilters);
            $pendingCash = $this->cashAggregate($storeFilters, 'unsettled');
            $hpp = $this->hppAggregate($storeFilters);
            $estimate = $this->estimatedUnsettledPayout($storeFilters, $cash);
            $aggregate = array_merge($this->normalizeAggregate($finance), $cash, $hpp, [
                'payout' => $cash['cash_payout'],
                'admin_fee_actual' => $cash['cash_commission_fee'],
                'marketplace_fees' => $cash['cash_marketplace_fees'],
                'affiliate_fees' => $cash['cash_affiliate_fees'],
                'cash_unsettled_order_revenue' => $pendingCash['cash_order_revenue'],
                'estimated_unsettled_payout' => $estimate['payout'],
            ]);

            return $this->withRates($this->applyAdCost(array_merge([
                'store_id' => (int) $id,
                'ads_data_quality' => $adsQualityByStore[(int) $id] ?? null,
                'store_name' => $finance?->store_name ?? $ops?->store_name ?? $ad?->store_name ?? 'Tanpa toko',
                'placed_order_count' => (int) ($ops->placed_order_count ?? 0),
                'order_total' => (int) ($ops->order_total ?? 0),
                'ready_to_ship_count' => (int) ($ops->ready_to_ship_count ?? 0),
                'in_transit_count' => (int) ($ops->in_transit_count ?? 0),
                'shipping_count' => (int) ($ops->shipping_count ?? 0),
                'confirmation_count' => (int) ($ops->confirmation_count ?? 0),
                'shipped_count' => (int) ($ops->shipped_count ?? 0),
                'completed_count' => (int) ($ops->completed_count ?? 0),
                'cancelled_count' => (int) ($ops->cancelled_count ?? 0),
                'cancelled_amount' => round((float) ($ops->cancelled_amount ?? 0), 2),
                'return_refund_count' => (int) ($returnRefund['count'] ?? 0),
                'return_refund_amount' => round((float) ($returnRefund['amount'] ?? 0), 2),
                'gmv' => round((float) ($ops->gmv ?? 0), 2),
                'unsettled_order_count' => (int) ($pending['order_count'] ?? 0),
                'unsettled_gmv' => round((float) ($pending['gmv'] ?? 0), 2),
                'cogs' => round((float) ($cogsRow->cogs ?? 0), 2),
            ], $aggregate), [
                'ad_cost_before_tax' => (float) ($ad->ad_cost_before_tax ?? 0),
                'ad_cost_vat' => (float) ($ad->ad_cost_vat ?? 0),
                'ad_cost' => (float) ($ad->ad_cost ?? 0),
                'ad_cost_source' => (string) ($ad->ad_cost_source ?? 'none'),
                'ad_cost_is_estimate' => (bool) ($ad->ad_cost_is_estimate ?? false),
            ]));
        })->sortByDesc('gross_sales')->values()->all();
    }

    /**
     * Store-level COGS follows revenue-eligible orders, regardless of
     * whether their marketplace settlement has already completed.
     */
    private function storeCogsSummary(array $filters): Collection
    {
        $cogsExpression = 'CASE'
            .' WHEN COALESCE(oi.hpp_total_snapshot, 0) > 0 THEN oi.hpp_total_snapshot'
            .' WHEN COALESCE(oi.hpp_snapshot, 0) > 0 THEN oi.hpp_snapshot * CASE WHEN oi.qty > 0 THEN oi.qty ELSE 0 END'
            .' ELSE 0 END';

        return DB::table('marketplace_order_items as oi')
            ->join('marketplace_orders as mo', 'mo.id', '=', 'oi.marketplace_order_id')
            ->where('oi.data_status', 'valid')
            ->whereRaw('COALESCE(mo.ordered_at, mo.order_date) IS NOT NULL')
            ->whereRaw($this->isRevenueStatus())
            ->whereBetween(DB::raw('COALESCE(mo.ordered_at, mo.order_date)'), [
                $filters['date_from'].' 00:00:00',
                $filters['date_to'].' 23:59:59',
            ])
            ->whereIn('mo.store_id', $filters['store_ids'])
            ->select('mo.store_id')
            ->selectRaw("SUM({$cogsExpression}) AS cogs")
            ->groupBy('mo.store_id')
            ->get();
    }

    private function operationalAggregate(array $filters): array
    {
        $row = $this->operationalBase($filters)
            ->selectRaw($this->operationalSelect())
            ->first();

        return [
            'placed_order_count' => (int) ($row->placed_order_count ?? 0),
            'order_total' => (int) ($row->order_total ?? 0),
            'ready_to_ship_count' => (int) ($row->ready_to_ship_count ?? 0),
            'in_transit_count' => (int) ($row->in_transit_count ?? 0),
            'shipping_count' => (int) ($row->shipping_count ?? 0),
            'confirmation_count' => (int) ($row->confirmation_count ?? 0),
            'shipped_count' => (int) ($row->shipped_count ?? 0),
            'completed_count' => (int) ($row->completed_count ?? 0),
            'cancelled_count' => (int) ($row->cancelled_count ?? 0),
            'cancelled_amount' => round((float) ($row->cancelled_amount ?? 0), 2),
            'gmv' => round((float) ($row->gmv ?? 0), 2),
        ];
    }

    private function productQuantityAggregate(array $filters): array
    {
        $base = DB::table('marketplace_orders as mo')
            ->whereRaw('COALESCE(mo.ordered_at, mo.order_date) IS NOT NULL')
            ->whereRaw($this->isRevenueStatus())
            ->whereBetween(DB::raw('COALESCE(mo.ordered_at, mo.order_date)'), [
                $filters['date_from'].' 00:00:00',
                $filters['date_to'].' 23:59:59',
            ])
            ->whereIn('mo.store_id', $filters['store_ids']);

        $local = (clone $base)
            ->join('marketplace_order_items as oi', 'oi.marketplace_order_id', '=', 'mo.id')
            ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
            ->where('oi.data_status', 'valid')
            ->selectRaw('COALESCE(SUM(CASE WHEN oi.qty > 0 THEN oi.qty ELSE 0 END), 0) AS total')
            ->selectRaw('COALESCE(SUM(CASE WHEN '.$this->cashSettledSql().' THEN CASE WHEN oi.qty > 0 THEN oi.qty ELSE 0 END ELSE 0 END), 0) AS settled')
            ->first();

        $rawOrders = (clone $base)
            ->whereNotNull('mo.raw_json')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('marketplace_order_items as oi')
                    ->whereColumn('oi.marketplace_order_id', 'mo.id')
                    ->where('oi.data_status', 'valid');
            })
            ->select(['mo.raw_json as order_raw_json', 'ms.settlement_time', 'mo.order_status', 'mo.status'])
            ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
            ->get();

        $decode = static function ($value): array {
            if (is_array($value)) {
                return $value;
            }

            $decoded = json_decode((string) $value, true);

            return is_array($decoded) ? $decoded : [];
        };

        $rawTotal = 0;
        $rawSettled = 0;
        foreach ($rawOrders as $rawOrder) {
            $quantity = collect($decode($rawOrder->order_raw_json)['item_list'] ?? [])->sum(function ($item): int {
                if (! is_array($item)) {
                    return 0;
                }

                return max(0, (int) ($item['model_quantity_purchased'] ?? $item['quantity_purchased'] ?? $item['active_qty'] ?? 0));
            });
            $rawTotal += $quantity;
            if ($rawOrder->settlement_time !== null && strtoupper((string) ($rawOrder->order_status ?: $rawOrder->status ?: '')) !== 'TO_CONFIRM_RECEIVE') {
                $rawSettled += $quantity;
            }
        }

        $total = (int) ($local->total ?? 0) + $rawTotal;
        $settled = (int) ($local->settled ?? 0) + $rawSettled;
        $unsettled = max(0, $total - $settled);
        $returnQty = (int) DB::table('marketplace_returns as mr')
            ->leftJoin('marketplace_return_items as ri', 'ri.marketplace_return_id', '=', 'mr.id')
            ->whereBetween('mr.create_time', [
                Carbon::parse($filters['date_from'])->startOfDay()->timestamp,
                Carbon::parse($filters['date_to'])->endOfDay()->timestamp,
            ])
            ->whereIn('mr.store_id', $filters['store_ids'])
            ->sum(DB::raw('CASE WHEN ri.return_item_quantity > 0 THEN ri.return_item_quantity ELSE 0 END'));

        return [
            // The base query already excludes return/refund orders. Keep
            // returned units as a separate audit metric instead of adding
            // them back into "Produk Terjual".
            'total' => $total,
            'settled' => $settled,
            'unsettled' => $unsettled,
            'return_refund' => $returnQty,
        ];
    }

    private function operationalDaily(array $filters): array
    {
        $itemGross = 'CASE'
            .' WHEN COALESCE(oi.line_net_amount, 0) > 0 THEN oi.line_net_amount'
            .' WHEN COALESCE(oi.price_after_discount, 0) > 0 THEN oi.price_after_discount * COALESCE(oi.qty, 0)'
            .' WHEN COALESCE(oi.line_gross_amount, 0) > 0 THEN oi.line_gross_amount'
            .' WHEN COALESCE(oi.price, 0) > 0 THEN oi.price * COALESCE(oi.qty, 0)'
            .' ELSE 0 END';
        $itemTotals = DB::table('marketplace_order_items as oi')
            ->selectRaw('COALESCE(oi.marketplace_order_id, oi.order_id) AS order_key')
            ->selectRaw('SUM(CASE WHEN oi.qty > 0 THEN oi.qty ELSE 0 END) AS qty')
            ->selectRaw("SUM({$itemGross}) AS gross_sales")
            ->selectRaw('SUM(CASE WHEN oi.hpp_total_snapshot > 0 THEN oi.hpp_total_snapshot WHEN oi.hpp_snapshot > 0 THEN oi.hpp_snapshot * CASE WHEN oi.qty > 0 THEN oi.qty ELSE 0 END ELSE 0 END) AS hpp')
            ->groupByRaw('COALESCE(oi.marketplace_order_id, oi.order_id)');
        $gross = $this->orderValueExpression();
        $salesGross = 'CASE WHEN COALESCE(od_items.gross_sales, 0) > 0 THEN od_items.gross_sales ELSE CASE WHEN COALESCE(mo.subtotal_items, 0) > 0 THEN mo.subtotal_items ELSE COALESCE(mo.total_amount, 0) END END';
        $buyerPaid = 'COALESCE(NULLIF(od_ms.buyer_payment_amount, 0), NULLIF(mo.total_paid_customer, 0), NULLIF(mo.total_amount, 0), NULLIF(mo.subtotal_items, 0), 0)';
        $marketplaceFee = implode(' + ', array_map(fn ($field) => "COALESCE(od_ms.{$field}, 0)", self::MARKETPLACE_FEE_FIELDS));
        $affiliateFee = implode(' + ', array_map(fn ($field) => "COALESCE(od_ms.{$field}, 0)", self::AFFILIATE_FEE_FIELDS));
        $status = "UPPER(COALESCE(NULLIF(mo.order_status, ''), mo.status, ''))";
        // A settled payout already includes marketplace and affiliate fees.
        // For pending orders with fee details, deduct those fees once.
        $estimatedPayout = "COALESCE("
            ."CASE WHEN od_ms.settlement_time IS NOT NULL AND {$status} <> 'TO_CONFIRM_RECEIVE' THEN NULLIF(od_ms.final_income, 0) END, "
            ."CASE WHEN ({$marketplaceFee}) <> 0 OR ({$affiliateFee}) <> 0 THEN ({$gross}) - ({$marketplaceFee}) - ({$affiliateFee}) END, "
            ."NULLIF(mo.net_payout_estimated, 0), NULLIF(od_ie.estimated_escrow_amount, 0), "
            ."({$gross} * ".(1 - self::ESTIMATED_MARKETPLACE_FEE_RATE).'))';

        $rows = $this->operationalBase($filters)
            ->leftJoinSub($itemTotals, 'od_items', fn ($join) => $join->on('od_items.order_key', '=', 'mo.id'))
            ->leftJoin('marketplace_order_settlements as od_ms', 'od_ms.order_id', '=', 'mo.id')
            ->leftJoin('marketplace_order_income_estimates as od_ie', 'od_ie.marketplace_order_id', '=', 'mo.id')
            ->selectRaw('DATE(COALESCE(mo.ordered_at, mo.order_date)) AS date')
            ->selectRaw('SUM(CASE WHEN '.$this->isRevenueStatus().' THEN 1 ELSE 0 END) AS orders')
            ->selectRaw('SUM(CASE WHEN '.$this->isRevenueStatus().' THEN '.$this->orderValueExpression().' ELSE 0 END) AS gmv')
            ->selectRaw("SUM(CASE WHEN {$this->isRevenueStatus()} THEN {$salesGross} ELSE 0 END) AS gross_sales")
            ->selectRaw("SUM(CASE WHEN {$this->isRevenueStatus()} THEN {$buyerPaid} ELSE 0 END) AS paid")
            ->selectRaw('SUM(CASE WHEN '.$this->isRevenueStatus().' THEN COALESCE(od_items.qty, 0) ELSE 0 END) AS qty')
            ->selectRaw('SUM(CASE WHEN '.$this->isRevenueStatus().' THEN '.$estimatedPayout.' ELSE 0 END) AS payout')
            ->selectRaw("SUM(CASE WHEN {$this->isRevenueStatus()} THEN ({$marketplaceFee}) ELSE 0 END) AS marketplace_fees")
            ->selectRaw("SUM(CASE WHEN {$this->isRevenueStatus()} AND (od_ms.settlement_time IS NOT NULL OR ({$marketplaceFee}) <> 0) THEN 1 ELSE 0 END) AS marketplace_fee_orders")
            ->selectRaw("SUM(CASE WHEN {$this->isRevenueStatus()} THEN ({$affiliateFee}) ELSE 0 END) AS affiliate_fees")
            ->selectRaw("SUM(CASE WHEN {$this->isRevenueStatus()} AND (od_ms.settlement_time IS NOT NULL OR ({$affiliateFee}) <> 0) THEN 1 ELSE 0 END) AS affiliate_fee_orders")
            ->selectRaw('SUM(CASE WHEN '.$this->isRevenueStatus().' THEN COALESCE(od_items.hpp, 0) ELSE 0 END) AS hpp')
            ->groupByRaw('DATE(COALESCE(mo.ordered_at, mo.order_date))')
            ->orderByRaw('DATE(COALESCE(mo.ordered_at, mo.order_date))')
            ->get();
        $sellerDiscounts = $this->dailySellerDiscounts($filters);

        return $rows
            ->map(fn ($row) => [
                'date' => $row->date,
                'orders' => (int) ($row->orders ?? 0),
                'gmv' => round((float) ($row->gmv ?? 0), 2),
                'gross_sales' => round((float) ($row->gross_sales ?? 0), 2),
                'net_sales' => round(max(
                    (float) ($row->gross_sales ?? 0) - (float) ($sellerDiscounts[(string) $row->date] ?? 0),
                    0,
                ), 2),
                'paid' => round((float) ($row->paid ?? 0), 2),
                'marketplace_fees' => round((float) ($row->marketplace_fees ?? 0), 2),
                'marketplace_fee_orders' => (int) ($row->marketplace_fee_orders ?? 0),
                'affiliate_fees' => round((float) ($row->affiliate_fees ?? 0), 2),
                'affiliate_fee_orders' => (int) ($row->affiliate_fee_orders ?? 0),
                'qty' => (int) ($row->qty ?? 0),
                'payout' => round((float) ($row->payout ?? 0), 2),
                'hpp' => round((float) ($row->hpp ?? 0), 2),
            ])
            ->values()
            ->all();
    }

    /**
     * Keep daily Net Sales aligned with the sales dashboard. Seller-funded
     * vouchers, bundle deals, and combo hemat discounts are the only
     * promotion amounts that reduce seller revenue; platform vouchers do not.
     */
    private function dailySellerDiscounts(array $filters): array
    {
        $rows = $this->applyDateAndStoreFilters(
            DB::table('marketplace_orders as mo')
                ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
                ->whereRaw($this->isRevenueStatus())
                ->select([
                    'mo.voucher_discount',
                    'mo.raw_json as order_raw_json',
                    'mo.raw_payload_json',
                    'ms.id as settlement_id',
                    'ms.seller_voucher',
                    'ms.raw_json as settlement_raw_json',
                ])
                ->selectRaw('DATE(COALESCE(mo.ordered_at, mo.order_date)) AS date'),
            $filters,
            'mo',
        )->get();

        $totals = [];
        foreach ($rows as $row) {
            $settlement = $this->decodeAnalyticsPayload($row->settlement_raw_json ?? null);
            $order = $this->decodeAnalyticsPayload($row->order_raw_json ?? $row->raw_payload_json ?? null);
            $sellerVoucher = 0.0;
            $bundleDiscount = 0.0;
            $comboHemat = 0.0;

            if ($row->settlement_id !== null) {
                $sellerVoucher = array_key_exists('voucher_from_seller', $settlement)
                    ? max((float) $settlement['voucher_from_seller'], 0)
                    : max((float) ($row->seller_voucher ?? 0), 0);
                $items = (array) ($settlement['items'] ?? ($order['item_list'] ?? []));
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $split = $this->analyticsPromotionDiscountSplit($item);
                    $bundleDiscount += $split['bundle_discount'];
                    $comboHemat += $split['combo_hemat'];
                }
            } else {
                $sellerVoucher = max((float) ($row->voucher_discount ?? 0), 0);
            }

            $date = (string) $row->date;
            $totals[$date] = ($totals[$date] ?? 0) + $sellerVoucher + $bundleDiscount + $comboHemat;
        }

        return collect($totals)->map(fn ($value) => round((float) $value, 2))->all();
    }

    private function analyticsPromotionDiscountSplit(array $item): array
    {
        $reportedDiscount = max((float) ($item['seller_discount'] ?? 0), 0);
        $originalPrice = max((float) ($item['original_price'] ?? $item['model_original_price'] ?? 0), 0);
        $discountedPrice = max((float) ($item['discounted_price'] ?? $item['model_discounted_price'] ?? 0), 0);
        $quantity = max((int) ($item['quantity_purchased'] ?? $item['model_quantity_purchased'] ?? $item['quantity'] ?? 1), 1);
        $priceDifference = max($originalPrice - $discountedPrice, 0);

        if ($reportedDiscount <= 0 && $priceDifference > 0) {
            $reportedDiscount = $priceDifference * $quantity;
        }
        if ($reportedDiscount > 0 && $priceDifference > 0) {
            $reportedDiscount = min($reportedDiscount, $priceDifference * $quantity);
        }
        if ($reportedDiscount <= 0) {
            return ['bundle_discount' => 0.0, 'combo_hemat' => 0.0];
        }

        $promotionTypes = collect((array) ($item['promotion_list'] ?? []))
            ->map(fn ($promotion) => strtolower((string) ($promotion['promotion_type'] ?? '')));
        $activityType = strtolower((string) ($item['activity_type'] ?? ''));
        $promotionType = strtolower((string) ($item['promotion_type'] ?? ''));
        $isBundle = in_array($activityType, ['bundle_deal', 'bundle_deal_discount'], true)
            || $promotionType === 'bundle_deal'
            || (collect([$item['bundle_discount'] ?? null, $item['bundle_deal_discount'] ?? null, $item['bundle_discount_amount'] ?? null])
                ->contains(fn ($amount) => is_numeric($amount) && (float) $amount > 0)
                && $promotionTypes->contains('bundle_deal'));
        $comboTypes = ['add_on_deal', 'add_on_deal_main', 'add_on_deal_sub'];
        $isCombo = ! $isBundle && (in_array($activityType, $comboTypes, true)
            || in_array($promotionType, $comboTypes, true)
            || $promotionTypes->intersect($comboTypes)->isNotEmpty());

        if (! $isBundle && ! $isCombo) {
            return ['bundle_discount' => 0.0, 'combo_hemat' => 0.0];
        }

        $sellingPrice = max((float) ($item['selling_price'] ?? 0), 0);
        $productGap = max($originalPrice - $sellingPrice, 0);
        $promotionGap = max($sellingPrice - $discountedPrice, 0);
        $promotionDiscount = $reportedDiscount;
        if ($productGap > 0 && $promotionGap > 0) {
            $promotionDiscount = min(max($reportedDiscount - min($reportedDiscount, $productGap), 0), $promotionGap);
        }

        return [
            'bundle_discount' => $isBundle ? $promotionDiscount : 0.0,
            'combo_hemat' => $isCombo ? $promotionDiscount : 0.0,
        ];
    }

    private function decodeAnalyticsPayload(mixed $payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }

        $decoded = json_decode((string) $payload, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function mergeDaily(array $financial, array $operational, array $ads = []): array
    {
        $rows = collect($financial)->keyBy('date');
        foreach ($operational as $row) {
            $date = (string) $row['date'];
            $rows[$date] = array_merge($rows[$date] ?? [
                'date' => $date,
                'orders' => 0,
                'order_count' => 0,
                'qty' => 0,
                'gross_sales' => 0,
                'net_sales' => 0,
                'paid' => 0,
                'marketplace_fees' => 0,
                'refund' => 0,
                'payout' => 0,
                'hpp' => 0,
                'ad_cost_before_tax' => 0,
                'ad_cost_vat' => 0,
                'ad_cost' => 0,
                'ad_cost_settlement' => 0,
                'gross_profit' => 0,
                'operating_profit' => 0,
                'margin_pct' => 0,
                'aov' => 0,
            ], [
                'orders' => (int) ($row['orders'] ?? 0),
                'gmv' => (float) ($row['gmv'] ?? 0),
                'gross_sales' => (float) ($row['gross_sales'] ?? 0),
                'net_sales' => (float) ($row['net_sales'] ?? 0),
                'paid' => (float) ($row['paid'] ?? 0),
                'marketplace_fees' => (float) ($row['marketplace_fees'] ?? 0),
                'marketplace_fee_orders' => (int) ($row['marketplace_fee_orders'] ?? 0),
                'affiliate_fees' => (float) ($row['affiliate_fees'] ?? 0),
                'affiliate_fee_orders' => (int) ($row['affiliate_fee_orders'] ?? 0),
                'qty' => (int) ($row['qty'] ?? 0),
                'payout' => (float) ($row['payout'] ?? 0),
                'hpp' => (float) ($row['hpp'] ?? 0),
            ]);
        }

        if ($ads !== []) {
            foreach ($ads as $row) {
                $date = (string) $row['date'];
                $rows[$date] = array_merge($rows[$date] ?? [
                    'date' => $date,
                    'orders' => 0,
                    'order_count' => 0,
                    'qty' => 0,
                    'gross_sales' => 0,
                    'marketplace_fees' => 0,
                    'refund' => 0,
                    'payout' => 0,
                    'hpp' => 0,
                    'ad_cost_before_tax' => 0,
                    'ad_cost_vat' => 0,
                    'ad_cost' => 0,
                    'ad_cost_settlement' => 0,
                    'gross_profit' => 0,
                    'operating_profit' => 0,
                    'margin_pct' => 0,
                    'aov' => 0,
                ], [
                    'ad_cost_before_tax' => (float) ($row['ad_cost_before_tax'] ?? 0),
                    'ad_cost_vat' => (float) ($row['ad_cost_vat'] ?? 0),
                    'ad_cost' => (float) ($row['ad_cost'] ?? 0),
                    'ad_cost_is_estimate' => (bool) ($row['ad_cost_is_estimate'] ?? false),
                ]);
            }

        }

        $rows = $rows->map(function (array $row) use ($ads) {
            $adCostByDate = collect($ads)->firstWhere('date', $row['date']);
            if ($ads !== []) {
                $row['ad_cost_settlement'] = round((float) ($row['ad_cost_settlement'] ?? $row['ad_cost'] ?? 0), 2);
                $row['ad_cost_before_tax'] = round((float) ($adCostByDate['ad_cost_before_tax'] ?? 0), 2);
                $row['ad_cost_vat'] = round((float) ($adCostByDate['ad_cost_vat'] ?? 0), 2);
                $row['ad_cost'] = round((float) ($adCostByDate['ad_cost'] ?? 0), 2);
                $row['ad_cost_is_estimate'] = (bool) ($adCostByDate['ad_cost_is_estimate'] ?? false);
            }
            $row['gross_profit'] = round((float) ($row['payout'] ?? 0) - (float) ($row['hpp'] ?? 0), 2);
            $row['operating_profit'] = round($row['gross_profit'] - (float) ($row['ad_cost'] ?? 0), 2);
            $row['margin_pct'] = (float) ($row['gross_sales'] ?? 0) > 0
                ? round(($row['operating_profit'] / $row['gross_sales']) * 100, 2)
                : 0.0;

            return $row;
        });

        return $rows->sortKeys()->values()->all();
    }

    private function operationalStoreSummary(array $filters)
    {
        return $this->operationalBase($filters)
            ->join('stores as st', 'st.id', '=', 'mo.store_id')
            ->selectRaw('mo.store_id, st.name as store_name')
            ->selectRaw($this->operationalSelect(false))
            ->groupBy('mo.store_id', 'st.name')
            ->get();
    }

    private function unsettledStoreSummary(array $filters)
    {
        $rows = $this->unsettledOrdersBase($filters)
            ->join('stores as st', 'st.id', '=', 'mo.store_id')
            ->select([
                'mo.store_id',
                'mo.total_amount',
                'mo.total_paid_customer',
                'mo.subtotal_items',
                'mo.raw_json as order_raw_json',
                'ms.buyer_payment_amount',
                'ms.seller_voucher',
                'ms.raw_json as settlement_raw_json',
            ])
            ->get();

        return $rows
            ->groupBy(fn ($row): string => (string) $row->store_id)
            ->map(function ($storeRows): array {
                return [
                    'order_count' => $storeRows->count(),
                    'gmv' => round((float) $storeRows->sum(fn ($row): float => $this->cashOrderGrossSales($row)), 2),
                ];
            });
    }

    private function returnRefundStoreSummary(array $filters)
    {
        $fromTimestamp = Carbon::parse($filters['date_from'])->startOfDay()->timestamp;
        $toTimestamp = Carbon::parse($filters['date_to'])->endOfDay()->timestamp;
        $seen = [];
        $summary = [];

        $returnRows = DB::table('marketplace_returns')
            ->whereBetween('create_time', [$fromTimestamp, $toTimestamp])
            ->whereIn('store_id', $filters['store_ids'])
            ->get(['id', 'store_id', 'order_sn', 'amount_before_discount']);

        foreach ($returnRows as $row) {
            $orderKey = trim((string) ($row->order_sn ?? ''));
            $key = $row->store_id.'|'.($orderKey !== '' ? $orderKey : 'return:'.$row->id);
            $seen[$key] = [
                'store_id' => (int) $row->store_id,
                'amount' => 0.0,
            ];
        }

        $financeRows = DB::table('marketplace_orders as mo')
            ->join('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
            ->join('stores as st', 'st.id', '=', 'mo.store_id')
            ->join('channels as ch', 'ch.id', '=', 'st.channel_id')
            ->whereIn('mo.store_id', $filters['store_ids'])
            ->whereRaw('LOWER(ch.code) = ?', ['tiktok'])
            ->where(function ($query): void {
                $query->whereRaw('ABS(COALESCE(ms.drc_adjustable_refund, 0)) > 0')
                    ->orWhereIn('ms.return_refund_status', MarketplaceOrderSettlement::RETURN_REFUND_STATUSES);
            })
            ->whereBetween(DB::raw('COALESCE(ms.settlement_time, mo.ordered_at)'), [
                $filters['date_from'].' 00:00:00',
                $filters['date_to'].' 23:59:59',
            ])
            ->get([
                'mo.store_id',
                'mo.channel_order_id',
                'mo.external_order_id',
                'ms.drc_adjustable_refund as settlement_refund_amount',
            ]);

        foreach ($financeRows as $row) {
            $orderKey = trim((string) ($row->channel_order_id ?: $row->external_order_id ?: ''));
            if ($orderKey !== '') {
                $key = $row->store_id.'|'.$orderKey;
                if (! isset($seen[$key])) {
                    $seen[$key] = [
                        'store_id' => (int) $row->store_id,
                        'amount' => 0.0,
                    ];
                }
            }
        }

        foreach ($returnRows->groupBy(function ($row): string {
            $orderKey = trim((string) ($row->order_sn ?? ''));

            return $row->store_id.'|'.($orderKey !== '' ? $orderKey : 'return:'.$row->id);
        }) as $key => $rows) {
            $settlement = $financeRows->first(function ($row) use ($key): bool {
                foreach ([(string) $row->channel_order_id, (string) $row->external_order_id] as $orderKey) {
                    if (trim($orderKey) !== '' && $row->store_id.'|'.trim($orderKey) === $key) {
                        return true;
                    }
                }

                return false;
            });
            $settlementAmount = abs((float) ($settlement->settlement_refund_amount ?? 0));
            $seen[$key]['amount'] = $settlementAmount > 0
                ? $settlementAmount
                : (float) $rows->sum(fn ($row): float => (float) ($row->amount_before_discount ?? 0));
        }

        foreach ($financeRows as $row) {
            $orderKey = trim((string) ($row->channel_order_id ?: $row->external_order_id ?: ''));
            if ($orderKey === '') {
                continue;
            }

            $key = $row->store_id.'|'.$orderKey;
            $seen[$key]['amount'] = max(
                (float) ($seen[$key]['amount'] ?? 0),
                abs((float) ($row->settlement_refund_amount ?? 0))
            );
        }

        foreach ($seen as $row) {
            $storeId = (string) $row['store_id'];
            $summary[$storeId] ??= ['count' => 0, 'amount' => 0.0];
            $summary[$storeId]['count']++;
            $summary[$storeId]['amount'] += (float) $row['amount'];
        }

        return collect($summary)->map(fn (array $row): array => [
            'count' => (int) $row['count'],
            'amount' => round((float) $row['amount'], 2),
        ]);
    }

    private function adsAggregate(array $filters): array
    {
        $facts = $this->adsFacts($filters);
        $beforeTax = (float) collect($facts)
            ->sum(fn (array $row): float => (float) ($row['spend'] ?? 0));
        $source = $this->resolveAdCostSource(collect($facts), $beforeTax);

        return [
            'ad_cost_before_tax' => round($beforeTax, 2),
            'ad_cost_vat' => round($beforeTax * self::ADS_VAT_RATE, 2),
            'ad_cost' => round($beforeTax * (1 + self::ADS_VAT_RATE), 2),
            'ad_cost_source' => $source,
            'ad_cost_is_estimate' => collect($facts)->contains(fn (array $row): bool => (bool) ($row['is_estimate'] ?? false)),
        ];
    }

    private function resolveAdCostSource($facts, float $beforeTax): string
    {
        if (collect($facts)->isEmpty()) {
            return 'none';
        }

        $sources = collect($facts)->pluck('source')->filter()->unique();
        $hasSettlementFallback = $sources->contains('settlement_fallback');
        $hasPlatformFallback = $sources->contains('platform_transaction_fallback');
        $hasPerformanceSource = $sources->contains(fn (string $source): bool => $source === 'ads_api_or_import');

        if ($hasPerformanceSource) {
            if ($hasSettlementFallback && $hasPlatformFallback) {
                return 'ads_api_or_import_with_settlement_and_platform_fallback';
            }
            if ($hasSettlementFallback) {
                return 'ads_api_or_import_with_settlement_fallback';
            }
            if ($hasPlatformFallback) {
                return 'ads_api_or_import_with_platform_fallback';
            }

            return 'ads_api_or_import';
        }

        if ($hasSettlementFallback && $hasPlatformFallback) {
            return 'settlement_with_platform_fallback';
        }
        if ($hasSettlementFallback) {
            return 'settlement_fallback';
        }
        if ($hasPlatformFallback) {
            return 'platform_transaction_fallback';
        }

        return 'ads_api_or_import';
    }

    private function adsDaily(array $filters): array
    {
        return collect($this->adsFacts($filters))
            ->groupBy('date')
            ->sortKeys()
            ->map(function ($rows, string $date): array {
                $beforeTax = (float) $rows->sum(fn (array $row): float => (float) ($row['spend'] ?? 0));

                return [
                    'date' => $date,
                    'ad_cost_before_tax' => round($beforeTax, 2),
                    'ad_cost_vat' => round($beforeTax * self::ADS_VAT_RATE, 2),
                    'ad_cost' => round($beforeTax * (1 + self::ADS_VAT_RATE), 2),
                    'ad_cost_is_estimate' => $rows->contains(fn (array $row): bool => (bool) ($row['is_estimate'] ?? false)),
                ];
            })
            ->values()
            ->all();
    }

    private function adsStoreSummary(array $filters)
    {
        $adsFacts = collect($this->adsFacts($filters));
        $spendByStore = $adsFacts
            ->groupBy('store_id')
            ->map(fn ($rows): float => (float) $rows->sum(fn (array $row): float => (float) ($row['spend'] ?? 0)));
        $sourceByStore = $adsFacts
            ->groupBy('store_id')
            ->map(fn ($rows): string => $this->resolveAdCostSource(
                $rows,
                (float) $rows->sum(fn (array $row): float => (float) ($row['spend'] ?? 0)),
            ));
        $estimateByStore = $adsFacts->groupBy('store_id')
            ->map(fn ($rows): bool => $rows->contains(fn (array $row): bool => (bool) ($row['is_estimate'] ?? false)));
        $storeIds = $spendByStore->keys();

        if ($storeIds->isEmpty()) {
            return collect();
        }

        return DB::table('stores as st')
            ->whereIn('st.id', $storeIds->all())
            ->get(['st.id as store_id', 'st.name as store_name'])
            ->map(function ($row) use ($spendByStore, $sourceByStore, $estimateByStore) {
                $storeId = (int) $row->store_id;
                $beforeTax = (float) ($spendByStore->get($storeId) ?? 0);
                $row->ad_cost_before_tax = round($beforeTax, 2);
                $row->ad_cost_vat = round($beforeTax * self::ADS_VAT_RATE, 2);
                $row->ad_cost = round($beforeTax * (1 + self::ADS_VAT_RATE), 2);
                $row->ad_cost_source = (string) ($sourceByStore->get($storeId) ?? 'none');
                $row->ad_cost_is_estimate = (bool) ($estimateByStore->get($storeId) ?? false);

                return $row;
            });
    }

    /**
     * Read both Shopee wallet stores and deduplicate by provider transaction
     * ID. The two sync paths can overlap, while either table can also contain
     * transactions that the other path has not backfilled yet.
     *
     * @return Collection<int, object>
     */
    private function shopeeAdMutationRows(array $storeIds, string $dateFrom, string $dateTo): Collection
    {
        $rows = collect();
        foreach (['marketplace_shopee_wallet_transactions', 'marketplace_ad_wallet_transactions'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $query = DB::table($table)
                ->whereIn('store_id', $storeIds)
                ->whereBetween('transaction_created_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'])
                ->where(function ($query): void {
                    $query
                        ->whereIn('transaction_type', array_merge(self::SHOPEE_AD_CHARGE_TYPES, self::SHOPEE_AD_REFUND_TYPES))
                        ->orWhereRaw("LOWER(transaction_type) LIKE '%paid%ads%charge%'")
                        ->orWhereRaw("LOWER(transaction_type) LIKE '%paid%ads%refund%'");
                });

            // Resolve migrated duplicates against the preferred feed across
            // all dates. Otherwise a duplicate on a different date can be
            // counted in a day detail and disappear in a monthly query.
            if ($table === 'marketplace_ad_wallet_transactions'
                && Schema::hasTable('marketplace_shopee_wallet_transactions')) {
                $query->whereNotExists(function ($preferred) use ($table): void {
                    $preferred->selectRaw('1')->from('marketplace_shopee_wallet_transactions as preferred')
                        ->whereColumn('preferred.store_id', $table.'.store_id')
                        ->whereColumn('preferred.external_transaction_id', $table.'.external_transaction_id')
                        ->whereNotNull('preferred.transaction_created_at')
                        ->where(function ($type): void {
                            $type->whereIn('preferred.transaction_type', array_merge(self::SHOPEE_AD_CHARGE_TYPES, self::SHOPEE_AD_REFUND_TYPES))
                                ->orWhereRaw("LOWER(preferred.transaction_type) LIKE '%paid%ads%charge%'")
                                ->orWhereRaw("LOWER(preferred.transaction_type) LIKE '%paid%ads%refund%'");
                        });
                });
            }
            $tableRows = $query->get(['id', 'store_id', 'external_transaction_id', 'transaction_created_at', 'transaction_type', 'amount']);

            $rows = $rows->concat($tableRows->map(function ($row) use ($table) {
                $row->source_table = $table;

                return $row;
            }));
        }

        return $rows
            ->unique(function ($row): string {
                $externalId = trim((string) ($row->external_transaction_id ?? ''));
                if ($externalId !== '') {
                    return (int) $row->store_id.'|'.$externalId;
                }

                return (string) $row->source_table.'|'.(int) $row->id;
            })
            ->values();
    }

    /**
     * Return one authoritative ad-spend fact per store/day.
     *
     * Ads Daily takes precedence per store/day, followed by imported spend.
     * Shopee usage charges and refunds provide a provisional wallet fallback.
     * Wallet top-ups are excluded.
     * For TikTok, settlement.ad_cost is the next fallback because Finance
     * already normalizes the actual GMV Max advertising deduction there.
     * TikTok wallet ad mutations are the final fallback on the same store/day
     * grain, so KPI, daily, and store views use the same source policy.
     *
     * @return array<int, array{store_id: int, date: string, spend: float}>
     */
    private function adsFacts(array $filters): array
    {
        $key = $this->aggregateScopeKey($filters);

        return $this->adsFactsMemo[$key] ??= $this->computeAdsFacts($filters);
    }

    private function computeAdsFacts(array $filters): array
    {
        $apiRows = DB::table('marketplace_ads_dailies')
            ->whereBetween('date', [$filters['date_from'], $filters['date_to']])
            ->whereIn('store_id', $filters['store_ids'])
            ->selectRaw('store_id, date, COALESCE(SUM(spend), 0) AS spend, MAX(updated_at) AS updated_at')
            ->groupBy('store_id', 'date')
            ->get();

        // Match the Ads Dashboard: recent shop hourly snapshots can be newer
        // than the daily total. Choose per store/day before aggregating.
        $hourlyRows = collect();
        $recentFrom = max($filters['date_from'], now()->subDay()->toDateString());
        $recentTo = min($filters['date_to'], now()->toDateString());
        if ($recentFrom <= $recentTo && Schema::hasTable('marketplace_ads_hourly_performances')) {
            $hourlyRows = DB::table('marketplace_ads_hourly_performances')
                ->whereIn('store_id', $filters['store_ids'])
                ->where('performance_date', '>=', $recentFrom)
                ->where('performance_date', '<', Carbon::parse($recentTo)->addDay()->toDateString())
                ->whereNull('campaign_id')
                ->where(fn ($q) => $q->where('channel_campaign_id', '-')->orWhereNull('channel_campaign_id'))
                ->selectRaw('store_id, performance_date AS date, SUM(expense) AS spend, MAX(COALESCE(synced_at, updated_at)) AS updated_at')
                ->groupBy('store_id', 'performance_date')
                ->get();
        }

        // Campaign rows are a fallback for stores whose shop daily has not
        // been populated. GMS parent rows are distinct from regular campaigns;
        // item-level GMS rows must not be added again.
        $campaignRows = DB::table('marketplace_ad_campaign_dailies')
            ->whereBetween('date', [$filters['date_from'], $filters['date_to']])
            ->whereIn('store_id', $filters['store_ids'])
            ->selectRaw("store_id, date, COALESCE(SUM(expense), 0) AS spend, COALESCE(SUM(CASE WHEN channel_campaign_id LIKE 'GMS-%' THEN expense ELSE 0 END), 0) AS gms_spend")
            ->groupBy('store_id', 'date')
            ->get();

        $importedRows = collect();
        if (Schema::hasTable('marketplace_imported_ad_spends')) {
            $importedRows = DB::table('marketplace_imported_ad_spends')
                ->whereBetween('date', [$filters['date_from'], $filters['date_to']])
                ->whereIn('store_id', $filters['store_ids'])
                ->selectRaw('store_id, date, COALESCE(SUM(spend), 0) AS spend')
                ->groupBy('store_id', 'date')
                ->get();
        }

        $settlementRows = collect();
        if (Schema::hasTable('marketplace_order_settlements')
            && Schema::hasColumn('marketplace_order_settlements', 'ad_cost')) {
            $settlementRows = DB::table('marketplace_order_settlements as ms')
                ->join('marketplace_orders as mo', 'mo.id', '=', 'ms.order_id')
                ->join('stores as st', 'st.id', '=', 'ms.store_id')
                ->join('channels as ch', 'ch.id', '=', 'st.channel_id')
                ->whereIn('ms.store_id', $filters['store_ids'])
                ->whereIn(DB::raw('LOWER(ch.code)'), self::TIKTOK_CHANNEL_CODES)
                ->whereRaw('COALESCE(mo.ordered_at, mo.order_date) IS NOT NULL')
                ->whereBetween(DB::raw('COALESCE(mo.ordered_at, mo.order_date)'), [
                    $filters['date_from'].' 00:00:00',
                    $filters['date_to'].' 23:59:59',
                ])
                ->where('ms.ad_cost', '>', 0)
                ->selectRaw('ms.store_id, DATE(COALESCE(mo.ordered_at, mo.order_date)) AS date, COALESCE(SUM(ms.ad_cost), 0) AS spend')
                ->groupBy('ms.store_id', DB::raw('DATE(COALESCE(mo.ordered_at, mo.order_date))'))
                ->get();
        }

        $platformRows = collect($this->platformTransactionAdFacts($filters));
        $shopeeStoreIds = DB::table('stores as st')
            ->join('channels as ch', 'ch.id', '=', 'st.channel_id')
            ->whereIn('st.id', $filters['store_ids'])
            ->whereIn(DB::raw('LOWER(ch.code)'), self::SHOPEE_CHANNEL_CODES)
            ->pluck('st.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $shopeeStoreLookup = array_fill_keys($shopeeStoreIds, true);
        $platformRows = $platformRows->merge(
            $this->shopeePlatformAdFacts($shopeeStoreIds, $filters['date_from'], $filters['date_to']),
        );

        $apiByKey = $apiRows->keyBy(fn ($row): string => ((int) $row->store_id).'|'.substr((string) $row->date, 0, 10));
        $hourlyByKey = $hourlyRows->keyBy(fn ($row): string => ((int) $row->store_id).'|'.substr((string) $row->date, 0, 10));
        $campaignByKey = $campaignRows->keyBy(fn ($row): string => ((int) $row->store_id).'|'.substr((string) $row->date, 0, 10));
        $importedByKey = $importedRows->keyBy(fn ($row): string => ((int) $row->store_id).'|'.substr((string) $row->date, 0, 10));
        $settlementByKey = $settlementRows->keyBy(fn ($row): string => ((int) $row->store_id).'|'.substr((string) $row->date, 0, 10));
        $platformByKey = $platformRows->keyBy(fn (array $row): string => ((int) $row['store_id']).'|'.substr((string) $row['date'], 0, 10));
        $facts = [];

        foreach ($apiByKey->keys()->merge($hourlyByKey->keys())->merge($campaignByKey->keys())->merge($importedByKey->keys())->merge($settlementByKey->keys())->merge($platformByKey->keys())->unique() as $key) {
            $api = $apiByKey->get($key);
            $campaign = $campaignByKey->get($key);
            $imported = $importedByKey->get($key);
            $settlement = $settlementByKey->get($key);
            $platform = $platformByKey->get($key);
            $apiSpend = (float) ($api->spend ?? 0);
            $hourly = $hourlyByKey->get($key);
            if (isset($shopeeStoreLookup[(int) explode('|', $key, 2)[0]])
                && (float) ($hourly->spend ?? 0) > 0
                && ($apiSpend <= 0 || ($hourly->updated_at && $api->updated_at && $hourly->updated_at > $api->updated_at))) {
                $apiSpend = (float) $hourly->spend;
            }
            $campaignSpend = (float) ($campaign->spend ?? 0);
            $gmsSpend = (float) ($campaign->gms_spend ?? 0);
            $importedSpend = (float) ($imported->spend ?? 0);
            $settlementSpend = (float) ($settlement->spend ?? 0);
            $platformSpend = (float) ($platform['spend'] ?? 0);
            $platformMutationIsPrimary = (bool) ($platform['primary'] ?? false);
            [$storeId, $date] = explode('|', $key, 2);
            $isShopeeStore = isset($shopeeStoreLookup[(int) $storeId]);
            $source = 'ads_api_or_import';
            if ($isShopeeStore) {
                // Prefer the shop total. Campaign, import and wallet data
                // cover days when the shop total is missing or zero.
                // Shop Daily is CPC-only. The GMS parent is a separate store
                // total; item-level GMS rows must never be added again.
                $spend = $apiSpend > 0 ? $apiSpend + $gmsSpend
                    : ($campaignSpend > 0 ? $campaignSpend : ($importedSpend > 0 ? $importedSpend : $platformSpend));
                $source = $apiSpend > 0 ? ($gmsSpend > 0 ? 'shopee_cpc_gms_daily' : 'ads_api_or_import')
                    : ($campaignSpend > 0 ? 'campaign_daily_fallback'
                        : ($importedSpend > 0 ? 'imported_spend' : 'platform_transaction_fallback'));
            } else {
                $spend = $api !== null
                    ? $apiSpend
                    : ($platformMutationIsPrimary && $platformSpend > 0
                        ? $platformSpend
                        : ($importedSpend > 0
                            ? $importedSpend
                            // settlement.ad_cost already includes the TikTok ad tax;
                            // normalize it to the before-tax basis used by Ads Daily.
                            : ($settlementSpend > 0
                                ? $settlementSpend / (1 + self::ADS_VAT_RATE)
                                : ($platformSpend > 0 ? $platformSpend : 0))));
            }

            if (! $isShopeeStore) {
                if ($api !== null) {
                    $source = 'tiktok_gmv_max_daily';
                } elseif ($platformMutationIsPrimary && $platformSpend > 0) {
                    $source = 'platform_transaction_fallback';
                } elseif ($apiSpend <= 0 && $importedSpend <= 0 && $settlementSpend > 0) {
                    $source = 'settlement_fallback';
                } elseif ($apiSpend <= 0 && $importedSpend <= 0 && $settlementSpend <= 0 && $platformSpend > 0) {
                    $source = 'platform_transaction_fallback';
                }
            }

            if ($spend == 0 && ! ($isShopeeStore && $apiSpend <= 0 && $platform !== null)) {
                continue;
            }

            $facts[] = [
                'store_id' => (int) $storeId,
                'date' => $date,
                'spend' => $spend,
                'source' => $source,
                'is_estimate' => $source === 'campaign_daily_fallback'
                    || ($isShopeeStore && $apiSpend <= 0 && $importedSpend <= 0),
                'primary' => false,
            ];
        }

        return $facts;
    }

    /**
     * Return TikTok wallet ad charges on the same store/day grain as Ads
     * Daily, so the fallback can feed the KPI and daily chart as well as the
     * store ledger.
     *
     * Wallet amounts include tax, while ads facts use the before-tax basis.
     * Normalize here and let adsAggregate add the VAT once at the boundary.
     *
     * @return array<int, array{store_id:int,date:string,spend:float}>
     */
    private function platformTransactionAdFacts(array $filters): array
    {
        $facts = collect();
        $tiktokStoreIds = DB::table('stores as st')
            ->join('channels as ch', 'ch.id', '=', 'st.channel_id')
            ->whereIn('st.id', $filters['store_ids'])
            ->whereIn(DB::raw('LOWER(ch.code)'), self::TIKTOK_CHANNEL_CODES)
            ->pluck('st.id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        if ($tiktokStoreIds !== []) {
            $facts = $facts->merge(
                $this->tiktokWalletAdCost
                    ->storeDaily($tiktokStoreIds, null, $filters['date_from'], $filters['date_to'])
                    ->map(function (float $cost, string $key): array {
                        [$date, $storeId] = explode('|', $key, 2);

                        return [
                            'store_id' => (int) $storeId,
                            'date' => $date,
                            'spend' => round(max($cost, 0) / (1 + self::ADS_VAT_RATE), 2),
                        ];
                    })
                    ->filter(fn (array $row): bool => $row['spend'] > 0)
                    ->values()
                    ->all(),
            );
        }

        return $facts->values()->all();
    }

    /**
     * Resolve Shopee usage charges and refunds at store/day grain.
     * Treat wallet amounts as tax-inclusive under the existing wallet
     * convention. These facts remain estimates until the tax basis is verified.
     *
     * Both Shopee wallet tables are read and deduplicated by provider
     * transaction ID. This keeps legacy-only rows during the migration while
     * preventing the same mutation from being counted twice.
     *
     * @return array<int, array{store_id:int,date:string,spend:float}>
     */
    private function shopeePlatformAdFacts(array $storeIds, string $dateFrom, string $dateTo): array
    {
        if ($storeIds === []) {
            return [];
        }

        $spendByDate = $this->aggregateShopeeAdMutationsByDate(
            $storeIds,
            $dateFrom,
            $dateTo,
        );

        $rows = [];
        foreach ($spendByDate as $key => $actualCost) {
            $spend = round($actualCost / (1 + self::ADS_VAT_RATE), 2);

            [$storeId, $date] = explode('|', $key, 2);
            $rows[] = [
                'store_id' => (int) $storeId,
                'date' => $date,
                'spend' => $spend,
                'primary' => false,
            ];
        }

        return $rows;
    }

    private function aggregateShopeeAdMutationsByDate(array $storeIds, string $dateFrom, string $dateTo): array
    {
        $rows = $this->shopeeAdMutationRows($storeIds, $dateFrom, $dateTo);

        return $rows
            ->filter(fn ($row): bool => filled($row->transaction_created_at))
            ->filter(fn ($row): bool => in_array(
                strtolower(str_replace('-', '_', trim((string) $row->transaction_type))),
                ['450', 'paid_ads_charge', '451', 'paid_ads_refund'],
                true,
            ))
            ->groupBy(fn ($row): string => (int) $row->store_id.'|'.substr((string) $row->transaction_created_at, 0, 10))
            ->map(function ($storeDayRows): float {
                $total = $storeDayRows->sum(function ($row): float {
                    $type = strtolower(str_replace('-', '_', trim((string) $row->transaction_type)));
                    // SPM_DEDUCT is a wallet top-up. Only usage charges and
                    // refunds belong in advertising expense.
                    if (! in_array($type, ['450', 'paid_ads_charge', '451', 'paid_ads_refund'], true)) {
                        return 0.0;
                    }
                    $isRefund = in_array($type, ['451', 'paid_ads_refund'], true);
                    $amount = abs((float) ($row->amount ?? 0));

                    return $isRefund ? -$amount : $amount;
                });

                return round((float) $total, 2);
            })
            ->all();
    }

    private function operationalBase(array $filters)
    {
        return $this->applyDateAndStoreFilters(DB::table('marketplace_orders as mo'), $filters, 'mo');
    }

    private function qualitySummary(array $filters): array
    {
        $eligibleRows = $this->applyDateAndStoreFilters(DB::table('marketplace_orders as mo'), $filters, 'mo')
            ->whereIn('mo.order_status', self::financialEligibleStatuses())
            ->selectRaw("COALESCE(mo.financial_data_status, 'unknown') AS status, COUNT(*) AS total")
            ->groupBy('mo.financial_data_status')
            ->get()
            ->keyBy('status');

        $waiting = $this->applyDateAndStoreFilters(DB::table('marketplace_orders as mo'), $filters, 'mo')
            ->where(function ($query) {
                $query
                    ->whereNull('mo.order_status')
                    ->orWhereNotIn('mo.order_status', self::financialEligibleStatuses());
            })
            ->whereRaw('NOT '.$this->bookingStubExistsSql())
            ->count();

        $bookingStubCount = $this->applyDateAndStoreFilters(DB::table('marketplace_orders as mo'), $filters, 'mo')
            ->whereRaw($this->bookingStubExistsSql())
            ->count();

        return [
            'total' => (int) $eligibleRows->sum('total'),
            'ready' => (int) ($eligibleRows->get('ready')?->total ?? 0),
            'incomplete' => (int) ($eligibleRows->get('incomplete')?->total ?? 0),
            'unknown' => (int) ($eligibleRows->get('unknown')?->total ?? 0),
            'not_applicable' => (int) ($eligibleRows->get('not_applicable')?->total ?? 0),
            'waiting' => (int) $waiting,
            'booking_stub' => (int) $bookingStubCount,
        ];
    }

    private static function financialEligibleStatuses(): array
    {
        return MarketplaceFinancialDataQualityService::FINANCIAL_ELIGIBLE_ORDER_STATUSES;
    }

    private function applyDateAndStoreFilters($query, array $filters, string $alias)
    {
        $range = [$filters['date_from'].' 00:00:00', $filters['date_to'].' 23:59:59'];

        // Separate the fallback so the store/date indexes remain usable.
        return $query
            ->whereIn("{$alias}.store_id", $filters['store_ids'])
            ->where(function ($dates) use ($alias, $range): void {
                $dates->whereBetween("{$alias}.ordered_at", $range)
                    ->orWhere(function ($fallback) use ($alias, $range): void {
                        $fallback->whereNull("{$alias}.ordered_at")
                            ->whereBetween("{$alias}.order_date", $range);
                    });
            });
    }

    private function aggregateSelect(bool $includeStore = true): string
    {
        $gross = 'COALESCE(NULLIF(ms.buyer_payment_amount, 0), NULLIF(mo.total_amount, 0), NULLIF(mo.total_paid_customer, 0), NULLIF(mo.subtotal_items, 0), 0)';
        $fees = collect(self::MARKETPLACE_FEE_FIELDS)
            ->map(fn (string $field) => "COALESCE(ms.{$field}, 0)")
            ->implode(' + ');
        $affiliateFees = collect(self::AFFILIATE_FEE_FIELDS)
            ->map(fn (string $field) => "COALESCE(ms.{$field}, 0)")
            ->implode(' + ');

        return implode(', ', [
            'COUNT(DISTINCT mo.id) AS order_count',
            'SUM(COALESCE(ic.qty, 0)) AS qty',
            "SUM({$gross}) AS gross_sales",
            'SUM(COALESCE(ms.commission_fee, 0)) AS admin_fee_actual',
            "SUM({$fees}) AS marketplace_fees",
            "SUM({$affiliateFees}) AS affiliate_fees",
            'SUM(COALESCE(ms.drc_adjustable_refund, 0)) AS refund',
            'SUM(COALESCE(ms.final_income, 0)) AS payout',
            'SUM(COALESCE(ic.hpp, 0)) AS hpp',
            'SUM(COALESCE(ms.ad_cost, 0)) AS ad_cost',
        ]);
    }

    private function operationalSelect(bool $includeStore = true): string
    {
        $status = "UPPER(COALESCE(NULLIF(mo.order_status, ''), mo.status, ''))";
        $cancelled = "{$status} IN ('CANCELLED', 'CANCELED', 'CANCELLED_BEFORE_SHIPPING', 'BATAL', 'IN_CANCEL')"
            .' AND NOT '.$this->returnRefundExistsSql();

        return implode(', ', [
            'COUNT(DISTINCT mo.id) AS placed_order_count',
            'SUM(CASE WHEN '.$this->isRevenueStatus().' THEN 1 ELSE 0 END) AS order_total',
            "SUM(CASE WHEN {$status} IN ('READY_TO_SHIP', 'PROCESSED') THEN 1 ELSE 0 END) AS ready_to_ship_count",
            "SUM(CASE WHEN {$status} IN ('SHIPPED', 'READY_TO_HANDOVER') THEN 1 ELSE 0 END) AS in_transit_count",
            "SUM(CASE WHEN {$status} IN ('READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'READY_TO_HANDOVER') THEN 1 ELSE 0 END) AS shipping_count",
            "SUM(CASE WHEN {$status} = 'TO_CONFIRM_RECEIVE' THEN 1 ELSE 0 END) AS confirmation_count",
            "SUM(CASE WHEN {$status} IN ('SHIPPED', 'READY_TO_HANDOVER', 'TO_CONFIRM_RECEIVE', 'COMPLETED') THEN 1 ELSE 0 END) AS shipped_count",
            // Keep completed orders on the same eligible/revenue basis as order_total.
            "SUM(CASE WHEN {$status} = 'COMPLETED' AND ({$this->isRevenueStatus()}) THEN 1 ELSE 0 END) AS completed_count",
            "SUM(CASE WHEN {$cancelled} THEN 1 ELSE 0 END) AS cancelled_count",
            "SUM(CASE WHEN {$cancelled} THEN {$this->orderValueExpression()} ELSE 0 END) AS cancelled_amount",
            'SUM(CASE WHEN '.$this->isRevenueStatus().' THEN '.$this->orderValueExpression().' ELSE 0 END) AS gmv',
        ]);
    }

    private function orderValueExpression(): string
    {
        return 'COALESCE(NULLIF(mo.total_amount, 0), NULLIF(mo.total_paid_customer, 0), mo.subtotal_items, 0)';
    }

    private function isRevenueStatus(): string
    {
        $status = "UPPER(COALESCE(NULLIF(mo.order_status, ''), mo.status, ''))";
        $excluded = "'".implode("', '", self::NON_REVENUE_ORDER_STATUSES)."'";

        return "{$status} NOT IN ({$excluded})"
            .' AND NOT '.$this->bookingStubExistsSql()
            .' AND NOT '.$this->returnRefundExistsSql();
    }

    /**
     * A booking-only fulfillment stub is created by the booking sync before
     * the marketplace exposes a real order/settlement. It has no sale value,
     * so treating its missing HPP as an accounting loss would be incorrect.
     */
    private function bookingStubExistsSql(): string
    {
        return 'EXISTS (SELECT 1 FROM marketplace_bookings AS mb_stub'
            .' WHERE mb_stub.store_id = mo.store_id'
            .' AND mb_stub.order_sn IS NULL'
            .' AND mb_stub.booking_sn = COALESCE(NULLIF(mo.booking_sn, \'\'), mo.channel_order_id)'
            .' AND COALESCE(mo.total_amount, 0) = 0'
            .' AND COALESCE(mo.total_paid_customer, 0) = 0'
            .' AND COALESCE(mo.subtotal_items, 0) = 0'
            .' AND NOT EXISTS (SELECT 1 FROM marketplace_order_settlements AS ms_stub'
            .' WHERE ms_stub.order_id = mo.id'
            .' AND (ms_stub.settlement_time IS NOT NULL OR ABS(COALESCE(ms_stub.final_income, 0)) > 0)))';
    }

    private function returnRefundExistsSql(): string
    {
        $statuses = "'".implode("', '", MarketplaceOrderSettlement::RETURN_REFUND_STATUSES)."'";

        return '(EXISTS (SELECT 1 FROM marketplace_returns AS mr_status'
            .' WHERE mr_status.store_id = mo.store_id'
            ." AND UPPER(COALESCE(mr_status.status, '')) NOT IN ('CANCELLED', 'CANCELED', 'REJECTED')"
            .' AND (mr_status.order_sn = mo.channel_order_id OR mr_status.order_sn = mo.external_order_id))'
            .' OR EXISTS (SELECT 1 FROM marketplace_order_settlements AS ms_refund'
            .' WHERE ms_refund.order_id = mo.id'
            .' AND (ABS(COALESCE(ms_refund.drc_adjustable_refund, 0)) > 0'
            .' OR ms_refund.return_refund_status IN ('.$statuses.'))))';
    }

    /**
     * Shopee Kilat bookings with SHIPPED status are physically held by
     * Shopee, so they need their own analytics bucket instead of being mixed
     * with regular shipped orders.
     */
    private function warehouseBookingExistsSql(): string
    {
        return 'EXISTS (SELECT 1 FROM marketplace_bookings AS mb_status'
            .' WHERE mb_status.store_id = mo.store_id'
            ." AND UPPER(COALESCE(mb_status.booking_status, '')) = 'SHIPPED'"
            .' AND (mb_status.booking_sn = mo.booking_sn'
            .' OR mb_status.order_sn = mo.channel_order_id'
            .' OR mb_status.order_sn = mo.external_order_id))';
    }

    private function normalizeAggregate($row): array
    {
        $gross = (float) ($row->gross_sales ?? 0);
        $payout = (float) ($row->payout ?? 0);
        $hpp = (float) ($row->hpp ?? 0);
        $adCost = (float) ($row->ad_cost ?? 0);
        $operating = $payout - $hpp - $adCost;

        return [
            'order_count' => (int) ($row->order_count ?? 0),
            'qty' => (int) ($row->qty ?? 0),
            'gross_sales' => round($gross, 2),
            'admin_fee_actual' => round((float) ($row->admin_fee_actual ?? 0), 2),
            'marketplace_fees' => round((float) ($row->marketplace_fees ?? 0), 2),
            'affiliate_fees' => round((float) ($row->affiliate_fees ?? 0), 2),
            'refund' => round((float) ($row->refund ?? 0), 2),
            'payout' => round($payout, 2),
            'hpp' => round($hpp, 2),
            'ad_cost' => round($adCost, 2),
            'ad_cost_settlement' => round($adCost, 2),
            'gross_profit' => round($payout - $hpp, 2),
            'operating_profit' => round($operating, 2),
            'margin_pct' => $gross > 0 ? round(($operating / $gross) * 100, 2) : 0.0,
            'aov' => ($row->order_count ?? 0) > 0 ? round($gross / (int) $row->order_count, 2) : 0.0,
        ];
    }

    private function changes(array $current, array $previous): array
    {
        return collect(['gmv', 'gross_sales', 'payout', 'estimated_profit', 'net_profit_after_ads', 'operating_profit', 'order_count', 'ad_cost', 'aov', 'completion_rate', 'cancel_rate', 'profit_margin', 'margin_after_ads'])
            ->mapWithKeys(function (string $key) use ($current, $previous) {
                $now = (float) ($current[$key] ?? 0);
                $before = (float) ($previous[$key] ?? 0);

                return [$key => $before == 0 ? ($now > 0 ? null : 0) : round((($now - $before) / $before) * 100, 2)];
            })->all();
    }

    private function withRates(array $aggregate): array
    {
        $orders = (int) ($aggregate['placed_order_count'] ?? $aggregate['order_total'] ?? 0);
        $gross = (float) ($aggregate['cash_order_revenue'] ?? $aggregate['gross_sales'] ?? 0);

        $aggregate = $this->withEstimatedFee($aggregate);

        return array_merge($aggregate, [
            'completion_rate' => $orders > 0 ? round(((int) ($aggregate['completed_count'] ?? 0) / $orders) * 100, 2) : 0.0,
            'cancel_rate' => $orders > 0 ? round(((int) ($aggregate['cancelled_count'] ?? 0) / $orders) * 100, 2) : 0.0,
            'profit_margin' => $gross > 0 ? round(((float) ($aggregate['operating_profit'] ?? 0) / $gross) * 100, 2) : 0.0,
            'margin_pct' => $gross > 0 ? round(((float) ($aggregate['operating_profit'] ?? 0) / $gross) * 100, 2) : 0.0,
        ]);
    }

    private function applyAdCost(array $aggregate, array $ads): array
    {
        $aggregate['ad_cost_settlement'] = round((float) ($aggregate['ad_cost_settlement'] ?? $aggregate['ad_cost'] ?? 0), 2);
        $aggregate['ad_cost_before_tax'] = round((float) ($ads['ad_cost_before_tax'] ?? $aggregate['ad_cost_before_tax'] ?? 0), 2);
        $aggregate['ad_cost_vat'] = round((float) ($ads['ad_cost_vat'] ?? $aggregate['ad_cost_vat'] ?? 0), 2);
        $aggregate['ad_cost_vat_rate'] = self::ADS_VAT_RATE * 100;
        $aggregate['ad_cost'] = round((float) ($ads['ad_cost'] ?? 0), 2);
        $aggregate['ad_cost_source'] = (string) ($ads['ad_cost_source'] ?? 'none');
        $aggregate['ad_cost_is_estimate'] = (bool) ($ads['ad_cost_is_estimate'] ?? false);
        $payout = (float) ($aggregate['payout'] ?? 0);
        $hpp = (float) ($aggregate['hpp'] ?? 0);
        $aggregate['gross_profit'] = round($payout - $hpp, 2);
        $aggregate['operating_profit'] = round($aggregate['gross_profit'] - $aggregate['ad_cost'], 2);

        $gross = (float) ($aggregate['gross_sales'] ?? 0);
        $aggregate['margin_pct'] = $gross > 0
            ? round(($aggregate['operating_profit'] / $gross) * 100, 2)
            : 0.0;

        return $aggregate;
    }

    /**
     * One order-date ledger feeds both the KPI and daily profit. Return requests
     * alone cannot prove that stock was restored. Keep their original COGS until
     * a verified inventory disposition is available.
     */
    private function profitLedger(array $filters, array $settledCash, bool $monthlyFeeEstimate = false, bool $salesDaily = false): array
    {
        $days = [];
        $empty = static fn (): array => [
            'net_sales' => 0.0, 'cash_payout' => 0.0, 'estimated_unsettled_payout' => 0.0,
            'marketplace_fees_settled' => 0.0, 'marketplace_fee_order_count' => 0,
            'missing_marketplace_fee_count' => 0, 'net_payout_order_count' => 0,
            'cogs' => 0.0, 'cogs_settled' => 0.0, 'cogs_unsettled' => 0.0,
            'cash_net_sales' => 0.0, 'unsettled_net_sales' => 0.0,
            'ad_cost' => 0.0, 'return_cogs_pending_review' => 0.0, 'return_cogs_loss' => 0.0, 'return_cogs_recovered' => 0.0,
            'return_order_count' => 0, 'recorded_refund' => 0.0,
            'unresolved_return_count' => 0, 'missing_cogs_count' => 0, 'missing_payout_count' => 0,
            'estimated_cogs_count' => 0, 'estimated_payout_count' => 0,
        ];
        $rates = [];
        foreach ($monthlyFeeEstimate || $salesDaily ? [] : $filters['store_ids'] as $storeId) {
            $cash = count($filters['store_ids']) === 1
                ? $settledCash
                : $this->cashAggregate(array_merge($filters, ['store_ids' => [$storeId]]));
            $revenue = (float) $cash['cash_order_revenue'];
            $rates[$storeId] = $revenue > 0
                ? max(0, min(1, 1 - (float) $cash['cash_payout'] / $revenue))
                : self::ESTIMATED_MARKETPLACE_FEE_RATE;
        }
        $settledFeeBasis = [];
        $pendingSales = [];

        $query = $this->applyDateAndStoreFilters(
            DB::table('marketplace_orders as mo')
                ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
                ->leftJoin('marketplace_order_income_estimates as ie', 'ie.marketplace_order_id', '=', 'mo.id')
                ->whereRaw('NOT '.$this->bookingStubExistsSql()),
            $filters,
            'mo'
        )->select([
            'mo.id', 'mo.store_id', 'mo.channel_order_id', 'mo.external_order_id', 'mo.shipping_awb_no', 'mo.shipped_at', 'mo.delivery_failed', 'mo.return_remainder_outcome', 'mo.order_status', 'mo.status', 'mo.total_amount',
            'mo.total_paid_customer', 'mo.subtotal_items', 'mo.raw_json as order_raw_json',
            'ms.raw_json as settlement_raw_json', 'ms.buyer_payment_amount', 'ms.seller_voucher',
            'ms.final_income', 'ms.settlement_time', 'ms.drc_adjustable_refund',
            'ms.return_refund_status', 'ms.reversal_amount', 'ie.estimated_escrow_amount',
        ])->addSelect(array_map(fn (string $field): string => 'ms.'.$field, array_merge(self::MARKETPLACE_FEE_FIELDS, self::AFFILIATE_FEE_FIELDS)))
            ->selectRaw('DATE(COALESCE(mo.ordered_at, mo.order_date)) AS order_day')
            ->selectRaw('CASE WHEN '.$this->returnRefundExistsSql().' THEN 1 ELSE 0 END AS has_return');

        $query->chunkById(250, function ($orders) use (&$days, $empty, $rates, $monthlyFeeEstimate, $salesDaily, &$settledFeeBasis, &$pendingSales): void {
            $costs = $this->profitLedgerCogs($orders);
            $returns = app(MarketplaceReturnProfitService::class);
            $dispositions = $returns->dispositions($orders);
            foreach ($orders as $order) {
                $status = strtoupper((string) ($order->order_status ?: $order->status ?: ''));
                $isReturn = (bool) $order->has_return || ! empty($dispositions[$order->id])
                    || $returns->isReturn($status, $order->return_refund_status ?? null)
                    || $returns->isFailedDelivery($status, (bool) $order->delivery_failed)
                    || (in_array($status, ['CANCELLED', 'CANCELED', 'BATAL'], true) && $order->shipped_at !== null);
                if (in_array($status, ['UNPAID', 'INVOICE_PENDING'], true)) {
                    continue;
                }
                $cancelled = in_array($status, ['CANCELLED', 'CANCELED', 'CANCELLED_BEFORE_SHIPPING', 'BATAL', 'IN_CANCEL'], true);
                if ($cancelled && ! $isReturn && $order->settlement_time === null && $order->shipped_at === null) {
                    continue;
                }
                $date = (string) $order->order_day;
                $days[$date] ??= $empty();
                $day = &$days[$date];
                $cost = $costs[$order->id]['amount'] ?? 0;
                $recovery = $returns->recovery(
                    $costs[$order->id]['items'] ?? [], $dispositions[$order->id] ?? [], $isReturn, $order->return_remainder_outcome
                );
                $day['return_cogs_recovered'] += $recovery['recovered'];
                $day['return_cogs_loss'] += $recovery['loss'];
                $cost = max(0, $cost - $recovery['recovered']);
                if ($cancelled && ! $isReturn && $order->shipped_at === null) {
                    $cost = 0;
                }
                if ($costs[$order->id]['missing'] ?? true) {
                    $day['missing_cogs_count']++;
                }
                if ($salesDaily && ($costs[$order->id]['estimated'] ?? false)) {
                    $day['estimated_cogs_count']++;
                }
                $day['cogs'] += $cost;
                if ($isReturn) {
                    // Missing item mappings or unreviewed goods remain in COGS.
                    $day['return_cogs_pending_review'] += ($costs[$order->id]['items'] ?? collect())->isEmpty()
                        ? $cost : $recovery['pending'];
                }

                $sales = $this->cashOrderGrossSales($order);
                $refund = abs((float) ($order->drc_adjustable_refund ?? 0));
                $confirmed = $returns->hasConfirmedAdjustment(
                    $refund, (float) ($order->reversal_amount ?? 0), (float) ($order->final_income ?? 0)
                );
                $netSales = $isReturn
                    ? ($confirmed && $refund > 0 ? max(0, $sales - $refund) : 0)
                    : ($cancelled ? 0 : $sales);
                $day['net_sales'] += $netSales;
                if ($isReturn) {
                    $day['return_order_count']++;
                    $day['recorded_refund'] += $refund;
                }
                $settled = $order->settlement_time !== null && $status !== 'TO_CONFIRM_RECEIVE'
                    && (! $isReturn || $confirmed);
                if ($salesDaily && $settled && ! $isReturn && $sales > 0 && (float) ($order->final_income ?? 0) === 0.0) {
                    // A zero payout on a normal positive sale does not establish
                    // a usable settlement amount. Keep it in the estimate path.
                    $settled = false;
                }
                if ($monthlyFeeEstimate && (float) ($order->final_income ?? 0) === 0.0) {
                    $settled = false;
                }
                $day[$settled ? 'cash_net_sales' : 'unsettled_net_sales'] += $netSales;
                $day[$settled ? 'cogs_settled' : 'cogs_unsettled'] += $cost;
                if ($settled && $order->final_income === null) {
                    $day['missing_payout_count']++;
                }
                if ($settled) {
                    // Preserve signed finance adjustments. A reversal-only statement
                    // may lack the original payout, so flag it for review.
                    $day['cash_payout'] += (float) ($order->final_income ?? 0);
                    if ($order->final_income !== null) {
                        $day['net_payout_order_count']++;
                    }
                    $fees = array_map(fn (string $field) => $order->{$field} ?? null, self::MARKETPLACE_FEE_FIELDS);
                    // Settlement columns default to zero, so zero alone cannot
                    // establish that the provider supplied a fee breakdown.
                    $rawFees = $this->decodeAnalyticsPayload($order->settlement_raw_json);
                    $hasFee = count(array_filter($fees, fn ($fee): bool => (float) $fee !== 0.0)) > 0;
                    foreach (self::MARKETPLACE_FEE_FIELDS as $field) {
                        $hasFee = $hasFee || (array_key_exists($field, $rawFees) && is_numeric($rawFees[$field]));
                    }
                    if ($monthlyFeeEstimate) {
                        foreach (self::AFFILIATE_FEE_FIELDS as $field) {
                            $hasFee = $hasFee || (float) ($order->{$field} ?? 0) !== 0.0
                                || (array_key_exists($field, $rawFees) && is_numeric($rawFees[$field]));
                        }
                    }
                    if ($hasFee) {
                        $day['marketplace_fees_settled'] += array_sum(array_map('floatval', $fees));
                        $day['marketplace_fee_order_count']++;
                        if ($monthlyFeeEstimate && ! $isReturn && (float) $order->final_income > 0 && $netSales > 0) {
                            $rawFeesTotal = array_sum(array_map('floatval', $fees));
                            foreach (self::AFFILIATE_FEE_FIELDS as $field) {
                                $rawFeesTotal += (float) ($order->{$field} ?? 0);
                            }
                            $storeId = $order->store_id;
                            $settledFeeBasis[$storeId] ??= ['sales' => 0.0, 'fees' => 0.0];
                            $settledFeeBasis[$storeId]['sales'] += $netSales;
                            $settledFeeBasis[$storeId]['fees'] += $rawFeesTotal;
                        }
                    } else {
                        $day['missing_marketplace_fee_count']++;
                    }
                } elseif ($salesDaily && $isReturn) {
                    // An unsettled return may still contain a pre-return payout.
                    $day['missing_payout_count']++;
                } elseif ($salesDaily) {
                    $day['estimated_payout_count']++;
                    $fees = array_sum(array_map(fn (string $field): float => (float) ($order->{$field} ?? 0),
                        array_merge(self::MARKETPLACE_FEE_FIELDS, self::AFFILIATE_FEE_FIELDS)));
                    // A signed provider estimate can represent a real adjustment.
                    // Zero is a common placeholder for unsettled orders.
                    if ($order->estimated_escrow_amount !== null && (float) $order->estimated_escrow_amount !== 0.0) {
                        $day['estimated_unsettled_payout'] += (float) $order->estimated_escrow_amount;
                    } elseif ($fees > 0) {
                        $day['estimated_unsettled_payout'] += max(0, $sales - $fees);
                    } else {
                        $pendingSales[$date][$order->store_id] = ($pendingSales[$date][$order->store_id] ?? 0) + $sales;
                    }
                } elseif ($isReturn) {
                    // An unsettled final_income can be a stale pre-return amount.
                    // Do not count it as cash or as a new payout estimate.
                    if ($order->estimated_escrow_amount !== null) {
                        $day['estimated_unsettled_payout'] += (float) $order->estimated_escrow_amount;
                    }
                } elseif ($monthlyFeeEstimate) {
                    // Price pending orders after all settled fees for this month
                    // have been collected, including orders later in the month.
                    $pendingSales[$date][$order->store_id] = ($pendingSales[$date][$order->store_id] ?? 0) + $netSales;
                    $day['missing_payout_count']++;
                } else {
                    $day['estimated_unsettled_payout'] += $order->estimated_escrow_amount !== null
                        ? (float) $order->estimated_escrow_amount
                        : max(0, $sales * (1 - ($rates[$order->store_id] ?? self::ESTIMATED_MARKETPLACE_FEE_RATE)));
                }
                if ($isReturn && (! $settled || (float) ($order->final_income ?? 0) < 0 || $refund <= 0)) {
                    $day['unresolved_return_count']++;
                }
                unset($day);
            }
        }, 'mo.id', 'id');

        if ($salesDaily) {
            $monthRates = [];
            foreach ($pendingSales as $date => $stores) {
                $month = substr($date, 0, 7);
                if (! isset($monthRates[$month])) {
                    $start = Carbon::parse($month.'-01');
                    $monthRates[$month] = $this->salesMonthlyPayoutRates(array_merge($filters, [
                        'date_from' => $start->toDateString(), 'date_to' => $start->copy()->endOfMonth()->toDateString(),
                    ]));
                }
                foreach ($stores as $storeId => $sales) {
                    $rate = $monthRates[$month][$storeId] ?? self::ESTIMATED_MARKETPLACE_FEE_RATE;
                    $days[$date]['estimated_unsettled_payout'] += $sales * (1 - $rate);
                }
            }
        }

        if ($monthlyFeeEstimate) {
            $totalSales = array_sum(array_column($settledFeeBasis, 'sales'));
            $totalFees = array_sum(array_column($settledFeeBasis, 'fees'));
            $fallbackRate = $totalSales > 0
                ? max(0, min(1, $totalFees / $totalSales))
                : self::ESTIMATED_MARKETPLACE_FEE_RATE;
            foreach ($pendingSales as $date => $stores) {
                foreach ($stores as $storeId => $sales) {
                    $basis = $settledFeeBasis[$storeId] ?? null;
                    $rate = $basis && $basis['sales'] > 0
                        ? max(0, min(1, $basis['fees'] / $basis['sales']))
                        : $fallbackRate;
                    $days[$date]['estimated_unsettled_payout'] += $sales * (1 - $rate);
                }
            }
        }

        foreach ($this->adsDaily($filters) as $ad) {
            $date = (string) $ad['date'];
            $days[$date] ??= $empty();
            $days[$date]['ad_cost'] += (float) $ad['ad_cost'];
        }
        ksort($days);
        $total = $empty();
        foreach ($days as &$day) {
            foreach ($total as $key => $value) {
                $day[$key] = round($day[$key], 2);
                $total[$key] += $day[$key];
            }
            $day = $this->finishProfitLedger($day);
        }
        unset($day);

        return ['total' => $this->finishProfitLedger($total), 'days' => $days];
    }

    /** Use only positive, settled payouts as the monthly estimate basis per store. */
    private function salesMonthlyPayoutRates(array $filters): array
    {
        $rows = $this->cashBase($filters)->where('ms.final_income', '>', 0)->select([
            'mo.id', 'mo.store_id', 'mo.total_amount', 'mo.total_paid_customer', 'mo.subtotal_items',
            'mo.raw_json as order_raw_json', 'ms.raw_json as settlement_raw_json',
            'ms.buyer_payment_amount', 'ms.seller_voucher', 'ms.final_income',
        ])->lazyById(250, 'mo.id', 'id');
        $basis = [];
        foreach ($rows as $row) {
            $sales = $this->cashOrderGrossSales($row);
            if ($sales <= 0) {
                continue;
            }
            $basis[$row->store_id]['sales'] = ($basis[$row->store_id]['sales'] ?? 0) + $sales;
            $basis[$row->store_id]['payout'] = ($basis[$row->store_id]['payout'] ?? 0) + (float) $row->final_income;
        }

        return array_map(fn (array $amounts): float => max(0, min(1, 1 - $amounts['payout'] / $amounts['sales'])), $basis);
    }

    /** Batch cost snapshots for order details using the same basis as the profit ledger. */
    public function orderCostSnapshots(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $orders = DB::table('marketplace_orders')
            ->whereIn('id', $orderIds)
            ->select('id', 'raw_json as order_raw_json')->get();

        return $this->profitLedgerCogs($orders);
    }

    /** Keep known costs even when another item is missing its snapshot. */
    private function profitLedgerCogs($orders): array
    {
        $ids = $orders->pluck('id')->all();
        $items = DB::table('marketplace_order_items as oi')
            ->where(function ($items) use ($ids): void {
                $items->whereIn('oi.marketplace_order_id', $ids)
                    ->orWhere(function ($legacy) use ($ids): void {
                        $legacy->whereNull('oi.marketplace_order_id')->whereIn('oi.order_id', $ids);
                    });
            })
            ->selectRaw('COALESCE(oi.marketplace_order_id, oi.order_id) AS order_key')
            ->addSelect('oi.id', 'oi.internal_item_id', 'oi.item_id', 'oi.data_status', 'oi.qty', 'oi.hpp_snapshot', 'oi.hpp_total_snapshot')
            ->get()->groupBy('order_key');
        $result = [];
        $rawOrders = $orders->filter(fn ($order) => ! $items->has($order->id));
        $rawItems = $rawOrders->mapWithKeys(function ($order): array {
            $raw = is_array($order->order_raw_json) ? $order->order_raw_json : json_decode((string) $order->order_raw_json, true);
            return [$order->id => collect($raw['item_list'] ?? [])->filter(fn ($item) => is_array($item))];
        });
        $skus = $rawItems->flatten(1)->map(fn ($item) => $item['model_sku'] ?? $item['item_sku'] ?? null)->filter()->unique();
        $master = $skus->isEmpty() ? collect() : DB::table('items as i')
            ->leftJoin('item_cost_snapshots as ics', function ($join): void {
                $join->on('ics.item_id', '=', 'i.id')->where('ics.is_active', true);
            })->whereIn('i.code', $skus->all())
            ->select('i.code', 'ics.unit_cost as active_unit_cost', 'i.base_unit_cost', 'i.hpp')
            ->get()->keyBy('code');
        foreach ($orders as $order) {
            $sum = 0.0;
            $known = false;
            $missing = false;
            if ($items->has($order->id)) {
                foreach ($items->get($order->id) as $item) {
                    $qty = max(0, (int) $item->qty);
                    if ($qty === 0) {
                        continue;
                    }
                    $cost = (float) $item->hpp_total_snapshot > 0
                        ? (float) $item->hpp_total_snapshot : (float) $item->hpp_snapshot * $qty;
                    if ($item->data_status !== 'valid' || $cost <= 0) {
                        $missing = true;
                        continue;
                    }
                    $known = true;
                    $sum += $cost;
                }
            } else {
                foreach ($rawItems->get($order->id, collect()) as $item) {
                    $cost = $master->get($item['model_sku'] ?? $item['item_sku'] ?? '');
                    $unit = (float) ($cost?->active_unit_cost ?: $cost?->base_unit_cost ?: $cost?->hpp ?: 0);
                    if ($unit <= 0) {
                        $missing = true;
                        continue;
                    }
                    $known = true;
                    $sum += $unit * max(1, (int) ($item['model_quantity_purchased'] ?? $item['quantity_purchased'] ?? $item['active_qty'] ?? 1));
                }
            }
            $result[$order->id] = [
                'amount' => round($sum, 2),
                'missing' => ! $known || $missing,
                'estimated' => ! $items->has($order->id) && $known,
                'items' => $items->get($order->id, collect())->filter(fn ($item) => $item->data_status === 'valid'),
            ];
        }
        return $result;
    }

    private function finishProfitLedger(array $ledger): array
    {
        // Settlement final_income is already net of marketplace deductions.
        $ledger['net_payout'] = $ledger['cash_payout'];
        $ledger['estimated_payout'] = round($ledger['cash_payout'] + $ledger['estimated_unsettled_payout'], 2);
        $ledger['profit_before_ads'] = round($ledger['estimated_payout'] - $ledger['cogs'], 2);
        $ledger['profit_after_ads'] = round($ledger['profit_before_ads'] - $ledger['ad_cost'], 2);
        $ledger['settled_operating_profit'] = round($ledger['cash_payout'] - $ledger['cogs_settled'] - $ledger['ad_cost'], 2);
        $ledger['margin_before_ads'] = $ledger['net_sales'] > 0 ? round($ledger['profit_before_ads'] / $ledger['net_sales'] * 100, 2) : null;
        $ledger['margin_after_ads'] = $ledger['net_sales'] > 0 ? round($ledger['profit_after_ads'] / $ledger['net_sales'] * 100, 2) : null;
        $ledger['is_incomplete'] = $ledger['missing_cogs_count'] > 0 || $ledger['missing_payout_count'] > 0
            || $ledger['unresolved_return_count'] > 0 || $ledger['return_cogs_pending_review'] > 0
            || $ledger['estimated_cogs_count'] > 0 || $ledger['estimated_payout_count'] > 0;
        return $ledger;
    }

    private function withEstimatedFee(array $aggregate): array
    {
        $hasCashScope = array_key_exists('cash_order_revenue', $aggregate)
            || array_key_exists('cash_unsettled_order_revenue', $aggregate);
        $grossOrderRevenue = (float) ($aggregate['cash_order_revenue'] ?? 0)
            + (float) ($aggregate['cash_unsettled_order_revenue'] ?? 0);
        $grossOrderRevenue = $hasCashScope
            ? max(0, $grossOrderRevenue)
            : (float) ($aggregate['gmv'] ?? 0);
        $cashPayout = (float) ($aggregate['cash_payout'] ?? $aggregate['payout'] ?? 0);
        // Fee actual is known from settlement, but its rate is compared with
        // marketplace order revenue—not the final payout after deductions.
        $marketplaceRevenue = (float) ($aggregate['cash_order_revenue'] ?? 0);
        $actualMarketplaceFee = (float) ($aggregate['cash_marketplace_fees'] ?? 0);
        $gmv = max(0, (float) ($aggregate['gmv'] ?? $grossOrderRevenue));
        // Estimated payout includes every revenue-eligible order in the
        // period, so estimated net profit must use the total HPP for that
        // same scope. HPP shipped is an operational subset and would omit
        // eligible orders such as PAID/processing orders from the estimate.
        $hpp = (float) ($aggregate['hpp_total'] ?? $aggregate['hpp'] ?? 0);
        $adCost = (float) ($aggregate['ad_cost'] ?? 0);
        $feeRate = $marketplaceRevenue > 0 && $actualMarketplaceFee > 0
            ? $actualMarketplaceFee / $marketplaceRevenue
            : self::ESTIMATED_MARKETPLACE_FEE_RATE;
        $unsettledGross = (float) ($aggregate['cash_unsettled_order_revenue'] ?? 0);
        $estimatedUnsettledPayout = array_key_exists('estimated_unsettled_payout', $aggregate)
            ? (float) $aggregate['estimated_unsettled_payout']
            : max(0, $unsettledGross * (1 - $feeRate));
        $estimatedPayout = $cashPayout + $estimatedUnsettledPayout;
        $estimatedFee = max(0, $actualMarketplaceFee + ($unsettledGross - $estimatedUnsettledPayout));
        // cash/order revenue already comes from isRevenueStatus(), which
        // excludes cancelled and return/refund orders. Keep those exceptions
        // as separate audit metrics; do not subtract them a second time here.
        $netOrderRevenue = max(0, $grossOrderRevenue);
        $estimatedGrossProfit = $estimatedPayout - $hpp;
        $estimatedProfit = $estimatedGrossProfit - $adCost;
        $settledRevenue = max(0, (float) ($aggregate['cash_order_revenue'] ?? 0));
        $unsettledRevenue = max(0, (float) ($aggregate['cash_unsettled_order_revenue'] ?? 0));
        $revenueBasis = $settledRevenue + $unsettledRevenue;
        $settledHpp = max(0, (float) ($aggregate['hpp_settled'] ?? 0));
        $settledAdCost = $revenueBasis > 0 ? $adCost * ($settledRevenue / $revenueBasis) : 0;
        $settledProfit = $cashPayout - $settledHpp - $settledAdCost;
        $estimatedUnsettledProfit = $estimatedProfit - $settledProfit;
        $marginAfterAds = $netOrderRevenue > 0 ? round(($estimatedProfit / $netOrderRevenue) * 100, 2) : 0.0;
        $auditNetProfit = round($estimatedPayout - $hpp - $adCost, 2);
        $auditDifference = round($auditNetProfit - $estimatedProfit, 2);

        return array_merge($aggregate, [
            'gross_order_revenue' => round($grossOrderRevenue, 2),
            'net_order_revenue' => round($netOrderRevenue, 2),
            'marketplace_fee_estimate_rate' => round($feeRate * 100, 2),
            'marketplace_fee_rate_on_gmv' => $gmv > 0
                ? round(($actualMarketplaceFee / $gmv) * 100, 2)
                : 0.0,
            'marketplace_fee_estimate' => round($estimatedFee, 2),
            'marketplace_fee_estimate_on_payout' => round($estimatedFee, 2),
            'marketplace_fee_estimate_on_cash' => round($estimatedFee, 2),
            'estimated_payout' => round($estimatedPayout, 2),
            'total_deductions_estimate' => round($grossOrderRevenue - $estimatedPayout, 2),
            'settlement_other_adjustments' => round($cashPayout - $marketplaceRevenue + $actualMarketplaceFee + (float) ($aggregate['cash_affiliate_fees'] ?? 0), 2),
            'estimated_gross_profit' => round($estimatedGrossProfit, 2),
            'estimated_profit' => round($estimatedProfit, 2),
            'estimated_net_profit' => round($estimatedProfit, 2),
            'estimated_profit_margin' => $marginAfterAds,
            // Explicit aliases for the fee workspace. Keep the existing
            // estimated_* fields for backwards compatibility.
            'net_profit_after_ads' => round($estimatedProfit, 2),
            'margin_after_ads' => $marginAfterAds,
            'net_profit_after_ads_audit' => [
                'formula' => 'estimated_payout - hpp_total - ad_cost',
                'basis' => 'revenue_eligible_orders',
                'is_estimate' => true,
                'net_sales' => round($netOrderRevenue, 2),
                'settled_payout' => round($cashPayout, 2),
                'estimated_unsettled_payout' => round($estimatedUnsettledPayout, 2),
                'estimated_payout' => round($estimatedPayout, 2),
                'hpp_total' => round($hpp, 2),
                'hpp_settled' => round($settledHpp, 2),
                'hpp_unsettled' => round(max(0, $hpp - $settledHpp), 2),
                'ad_cost_before_tax' => round((float) ($aggregate['ad_cost_before_tax'] ?? 0), 2),
                'ad_cost_vat' => round((float) ($aggregate['ad_cost_vat'] ?? 0), 2),
                'ad_cost' => round($adCost, 2),
                'ad_cost_source' => (string) ($aggregate['ad_cost_source'] ?? 'none'),
                'ad_cost_is_estimate' => (bool) ($aggregate['ad_cost_is_estimate'] ?? false),
                'calculated_net_profit' => $auditNetProfit,
                'reported_net_profit' => round($estimatedProfit, 2),
                'difference' => $auditDifference,
                'status' => abs($auditDifference) < 0.01 ? 'matched' : 'review',
                'margin_base' => round($netOrderRevenue, 2),
                'calculated_margin' => $marginAfterAds,
            ],
            'operating_profit' => round($cashPayout - $settledHpp - $adCost, 2),
            'operating_profit_basis' => 'settled_payout_less_settled_hpp_and_period_ads',
            'overhead_included' => false,
            'profit_is_final' => false,
            'settled_ad_cost_allocated' => round($settledAdCost, 2),
            'settled_profit' => round($settledProfit, 2),
            'realized_net_profit' => round($settledProfit, 2),
            'estimated_unsettled_profit' => round($estimatedUnsettledProfit, 2),
            'settled_profit_margin' => $settledRevenue > 0 ? round(($settledProfit / $settledRevenue) * 100, 2) : 0.0,
            'estimated_unsettled_profit_margin' => $unsettledRevenue > 0 ? round(($estimatedUnsettledProfit / $unsettledRevenue) * 100, 2) : 0.0,
            'marketplace_fees_actual' => round((float) ($aggregate['cash_marketplace_fees'] ?? $aggregate['marketplace_fees'] ?? 0), 2),
            'affiliate_fees_actual' => round((float) ($aggregate['cash_affiliate_fees'] ?? $aggregate['affiliate_fees'] ?? 0), 2),
        ]);
    }

    /**
     * Resolve pending payout from Shopee income detail when available. Rows
     * without an estimate use their own store's observed net deduction rate
     * (including affiliate and other deductions). With no settled revenue,
     * the 21% fallback remains an explicit estimate.
     */
    private function estimatedUnsettledPayout(array $filters, array $settledCash): array
    {
        $rates = [];
        foreach ($filters['store_ids'] as $storeId) {
            $storeFilters = array_merge($filters, ['store_ids' => [$storeId]]);
            $cash = count($filters['store_ids']) === 1 ? $settledCash : $this->cashAggregate($storeFilters);
            $revenue = (float) ($cash['cash_order_revenue'] ?? 0);
            $rates[$storeId] = $revenue > 0
                ? max(0, min(1, 1 - (float) $cash['cash_payout'] / $revenue))
                : self::ESTIMATED_MARKETPLACE_FEE_RATE;
        }

        $rows = $this->unsettledBase($filters)
            ->leftJoin('marketplace_order_income_estimates as ie', 'ie.marketplace_order_id', '=', 'mo.id')
            ->select([
                'mo.store_id',
                'mo.total_amount',
                'mo.total_paid_customer',
                'mo.subtotal_items',
                'mo.raw_json as order_raw_json',
                'ms.buyer_payment_amount',
                'ms.seller_voucher',
                'ms.raw_json as settlement_raw_json',
                'ie.estimated_escrow_amount',
            ])
            ->get();

        $payout = 0.0;
        foreach ($rows as $row) {
            $gross = $this->cashOrderGrossSales($row);
            $payout += $row->estimated_escrow_amount !== null
                ? (float) $row->estimated_escrow_amount
                : max(0, $gross * (1 - $rates[$row->store_id]));
        }

        return [
            'payout' => round($payout, 2),
            'order_count' => $rows->count(),
        ];
    }
}
