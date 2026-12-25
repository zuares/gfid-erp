<?php

namespace App\Services\Marketplace;

use App\Http\Controllers\MarketplaceController;
use Illuminate\Support\Facades\DB;

final class MarketplaceAnalyticsDailyDetailService
{
    public function __construct(private MarketplaceAnalyticsSummaryService $analytics)
    {
    }

    public function day(array $filters, int $page): array
    {
        $snapshot = $this->analytics->reportSnapshot($filters);
        $orders = $this->analytics->cashOrders($filters, $page, 25, 'all');
        $ids = collect($orders['data'])->pluck('order_id')->all();
        $items = DB::table('marketplace_order_items as oi')
            ->where(function ($query) use ($ids): void {
                $query->whereIn('oi.marketplace_order_id', $ids)
                    ->orWhere(function ($legacy) use ($ids): void {
                        $legacy->whereNull('oi.marketplace_order_id')->whereIn('oi.order_id', $ids);
                    });
            })
            ->selectRaw('COALESCE(oi.marketplace_order_id, oi.order_id) AS order_key')
            ->addSelect('oi.marketplace_sku', 'oi.model_sku',
                'oi.item_sku', 'oi.external_sku', 'oi.qty',
                'oi.data_status', 'oi.hpp_snapshot', 'oi.hpp_total_snapshot')
            ->orderBy('oi.id')->get()->groupBy('order_key');

        $incomeRows = app(MarketplaceController::class)->incomeRowsForOrders($ids);
        $sales = (float) ($snapshot['net_order_revenue'] ?? 0);
        $ads = (float) ($snapshot['ad_cost'] ?? 0);
        $adsComplete = (bool) ($snapshot['ads_data_quality']['is_complete'] ?? false);
        $orders['data'] = collect($orders['data'])->map(function (array $order) use ($items, $incomeRows, $sales, $ads, $adsComplete): array {
            $lines = $items->get($order['order_id'], collect());
            $order['items'] = $lines->map(fn ($item): array => [
                'sku' => $item->marketplace_sku ?: $item->model_sku ?: $item->item_sku ?: $item->external_sku,
                'qty' => (int) $item->qty,
            ])->values()->all();
            $complete = $lines->isNotEmpty() && $lines->every(fn ($item) =>
                (int) $item->qty <= 0 || ($item->data_status === 'valid'
                    && ((float) $item->hpp_total_snapshot > 0 || (float) $item->hpp_snapshot > 0)));
            $eligible = ! in_array($order['status_group'], ['cancelled', 'return_refund'], true);
            $income = $incomeRows[$order['order_id']] ?? null;
            if ($income) {
                // Match the Penghasilan table's pending fee display.
                $affiliate = (float) ($income['affiliate_display'] ?? 0);
                $fee = (float) ($income['marketplace_fee_after_affiliate'] ?? 0);
                if (empty($income['settlement_time']) && ! empty($income['income_estimation_source'])) {
                    $base = (float) ($income['gross_after_voucher_toko'] ?? 0);
                    $fee = $income['income_estimation_source'] === 'manual_24'
                        ? round($base * 0.24) : max($base - (float) $income['final_income'] - $affiliate, 0);
                }
                $income['display_marketplace_fee'] = $fee;
                $income['display_seller_burden'] = empty($income['settlement_time']) && ! empty($income['income_estimation_source'])
                    ? $fee + $affiliate : (float) ($income['seller_burden_total'] ?? 0);
            }
            $order['income'] = $income;
            $order['cogs_complete'] = $complete;
            // Ads are store/day facts. The per-order figure is a proportional estimate.
            $order['estimated_net_profit'] = $eligible && $income && $complete && $adsComplete && $sales > 0
                ? round($income['gross_profit'] - $ads * ($order['net_sales'] / $sales), 2) : null;

            return $order;
        })->values()->all();

        return ['snapshot' => $snapshot, 'orders' => $orders];
    }
}
