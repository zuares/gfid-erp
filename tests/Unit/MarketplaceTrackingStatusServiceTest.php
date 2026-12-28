<?php

namespace Tests\Unit;

use App\Services\Marketplace\MarketplaceTrackingStatusService;
use PHPUnit\Framework\TestCase;

class MarketplaceTrackingStatusServiceTest extends TestCase
{
    public function test_tiktok_terminal_failure_is_detected_from_descending_tracking_events(): void
    {
        $state = (new MarketplaceTrackingStatusService)->summarize([
            ['action_code' => 80101, 'description' => 'Your package has been returned to the seller.', 'update_time_millis' => 1798085924000],
            ['action_code' => 41901, 'description' => 'This package can no longer be delivered and will be returned to the seller.', 'update_time_millis' => 1798000000000],
            ['action_code' => 40801, 'description' => 'An attempt to deliver your package failed. Our carrier will try again.', 'update_time_millis' => 1797900000000],
        ]);

        $this->assertTrue($state['failed']);
        $this->assertSame('LOGISTICS_DELIVERY_FAILED', $state['status']);
    }

    public function test_temporary_failed_attempt_does_not_mark_delivery_failed(): void
    {
        $state = (new MarketplaceTrackingStatusService)->summarize([
            ['action_code' => 40801, 'description' => 'An attempt to deliver your package failed. Our carrier will try again.', 'update_time_millis' => 1797900000000],
        ]);

        $this->assertFalse($state['failed']);
    }
}
