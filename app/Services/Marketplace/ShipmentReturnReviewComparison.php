<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\ShipmentReturn;

class ShipmentReturnReviewComparison
{
    public function __construct(private MarketplaceReturnOrderLookup $lookup) {}

    /** Compare the recorded warehouse lines with orders eligible for return review. */
    public function compare(ShipmentReturn $return, ?int $storeId = null): array
    {
        $storeId ??= $return->store_id;
        $return->loadMissing(['lines.item', 'orderScans.items']);
        $normalize = fn ($value) => mb_strtoupper(trim((string) $value));
        $lineOrders = [];
        $groups = [];
        foreach ($return->orderScans as $scan) {
            $number = $normalize($scan->order_number);
            if ($number === '') {
                continue;
            }
            $groups[$number] ??= [];
            foreach ($scan->items as $item) {
                if ($item->shipment_return_line_id) {
                    $lineOrders[$item->shipment_return_line_id] = $number;
                }
            }
        }
        foreach ($return->lines as $line) {
            $number = $lineOrders[$line->id] ?? $normalize($line->remarks);
            $number = $number !== '' ? $number : 'MANUAL';
            $groups[$number] ??= [];
            $id = (int) $line->item_id;
            $groups[$number][$id] ??= [
                'code' => $line->item->code ?? '#'.$id,
                'name' => $line->item->name ?? '',
                'scanned' => 0,
            ];
            $groups[$number][$id]['scanned'] += max(0, (int) $line->qty);
        }

        $numbers = array_values(array_diff(array_keys($groups), ['MANUAL']));
        $matches = [];
        $catalog = collect();
        if ($storeId && $numbers) {
            $matches = $this->lookup->find($numbers, $storeId, true);
            $orders = collect($matches)->flatMap(fn ($matches) => array_values($matches))->unique('id');
            $catalog = Item::query()->whereIn('id', $orders->flatMap(fn ($order) => $order->allItems())
                ->map(fn ($item) => $item->internal_item_id ?: $item->item_id)->filter()->unique())
                ->get(['id', 'code', 'name'])->keyBy('id');
        }

        $results = [];
        foreach ($groups as $number => $scanned) {
            $orders = $matches[$number] ?? [];
            $order = count($orders) === 1 ? reset($orders) : null;
            $status = match (true) {
                ! $storeId => 'Toko belum ditemukan dari order / resi',
                $number === 'MANUAL' => 'Tanpa nomor order',
                count($orders) > 1 => 'Nomor order ambigu',
                ! $order => 'Tidak ditemukan di peninjauan return',
                default => 'Sesuai',
            };
            $expected = [];
            $unmapped = [];
            if ($order) {
                foreach ($order->allItems() as $item) {
                    $id = (int) ($item->internal_item_id ?: $item->item_id);
                    $qty = max(0, (int) $item->qty);
                    if (! $id) {
                        $unmapped[] = [
                            'code' => $item->marketplace_sku ?: ($item->model_sku ?: ($item->item_sku ?: ($item->external_sku ?: '-'))),
                            'name' => $item->item_name ?: ($item->item_name_snapshot ?: ''),
                            'expected' => $qty, 'scanned' => 0, 'status' => 'SKU belum dipetakan',
                        ];
                        continue;
                    }
                    $expected[$id] = ($expected[$id] ?? 0) + $qty;
                }
            }
            $items = [];
            foreach (array_unique(array_merge(array_keys($scanned), array_keys($expected))) as $id) {
                $actual = $scanned[$id]['scanned'] ?? 0;
                $target = $order ? ($expected[$id] ?? 0) : null;
                $itemStatus = match (true) {
                    ! $order => 'Belum dapat diperiksa',
                    ! array_key_exists($id, $expected) => 'Item di luar order',
                    $actual === 0 => 'Belum discan',
                    $actual < $target => 'Qty kurang',
                    $actual > $target => 'Qty berlebih',
                    default => 'Sesuai',
                };
                $items[] = [
                    'item_id' => $id,
                    'code' => $scanned[$id]['code'] ?? $catalog->get($id)?->code ?? '#'.$id,
                    'name' => $scanned[$id]['name'] ?? $catalog->get($id)?->name ?? '',
                    'expected' => $target, 'scanned' => $actual, 'status' => $itemStatus,
                ];
                if ($order && $itemStatus !== 'Sesuai') {
                    $status = 'Perlu diperiksa';
                }
            }
            if ($unmapped) {
                $status = 'Perlu diperiksa';
                array_push($items, ...$unmapped);
            }
            if ($order && ! $items) {
                $status = 'Item marketplace belum tersedia';
            }
            $results[] = [
                'number' => $number,
                'order_number' => $order?->channel_order_id ?: $order?->external_order_id,
                'store' => $order?->store ? [
                    'id' => $order->store->id,
                    'code' => $order->store->code,
                    'name' => $order->store->name,
                ] : null,
                'status' => $status,
                'items' => $items,
            ];
        }

        return $results;
    }
}
