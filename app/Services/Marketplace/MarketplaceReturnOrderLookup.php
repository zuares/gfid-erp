<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceReturn;
use Illuminate\Support\Facades\DB;

class MarketplaceReturnOrderLookup
{
    public function __construct(private MarketplaceReturnReviewQuery $reviewQuery) {}

    public static function normalize($value): string
    {
        return mb_strtoupper(trim((string) $value));
    }

    /** Build store-scoped aliases for batch receipt and profit matching. */
    public static function aliasesForOrders(iterable $orders): array
    {
        $orders = collect($orders);
        $numbers = $orders->flatMap(fn ($order) => [$order->channel_order_id ?? null, $order->external_order_id ?? null])
            ->map([self::class, 'normalize'])->filter()->unique()->values();
        if ($numbers->isEmpty()) {
            return [];
        }
        $returns = MarketplaceReturn::query()->whereIn('store_id', $orders->pluck('store_id')->unique())
            ->whereIn(DB::raw('UPPER(TRIM(order_sn))'), $numbers)
            ->whereRaw("UPPER(COALESCE(status, '')) NOT IN ('CANCELLED', 'CANCELED', 'REJECTED')")
            ->get(['store_id', 'order_sn', 'return_sn', 'tracking_number']);
        $byOrder = $returns->groupBy(fn ($return) => $return->store_id.'|'.self::normalize($return->order_sn));
        $candidates = [];
        foreach ($orders as $order) {
            foreach (array_unique([self::normalize($order->channel_order_id ?? null), self::normalize($order->external_order_id ?? null)]) as $number) {
                if ($number === '') {
                    continue;
                }
                $key = $order->store_id.'|'.$number;
                $candidates[$key][$order->id] = true;
                foreach ($byOrder->get($key, []) as $return) {
                    foreach ([$return->return_sn, $return->tracking_number] as $alias) {
                        $alias = self::normalize($alias);
                        if ($alias !== '') {
                            $candidates[$order->store_id.'|'.$alias][$order->id] = true;
                        }
                    }
                }
            }
        }
        $aliases = [];
        foreach ($candidates as $key => $ids) {
            if (count($ids) === 1) {
                $aliases[$key] = (int) array_key_first($ids);
            }
        }
        return $aliases;
    }

    public static function aliasNumbers(array $aliases): array
    {
        return array_values(array_unique(array_map(fn ($key) => explode('|', $key, 2)[1], array_keys($aliases))));
    }

    /**
     * Resolve order numbers, return numbers and return tracking numbers to
     * review-eligible orders. Keep all matches so callers can detect ambiguity.
     */
    public function find(iterable $identifiers, ?int $storeId = null, bool $withItems = false): array
    {
        $numbers = collect($identifiers)->map([self::class, 'normalize'])
            ->filter(fn ($number) => $number !== '' && $number !== 'MANUAL')->unique()->values();
        if ($numbers->isEmpty()) {
            return [];
        }

        $returns = MarketplaceReturn::query()
            ->when($storeId, fn ($query) => $query->where('store_id', $storeId))
            ->whereRaw("UPPER(COALESCE(status, '')) NOT IN ('CANCELLED', 'CANCELED', 'REJECTED')")
            ->where(function ($query) use ($numbers) {
                $query->whereIn(DB::raw('UPPER(TRIM(return_sn))'), $numbers)
                    ->orWhereIn(DB::raw('UPPER(TRIM(tracking_number))'), $numbers);
            })->get(['store_id', 'order_sn', 'return_sn', 'tracking_number']);

        $orderNumbers = $numbers->merge($returns->pluck('order_sn')->map([self::class, 'normalize']))
            ->filter()->unique()->values();
        $query = $this->reviewQuery->query()
            ->when($storeId, fn ($query) => $query->where('store_id', $storeId))
            ->where(function ($query) use ($orderNumbers) {
                $query->whereIn(DB::raw('UPPER(TRIM(channel_order_id))'), $orderNumbers)
                    ->orWhereIn(DB::raw('UPPER(TRIM(external_order_id))'), $orderNumbers);
            });
        if (! $withItems) {
            $query->withoutEagerLoads()->select(['id', 'store_id', 'channel_order_id', 'external_order_id']);
        }

        $orders = $query->get();
        $byStoreAndNumber = [];
        $matches = [];
        $requested = array_fill_keys($numbers->all(), true);
        foreach ($orders as $order) {
            foreach (array_unique([$order->channel_order_id, $order->external_order_id]) as $number) {
                $number = self::normalize($number);
                $byStoreAndNumber[$order->store_id.'|'.$number][$order->id] = $order;
                if (isset($requested[$number])) {
                    $matches[$number][$order->id] = $order;
                }
            }
        }
        foreach ($returns as $return) {
            $orders = $byStoreAndNumber[$return->store_id.'|'.self::normalize($return->order_sn)] ?? [];
            foreach ([$return->return_sn, $return->tracking_number] as $identifier) {
                $identifier = self::normalize($identifier);
                if (! isset($requested[$identifier])) {
                    continue;
                }
                foreach ($orders as $order) {
                    $matches[$identifier][$order->id] = $order;
                }
            }
        }

        return $matches;
    }
}
