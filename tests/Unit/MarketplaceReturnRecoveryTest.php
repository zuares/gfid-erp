<?php

namespace Tests\Unit;

use App\Services\Marketplace\MarketplaceReturnProfitService;
use PHPUnit\Framework\TestCase;

class MarketplaceReturnRecoveryTest extends TestCase
{
    public function test_mixed_outcome_keeps_unallocated_units_pending(): void
    {
        $item = (object) [
            'id' => 1,
            'internal_item_id' => 7,
            'qty' => 3,
            'hpp_snapshot' => 60000,
            'hpp_total_snapshot' => 180000,
        ];
        $dispositions = [7 => [
            ['qty' => 1, 'status' => 'sellable', 'unit' => null],
            ['qty' => 1, 'status' => 'damaged', 'unit' => 15000],
        ]];

        $result = (new MarketplaceReturnProfitService)->recovery([$item], $dispositions, true, 'mixed');

        $this->assertEquals(75000, $result['recovered']);
        $this->assertEquals(45000, $result['loss']);
        $this->assertEquals(60000, $result['pending']);
    }
}
