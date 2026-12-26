<?php

namespace App\Console\Commands\Marketplace;

use App\Models\MarketplaceOrder;
use App\Models\ShipmentReturn;
use App\Models\ShipmentReturnOrderScanItem;
use App\Services\Marketplace\MarketplaceReturnOrderLookup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairReturnWarehouseLinksCommand extends Command
{
    protected $signature = 'marketplace:repair-return-warehouse-links {--apply : Simpan hanya dokumen yang seluruh item dan tokonya terverifikasi}';

    protected $description = 'Audit dan pulihkan tautan toko retur WH-RTS lama dari nomor scan dan item yang cocok';

    public function handle(): int
    {
        $ids = ShipmentReturn::query()->where('status', 'posted')->whereNull('store_id')->pluck('id');
        $fixed = 0;
        $unresolved = 0;
        $linkedLines = 0;
        foreach ($ids as $id) {
            $result = DB::transaction(function () use ($id) {
                $document = ShipmentReturn::query()->lockForUpdate()->find($id);
                if (! $document || $document->status !== 'posted' || $document->store_id !== null) {
                    return 'skipped';
                }
                $document->load(['lines', 'orderScans.items']);
                $scans = $document->orderScans;
                $numbers = $scans->pluck('order_number')->merge($document->lines->pluck('remarks'));
                $matches = MarketplaceReturnOrderLookup::uniqueOrdersForIdentifiers($numbers);
                $orders = MarketplaceOrder::query()
                    ->with(['items', 'legacyItems'])
                    ->whereIn('id', collect($matches)->pluck('order_id')->unique())->get()->keyBy('id');
                $allScansResolved = $scans->isNotEmpty() && $scans->every(fn ($scan) =>
                    isset($matches[MarketplaceReturnOrderLookup::normalize($scan->order_number)]));
                $scanStores = $scans->map(fn ($scan) =>
                    $matches[MarketplaceReturnOrderLookup::normalize($scan->order_number)]['store_id'] ?? null)
                    ->filter()->unique();
                $stores = [];
                $links = [];
                $used = [];
                $reserved = [];
                $complete = $document->lines->isNotEmpty();
                foreach ($document->lines as $line) {
                    if ((int) $line->qty <= 0) {
                        $complete = false;
                        continue;
                    }
                    $linked = $scans->flatMap(fn ($scan) => $scan->items)
                        ->where('shipment_return_line_id', $line->id)->values();
                    if ($linked->count() > 1) {
                        $complete = false;
                        continue;
                    }
                    $scanItem = $linked->first();
                    $scan = $scanItem ? $scans->firstWhere('id', $scanItem->shipment_return_order_scan_id) : null;
                    if (! $scan && filled($line->remarks)) {
                        $exact = $scans->filter(fn ($s) => MarketplaceReturnOrderLookup::normalize($s->order_number)
                            === MarketplaceReturnOrderLookup::normalize($line->remarks));
                        $scan = $exact->count() === 1 ? $exact->first() : null;
                    }
                    if (! $scan && $allScansResolved && ! filled($line->remarks)) {
                        // A batch can be linked only if exactly one scanned
                        // order contains this item and all order scans resolve.
                        $candidates = $scans->filter(function ($candidate) use ($matches, $orders, $line) {
                            $match = $matches[MarketplaceReturnOrderLookup::normalize($candidate->order_number)];
                            $order = $orders->get($match['order_id']);
                            return $order && $order->allItems()->contains(fn ($item) =>
                                (int) ($item->internal_item_id ?: $item->item_id) === (int) $line->item_id
                                && (int) $item->qty > 0);
                        });
                        $scan = $candidates->count() === 1 ? $candidates->first() : null;
                    }
                    if (! $scan || ($scanItem && ((int) $scanItem->item_id !== (int) $line->item_id
                        || (int) $scanItem->qty_scanned !== (int) $line->qty))) {
                        $complete = false;
                        continue;
                    }
                    $match = $matches[MarketplaceReturnOrderLookup::normalize($scan->order_number)] ?? null;
                    $order = $match ? $orders->get($match['order_id']) : null;
                    if (! $order) {
                        $complete = false;
                        continue;
                    }
                    $expected = $order->allItems()->filter(fn ($item) =>
                        (int) ($item->internal_item_id ?: $item->item_id) === (int) $line->item_id)->sum('qty');
                    $key = $order->id.'|'.$line->item_id;
                    $used[$key] = ($used[$key] ?? 0) + (int) $line->qty;
                    if ($used[$key] > $expected) {
                        $complete = false;
                        continue;
                    }
                    if (! $scanItem) {
                        // The scan/item pair is unique. Never replace an existing link.
                        $pair = $scan->id.'|'.$line->item_id;
                        if (isset($reserved[$pair]) || $scan->items->contains(fn ($item) => (int) $item->item_id === (int) $line->item_id)) {
                            $complete = false;
                            continue;
                        }
                        $reserved[$pair] = true;
                        $links[] = [$scan->id, $line->id, $line->item_id, $line->qty];
                    }
                    $stores[$match['store_id']] = true;
                }
                if ($this->option('apply')) {
                    foreach ($links as [$scanId, $lineId, $itemId, $qty]) {
                        ShipmentReturnOrderScanItem::create([
                            'shipment_return_order_scan_id' => $scanId, 'shipment_return_line_id' => $lineId,
                            'item_id' => $itemId, 'qty_scanned' => $qty, 'match_status' => 'pending',
                        ]);
                    }
                    if ($complete && count($stores) === 1 && $allScansResolved && $scanStores->count() === 1
                        && isset($stores[$scanStores->first()])) {
                        $document->store_id = array_key_first($stores);
                        $document->save();
                    }
                }
                return ['complete' => $complete && count($stores) === 1 && $allScansResolved
                    && $scanStores->count() === 1 && isset($stores[$scanStores->first()]), 'links' => count($links)];
            });
            if (is_array($result)) {
                $fixed += (int) $result['complete'];
                $unresolved += (int) (! $result['complete']);
                $linkedLines += $result['links'];
            }
        }
        $this->info(($this->option('apply') ? 'Disimpan' : 'Pratinjau').' '.$fixed.' toko dokumen, '.$linkedLines.' tautan item; '.$unresolved.' dokumen perlu pemeriksaan manual.');
        return self::SUCCESS;
    }
}
