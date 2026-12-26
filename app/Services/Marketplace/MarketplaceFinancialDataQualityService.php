<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceOrderSettlement;
use App\Services\MarketplaceIssueService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MarketplaceFinancialDataQualityService
{
    public function __construct(
        private readonly ?MarketplaceIssueService $issueService = null,
    ) {}

    public const SETTLEMENT_UNKNOWN = 'unknown';

    public const SETTLEMENT_INCOMPLETE = 'incomplete';

    public const SETTLEMENT_COMPLETE = 'complete';

    public const ORDER_UNKNOWN = 'unknown';

    public const ORDER_INCOMPLETE = 'incomplete';

    public const ORDER_READY = 'ready';

    public const ORDER_NOT_APPLICABLE = 'not_applicable';

    public const NON_APPLICABLE_ORDER_STATUSES = ['CANCELLED', 'BATAL', 'IN_CANCEL'];

    // Final income/settlement hanya dianggap sebagai fakta finansial setelah
    // order COMPLETED. Status fulfillment sebelumnya belum memiliki payout
    // final yang wajib masuk laporan keuangan.
    public const FINANCIAL_ELIGIBLE_ORDER_STATUSES = ['COMPLETED'];

    // Field belum tersedia pada sebagian response Shopee lama. Nilainya tetap
    // disimpan 0, tetapi tidak boleh membuat seluruh settlement dianggap invalid.
    private const NON_BLOCKING_MISSING_FIELDS = [
        'affiliate_fee',
        'shipping_insurance_fee',
    ];

    /**
     * Field aliases required before a settlement can be used as a financial fact.
     * Missing is intentionally different from a value of zero.
     */
    private const REQUIRED_FIELD_ALIASES = [
        'buyer_payment_amount' => [
            'buyer_total_amount',
            'buyer_paid_amount',
            'buyer_payment_amount',
            'order_selling_price',
        ],
        'commission_fee' => ['commission_fee'],
        'service_fee' => ['service_fee'],
        'transaction_fee' => [
            'seller_transaction_fee',
            'seller_order_processing_fee',
            'transaction_fee',
        ],
        'affiliate_fee' => [
            'affiliate_fee',
            'affiliate_commission_fee',
            'affiliate_commission',
            'seller_affiliate_fee',
        ],
        'seller_voucher' => [
            'voucher_from_seller',
            'seller_voucher_rebate',
            'seller_voucher',
        ],
        'seller_coin_cash_back' => [
            'seller_coin_cash_back',
            'seller_absorbed_coin_discount',
        ],
        'actual_shipping_fee' => [
            'actual_shipping_fee',
            'estimated_shipping_fee',
        ],
        'shipping_fee_subsidy' => [
            'shopee_shipping_rebate',
            'shipping_fee_rebate',
        ],
        'reverse_shipping_fee' => ['reverse_shipping_fee'],
        'shipping_insurance_fee' => [
            'shipping_insurance_fee',
            'shipping_insurance',
            'insurance_fee',
            'premi',
            'delivery_seller_protection_fee_premium_amount',
            'shipping_seller_protection_fee_amount',
        ],
        'activity_fee' => [
            'order_ams_commission_fee',
            'ams_commission_fee',
            'activity_fee',
        ],
        'drc_adjustable_refund' => [
            'drc_adjustable_refund',
            'seller_return_refund_amount',
        ],
        'escrow_tax' => ['escrow_tax'],
        'final_income' => ['final_income', 'escrow_amount'],
    ];

    /**
     * Assess raw settlement data without mutating it.
     *
     * @return array{status:string, missing_fields:array<int,string>, invalid_fields:array<int,string>, flags:array<string,mixed>}
     */
    public function assessSettlement(?array $raw): array
    {
        $raw = is_array($raw) ? $raw : [];

        // TikTok Finance API memiliki kontrak payload sendiri. Jangan
        // memaksakan field alias Shopee/legacy ke response TikTok karena hal
        // itu membuat statement yang valid terbaca sebagai incomplete.
        if ($this->isTikTokFinancePayload($raw)) {
            return $this->assessTikTokSettlement($raw);
        }

        $payload = is_array($raw['income'] ?? null) ? $raw['income'] : $raw;
        $missing = [];
        $invalid = [];

        foreach (self::REQUIRED_FIELD_ALIASES as $field => $aliases) {
            $hasValue = false;
            $valid = false;
            foreach ($aliases as $alias) {
                if (! array_key_exists($alias, $payload) || $payload[$alias] === null || $payload[$alias] === '') {
                    continue;
                }

                $hasValue = true;
                if ($this->isNumericValue($payload[$alias])) {
                    $valid = true;
                    break;
                }
            }

            if ($valid) {
                continue;
            }

            if ($hasValue) {
                $invalid[] = $field;
            } else {
                $missing[] = $field;
            }
        }

        $blockingMissing = array_values(array_unique(array_merge(
            array_diff($missing, self::NON_BLOCKING_MISSING_FIELDS),
            $invalid,
        )));

        return [
            'status' => empty($blockingMissing) ? self::SETTLEMENT_COMPLETE : self::SETTLEMENT_INCOMPLETE,
            'missing_fields' => $missing,
            'invalid_fields' => $invalid,
            'flags' => [
                'source' => 'settlement_raw_json',
                'missing_financial_fields' => $missing,
                'invalid_financial_fields' => $invalid,
                'blocking_missing_fields' => $blockingMissing,
                'has_raw_payload' => ! empty($payload),
            ],
        ];
    }

    private function isTikTokFinancePayload(array $raw): bool
    {
        $source = strtolower(trim((string) ($raw['source'] ?? '')));

        return str_starts_with($source, 'tiktok_finance_')
            || array_key_exists('sku_transactions', $raw)
            || (array_key_exists('settlement_amount', $raw) && array_key_exists('fee_and_tax_amount', $raw));
    }

    /**
     * TikTok Finance v202501 mengembalikan statement per order, bukan field
     * canonical Shopee. Statement dianggap siap untuk laporan bila nominal
     * utama valid dan TikTok mengembalikan minimal satu transaksi SKU.
     */
    private function assessTikTokSettlement(array $raw): array
    {
        $missing = [];
        $invalid = [];

        $required = [
            'buyer_payment_amount' => ['revenue_amount'],
            'commission_fee' => ['fee_and_tax_amount', 'tiktok_fee_breakdown.fee_total'],
            'final_income' => ['settlement_amount'],
        ];

        foreach ($required as $field => $aliases) {
            $hasValue = false;
            $valid = false;

            foreach ($aliases as $alias) {
                $value = data_get($raw, $alias);
                if ($value === null || $value === '') {
                    continue;
                }

                $hasValue = true;
                if ($this->isNumericValue($value)) {
                    $valid = true;
                    break;
                }
            }

            if ($valid) {
                continue;
            }

            if ($hasValue) {
                $invalid[] = $field;
            } else {
                $missing[] = $field;
            }
        }

        $skuTransactions = $raw['sku_transactions'] ?? null;
        $hasStatementTransactions = is_array($skuTransactions) && $skuTransactions !== [];
        // Statement-level sync stores one authoritative transaction row and
        // deliberately does not pretend it is SKU detail. It is still a
        // valid final statement for settlement quality purposes.
        $hasStatementTransactions = $hasStatementTransactions
            || filled(data_get($raw, 'tiktok_statement.statement_id'));
        if (! $hasStatementTransactions) {
            $missing[] = 'settlement_statement';
        }

        $blockingMissing = array_values(array_unique($missing));
        $blockingInvalid = array_values(array_unique($invalid));
        $source = (string) ($raw['source'] ?? 'tiktok_finance');

        return [
            'status' => $blockingMissing === [] && $blockingInvalid === []
                ? self::SETTLEMENT_COMPLETE
                : self::SETTLEMENT_INCOMPLETE,
            'missing_fields' => $missing,
            'invalid_fields' => $invalid,
            'flags' => [
                'source' => $source,
                'assessment_source' => 'tiktok_finance_payload',
                'missing_financial_fields' => $missing,
                'invalid_financial_fields' => $invalid,
                'blocking_missing_fields' => array_values(array_unique(array_merge($blockingMissing, $blockingInvalid))),
                'has_raw_payload' => ! empty($raw),
                'has_statement_transactions' => $hasStatementTransactions,
            ],
        ];
    }

    private function isNumericValue(mixed $value): bool
    {
        if (is_bool($value) || (! is_int($value) && ! is_float($value) && ! is_string($value))) {
            return false;
        }

        if (is_float($value) && ! is_finite($value)) {
            return false;
        }

        return is_numeric(is_string($value) ? trim($value) : $value);
    }

    public function refreshSettlement(MarketplaceOrderSettlement $settlement): array
    {
        $assessment = $this->assessSettlement($settlement->raw_json);
        $reconciliation = data_get($settlement->data_quality_flags, 'income_import_reconciliation');
        if (is_array($reconciliation)) {
            // Quality refreshes must retain the independent import comparison.
            if (is_numeric($reconciliation['imported_net_payout'] ?? null)) {
                $net = $settlement->final_income;
                $difference = is_numeric($net) ? round((float) $reconciliation['imported_net_payout'] - (float) $net, 2) : null;
                $reconciliation['existing_net_payout'] = $net === null ? null : (float) $net;
                $reconciliation['difference'] = $difference;
                $reconciliation['status'] = $difference !== null && abs($difference) < 0.01 ? 'matched' : 'mismatch';
            }
            $assessment['flags']['income_import_reconciliation'] = $reconciliation;
        }

        if (! $settlement->order_id || ! $settlement->store_id) {
            $assessment['status'] = self::SETTLEMENT_INCOMPLETE;
            $assessment['flags']['reason'] = 'missing_order_or_store_link';
        }

        $settlement->forceFill([
            'data_status' => $assessment['status'],
            'data_quality_flags' => $assessment['flags'],
            'data_checked_at' => now(),
        ])->saveQuietly();

        return $assessment;
    }

    public function refreshOrder(MarketplaceOrder $order): array
    {
        $order->loadMissing(['settlement', 'items', 'legacyItems', 'store.channel']);

        // API snapshots from older sync paths can contain item_list while the
        // normalized order-item rows were never persisted. Recreate those
        // rows before evaluating HPP/mapping so the report and mapping screen
        // use the same source of truth.
        if ($order->allItems()->isEmpty()) {
            $this->hydrateItemsFromRawSnapshot($order);
        }

        if ($order->settlement) {
            $this->refreshSettlement($order->settlement);
        }

        $assessment = $this->assessOrder($order);

        return $this->saveOrderQuality($order, $assessment['status'], $assessment['reason']);
    }

    /**
     * Evaluate an order without writing anything. Useful for audit/dry-run.
     *
     * @return array{status:string, reason:?string}
     */
    public function assessOrder(MarketplaceOrder $order): array
    {
        $order->loadMissing(['settlement']);

        if (in_array(strtoupper((string) $order->order_status), self::NON_APPLICABLE_ORDER_STATUSES, true)) {
            return ['status' => self::ORDER_NOT_APPLICABLE, 'reason' => null];
        }

        if (! in_array(strtoupper((string) $order->order_status), self::FINANCIAL_ELIGIBLE_ORDER_STATUSES, true)) {
            if ($this->isBookingStub($order)) {
                return ['status' => self::ORDER_NOT_APPLICABLE, 'reason' => 'booking_stub_without_sale'];
            }

            return ['status' => self::ORDER_NOT_APPLICABLE, 'reason' => null];
        }

        $settlement = $order->settlement;
        if ($settlement && (
            ! $order->store_id
            || ! $settlement->order_id
            || ! $settlement->store_id
            || (int) $settlement->order_id !== (int) $order->id
            || (int) $settlement->store_id !== (int) $order->store_id
        )) {
            return ['status' => self::ORDER_INCOMPLETE, 'reason' => 'settlement_link_incomplete'];
        }

        if ($this->isBookingStub($order)) {
            return ['status' => self::ORDER_NOT_APPLICABLE, 'reason' => 'booking_stub_without_sale'];
        }

        if (! $settlement) {
            return ['status' => self::ORDER_INCOMPLETE, 'reason' => 'settlement_missing'];
        }

        $settlementAssessment = $this->assessSettlement($settlement->raw_json);
        if ($settlementAssessment['status'] !== self::SETTLEMENT_COMPLETE) {
            return ['status' => self::ORDER_INCOMPLETE, 'reason' => 'settlement_data_incomplete'];
        }

        $items = $order->allItems();
        if ($items->isEmpty()) {
            if ($this->rawItemList($order) !== []) {
                return ['status' => self::ORDER_INCOMPLETE, 'reason' => 'item_mapping_or_hpp_incomplete'];
            }

            return ['status' => self::ORDER_INCOMPLETE, 'reason' => 'order_items_missing'];
        }

        $badItem = $items->first(function (MarketplaceOrderItem $item) {
            return ($item->data_status ?? null) !== 'valid'
                || (float) ($item->hpp_snapshot ?? 0) <= 0;
        });

        if ($badItem) {
            return ['status' => self::ORDER_INCOMPLETE, 'reason' => 'item_mapping_or_hpp_incomplete'];
        }

        return ['status' => self::ORDER_READY, 'reason' => null];
    }

    private function isBookingStub(MarketplaceOrder $order): bool
    {
        if ((float) ($order->total_amount ?? 0) !== 0.0
            || (float) ($order->total_paid_customer ?? 0) !== 0.0
            || (float) ($order->subtotal_items ?? 0) !== 0.0) {
            return false;
        }

        $bookingSn = trim((string) ($order->booking_sn ?: $order->channel_order_id));
        if ($bookingSn === '' || ! $order->store_id) {
            return false;
        }

        if ($order->settlement
            && (filled($order->settlement->settlement_time)
                || abs((float) ($order->settlement->final_income ?? 0)) > 0)) {
            return false;
        }

        return DB::table('marketplace_bookings')
            ->where('store_id', $order->store_id)
            ->where('booking_sn', $bookingSn)
            ->whereNull('order_sn')
            ->exists();
    }

    private function hydrateItemsFromRawSnapshot(MarketplaceOrder $order): Collection
    {
        $rawItems = $this->rawItemList($order);
        if ($rawItems === []) {
            return $order->allItems();
        }

        $issueService = $this->issueService ?: app(MarketplaceIssueService::class);
        $channelCode = $order->store?->channel?->code;

        foreach ($rawItems as $lineNo => $item) {
            $externalItemId = filled($item['item_id'] ?? null) ? (string) $item['item_id'] : null;
            $externalModelId = filled($item['model_id'] ?? null) ? (string) $item['model_id'] : null;
            $modelSku = $item['model_sku'] ?? null;
            $itemSku = $item['item_sku'] ?? null;
            $itemName = $item['item_name'] ?? null;
            $variantName = $item['model_name'] ?? $item['variant_name'] ?? null;
            $mapping = $issueService->buildMappingAttributes(
                modelSku: $modelSku,
                itemSku: $itemSku,
                externalSku: $item['external_sku'] ?? null,
                channelCode: $channelCode,
                itemName: $itemName,
                variantName: $variantName,
            );
            $qty = max(1, (int) ($item['model_quantity_purchased'] ?? $item['quantity_purchased'] ?? $item['quantity'] ?? 1));
            $originalPrice = (float) ($item['model_original_price'] ?? $item['original_price'] ?? $item['price'] ?? 0);
            $discountedPrice = (float) ($item['model_discounted_price'] ?? $item['discounted_price'] ?? $originalPrice);

            MarketplaceOrderItem::updateOrCreate(
                [
                    'marketplace_order_id' => $order->id,
                    'external_item_id' => $externalItemId,
                    'external_model_id' => $externalModelId,
                    'line_no' => $lineNo + 1,
                ],
                array_merge([
                    'order_id' => $order->id,
                    'item_name' => $itemName ?: '-',
                    'item_sku' => $itemSku,
                    'model_sku' => $modelSku,
                    'variant_name' => $variantName,
                    'qty' => $qty,
                    'price' => $originalPrice,
                    'price_after_discount' => $discountedPrice,
                    'line_gross_amount' => $originalPrice * $qty,
                    'line_net_amount' => $discountedPrice * $qty,
                    'image_url' => data_get($item, 'image_info.image_url'),
                    'raw_json' => null,
                ], $mapping),
            );
        }

        $order->load(['items', 'legacyItems']);

        return $order->allItems();
    }

    private function rawItemList(MarketplaceOrder $order): array
    {
        $raw = is_array($order->raw_json)
            ? $order->raw_json
            : (json_decode((string) $order->raw_json, true) ?: []);
        $items = $raw['item_list']
            ?? $raw['line_items']
            ?? data_get($raw, 'response.order_list.0.item_list')
            ?? data_get($raw, 'order_list.0.item_list')
            ?? [];

        return is_array($items)
            ? array_values(array_filter($items, static fn ($item): bool => is_array($item)))
            : [];
    }

    private function saveOrderQuality(MarketplaceOrder $order, string $status, ?string $reason): array
    {
        $order->forceFill([
            'financial_data_status' => $status,
            'financial_issue_reason' => $reason,
            'financial_checked_at' => now(),
        ])->saveQuietly();

        return [
            'status' => $status,
            'reason' => $reason,
        ];
    }
}
