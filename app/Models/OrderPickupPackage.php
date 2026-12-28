<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderPickupPackage extends Model
{
    protected $fillable = [
        'order_pickup_id', 'shipment_order_scan_id', 'package_code', 'order_no',
        'shipment_code', 'store_name', 'carrier_name', 'marketplace_status', 'status',
        'exception_reason', 'scanned_at', 'scanned_by',
    ];

    protected $casts = ['scanned_at' => 'datetime'];

    public function pickup(): BelongsTo
    {
        return $this->belongsTo(OrderPickup::class, 'order_pickup_id');
    }

    public function shipmentOrderScan(): BelongsTo
    {
        return $this->belongsTo(ShipmentOrderScan::class);
    }

    public function scanner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by');
    }
}
