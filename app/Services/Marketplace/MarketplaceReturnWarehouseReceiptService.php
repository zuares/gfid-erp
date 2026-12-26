<?php

namespace App\Services\Marketplace;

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
        if (! $expected) {
            return [];
        }
        $scans = app(MarketplaceReturnWarehouseScanQuery::class)->forOrders($orders, ['draft', 'submitted', 'posted']);

        $result = [];
        $seen = [];
        foreach ($scans as $scan) {
            foreach ([$scan->order_id] as $orderId) {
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
