<?php

namespace App\Services\Marketplace;

use Carbon\CarbonImmutable;

final class MarketplaceAnnualReportService
{
    public function __construct(private MarketplaceAnalyticsSummaryService $analytics) {}

    public function financialYear(int $year, array $scope, bool $previous = false, ?int $month = null): array
    {
        $today = CarbonImmutable::today();
        $start = CarbonImmutable::create($year - ($previous ? 1 : 0), 1, 1)->startOfDay();
        $end = $year === $today->year
            ? ($previous ? $today->subYearNoOverflow() : $today)
            : $start->endOfYear();
        if ($month !== null) {
            $monthStart = $start->setMonth($month);
            if ($monthStart->greaterThan($end)) {
                return [];
            }
            $start = $monthStart;
            $end = $monthStart->endOfMonth()->lessThan($end) ? $monthStart->endOfMonth() : $end;
        }
        $months = $this->analytics->reportProfitMonths(array_merge($scope, [
            'date_from' => $start->toDateString(), 'date_to' => $end->toDateString(),
        ]));

        return collect($months)->map(function (array $ledger): array {
            $gross = round($ledger['estimated_payout'] - $ledger['cogs'], 2);
            $profit = round($gross - $ledger['ad_cost'], 2);

            return [
                'net_sales' => $ledger['net_sales'], 'cogs' => $ledger['cogs'],
                'gross_profit' => $gross, 'ads' => $ledger['ad_cost'], 'profit' => $profit,
                'incomplete' => $ledger['incomplete_days'] > 0,
            ];
        })->all();
    }

    /** Load the overview with grouped queries. Profit is calculated separately on demand. */
    public function year(int $year, array $scope): array
    {
        $today = CarbonImmutable::today();
        $start = CarbonImmutable::create($year, 1, 1)->startOfDay();
        $end = $year === $today->year ? $today : $start->endOfYear();
        $previousEnd = $year === $today->year
            ? $end->subYearNoOverflow()
            : $start->subYearNoOverflow()->endOfYear();
        $range = fn (CarbonImmutable $from, CarbonImmutable $to) => array_merge($scope, [
            'date_from' => $from->toDateString(), 'date_to' => $to->toDateString(),
        ]);
        $current = $this->analytics->reportMonthlyTotals($range($start->subMonthNoOverflow(), $end));
        $previous = $this->analytics->reportMonthlyTotals($range($start->subYearNoOverflow(), $previousEnd));
        $partialPreviousGmv = null;
        if ($year === $today->year) {
            $priorStart = $today->startOfMonth()->subMonthNoOverflow();
            $priorEnd = $priorStart->addDays(min($today->day, $priorStart->daysInMonth) - 1);
            $partialPreviousGmv = $this->analytics->reportMonthlyTotals($range($priorStart, $priorEnd), false)[$priorStart->format('Y-m')]['gmv'] ?? 0;
        }
        $empty = ['gmv' => 0.0, 'orders' => 0, 'sold' => 0, 'payout' => 0.0, 'fees' => 0.0, 'marketplace_fees' => 0.0, 'affiliate_fees' => 0.0, 'profit' => null];
        $rows = [];
        for ($month = 1; $month <= 12; $month++) {
            $date = $start->addMonthsNoOverflow($month - 1);
            if ($date->greaterThan($end)) {
                $rows[] = ['month' => $month, 'status' => 'future', 'current' => null, 'previous' => null];
                continue;
            }
            $partial = $date->isSameMonth($today);
            $rows[] = [
                'month' => $month, 'status' => $partial ? 'partial' : 'complete',
                'date_from' => $date->toDateString(),
                'date_to' => ($partial ? $end : $date->endOfMonth())->toDateString(),
                'current' => $current[$date->format('Y-m')] ?? $empty,
                'previous' => $previous[$date->subYearNoOverflow()->format('Y-m')] ?? $empty,
                'previous_month_gmv' => $partial ? $partialPreviousGmv : ($current[$date->subMonthNoOverflow()->format('Y-m')]['gmv'] ?? 0),
            ];
        }

        return $rows;
    }

    public function month(int $year, int $month, array $scope): array
    {
        $today = CarbonImmutable::today();
        $start = CarbonImmutable::create($year, $month, 1)->startOfDay();
        if ($start->greaterThan($today)) {
            return ['month' => $month, 'status' => 'future', 'current' => null, 'previous' => null];
        }

        $partial = $start->isSameMonth($today);
        $end = $partial ? $today : $start->endOfMonth();
        $previousStart = $start->subYearNoOverflow();
        $previousEnd = $partial
            ? $previousStart->addDays(min($end->day, $previousStart->daysInMonth) - 1)
            : $previousStart->endOfMonth();

        $snapshot = fn (CarbonImmutable $from, CarbonImmutable $to): array => $this->metrics(
            $this->analytics->reportSnapshot(array_merge($scope, [
                'date_from' => $from->toDateString(),
                'date_to' => $to->toDateString(),
            ]))
        );

        $current = $snapshot($start, $end);
        $previous = $snapshot($previousStart, $previousEnd);
        $previousMonthGmv = null;
        if ($month === 1 || $partial) {
            $previousMonthStart = $start->subMonthNoOverflow();
            $previousMonthEnd = $partial
                ? $previousMonthStart->addDays(min($end->day, $previousMonthStart->daysInMonth) - 1)
                : $previousMonthStart->endOfMonth();
            $previousMonthGmv = $snapshot($previousMonthStart, $previousMonthEnd)['gmv'];
        }

        return [
            'month' => $month,
            'status' => $partial ? 'partial' : 'complete',
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'current' => $current,
            'previous' => $previous,
            'previous_month_gmv' => $previousMonthGmv,
        ];
    }

    /** Load only the selected month's ledger for the inline report. */
    public function monthDetail(int $year, int $month, array $scope): array
    {
        $start = CarbonImmutable::create($year, $month, 1)->startOfDay();
        $today = CarbonImmutable::today();
        if ($start->greaterThan($today)) {
            return ['month' => $month, 'status' => 'future', 'current' => null];
        }

        $partial = $start->isSameMonth($today);
        $end = $partial ? $today : $start->endOfMonth();
        $snapshot = $this->analytics->reportSnapshot(array_merge($scope, [
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
        ]));
        $current = array_intersect_key($snapshot, array_flip([
            'gmv', 'placed_order_count', 'order_total', 'marketplace_fees_actual',
            'affiliate_fees_actual', 'hpp_total', 'gross_profit', 'margin_before_ads',
            'ad_cost', 'net_profit_after_ads', 'margin_after_ads',
        ]));
        $current['ads_data_quality'] = ['is_complete' => (bool) ($snapshot['ads_data_quality']['is_complete'] ?? false)];
        $current['profit_ledger'] = array_intersect_key($snapshot['profit_ledger'] ?? [], array_flip([
            'cogs', 'profit_before_ads', 'ad_cost', 'is_incomplete',
        ]));

        return [
            'month' => $month,
            'status' => $partial ? 'partial' : 'complete',
            'current' => $current,
            'days' => $this->analytics->reportDailyLedger(array_merge($scope, [
                'date_from' => $start->toDateString(),
                'date_to' => $end->toDateString(),
            ])),
        ];
    }

    private function metrics(array $snapshot): array
    {
        return [
            'gmv' => (float) ($snapshot['gmv'] ?? 0),
            'orders' => (int) ($snapshot['placed_order_count'] ?? $snapshot['order_total'] ?? 0),
            'payout' => (float) ($snapshot['cash_payout'] ?? $snapshot['payout'] ?? 0),
            'fees' => (float) ($snapshot['marketplace_fees_actual'] ?? 0)
                + (float) ($snapshot['affiliate_fees_actual'] ?? 0),
            'profit' => (float) ($snapshot['operating_profit'] ?? 0),
        ];
    }
}
