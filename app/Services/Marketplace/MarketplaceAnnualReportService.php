<?php

namespace App\Services\Marketplace;

use Carbon\CarbonImmutable;

final class MarketplaceAnnualReportService
{
    public function __construct(private MarketplaceAnalyticsSummaryService $analytics) {}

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
