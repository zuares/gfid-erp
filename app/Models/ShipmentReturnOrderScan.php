<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShipmentReturnOrderScan extends Model
{
    use HasFactory;

    public const EMPTY_ITEM_REASONS = [
        'hilang' => 'Barang hilang',
        'rusak' => 'Barang rusak',
        'item_lain' => 'Item lain',
        'lainnya' => 'Lainnya',
    ];

    protected $fillable = [
        'shipment_return_id',
        'order_number',
        'scanned_at',
        'matched_order_id',
        'match_status',
        'source',
        'raw_payload',
        'matched_at',
        'matched_by',
    ];

    protected $casts = [
        'raw_payload' => 'array',
        'matched_at' => 'datetime',
        'scanned_at' => 'datetime',
    ];

    public function shipmentReturn()
    {
        return $this->belongsTo(ShipmentReturn::class);
    }

    public function items()
    {
        return $this->hasMany(ShipmentReturnOrderScanItem::class, 'shipment_return_order_scan_id');
    }

    public function matcher()
    {
        return $this->belongsTo(User::class, 'matched_by');
    }
}
