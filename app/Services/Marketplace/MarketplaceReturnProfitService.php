<?php

namespace App\Services\Marketplace;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MarketplaceReturnProfitService
{
    public function isReturn(string $status, ?string $refundStatus = null): bool
    {
        return in_array(strtoupper(trim($status)), ['TO_RETURN', 'RETURNING', 'RETURNED', 'REFUND', 'REFUNDED', 'DELIVERY_FAILED', 'FAILED_DELIVERY', 'LOGISTICS_DELIVERY_FAILED', 'RETURN_TO_SELLER', 'RETURNED_TO_SELLER', 'UNDELIVERED', 'CANCELLED_AFTER_SHIPPING', 'CANCELED_AFTER_SHIPPING', 'GAGAL_KIRIM'], true)
            || in_array($refundStatus, ['return_requested', 'refunded', 'settlement_reversal'], true);
    }

    public function isFailedDelivery(string $status, bool $failed): bool
    {
        return $failed && in_array(strtoupper(trim($status)), ['SHIPPED', 'DIKIRIM', 'TO_CONFIRM_RECEIVE', 'TO_RETURN', 'RETURNING'], true);
    }

    public function isCancellation(string $status): bool
    {
        return in_array(strtoupper(trim($status)), [
            'CANCELLED', 'CANCELED', 'BATAL', 'CANCELLED_BEFORE_SHIPPING', 'CANCELED_BEFORE_SHIPPING',
            'CANCELLED_AFTER_SHIPPING', 'CANCELED_AFTER_SHIPPING',
        ], true);
    }

    /** Use the same logistics evidence as the return review page. */
    public function isReturnOrder(?object $order, ?object $settlement, bool $requested = false, bool $hasDisposition = false): bool
    {
        $status = strtoupper(trim((string) (($order->order_status ?? null) ?: ($order->status ?? ''))));
        $failed = (bool) ($order->delivery_failed ?? false);
        $logistics = [
            $order->tracking_status ?? null,
            data_get($order->raw_json ?? [], 'logistics_status'),
            data_get($order->raw_json ?? [], 'package_list.0.logistics_status'),
        ];
        foreach ($logistics as $value) {
            $failed = $failed || strtoupper(trim((string) $value)) === 'LOGISTICS_DELIVERY_FAILED';
        }
        $cancelled = $this->isCancellation($status);

        return $this->isReturn($status, $settlement->return_refund_status ?? null)
            || ($failed && ! in_array($status, ['COMPLETED', 'SELESAI', 'DELIVERED', 'RECEIVED'], true))
            || abs((float) ($settlement->drc_adjustable_refund ?? 0)) > 0
            || $requested || $hasDisposition
            || ($cancelled && (bool) ($order->shipped_at ?? false));
    }

    /** A recorded refund alone does not establish a reconciled final payout. */
    public function settlementAssessment(?object $settlement, bool $isReturn): array
    {
        $reconciliation = data_get($settlement->data_quality_flags ?? [], 'income_import_reconciliation', []);
        $importedNet = $reconciliation['imported_net_payout'] ?? null;
        $mismatch = is_numeric($importedNet)
            ? (! is_numeric($settlement->final_income ?? null) || abs((float) $importedNet - (float) $settlement->final_income) >= 0.01)
            : (($reconciliation['status'] ?? null) === 'mismatch');
        $unsettledReturn = $isReturn && (
            empty($settlement->settlement_time)
            || ! $this->hasConfirmedAdjustment(
                (float) ($settlement->drc_adjustable_refund ?? 0),
                (float) ($settlement->reversal_amount ?? 0),
                (float) ($settlement->final_income ?? 0)
            )
        );

        return ['mismatch' => $mismatch, 'unsettled_return' => $unsettledReturn];
    }

    public function hasConfirmedAdjustment(float $refund, float $reversal, float $payout): bool
    {
        // A status alone can be derived from an order flag before Finance updates.
        return abs($refund) > 0 || abs($reversal) > 0 || $payout < 0;
    }

    public function itemCost(object $item): float
    {
        $qty = max(0, (int) ($item->qty ?? 0));
        if ($qty === 0) {
            return 0;
        }
        $total = (float) ($item->hpp_total_snapshot ?? 0);
        return $total > 0 ? $total : max(0, (float) ($item->hpp_snapshot ?? 0)) * $qty;
    }

    /** Return requests are evidence for review, not proof of a refund or restock. */
    public function returnOrders(iterable $orders): array
    {
        $orders = collect($orders)->filter(fn ($o) => filled($o->channel_order_id ?? null));
        if ($orders->isEmpty()) {
            return [];
        }
        if ($orders->count() > 400) {
            $result = [];
            foreach ($orders->chunk(400) as $chunk) {
                $result = array_replace($result, $this->returnOrders($chunk));
            }
            return $result;
        }
        $requests = DB::table('marketplace_returns')->whereIn('store_id', $orders->pluck('store_id')->unique())
            ->whereIn('order_sn', $orders->flatMap(fn ($o) => [$o->channel_order_id, $o->external_order_id ?? null])->filter()->unique())
            ->whereRaw("UPPER(COALESCE(status, '')) NOT IN ('CANCELLED', 'CANCELED', 'REJECTED')")
            ->get(['store_id', 'order_sn'])->mapWithKeys(fn ($r) => [$r->store_id.'|'.$r->order_sn => true]);
        $result = [];
        foreach ($orders as $order) {
            if ($requests->has($order->store_id.'|'.$order->channel_order_id)
                || $requests->has($order->store_id.'|'.($order->external_order_id ?? ''))) {
                $result[(int) $order->id] = true;
            }
        }
        return $result;
    }

    /**
     * Match posted warehouse receipts to orders by store, scanned order number
     * and internal item. Unmatched receipts never restore cost automatically.
     * @return array<int, array<int, array<int, array{qty:int,status:string,unit:?float}>>>
     */
    public function dispositions(iterable $orders): array
    {
        $orders = collect($orders)->filter(fn ($o) => filled($o->channel_order_id ?? null));
        if ($orders->isEmpty() || ! Schema::hasColumn('shipment_return_lines', 'profit_disposition')) {
            return [];
        }
        if ($orders->count() > 400) {
            $result = [];
            foreach ($orders->chunk(400) as $chunk) {
                $result = array_replace($result, $this->dispositions($chunk));
            }
            return $result;
        }
        $lookup = MarketplaceReturnOrderLookup::aliasesForOrders($orders);
        $numbers = MarketplaceReturnOrderLookup::aliasNumbers($lookup);
        if (! $numbers) {
            return [];
        }
        $rows = DB::table('shipment_return_order_scan_items as si')
            ->join('shipment_return_order_scans as sc', 'sc.id', '=', 'si.shipment_return_order_scan_id')
            ->join('shipment_return_lines as l', 'l.id', '=', 'si.shipment_return_line_id')
            ->join('shipment_returns as r', 'r.id', '=', 'l.shipment_return_id')
            ->whereColumn('sc.shipment_return_id', 'r.id')
            ->whereColumn('si.item_id', 'l.item_id')
            ->where('r.status', 'posted')
            ->whereIn('r.store_id', $orders->pluck('store_id')->unique())
            ->whereIn(DB::raw('UPPER(TRIM(sc.order_number))'), $numbers)
            ->select('r.store_id', 'sc.order_number', 'l.id', 'l.item_id', 'l.qty', 'si.qty_scanned',
                'l.profit_disposition', 'l.recoverable_unit_cost', 'r.id as return_id')->orderBy('l.id')->get();
        $result = [];
        $seen = [];
        foreach ($rows as $row) {
            $orderId = $lookup[$row->store_id.'|'.MarketplaceReturnOrderLookup::normalize($row->order_number)] ?? null;
            if (! $orderId || isset($seen[$row->id])) {
                continue;
            }
            $seen[$row->id] = true;
            $result[$orderId][(int) $row->item_id][] = [
                'line_id' => (int) $row->id,
                'return_id' => (int) $row->return_id,
                'qty' => max(0, min((int) $row->qty, (int) $row->qty_scanned)),
                'status' => (string) $row->profit_disposition,
                'unit' => $row->recoverable_unit_cost === null ? null : (float) $row->recoverable_unit_cost,
            ];
        }
        return $result;
    }

    /**
     * Restore only reviewed quantities, capped at the original order cost.
     * Damaged goods use the reviewed recoverable value, including zero.
     * @return array{recovered:float, pending:float, loss:float, by_item:array}
     */
    public function recovery(iterable $items, array $dispositions, bool $isReturn, ?string $remainderOutcome = null): array
    {
        $recovered = 0.0;
        $pending = 0.0;
        $loss = 0.0;
        $used = [];
        $byItem = [];
        foreach ($items as $item) {
            $qty = max(0, (int) ($item->qty ?? 0));
            $unit = (float) ($item->hpp_snapshot ?? 0);
            $total = (float) ($item->hpp_total_snapshot ?? 0);
            if ($qty === 0) {
                continue;
            }
            $unit = $total > 0 ? $total / $qty : max(0, $unit);
            $itemId = (int) ($item->internal_item_id ?: ($item->item_id ?? 0));
            $remaining = $qty;
            $itemRecovered = 0.0;
            foreach ($dispositions[$itemId] ?? [] as $index => $entry) {
                $key = $itemId.'|'.$index;
                $available = max(0, $entry['qty'] - ($used[$key] ?? 0));
                $take = min($remaining, $available);
                $used[$key] = ($used[$key] ?? 0) + $take;
                $remaining -= $take;
                if ($entry['status'] === 'sellable') {
                    $itemRecovered += $take * $unit;
                } elseif ($entry['status'] === 'damaged' && $entry['unit'] !== null) {
                    $value = min($unit, max(0, $entry['unit']));
                    $itemRecovered += $take * $value;
                    $loss += $take * ($unit - $value);
                } else {
                    $pending += $take * $unit;
                }
            }
            if ($isReturn && $remainderOutcome === 'lost') {
                $loss += $remaining * $unit;
            }
            // A mixed outcome needs item-level allocation. Unallocated units remain pending.
            if ($isReturn && ! in_array($remainderOutcome, ['retained', 'lost'], true)) {
                $pending += $remaining * $unit;
            }
            $recovered += $itemRecovered;
            $byItem[(int) ($item->id ?? 0)] = round($itemRecovered, 2);
        }

        return ['recovered' => round($recovered, 2), 'pending' => round($pending, 2), 'loss' => round($loss, 2), 'by_item' => $byItem];
    }
}
