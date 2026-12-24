<?php

namespace Tests\Feature\Marketplace;

use App\Jobs\SyncTikTokFinancialTransactionsJob;
use App\Models\Channel;
use App\Models\MarketplaceTikTokFinancialTransaction;
use App\Models\Store;
use App\Models\User;
use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use App\Services\Marketplace\TikTokShop\TikTokFinancialTransactionService;
use App\Services\Marketplace\TikTokShop\TikTokWalletAdCostService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TikTokFinancialTransactionTest extends TestCase
{
    use RefreshDatabase;

    private function createStore(string $channelCode = 'tiktok'): Store
    {
        $channel = Channel::firstOrCreate(['code' => $channelCode], ['name' => 'TikTok Shop']);

        return Store::create([
            'channel_id' => $channel->id,
            'code' => strtoupper($channelCode).'-FIN-01',
            'name' => 'Toko TikTok Finance',
            'status' => 'active',
            'is_active' => true,
            'external_shop_id' => 'shop-123',
            'credentials' => [
                'app_key' => 'app-key-test',
                'app_secret' => 'app-secret-test',
                'access_token' => 'access-token-test',
                'shop_cipher' => 'shop-cipher-test',
            ],
            'token_expires_at' => now()->addHours(2),
        ]);
    }

    private function user(): User
    {
        return User::factory()->create([
            'employee_code' => 'TTFIN'.random_int(1000, 9999),
            'role' => 'admin',
        ]);
    }

    private function response(): array
    {
        return [
            'code' => 0,
            'message' => 'Success',
            'data' => [
                'next_page_token' => 'next-cursor',
                'total_count' => 3,
                'withdrawals' => [
                    [
                        'id' => 'TT-WITHDRAW-1',
                        'type' => 'WITHDRAW',
                        'amount' => '100000',
                        'currency' => 'IDR',
                        'status' => 'COMPLETED',
                        'create_time' => 1787220000,
                    ],
                    [
                        'id' => 'TT-SETTLE-1',
                        'type' => 'SETTLE',
                        'amount' => '250000',
                        'currency' => 'IDR',
                        'status' => 'SUCCESS',
                        'create_time' => 1787223600,
                    ],
                    [
                        'id' => 'TT-TRANSFER-1',
                        'type' => 'TRANSFER',
                        'amount' => '5000',
                        'currency' => 'IDR',
                        'status' => 'PROCESSING',
                        'create_time' => 1787227200,
                    ],
                ],
            ],
        ];
    }

    public function test_service_normalizes_persists_and_keeps_tiktok_cursor(): void
    {
        $store = $this->createStore();
        Http::fake([
            'https://open-api.tiktokglobalshop.com/finance/202309/withdrawals*' => Http::response($this->response(), 200),
        ]);

        $result = app(TikTokFinancialTransactionService::class)->fetchTransactions(
            $store,
            now()->subDays(3)->startOfDay(),
            now()->endOfDay(),
            ['types' => ['WITHDRAW', 'SETTLE', 'TRANSFER']],
        );

        $this->assertCount(3, $result['items']);
        $this->assertSame('Penarikan ke Bank', $result['items'][0]['transaction_type_label']);
        $this->assertSame('Seller menarik saldo settlement ke rekening atau kartu bank.', $result['items'][0]['transaction_type_description']);
        $this->assertSame('MONEY_OUT', $result['items'][0]['money_flow']);
        $this->assertSame('MONEY_IN', $result['items'][1]['money_flow']);
        $this->assertSame('UNKNOWN', $result['items'][2]['money_flow']);
        $this->assertSame('next-cursor', $result['pagination']['next_page_token']);
        $this->assertSame(250000.0, $result['summary']['total_money_in']);
        $this->assertSame(100000.0, $result['summary']['total_money_out']);
        $this->assertSame(1, $result['summary']['unknown_flow_count']);
        $this->assertDatabaseCount('marketplace_tiktok_financial_transactions', 3);
        $this->assertDatabaseHas('marketplace_tiktok_financial_transactions', [
            'store_id' => $store->id,
            'external_transaction_id' => 'TT-WITHDRAW-1',
            'transaction_type' => 'WITHDRAW',
            'money_flow' => 'MONEY_OUT',
        ]);

        Http::assertSent(function ($request): bool {
            $query = $request->data();

            return $request->method() === 'GET'
                && str_contains($request->url(), '/finance/202309/withdrawals')
                && ($query['types'] ?? null) === 'WITHDRAW,SETTLE,TRANSFER'
                && ($query['page_size'] ?? null) === 100
                && ! empty($query['sign'])
                && ! empty($query['app_key']);
        });
    }

    public function test_transaction_type_catalog_explains_account_and_statement_types(): void
    {
        $service = app(TikTokFinancialTransactionService::class);
        $store = $this->createStore();
        $catalog = collect($service->getTransactionTypes())->keyBy('code');

        $this->assertSame('Subsidi / Potongan Platform', $catalog['TRANSFER']['label']);
        $this->assertNotEmpty($catalog['TRANSFER']['description']);
        $this->assertNotEmpty($service->normalizeStatementTransactionRow([
            'id' => 'STMT-TX-PENALTY',
            'type' => 'PLATFORM_PENALTY',
            'adjustment_amount' => '-15000',
        ], $store)['transaction_type_description']);
        $this->assertSame(
            'Pembayaran Iklan dari GMV',
            $service->normalizeStatementTransactionRow([
                'id' => 'STMT-TX-ADS',
                'type' => 'GMV_PAYMENT_FOR_ADS',
                'adjustment_amount' => '-25000',
            ], $store)['transaction_type_label'],
        );
    }

    public function test_wallet_ad_cost_uses_explicit_ad_rows_and_excludes_generic_outflows(): void
    {
        $store = $this->createStore();
        $common = [
            'store_id' => $store->id,
            'currency' => 'IDR',
            'status' => 'SETTLED',
            'synced_at' => '2026-10-31 23:00:00',
        ];

        MarketplaceTikTokFinancialTransaction::create(array_merge($common, [
            'external_transaction_id' => 'GMV-ADS-1',
            'source' => 'statement_transactions',
            'transaction_type' => 'GMV_PAYMENT_FOR_ADS',
            'amount' => 25000,
            'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-10-03 10:00:00',
            'source_payload' => ['type' => 'GMV_PAYMENT_FOR_ADS'],
        ]));
        MarketplaceTikTokFinancialTransaction::create(array_merge($common, [
            'external_transaction_id' => 'AD-REFUND-1',
            'source' => 'withdrawals',
            'transaction_type' => 'AD_REFUND',
            'amount' => 3000,
            'money_flow' => 'MONEY_IN',
            'transaction_created_at' => '2026-10-03 11:00:00',
            'source_payload' => ['type' => 'AD_REFUND'],
        ]));
        MarketplaceTikTokFinancialTransaction::create(array_merge($common, [
            'external_transaction_id' => 'WITHDRAW-1',
            'source' => 'withdrawals',
            'transaction_type' => 'WITHDRAW',
            'amount' => 100000,
            'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-10-03 12:00:00',
            'source_payload' => ['type' => 'WITHDRAW'],
        ]));
        MarketplaceTikTokFinancialTransaction::create(array_merge($common, [
            'external_transaction_id' => 'PAYMENT-1',
            'source' => 'withdrawals',
            'transaction_type' => 'PAYMENT',
            'amount' => 8000,
            'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-10-04 12:00:00',
            'source_payload' => ['description' => 'TikTok Ads billing'],
        ]));

        $daily = app(TikTokWalletAdCostService::class)->daily(
            [$store->id],
            null,
            '2026-10-01',
            '2026-10-31',
        );

        $this->assertSame(-3000.0 + 25000.0, (float) $daily->get('2026-10-03'));
        $this->assertSame(8000.0, (float) $daily->get('2026-10-04'));
        $this->assertSame(30000.0, (float) $daily->sum());
    }

    public function test_cash_out_reconciliation_separates_gmv_pay_billing_and_other_outflows(): void
    {
        $store = $this->createStore();
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'GMV-PAY-1',
            'source' => 'statement_transactions',
            'transaction_type' => 'GMV_PAYMENT_FOR_ADS',
            'amount' => 12000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'status' => 'SETTLED',
            'transaction_created_at' => '2026-11-01 10:00:00',
            'source_payload' => ['type' => 'GMV_PAYMENT_FOR_ADS'],
            'synced_at' => '2026-11-01 11:00:00',
        ]);
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'BILLING-1',
            'source' => 'withdrawals',
            'transaction_type' => 'PAYMENT',
            'amount' => 8000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'status' => 'COMPLETED',
            'transaction_created_at' => '2026-11-01 12:00:00',
            'source_payload' => ['description' => 'TikTok Ads billing'],
            'synced_at' => '2026-11-01 13:00:00',
        ]);
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'OTHER-1',
            'source' => 'statement_transactions',
            'transaction_type' => 'PLATFORM_PENALTY',
            'amount' => 3000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'status' => 'SETTLED',
            'transaction_created_at' => '2026-11-01 14:00:00',
            'source_payload' => ['description' => 'Penalty'],
            'synced_at' => '2026-11-01 15:00:00',
        ]);
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'IN-1',
            'source' => 'statement_transactions',
            'transaction_type' => 'ORDER',
            'amount' => 100000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_IN',
            'status' => 'SETTLED',
            'transaction_created_at' => '2026-11-01 16:00:00',
            'source_payload' => [],
            'synced_at' => '2026-11-01 17:00:00',
        ]);

        $result = app(TikTokFinancialTransactionService::class)->cashOutReconciliation(
            $store,
            now()->setDate(2026, 11, 1)->startOfDay(),
            now()->setDate(2026, 11, 1)->endOfDay(),
        );

        $this->assertSame('READY', $result['status']);
        $this->assertSame(12000.0, $result['buckets'][0]['amount']);
        $this->assertSame(8000.0, $result['buckets'][1]['amount']);
        $this->assertSame(20000.0, $result['reconciled_ad_cash_out']);
        $this->assertSame(3000.0, $result['unclassified_money_out']);
        $this->assertSame(23000.0, $result['total_money_out']);
        $this->assertSame(100000.0, $result['total_money_in']);
    }

    public function test_cash_out_reconciliation_endpoint_reads_both_sources(): void
    {
        $store = $this->createStore();
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'GMV-ENDPOINT-1',
            'source' => 'statement_transactions',
            'transaction_type' => 'GMV_PAYMENT_FOR_ADS',
            'amount' => 4500,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'status' => 'SETTLED',
            'transaction_created_at' => '2026-11-01 10:00:00',
            'source_payload' => [],
        ]);
        $response = $this->actingAs($this->user())->getJson(route('marketplace.api.tiktok-financial-transactions.reconciliation', [
            'store' => $store,
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-01',
        ]));

        $response->assertOk()->assertJsonPath('data.reconciled_ad_cash_out', 4500);
    }

    public function test_finance_last_sync_timestamp_is_not_limited_to_selected_transaction_period(): void
    {
        $store = $this->createStore();
        $store->update(['tiktok_financial_last_synced_at' => '2026-11-03 10:15:00']);
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'OLD-FINANCE-1',
            'source' => 'withdrawals',
            'transaction_type' => 'WITHDRAW',
            'amount' => 1000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-10-27 10:00:00',
            'synced_at' => '2026-10-27 10:05:00',
        ]);

        $result = app(TikTokFinancialTransactionService::class)->storedTransactions(
            $store->fresh(),
            Carbon::parse('2026-11-01')->startOfDay(),
            Carbon::parse('2026-11-03')->endOfDay(),
            ['source' => 'account'],
        );

        $this->assertSame('2026-11-03T10:15:00+07:00', $result['last_synced_at']);
        $this->assertSame(0, $result['pagination']['total']);
    }

    public function test_successful_finance_sync_records_timestamp_even_when_no_rows_are_returned(): void
    {
        $store = $this->createStore();
        Http::fake([
            'https://open-api.tiktokglobalshop.com/finance/202309/withdrawals*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => ['withdrawals' => [], 'next_page_token' => ''],
            ], 200),
            'https://open-api.tiktokglobalshop.com/finance/202309/statements*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => ['statements' => [], 'next_page_token' => ''],
            ], 200),
        ]);

        $result = app(TikTokFinancialTransactionService::class)->syncStoredTransactions(
            $store,
            Carbon::parse('2026-11-03')->startOfDay(),
            Carbon::parse('2026-11-03')->endOfDay(),
            'all',
        );

        $this->assertSame(0, $result['total']);
        $this->assertNotNull($result['last_synced_at']);
        $this->assertNotNull($store->fresh()->tiktok_financial_last_synced_at);
    }

    public function test_analytics_counts_explicit_tiktok_ads_but_not_generic_payments(): void
    {
        $store = $this->createStore();
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'GMV-REAL-1',
            'source' => 'statement_transactions',
            'transaction_type' => 'GMV_PAYMENT_FOR_TIKTOK_ADS',
            'amount' => 10000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'transaction_created_at' => '2026-11-02 10:00:00',
            'source_payload' => ['adjustment_id' => 'PAY-REAL-1'],
        ]);
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'PAY-REAL-1',
            'source' => 'withdrawals',
            'transaction_type' => 'PAYMENT',
            'amount' => 10000,
            'currency' => 'IDR',
            'money_flow' => 'UNKNOWN',
            'transaction_created_at' => '2026-11-02 10:01:00',
            'source_payload' => ['type' => 'PAYMENT'],
        ]);
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'PAY-REAL-2',
            'source' => 'withdrawals',
            'transaction_type' => 'PAYMENT',
            'amount' => 5000,
            'currency' => 'IDR',
            'money_flow' => 'UNKNOWN',
            'transaction_created_at' => '2026-11-02 11:00:00',
            'source_payload' => ['type' => 'PAYMENT'],
        ]);

        $reconciliation = app(TikTokFinancialTransactionService::class)->cashOutReconciliation(
            $store,
            now()->setDate(2026, 11, 2)->startOfDay(),
            now()->setDate(2026, 11, 2)->endOfDay(),
        );

        $this->assertSame(15000.0, $reconciliation['reconciled_ad_cash_out']);
        $this->assertSame(15000.0, $reconciliation['total_money_out']);

        $summary = app(MarketplaceAnalyticsSummaryService::class)->summary([
            'store_id' => $store->id,
            'date_from' => '2026-11-02',
            'date_to' => '2026-11-02',
            'compare_mode' => 'prev_period',
        ]);

        $this->assertSame(9009.01, (float) $summary['current']['ad_cost_before_tax']);
        $this->assertSame(10000.0, (float) $summary['current']['ad_cost']);
        $this->assertSame('platform_transaction_fallback', $summary['current']['ad_cost_source']);
        $this->assertSame(10000.0, (float) data_get($summary, 'daily.0.ad_cost'));
    }

    public function test_upsert_is_idempotent_and_non_tiktok_store_is_rejected(): void
    {
        $store = $this->createStore();
        Http::fake([
            'https://open-api.tiktokglobalshop.com/finance/202309/withdrawals*' => Http::response($this->response(), 200),
        ]);
        $service = app(TikTokFinancialTransactionService::class);
        $from = now()->subDays(3)->startOfDay();
        $to = now()->endOfDay();

        $service->fetchTransactions($store, $from, $to);
        $service->fetchTransactions($store, $from, $to);

        $this->assertSame(3, MarketplaceTikTokFinancialTransaction::query()->count());

        $shopeeStore = $this->createStore('shopee');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('bukan channel TikTok Shop');
        $service->fetchTransactions($shopeeStore, $from, $to);
    }

    public function test_statement_source_fetches_statements_and_persists_final_breakdown(): void
    {
        $store = $this->createStore();
        Http::fake([
            'https://open-api.tiktokglobalshop.com/finance/202309/statements*' => Http::response([
                'code' => 0,
                'data' => [
                    'statements' => [[
                        'id' => 'STATEMENT-1',
                        'create_time' => 1787220000,
                        'status' => 'SETTLED',
                        'currency' => 'IDR',
                    ]],
                    'next_page_token' => '',
                ],
            ], 200),
            'https://open-api.tiktokglobalshop.com/finance/202501/statements/STATEMENT-1/statement_transactions*' => Http::response([
                'code' => 0,
                'data' => [
                    'id' => 'STATEMENT-1',
                    'next_page_token' => '',
                    'transactions' => [
                        [
                            'id' => 'STMT-TX-1',
                            'type' => 'ORDER',
                            'order_id' => 'ORDER-1',
                            'order_create_time' => 1787223600,
                            'settlement_amount' => '130000',
                            'revenue_amount' => '200000',
                            'shipping_cost_amount' => '-40000',
                            'fee_tax_amount' => '-30000',
                        ],
                        [
                            'id' => 'STMT-TX-2',
                            'type' => 'PLATFORM_PENALTY',
                            'adjustment_id' => 'ADJUSTMENT-1',
                            'adjustment_amount' => '-10000',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $result = app(TikTokFinancialTransactionService::class)->fetchStatementTransactions(
            $store,
            now()->subDays(3)->startOfDay(),
            now()->endOfDay(),
        );

        $this->assertCount(2, $result['items']);
        $this->assertSame('statement_transactions', $result['items'][0]['source']);
        $this->assertSame('STATEMENT-1', $result['items'][0]['statement_id']);
        $this->assertSame('ORDER-1', $result['items'][0]['order_id']);
        $this->assertSame(130000.0, $result['items'][0]['amount']);
        $this->assertSame('MONEY_IN', $result['items'][0]['money_flow']);
        $this->assertSame('MONEY_OUT', $result['items'][1]['money_flow']);
        $this->assertSame(130000.0, $result['summary']['total_money_in']);
        $this->assertSame(10000.0, $result['summary']['total_money_out']);
        $this->assertDatabaseHas('marketplace_tiktok_financial_transactions', [
            'store_id' => $store->id,
            'source' => 'statement_transactions',
            'external_transaction_id' => 'STMT-TX-1',
            'statement_id' => 'STATEMENT-1',
            'order_id' => 'ORDER-1',
            'settlement_amount' => 130000,
        ]);
        $this->assertSame(1, $result['pagination']['statements_fetched']);
        $this->assertSame(1, $result['pagination']['transaction_pages_fetched']);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/finance/202501/statements/STATEMENT-1/statement_transactions')
                && ($request->data()['sort_field'] ?? null) === 'order_create_time'
                && ! empty($request->data()['sign']);
        });
    }

    public function test_statement_mapping_uses_non_empty_order_fallbacks(): void
    {
        $store = $this->createStore();
        $service = app(TikTokFinancialTransactionService::class);

        $item = $service->normalizeStatementTransactionRow([
            'id' => 'STMT-TX-RESERVE',
            'type' => 'RESERVE',
            'order_id' => '',
            'associated_order_id' => 'ORDER-RESERVE-1',
            'adjustment_order_id' => 'ORDER-ADJUSTMENT-1',
            'reserve_amount' => '-5000',
        ], $store, [
            'id' => '',
            'statement_id' => 'STATEMENT-FALLBACK-1',
        ]);

        $this->assertSame('STATEMENT-FALLBACK-1', $item['statement_id']);
        $this->assertSame('ORDER-RESERVE-1', $item['order_id']);
        $this->assertNull($item['adjustment_id']);
    }

    public function test_statement_source_is_the_default_data_source(): void
    {
        $service = app(TikTokFinancialTransactionService::class);

        $this->assertSame('statements', $service->getDataSources()[0]['code']);
    }

    public function test_controller_can_select_statement_source(): void
    {
        $store = $this->createStore();
        Http::fake([
            'https://open-api.tiktokglobalshop.com/finance/202309/statements*' => Http::response([
                'code' => 0,
                'data' => ['statements' => [], 'next_page_token' => ''],
            ], 200),
        ]);

        $response = $this->actingAs($this->user())->getJson(route('marketplace.api.tiktok-financial-transactions', [
            'store' => $store->id,
            'source' => 'statements',
            'date_from' => now()->subDays(3)->toDateString(),
            'date_to' => now()->toDateString(),
        ]));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data_source', 'statements')
            ->assertJsonPath('data.items', []);
    }

    public function test_controller_fetches_final_statement_transactions_for_one_order(): void
    {
        $store = $this->createStore();
        Http::fake([
            'https://open-api.tiktokglobalshop.com/finance/202501/orders/ORDER-1/statement_transactions*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => [
                    'order_id' => 'ORDER-1',
                    'transactions' => [[
                        'id' => 'ORDER-TX-1',
                        'type' => 'ORDER',
                        'order_id' => 'ORDER-1',
                        'settlement_amount' => '130000',
                    ]],
                ],
            ], 200),
        ]);

        $this->actingAs($this->user())
            ->getJson(route('marketplace.api.tiktok-order-statement', [
                'store' => $store->id,
                'orderId' => 'ORDER-1',
            ]))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('endpoint', 'get_order_statement_transactions')
            ->assertJsonPath('data.data.order_id', 'ORDER-1')
            ->assertJsonPath('data.data.transactions.0.id', 'ORDER-TX-1');
    }

    public function test_controller_fetches_transactions_by_statement_v202501(): void
    {
        $store = $this->createStore();
        Http::fake([
            'https://open-api.tiktokglobalshop.com/finance/202501/statements/STATEMENT-1/statement_transactions*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => [
                    'id' => 'STATEMENT-1',
                    'status' => 'SETTLED',
                    'currency' => 'IDR',
                    'transactions' => [[
                        'id' => 'STATEMENT-TX-1',
                        'type' => 'GMV_PAYMENT_FOR_ADS',
                        'adjustment_amount' => '-12500',
                    ]],
                    'next_page_token' => '',
                ],
            ], 200),
        ]);

        $this->actingAs($this->user())
            ->getJson(route('marketplace.api.tiktok-statement-transactions', [
                'store' => $store->id,
                'statementId' => 'STATEMENT-1',
            ]))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('endpoint', 'get_transactions_by_statement_202501')
            ->assertJsonPath('statement_id', 'STATEMENT-1')
            ->assertJsonPath('data.items.0.transaction_id', 'STATEMENT-TX-1')
            ->assertJsonPath('data.items.0.transaction_type', 'GMV_PAYMENT_FOR_ADS');

        $this->assertDatabaseHas('marketplace_tiktok_financial_transactions', [
            'store_id' => $store->id,
            'external_transaction_id' => 'STATEMENT-TX-1',
            'source' => 'statement_transactions',
        ]);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/finance/202501/statements/STATEMENT-1/statement_transactions'));
    }

    public function test_controller_page_and_json_endpoint_are_available(): void
    {
        $store = $this->createStore();
        $user = $this->user();
        MarketplaceTikTokFinancialTransaction::create([
            'store_id' => $store->id,
            'external_transaction_id' => 'TT-WITHDRAW-1',
            'source' => 'withdrawals',
            'transaction_type' => 'WITHDRAW',
            'amount' => 100000,
            'currency' => 'IDR',
            'money_flow' => 'MONEY_OUT',
            'status' => 'COMPLETED',
            'transaction_created_at' => now()->subDay(),
            'source_payload' => ['reason' => 'Payout test'],
            'synced_at' => now()->subHour(),
        ]);
        Http::fake();

        $this->actingAs($user)
            ->get(route('marketplace.tiktok.financial-transactions'))
            ->assertOk()
            ->assertViewIs('marketplace.tiktok.financial-transactions')
            ->assertSee('Transaksi Finansial TikTok')
            ->assertSee('id="ttSearch"', false)
            ->assertSee('id="ttReset"', false)
            ->assertSee('id="ttExport"', false)
            ->assertSee('id="ttSync"', false)
            ->assertSee('id="ttLoad"', false)
            ->assertSee('Data ditampilkan dari tabel lokal', false);

        $this->actingAs($user)
            ->get(route('marketplace.tiktok.wallet.transactions'))
            ->assertOk()
            ->assertViewIs('marketplace.tiktok.financial-transactions')
            ->assertSee('Mutasi Wallet TikTok Shop')
            ->assertSee('TikTok Wallet · API 202309', false)
            ->assertSee('Mutasi wallet seller', false)
            ->assertDontSee('Rekonsiliasi uang keluar', false);

        $this->actingAs($user)
            ->getJson(route('marketplace.api.tiktok-financial-transactions', [
                'store' => $store->id,
                'date_from' => now()->subDays(3)->toDateString(),
                'date_to' => now()->toDateString(),
                'source' => 'account',
                'search' => 'TT-WITHDRAW-1',
            ]))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'tiktok_financial_transactions')
            ->assertJsonPath('storage', 'local_database')
            ->assertJsonPath('data.items.0.transaction_id', 'TT-WITHDRAW-1');

        $this->actingAs($user)
            ->getJson(route('marketplace.api.tiktok-wallet-transactions', [
                'store' => $store->id,
                'date_from' => now()->subDays(3)->toDateString(),
                'date_to' => now()->toDateString(),
                'source' => 'statements',
            ]))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data_source', 'account')
            ->assertJsonPath('data.items.0.transaction_id', 'TT-WITHDRAW-1');

        Http::assertNothingSent();
    }

    public function test_controller_can_queue_local_financial_transaction_sync(): void
    {
        Queue::fake();
        $store = $this->createStore();

        $response = $this->actingAs($this->user())->postJson(
            route('marketplace.api.tiktok-financial-transactions.sync', ['store' => $store->id]),
            [
                'date_from' => now()->subDays(3)->toDateString(),
                'date_to' => now()->toDateString(),
                'source' => 'all',
            ],
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'queued');

        Queue::assertPushed(SyncTikTokFinancialTransactionsJob::class, function (SyncTikTokFinancialTransactionsJob $job) use ($store): bool {
            return $job->storeId === $store->id
                && $job->source === 'all';
        });
    }

    public function test_controller_rejects_sync_for_inactive_store(): void
    {
        Queue::fake();
        $store = $this->createStore();
        $store->update(['is_active' => false]);

        $response = $this->actingAs($this->user())->postJson(
            route('marketplace.api.tiktok-financial-transactions.sync', ['store' => $store->id]),
            [
                'date_from' => now()->subDays(3)->toDateString(),
                'date_to' => now()->toDateString(),
                'source' => 'all',
            ],
        );

        $response->assertStatus(422)->assertJsonPath('code', 'TIKTOK_STORE_INACTIVE');
        Queue::assertNothingPushed();
    }

    public function test_controller_rejects_date_window_over_sixty_days(): void
    {
        $store = $this->createStore();
        $response = $this->actingAs($this->user())->getJson(route('marketplace.api.tiktok-financial-transactions', [
            'store' => $store->id,
            'date_from' => now()->subDays(70)->toDateString(),
            'date_to' => now()->toDateString(),
        ]));

        $response->assertStatus(422)->assertJson(['success' => false]);
        $this->assertStringContainsString('maksimal 60 hari', $response->json('message'));
    }
}
