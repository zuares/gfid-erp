<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceOrderSettlement;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class MarketplaceRevenueCasesService
{
    public function __construct(private MarketplaceAnalyticsSummaryService $analytics)
    {
    }

    private function concat(string ...$parts): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? '('.implode(' || ', $parts).')'
            : 'CONCAT('.implode(', ', $parts).')';
    }

    private function timestamp(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%s', {$column}) AS INTEGER)"
            : "UNIX_TIMESTAMP({$column})";
    }

    private function failedEvidence(string $alias): string
    {
        $reason = "UPPER(COALESCE({$alias}.reason, ''))";
        return "({$alias}.reason_text_code IN ('RTS', 'FAILED_DELIVERY', 'DELIVERY_FAILED', 'RETURN_TO_SELLER')
            OR {$reason} = 'RTS' OR {$reason} LIKE 'RTS %' OR {$reason} LIKE '% RTS'
            OR {$reason} LIKE '% RTS %' OR {$reason} LIKE '%(RTS)%'
            OR {$reason} LIKE '%FAILED%DELIVERY%' OR {$reason} LIKE '%DELIVERY%FAIL%'
            OR {$reason} LIKE '%RETURN%SELLER%')";
    }

    /** Event dates follow the return feed, finance settlement, or order date for failed orders. */
    public function cases(array $filters, string $type = 'all', int $page = 1, int $perPage = 25, bool $summaryOnly = false): array
    {
        $from = Carbon::parse($filters['date_from'])->startOfDay();
        $to = Carbon::parse($filters['date_to'])->endOfDay();
        $stores = DB::table('stores as st')
            ->when(!empty($filters['store_id']),
                fn ($q) => $q->where('st.id', $filters['store_id']),
                fn ($q) => $q->where('st.is_active', true))
            ->when(!empty($filters['platform']), function ($q) use ($filters) {
                $codes = $filters['platform'] === 'shopee' ? ['shopee', 'shp'] : ['tiktok', 'ttk', 'tkt', 'tt'];
                $q->join('channels as ch', 'ch.id', '=', 'st.channel_id')->whereIn(DB::raw('LOWER(ch.code)'), $codes);
            })->pluck('st.id')->all();
        $failed = $this->failedEvidence('mr');
        $feedKey = $this->concat('mr.store_id', "'|'", "COALESCE(NULLIF(mr.order_sn, ''), mr.return_sn)");
        $orderId = "COALESCE(NULLIF(mo.channel_order_id, ''), NULLIF(mo.external_order_id, ''), CAST(mo.id AS CHAR))";
        $orderKey = $this->concat('mo.store_id', "'|'", $orderId);
        $feed = DB::table('marketplace_returns as mr')->join('stores as st', 'st.id', '=', 'mr.store_id')
            ->whereIn('mr.store_id', $stores)->whereBetween('mr.create_time', [$from->timestamp, $to->timestamp])
            ->selectRaw("mr.id, mr.store_id, st.name AS store_name, mr.return_sn AS reference, mr.order_sn,
                CASE WHEN mr.return_solution = 1 THEN 'refund' ELSE 'return' END AS kind,
                COALESCE(mr.status, '') AS status, COALESCE(mr.reason_text_code, mr.reason, '') AS reason,
                COALESCE(mr.tracking_number, '') AS tracking_number, COALESCE(mr.amount_before_discount, 0) AS case_amount,
                0 AS refund_amount, mr.create_time AS event_sort, mr.create_time AS event_time,
                'return_feed' AS source, {$feedKey} AS case_key,
                CASE WHEN {$failed} THEN 1 ELSE 0 END AS is_failed,
                CASE WHEN mr.return_solution = 1 THEN 0 ELSE 1 END AS is_return,
                CASE WHEN mr.return_solution = 1 THEN 1 ELSE 0 END AS is_refund");

        $status = "UPPER(COALESCE(NULLIF(mo.order_status, ''), mo.status, ''))";
        $orderTime = $this->timestamp('mo.ordered_at');
        $orders = DB::table('marketplace_orders as mo')->join('stores as st', 'st.id', '=', 'mo.store_id')
            ->whereIn('mo.store_id', $stores)->whereBetween('mo.ordered_at', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->whereRaw("{$status} IN ('FAILED_DELIVERY', 'DELIVERY_FAILED', 'RETURN_TO_SELLER', 'RETURNED_TO_SELLER', 'UNDELIVERED')")
            ->whereNotExists(function ($q) use ($from, $to, $failed, $orderId) {
                $q->selectRaw('1')->from('marketplace_returns as mr')->whereColumn('mr.store_id', 'mo.store_id')
                    ->whereBetween('mr.create_time', [$from->timestamp, $to->timestamp])
                    ->whereRaw("mr.order_sn = {$orderId}")->whereRaw($failed);
            })
            ->selectRaw("mo.id, mo.store_id, st.name AS store_name, {$orderId} AS reference, {$orderId} AS order_sn,
                'failed' AS kind, {$status} AS status, 'Pengiriman gagal' AS reason,
                COALESCE(mo.shipping_awb_no, '') AS tracking_number, COALESCE(mo.total_amount, 0) AS case_amount,
                0 AS refund_amount, {$orderTime} AS event_sort, mo.ordered_at AS event_time,
                'order' AS source, {$orderKey} AS case_key, 1 AS is_failed, 0 AS is_return, 0 AS is_refund");

        $financeDate = 'COALESCE(ms.settlement_time, mo.ordered_at)';
        $financeTime = $this->timestamp($financeDate);
        $refund = "CASE WHEN ms.settlement_time IS NOT NULL
            AND COALESCE(ms.return_refund_status, 'none') NOT IN ('return_requested', 'settlement_reversal')
            THEN ABS(COALESCE(ms.drc_adjustable_refund, 0)) ELSE 0 END";
        $finance = DB::table('marketplace_order_settlements as ms')
            ->join('marketplace_orders as mo', 'mo.id', '=', 'ms.order_id')
            ->join('stores as st', 'st.id', '=', 'mo.store_id')
            ->whereIn('mo.store_id', $stores)->whereBetween(DB::raw($financeDate), [$from->toDateTimeString(), $to->toDateTimeString()])
            ->where(function ($q) {
                $q->whereRaw('ABS(COALESCE(ms.drc_adjustable_refund, 0)) > 0')
                    ->orWhereIn('ms.return_refund_status', MarketplaceOrderSettlement::RETURN_REFUND_STATUSES);
            })
            ->selectRaw("ms.id, mo.store_id, st.name AS store_name, {$orderId} AS reference, {$orderId} AS order_sn,
                CASE WHEN ms.return_refund_status = 'settlement_reversal' THEN 'reversal'
                     WHEN ms.return_refund_status = 'return_requested' THEN 'return' ELSE 'refund' END AS kind,
                COALESCE(ms.return_refund_status, '') AS status, 'Finance marketplace' AS reason,
                '' AS tracking_number, 0 AS case_amount, {$refund} AS refund_amount,
                {$financeTime} AS event_sort, {$financeDate} AS event_time, 'finance' AS source,
                {$orderKey} AS case_key, 0 AS is_failed,
                CASE WHEN ms.return_refund_status = 'return_requested' THEN 1 ELSE 0 END AS is_return,
                CASE WHEN COALESCE(ms.return_refund_status, 'none') <> 'return_requested' THEN 1 ELSE 0 END AS is_refund");

        $base = DB::query()->fromSub($feed->unionAll($orders)->unionAll($finance), 'cases');
        $stats = (clone $base)->selectRaw("COUNT(DISTINCT CASE WHEN is_failed = 1 THEN case_key END) AS failed_count,
            COUNT(DISTINCT CASE WHEN is_return = 1 THEN case_key END) AS return_count,
            COALESCE(SUM(refund_amount), 0) AS refund_amount")->first();
        $summary = ['failed_count' => (int) $stats->failed_count, 'return_count' => (int) $stats->return_count,
            'refund_amount' => round((float) $stats->refund_amount, 2)];
        if ($summaryOnly) {
            return ['data' => [], 'summary' => $summary];
        }
        $column = ['failed' => 'is_failed', 'return' => 'is_return', 'refund' => 'is_refund'][$type] ?? null;
        if ($column) {
            $base->where($column, 1);
        }
        $total = (clone $base)->count();
        $page = max(1, $page);
        $perPage = max(10, min(100, $perPage));
        $rows = $base->orderByDesc('event_sort')->orderBy('source')->orderByDesc('id')
            ->forPage($page, $perPage)->get()->map(function ($row) {
                unset($row->case_key, $row->event_sort);
                $row->case_amount = (float) $row->case_amount;
                $row->refund_amount = (float) $row->refund_amount;
                return $row;
            })->all();

        // Resolve only the orders on this page, then reuse the profit ledger's HPP rules.
        $references = array_values(array_unique(array_map(fn ($row) => (string) $row->order_sn, $rows)));
        $pageStores = array_values(array_unique(array_map(fn ($row) => (int) $row->store_id, $rows)));
        $ordersByReference = [];
        if ($references !== []) {
            $orders = DB::table('marketplace_orders')->whereIn('store_id', $pageStores)
                ->where(function ($q) use ($references) {
                    $q->whereIn('channel_order_id', $references)->orWhereIn('external_order_id', $references)
                        ->orWhere(function ($legacy) use ($references) {
                            $legacy->whereNull('channel_order_id')->whereNull('external_order_id')->whereIn('id', $references);
                        });
                })->select('id', 'store_id', 'channel_order_id', 'external_order_id')->get();
            foreach ($orders as $order) {
                foreach (array_filter([$order->channel_order_id, $order->external_order_id,
                    !$order->channel_order_id && !$order->external_order_id ? $order->id : null]) as $reference) {
                    $ordersByReference[$order->store_id.'|'.$reference] = $order->id;
                }
            }
        }
        $costs = $this->analytics->orderCostSnapshots(array_values(array_unique($ordersByReference)));
        foreach ($rows as $row) {
            $orderId = $ordersByReference[$row->store_id.'|'.$row->order_sn] ?? null;
            $cost = $costs[$orderId] ?? null;
            $row->cogs = $cost ? (float) $cost['amount'] : null;
            $row->cogs_incomplete = $cost ? (bool) $cost['missing'] : true;
        }

        return [
            'data' => $rows,
            'summary' => $summary,
            'meta' => ['current_page' => $page, 'last_page' => max(1, (int) ceil($total / $perPage)), 'total' => $total],
        ];
    }
}
