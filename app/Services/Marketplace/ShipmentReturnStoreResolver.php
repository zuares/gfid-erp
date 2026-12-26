<?php

namespace App\Services\Marketplace;

use App\Models\ShipmentReturn;
use App\Models\Store;
use Illuminate\Support\Facades\DB;

class ShipmentReturnStoreResolver
{
    public function __construct(private MarketplaceReturnOrderLookup $lookup) {}

    /** Resolve only when every recorded order points to one common store. */
    public function detect(ShipmentReturn $return): ?Store
    {
        $return->loadMissing(['orderScans', 'lines']);
        $numbers = $return->orderScans->pluck('order_number')
            ->merge($return->lines->pluck('remarks'))
            ->map(fn ($number) => mb_strtoupper(trim((string) $number)))
            ->filter(fn ($number) => $number !== '' && $number !== 'MANUAL')
            ->unique()->values();
        if ($numbers->isEmpty()) {
            return null;
        }

        $matches = $this->lookup->find($numbers);
        $common = null;
        foreach ($numbers as $number) {
            $candidates = array_values(array_unique(array_map(
                fn ($order) => (int) $order->store_id,
                $matches[$number] ?? []
            )));
            $common = $common === null ? $candidates : array_values(array_intersect($common, $candidates));
            if (! $common) {
                return null;
            }
        }

        return count($common) === 1 ? Store::find($common[0]) : null;
    }

    /** Save an unambiguous store on drafts without replacing a selected store. */
    public function assign(ShipmentReturn $return): ?Store
    {
        return DB::transaction(function () use ($return) {
            $locked = ShipmentReturn::query()->lockForUpdate()->findOrFail($return->id);
            if ($locked->store_id) {
                return $locked->store;
            }
            if ($locked->status !== 'draft') {
                return null;
            }
            $store = $this->detect($locked);
            if ($store) {
                $locked->update(['store_id' => $store->id]);
            }
            return $store;
        });
    }
}
