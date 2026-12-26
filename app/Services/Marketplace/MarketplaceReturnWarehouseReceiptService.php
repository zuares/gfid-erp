<?php

namespace App\Services\Marketplace;

use Illuminate\Support\Facades\DB;

class MarketplaceReturnWarehouseReceiptService
{
    /** Match scanned items to the displayed orders within the same store. */
    public function forReviewRows(array $rows): array
    {
        $expected = [];
        $totalExpected = [];
        foreach ($rows as $row) {
            $order = $row['order'];
            foreach ($row['items'] as $item) {
                $totalExpected[$order->id] = ($totalExpected[$order->id] ?? 0) + max(0, (int) $item->qty);
                $itemId = (int) ($item->internal_item_id ?: $item->item_id);
                if ($itemId > 0) {
                    $expected[$order->id][$itemId] = ($expected[$order->id][$itemId] ?? 0) + max(0, (int) $item->qty);
                }
            }
        }
        $orders = collect($rows)->pluck('order');
        $lookup = array_map(fn ($id) => [$id], MarketplaceReturnOrderLookup::aliasesForOrders($orders));
        $numbers = MarketplaceReturnOrderLookup::aliasNumbers($lookup);
        $stores = $orders->pluck('store_id')->unique()->all();
        if (! $numbers || ! $expected) {
            return [];
        }

        $scans = DB::table('shipment_return_order_scan_items as si')
            ->join('shipment_return_order_scans as sc', 'sc.id', '=', 'si.shipment_return_order_scan_id')
            ->join('shipment_return_lines as l', 'l.id', '=', 'si.shipment_return_line_id')
            ->join('shipment_returns as r', 'r.id', '=', 'l.shipment_return_id')
            ->whereColumn('sc.shipment_return_id', 'r.id')
            ->whereColumn('si.item_id', 'l.item_id')
            ->whereIn('r.store_id', array_unique($stores))
            ->whereIn('r.status', ['draft', 'submitted', 'posted'])
            ->whereIn(DB::raw('UPPER(TRIM(sc.order_number))'), array_unique($numbers))
            ->where('si.qty_scanned', '>', 0)->where('l.qty', '>', 0)
            ->select('r.id as return_id', 'r.code', 'r.status', 'r.store_id', 'sc.order_number',
                'l.id as line_id', 'l.item_id', 'l.qty', 'si.qty_scanned')->orderBy('l.id')->get();

        $result = [];
        $seen = [];
        foreach ($scans as $scan) {
            $key = $scan->store_id.'|'.mb_strtoupper(trim($scan->order_number));
            foreach ($lookup[$key] ?? [] as $orderId) {
                $itemId = (int) $scan->item_id;
                if (! isset($expected[$orderId][$itemId]) || isset($seen[$orderId][$scan->line_id])) {
                    continue;
                }
                $seen[$orderId][$scan->line_id] = true;
                $qty = max(0, min((int) $scan->qty, (int) $scan->qty_scanned));
                if (! $qty) {
                    continue;
                }
                $result[$orderId]['items'][$itemId] = ($result[$orderId]['items'][$itemId] ?? 0) + $qty;
                if ($scan->status === 'posted') {
                    $result[$orderId]['posted_items'][$itemId] = ($result[$orderId]['posted_items'][$itemId] ?? 0) + $qty;
                }
                $result[$orderId]['documents'][$scan->return_id] = [
                    'id' => (int) $scan->return_id, 'code' => $scan->code, 'status' => $scan->status,
                ];
            }
        }
        foreach ($result as $orderId => &$receipt) {
            $receipt['received_qty'] = 0;
            $receipt['scanned_qty'] = 0;
            $receipt['expected_qty'] = $totalExpected[$orderId] ?? 0;
            foreach ($receipt['items'] as $itemId => $qty) {
                $target = $expected[$orderId][$itemId];
                $receipt['scanned_qty'] += min($qty, $target);
                $receipt['received_qty'] += min($receipt['posted_items'][$itemId] ?? 0, $target);
            }
            $receipt['pending_qty'] = $receipt['scanned_qty'] - $receipt['received_qty'];
        }
        unset($receipt);

        return $result;
    }
}
