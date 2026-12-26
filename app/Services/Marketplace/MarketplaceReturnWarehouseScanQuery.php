<?php

namespace App\Services\Marketplace;

use Illuminate\Support\Facades\DB;

class MarketplaceReturnWarehouseScanQuery
{
    /**
     * Read only scans linked to their actual item and document. A legacy
     * document without a store is accepted only for a globally unique order.
     */
    public function forOrders(iterable $orders, array $statuses): array
    {
        $orders = collect($orders)->filter(fn ($order) => filled($order->channel_order_id ?? null) || filled($order->external_order_id ?? null));
        if ($orders->isEmpty()) {
            return [];
        }
        if ($orders->count() > 400) {
            return $orders->chunk(400)->flatMap(fn ($chunk) => $this->forOrders($chunk, $statuses))->values()->all();
        }
        $aliases = MarketplaceReturnOrderLookup::aliasesForOrders($orders);
        $numbers = MarketplaceReturnOrderLookup::aliasNumbers($aliases);
        if (! $numbers) {
            return [];
        }
        $rows = DB::table('shipment_return_order_scan_items as si')
            ->join('shipment_return_order_scans as sc', 'sc.id', '=', 'si.shipment_return_order_scan_id')
            ->join('shipment_return_lines as l', 'l.id', '=', 'si.shipment_return_line_id')
            ->join('shipment_returns as r', 'r.id', '=', 'l.shipment_return_id')
            ->whereColumn('sc.shipment_return_id', 'r.id')->whereColumn('si.item_id', 'l.item_id')
            ->whereIn('r.status', $statuses)
            ->where(function ($query) use ($orders) {
                $query->whereIn('r.store_id', $orders->pluck('store_id')->unique())->orWhereNull('r.store_id');
            })
            ->whereIn(DB::raw('UPPER(TRIM(sc.order_number))'), $numbers)
            ->where('si.qty_scanned', '>', 0)->where('l.qty', '>', 0)
            ->select('r.id as return_id', 'r.code', 'r.status', 'r.store_id', 'sc.order_number',
                'l.id as line_id', 'l.item_id', 'l.qty', 'si.qty_scanned', 'l.profit_disposition', 'l.recoverable_unit_cost')
            ->orderBy('l.id')->get();
        $awbNumbers = $orders->pluck('shipping_awb_no')->map([MarketplaceReturnOrderLookup::class, 'normalize'])->filter()->all();
        $legacy = MarketplaceReturnOrderLookup::uniqueOrdersForIdentifiers(
            $rows->filter(fn ($row) => $row->store_id === null
                || in_array(MarketplaceReturnOrderLookup::normalize($row->order_number), $awbNumbers, true))->pluck('order_number')
        );
        $allowed = $orders->keyBy('id');
        $result = [];
        foreach ($rows as $row) {
            $number = MarketplaceReturnOrderLookup::normalize($row->order_number);
            $orderId = $row->store_id === null || in_array($number, $awbNumbers, true)
                ? ($legacy[$number]['order_id'] ?? null)
                : ($aliases[$row->store_id.'|'.$number] ?? null);
            if ($orderId && $allowed->has($orderId)
                && ($row->store_id === null || (int) $allowed[$orderId]->store_id === (int) $row->store_id)) {
                $row->order_id = $orderId;
                $result[] = $row;
            }
        }
        return $result;
    }
}
