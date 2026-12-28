<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderPickup extends Model
{
    public const DRAFT = 'draft';

    public const IN_TRANSIT = 'in_transit';

    public const HANDED_OVER = 'handed_over';

    protected $fillable = [
        'code', 'carrier_name', 'handoff_mode', 'employee_id', 'status', 'notes',
        'created_by', 'dispatched_at', 'dispatched_by', 'handed_over_at',
        'handed_over_by', 'receiver_name', 'received_count', 'handover_note', 'proof_path',
    ];

    protected $casts = [
        'dispatched_at' => 'datetime',
        'handed_over_at' => 'datetime',
    ];

    public function packages(): HasMany
    {
        return $this->hasMany(OrderPickupPackage::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function dispatcher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }

    public function handoverUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handed_over_by');
    }
}
