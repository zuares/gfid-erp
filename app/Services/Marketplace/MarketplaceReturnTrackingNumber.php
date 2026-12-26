<?php

namespace App\Services\Marketplace;

class MarketplaceReturnTrackingNumber
{
    public static function fromPayload(array $payload): ?string
    {
        foreach ([
            'tracking_number', 'return_tracking_number', 'return_shipping_tracking_number',
            'reverse_tracking_number', 'return.tracking_number', 'reverse_logistics.tracking_number',
            'tracking_info.tracking_number',
        ] as $path) {
            $value = data_get($payload, $path);
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }
        return null;
    }
}
