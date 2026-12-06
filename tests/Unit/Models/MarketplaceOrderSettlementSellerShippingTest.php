<?php

namespace Tests\Unit\Models;

use App\Models\MarketplaceOrderSettlement;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MarketplaceOrderSettlementSellerShippingTest extends TestCase
{
    #[DataProvider('shippingAmounts')]
    public function test_tiktok_seller_shipping_uses_the_signed_settlement_amount_once(
        array $shippingRaw,
        ?float $storedAmount,
        float $expectedDeduction,
    ): void {
        $settlement = new MarketplaceOrderSettlement([
            'commission_fee' => 5000,
            'shipping_cost_amount' => $storedAmount,
            'actual_shipping_fee' => 50000,
            'shipping_fee_subsidy' => 50000,
            'final_income' => 92780,
            'raw_json' => array_merge([
                'source' => 'tiktok_finance_202501_statement_transactions',
                'fee_and_tax_amount' => '-5000',
                'tiktok_shipping_breakdown' => [
                    'actual_shipping_fee_amount' => 50000,
                    'shipping_fee_discount_amount' => 50000,
                    'shipping_fee_customer' => 70000,
                ],
            ], $shippingRaw),
        ]);

        $breakdown = $settlement->marketplaceFeeBreakdown();
        $shippingRows = array_values(array_filter($breakdown,
            fn (array $row): bool => ($row['source'] ?? null) === 'shipping_cost_amount',
        ));

        $this->assertCount($expectedDeduction > 0 ? 1 : 0, $shippingRows);
        if ($expectedDeduction > 0) {
            $this->assertSame('Ongkir Ditanggung Penjual', $shippingRows[0]['label']);
            $this->assertSame('seller', $shippingRows[0]['category']);
            $this->assertSame($expectedDeduction, $shippingRows[0]['amount']);
        }
        $this->assertSame(5000 + $expectedDeduction, $settlement->totalDeductions());
        $this->assertSame(92780.0, (float) $settlement->final_income);
    }

    public static function shippingAmounts(): array
    {
        return [
            'raw and column counted once' => [['shipping_cost_amount' => '-2220'], -2220, 2220.0],
            'legacy raw without column' => [['shipping_cost_amount' => '-2220'], null, 2220.0],
            'column fallback' => [[], -2220, 2220.0],
            'null raw fallback' => [['shipping_cost_amount' => null], -2220, 2220.0],
            'empty raw fallback' => [['shipping_cost_amount' => ''], -2220, 2220.0],
            'explicit zero overrides stale column' => [['shipping_cost_amount' => '0'], -2220, 0.0],
            'credit is not a deduction' => [['shipping_cost_amount' => '2220'], 2220, 0.0],
            'missing net cost is not inferred from logistics' => [[], null, 0.0],
        ];
    }

    public function test_shopee_logistics_remain_separate_from_seller_deductions(): void
    {
        $settlement = new MarketplaceOrderSettlement([
            'commission_fee' => 5000,
            'shipping_cost_amount' => -2220,
            'actual_shipping_fee' => 50000,
            'raw_json' => ['source' => 'shopee', 'shipping_cost_amount' => -2220],
        ]);

        $this->assertSame(5000.0, $settlement->totalDeductions());
    }
}
