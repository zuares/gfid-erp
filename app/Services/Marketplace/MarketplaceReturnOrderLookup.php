<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceReturn;
use App\Models\MarketplaceOrder;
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
        $numbers = $orders->flatMap(fn ($order) => [$order->channel_order_id ?? null, $order->external_order_id ?? null, $order->shipping_awb_no ?? null])
            ->map([self::class, 'normalize'])->filter()->unique()->values();
        if ($numbers->isEmpty()) {
            return [];
        }
        $returns = MarketplaceReturn::query()->whereIn('store_id', $orders->pluck('store_id')->unique())
            ->whereIn(DB::raw('UPPER(TRIM(order_sn))'), $numbers)
            ->whereNotIn(DB::raw("UPPER(COALESCE(status, ''))"), MarketplaceReturn::INACTIVE_STATUSES)
            ->get(['store_id', 'order_sn', 'return_sn', 'tracking_number']);
        $byOrder = $returns->groupBy(fn ($return) => $return->store_id.'|'.self::normalize($return->order_sn));
        $candidates = [];
        foreach ($orders as $order) {
            foreach (array_unique([self::normalize($order->channel_order_id ?? null), self::normalize($order->external_order_id ?? null), self::normalize($order->shipping_awb_no ?? null)]) as $number) {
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
     * Resolve legacy warehouse identifiers only when they identify one order
     * across all stores. Never infer a store from a number's format.
     *
     * @return array<string, array{order_id:int, store_id:int}>
     */
    public static function uniqueOrdersForIdentifiers(iterable $identifiers): array
    {
        $numbers = collect($identifiers)->map([self::class, 'normalize'])->filter()->unique()->values();
        $candidates = [];
        foreach ($numbers->chunk(300) as $chunk) {
            $returns = MarketplaceReturn::query()
                ->whereNotIn(DB::raw("UPPER(COALESCE(status, ''))"), MarketplaceReturn::INACTIVE_STATUSES)
                ->where(function ($query) use ($chunk) {
                    $query->whereIn(DB::raw('UPPER(TRIM(return_sn))'), $chunk)
                        ->orWhereIn(DB::raw('UPPER(TRIM(tracking_number))'), $chunk);
                })->get(['store_id', 'order_sn', 'return_sn', 'tracking_number']);
            $orderNumbers = $chunk->merge($returns->pluck('order_sn')->map([self::class, 'normalize']))->unique();
            $orders = \App\Models\MarketplaceOrder::query()
                ->where(function ($query) use ($orderNumbers) {
                    $query->whereIn(DB::raw('UPPER(TRIM(channel_order_id))'), $orderNumbers)
                        ->orWhereIn(DB::raw('UPPER(TRIM(external_order_id))'), $orderNumbers)
                        ->orWhereIn(DB::raw('UPPER(TRIM(shipping_awb_no))'), $orderNumbers);
                })->get(['id', 'store_id', 'channel_order_id', 'external_order_id', 'shipping_awb_no']);
            $aliases = self::aliasesForOrders($orders);
            $wanted = array_fill_keys($chunk->all(), true);
            $stores = $orders->keyBy('id');
            foreach ($aliases as $key => $orderId) {
                [, $number] = explode('|', $key, 2);
                if (isset($wanted[$number])) {
                    $candidates[$number][$orderId] = (int) $stores[$orderId]->store_id;
                }
            }
            // aliasesForOrders omits ambiguous aliases within a store. Include
            // their candidates too, so an alias cannot appear uniquely resolved
            // merely because another store also uses it.
            foreach ($orders as $order) {
                foreach (array_unique([self::normalize($order->channel_order_id), self::normalize($order->external_order_id), self::normalize($order->shipping_awb_no)]) as $number) {
                    if (isset($wanted[$number])) {
                        $candidates[$number][$order->id] = (int) $order->store_id;
                    }
                }
                foreach ($returns as $return) {
                    if ((int) $return->store_id !== (int) $order->store_id
                        || ! in_array(self::normalize($return->order_sn), [self::normalize($order->channel_order_id), self::normalize($order->external_order_id)], true)) {
                        continue;
                    }
                    foreach ([$return->return_sn, $return->tracking_number] as $alias) {
                        $number = self::normalize($alias);
                        if (isset($wanted[$number])) {
                            $candidates[$number][$order->id] = (int) $order->store_id;
                        }
                    }
                }
            }
        }
        $result = [];
        foreach ($candidates as $number => $orders) {
            if (count($orders) === 1) {
                $result[$number] = ['order_id' => (int) array_key_first($orders), 'store_id' => reset($orders)];
            }
        }
        return $result;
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
            ->whereNotIn(DB::raw("UPPER(COALESCE(status, ''))"), MarketplaceReturn::INACTIVE_STATUSES)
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
                    ->orWhereIn(DB::raw('UPPER(TRIM(external_order_id))'), $orderNumbers)
                    ->orWhereIn(DB::raw('UPPER(TRIM(shipping_awb_no))'), $orderNumbers);
            });
        if (! $withItems) {
            $query->withoutEagerLoads()->select(['id', 'store_id', 'channel_order_id', 'external_order_id', 'shipping_awb_no']);
        }

        $orders = $query->get();
        $byStoreAndNumber = [];
        $matches = [];
        $requested = array_fill_keys($numbers->all(), true);
        foreach ($orders as $order) {
            foreach (array_unique([$order->channel_order_id, $order->external_order_id, $order->shipping_awb_no]) as $number) {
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

    /** Return identifiers associated with one matched marketplace order. */
    public function returnIdentifiersForOrder(MarketplaceOrder $order): array
    {
        $orderNumbers = collect([$order->channel_order_id, $order->external_order_id])
            ->map([self::class, 'normalize'])->filter()->unique()->values();
        if ($orderNumbers->isEmpty()) {
            return [];
        }

        return MarketplaceReturn::query()
            ->where('store_id', $order->store_id)
            ->whereIn(DB::raw('UPPER(TRIM(order_sn))'), $orderNumbers)
            ->whereNotIn(DB::raw("UPPER(COALESCE(status, ''))"), MarketplaceReturn::INACTIVE_STATUSES)
            ->get(['return_sn', 'tracking_number'])
            ->flatMap(fn ($return) => [$return->return_sn, $return->tracking_number])
            ->merge([$order->shipping_awb_no])
            ->map([self::class, 'normalize'])->filter()->unique()->values()->all();
    }
}
