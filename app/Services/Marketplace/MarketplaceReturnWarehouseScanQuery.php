<?php

namespace App\Services\Marketplace;

use Illuminate\Support\Facades\DB;

class MarketplaceReturnWarehouseScanQuery
{
    /** Read scans across stores and accept only globally unique order identifiers. */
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
            ->whereIn(DB::raw('UPPER(TRIM(sc.order_number))'), $numbers)
            ->where('si.qty_scanned', '>', 0)->where('l.qty', '>', 0)
            ->select('r.id as return_id', 'r.code', 'r.status', 'r.store_id', 'sc.order_number',
                'l.id as line_id', 'l.item_id', 'l.qty', 'si.qty_scanned', 'l.profit_disposition', 'l.recoverable_unit_cost')
            ->orderBy('l.id')->get();
        $unique = MarketplaceReturnOrderLookup::uniqueOrdersForIdentifiers($rows->pluck('order_number'));
        $allowed = $orders->keyBy('id');
        $result = [];
        foreach ($rows as $row) {
            $number = MarketplaceReturnOrderLookup::normalize($row->order_number);
            $orderId = $unique[$number]['order_id'] ?? null;
            if ($orderId && $allowed->has($orderId)) {
                $row->order_id = $orderId;
                $result[] = $row;
            }
        }
        return $result;
    }
}
