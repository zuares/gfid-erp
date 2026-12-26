<?php

namespace App\Http\Controllers;

use App\Models\MarketplaceOrder;
use App\Models\MarketplaceReturn;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceReturnProfitService;
use App\Services\Marketplace\MarketplaceReturnReviewQuery;
use App\Services\Marketplace\MarketplaceReturnWarehouseReceiptService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class MarketplaceReturnReviewController extends Controller
{
    public function index(Request $request, MarketplaceReturnProfitService $profit, MarketplaceReturnWarehouseReceiptService $warehouse)
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:pending,reviewed,all'],
            'type' => ['nullable', 'in:all,failed,return'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $status = $filters['status'] ?? 'pending';
        $type = $filters['type'] ?? 'all';
        // Ignore common separators so copied or partial marketplace numbers still match.
        $search = mb_strtoupper(preg_replace('/[\s\-_.\/]+/u', '', trim($filters['search'] ?? '')) ?? '');
        $searchPattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
        $identifierMatch = static function (array $columns): string {
            return '('.implode(' OR ', array_map(static function ($column) {
                $expression = "COALESCE({$column}, '')";
                foreach (["'-'", "' '", "'_'", "'/'", "'.'"] as $separator) {
                    $expression = "REPLACE({$expression}, {$separator}, '')";
                }
                return "UPPER({$expression}) LIKE ? ESCAPE '!'";
            }, $columns)).')';
        };
        $page = (int) ($filters['page'] ?? 1);
        $perPage = 25;
        $rows = [];
        $totals = ['pending_count' => 0, 'reviewed_count' => 0, 'pending_cogs' => 0.0,
            'recovered_cogs' => 0.0, 'loss' => 0.0, 'refund' => 0.0];

        $query = app(MarketplaceReturnReviewQuery::class)->query($type)
            ->when($filters['store_id'] ?? null, fn ($q, $id) => $q->where('store_id', $id))
            ->when($search !== '', function ($q) use ($identifierMatch, $searchPattern): void {
                $q->where(function ($q) use ($identifierMatch, $searchPattern): void {
                    $q->whereRaw($identifierMatch(['channel_order_id', 'external_order_id', 'shipping_awb_no']), array_fill(0, 3, $searchPattern))
                        ->orWhereExists(function ($q) use ($identifierMatch, $searchPattern): void {
                            $q->selectRaw('1')->from('marketplace_returns as mr')
                                ->whereColumn('mr.store_id', 'marketplace_orders.store_id')
                                ->where(function ($q): void {
                                    $q->whereColumn('mr.order_sn', 'marketplace_orders.channel_order_id')
                                        ->orWhereColumn('mr.order_sn', 'marketplace_orders.external_order_id');
                                })
                                ->whereRaw($identifierMatch(['mr.return_sn', 'mr.tracking_number']), array_fill(0, 2, $searchPattern));
                        });
                });
            })
            ->when($filters['date_from'] ?? null, fn ($q, $date) => $q->whereRaw('DATE(COALESCE(ordered_at, order_date)) >= ?', [$date]))
            ->when($filters['date_to'] ?? null, fn ($q, $date) => $q->whereRaw('DATE(COALESCE(ordered_at, order_date)) <= ?', [$date]));

        // Classify in batches using the same cost rules as the profit report.
        $query->chunkByIdDesc(250, function ($orders) use ($profit, $status, $page, $perPage, &$rows, &$totals): void {
            $receipts = $profit->dispositions($orders);
            foreach ($orders as $order) {
                $items = $order->allItems();
                $entries = $receipts[$order->id] ?? [];
                $settlement = $order->settlement;
                $recovery = $profit->recovery($items, $entries, true, $order->return_remainder_outcome);
                $payoutConfirmed = $settlement && $settlement->settlement_time
                    && $profit->hasConfirmedAdjustment((float) $settlement->drc_adjustable_refund,
                        (float) $settlement->reversal_amount, (float) $settlement->final_income);
                $cost = $items->sum(fn ($item) => $profit->itemCost($item));
                $missingCost = $items->isEmpty() || $items->contains(fn ($item) => (int) $item->qty > 0 && $profit->itemCost($item) <= 0);
                $pending = $recovery['pending'] > 0 || ! $payoutConfirmed || $missingCost;
                $state = $pending ? 'pending' : 'reviewed';
                $totals[$state.'_count']++;
                $totals['pending_cogs'] += $recovery['pending'];
                $totals['recovered_cogs'] += $recovery['recovered'];
                $totals['loss'] += $recovery['loss'];
                if ($settlement?->settlement_time) {
                    $totals['refund'] += abs((float) $settlement->drc_adjustable_refund);
                }
                if ($status !== 'all' && $status !== $state) {
                    continue;
                }
                // Count matching rows independently of the requested page.
                $index = $totals['matched'] ?? 0;
                $totals['matched'] = $index + 1;
                if ($index < ($page - 1) * $perPage || $index >= $page * $perPage) {
                    continue;
                }
                $rows[] = [
                    'order' => $order, 'items' => $items, 'state' => $state, 'cost' => $cost,
                    'recovery' => $recovery, 'payout_confirmed' => (bool) $payoutConfirmed,
                    'missing_cost' => $missingCost, 'receipts' => $entries,
                ];
            }
        });
        // Fetch return identifiers only for the displayed page, matching within each store.
        if ($rows) {
            $warehouseReceipts = $warehouse->forReviewRows($rows);
            $orders = collect($rows)->pluck('order');
            $numbers = $orders->flatMap(fn ($order) => [$order->channel_order_id, $order->external_order_id])->filter()->unique();
            $returns = MarketplaceReturn::query()
                ->whereIn('store_id', $orders->pluck('store_id')->unique())
                ->whereIn('order_sn', $numbers)
                ->orderByDesc('update_time')->orderByDesc('id')
                ->get(['id', 'store_id', 'order_sn', 'return_sn', 'tracking_number'])
                ->groupBy(fn ($return) => $return->store_id.'|'.$return->order_sn);
            foreach ($rows as &$row) {
                $order = $row['order'];
                $row['warehouse_receipt'] = $warehouseReceipts[$order->id] ?? null;
                $row['returns'] = collect([$order->channel_order_id, $order->external_order_id])->filter()->unique()
                    ->flatMap(fn ($number) => $returns->get($order->store_id.'|'.$number, collect()))
                    ->unique('id')->values();
            }
            unset($row);
        }
        $paginator = new LengthAwarePaginator($rows, $totals['matched'] ?? 0, $perPage, $page, [
            'path' => $request->url(), 'query' => $request->except('page'),
        ]);
        $stores = Store::query()->orderBy('name')->get(['id', 'name']);
        return view('marketplace.return-review', compact('paginator', 'stores', 'filters', 'status', 'type', 'totals'));
    }

    public function update(Request $request, MarketplaceOrder $order)
    {
        app(MarketplaceController::class)->reviewReturnRemainder($request, $order);
        return back()->with('success', 'Pemeriksaan sisa barang disimpan.');
    }
}
