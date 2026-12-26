<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

class MarketplaceOrder extends Model
{
    protected $fillable = [
        // Omnichannel (primary)
        'store_id',
        'channel_order_id',
        'purchase_channel',
        'booking_sn',
        'group_shipment_id',
        'order_status',
        'return_remainder_outcome',
        'return_remainder_reviewed_at',
        'return_remainder_reviewed_by',
        'buyer_username',
        'payment_method',
        'shipping_carrier',
        'total_amount',
        'currency',
        'ordered_at',
        'paid_at',
        'shipped_at',
        'delivered_at',
        'synced_at',
        'processed_api_checked_at',
        'shipping_arranged_at',
        'raw_json',
        'settlement_sync_error_code',
        'settlement_sync_failed_at',
        'settlement_sync_last_attempt_at',
        'financial_data_status',
        'financial_issue_reason',
        'financial_checked_at',

        // Legacy — digunakan modul marketplace lama
        'external_order_id',
        'external_invoice_no',
        'order_date',
        'status',
        'buyer_name',
        'buyer_phone',
        'shipping_address',
        'shipping_city',
        'shipping_province',
        'shipping_postal_code',
        'shipping_courier_code',
        'shipping_awb_no',
        'delivery_failed',
        'delivery_failed_at',
        'tracking_status',
        'tracking_description',
        'tracking_checked_at',
        'subtotal_items',
        'shipping_fee_customer',
        'shipping_discount_platform',
        'voucher_discount',
        'other_discount',
        'total_paid_customer',
        'platform_fee_total',
        'net_payout_estimated',
        'payment_status',
        'payment_date',
        'completed_at',
        'cancelled_at',
        'customer_id',
        'remarks',
        'raw_payload_json',
        'meta',
    ];

    protected $casts = [
        'total_amount'  => 'decimal:2',
        'ordered_at'    => 'datetime',
        'return_remainder_reviewed_at' => 'datetime',
        'paid_at'       => 'datetime',
        'shipped_at'    => 'datetime',
        'delivered_at'  => 'datetime',
        'synced_at'     => 'datetime',
        'processed_api_checked_at' => 'datetime',
        'shipping_arranged_at' => 'datetime',
        'settlement_sync_failed_at' => 'datetime',
        'settlement_sync_last_attempt_at' => 'datetime',
        'raw_json'      => 'array',
        'meta'          => 'array',
        'payment_date'  => 'datetime',
        'completed_at'  => 'datetime',
        'cancelled_at'  => 'datetime',
        'delivery_failed' => 'boolean',
        'delivery_failed_at' => 'datetime',
        'tracking_checked_at' => 'datetime',
        'order_date'    => 'datetime',
        'financial_checked_at' => 'datetime',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function fulfillment(): HasOne
    {
        return $this->hasOne(OrderFulfillment::class, 'marketplace_order_id');
    }

    public function settlement(): HasOne
    {
        return $this->hasOne(MarketplaceOrderSettlement::class, 'order_id');
    }

    public function incomeEstimate(): HasOne
    {
        return $this->hasOne(MarketplaceOrderIncomeEstimate::class, 'marketplace_order_id');
    }

    /**
     * Finance bounded submodule record. This is intentionally separate from
     * the legacy settlement/income relationships above.
     */
    public function financialTransactions(): HasMany
    {
        return $this->hasMany(MarketplaceFinancialTransaction::class, 'marketplace_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(MarketplaceOrderItem::class);
    }

    /**
     * Legacy order-item rows may still use order_id as their foreign key.
     * Keep them available to quality/audit workflows while the canonical
     * relation continues to use marketplace_order_id.
     */
    public function legacyItems(): HasMany
    {
        return $this->hasMany(MarketplaceOrderItem::class, 'order_id');
    }

    /**
     * Return canonical and legacy item rows without duplicating rows that
     * contain both foreign keys.
     */
    public function allItems(): Collection
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();
        $legacyItems = $this->relationLoaded('legacyItems') ? $this->legacyItems : $this->legacyItems()->get();

        return $items->merge($legacyItems)->unique('id')->values();
    }

    public function shipmentOrderScanLinks(): HasMany
    {
        return $this->hasMany(ShipmentOrderScanMarketplaceOrder::class, 'marketplace_order_id');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(MpShipment::class, 'marketplace_order_id');
    }

    public function getNeedsShippingArrangementAttribute(): bool
    {
        $logisticsStatus = $this->raw_json['package_list'][0]['logistics_status'] ?? null;
        $isArrangedViaApp = in_array($logisticsStatus, ['LOGISTICS_REQUEST_CREATED', 'LOGISTICS_READY_TO_SHIP', 'LOGISTICS_SHIPPED', 'LOGISTICS_READY']);

        return $this->order_status === 'READY_TO_SHIP' 
            && is_null($this->shipping_arranged_at)
            && empty($this->shipping_awb_no)
            && !$isArrangedViaApp;
    }

    public function getShippingLogisticsStatusAttribute(): string
    {
        return strtoupper((string) (data_get($this->raw_json, 'package_list.0.logistics_status')
            ?? data_get($this->raw_json, 'logistics_status', '')));
    }

    public function getShippingPendingAttribute(): bool
    {
        $rawOrderStatus = strtoupper((string) data_get($this->raw_json, 'order_status'));

        // Shopee INVOICE_PENDING selalu masuk Tertunda, termasuk saat payload
        // masih membawa logistics_status lama.
        if ($this->order_status === 'INVOICE_PENDING' || $rawOrderStatus === 'INVOICE_PENDING') {
            return true;
        }

        $logisticsStatus = $this->shipping_logistics_status;

        if (! in_array($this->order_status, ['PENDING', 'READY_TO_SHIP', 'MATCHED'], true)
            || $logisticsStatus === 'LOGISTICS_READY') {
            return false;
        }

        // Hanya package dengan LOGISTICS_READY yang boleh masuk Bisa Proses.
        // READY_TO_SHIP/MATCHED yang belum siap di platform tetap Tertunda.
        if ($this->order_status === 'PENDING' || $rawOrderStatus === 'PENDING') {
            return true;
        }

        return in_array($logisticsStatus, ['LOGISTICS_NOT_START', 'LOGISTICS_NOT_READY'], true);
    }

    /**
     * Status yang berarti order batal dan tidak boleh dihitung sebagai
     * pembelian pelanggan atau repeat order.
     */
    public function isCancelledOrder(): bool
    {
        $orderStatus = strtoupper(trim((string) $this->order_status));
        $legacyStatus = strtolower(trim((string) $this->status));

        return in_array($orderStatus, [
            'CANCELLED',
            'CANCELED',
            'IN_CANCEL',
            'CANCELLED_BEFORE_SHIPPING',
        ], true) || in_array($legacyStatus, [
            'cancelled',
            'canceled',
            'in_cancel',
            'cancelled_before_shipping',
        ], true);
    }

    /** Filter sebelum pagination; COALESCE menjaga order tanpa payload tetap bisa diproses. */
    public function scopeShippingPending(Builder $query, bool $pending = true): Builder
    {
        $grammar = $query->getQuery()->getGrammar();
        $packageStatus = $grammar->wrap('raw_json->package_list[0]->logistics_status');
        $rootStatus = $grammar->wrap('raw_json->logistics_status');
        $rawOrderStatus = $grammar->wrap('raw_json->order_status');
        $logistics = "UPPER(COALESCE({$packageStatus}, {$rootStatus}, ''))";

        $condition = function (Builder $q) use ($logistics, $rawOrderStatus) {
            $q->whereIn('order_status', ['PENDING', 'INVOICE_PENDING', 'READY_TO_SHIP', 'MATCHED'])
                ->where(function (Builder $q) use ($logistics, $rawOrderStatus) {
                    $q->where('order_status', 'INVOICE_PENDING')
                        ->orWhereRaw("UPPER(COALESCE({$rawOrderStatus}, '')) = ?", ['INVOICE_PENDING'])
                        ->orWhere(function (Builder $q) use ($logistics) {
                            $q->whereIn('order_status', ['READY_TO_SHIP', 'MATCHED'])
                                ->whereRaw("{$logistics} IN (?, ?)", ['LOGISTICS_NOT_START', 'LOGISTICS_NOT_READY']);
                        })
                        ->orWhere(function (Builder $q) use ($logistics, $rawOrderStatus) {
                            $q->where(function (Builder $q) use ($rawOrderStatus) {
                                $q->where('order_status', 'PENDING')
                                    ->orWhereRaw("UPPER(COALESCE({$rawOrderStatus}, '')) = ?", ['PENDING']);
                            })->whereRaw("{$logistics} != ?", ['LOGISTICS_READY']);
                        });
                });
        };

        return $pending ? $query->where($condition) : $query->whereNot($condition);
    }
}
