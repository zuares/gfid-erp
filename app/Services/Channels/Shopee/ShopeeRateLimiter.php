<?php

namespace App\Services\Channels\Shopee;

use App\Models\Store;
use Illuminate\Support\Facades\Cache;

/**
 * Shared cooldown identity for every Shopee request path.
 *
 * The provider quota is scoped to shop_id, not to this application's local
 * store row. Keeping the key here prevents Ads, orders, chat, and refresh-token
 * flows from maintaining separate cooldowns for the same shop.
 */
final class ShopeeRateLimiter
{
    public static function shopId(Store $store): string
    {
        return trim((string) $store->credential('shop_id', $store->external_shop_id)) ?: (string) $store->id;
    }

    public static function cooldownKey(Store $store): string
    {
        return 'shopee:cooldown:' . self::shopId($store);
    }

    public static function remaining(Store $store): int
    {
        return max(0, (int) Cache::get(self::cooldownKey($store), 0) - time());
    }

    public static function setCooldown(Store $store, int $seconds): int
    {
        $seconds = max(1, $seconds);
        Cache::put(self::cooldownKey($store), time() + $seconds, $seconds + 5);

        return $seconds;
    }
}
