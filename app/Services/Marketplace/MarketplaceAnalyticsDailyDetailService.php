<?php

namespace App\Services\Marketplace;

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
            ->addSelect('oi.item_name', 'oi.item_name_snapshot', 'oi.marketplace_sku', 'oi.model_sku',
                'oi.item_sku', 'oi.external_sku', 'oi.item_code_snapshot', 'oi.qty',
                'oi.data_status', 'oi.hpp_snapshot', 'oi.hpp_total_snapshot')
            ->orderBy('oi.id')->get()->groupBy('order_key');

        $sales = (float) ($snapshot['net_order_revenue'] ?? 0);
        $ads = (float) ($snapshot['ad_cost'] ?? 0);
        $adsComplete = (bool) ($snapshot['ads_data_quality']['is_complete'] ?? false);
        $orders['data'] = collect($orders['data'])->map(function (array $order) use ($items, $sales, $ads, $adsComplete): array {
            $lines = $items->get($order['order_id'], collect());
            $order['items'] = $lines->map(fn ($item): array => [
                'name' => $item->item_name ?: $item->item_name_snapshot ?: 'Produk tanpa nama',
                'sku' => $item->marketplace_sku ?: $item->model_sku ?: $item->item_sku ?: $item->external_sku ?: $item->item_code_snapshot,
                'qty' => (int) $item->qty,
            ])->values()->all();
            $complete = $lines->isNotEmpty() && $lines->every(fn ($item) =>
                (int) $item->qty <= 0 || ($item->data_status === 'valid'
                    && ((float) $item->hpp_total_snapshot > 0 || (float) $item->hpp_snapshot > 0)));
            $eligible = ! in_array($order['status_group'], ['cancelled', 'return_refund'], true);
            $settled = ! empty($order['settlement_time']);
            $order['cogs_complete'] = $complete;
            // Ads are store/day facts. The per-order figure is a proportional estimate.
            $order['estimated_net_profit'] = $eligible && $settled && $complete && $adsComplete && $sales > 0
                ? round($order['gross_profit'] - $ads * ($order['net_sales'] / $sales), 2) : null;
            return $order;
        })->values()->all();

        return ['snapshot' => $snapshot, 'orders' => $orders];
    }
}
