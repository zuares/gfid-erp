<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceOrder;
use Illuminate\Database\Eloquent\Builder;

class MarketplaceReturnReviewQuery
{
    /** Orders eligible for the same review list used by marketplace. */
    public function query(string $type = 'all'): Builder
    {
        $orderStatus = "UPPER(TRIM(COALESCE(NULLIF(order_status, ''), status, '')))";
        $grammar = MarketplaceOrder::query()->getQuery()->getGrammar();
        $packageLogistics = $grammar->wrap('raw_json->package_list[0]->logistics_status');
        $rootLogistics = $grammar->wrap('raw_json->logistics_status');
        $failedDelivery = "(COALESCE(delivery_failed, false) = true
            OR {$orderStatus} IN ('DELIVERY_FAILED', 'FAILED_DELIVERY', 'LOGISTICS_DELIVERY_FAILED', 'GAGAL_KIRIM', 'UNDELIVERED')
            OR UPPER(TRIM(COALESCE(tracking_status, ''))) = 'LOGISTICS_DELIVERY_FAILED'
            OR UPPER(TRIM(COALESCE({$packageLogistics}, ''))) = 'LOGISTICS_DELIVERY_FAILED'
            OR UPPER(TRIM(COALESCE({$rootLogistics}, ''))) = 'LOGISTICS_DELIVERY_FAILED')";
        $shopeeFailedCancellation = function ($q) use ($orderStatus): void {
            $q->whereRaw("{$orderStatus} IN ('CANCELLED', 'CANCELED')")
                ->whereHas('store.channel', fn ($channel) => $channel->whereRaw('LOWER(code) IN (?, ?)', ['shopee', 'shp']))
                ->where(function ($q): void {
                    $q->where('raw_json->logistics_status', 'LOGISTICS_DELIVERY_FAILED')
                        ->orWhere('raw_json->package_list[0]->logistics_status', 'LOGISTICS_DELIVERY_FAILED')
                        ->orWhere('tracking_status', 'LOGISTICS_DELIVERY_FAILED');
                });
        };
        $activeReturnRecord = function ($q): void {
            $q->selectRaw('1')->from('marketplace_returns as active_return')
                ->whereColumn('active_return.store_id', 'marketplace_orders.store_id')
                ->where(function ($match): void {
                    $match->whereColumn('active_return.order_sn', 'marketplace_orders.channel_order_id')
                        ->orWhereColumn('active_return.order_sn', 'marketplace_orders.external_order_id');
                })
                ->whereRaw("UPPER(COALESCE(active_return.status, '')) NOT IN ('CANCELLED', 'CANCELED', 'RETURN_OR_REFUND_CANCEL', 'REQUEST_REJECTED', 'RECEIVE_REJECTED', 'REJECTED')");
        };
        $hasActiveReturn = fn ($query) => $query->whereExists($activeReturnRecord);
        $itemColumns = 'id,marketplace_order_id,order_id,internal_item_id,item_id,qty,hpp_snapshot,hpp_total_snapshot,item_name,item_name_snapshot,model_sku,item_sku,external_sku,marketplace_sku,image_url';
        return MarketplaceOrder::query()
            ->select(['id', 'store_id', 'channel_order_id', 'external_order_id', 'order_status', 'status',
                'ordered_at', 'order_date', 'shipped_at', 'shipping_awb_no', 'delivery_failed', 'return_remainder_outcome'])
            ->selectRaw("CASE WHEN {$failedDelivery} THEN 1 ELSE 0 END AS review_failed_delivery")
            ->with([
                'store:id,code,name',
                'settlement:id,order_id,drc_adjustable_refund,reversal_amount,final_income,settlement_time,return_refund_status',
                'items:'.$itemColumns,
                'legacyItems:'.$itemColumns,
            ])
            ->where(function ($q) use ($orderStatus, $shopeeFailedCancellation, $hasActiveReturn): void {
                $q->whereRaw("{$orderStatus} NOT IN ('READY_TO_SHIP', 'COMPLETED', 'CANCELLED', 'CANCELED', 'BATAL', 'CANCELLED_BEFORE_SHIPPING', 'CANCELED_BEFORE_SHIPPING', 'CANCELLED_AFTER_SHIPPING', 'CANCELED_AFTER_SHIPPING', 'IN_CANCEL')")
                    ->orWhere($hasActiveReturn)
                    ->orWhere($shopeeFailedCancellation);
            })
            ->where(function ($q) use ($orderStatus, $shopeeFailedCancellation, $hasActiveReturn): void {
                $q->whereIn(\Illuminate\Support\Facades\DB::raw($orderStatus), ['TO_RETURN', 'RETURNING', 'RETURNED', 'REFUND', 'REFUNDED',
                    'DELIVERY_FAILED', 'FAILED_DELIVERY', 'LOGISTICS_DELIVERY_FAILED', 'GAGAL_KIRIM', 'RETURN_TO_SELLER', 'RETURNED_TO_SELLER', 'UNDELIVERED'])
                    ->orWhere($shopeeFailedCancellation)
                    ->orWhere($hasActiveReturn)
                    ->orWhere(function ($q): void {
                        $q->where('delivery_failed', true)->whereIn(\Illuminate\Support\Facades\DB::raw("UPPER(COALESCE(NULLIF(order_status, ''), status, ''))"), ['SHIPPED', 'DIKIRIM', 'TO_CONFIRM_RECEIVE']);
                    })
                    ->orWhereHas('settlement', function ($q): void {
                        $q->whereIn('return_refund_status', ['return_requested', 'refunded', 'settlement_reversal']);
                    })
                    ->orWhereExists(function ($q): void {
                        $q->selectRaw('1')->from('marketplace_returns as mr')
                            ->whereColumn('mr.store_id', 'marketplace_orders.store_id')
                            ->where(function ($q): void {
                                $q->whereColumn('mr.order_sn', 'marketplace_orders.channel_order_id')
                                    ->orWhereColumn('mr.order_sn', 'marketplace_orders.external_order_id');
                            })->whereRaw("UPPER(COALESCE(mr.status, '')) NOT IN ('CANCELLED', 'CANCELED', 'REJECTED')");
                    });
            })
            ->when($type !== 'all', fn ($q) => $q->whereRaw($type === 'failed' ? $failedDelivery : "NOT {$failedDelivery}"));
    }
}
