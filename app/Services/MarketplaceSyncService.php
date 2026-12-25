<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\Item;
use App\Models\MarketplaceAdCampaign;
use App\Models\MarketplaceAdCampaignDaily;
use App\Models\MarketplaceAdsBalanceLog;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceOrderIncomeEstimate;
use App\Models\MarketplaceOrderItem;
use App\Models\MarketplaceProduct;
use App\Models\MarketplaceProductModel;
use App\Models\MarketplaceOrderSettlement;
use App\Models\MarketplaceSyncLog;
use App\Models\SkuMapping;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceApiGateway;
use App\Services\Marketplace\MarketplaceFinancialDataQualityService;
use App\Services\Marketplace\PurchaseChannel;
use App\Services\Marketplace\Income\ImportedMarketplaceIncomeSyncService;
use App\Services\Marketplace\Finance\MarketplaceFinanceBackfillService;
use App\Services\Channels\ChannelManager;
use App\Services\Channels\Contracts\MarketplaceChannel;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MarketplaceSyncService
{
    private const TIKTOK_FINAL_PAYMENT_STATUSES = [
        'SETTLED',
        'PAID',
        'COMPLETED',
    ];

    private const PROCESSED_API_ADVANCED_STATUSES = [
        'READY_TO_HANDOVER',
        'SHIPPED',
        'TO_CONFIRM_RECEIVE',
        'COMPLETED',
        'CANCELLED',
        'IN_CANCEL',
        'TO_RETURN',
        'RETURNING',
        'RETURNED',
        'REFUNDED',
    ];

    /**
     * Status fulfillment yang menandakan pembatalan sebelumnya sudah ditarik.
     * Status return/refund sengaja tidak masuk agar order terminal tidak hidup
     * kembali hanya karena respons API datang tidak berurutan.
     */
    private const RECOVERABLE_AFTER_CANCELLATION = [
        'READY_TO_SHIP',
        'PROCESSED',
        'READY_TO_HANDOVER',
        'SHIPPED',
        'TO_CONFIRM_RECEIVE',
        'COMPLETED',
    ];

    private const API_STATUS_RANKS = [
        'UNPAID' => 0,
        'READY_TO_SHIP' => 10,
        'PROCESSED' => 20,
        'READY_TO_HANDOVER' => 30,
        'SHIPPED' => 40,
        'TO_CONFIRM_RECEIVE' => 50,
        'COMPLETED' => 60,
        'TO_RETURN' => 70,
        'RETURNING' => 80,
        'RETURNED' => 90,
        'REFUNDED' => 100,
        'CANCELLED' => 100,
        'IN_CANCEL' => 100,
    ];

    public function __construct(
        protected MarketplaceApiGateway $gateway,
        protected OrderFulfillmentService $fulfillment,
        protected ImportedMarketplaceIncomeSyncService $storedIncomeSync,
        protected MarketplaceFinanceBackfillService $financeBackfill,
        protected MarketplaceIssueService $issueService = new MarketplaceIssueService(),
        protected MarketplaceFinancialDataQualityService $financialQuality = new MarketplaceFinancialDataQualityService(),
    ) {}

    /**
     * Kirim update progress ke callback jika tersedia.
     */
    private function reportProgress(?callable $progress, array $payload): void
    {
        if (! $progress) {
            return;
        }

        try {
            $progress($payload);
        } catch (\Throwable) {
            // Observabilitas tidak boleh memutus sinkronisasi inti.
        }
    }

    /**
     * Seed channel default (Shopee, TikTok, dst).
     */
    public function bootstrapChannels(): array
    {
        foreach ([
            ['code' => 'shopee',    'name' => 'Shopee'],
            ['code' => 'tiktok',    'name' => 'TikTok Shop'],
            ['code' => 'tokopedia', 'name' => 'Tokopedia'],
            ['code' => 'lazada',    'name' => 'Lazada'],
            ['code' => 'offline',   'name' => 'Offline'],
        ] as $channel) {
            Channel::firstOrCreate(
                ['code' => $channel['code']],
                ['name' => $channel['name'], 'status' => 'active']
            );
        }

        return Channel::orderBy('name')->get()->toArray();
    }

    /**
     * Pecah rentang waktu menjadi jendela <= 14 hari.
     * Shopee get_order_list membatasi rentang maksimal 15 hari per panggilan API,
     * jadi rentang panjang (30/60 hari) harus dipecah lalu digabung hasilnya.
     *
     * @return array<int, array{0:int,1:int}>
     */
    private function splitTimeWindows(int $timeFrom, int $timeTo, int $maxSpan = 1209600): array
    {
        if ($timeTo <= $timeFrom) {
            return [[$timeFrom, $timeTo]];
        }

        $windows = [];
        $start = $timeFrom;
        while ($start < $timeTo) {
            $end = min($start + $maxSpan, $timeTo);
            $windows[] = [$start, $end];
            $start = $end; // sedikit tumpang-tindih di batas aman — order_sn tetap di-dedup
        }

        return $windows;
    }

    /**
     * Sync orders dari marketplace ke DB lokal.
     * Mengembalikan array: found, synced, order_sn_list, message.
     * Melempar \RuntimeException jika API error.
     */
    public function syncOrders(Store $store, int $timeFrom, int $timeTo, int $pageSize = 50, bool $dryRun = false, ?callable $onProgress = null, string $timeRangeField = 'update_time'): array
    {
        // Pelaporan progres bersifat opsional — dipakai untuk sync latar belakang
        // agar UI bisa menampilkan persentase. Aman jika callback null / melempar.
        $report = function (int $percent, string $label) use ($onProgress) {
            if ($onProgress) {
                try { $onProgress(max(0, min(100, $percent)), $label); } catch (\Throwable $e) { /* abaikan */ }
            }
        };
        $report(3, 'Menyiapkan sinkronisasi…');

        $driver = $this->gateway;

        $orderSnList = [];
        
        // Untuk Shopee, kita tarik spesifik per status agar tidak ada order (termasuk kilat) yang terlewat.
        // INVOICE_PENDING diteruskan ke endpoint get_pending_buyer_invoice_order_list oleh driver;
        // status ini tidak dikirim sebagai order_status ke get_order_list.
        $statuses = $store->channel?->code === 'shopee'
            ? ['UNPAID', 'READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'COMPLETED', 'IN_CANCEL', 'CANCELLED', 'INVOICE_PENDING']
            : ['']; // Channel lain panggil tanpa filter status

        // Rentang panjang (mis. 30/60 hari) dipecah menjadi jendela <=14 hari
        // agar tidak ditolak oleh batas 15 hari Shopee get_order_list.
        $windows = $this->splitTimeWindows($timeFrom, $timeTo);
        $totalWindows = max(1, count($windows));
        foreach ($windows as $wIdx => [$windowFrom, $windowTo]) {
        foreach ($statuses as $status) {
            $cursor = '';
            $hasMore = true;

            // 1. Ambil daftar order per status
            while ($hasMore) {
                $listResponse = $driver->getOrders($store, $windowFrom, $windowTo, $pageSize, $cursor, $status, $timeRangeField);

                if (! empty($listResponse['error'])) {
                    $this->log($store, 'sync_orders', 'failed', $listResponse['message'] ?? $listResponse['error'], $listResponse);
                    throw new \RuntimeException($listResponse['message'] ?? 'Gagal ambil daftar order dari marketplace.');
                }

                // Extract items based on channel structure
                // Shopee uses response.order_list
                $orders = data_get($listResponse, 'response.order_list');
                if ($orders === null) {
                    // TikTok uses data.orders or similar? We'll extract order_id / order_sn
                    $orders = data_get($listResponse, 'data.orders', []);
                }
                
                $chunkSns = collect($orders)
                    ->map(fn($o) => $o['order_sn'] ?? $o['order_id'] ?? $o['id'] ?? null)
                    ->filter()->values()->all();
                
                $orderSnList = array_merge($orderSnList, $chunkSns);

                $nextCursor = data_get($listResponse, 'response.next_cursor') ?? data_get($listResponse, 'data.next_cursor');
                $hasMoreData = data_get($listResponse, 'response.more') ?? data_get($listResponse, 'data.more') ?? false;

                if ($hasMoreData && $nextCursor) {
                    $cursor = (string) $nextCursor;
                } else {
                    $hasMore = false;
                }
            }
        }
        // Fase 1 (tarik daftar order): 5% → 55% seiring jendela waktu selesai
        $report((int) round(5 + (($wIdx + 1) / $totalWindows) * 50),
            'Menarik daftar pesanan… (' . ($wIdx + 1) . '/' . $totalWindows . ' periode)');
        } // tutup loop jendela waktu

        $orderSnList = array_unique($orderSnList);

        if (empty($orderSnList)) {
            $this->log($store, 'sync_orders', 'success', 'Tidak ada order ditemukan.', ['time_from' => $timeFrom, 'time_to' => $timeTo]);
            $verification = $dryRun ? [] : $this->verifyProcessedOrdersAfterSync($store);

            return [
                'found' => 0,
                'synced' => 0,
                'order_sn_list' => [],
                'processed_verification' => $verification,
                'message' => 'Tidak ada order ditemukan di rentang tanggal ini.',
            ];
        }

        // 2. Ambil detail order per chunk
        $report(57, 'Mengambil detail pesanan…');
        $details = [];
        $failedChunks = 0;
        $detailChunks = array_chunk($orderSnList, 50);
        $totalChunks = max(1, count($detailChunks));
        foreach ($detailChunks as $ci => $chunk) {
            // Fase 2 (detail order): 57% → 90% seiring chunk selesai
            $report((int) round(57 + (($ci + 1) / $totalChunks) * 33),
                'Mengambil detail pesanan… (' . ($ci + 1) . '/' . $totalChunks . ')');
            try {
                $detailResponse = $driver->getOrderDetail($store, $chunk);
                if (! empty($detailResponse['error'])) {
                    $this->log($store, 'sync_orders_detail', 'failed', $detailResponse['message'] ?? $detailResponse['error'], $detailResponse);
                    \Illuminate\Support\Facades\Log::warning("Gagal ambil detail order chunk: " . ($detailResponse['message'] ?? $detailResponse['error']));
                    $failedChunks++;
                    continue;
                }
                $details = array_merge($details, data_get($detailResponse, 'response.order_list', []));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Exception ambil detail order chunk: " . $e->getMessage());
                $failedChunks++;
                continue;
            }
        }
        
        if (empty($details) && $failedChunks > 0) {
            throw new \RuntimeException('Gagal mengambil detail dari seluruh order API.');
        }

        // Shopee sering hanya mengirim package_number dari get_order_detail.
        // AWB/tracking_number baru tersedia di get_package_detail, sehingga
        // wajib diperkaya sebelum dry-run maupun penyimpanan ke database.
        $this->hydratePackageTrackingNumbers($store, $details);
        $this->hydrateMarketplaceItemSkus($store, $details);

        // 3. Simpan ke DB
        $report(92, 'Menyimpan pesanan ke database…');
        $stats  = $this->upsertOrders($store, $details, $dryRun);

        // 4. Auto-buat fulfillment draft untuk READY_TO_SHIP yang belum punya fulfillment
        if (!$dryRun) {
            $this->autoCreateFulfillments($store);
        }

        // Sync utama hanya mengembalikan order yang masuk daftar API. Cek
        // ulang antrean PROCESSED lokal agar order tanpa booking_sn atau yang
        // tidak muncul di daftar status tetap selaras dengan platform.
        $verification = $dryRun ? [] : $this->verifyProcessedOrdersAfterSync($store);

        $found = count($orderSnList);
        $logType = $dryRun ? 'sync_orders_dry_run' : 'sync_orders';
        $this->log($store, $logType, 'success', "Synced {$stats['new']} baru + {$stats['updated']} update dari {$found} order.", [
            'time_from'         => $timeFrom,
            'time_to'           => $timeTo,
            'found'             => $found,
            'new'               => $stats['new'],
            'updated'           => $stats['updated'],
            'sku_empty'         => $stats['sku_empty'],
            'mapping_not_found' => $stats['mapping_not_found'],
            'missing_hpp'       => $stats['missing_hpp'],
            'ready'             => $stats['ready'],
            'incomplete'        => $stats['incomplete'],
            'order_sn_list'     => $orderSnList,
            'processed_verification' => $verification,
        ]);

        $total_issues = $stats['sku_empty'] + $stats['mapping_not_found'] + $stats['missing_hpp'];

        return [
            'found'             => $found,
            'new'               => $stats['new'],
            'updated'           => $stats['updated'],
            'sku_empty'         => $stats['sku_empty'],
            'mapping_not_found' => $stats['mapping_not_found'],
            'missing_hpp'       => $stats['missing_hpp'],
            'ready'             => $stats['ready'],
            'incomplete'        => $stats['incomplete'],
            'total_issues'      => $total_issues,
            'order_sn_list'     => $orderSnList,
            'processed_verification' => $verification,
            'message'           => ($dryRun ? "[DRY RUN] " : "") . "Berhasil sync {$found} order ({$stats['new']} baru, {$stats['updated']} update).",
        ];
    }

    private function retryableSettlementErrorCode(array $response, string $errorCode): ?string
    {
        $status = data_get($response, '_meta.http_status');
        $normalized = strtolower($errorCode);

        if ($status === 429 || str_contains($normalized, 'rate_limit')) {
            return 'rate_limit';
        }

        if (is_numeric($status) && (int) $status >= 500) {
            return 'server_error';
        }

        if ($normalized === 'connection_exception') {
            return 'connection_exception';
        }

        return in_array($normalized, self::RETRYABLE_SETTLEMENT_ERROR_CODES, true)
            ? $normalized
            : null;
    }

    /**
     * Sync order berdasarkan daftar order_sn spesifik (tanpa get_order_list).
     * Dipakai backfill Pesanan Kilat: booking yang sudah MATCHED punya order_sn,
     * tapi order-nya bisa saja belum pernah tersinkron ke marketplace_orders
     * (mis. lebih lama dari rentang sync harian) sehingga tidak muncul di halaman Orders.
     *
     * @return array{found: int, new: int, updated: int}
     */
    /**
     * Pastikan toko siap dipanggil API: coba refresh token bila kedaluwarsa.
     * SATU-SATUNYA pre-check koneksi sisi console/service — dipakai
     * marketplace:sync-orders & shopee:sync-historical-orders (sebelumnya blok
     * refresh TOKEN_EXPIRED yang sama persis terduplikasi di kedua command).
     */
    public function ensureStoreConnected(Store $store): bool
    {
        if ($store->connection_status === 'TOKEN_EXPIRED') {
            try {
                $driver = $this->gateway;
                if (method_exists($driver, 'refreshToken')) {
                    $driver->refreshToken($store);
                    $store->refresh();
                }
            } catch (\Throwable $e) {
                Log::warning('ensureStoreConnected: token refresh gagal', [
                    'store_id' => $store->id,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        return $store->connection_status === 'CONNECTED';
    }

    /**
     * Sync order rentang PANJANG secara berjendela (per <=14 hari) dengan satu
     * lock yang mencakup seluruh rentang — kunci yang SAMA dengan sync 5-menit
     * (sync_store_{id}) supaya scheduler tidak masuk di tengah backfill panjang.
     *
     * SATU-SATUNYA implementasi loop berjendela: dipakai marketplace:sync-orders
     * (--days > 14) dan shopee:sync-historical-orders. Sebelumnya lock hanya
     * diambil per jendela dengan TTL 240 detik; ketika satu jendela lama, lock
     * kedaluwarsa dan scheduler dapat menulis bersamaan.
     *
     * @param callable|null $onWindow fn(int $index, int $total, int $wFrom, int $wTo, ?array $result, ?\Throwable $error): void
     * @return array{windows:int, new:int, updated:int, failed:int, skipped_locked:int}
     */
    public function syncOrdersWindowed(
        Store $store,
        int $timeFrom,
        int $timeTo,
        int $pageSize = 50,
        string $timeRangeField = 'update_time',
        bool $newestFirst = false,
        ?callable $onWindow = null,
        int $pauseSeconds = 1,
    ): array {
        $windows = $this->splitTimeWindows($timeFrom, $timeTo);
        if ($newestFirst) {
            $windows = array_reverse($windows); // backfill: data terbaru masuk duluan
        }

        $totals = ['windows' => count($windows), 'new' => 0, 'updated' => 0, 'failed' => 0, 'skipped_locked' => 0];

        // Satu jendela bisa berisi banyak order dan membutuhkan lebih dari 240
        // detik. TTL dihitung dari jumlah jendela agar lock tidak kedaluwarsa
        // di tengah proses, tetapi tetap memiliki batas atas untuk menghindari
        // lock yatim terlalu lama bila worker mati mendadak.
        $lockTtl = max(3600, min(86400, (count($windows) * 3600) + 600));
        $lock = \Illuminate\Support\Facades\Cache::lock("sync_store_{$store->id}", $lockTtl);
        $lockAcquired = false;

        try {
            $lock->block(120); // tunggu maks 2 menit bila proses lain sedang sync toko ini
            $lockAcquired = true;

            foreach ($windows as $i => [$wFrom, $wTo]) {
                $result = null;
                $error  = null;
                $windowAttempts = 0;

                do {
                    $windowAttempts++;
                    try {
                        $result = $this->syncOrders($store, $wFrom, $wTo, $pageSize, false, null, $timeRangeField);
                        $totals['new']     += (int) ($result['new'] ?? 0);
                        $totals['updated'] += (int) ($result['updated'] ?? 0);
                        $error = null;
                    } catch (\Throwable $e) {
                        $error = $e;
                        $isDatabaseLock = str_contains(strtolower($e->getMessage()), 'database is locked')
                            || str_contains(strtolower($e->getMessage()), 'database file is locked')
                            || str_contains(strtolower($e->getMessage()), 'database table is locked');

                        if (! $isDatabaseLock || $windowAttempts >= 3) {
                            break;
                        }

                        Log::warning('syncOrdersWindowed: retry jendela karena database lock', [
                            'store_id' => $store->id,
                            'from' => date('Y-m-d', $wFrom),
                            'to' => date('Y-m-d', $wTo),
                            'attempt' => $windowAttempts,
                        ]);
                        sleep($windowAttempts * 2);
                    }
                } while ($error !== null && $windowAttempts < 3);

                if ($error) {
                    $totals['failed']++;
                    Log::warning('syncOrdersWindowed: jendela gagal', [
                        'store_id' => $store->id,
                        'from'     => date('Y-m-d', $wFrom),
                        'to'       => date('Y-m-d', $wTo),
                        'error'    => $error->getMessage(),
                        'attempts' => $windowAttempts,
                    ]);
                }

                if ($onWindow) {
                    try { $onWindow($i + 1, $totals['windows'], $wFrom, $wTo, $result, $error); } catch (\Throwable $e) { /* abaikan */ }
                }

                if ($pauseSeconds > 0 && $i + 1 < $totals['windows']) {
                    sleep($pauseSeconds); // jeda antar jendela, jaring pengaman rate limit
                }
            }
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            // Seluruh rentang tidak dijalankan bila toko masih diproses oleh
            // sync lain. Laporkan setiap jendela agar progress UI tidak terlihat
            // menggantung di persentase terakhir.
            $totals['skipped_locked'] = count($windows);
            foreach ($windows as $i => [$wFrom, $wTo]) {
                if ($onWindow) {
                    try { $onWindow($i + 1, $totals['windows'], $wFrom, $wTo, null, $e); } catch (\Throwable $callbackError) { /* abaikan */ }
                }
            }
        } finally {
            if ($lockAcquired) {
                $lock->release();
            }
        }

        return $totals;
    }

    /**
     * Promosi booking Pesanan Kilat → order bernomor pesanan.
     *
     * Alur API Shopee: setelah pengiriman diatur (v2.logistics.ship_booking),
     * Shopee mencocokkan booking ke order buyer secara ASINKRON. Begitu MATCHED,
     * v2.order.get_booking_detail mengembalikan order_sn untuk booking_sn tsb.
     * Method ini: lengkapi order_sn dari get_booking_detail bila belum tercatat,
     * tarik order-nya via syncOrdersBySn() bila belum ada di marketplace_orders,
     * lalu tautkan booking_sn ke order lokal.
     *
     * @return string|null order_sn bila sudah MATCHED & tertaut, null bila belum.
     */
    public function promoteBookingToOrder(Store $store, string $bookingSn): ?string
    {
        $booking = \App\Models\MarketplaceBooking::where('store_id', $store->id)
            ->where('booking_sn', $bookingSn)
            ->first();
        if (! $booking) {
            return null;
        }

        // order_sn belum tercatat → ambil dari get_booking_detail (muncul saat MATCHED).
        if (blank($booking->order_sn)) {
            $driver = $this->gateway;
            if (method_exists($driver, 'getBookingDetail')) {
                $det  = $driver->getBookingDetail($store, $bookingSn);
                $list = data_get($det, 'response.booking_list') ?? data_get($det, 'response.order_list', []);
                $d    = collect($list)->firstWhere('booking_sn', $bookingSn) ?? ($list[0] ?? null);
                // Dua bentuk response yang terlihat di production: order_sn langsung,
                // atau bersarang di order_list[0].order_sn.
                $orderSn = $d['order_sn'] ?? data_get($d, 'order_list.0.order_sn');
                if (! empty($orderSn)) {
                    $booking->order_sn = $orderSn;
                    if (! empty($d['booking_status'])) {
                        $booking->booking_status = $d['booking_status'];
                    }
                    $booking->save();
                }
            }
        }

        if (blank($booking->order_sn)) {
            return null; // belum MATCHED
        }

        // Order asli (channel_order_id == order_sn sebenarnya) sudah ada?
        // Scope ke store_id: tanpa itu, order_sn milik toko lain bisa dikira "sudah ada".
        $real = MarketplaceOrder::where('store_id', $store->id)
            ->where(function ($q) use ($booking) {
                $q->where('channel_order_id', $booking->order_sn)
                  ->orWhere('external_order_id', $booking->order_sn);
            })
            ->first();

        // Belum ada → tarik DETAIL LENGKAP via getOrderDetail (updateOrCreate, idempotent).
        // Kita SELALU menarik detail penuh, bukan mempromosikan stub, supaya order di DB
        // berisi data terkini dari Shopee (buyer/alamat/finansial/status) — tidak ada baris
        // parsial "sudah update di Shopee tapi belum update di database".
        if (! $real) {
            $this->syncOrdersBySn($store, [$booking->order_sn]);
            $real = MarketplaceOrder::where('store_id', $store->id)
                ->where('channel_order_id', $booking->order_sn)
                ->first();
        }

        // Order stub/hantu (channel_order_id = booking_sn, data minimal) → hapus setelah
        // order asli lengkap tersedia, agar tinggal satu baris per pesanan.
        if ($real && $bookingSn !== $booking->order_sn) {
            $stub = MarketplaceOrder::where('store_id', $store->id)
                ->where('channel_order_id', $bookingSn)
                ->first();
            if ($stub && $stub->id !== $real->id) {
                $stub->items()->delete();
                $stub->delete();
            }
        }

        // Tautkan booking_sn ke order asli bila belum tertaut.
        if ($real && blank($real->booking_sn)) {
            $real->update(['booking_sn' => $bookingSn]);
        }

        return $booking->order_sn;
    }

    public function syncOrdersBySn(Store $store, array $orderSnList): array
    {
        $orderSnList = array_values(array_unique(array_filter($orderSnList)));
        if (empty($orderSnList)) {
            return ['found' => 0, 'new' => 0, 'updated' => 0];
        }

        $driver  = $this->gateway;
        $details = [];
        foreach (array_chunk($orderSnList, 50) as $chunk) {
            try {
                $detailResponse = $driver->getOrderDetail($store, $chunk);
                if (! empty($detailResponse['error'])) {
                    \Illuminate\Support\Facades\Log::warning(
                        "syncOrdersBySn [{$store->id}]: " . ($detailResponse['message'] ?? $detailResponse['error'])
                    );
                    continue;
                }
                $details = array_merge($details, data_get($detailResponse, 'response.order_list', []));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("syncOrdersBySn [{$store->id}]: " . $e->getMessage());
            }
        }

        if (empty($details)) {
            return ['found' => count($orderSnList), 'new' => 0, 'updated' => 0];
        }

        $this->hydratePackageTrackingNumbers($store, $details);
        $this->hydrateMarketplaceItemSkus($store, $details);

        $stats = $this->upsertOrders($store, $details);
        $this->autoCreateFulfillments($store);
        $this->log($store, 'sync_orders_by_sn', 'success', "Backfill order kilat: {$stats['new']} baru + {$stats['updated']} update dari " . count($orderSnList) . " order_sn.", [
            'found' => count($orderSnList),
            'new'   => $stats['new'],
            'updated' => $stats['updated'],
        ]);

        return ['found' => count($orderSnList), 'new' => $stats['new'], 'updated' => $stats['updated']];
    }

    /**
     * Isi AWB order Shopee yang sudah ada di database tetapi masih kosong.
     * Dipakai oleh tombol Sync Resi sebelum rekonsiliasi shipment dijalankan.
     * Tidak menarik daftar order baru dan tidak membuat fulfillment baru.
     */
    public function syncMissingAwbs(Store $store, int $days = 15): array
    {
        if ($store->channel?->code !== 'shopee') {
            return ['checked' => 0, 'updated' => 0];
        }

        $orders = MarketplaceOrder::query()
            ->where('store_id', $store->id)
            ->with('items:id,marketplace_order_id,external_item_id,external_model_id,item_sku,model_sku')
            ->where(function ($query) {
                $query->where(function ($awbQuery) {
                    $awbQuery->whereNull('shipping_awb_no')
                        ->orWhere('shipping_awb_no', '');
                })->orWhereHas('items', function ($itemQuery) {
                    $itemQuery
                        ->where(function ($skuQuery) {
                            $skuQuery->whereNull('model_sku')->orWhere('model_sku', '');
                        })
                        ->where(function ($skuQuery) {
                            $skuQuery->whereNull('item_sku')->orWhere('item_sku', '');
                        });
                });
            })
            ->whereIn('order_status', [
                'PROCESSED',
                'READY_TO_HANDOVER',
                'SHIPPED',
                'TO_CONFIRM_RECEIVE',
                'COMPLETED',
            ])
            ->where(function ($query) use ($days) {
                $from = now()->subDays(max(1, $days));
                $query->where('ordered_at', '>=', $from)
                    ->orWhere(function ($fallback) use ($from) {
                        $fallback->whereNull('ordered_at')
                            ->where('order_date', '>=', $from);
                    });
            })
            ->get();

        if ($orders->isEmpty()) {
            return ['checked' => 0, 'updated' => 0];
        }

        $details = $orders->map(function (MarketplaceOrder $order): array {
            $detail = is_array($order->raw_json) ? $order->raw_json : [];
            $detail['order_sn'] = $order->channel_order_id;
            $detail['order_status'] = $order->order_status ?: ($detail['order_status'] ?? null);
            if (empty($detail['item_list']) && $order->items->isNotEmpty()) {
                $detail['item_list'] = $order->items->map(fn (MarketplaceOrderItem $item): array => [
                    'item_id' => $item->external_item_id,
                    'model_id' => $item->external_model_id,
                    'item_sku' => $item->item_sku,
                    'model_sku' => $item->model_sku,
                ])->all();
            }
            $detail['package_list'] = is_array($detail['package_list'] ?? null)
                ? $detail['package_list']
                : [];

            // Order yang AWB-nya sudah tersimpan tidak perlu memanggil API
            // logistik lagi hanya untuk memperbaiki SKU item.
            if (filled($order->shipping_awb_no)) {
                foreach ($detail['package_list'] as $packageIndex => $package) {
                    if (blank($package['tracking_number'] ?? null) && blank($package['tracking_no'] ?? null)) {
                        $detail['package_list'][$packageIndex]['tracking_number'] = $order->shipping_awb_no;
                    }
                }
            }

            return $detail;
        })->values()->all();

        $this->hydratePackageTrackingNumbers($store, $details);
        $this->hydrateMarketplaceItemSkus($store, $details);

        $updated = 0;
        foreach ($orders as $index => $order) {
            $skuUpdated = $this->persistMarketplaceItemSkus($order, $details[$index]['item_list'] ?? []);
            $tracking = trim((string) data_get($details[$index] ?? [], 'package_list.0.tracking_number', ''));
            if ($tracking === '') {
                if ($skuUpdated) {
                    $updated++;
                }
                continue;
            }

            $order->update([
                'shipping_awb_no' => $tracking,
                'shipping_courier_code' => data_get($details[$index], 'package_list.0.shipping_carrier')
                    ?: $order->shipping_courier_code,
                'shipping_carrier' => data_get($details[$index], 'package_list.0.shipping_carrier')
                    ?: $order->shipping_carrier,
                'raw_json' => $details[$index],
                'synced_at' => now(),
            ]);
            $updated++;
        }

        return ['checked' => $orders->count(), 'updated' => $updated];
    }

    /**
     * Lengkapi SKU item order dari cache master produk marketplace.
     *
     * get_order_detail Shopee dapat mengembalikan item_id/model_id tanpa
     * model_sku/item_sku. Cache produk menyimpan pasangan yang sama dan
     * menjadi sumber fallback yang tetap scoped ke toko, sehingga SKU dari
     * toko lain tidak pernah ikut terpakai.
     *
     * @param array<int,array<string,mixed>> $details
     */
    private function hydrateMarketplaceItemSkus(Store $store, array &$details): void
    {
        $references = [];

        foreach ($details as $detailIndex => &$detail) {
            foreach (($detail['item_list'] ?? []) as $itemIndex => $item) {
                $itemId = trim((string) ($item['item_id'] ?? ''));
                if ($itemId === '') {
                    continue;
                }

                $references[$itemId][] = [
                    $detailIndex,
                    $itemIndex,
                    trim((string) ($item['model_id'] ?? '0')) ?: '0',
                ];
            }
        }
        unset($detail);

        if (empty($references)) {
            return;
        }

        $products = MarketplaceProduct::query()
            ->where('store_id', $store->id)
            ->whereIn('item_id', array_keys($references))
            ->get()
            ->keyBy(fn (MarketplaceProduct $product) => (string) $product->item_id);

        if ($products->isEmpty()) {
            return;
        }

        $models = MarketplaceProductModel::query()
            ->whereIn('marketplace_product_id', $products->pluck('id')->all())
            ->get()
            ->keyBy(fn (MarketplaceProductModel $model) => $model->marketplace_product_id . '|' . $model->model_id);

        foreach ($references as $itemId => $itemReferences) {
            $product = $products->get((string) $itemId);
            if (! $product) {
                continue;
            }

            foreach ($itemReferences as [$detailIndex, $itemIndex, $modelId]) {
                $item = $details[$detailIndex]['item_list'][$itemIndex] ?? null;
                if (! is_array($item)) {
                    continue;
                }

                $model = $models->get($product->id . '|' . $modelId);
                $rawModelSku = trim((string) ($item['model_sku'] ?? ''));
                $rawItemSku = trim((string) ($item['item_sku'] ?? ''));

                if ($rawModelSku === '' && $model && filled($model->model_sku)) {
                    $details[$detailIndex]['item_list'][$itemIndex]['model_sku'] = (string) $model->model_sku;
                }

                if ($rawItemSku === '' && filled($product->item_sku)) {
                    $details[$detailIndex]['item_list'][$itemIndex]['item_sku'] = (string) $product->item_sku;
                }
            }
        }
    }

    /**
     * Simpan SKU yang baru diperkaya ke order item saat tombol Sync Resi
     * dijalankan. Jalur ini tidak melakukan overwrite pada SKU yang sudah ada.
     *
     * @param array<int,array<string,mixed>> $itemList
     */
    private function persistMarketplaceItemSkus(MarketplaceOrder $order, array $itemList): bool
    {
        $changed = false;

        foreach ($itemList as $item) {
            $itemId = trim((string) ($item['item_id'] ?? ''));
            if ($itemId === '') {
                continue;
            }

            $modelId = trim((string) ($item['model_id'] ?? '0')) ?: '0';
            $modelSku = trim((string) ($item['model_sku'] ?? ''));
            $itemSku = trim((string) ($item['item_sku'] ?? ''));

            if ($modelSku === '' && $itemSku === '') {
                continue;
            }

            $orderItem = MarketplaceOrderItem::query()
                ->where('marketplace_order_id', $order->id)
                ->where('external_item_id', $itemId)
                ->where(function ($query) use ($modelId) {
                    $query->where('external_model_id', $modelId)
                        ->orWhereNull('external_model_id');
                })
                ->orderBy('line_no')
                ->first();

            if (! $orderItem) {
                continue;
            }

            $updates = [];
            if (blank($orderItem->model_sku) && $modelSku !== '') {
                $updates['model_sku'] = $modelSku;
            }
            if (blank($orderItem->item_sku) && $itemSku !== '') {
                $updates['item_sku'] = $itemSku;
            }
            if (blank($orderItem->marketplace_sku)) {
                $updates['marketplace_sku'] = $modelSku !== '' ? $modelSku : $itemSku;
            }

            if ($updates !== []) {
                $orderItem->update($updates);
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Lengkapi AWB Shopee dari detail paket.
     *
     * get_order_detail tidak selalu mengembalikan tracking_number pada
     * package_list. Untuk order SHIPPED seperti SPX, package_number tetap ada
     * dan get_package_detail mengembalikan AWB secara konsisten. Endpoint ini
     * mendukung maksimal 50 package per request, jadi ambil secara batch agar
     * tidak menambah satu request per order.
     *
     * @param array<int,array<string,mixed>> $details
     */
    private function hydratePackageTrackingNumbers(Store $store, array &$details): void
    {
        if ($store->channel?->code !== 'shopee') {
            return;
        }

        $packageRefs = [];

        foreach ($details as $detailIndex => &$detail) {
            foreach (($detail['package_list'] ?? []) as $packageIndex => $package) {
                $tracking = trim((string) ($package['tracking_number'] ?? $package['tracking_no'] ?? ''));
                $packageNumber = trim((string) ($package['package_number'] ?? ''));

                if ($tracking !== '' || $packageNumber === '') {
                    continue;
                }

                $packageRefs[$packageNumber][] = [$detailIndex, $packageIndex];
            }
        }
        unset($detail);

        if (empty($packageRefs)) {
            return;
        }

        foreach (array_chunk(array_keys($packageRefs), 50) as $packageNumbers) {
            try {
                $response = $this->gateway->getPackageDetail($store, implode(',', $packageNumbers));
                if (! empty($response['error'])) {
                    Log::warning('Gagal mengambil detail paket Shopee untuk AWB', [
                        'store_id' => $store->id,
                        'packages' => $packageNumbers,
                        'message' => $response['message'] ?? $response['error'],
                    ]);
                    continue;
                }

                foreach (data_get($response, 'response.package_list', []) as $package) {
                    $packageNumber = trim((string) ($package['package_number'] ?? ''));
                    $tracking = trim((string) ($package['tracking_number'] ?? $package['tracking_no'] ?? ''));

                    if ($packageNumber === '' || $tracking === '' || empty($packageRefs[$packageNumber])) {
                        continue;
                    }

                    foreach ($packageRefs[$packageNumber] as [$detailIndex, $packageIndex]) {
                        $details[$detailIndex]['package_list'][$packageIndex]['tracking_number'] = $tracking;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Exception mengambil detail paket Shopee untuk AWB', [
                    'store_id' => $store->id,
                    'packages' => $packageNumbers,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        // Fallback untuk paket yang belum mengembalikan AWB dari
        // get_package_detail. Shopee mendokumentasikan bahwa tracking number
        // dapat terlambat dari 3PL, sehingga endpoint ini dipanggil hanya
        // untuk order yang sudah berada di tahap pengiriman.
        foreach ($details as $detailIndex => &$detail) {
            $hasTracking = collect($detail['package_list'] ?? [])->contains(function ($package) {
                return trim((string) ($package['tracking_number'] ?? $package['tracking_no'] ?? '')) !== '';
            });

            if ($hasTracking || empty($detail['order_sn'])) {
                continue;
            }

            $status = strtoupper((string) ($detail['order_status'] ?? ''));
            if (! in_array($status, ['PROCESSED', 'READY_TO_HANDOVER', 'SHIPPED', 'TO_CONFIRM_RECEIVE', 'COMPLETED'], true)) {
                continue;
            }

            try {
                $response = $this->gateway->getTrackingNumber($store, $detail['order_sn']);
                $tracking = trim((string) data_get($response, 'response.tracking_number', ''));
                if ($tracking === '') {
                    continue;
                }

                if (! empty($detail['package_list'])) {
                    $detail['package_list'][0]['tracking_number'] = $tracking;
                } else {
                    $detail['package_list'] = [['tracking_number' => $tracking]];
                }
            } catch (\Throwable $e) {
                Log::notice('AWB Shopee belum tersedia dari get_tracking_number', [
                    'store_id' => $store->id,
                    'order_sn' => $detail['order_sn'],
                    'message' => $e->getMessage(),
                ]);
            }
        }
        unset($detail);
    }

    /**
     * Cooldown minimum (menit) sebelum settlement yang BELUM final
     * (settlement_time NULL) di-refresh ulang otomatis oleh batch reguler (bukan
     * --resync). Mencegah order yang sama diminta ulang ke API Shopee di setiap
     * batch/scheduler tick (tiap 4 jam) selagi memang belum ada perubahan status di
     * sisi Shopee. TIDAK berlaku untuk settlement yang sudah final
     * (settlement_time terisi) — itu hanya bisa di-refresh lewat --resync eksplisit.
     */
    private const PENDING_SETTLEMENT_REFRESH_COOLDOWN_MINUTES = 60;

    /**
     * Status order yang boleh dicek ke escrow.
     *
     * Shopee dapat melepas dana ketika status order lokal belum sempat berubah
     * menjadi COMPLETED. Karena itu status READY_TO_SHIP/MATCHED dan shipped
     * ikut dicek; bila API belum menyediakan income, validator akan melewati
     * response tanpa membuat settlement dummy.
     */
    public const SETTLEMENT_ELIGIBLE_ORDER_STATUSES = [
        'READY_TO_SHIP',
        'MATCHED',
        'SHIPPED',
        'TO_CONFIRM_RECEIVE',
        'TO_RETURN',
        'RETURNING',
        'COMPLETED',
    ];

    /** Error sementara tetap boleh dicoba lagi setelah cooldown. */
    private const RETRYABLE_SETTLEMENT_ERROR_CODES = [
        'connection_exception',
        'rate_limit',
        'rate_limited',
        'rate_limit_cooldown',
        'server_error',
        'service_unavailable',
        'timeout',
    ];

    /**
     * Field settlement yang dianggap "material" untuk keperluan logging perubahan
     * saat --resync (BUKAN untuk tabel histori — histori sengaja belum dibuat di Fase 1,
     * lihat AUDIT_FASE1_RANCANGAN_FINAL.md Bagian 10).
     */
    private const MATERIAL_SETTLEMENT_FIELDS = [
        'commission_fee', 'service_fee', 'transaction_fee', 'affiliate_fee',
        'seller_voucher', 'shipping_fee_subsidy', 'shipping_insurance_fee',
        'escrow_tax', 'ad_cost', 'final_income', 'settlement_time',
    ];

    /**
     * Sync TikTok's official per-order finance statement.
     * A successful response without sku_transactions means the order is not
     * settled yet; it must remain pending rather than becoming a fake payout.
     */
    public function syncTikTokOrderFinance(Store $store, MarketplaceOrder $order): array
    {
        $store->loadMissing('channel');
        $channel = strtolower(trim((string) ($store->channel?->code ?? '')));
        if (! in_array($channel, ['tiktok', 'ttk', 'tkt', 'tt'], true)) {
            return ['status' => 'skipped', 'message' => "Channel {$channel} bukan TikTok Shop."];
        }

        $orderId = trim((string) $order->channel_order_id);
        if ($orderId === '') {
            return ['status' => 'skipped', 'message' => 'Order ID TikTok kosong.'];
        }

        $response = $this->gateway->getOrderStatementTransactions($store, $orderId);
        if (! empty($response['error']) || (isset($response['code']) && (int) $response['code'] !== 0)) {
            $scopeMissing = $this->isTikTokFinanceScopeError($response);
            $message = $scopeMissing
                ? 'TikTok Finance membutuhkan scope seller.finance.info. Aktifkan scope tersebut di Partner Center, lalu revoke dan hubungkan ulang toko TikTok.'
                : (string) ($response['message'] ?? $response['error'] ?? 'Finance TikTok gagal diambil.');
            $this->setTikTokFinanceScopeStatus($store, $scopeMissing ? 'missing' : 'unknown');
            $order->update([
                'settlement_sync_error_code' => $scopeMissing
                    ? 'tiktok_finance_scope_missing'
                    : 'tiktok_finance_api_error',
                'settlement_sync_failed_at' => now(),
                'settlement_sync_last_attempt_at' => now(),
            ]);

            return ['status' => 'error', 'message' => $message, 'response' => $response];
        }

        $this->setTikTokFinanceScopeStatus($store, 'granted');

        $financeData = is_array($response['data'] ?? null) ? $response['data'] : [];
        $financeData = $this->hydrateTikTokStatementMetadata($store, $financeData);

        return $this->persistTikTokFinancePayload(
            $store,
            $order,
            $response,
            $financeData,
            'tiktok_finance_202501_order_statement_transactions',
        );
    }

    /**
     * The per-order v202501 response can contain a statement_id without the
     * statement/payment timestamp. Resolve that ID against the authoritative
     * statement detail endpoint before persisting the settlement snapshot.
     *
     * TikTok's statement detail response exposes create_time (and status),
     * while the statement list may omit the same ID because of its pagination
     * window. create_time is used as statement_time only for a SETTLED
     * statement; it is never used for an unsettled order.
     */
    private function hydrateTikTokStatementMetadata(Store $store, array $data): array
    {
        $skuTransactions = (array) ($data['sku_transactions'] ?? []);
        $paymentStatus = $this->resolveTikTokPaymentStatus($data, $skuTransactions);
        if ($this->isTikTokFinalPaymentStatus($paymentStatus)
            && $this->resolveTikTokSettlementTime($data, $skuTransactions)) {
            return $data;
        }

        $statementId = trim((string) (
            $data['statement_id']
                ?? data_get($data, 'sku_transactions.0.statement_id')
                ?? ''
        ));
        if ($statementId === '') {
            return $data;
        }

        try {
            $response = $this->gateway->getTransactionsByStatement($store, $statementId, '', 100);
            if (! empty($response['error'])
                || (($response['code'] ?? null) !== null && (string) $response['code'] !== '0')) {
                return $data;
            }

            $statement = is_array($response['data'] ?? null) ? $response['data'] : [];
            $status = $this->resolveTikTokPaymentStatus($statement);
            if (! $this->isTikTokFinalPaymentStatus($status)) {
                return $data;
            }

            $statementTime = $statement['payment_time']
                ?? $statement['paid_time']
                ?? $statement['statement_time']
                ?? $statement['create_time']
                ?? null;
            if ($statementTime === null || $statementTime === '') {
                return $data;
            }

            $statementTimeSource = ! empty($statement['payment_time'])
                ? 'payment_time'
                : (! empty($statement['paid_time'])
                    ? 'paid_time'
                    : (! empty($statement['statement_time']) ? 'statement_time' : 'create_time'));

            $data['statement_id'] = $statementId;
            $data['payment_status'] = $status;
            if (! array_key_exists('payment_time', $data) && ! empty($statement['payment_time'])) {
                $data['payment_time'] = $statement['payment_time'];
            }
            if (! array_key_exists('statement_time', $data)) {
                $data['statement_time'] = $statementTime;
            }
            $data['_settlement_time_source'] = $statementTimeSource;
            $data['_settlement_time_precision'] = in_array($statementTimeSource, ['payment_time', 'paid_time'], true)
                ? 'datetime'
                : 'date';

            return $data;
        } catch (\Throwable $e) {
            Log::warning('[TikTok Finance] Gagal mengambil metadata statement dari statement_id', [
                'store_id' => $store->id,
                'statement_id' => $statementId,
                'error' => $e->getMessage(),
            ]);

            return $data;
        }
    }

    /**
     * Persist a normalized TikTok finance payload. Both the order endpoint and
     * the statement endpoint use the same accounting mapping so a backfill can
     * safely switch to the batch source without changing journal semantics.
     */
    private function persistTikTokFinancePayload(
        Store $store,
        MarketplaceOrder $order,
        array $response,
        array $data,
        string $source,
    ): array {
        $orderId = trim((string) ($data['order_id'] ?? $order->channel_order_id));
        $skuTransactions = is_array($data['sku_transactions'] ?? null)
            ? array_values($data['sku_transactions'])
            : [];
        $hasStatement = $skuTransactions !== [] || (bool) ($data['_is_statement_transaction'] ?? false);
        $paymentStatus = $this->resolveTikTokPaymentStatus($data, $skuTransactions);
        $isFinalPayment = $this->isTikTokFinalPaymentStatus($paymentStatus);
        $shippingAmounts = $this->normalizeTikTokShippingAmounts($data, $skuTransactions);
        $shippingCostAmount = $this->decimalValue($data['shipping_cost_amount'] ?? null);

        $amount = static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0;
        $collectBreakdown = static function (array $rows, array &$target, string $prefix = '') use (&$collectBreakdown, $amount): void {
            foreach ($rows as $key => $value) {
                $label = $prefix !== '' ? $prefix . '.' . $key : (string) $key;
                if (is_array($value)) {
                    $collectBreakdown($value, $target, $label);
                    continue;
                }
                if (is_numeric($value)) {
                    $target[$label] = round(($target[$label] ?? 0) + abs($amount($value)), 2);
                }
            }
        };

        $tiktokFeeBreakdown = ['fees' => [], 'taxes' => []];
        $feeSources = $skuTransactions !== [] ? $skuTransactions : [$data];
        foreach ($feeSources as $transaction) {
            $breakdown = is_array($transaction['fee_tax_breakdown'] ?? null)
                ? $transaction['fee_tax_breakdown']
                : [];
            $feeRows = is_array($breakdown['fee'] ?? null) ? $breakdown['fee'] : [];
            // TikTok currently returns affiliate_commission_amount_before_pit
            // as a duplicate of affiliate_commission_amount. Keep the actual
            // affiliate fee once; the duplicate is informational and must not
            // inflate commission_fee.
            $feeRows = $this->withoutDuplicateTikTokAffiliateFee($feeRows);
            $collectBreakdown($feeRows, $tiktokFeeBreakdown['fees']);
            $collectBreakdown(is_array($breakdown['tax'] ?? null) ? $breakdown['tax'] : [], $tiktokFeeBreakdown['taxes']);
        }

        $feeTotal = round(array_sum($tiktokFeeBreakdown['fees']), 2);
        $taxTotal = round(array_sum($tiktokFeeBreakdown['taxes']), 2);
        if ($feeTotal <= 0 && $taxTotal <= 0) {
            $feeTotal = abs($amount($data['fee_and_tax_amount'] ?? $data['fee_tax_amount'] ?? 0));
        }

        $gmvMaxAdFee = round(abs($amount(data_get($tiktokFeeBreakdown, 'fees.gmv_max_ad_fee_amount'))), 2);
        $gmvMaxCouponFee = round(abs($amount(data_get($tiktokFeeBreakdown, 'fees.gmv_max_coupon_fee'))), 2);
        $gmvMaxAdTax = round(
            abs($amount(data_get($tiktokFeeBreakdown, 'fees.cps_shop_ads_commission_tax_amount')))
                ?: abs($amount(data_get($tiktokFeeBreakdown, 'taxes.cps_shop_ads_commission_tax_amount'))),
            2,
        );
        $gmvMaxAdCost = round($gmvMaxAdFee + $gmvMaxCouponFee + $gmvMaxAdTax, 2);
        $affiliateFee = MarketplaceOrderSettlement::tiktokAffiliateFeeFromPayload([
            'tiktok_fee_breakdown' => $tiktokFeeBreakdown,
        ]);
        $commission = round(max(0, $feeTotal - $gmvMaxAdFee - $gmvMaxCouponFee - $affiliateFee), 2);
        $tax = round(max(0, $taxTotal - $gmvMaxAdTax), 2);
        $refundAmount = MarketplaceOrderSettlement::tiktokRefundAmountFromPayload([
            'sku_transactions' => $skuTransactions,
            'refund_total' => $data['refund_total'] ?? null,
            'refund_amount' => $data['refund_amount'] ?? null,
            'seller_return_refund_amount' => $data['seller_return_refund_amount'] ?? null,
            'seller_return_refund' => $data['seller_return_refund'] ?? null,
            'drc_adjustable_refund' => $data['drc_adjustable_refund'] ?? null,
        ]);

        $tiktokFeeBreakdown['fee_total'] = $feeTotal;
        $tiktokFeeBreakdown['tax_total'] = $taxTotal;
        $tiktokFeeBreakdown['non_ad_fee_total'] = $commission;
        $tiktokFeeBreakdown['affiliate_fee_total'] = $affiliateFee;
        $tiktokFeeBreakdown['non_affiliate_fee_total'] = $commission;
        $tiktokFeeBreakdown['mapping_version'] = 2;
        $tiktokFeeBreakdown['non_ad_tax_total'] = $tax;
        $tiktokFeeBreakdown['gmv_max_ad_cost'] = $gmvMaxAdCost;
        $tiktokFeeBreakdown['gmv_max'] = [
            'ad_fee' => $gmvMaxAdFee,
            'coupon_fee' => $gmvMaxCouponFee,
            'ad_tax' => $gmvMaxAdTax,
            'total' => $gmvMaxAdCost,
        ];

        $settlementAmount = $amount($data['settlement_amount'] ?? 0);
        $orderRaw = is_array($order->raw_json) ? $order->raw_json : [];
        $returnRefundClassification = MarketplaceOrderSettlement::classifyTikTokReturnRefund(
            $orderRaw,
            $data,
            $refundAmount,
            $settlementAmount,
        );
        $sourceTransactionId = trim((string) (
            $data['statement_transaction_id']
            ?? $data['transaction_id']
            ?? data_get($data, 'tiktok_statement.statement_transaction_id')
            ?? ''
        ));
        $raw = array_merge((array) $order->settlement?->raw_json, [
            'source' => $source,
            'order_id' => $orderId,
            'currency' => $data['currency'] ?? $order->currency ?? 'IDR',
            'revenue_amount' => $data['revenue_amount'] ?? null,
            'fee_and_tax_amount' => $data['fee_and_tax_amount'] ?? $data['fee_tax_amount'] ?? null,
            'shipping_cost_amount' => $data['shipping_cost_amount'] ?? null,
            'settlement_amount' => $data['settlement_amount'] ?? null,
            'adjustment_amount' => $data['adjustment_amount'] ?? null,
            'drc_adjustable_refund' => $refundAmount,
            'ad_cost' => $gmvMaxAdCost,
            'escrow_amount' => $hasStatement ? ($data['settlement_amount'] ?? null) : null,
            'fee_tax_amount' => $tax,
            'tiktok_fee_breakdown' => $tiktokFeeBreakdown,
            'tiktok_shipping_breakdown' => $shippingAmounts,
            'sku_transactions' => $skuTransactions,
            'tiktok_return_refund' => [
                'status' => $returnRefundClassification['status'],
                'refund_source' => $returnRefundClassification['refund_source'],
                'reversal_amount' => $returnRefundClassification['reversal_amount'],
                'reversal_source' => $returnRefundClassification['reversal_source'],
                'has_return_request' => (bool) data_get($orderRaw, 'has_return_request', false),
            ],
        ]);
        foreach ([
            'statement_id',
            'statement_transaction_id',
            'payment_id',
            'payment_status',
            'statement_time',
            'payment_time',
            'paid_time',
        ] as $key) {
            if (array_key_exists($key, $data)) {
                $raw['tiktok_statement'][$key] = $data[$key];
            }
        }

        $statementTimeMetadata = $isFinalPayment
            ? $this->resolveTikTokSettlementTimeMetadata($data, $skuTransactions)
            : null;
        $statementTime = $statementTimeMetadata['time'] ?? null;
        $statementTimeSource = $data['_settlement_time_source']
            ?? $statementTimeMetadata['source']
            ?? null;
        $statementTimePrecision = $data['_settlement_time_precision']
            ?? $statementTimeMetadata['precision']
            ?? null;

        // Tanggal saat proses sync berjalan bukan tanggal pencairan. Jangan
        // mengisi settlement_time dengan now() ketika Finance TikTok tidak
        // mengirim timestamp statement; tanggal palsu tersebut merusak audit
        // dan membuat payout terlihat cair pada hari sync.
        if (! $statementTime && $isFinalPayment) {
            $storedStatement = (array) data_get($order->settlement?->raw_json, 'tiktok_statement', []);
            if ($this->isTikTokFinalPaymentStatus($this->resolveTikTokPaymentStatus($storedStatement))) {
                $storedTimeMetadata = $this->resolveTikTokSettlementTimeMetadata($storedStatement, []);
                $statementTime = $storedTimeMetadata['time'] ?? null;
                $statementTimeSource ??= $storedTimeMetadata['source'] ?? null;
                $statementTimePrecision ??= $storedTimeMetadata['precision'] ?? null;
            }
        }

        $settlementTime = $order->settlement?->settlement_time;
        if ($hasStatement && $isFinalPayment && $statementTime) {
            $settlementTime = $statementTime;
        } elseif ($paymentStatus !== '' && ! $isFinalPayment) {
            $settlementTime = null;
        }

        $settlement = MarketplaceOrderSettlement::firstOrNew([
            'store_id' => $store->id,
            'channel_order_id' => $orderId,
        ]);
        $settlement->fill([
            'order_id' => $order->id,
            'buyer_payment_amount' => $this->nn($this->decimalValue($order->total_paid_customer ?? $order->total_amount ?? 0)),
            'commission_fee' => $this->nn($this->decimalValue($commission)),
            'service_fee' => '0.00',
            'transaction_fee' => '0.00',
            'affiliate_fee' => $this->nn($this->decimalValue($affiliateFee)),
            'escrow_tax' => $this->nn($this->decimalValue($tax)),
            'ad_cost' => $this->nn($this->decimalValue($gmvMaxAdCost)),
            'actual_shipping_fee' => $this->nn($this->decimalValue($shippingAmounts['actual_shipping_fee_amount'])),
            'shipping_cost_amount' => $shippingCostAmount,
            'shipping_fee_subsidy' => $this->nn($this->decimalValue($shippingAmounts['shipping_fee_discount_amount'])),
            'drc_adjustable_refund' => $this->nn($this->decimalValue($refundAmount)),
            'return_refund_status' => $returnRefundClassification['status'],
            'refund_source' => $returnRefundClassification['refund_source'],
            'reversal_amount' => $this->nn($this->decimalValue($returnRefundClassification['reversal_amount'])),
            'reversal_source' => $returnRefundClassification['reversal_source'],
            'refund_detected_at' => $returnRefundClassification['detected']
                ? ($order->settlement?->refund_detected_at ?? now())
                : null,
            'source_transaction_id' => $sourceTransactionId !== '' ? $sourceTransactionId : null,
            'final_income' => $this->nn($this->decimalValue($settlementAmount)),
            'settlement_time' => $settlementTime,
            'raw_json' => $raw,
            'synced_at' => now(),
            'data_status' => $hasStatement
                ? MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE
                : MarketplaceFinancialDataQualityService::SETTLEMENT_INCOMPLETE,
            'data_quality_flags' => [
                'source' => $source,
                'has_sku_transactions' => $hasStatement,
                'has_shipping_breakdown' => $shippingAmounts['has_breakdown'],
                'reason' => $hasStatement ? null : 'tiktok_order_not_settled',
                'settlement_time_source' => $statementTimeSource,
                'settlement_time_precision' => $statementTimePrecision,
                'return_refund_status' => $returnRefundClassification['status'],
            ],
            'data_checked_at' => now(),
        ])->save();

        // Keep the generic Marketplace Finance ledger in lockstep with the
        // existing TikTok settlement snapshot. The legacy row remains the
        // source of truth for compatibility; the projection is idempotent and
        // deliberately does not post journals.
        try {
            $this->financeBackfill->syncOrderSettlement($settlement->fresh(['store.channel', 'order.store.channel']));
        } catch (\Throwable $e) {
            Log::warning('[TikTok Finance] Gagal memproyeksikan settlement ke Marketplace Finance generik', [
                'store_id' => $store->id,
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }

        $orderUpdate = [
            'settlement_sync_error_code' => null,
            'settlement_sync_failed_at' => null,
            'settlement_sync_last_attempt_at' => null,
            'financial_data_status' => $hasStatement
                ? MarketplaceFinancialDataQualityService::ORDER_READY
                : MarketplaceFinancialDataQualityService::ORDER_INCOMPLETE,
            'financial_issue_reason' => $hasStatement ? null : 'tiktok_order_not_settled',
            'financial_checked_at' => now(),
        ];
        if ($shippingAmounts['shipping_fee_customer'] > 0) {
            $orderUpdate['shipping_fee_customer'] = $this->nn($this->decimalValue($shippingAmounts['shipping_fee_customer']));
        }
        if ($shippingAmounts['shipping_fee_discount_amount'] > 0) {
            $orderUpdate['shipping_discount_platform'] = $this->nn($this->decimalValue($shippingAmounts['shipping_fee_discount_amount']));
        }
        $order->update($orderUpdate);

        return [
            'status' => $hasStatement && $isFinalPayment ? 'synced' : 'pending',
            'order_id' => $orderId,
            'settlement_amount' => $settlementAmount,
            'ad_cost' => $gmvMaxAdCost,
            'has_statement' => $hasStatement,
            'response' => $response,
        ];
    }

    /**
     * Normalize TikTok shipping values at order level. The API may put the
     * order-level breakdown inside sku_transactions, while shipping_cost_amount
     * remains the preferred aggregate when it is present and non-zero.
     * Values are intentionally read once, not summed across SKU rows, because
     * TikTok can repeat the same order-level breakdown on each transaction.
     *
     * @return array{actual_shipping_fee_amount:?float,shipping_fee_discount_amount:?float,shipping_fee_customer:?float,has_breakdown:bool}
     */
    private function normalizeTikTokShippingAmounts(array $data, array $skuTransactions): array
    {
        $sources = [$data];
        foreach ($skuTransactions as $transaction) {
            if (is_array($transaction)) {
                $sources[] = $transaction;
            }
        }

        $findAmount = static function (array $keys) use ($sources): ?float {
            $zeroValue = null;

            foreach ($sources as $source) {
                foreach ($keys as $key) {
                    $value = data_get($source, $key);
                    if ($value === null || $value === '' || ! is_numeric($value)) {
                        continue;
                    }

                    $amount = abs((float) $value);
                    if ($amount > 0) {
                        return round($amount, 2);
                    }

                    $zeroValue ??= $amount;
                }
            }

            return $zeroValue === null ? null : round($zeroValue, 2);
        };

        $actualShippingFee = $findAmount([
            'shipping_cost_breakdown.actual_shipping_fee_amount',
            'actual_shipping_fee_amount',
        ]);
        $platformShippingFee = $findAmount([
            'shipping_fee_discount_amount',
            'shipping_cost_breakdown.shipping_fee_discount_amount',
            'shipping_fee_subsidy',
            'shipping_cost_breakdown.shipping_fee_subsidy',
        ]);
        $customerShippingFee = $findAmount([
            'shipping_fee_customer',
            'shipping_cost_breakdown.shipping_fee_customer',
            'customer_paid_shipping_fee_amount',
            'shipping_cost_breakdown.customer_paid_shipping_fee_amount',
            'customer_paid_shipping_fee',
            'shipping_cost_breakdown.customer_paid_shipping_fee',
            'buyer_paid_shipping_fee',
        ]);

        return [
            'actual_shipping_fee_amount' => $actualShippingFee,
            'shipping_fee_discount_amount' => $platformShippingFee,
            'shipping_fee_customer' => $customerShippingFee,
            'has_breakdown' => $actualShippingFee !== null
                || $platformShippingFee !== null
                || $customerShippingFee !== null,
        ];
    }

    /**
     * Repair legacy TikTok rows whose settlement_time was populated with the
     * sync timestamp when the per-order endpoint did not return a payout date.
     * The statement list is authoritative for the statement/payment timestamp.
     * This method only changes the date and audit metadata; financial amounts
     * remain untouched.
     *
     * @return array{scanned:int,candidates:int,matched:int,updated:int,unchanged:int,missing_statement:int,missing_date:int,errors:int,examples:array<int,array<string,mixed>>}
     */
    public function backfillTikTokSettlementTimes(
        Store $store,
        Carbon $from,
        Carbon $to,
        bool $apply = false,
        int $limit = 5000,
    ): array {
        $store->loadMissing('channel');
        $channel = strtolower(trim((string) ($store->channel?->code ?? '')));
        if (! in_array($channel, ['tiktok', 'ttk', 'tkt', 'tt'], true)) {
            return [
                'scanned' => 0,
                'candidates' => 0,
                'matched' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'missing_statement' => 0,
                'missing_date' => 0,
                'errors' => 1,
                'examples' => [],
            ];
        }

        $settlements = MarketplaceOrderSettlement::query()
            ->where('store_id', $store->id)
            ->where('data_status', MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE)
            ->where(function ($query): void {
                // Include rows that have complete per-order finance data but
                // never received authoritative payout metadata. Older rows
                // can already have statement_time but no verified status.
                $query->whereNull('settlement_time')
                    ->orWhereColumn('settlement_time', 'synced_at')
                    ->orWhereNull('raw_json->tiktok_statement->payment_status');
            })
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $candidates = $settlements->filter(function (MarketplaceOrderSettlement $settlement): bool {
            $raw = is_array($settlement->raw_json) ? $settlement->raw_json : [];
            $source = strtolower((string) ($raw['source'] ?? ''));

            return $source === 'tiktok_finance_202501_order_statement_transactions';
        })->values();

        $statementIds = $candidates->mapWithKeys(function (MarketplaceOrderSettlement $settlement): array {
            $raw = is_array($settlement->raw_json) ? $settlement->raw_json : [];
            $statementId = trim((string) (
                data_get($raw, 'tiktok_statement.statement_id')
                ?? data_get($raw, 'sku_transactions.0.statement_id')
                ?? ''
            ));

            return $statementId !== '' ? [$statementId => true] : [];
        });

        $statementsById = [];
        $statementToken = '';
        $errors = 0;
        $maxPages = 100;

        try {
            for ($page = 0; $page < $maxPages; $page++) {
                $response = $this->gateway->getStatements(
                    $store,
                    $from->timestamp,
                    $to->timestamp,
                    $statementToken,
                    100,
                );

                if (! empty($response['error'])
                    || (($response['code'] ?? null) !== null && (string) $response['code'] !== '0')) {
                    $errors++;
                    break;
                }

                $statements = data_get($response, 'data.statements', []);
                if (! is_array($statements)) {
                    $statements = [];
                }

                foreach ($statements as $statement) {
                    if (! is_array($statement)) {
                        continue;
                    }

                    $statementId = trim((string) ($statement['id'] ?? $statement['statement_id'] ?? ''));
                    $status = strtoupper(trim((string) ($statement['payment_status'] ?? $statement['status'] ?? '')));
                    if ($statementId !== ''
                        && isset($statementIds[$statementId])
                        && in_array($status, self::TIKTOK_FINAL_PAYMENT_STATUSES, true)) {
                        $statementsById[$statementId] = $statement;
                    }
                }

                $nextToken = trim((string) data_get($response, 'data.next_page_token', ''));
                if ($nextToken === '' || $nextToken === $statementToken) {
                    break;
                }
                $statementToken = $nextToken;
            }

            // Fallback: the statement list can omit a statement_id that is
            // already present in the per-order response. Fetch the exact
            // statement detail so a settled order is not left without a
            // settlement_time merely because list pagination missed it.
            foreach ($statementIds->keys() as $statementId) {
                if (isset($statementsById[$statementId])) {
                    continue;
                }

                $detailResponse = $this->gateway->getTransactionsByStatement(
                    $store,
                    (string) $statementId,
                    '',
                    100,
                );
                if (! empty($detailResponse['error'])
                    || (($detailResponse['code'] ?? null) !== null && (string) $detailResponse['code'] !== '0')) {
                    continue;
                }

                $detail = is_array($detailResponse['data'] ?? null) ? $detailResponse['data'] : [];
                $status = strtoupper(trim((string) ($detail['status'] ?? $detail['payment_status'] ?? '')));
                if (! in_array($status, self::TIKTOK_FINAL_PAYMENT_STATUSES, true)) {
                    continue;
                }

                $statementsById[$statementId] = array_merge($detail, [
                    'id' => $detail['id'] ?? $statementId,
                    'payment_status' => $status,
                    // Statement detail v202501 exposes create_time rather
                    // than payment_time. Treat it as statement_time only
                    // after the status proves the statement is final.
                    'statement_time' => $detail['statement_time']
                        ?? $detail['create_time']
                        ?? null,
                    '_settlement_time_source' => ! empty($detail['statement_time'])
                        ? 'statement_time'
                        : 'create_time',
                    '_settlement_time_precision' => 'date',
                ]);
            }
        } catch (\Throwable $e) {
            $errors++;
            Log::warning('[TikTok Finance] Backfill settlement time gagal mengambil statements', [
                'store_id' => $store->id,
                'error' => $e->getMessage(),
            ]);
        }

        $stats = [
            'scanned' => $settlements->count(),
            'candidates' => $candidates->count(),
            'matched' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'missing_statement' => 0,
            'missing_date' => 0,
            'errors' => $errors,
            'examples' => [],
        ];

        foreach ($candidates as $settlement) {
            $raw = is_array($settlement->raw_json) ? $settlement->raw_json : [];
            $statementId = trim((string) (
                data_get($raw, 'tiktok_statement.statement_id')
                ?? data_get($raw, 'sku_transactions.0.statement_id')
                ?? ''
            ));
            $statement = $statementId !== '' ? ($statementsById[$statementId] ?? null) : null;

            if (! is_array($statement)) {
                $stats['missing_statement']++;
                continue;
            }
            $stats['matched']++;

            $settlementTimeMetadata = $this->resolveTikTokSettlementTimeMetadata($statement, []);
            $settlementTime = $settlementTimeMetadata['time'] ?? null;
            $settlementTimeSource = $settlementTimeMetadata['source'] ?? 'unknown';
            $settlementTimePrecision = $settlementTimeMetadata['precision'] ?? 'date';
            if (! $settlementTime) {
                $stats['missing_date']++;
                continue;
            }

            $example = [
                'settlement_id' => $settlement->id,
                'order_id' => $settlement->channel_order_id,
                'old_time' => $settlement->settlement_time?->toIso8601String(),
                'new_time' => $settlementTime->toIso8601String(),
                'source' => $settlementTimeSource,
                'precision' => $settlementTimePrecision,
            ];
            if (count($stats['examples']) < 20) {
                $stats['examples'][] = $example;
            }

            $currentStatement = is_array($raw['tiktok_statement'] ?? null)
                ? $raw['tiktok_statement']
                : [];
            $statementMetadata = array_filter([
                'statement_id' => $statement['id'] ?? $statement['statement_id'] ?? $statementId,
                'payment_id' => $statement['payment_id'] ?? null,
                'statement_time' => $statement['statement_time'] ?? null,
                'payment_time' => $statement['payment_time'] ?? null,
                'payment_status' => $statement['payment_status'] ?? $statement['status'] ?? null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '');
            $mergedStatement = array_merge($currentStatement, $statementMetadata);
            $timeUnchanged = $settlement->settlement_time?->equalTo($settlementTime) ?? false;
            $metadataUnchanged = $mergedStatement === $currentStatement;

            if ($timeUnchanged && $metadataUnchanged) {
                $stats['unchanged']++;
                continue;
            }

            $stats['updated']++;
            if (! $apply) {
                continue;
            }

            $raw['tiktok_statement'] = $mergedStatement;
            $raw['tiktok_settlement_backfill'] = [
                'source' => 'tiktok_finance_202309_statements',
                'settlement_time_source' => $example['source'],
                'settlement_time_precision' => $example['precision'],
                'backfilled_at' => now()->toIso8601String(),
            ];

            $flags = is_array($settlement->data_quality_flags) ? $settlement->data_quality_flags : [];
            $flags['settlement_time_source'] = $example['source'];
            $flags['settlement_time_precision'] = $example['precision'];
            $flags['settlement_time_backfilled'] = true;

            $settlement->settlement_time = $settlementTime;
            $settlement->raw_json = $raw;
            $settlement->data_quality_flags = $flags;
            $settlement->data_checked_at = now();
            $settlement->save();
        }

        return $stats;
    }

    /**
     * Remove TikTok's duplicated affiliate fee field from historical
     * normalized payloads and repair the canonical commission projection.
     *
     * This is intentionally separate from the Finance API sync: it only
     * touches rows whose stored normalized breakdown proves the two affiliate
     * fields are equal. The default command mode is dry-run.
     *
     * @return array{scanned:int,candidates:int,updated:int,unchanged:int,overcount_total:float,errors:int,examples:array<int,array<string,mixed>>}
     */
    public function backfillTikTokAffiliateFeeDuplicates(
        Store $store,
        bool $apply = false,
        int $limit = 5000,
    ): array {
        $store->loadMissing('channel');
        $channel = strtolower(trim((string) ($store->channel?->code ?? '')));
        if (! in_array($channel, ['tiktok', 'ttk', 'tkt', 'tt'], true)) {
            return [
                'scanned' => 0,
                'candidates' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'overcount_total' => 0.0,
                'errors' => 1,
                'examples' => [],
            ];
        }

        $settlements = MarketplaceOrderSettlement::query()
            ->where('store_id', $store->id)
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $stats = [
            'scanned' => $settlements->count(),
            'candidates' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'overcount_total' => 0.0,
            'errors' => 0,
            'examples' => [],
        ];

        foreach ($settlements as $settlement) {
            $raw = is_array($settlement->raw_json) ? $settlement->raw_json : [];
            $source = strtolower((string) ($raw['source'] ?? ''));
            if (! str_starts_with($source, 'tiktok_finance_')) {
                continue;
            }

            $fees = data_get($raw, 'tiktok_fee_breakdown.fees');
            if (! is_array($fees)) {
                continue;
            }

            $normalizedFees = $this->withoutDuplicateTikTokAffiliateFee($fees, $duplicateAmount);
            if ($duplicateAmount <= 0) {
                continue;
            }

            $stats['candidates']++;
            $stats['overcount_total'] = round($stats['overcount_total'] + $duplicateAmount, 2);
            if (count($stats['examples']) < 20) {
                $stats['examples'][] = [
                    'settlement_id' => $settlement->id,
                    'order_id' => $settlement->channel_order_id,
                    'duplicate_amount' => $duplicateAmount,
                    'commission_fee' => (float) $settlement->commission_fee,
                    'corrected_commission_fee' => round(max(0, (float) $settlement->commission_fee - $duplicateAmount), 2),
                ];
            }

            $stats['updated']++;
            if (! $apply) {
                continue;
            }

            try {
                $breakdown = is_array($raw['tiktok_fee_breakdown'] ?? null)
                    ? $raw['tiktok_fee_breakdown']
                    : [];
                $breakdown['fees'] = $normalizedFees;
                $breakdown['fee_total'] = round(max(0, (float) ($breakdown['fee_total'] ?? array_sum($fees)) - $duplicateAmount), 2);
                $breakdown['non_ad_fee_total'] = round(max(0, (float) ($breakdown['non_ad_fee_total'] ?? $settlement->commission_fee) - $duplicateAmount), 2);
                $raw['tiktok_fee_breakdown'] = $breakdown;
                $raw['tiktok_affiliate_fee_backfill'] = [
                    'source' => 'tiktok_finance_duplicate_affiliate_fee',
                    'removed_amount' => $duplicateAmount,
                    'backfilled_at' => now()->toIso8601String(),
                ];

                $settlement->commission_fee = $this->nn($this->decimalValue(
                    max(0, (float) $settlement->commission_fee - $duplicateAmount),
                ));
                $settlement->raw_json = $raw;
                $settlement->data_checked_at = now();
                $settlement->save();

                try {
                    $this->financeBackfill->syncOrderSettlement($settlement->fresh(['store.channel', 'order.store.channel']));
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    Log::warning('[TikTok Finance] Gagal memproyeksikan backfill affiliate fee ke Marketplace Finance', [
                        'store_id' => $store->id,
                        'order_id' => $settlement->channel_order_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::warning('[TikTok Finance] Gagal backfill duplicate affiliate fee', [
                    'store_id' => $store->id,
                    'order_id' => $settlement->channel_order_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $stats;
    }

    /**
     * Split TikTok affiliate commission out of the legacy marketplace fee
     * column. The default command mode is dry-run so historical rows can be
     * reviewed before the settlement snapshot is changed.
     *
     * @return array{scanned:int,candidates:int,updated:int,unchanged:int,moved_total:float,errors:int,examples:array<int,array<string,mixed>>}
     */
    public function backfillTikTokAffiliateFeeColumns(
        Store $store,
        bool $apply = false,
        int $limit = 5000,
    ): array {
        $store->loadMissing('channel');
        $channel = strtolower(trim((string) ($store->channel?->code ?? '')));
        if (! in_array($channel, ['tiktok', 'ttk', 'tkt', 'tt'], true)) {
            return [
                'scanned' => 0,
                'candidates' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'moved_total' => 0.0,
                'errors' => 1,
                'examples' => [],
            ];
        }

        $settlements = MarketplaceOrderSettlement::query()
            ->where('store_id', $store->id)
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();
        $stats = [
            'scanned' => $settlements->count(),
            'candidates' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'moved_total' => 0.0,
            'errors' => 0,
            'examples' => [],
        ];

        foreach ($settlements as $settlement) {
            $raw = is_array($settlement->raw_json) ? $settlement->raw_json : [];
            $breakdown = is_array($raw['tiktok_fee_breakdown'] ?? null)
                ? $raw['tiktok_fee_breakdown']
                : [];
            if (($breakdown['mapping_version'] ?? null) === 2 || ! is_array($breakdown['fees'] ?? null)) {
                $stats['unchanged']++;
                continue;
            }

            $fees = $breakdown['fees'];
            $normalizedFees = $this->withoutDuplicateTikTokAffiliateFee($fees, $duplicateAmount);
            $normalizedRaw = $raw;
            $normalizedRaw['tiktok_fee_breakdown']['fees'] = $normalizedFees;
            $affiliateAmount = MarketplaceOrderSettlement::tiktokAffiliateFeeFromPayload($normalizedRaw);
            if ($affiliateAmount <= 0 && $duplicateAmount <= 0) {
                $stats['unchanged']++;
                continue;
            }

            $oldCommission = (float) ($settlement->commission_fee ?? 0);
            $oldAffiliate = (float) ($settlement->affiliate_fee ?? 0);
            // Rows with a populated affiliate column are already split unless
            // the old duplicate-before-PIT field still needs to be removed.
            if ($oldAffiliate > 0 && $duplicateAmount <= 0) {
                $stats['unchanged']++;
                continue;
            }

            $targetAffiliate = round(max($oldAffiliate, $affiliateAmount), 2);
            $targetCommission = round(max(0, $oldCommission - $affiliateAmount - $duplicateAmount), 2);
            if (abs($oldCommission - $targetCommission) < 0.01 && abs($oldAffiliate - $targetAffiliate) < 0.01) {
                $stats['unchanged']++;
                continue;
            }

            $stats['candidates']++;
            $stats['moved_total'] = round($stats['moved_total'] + $affiliateAmount, 2);
            if (count($stats['examples']) < 20) {
                $stats['examples'][] = [
                    'settlement_id' => $settlement->id,
                    'order_id' => $settlement->channel_order_id,
                    'affiliate_fee' => $targetAffiliate,
                    'marketplace_fee' => $targetCommission,
                    'previous_commission_fee' => $oldCommission,
                    'duplicate_removed' => round($duplicateAmount, 2),
                ];
            }

            if (! $apply) {
                continue;
            }

            try {
                $breakdown['fees'] = $normalizedFees;
                if (array_key_exists('fee_total', $breakdown)) {
                    $breakdown['fee_total'] = round(max(0, (float) $breakdown['fee_total'] - $duplicateAmount), 2);
                }
                $breakdown['affiliate_fee_total'] = $targetAffiliate;
                $breakdown['non_affiliate_fee_total'] = $targetCommission;
                $breakdown['mapping_version'] = 2;
                $raw['tiktok_fee_breakdown'] = $breakdown;
                $raw['tiktok_fee_mapping'] = [
                    'version' => 2,
                    'affiliate_fee' => $targetAffiliate,
                    'marketplace_fee' => $targetCommission,
                    'duplicate_before_pit_removed' => round($duplicateAmount, 2),
                    'backfilled_at' => now()->toIso8601String(),
                ];

                $settlement->commission_fee = $this->nn($this->decimalValue($targetCommission));
                $settlement->affiliate_fee = $this->nn($this->decimalValue($targetAffiliate));
                $settlement->raw_json = $raw;
                $settlement->data_checked_at = now();
                $settlement->save();
                $stats['updated']++;

                try {
                    $this->financeBackfill->syncOrderSettlement($settlement->fresh(['store.channel', 'order.store.channel']));
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    Log::warning('[TikTok Finance] Gagal memproyeksikan split affiliate fee ke Marketplace Finance', [
                        'store_id' => $store->id,
                        'order_id' => $settlement->channel_order_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::warning('[TikTok Finance] Gagal backfill split affiliate fee', [
                    'store_id' => $store->id,
                    'order_id' => $settlement->channel_order_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $stats;
    }

    /**
     * Project TikTok Finance refund components into the canonical settlement
     * column used by Marketplace Analytics. The default command mode is
     * dry-run so historical rows can be reviewed before they are changed.
     *
     * @return array{scanned:int,candidates:int,updated:int,unchanged:int,refund_total:float,errors:int,examples:array<int,array<string,mixed>>}
     */
    public function backfillTikTokRefundAmounts(
        Store $store,
        bool $apply = false,
        int $limit = 5000,
    ): array {
        $store->loadMissing('channel');
        $channel = strtolower(trim((string) ($store->channel?->code ?? '')));
        if (! in_array($channel, ['tiktok', 'ttk', 'tkt', 'tt'], true)) {
            return [
                'scanned' => 0,
                'candidates' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'refund_total' => 0.0,
                'errors' => 1,
                'examples' => [],
            ];
        }

        $settlements = MarketplaceOrderSettlement::query()
            ->where('store_id', $store->id)
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $stats = [
            'scanned' => $settlements->count(),
            'candidates' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'refund_total' => 0.0,
            'errors' => 0,
            'examples' => [],
        ];

        foreach ($settlements as $settlement) {
            $raw = is_array($settlement->raw_json) ? $settlement->raw_json : [];
            $source = strtolower((string) ($raw['source'] ?? ''));
            if (! str_starts_with($source, 'tiktok_finance_')) {
                continue;
            }

            $refundAmount = MarketplaceOrderSettlement::tiktokRefundAmountFromPayload($raw);
            if ($refundAmount <= 0) {
                continue;
            }

            $current = abs((float) $settlement->drc_adjustable_refund);
            $stats['refund_total'] = round($stats['refund_total'] + $refundAmount, 2);
            if (abs($current - $refundAmount) < 0.01) {
                $stats['unchanged']++;
                continue;
            }

            $stats['candidates']++;
            if (count($stats['examples']) < 20) {
                $stats['examples'][] = [
                    'settlement_id' => $settlement->id,
                    'order_id' => $settlement->channel_order_id,
                    'old_refund' => $current,
                    'new_refund' => $refundAmount,
                ];
            }

            if (! $apply) {
                continue;
            }

            try {
                $raw['drc_adjustable_refund'] = $refundAmount;
                $raw['tiktok_refund_backfill'] = [
                    'source' => 'tiktok_finance_revenue_breakdown',
                    'refund_amount' => $refundAmount,
                    'backfilled_at' => now()->toIso8601String(),
                ];
                $settlement->drc_adjustable_refund = $this->nn($this->decimalValue($refundAmount));
                $settlement->raw_json = $raw;
                $settlement->data_checked_at = now();
                $settlement->save();
                $stats['updated']++;

                try {
                    $this->financeBackfill->syncOrderSettlement($settlement->fresh(['store.channel', 'order.store.channel']));
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    Log::warning('[TikTok Finance] Gagal memproyeksikan backfill refund ke Marketplace Finance', [
                        'store_id' => $store->id,
                        'order_id' => $settlement->channel_order_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::warning('[TikTok Finance] Gagal backfill refund', [
                    'store_id' => $store->id,
                    'order_id' => $settlement->channel_order_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $stats;
    }

    /**
     * Classify historical TikTok Finance rows as return requested, refunded,
     * or settlement reversal. This deliberately does not turn a negative
     * settlement into refund principal; the reversal amount is stored apart.
     *
     * @return array{scanned:int,candidates:int,updated:int,unchanged:int,reversal_total:float,errors:int,examples:array<int,array<string,mixed>>}
     */
    public function backfillTikTokReturnRefundStates(
        Store $store,
        bool $apply = false,
        int $limit = 5000,
    ): array {
        $store->loadMissing('channel');
        $channel = strtolower(trim((string) ($store->channel?->code ?? '')));
        if (! in_array($channel, ['tiktok', 'ttk', 'tkt', 'tt'], true)) {
            return [
                'scanned' => 0,
                'candidates' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'reversal_total' => 0.0,
                'errors' => 1,
                'examples' => [],
            ];
        }

        $stats = [
            'scanned' => 0,
            'candidates' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'reversal_total' => 0.0,
            'errors' => 0,
            'examples' => [],
        ];

        // Keep the backfill safe to run from the normal 128 MB CLI process.
        // lazyById eager-loads the related order per chunk instead of holding
        // every raw TikTok payload in memory at once.
        $settlements = MarketplaceOrderSettlement::query()
            ->with('order')
            ->where('store_id', $store->id)
            ->lazyById(250);

        foreach ($settlements as $settlement) {
            if ($stats['scanned'] >= max(1, $limit)) {
                break;
            }
            $stats['scanned']++;

            $raw = is_array($settlement->raw_json) ? $settlement->raw_json : [];
            $source = strtolower((string) ($raw['source'] ?? ''));
            if (! str_starts_with($source, 'tiktok_finance_')) {
                continue;
            }

            $orderRaw = is_array($settlement->order?->raw_json) ? $settlement->order->raw_json : [];
            $settlementAmount = is_numeric($raw['settlement_amount'] ?? null)
                ? (float) $raw['settlement_amount']
                : (float) ($settlement->final_income ?? 0);
            $refundAmount = abs((float) ($settlement->drc_adjustable_refund ?? 0));
            $classification = MarketplaceOrderSettlement::classifyTikTokReturnRefund(
                $orderRaw,
                $raw,
                $refundAmount,
                $settlementAmount,
            );
            $sourceTransactionId = trim((string) (
                data_get($raw, 'tiktok_statement.statement_transaction_id')
                ?? data_get($raw, 'statement_transaction_id')
                ?? ''
            ));
            $same = (string) ($settlement->return_refund_status ?: MarketplaceOrderSettlement::RETURN_STATUS_NONE) === $classification['status']
                && abs((float) $settlement->reversal_amount - $classification['reversal_amount']) < 0.01
                && (string) ($settlement->source_transaction_id ?? '') === $sourceTransactionId;
            $stats['reversal_total'] = round($stats['reversal_total'] + $classification['reversal_amount'], 2);

            if ($same) {
                $stats['unchanged']++;
                continue;
            }

            $stats['candidates']++;
            if (count($stats['examples']) < 20) {
                $stats['examples'][] = [
                    'settlement_id' => $settlement->id,
                    'order_id' => $settlement->channel_order_id,
                    'old_status' => $settlement->return_refund_status ?: MarketplaceOrderSettlement::RETURN_STATUS_NONE,
                    'new_status' => $classification['status'],
                    'reversal_amount' => $classification['reversal_amount'],
                ];
            }

            if (! $apply) {
                continue;
            }

            try {
                $raw['tiktok_return_refund'] = [
                    'status' => $classification['status'],
                    'refund_source' => $classification['refund_source'],
                    'reversal_amount' => $classification['reversal_amount'],
                    'reversal_source' => $classification['reversal_source'],
                    'backfilled_at' => now()->toIso8601String(),
                ];
                $settlement->return_refund_status = $classification['status'];
                $settlement->refund_source = $classification['refund_source'];
                $settlement->reversal_amount = $this->nn($this->decimalValue($classification['reversal_amount']));
                $settlement->reversal_source = $classification['reversal_source'];
                $settlement->refund_detected_at = $classification['detected']
                    ? ($settlement->refund_detected_at ?: now())
                    : null;
                $settlement->source_transaction_id = $sourceTransactionId !== '' ? $sourceTransactionId : null;
                $settlement->raw_json = $raw;
                $settlement->data_checked_at = now();
                $settlement->save();
                $stats['updated']++;
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::warning('[TikTok Finance] Gagal backfill status return/refund', [
                    'store_id' => $store->id,
                    'order_id' => $settlement->channel_order_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $stats;
    }

    /**
     * TikTok may send the affiliate commission and its before-PIT display
     * field with the same amount. Return only one of them for fee aggregation.
     */
    private function withoutDuplicateTikTokAffiliateFee(array $fees, ?float &$duplicateAmount = null): array
    {
        $duplicateAmount = 0.0;
        $affiliate = $fees['affiliate_commission_amount'] ?? null;
        $beforePit = $fees['affiliate_commission_amount_before_pit'] ?? null;

        if (is_numeric($affiliate) && is_numeric($beforePit)
            && abs((float) $affiliate - (float) $beforePit) < 0.01) {
            $duplicateAmount = abs((float) $beforePit);
            unset($fees['affiliate_commission_amount_before_pit']);
        }

        return $fees;
    }

    private function isTikTokFinanceScopeError(array $response): bool
    {
        $code = (string) ($response['code'] ?? '');
        $message = strtolower((string) ($response['message'] ?? $response['error'] ?? ''));

        return $code === '105005'
            || str_contains($message, 'scope')
            || str_contains($message, 'permission')
            || str_contains($message, 'access denied');
    }

    private function setTikTokFinanceScopeStatus(Store $store, string $status): void
    {
        try {
            $meta = is_array($store->meta) ? $store->meta : [];
            if (($meta['tiktok_finance_scope_status'] ?? null) === $status) {
                return;
            }

            $meta['tiktok_finance_scope_status'] = $status;
            $meta['tiktok_finance_scope_checked_at'] = now()->toISOString();
            $store->update(['meta' => $meta]);
        } catch (\Throwable $e) {
            Log::debug('[TikTok Finance] Gagal menyimpan status scope finance', [
                'store_id' => $store->id,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Sync final TikTok settlements from daily statements in batch.
     *
     * The statement API is the authoritative source for final payout rows.
     * Only ORDER transactions are applied to marketplace order settlements;
     * adjustments and reserve movements remain available in the raw API audit
     * response but must not be mistaken for order revenue.
     *
     * @return array{synced:int,skipped:int,errors:int,statements:int,transactions:int}
     */
    private function syncTikTokStatementSettlements(Store $store, int $timeFrom, int $timeTo): array
    {
        $summary = [
            'synced' => 0,
            'ad_costs_updated' => 0,
            'ad_costs_total' => 0.0,
            'skipped' => 0,
            'errors' => 0,
            'statements' => 0,
            'transactions' => 0,
        ];
        $statementToken = '';
        $maxPages = 100;
        $orders = [];

        try {
            for ($statementPage = 0; $statementPage < $maxPages; $statementPage++) {
                $statementResponse = $this->gateway->getStatements(
                    $store,
                    $timeFrom,
                    $timeTo,
                    $statementToken,
                    100,
                );

                if (! empty($statementResponse['error'])
                    || (($statementResponse['code'] ?? null) !== null && (string) $statementResponse['code'] !== '0')) {
                    $summary['errors']++;
                    $this->setTikTokFinanceScopeStatus(
                        $store,
                        $this->isTikTokFinanceScopeError($statementResponse) ? 'missing' : 'unknown',
                    );
                    Log::warning('[TikTok Finance] Get statements untuk final settlement gagal', [
                        'store_id' => $store->id,
                        'code' => $statementResponse['code'] ?? null,
                        'message' => $statementResponse['message'] ?? $statementResponse['error'] ?? null,
                    ]);
                    break;
                }

                $this->setTikTokFinanceScopeStatus($store, 'granted');

                $statements = data_get($statementResponse, 'data.statements', []);
                if (! is_array($statements)) {
                    $statements = [];
                }

                foreach ($statements as $statement) {
                    if (! is_array($statement)) {
                        continue;
                    }

                    $statementId = trim((string) ($statement['id'] ?? ''));
                    if ($statementId === '') {
                        continue;
                    }
                    $summary['statements']++;
                    $transactionToken = '';

                    for ($transactionPage = 0; $transactionPage < $maxPages; $transactionPage++) {
                        $transactionResponse = $this->gateway->getTransactionsByStatement(
                            $store,
                            $statementId,
                            $transactionToken,
                            100,
                        );

                        if (! empty($transactionResponse['error'])
                            || (($transactionResponse['code'] ?? null) !== null && (string) $transactionResponse['code'] !== '0')) {
                            $summary['errors']++;
                            $this->setTikTokFinanceScopeStatus(
                                $store,
                                $this->isTikTokFinanceScopeError($transactionResponse) ? 'missing' : 'unknown',
                            );
                            Log::warning('[TikTok Finance] Get statement transactions untuk final settlement gagal', [
                                'store_id' => $store->id,
                                'statement_id' => $statementId,
                                'code' => $transactionResponse['code'] ?? null,
                                'message' => $transactionResponse['message'] ?? $transactionResponse['error'] ?? null,
                            ]);
                            break;
                        }

                        $transactionData = is_array($transactionResponse['data'] ?? null)
                            ? $transactionResponse['data']
                            : [];
                        $transactions = is_array($transactionData['transactions'] ?? null)
                            ? $transactionData['transactions']
                            : [];
                        $paymentStatus = strtoupper(trim((string) (
                            $transactionData['payment_status']
                                ?? $transactionData['status']
                                ?? $statement['payment_status']
                                ?? $statement['status']
                                ?? ''
                        )));

                        // Statement dapat dibuat sebelum payout dibayarkan.
                        // create_time/statement_time pada status non-final
                        // bukan tanggal cair dan tidak boleh dipersist sebagai
                        // settlement_time.
                        if (! in_array($paymentStatus, self::TIKTOK_FINAL_PAYMENT_STATUSES, true)) {
                            $summary['skipped'] += count($transactions);
                            break;
                        }

                        foreach ($transactions as $transaction) {
                            if (! is_array($transaction)) {
                                continue;
                            }
                            $summary['transactions']++;

                            // ORDER is the only statement row that can safely
                            // be posted into an order settlement. Adjustment,
                            // reserve, and ad-payment rows need their own
                            // ledger allocation and are intentionally skipped.
                            if (strtoupper(trim((string) ($transaction['type'] ?? ''))) !== 'ORDER') {
                                $summary['skipped']++;
                                continue;
                            }

                            $orderId = trim((string) ($transaction['order_id'] ?? ''));
                            if ($orderId === '') {
                                $summary['skipped']++;
                                continue;
                            }

                            if (! array_key_exists($orderId, $orders)) {
                                $orders[$orderId] = MarketplaceOrder::query()
                                    ->where('store_id', $store->id)
                                    ->where('channel_order_id', $orderId)
                                    ->first();
                            }
                            $order = $orders[$orderId];
                            if (! $order) {
                                $summary['skipped']++;
                                continue;
                            }

                            $payload = array_merge($transaction, [
                                'order_id' => $orderId,
                                'statement_id' => $statementId,
                                'statement_transaction_id' => $transaction['id'] ?? null,
                                'payment_id' => $statement['payment_id'] ?? null,
                                'payment_status' => $paymentStatus,
                                'payment_time' => $statement['payment_time']
                                    ?? $statement['paid_time']
                                    ?? $transactionData['payment_time']
                                    ?? $transactionData['paid_time']
                                    ?? null,
                                'statement_time' => $statement['statement_time']
                                    ?? $statement['create_time']
                                    ?? $transactionData['create_time']
                                    ?? null,
                                '_is_statement_transaction' => true,
                            ]);
                            // A complete finance payload is not necessarily a
                            // confirmed payout date. The per-order endpoint
                            // can provide SKU statement data without the
                            // statement payment timestamp, so only a populated
                            // settlement_time means this row was already final.
                            $wasFinal = (bool) $order->settlement?->settlement_time;
                            $previousAdCost = round((float) ($order->settlement?->ad_cost ?? 0), 2);
                            $result = $this->persistTikTokFinancePayload(
                                $store,
                                $order,
                                $transactionResponse,
                                $payload,
                                'tiktok_finance_202501_statement_transactions',
                            );
                            if (($result['status'] ?? null) === 'synced') {
                                if (! $wasFinal) {
                                    $summary['synced']++;
                                }
                                $adCost = round((float) ($result['ad_cost'] ?? 0), 2);
                                if ($adCost > 0) {
                                    $summary['ad_costs_total'] += $adCost;
                                    if ($previousAdCost !== $adCost) {
                                        $summary['ad_costs_updated']++;
                                    }
                                }
                            } else {
                                $summary['skipped']++;
                            }
                        }

                        $nextTransactionToken = trim((string) ($transactionData['next_page_token'] ?? ''));
                        if ($nextTransactionToken === '' || $nextTransactionToken === $transactionToken) {
                            break;
                        }
                        $transactionToken = $nextTransactionToken;
                    }
                }

                $nextStatementToken = trim((string) data_get($statementResponse, 'data.next_page_token', ''));
                if ($nextStatementToken === '' || $nextStatementToken === $statementToken) {
                    break;
                }
                $statementToken = $nextStatementToken;
            }
        } catch (\Throwable $e) {
            $summary['errors']++;
            Log::warning('[TikTok Finance] Exception saat mengambil final settlement dari statement', [
                'store_id' => $store->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $summary;
    }

    /**
     * Sinkronkan statement Finance TikTok untuk order lokal dalam satu toko.
     * Endpoint Finance TikTok bekerja per order, sehingga orkestrasi batch perlu
     * tetap berada di service agar tombol UI dan command memakai mapping yang sama.
     *
     * @return array{found:int,processed:int,synced:int,pending:int,skipped:int,errors:int,unsettled_found:int,estimates_updated:int,estimates_unmatched:int,estimate_errors:int,last_processed_id:int|null,message:string}
     */
    public function syncTikTokFinance(
        Store $store,
        ?int $timeFrom = null,
        ?int $timeTo = null,
        bool $missingOnly = false,
        ?callable $progress = null,
        int $limit = 200,
        ?int $beforeId = null,
        bool $syncStatementAdCosts = true,
    ): array {
        $store->loadMissing('channel');
        $channel = strtolower(trim((string) ($store->channel?->code ?? '')));
        if (! in_array($channel, ['tiktok', 'ttk', 'tkt', 'tt'], true)) {
            return [
                'found' => 0,
                'processed' => 0,
                'synced' => 0,
                'pending' => 0,
                'skipped' => 0,
                'errors' => 0,
                'last_processed_id' => null,
                'message' => "Channel {$channel} bukan TikTok Shop.",
            ];
        }

        $limit = max(1, min($limit, 1000));
        $fromDate = $timeFrom !== null
            ? Carbon::createFromTimestamp($timeFrom, config('app.timezone'))->toDateTimeString()
            : null;
        $toDate = $timeTo !== null
            ? Carbon::createFromTimestamp($timeTo, config('app.timezone'))->toDateTimeString()
            : null;

        // Sebagian order lama hanya punya order_date. Gunakan tanggal itu
        // sebagai fallback agar backfill tidak menghilangkan order tersebut.
        $orderDateExpression = 'COALESCE(ordered_at, order_date)';

        $ordersQuery = MarketplaceOrder::query()
            ->where('store_id', $store->id)
            ->when($fromDate !== null, fn ($query) => $query->whereRaw("{$orderDateExpression} >= ?", [$fromDate]))
            ->when($toDate !== null, fn ($query) => $query->whereRaw("{$orderDateExpression} <= ?", [$toDate]))
            ->when($missingOnly, function ($query): void {
                $pendingRefreshAt = now()->subMinutes(self::PENDING_SETTLEMENT_REFRESH_COOLDOWN_MINUTES);

                $query->where(function ($nested) use ($pendingRefreshAt): void {
                    $nested->whereDoesntHave('settlement')
                        ->orWhereHas('settlement', function ($settlement) use ($pendingRefreshAt): void {
                            $settlement->where(function ($pending): void {
                                $pending->where('data_status', '!=', MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE)
                                    ->orWhereNull('data_status')
                                    // TikTok may have complete SKU finance
                                    // data before the statement payment time
                                    // is available. Keep it eligible so the
                                    // statement endpoint can fill the date.
                                    ->orWhereNull('settlement_time');
                            })->where(function ($cooldown) use ($pendingRefreshAt): void {
                                $cooldown->whereNull('synced_at')
                                    ->orWhere('synced_at', '<=', $pendingRefreshAt);
                            });
                        });
                });
            })
            ->when($beforeId !== null, fn ($query) => $query->where('id', '<', $beforeId))
            // Cursor pagination uses the internal monotonic order id. Sorting
            // by the same column prevents a date/id mismatch from skipping
            // orders between TikTok finance batches.
            ->orderByDesc('id')
            ->limit($limit);

        $orders = $ordersQuery->get();
        $estimateSummary = $this->syncTikTokUnsettledEstimates(
            $store,
            $timeFrom,
            $timeTo,
            $orders,
        );
        $summary = [
            'found' => $orders->count(),
            'processed' => 0,
            'synced' => 0,
            'pending' => 0,
            'skipped' => 0,
            'errors' => 0,
            'unsettled_found' => $estimateSummary['found'],
            'estimates_updated' => $estimateSummary['updated'],
            'estimates_unmatched' => $estimateSummary['unmatched'],
            'estimate_errors' => $estimateSummary['errors'],
            'statement_ad_costs_updated' => 0,
            'statement_ad_costs_total' => 0.0,
            'statement_ad_cost_errors' => 0,
            'last_processed_id' => null,
        ];

        $this->reportProgress($progress, [
            'status' => 'running',
            'phase' => 'tiktok_finance',
            'percent' => $summary['found'] > 0 ? 5 : 100,
            'found' => $summary['found'],
            'processed' => 0,
            'synced' => 0,
            'pending' => 0,
            'errors' => 0,
            'label' => $summary['found'] > 0
                ? "Menarik Finance TikTok untuk {$summary['found']} order…"
                : 'Tidak ada order TikTok yang perlu diproses.',
        ]);

        foreach ($orders as $order) {
            $summary['last_processed_id'] = $order->id;

            try {
                $result = $this->syncTikTokOrderFinance($store, $order);
                $status = $result['status'] ?? 'skipped';
                if ($status === 'synced') {
                    $summary['synced']++;
                } elseif ($status === 'pending') {
                    $summary['pending']++;
                } elseif ($status === 'error') {
                    $summary['errors']++;
                } else {
                    $summary['skipped']++;
                }
            } catch (\Throwable $e) {
                $summary['errors']++;
                Log::warning('TikTok Finance batch order gagal', [
                    'store_id' => $store->id,
                    'order_id' => $order->channel_order_id,
                    'error' => $e->getMessage(),
                ]);
            }

            $summary['processed']++;
            $this->reportProgress($progress, [
                'status' => 'running',
                'phase' => 'tiktok_finance',
                'percent' => $summary['found'] > 0
                    ? min(99, (int) round(($summary['processed'] / $summary['found']) * 100))
                    : 100,
                'found' => $summary['found'],
                'processed' => $summary['processed'],
                'synced' => $summary['synced'],
                'pending' => $summary['pending'],
                'errors' => $summary['errors'],
                'last_processed_id' => $summary['last_processed_id'],
                'label' => "Finance TikTok: {$summary['processed']}/{$summary['found']} order diproses…",
            ]);
        }

        // Sementara, ambil biaya GMV Max dari detail statement seller. Jalur
        // ini dipakai untuk biaya yang benar-benar dipotong dari settlement;
        // report Ads API tetap menjadi sumber performa campaign.
        if ($syncStatementAdCosts && $timeFrom !== null && $timeTo !== null) {
            $statementAdCosts = $this->syncTikTokStatementAdCosts($store, $timeFrom, $timeTo);
            $summary['statement_ad_costs_updated'] = $statementAdCosts['updated'];
            $summary['statement_ad_costs_total'] = $statementAdCosts['total'];
            $summary['statement_ad_cost_errors'] = $statementAdCosts['errors'];
        }

        $summary['message'] = "Finance TikTok selesai: {$summary['synced']} settled, {$summary['pending']} belum settled, "
            . "{$summary['estimates_updated']} estimasi diperbarui, {$summary['errors']} error.";

        return $summary;
    }

    /**
     * Sinkronkan biaya GMV Max yang dibukukan di statement settlement TikTok.
     *
     * Get Transactions by Statement v202501 memiliki field khusus:
     * - gmv_max_ad_fee_amount
     * - gmv_max_coupon_fee
     * - cps_shop_ads_commission_tax_amount
     *
     * Nilai ini ditautkan kembali ke settlement order melalui
     * associated_order_id. Jalur ini sengaja hanya memperbarui ad_cost dan
     * snapshot raw; settlement revenue/fee utama tetap mengikuti sync order
     * finance agar perilaku existing tidak berubah.
     *
     * @return array{updated:int,total:float,errors:int,statements:int,transactions:int}
     */
    private function syncTikTokStatementAdCosts(Store $store, int $timeFrom, int $timeTo): array
    {
        $summary = [
            'updated' => 0,
            'total' => 0.0,
            'errors' => 0,
            'statements' => 0,
            'transactions' => 0,
        ];

        $statementToken = '';
        $statementPages = 0;
        $maxPages = 100;

        try {
            do {
                $statementPages++;
                $statementResponse = $this->gateway->getStatements(
                    $store,
                    $timeFrom,
                    $timeTo,
                    $statementToken,
                    100,
                );

                if (! empty($statementResponse['error'])
                    || (($statementResponse['code'] ?? null) !== null && (string) $statementResponse['code'] !== '0')) {
                    $summary['errors']++;
                    Log::warning('[TikTok Finance] Get statements untuk GMV Max gagal', [
                        'store_id' => $store->id,
                        'code' => $statementResponse['code'] ?? null,
                        'message' => $statementResponse['message'] ?? $statementResponse['error'] ?? null,
                    ]);
                    break;
                }

                $statements = data_get($statementResponse, 'data.statements', []);
                if (! is_array($statements)) {
                    $statements = [];
                }

                foreach ($statements as $statement) {
                    if (! is_array($statement)) {
                        continue;
                    }

                    $statementId = trim((string) ($statement['id'] ?? ''));
                    if ($statementId === '') {
                        continue;
                    }

                    $summary['statements']++;
                    $transactionToken = '';
                    $transactionPages = 0;

                    do {
                        $transactionPages++;
                        $transactionResponse = $this->gateway->getTransactionsByStatement(
                            $store,
                            $statementId,
                            $transactionToken,
                            100,
                        );

                        if (! empty($transactionResponse['error'])
                            || (($transactionResponse['code'] ?? null) !== null && (string) $transactionResponse['code'] !== '0')) {
                            $summary['errors']++;
                            Log::warning('[TikTok Finance] Get statement transactions untuk GMV Max gagal', [
                                'store_id' => $store->id,
                                'statement_id' => $statementId,
                                'code' => $transactionResponse['code'] ?? null,
                                'message' => $transactionResponse['message'] ?? $transactionResponse['error'] ?? null,
                            ]);
                            break;
                        }

                        $transactions = data_get($transactionResponse, 'data.transactions', []);
                        if (! is_array($transactions)) {
                            $transactions = [];
                        }

                        foreach ($transactions as $transaction) {
                            if (! is_array($transaction)) {
                                continue;
                            }

                            $summary['transactions']++;
                            $orderId = trim((string) (
                                $transaction['associated_order_id']
                                ?? $transaction['order_id']
                                ?? $transaction['adjustment_order_id']
                                ?? ''
                            ));
                            if ($orderId === '') {
                                continue;
                            }

                            $fees = is_array(data_get($transaction, 'fee_tax_breakdown.fee'))
                                ? data_get($transaction, 'fee_tax_breakdown.fee')
                                : [];
                            $taxes = is_array(data_get($transaction, 'fee_tax_breakdown.tax'))
                                ? data_get($transaction, 'fee_tax_breakdown.tax')
                                : [];
                            $adTax = abs((float) ($fees['cps_shop_ads_commission_tax_amount'] ?? 0))
                                ?: abs((float) ($taxes['cps_shop_ads_commission_tax_amount'] ?? 0));
                            $adCost = round(
                                abs((float) ($fees['gmv_max_ad_fee_amount'] ?? 0))
                                + abs((float) ($fees['gmv_max_coupon_fee'] ?? 0))
                                + $adTax,
                                2,
                            );
                            if ($adCost <= 0) {
                                continue;
                            }

                            $order = MarketplaceOrder::query()
                                ->where('store_id', $store->id)
                                ->where('channel_order_id', $orderId)
                                ->first();
                            $settlement = $order?->settlement;
                            if (! $settlement) {
                                continue;
                            }

                            $raw = is_array($settlement->raw_json) ? $settlement->raw_json : [];
                            $raw['tiktok_statement'] = [
                                'statement_id' => $statementId,
                                'transaction_id' => $transaction['id'] ?? null,
                                'transaction_type' => $transaction['type'] ?? null,
                            ];
                            $raw['tiktok_statement_gmv_max'] = [
                                'ad_fee' => abs((float) ($fees['gmv_max_ad_fee_amount'] ?? 0)),
                                'coupon_fee' => abs((float) ($fees['gmv_max_coupon_fee'] ?? 0)),
                                'ad_tax' => $adTax,
                                'total' => $adCost,
                                'currency' => $transaction['currency'] ?? $settlement->currency,
                            ];

                            if (round((float) $settlement->ad_cost, 2) !== $adCost) {
                                $summary['updated']++;
                            }
                            $summary['total'] += $adCost;
                            $settlement->update([
                                'ad_cost' => $adCost,
                                'raw_json' => $raw,
                            ]);
                        }

                        $nextTransactionToken = trim((string) data_get($transactionResponse, 'data.next_page_token', ''));
                        if ($nextTransactionToken === '' || $nextTransactionToken === $transactionToken) {
                            break;
                        }
                        $transactionToken = $nextTransactionToken;
                    } while ($transactionPages < $maxPages);
                }

                $nextStatementToken = trim((string) data_get($statementResponse, 'data.next_page_token', ''));
                if ($nextStatementToken === '' || $nextStatementToken === $statementToken) {
                    break;
                }
                $statementToken = $nextStatementToken;
            } while ($statementPages < $maxPages);
        } catch (\Throwable $e) {
            $summary['errors']++;
            Log::warning('[TikTok Finance] Exception saat mengambil biaya GMV Max dari statement', [
                'store_id' => $store->id,
                'error' => $e->getMessage(),
            ]);
        }

        $summary['total'] = round($summary['total'], 2);

        return $summary;
    }

    /**
     * Process every TikTok order in the requested window. The per-order
     * statement endpoint is intentionally paged locally so a busy store does
     * not stop at the first 200 orders; the scheduler and manual sync use the
     * same cursor semantics.
     *
     * @return array<string,mixed>
     */
    public function syncTikTokFinanceBatched(
        Store $store,
        ?int $timeFrom = null,
        ?int $timeTo = null,
        bool $missingOnly = false,
        ?callable $progress = null,
        int $limit = 200,
        ?int $statementTimeFrom = null,
    ): array {
        $limit = max(1, min($limit, 1000));
        $totals = [
            'found' => 0,
            'processed' => 0,
            'synced' => 0,
            'pending' => 0,
            'skipped' => 0,
            'errors' => 0,
            'unsettled_found' => 0,
            'estimates_updated' => 0,
            'estimates_unmatched' => 0,
            'estimate_errors' => 0,
            'statement_ad_costs_updated' => 0,
            'statement_ad_costs_total' => 0.0,
            'statement_ad_cost_errors' => 0,
            'statement_settlements_synced' => 0,
            'statement_settlement_errors' => 0,
            'last_processed_id' => null,
        ];
        $beforeId = null;
        $batchNumber = 0;
        $statementBatch = null;
        $effectiveMissingOnly = $missingOnly;

        // Pull authoritative final rows first. Once the statement request
        // succeeds, per-order Finance calls are limited to local incomplete
        // rows and remain a fallback for orders not yet included in a payout.
        if ($timeFrom !== null && $timeTo !== null) {
            // The UI range is primarily an order range. A completed order can
            // enter a statement after that range, so scan statements through
            // today and match them back to local order IDs.
            $statementScanFrom = $statementTimeFrom ?? $timeFrom;
            $statementTimeTo = max($timeTo, now()->timestamp);
            $statementBatch = $this->syncTikTokStatementSettlements($store, $statementScanFrom, $statementTimeTo);
            $totals['statement_settlements_synced'] = (int) ($statementBatch['synced'] ?? 0);
            $totals['statement_settlement_errors'] = (int) ($statementBatch['errors'] ?? 0);
            $totals['statement_ad_costs_updated'] = (int) ($statementBatch['ad_costs_updated'] ?? 0);
            $totals['statement_ad_costs_total'] = (float) ($statementBatch['ad_costs_total'] ?? 0);
            $totals['statement_ad_cost_errors'] = (int) ($statementBatch['errors'] ?? 0);
            $totals['synced'] += $totals['statement_settlements_synced'];
            // A failed authoritative statement scan must be visible as a
            // failed sync; otherwise the per-order fallback can report
            // success while completed payouts were never checked.
            $totals['errors'] += $totals['statement_settlement_errors'];
            $effectiveMissingOnly = (int) ($statementBatch['errors'] ?? 0) === 0;
        }

        while (true) {
            $batchNumber++;
            $baseTotals = $totals;
            $batchProgress = $progress ? function (array $payload) use ($progress, $baseTotals, $batchNumber): void {
                foreach ([
                    'found', 'processed', 'synced', 'pending', 'skipped', 'errors',
                    'unsettled_found', 'estimates_updated', 'estimates_unmatched',
                    'estimate_errors',
                ] as $key) {
                    $payload[$key] = (int) ($baseTotals[$key] ?? 0) + (int) ($payload[$key] ?? 0);
                }

                $payload['batch'] = $batchNumber;
                $payload['label'] = isset($payload['processed'], $payload['found'])
                    ? "Finance TikTok: {$payload['processed']} order diproses (batch {$batchNumber})…"
                    : ($payload['label'] ?? "Finance TikTok batch {$batchNumber}…");

                try {
                    $progress($payload);
                } catch (\Throwable) {
                    // Progress hanya observabilitas; jangan menggagalkan sync.
                }
            } : null;

            $batch = $this->syncTikTokFinance(
                $store,
                $timeFrom,
                $timeTo,
                $effectiveMissingOnly,
                $batchProgress,
                $limit,
                $beforeId,
                false,
            );

            foreach ([
                'found', 'processed', 'synced', 'pending', 'skipped', 'errors',
                'unsettled_found', 'estimates_updated', 'estimates_unmatched',
                'estimate_errors', 'statement_ad_costs_updated',
                'statement_ad_costs_total', 'statement_ad_cost_errors',
            ] as $key) {
                $totals[$key] += $key === 'statement_ad_costs_total'
                    ? (float) ($batch[$key] ?? 0)
                    : (int) ($batch[$key] ?? 0);
            }
            $totals['last_processed_id'] = $batch['last_processed_id'] ?? $totals['last_processed_id'];

            $nextBeforeId = (int) ($batch['last_processed_id'] ?? 0);
            if (($batch['processed'] ?? 0) < $limit || $nextBeforeId <= 0) {
                break;
            }
            if ($beforeId !== null && $nextBeforeId >= $beforeId) {
                Log::warning('TikTok Finance batch berhenti karena cursor tidak maju', [
                    'store_id' => $store->id,
                    'before_id' => $beforeId,
                    'last_processed_id' => $nextBeforeId,
                ]);
                $totals['errors']++;
                break;
            }

            $beforeId = $nextBeforeId;
        }

        $totals['batches'] = $batchNumber;
        $totals['message'] = "Finance TikTok selesai: {$totals['synced']} settled, {$totals['pending']} belum settled, "
            . "{$totals['estimates_updated']} estimasi diperbarui, "
            . "{$totals['statement_settlements_synced']} dari statement, {$totals['errors']} error.";

        return $totals;
    }

    /**
     * Sinkronkan estimasi transaksi TikTok yang belum cair.
     *
     * Get Unsettled Transactions adalah endpoint batch. Ia mengembalikan
     * transaksi order/adjustment dengan nominal estimasi yang dapat berubah,
     * sehingga hasilnya disimpan di MarketplaceOrderIncomeEstimate dan tidak
     * pernah menimpa final_income atau settlement_time.
     *
     * @param  \Illuminate\Support\Collection<int,MarketplaceOrder>  $orders
     * @return array{found:int,updated:int,unmatched:int,errors:int,pages:int}
     */
    private function syncTikTokUnsettledEstimates(
        Store $store,
        ?int $timeFrom,
        ?int $timeTo,
        $orders,
    ): array {
        $summary = [
            'found' => 0,
            'updated' => 0,
            'unmatched' => 0,
            'errors' => 0,
            'pages' => 0,
        ];

        if ($timeFrom === null || $timeTo === null) {
            return $summary;
        }

        $ordersByChannelId = $orders
            ->filter(fn (MarketplaceOrder $order): bool => filled($order->channel_order_id))
            ->keyBy(fn (MarketplaceOrder $order): string => (string) $order->channel_order_id);
        $pageToken = '';
        $maxPages = 100;

        try {
            do {
                $summary['pages']++;
                $response = $this->gateway->getUnsettledTransactions(
                    $store,
                    $timeFrom,
                    $timeTo,
                    $pageToken,
                    100,
                );

                if (! empty($response['error'])
                    || (($response['code'] ?? null) !== null && (string) $response['code'] !== '0')) {
                    $summary['errors']++;
                    Log::warning('[TikTok Finance] Get unsettled transactions gagal', [
                        'store_id' => $store->id,
                        'code' => $response['code'] ?? null,
                        'message' => $response['message'] ?? $response['error'] ?? null,
                    ]);
                    break;
                }

                $transactions = data_get($response, 'data.transactions', []);
                if (! is_array($transactions)) {
                    $transactions = [];
                }

                foreach ($transactions as $transaction) {
                    if (! is_array($transaction)) {
                        continue;
                    }

                    $summary['found']++;
                    $orderId = trim((string) ($transaction['order_id'] ?? ''));
                    $estimatedSettlement = $this->decimalValue(
                        $transaction['est_settlement_amount'] ?? null
                    );

                    // Adjustment-only rows do not map to an order settlement.
                    if ($orderId === '' || $estimatedSettlement === null) {
                        $summary['unmatched']++;
                        continue;
                    }

                    $order = $ordersByChannelId->get($orderId);
                    if (! $order) {
                        $order = MarketplaceOrder::query()
                            ->where('store_id', $store->id)
                            ->where('channel_order_id', $orderId)
                            ->first();
                    }

                    if (! $order) {
                        $summary['unmatched']++;
                        continue;
                    }

                    $settlement = $order->settlement;
                    if ($settlement?->settlement_time) {
                        continue;
                    }

                    MarketplaceOrderIncomeEstimate::updateOrCreate(
                        [
                            'store_id' => $store->id,
                            'channel_order_id' => $orderId,
                        ],
                        [
                            'marketplace_order_id' => $order->id,
                            // Legacy table stores Shopee's pending value as 2.
                            'income_status' => 2,
                            'estimated_escrow_amount' => $estimatedSettlement,
                            'estimated_payout_at' => $this->normalizeShopeeTimestamp(
                                $transaction['estimated_settlement'] ?? null
                            ),
                            'payment_method' => null,
                            'status_description' => $transaction['unsettled_reason'] ?? 'UNSETTLED',
                            'currency' => $transaction['currency'] ?? null,
                            'source_created_at' => $this->normalizeShopeeTimestamp(
                                $transaction['order_create_time'] ?? null
                            ),
                            'synced_at' => now(),
                            'raw_json' => [
                                'source' => 'tiktok_finance_202507_orders_unsettled',
                                'transaction' => $transaction,
                            ],
                        ],
                    );
                    $summary['updated']++;
                }

                $nextPageToken = trim((string) data_get($response, 'data.next_page_token', ''));
                if ($nextPageToken === '' || $nextPageToken === $pageToken) {
                    break;
                }

                $pageToken = $nextPageToken;
            } while ($summary['pages'] < $maxPages);
        } catch (\Throwable $e) {
            $summary['errors']++;
            Log::warning('[TikTok Finance] Exception saat mengambil unsettled transactions', [
                'store_id' => $store->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $summary;
    }

    /**
     * Sync settlement / escrow data per order dari marketplace.
     *
     * Alur: query order eligible → panggil finance API (dengan retry) → validasi
     * response → mapping → updateOrCreate (per order, dalam transaction pendek) →
     * logging → result summary. Detail retry/validasi/mapping/normalisasi nominal
     * & timestamp SENGAJA dipisah ke method privat lain (lihat
     * getEscrowDetailWithRetry(), validateEscrowIncome(), mapEscrowSettlement(),
     * decimalValue(), normalizeShopeeTimestamp()) supaya method ini tetap fokus
     * pada orkestrasi, bukan detail teknis tiap langkah.
     *
     * TIDAK membuat jurnal accounting apa pun (di luar scope Fase 1).
     *
     * @param  Store  $store
     * @param  int|null  $timeFrom  Unix timestamp, filter ordered_at >= ini
     * @param  int|null  $timeTo  Unix timestamp, filter ordered_at <= ini
     * @param  string|null  $orderSn  Kalau diisi, batasi ke satu channel_order_id
     * @param  bool  $resync  Kalau true, SEMUA order (termasuk yang settlement-nya sudah
     *                        final) diproses ulang (updateOrCreate). Kalau false (default),
     *                        order tetap eligible bila: belum ada settlement sama sekali
     *                        dan percobaan terakhir sudah lewat cooldown, ATAU settlement
     *                        ada tapi belum final (settlement_time NULL) dan sudah lewat
     *                        cooldown — lihat PENDING_SETTLEMENT_REFRESH_COOLDOWN_MINUTES.
     * @param  int  $limit  Maks order yang diambil dalam satu pemanggilan (satu batch)
     * @param  int  $afterId  Cursor — hanya ambil order dengan id > afterId (untuk mode --all di command)
     * @param  bool  $newestFirst  Prioritaskan ordered_at terbaru. Hanya aman
     *                              untuk satu batch; jangan digunakan bersama cursor --all.
     * @return array{found:int, processed:int, synced:int, new:int, updated:int, skipped:int, errors:int, last_processed_id:int|null, failed_order_ids:array<int,string>, last_call_meta:array|null, message:string}
     */
    public function syncSettlements(
        Store $store,
        ?int $timeFrom = null,
        ?int $timeTo = null,
        ?string $orderSn = null,
        bool $resync = false,
        int $limit = 200,
        int $afterId = 0,
        bool $waitForRateLimit = false,
        ?callable $progress = null,
        bool $newestFirst = false,
    ): array {
        $driver = $this->gateway;

        $query = MarketplaceOrder::where('store_id', $store->id)
            ->where('id', '>', $afterId)
            ->whereIn('order_status', self::SETTLEMENT_ELIGIBLE_ORDER_STATUSES);

        if ($newestFirst) {
            $query->orderByDesc('ordered_at')->orderByDesc('id');
        } else {
            $query->orderBy('id');
        }

        if (! $resync) {
            // Eligible untuk batch REGULER (bukan --resync) kalau salah satu:
            // (a) belum pernah ada settlement sama sekali — perilaku asli, TIDAK diubah; atau
            // (b) SUDAH ada settlement tapi BELUM FINAL (settlement_time NULL) dan sudah
            //     melewati cooldown (lihat PENDING_SETTLEMENT_REFRESH_COOLDOWN_MINUTES) —
            //     supaya order yang duitnya belum cair saat sync pertama kali TIDAK
            //     terlewat selamanya, tanpa membanjiri API Shopee dengan re-check di
            //     setiap batch/scheduler tick untuk order yang sama.
            // Settlement yang SUDAH final (settlement_time terisi) TIDAK PERNAH masuk
            // cabang (b) — hanya bisa diperbarui lagi lewat --resync eksplisit.
            $cooldownAt = now()->subMinutes(self::PENDING_SETTLEMENT_REFRESH_COOLDOWN_MINUTES);
            $query->where(function ($eligible) use ($store, $cooldownAt) {
                $eligible->where(function ($missing) use ($store, $cooldownAt) {
                    $missing->whereNotExists(function ($q) use ($store) {
                        $q->select(DB::raw(1))
                          ->from('marketplace_order_settlements')
                          ->whereColumn('marketplace_order_settlements.channel_order_id', 'marketplace_orders.channel_order_id')
                          ->where('marketplace_order_settlements.store_id', $store->id);
                    })->where(function ($attempt) use ($cooldownAt) {
                        $attempt->whereNull('marketplace_orders.settlement_sync_last_attempt_at')
                            ->orWhere('marketplace_orders.settlement_sync_last_attempt_at', '<=', $cooldownAt);
                    });
                })->orWhereExists(function ($q) use ($store, $cooldownAt) {
                    $q->select(DB::raw(1))
                      ->from('marketplace_order_settlements')
                      ->whereColumn('marketplace_order_settlements.channel_order_id', 'marketplace_orders.channel_order_id')
                      ->where('marketplace_order_settlements.store_id', $store->id)
                      ->whereNull('marketplace_order_settlements.settlement_time')
                      ->where(function ($synced) use ($cooldownAt) {
                          $synced->whereNull('marketplace_order_settlements.synced_at')
                              ->orWhere('marketplace_order_settlements.synced_at', '<=', $cooldownAt);
                      })
                      ->where(function ($attempt) use ($cooldownAt) {
                          // Error transient pada settlement pending juga harus
                          // menunggu cooldown sebelum dipilih lagi dalam --all.
                          $attempt->whereNull('marketplace_orders.settlement_sync_last_attempt_at')
                              ->orWhere('marketplace_orders.settlement_sync_last_attempt_at', '<=', $cooldownAt);
                      });
                });
            });
        }
        if ($orderSn) {
            $query->where('channel_order_id', $orderSn);
        } else {
            // Abaikan error permanen, tetapi jangan mengunci order selamanya
            // hanya karena API sedang rate-limit, 5xx, atau koneksi putus.
            $query->where(function ($errors) {
                $errors->whereNull('settlement_sync_error_code')
                    ->orWhereIn('settlement_sync_error_code', self::RETRYABLE_SETTLEMENT_ERROR_CODES);
            });
        }
        if ($timeFrom) {
            $query->where('ordered_at', '>=', now()->setTimestamp($timeFrom));
        }
        if ($timeTo) {
            $query->where('ordered_at', '<=', now()->setTimestamp($timeTo));
        }

        $orders  = $query->limit(max(1, $limit))->get();
        $found   = $orders->count();
        $processed = 0;
        $synced  = 0;
        $new     = 0;
        $updated = 0;
        $skipped = 0;
        $errors  = 0;
        $lastProcessedId = null;
        $failedOrderIds  = [];
        // Metadata panggilan API TERAKHIR yang diproses (attempts/http_status/retry_after/
        // duration) — dipakai command untuk --inspect. Untuk mode satu-order (--order),
        // ini otomatis metadata satu-satunya order yang diproses. Untuk batch, ini hanya
        // metadata order terakhir (bukan agregat) — cukup untuk kebutuhan --inspect yang
        // memang dibatasi hanya valid bersama --order (satu order).
        $lastCallMeta = null;
        $safeFound = max(1, $found);

        $this->reportProgress($progress, [
            'status'            => 'running',
            'phase'             => 'batch_start',
            'percent'           => $found > 0 ? 5 : 100,
            'label'             => $found > 0
                ? "Menyiapkan batch settlement ({$found} order)…"
                : 'Tidak ada settlement eligible untuk batch ini.',
            'store_id'          => $store->id,
            'store_name'        => $store->name,
            'found'             => $found,
            'processed'         => 0,
            'synced'            => 0,
            'new'               => 0,
            'updated'           => 0,
            'skipped'           => 0,
            'errors'            => 0,
            'last_processed_id' => null,
        ]);

        foreach ($orders as $order) {
            $processed++;
            $lastProcessedId = $order->id;

            $this->reportProgress($progress, [
                'status'            => 'running',
                'phase'             => 'fetching',
                'percent'           => $found > 0
                    ? min(95, 5 + (int) floor((max(0, $processed - 1) / $safeFound) * 90))
                    : 100,
                'label'             => "Mengambil detail settlement {$processed}/{$found}…",
                'store_id'          => $store->id,
                'store_name'        => $store->name,
                'found'             => $found,
                'processed'         => $processed - 1,
                'synced'            => $synced,
                'new'               => $new,
                'updated'           => $updated,
                'skipped'           => $skipped,
                'errors'            => $errors,
                'last_processed_id' => $lastProcessedId,
                'current_order'     => $order->channel_order_id,
            ]);

            try {
                // Revalidasi status order tepat sebelum API dipanggil
                $order->refresh();
                if (! in_array($order->order_status, self::SETTLEMENT_ELIGIBLE_ORDER_STATUSES, true)) {
                    $skipped++;
                    Log::info("[sync-settlements] Order {$order->channel_order_id} berubah status menjadi {$order->order_status} (tidak eligible untuk escrow), API batal dipanggil.");
                    continue;
                }

                // 1) Panggil API dulu (di luar transaction — request jaringan tidak boleh
                //    menahan transaction database, apalagi di SQLite yang rawan "database
                //    is locked" kalau transaction dibiarkan terbuka lama).
                $retryResult = $this->getEscrowDetailWithRetry(
                    $driver,
                    $store,
                    $order->channel_order_id,
                    $waitForRateLimit,
                    $progress,
                );
                $response = $retryResult['payload'];
                $lastCallMeta = $retryResult['meta'];

                // 2) Validasi response SEBELUM mapping — tidak langsung anggap sukses
                //    hanya karena tidak ada exception.
                $validation = $this->validateEscrowIncome($response);

                if ($validation['status'] === 'skipped') {
                    // Kondisi bisnis (mis. response kosong / belum eligible di sisi Shopee).
                    // Jangan membuat row settlement dummy: nominal 0 dan timestamp order
                    // bukan bukti dana sudah cair. Timestamp percobaan disimpan di order
                    // agar tetap ada cooldown tanpa mencemari laporan settlement.
                    $skipped++;
                    Log::info("[sync-settlements] Order {$order->channel_order_id} dilewati: {$validation['message']}");

                    $order->update(['settlement_sync_last_attempt_at' => now()]);
                    continue;
                }

                if ($validation['status'] === 'error') {
                    $errors++;
                    $failedOrderIds[] = $order->channel_order_id;
                    $errorCode = (string) ($validation['reason'] ?? 'api_error');
                    $retryableCode = $this->retryableSettlementErrorCode($response, $errorCode);
                    Log::warning("[sync-settlements] Order {$order->channel_order_id} gagal validasi ({$errorCode}): {$validation['message']}", [
                        'retryable' => $retryableCode !== null,
                        'http_status' => data_get($response, '_meta.http_status'),
                    ]);

                    // Error transient dicatat untuk observabilitas, tetapi tetap
                    // boleh dipilih lagi setelah cooldown. Error permanen tetap
                    // dikeluarkan dari batch reguler sampai sync eksplisit.
                    $order->update([
                        'settlement_sync_error_code' => $retryableCode ?? $errorCode,
                        'settlement_sync_failed_at' => now(),
                        'settlement_sync_last_attempt_at' => now(),
                    ]);
                    
                    continue;
                }

                // 3) Mapping — terpusat, tidak menyebar fallback di banyak tempat.
                $mapped = $this->mapEscrowSettlement($store, $order, $validation['node'], $response);

                // 3b) Field finansial yang tidak tersedia dari API dicatat (nama kolom lokal
                //     saja, BUKAN payload mentah) — supaya "field hilang" bisa dibedakan dari
                //     "field dikirim bernilai 0" tanpa perlu buka raw_json satu-satu.
                if (! empty($mapped['missing_financial_fields'])) {
                    Log::info("[sync-settlements] Order {$order->channel_order_id} field API hilang", [
                        'store_id' => $store->id,
                        'missing_financial_fields' => $mapped['missing_financial_fields'],
                    ]);
                }

                // 4) Simpan — transaction PENDEK, hanya membungkus operasi database untuk
                //    SATU order ini (bukan seluruh batch), sesuai prinsip: satu error tidak
                //    boleh rollback order lain, dan transaction panjang berbahaya untuk SQLite.
                $wasNew = true;

                DB::transaction(function () use ($store, $order, $mapped, &$wasNew) {
                    // Dicek terlepas dari $resync — dipakai untuk breakdown baru vs
                    // diperbarui di response (kebutuhan UI tombol Sync Settlement),
                    // TIDAK mengubah perilaku upsert/histori yang sudah ada.
                    $lookup = [
                        'store_id' => $store->id,
                        'channel_order_id' => $order->channel_order_id,
                    ];
                    $existing = MarketplaceOrderSettlement::where($lookup)->first();
                    $wasNew   = $existing === null;

                    MarketplaceOrderSettlement::updateOrCreate(
                        $lookup,
                        $mapped['values']
                    );

                    // Log perubahan material baik saat --resync eksplisit MAUPUN saat
                    // refresh otomatis settlement pending (existing tapi settlement_time
                    // sebelumnya NULL) — keduanya adalah "update terhadap row yang sudah
                    // ada" dan sama-sama layak diaudit datanya berubah dari apa ke apa.
                    if ($existing) {
                        $this->logMaterialChanges($order, $existing, $mapped['values']);
                    }

                    // Reset permanent failure jika akhirnya sukses
                    if ($order->settlement_sync_error_code !== null) {
                        $order->update([
                            'settlement_sync_error_code' => null,
                            'settlement_sync_failed_at' => null,
                        ]);
                    }
                    $order->update(['settlement_sync_last_attempt_at' => null]);
                });

                // Simpan status kesiapan finansial order secara eksplisit. Ini hanya
                // penanda kualitas data; belum membuat jurnal accounting.
                $this->financialQuality->refreshOrder($order->fresh());

                $synced++;
                if ($wasNew) {
                    $new++;
                } else {
                    $updated++;
                }

                $this->reportProgress($progress, [
                    'status'            => 'running',
                    'phase'             => 'processing',
                    'percent'           => $found > 0
                        ? min(95, 5 + (int) floor(($processed / $safeFound) * 90))
                        : 100,
                    'label'             => "Memproses settlement {$processed}/{$found}…",
                    'store_id'          => $store->id,
                    'store_name'        => $store->name,
                    'found'             => $found,
                    'processed'         => $processed,
                    'synced'            => $synced,
                    'new'               => $new,
                    'updated'           => $updated,
                    'skipped'           => $skipped,
                    'errors'            => $errors,
                    'last_processed_id' => $lastProcessedId,
                    'current_order'     => $order->channel_order_id,
                ]);

            } catch (\Throwable $e) {
                Log::error("[sync-settlements] Exception order {$order->channel_order_id}: " . $e->getMessage());
                $errors++;
                $failedOrderIds[] = $order->channel_order_id;
            }
        }

        $message = "Settlement — found: {$found}, processed: {$processed}, synced: {$synced} (new: {$new}, updated: {$updated}), skipped: {$skipped}, errors: {$errors}.";

        $logStatus = 'success';
        if ($errors > 0) {
            $logStatus = $synced > 0 ? 'partial_success' : 'failed';
        } elseif ($skipped > 0) {
            $logStatus = 'partial_success';
        }

        $this->reportProgress($progress, [
            'status'            => $logStatus === 'success' ? 'success' : ($logStatus === 'partial_success' ? 'warn' : 'error'),
            'phase'             => 'batch_done',
            'percent'           => 100,
            'label'             => $message,
            'store_id'          => $store->id,
            'store_name'        => $store->name,
            'found'             => $found,
            'processed'         => $processed,
            'synced'            => $synced,
            'new'               => $new,
            'updated'           => $updated,
            'skipped'           => $skipped,
            'errors'            => $errors,
            'last_processed_id' => $lastProcessedId,
            'failed_order_ids'  => array_slice($failedOrderIds, 0, 20),
        ]);

        $this->log($store, 'sync_settlements', $logStatus, $message, [
            'found'              => $found,
            'processed'          => $processed,
            'synced'             => $synced,
            'new'                => $new,
            'updated'            => $updated,
            'skipped'            => $skipped,
            'errors'             => $errors,
            'last_processed_id'  => $lastProcessedId,
            // Dibatasi maksimal 20 supaya log tidak membengkak untuk batch ratusan order.
            'failed_order_ids'   => array_slice($failedOrderIds, 0, 20),
        ]);

        return [
            'found'              => $found,
            'processed'          => $processed,
            'synced'             => $synced,
            'new'                => $new,
            'updated'            => $updated,
            'skipped'            => $skipped,
            'errors'             => $errors,
            'last_processed_id'  => $lastProcessedId,
            'failed_order_ids'   => array_slice($failedOrderIds, 0, 20),
            'last_call_meta'     => $lastCallMeta,
            'message'            => $message,
        ];
    }

    /**
     * Isi waktu pencairan dari endpoint Shopee GetEscrowList.
     *
     * Endpoint ini sengaja dipisahkan dari syncSettlements(): get_escrow_detail
     * dapat mengembalikan nominal lengkap tanpa escrow_release_time. Enrichment
     * ini bersifat idempotent dan non-blocking terhadap sync nominal; kegagalan
     * endpoint release tidak boleh menghapus atau membatalkan settlement yang
     * sudah berhasil disimpan.
     *
     * @return array{found:int, updated:int, matched:int, unmatched:int, pages:int, unsupported:int, errors:int, message:string}
     */
    public function syncReleasedSettlementTimes(
        Store $store,
        ?int $timeFrom = null,
        ?int $timeTo = null,
        int $pageSize = 100,
    ): array {
        $channelCode = strtolower((string) ($store->channel?->code ?? ''));
        if (! in_array($channelCode, ['shopee', 'shp'], true)) {
            return [
                'found' => 0, 'updated' => 0, 'matched' => 0, 'unmatched' => 0,
                'pages' => 0, 'unsupported' => 1, 'errors' => 0,
                'message' => "Channel {$channelCode} belum mendukung endpoint release time.",
            ];
        }

        $to = $timeTo ?? now()->timestamp;
        $from = $timeFrom ?? now()->subDays((int) config('shopee.release_time_lookback_days', 45))->startOfDay()->timestamp;
        if ($from >= $to) {
            return [
                'found' => 0, 'updated' => 0, 'matched' => 0, 'unmatched' => 0,
                'pages' => 0, 'errors' => 0,
                'message' => 'Rentang release time tidak valid.',
            ];
        }

        $pageSize = min(100, max(1, $pageSize));
        $pages = 0;
        $found = 0;
        $updated = 0;
        $matched = 0;
        $unmatched = 0;
        $maxPages = 100;
        $maxWindowSeconds = (15 * 86400) - 1;
        $releaseByOrder = [];

        try {
            for ($windowFrom = $from; $windowFrom <= $to; $windowFrom = $windowTo + 1) {
                $windowTo = min($to, $windowFrom + $maxWindowSeconds);
                $pageNo = 1;

                do {
                    $pages++;
                    $response = $this->gateway->getEscrowList(
                        $store,
                        $windowFrom,
                        $windowTo,
                        $pageNo,
                        $pageSize,
                    );

                    $responseCode = $response['code'] ?? null;
                    if (! empty($response['error'])
                        || ($responseCode !== null && (string) $responseCode !== '0')) {
                        $error = (string) ($response['error'] ?? $responseCode ?? 'unknown');
                        $message = (string) ($response['message'] ?? $error);
                        $unsupported = $error === 'error_not_found';
                        Log::warning('[sync-released-settlements] Endpoint escrow list gagal', [
                            'store_id' => $store->id,
                            'error' => $error,
                            'message' => $message,
                            'window_from' => $windowFrom,
                            'window_to' => $windowTo,
                            'page_no' => $pageNo,
                        ]);

                        return [
                            'found' => $found, 'updated' => $updated, 'matched' => $matched,
                            'unmatched' => $unmatched, 'pages' => $pages,
                            'unsupported' => $unsupported ? 1 : 0,
                            'errors' => $unsupported ? 0 : 1,
                            'message' => $unsupported
                                ? 'Endpoint escrow list tidak tersedia untuk aplikasi Shopee ini; settlement nominal tetap aman.'
                                : "Endpoint escrow list gagal: {$message}",
                        ];
                    }

                    $rows = data_get($response, 'response.escrow_list');
                    if (! is_array($rows)) {
                        $rows = data_get($response, 'escrow_list', []);
                    }

                    $rows = array_values(array_filter($rows, 'is_array'));
                    $found += count($rows);

                    foreach ($rows as $row) {
                        $orderSn = (string) ($row['order_sn'] ?? $row['ordersn'] ?? '');
                        $releaseTime = $this->normalizeShopeeTimestamp(
                            $row['escrow_release_time'] ?? $row['release_time'] ?? null
                        );

                        if ($orderSn === '' || ! $releaseTime) {
                            continue;
                        }

                        if (! isset($releaseByOrder[$orderSn])
                            || $releaseTime->greaterThan($releaseByOrder[$orderSn])) {
                            $releaseByOrder[$orderSn] = $releaseTime;
                        }
                    }

                    $hasMore = (bool) (
                        data_get($response, 'response.more')
                        ?? data_get($response, 'response.has_more')
                        ?? data_get($response, 'more')
                        ?? data_get($response, 'has_more')
                        ?? (count($rows) >= $pageSize)
                    );

                    $pageNo++;
                } while ($hasMore && count($rows) > 0 && $pages < $maxPages);

                if ($pages >= $maxPages) {
                    break;
                }
            }

            foreach ($releaseByOrder as $orderSn => $releaseTime) {
                $settlement = MarketplaceOrderSettlement::where('store_id', $store->id)
                    ->where('channel_order_id', $orderSn)
                    ->first();

                if (! $settlement) {
                    $unmatched++;
                    continue;
                }

                $matched++;
                if (! $settlement->settlement_time
                    || ! $settlement->settlement_time->equalTo($releaseTime)) {
                    $settlement->update(['settlement_time' => $releaseTime]);
                    $updated++;
                }
            }
        } catch (\Throwable $e) {
            // Release-time enrichment bersifat tambahan: jangan mengubah status
            // sync nominal menjadi gagal total ketika API release sedang down.
            Log::warning('[sync-released-settlements] Exception non-blocking', [
                'store_id' => $store->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'found' => $found, 'updated' => $updated, 'matched' => $matched,
                'unmatched' => $unmatched, 'pages' => $pages, 'errors' => 1,
                'message' => 'Enrichment release gagal sementara: ' . $e->getMessage(),
            ];
        }

        return [
            'found' => $found,
            'updated' => $updated,
            'matched' => $matched,
            'unmatched' => $unmatched,
            'pages' => $pages,
            'errors' => 0,
            'unsupported' => 0,
            'message' => "{$updated} settlement ditandai cair dari {$found} record escrow list.",
        ];
    }

    /**
     * Sinkronkan nilai estimasi payout dari Payment GetIncomeDetail.
     *
     * Fase ini sengaja terpisah dari sync escrow final. Estimasi disimpan di
     * marketplace_order_income_estimates dan tidak pernah membuat settlement
     * placeholder atau menimpa final_income/settlement_time.
     *
     * @return array{found:int, updated:int, created:int, unmatched:int, pages:int, errors:int, message:string}
     */
    public function syncIncomeDetails(
        Store $store,
        int $incomeStatus = 2,
        int $pageSize = 100,
        ?callable $progress = null,
        ?int $days = 30,
    ): array {
        $channelCode = strtolower((string) ($store->channel?->code ?? ''));
        if (! in_array($channelCode, ['shopee', 'shp'], true)) {
            return [
                'found' => 0, 'updated' => 0, 'created' => 0, 'unmatched' => 0,
                'pages' => 0, 'errors' => 0,
                'message' => "Channel {$channelCode} belum mendukung income detail.",
            ];
        }

        $pageSize = min(100, max(1, $pageSize));
        $days = min(183, max(1, (int) ($days ?? 30)));
        $dateFrom = now()->subDays($days - 1)->toDateString();
        $dateTo = now()->toDateString();
        $cursor = '';
        $pages = 0;
        $found = 0;
        $updated = 0;
        $created = 0;
        $unmatched = 0;
        $maxPages = 100;

        try {
            do {
                $pages++;
                $response = $this->gateway->getIncomeDetail(
                    $store,
                    $dateFrom,
                    $dateTo,
                    $incomeStatus,
                    $pageSize,
                    $cursor,
                );

                if (! empty($response['error'])
                    || (($response['code'] ?? null) !== null && (string) $response['code'] !== '0')) {
                    $error = (string) ($response['error'] ?? $response['code'] ?? 'unknown');
                    $message = (string) ($response['message'] ?? $error);
                    Log::warning('[sync-income-details] Endpoint gagal', [
                        'store_id' => $store->id,
                        'income_status' => $incomeStatus,
                        'error' => $error,
                        'message' => $message,
                    ]);

                    return [
                        'found' => $found, 'updated' => $updated, 'created' => $created,
                        'unmatched' => $unmatched, 'pages' => $pages, 'errors' => 1,
                        'date_from' => $dateFrom, 'date_to' => $dateTo,
                        'message' => "Income detail gagal: {$message}",
                    ];
                }

                $rows = $this->extractIncomeDetailRows($response);
                $found += count($rows);

                foreach ($rows as $row) {
                    $orderSn = (string) ($row['order_sn'] ?? $row['order_id'] ?? $row['ordersn'] ?? '');
                    $estimated = $this->decimalValue($row['estimated_escrow_amount'] ?? null);

                    if ($orderSn === '' || $estimated === null) {
                        continue;
                    }

                    $order = MarketplaceOrder::where('store_id', $store->id)
                        ->where('channel_order_id', $orderSn)
                        ->first();

                    if (! $order) {
                        $unmatched++;
                        continue;
                    }

                    $settlement = MarketplaceOrderSettlement::where('store_id', $store->id)
                        ->where('channel_order_id', $orderSn)
                        ->first();

                    // Jangan memasukkan kembali data pending ke settlement yang
                    // sudah final/cair.
                    if ($settlement?->settlement_time) {
                        continue;
                    }

                    $lookup = [
                        'store_id' => $store->id,
                        'channel_order_id' => $orderSn,
                    ];
                    $wasCreated = ! MarketplaceOrderIncomeEstimate::where($lookup)->exists();

                    MarketplaceOrderIncomeEstimate::updateOrCreate($lookup, [
                        'marketplace_order_id' => $order->id,
                        'income_status' => $incomeStatus,
                        'estimated_escrow_amount' => $estimated,
                        'estimated_payout_at' => $this->normalizeShopeeTimestamp(
                            $row['estimated_payout_time'] ?? null
                        ),
                        'payment_method' => $row['payment_method'] ?? null,
                        'status_description' => $row['status'] ?? null,
                        'currency' => $row['currency'] ?? null,
                        'source_created_at' => $this->normalizeShopeeTimestamp(
                            $row['creation_date'] ?? null
                        ),
                        'synced_at' => now(),
                        'raw_json' => $row,
                    ]);

                    $wasCreated ? $created++ : $updated++;
                }

                $nextCursor = (string) (
                    data_get($response, 'response.income_detail_list.next_page.cursor')
                    ?? data_get($response, 'income_detail_list.next_page.cursor')
                    ?? data_get($response, 'response.next_cursor')
                    ?? data_get($response, 'response.cursor')
                    ?? data_get($response, 'next_cursor')
                    ?? ''
                );
                $hasMore = data_get($response, 'response.more')
                    ?? data_get($response, 'response.has_more')
                    ?? data_get($response, 'more')
                    ?? data_get($response, 'has_more')
                    ?? ($nextCursor !== '');

                if (! $hasMore || $nextCursor === '' || $nextCursor === $cursor) {
                    break;
                }

                $cursor = $nextCursor;
                $this->reportProgress($progress, [
                    'status' => 'running',
                    'phase' => 'income_detail_page',
                    'percent' => min(99, $pages),
                    'label' => "Mengambil income detail halaman {$pages}…",
                    'store_id' => $store->id,
                ]);
            } while ($pages < $maxPages);
        } catch (\Throwable $e) {
            Log::warning('[sync-income-details] Exception non-blocking', [
                'store_id' => $store->id,
                'income_status' => $incomeStatus,
                'error' => $e->getMessage(),
            ]);

            return [
                'found' => $found, 'updated' => $updated, 'created' => $created,
                'unmatched' => $unmatched, 'pages' => $pages, 'errors' => 1,
                'date_from' => $dateFrom, 'date_to' => $dateTo,
                'message' => 'Income detail gagal sementara: ' . $e->getMessage(),
            ];
        }

        return [
            'found' => $found,
            'updated' => $updated,
            'created' => $created,
            'unmatched' => $unmatched,
            'pages' => $pages,
            'errors' => 0,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'message' => "Income detail: {$updated} diperbarui, {$created} dibuat, {$unmatched} tidak cocok.",
        ];
    }

    /**
     * Normalisasi beberapa bentuk response get_income_detail antar versi API.
     * Hanya array yang berisi order identifier yang dianggap sebagai baris data.
     */
    private function extractIncomeDetailRows(array $response): array
    {
        $candidates = [
            data_get($response, 'response.income_detail_list.list'),
            data_get($response, 'income_detail_list.list'),
            data_get($response, 'response.income_detail'),
            data_get($response, 'response.income_details'),
            data_get($response, 'response.income_detail_list'),
            data_get($response, 'response.list'),
            data_get($response, 'response.data'),
            data_get($response, 'income_detail'),
            data_get($response, 'income_details'),
            data_get($response, 'income_detail_list'),
            data_get($response, 'list'),
            data_get($response, 'data'),
        ];

        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $rows = array_is_list($candidate) ? $candidate : [$candidate];
            $rows = array_values(array_filter($rows, static fn ($row) => is_array($row)
                && ! empty($row['order_sn'] ?? $row['order_id'] ?? $row['ordersn'])));

            if ($rows !== []) {
                return $rows;
            }
        }

        $responseRows = data_get($response, 'response');
        if (is_array($responseRows) && array_is_list($responseRows)) {
            return array_values(array_filter($responseRows, static fn ($row) => is_array($row)
                && ! empty($row['order_sn'] ?? $row['order_id'] ?? $row['ordersn'])));
        }

        return [];
    }

    /**
     * Backfill settlement secara synchronous untuk rentang panjang.
     *
     * Dipakai controller UI agar 1-3 bulan ke belakang bisa dijalankan langsung
     * di request biasa, tanpa queue/background, sambil tetap menghormati cooldown
     * rate limit Shopee dan melanjutkan dari cursor batch berikutnya.
     *
     * @return array{
     *   found:int, processed:int, synced:int, new:int, updated:int, skipped:int, errors:int,
     *   batches:int, last_processed_id:int|null, failed_order_ids:array<int,string>,
     *   duration_ms:float, message:string, status:string
     * }
     */
    public function syncSettlementsBackfill(
        Store $store,
        ?int $timeFrom = null,
        ?int $timeTo = null,
        ?string $orderSn = null,
        bool $resync = false,
        int $limit = 200,
        int $maxBatches = 20,
        int $pauseSeconds = 1,
        ?callable $progress = null,
    ): array {
        $totals = [
            'found'           => 0,
            'processed'       => 0,
            'synced'          => 0,
            'new'             => 0,
            'updated'         => 0,
            'skipped'         => 0,
            'errors'          => 0,
            'batches'         => 0,
            'last_processed_id' => null,
            'failed_order_ids'=> [],
        ];

        $afterId = 0;
        $noProgressStreak = 0;
        $startedAt = microtime(true);
        $maxRuntimeSeconds = max(900, (int) config('shopee.settlement_backfill_max_runtime_seconds', 7200));
        $orderMode = $orderSn !== null && $orderSn !== '';

        $this->reportProgress($progress, [
            'status'     => 'running',
            'phase'      => 'backfill_start',
            'percent'    => 3,
            'label'      => 'Menyiapkan backfill settlement…',
            'store_id'   => $store->id,
            'store_name' => $store->name,
            'batches'    => 0,
            'max_batches'=> $maxBatches,
        ]);

        for ($batch = 1; $batch <= $maxBatches; $batch++) {
            $batchProgress = function (array $payload) use ($progress, $batch, $maxBatches): void {
                if (! $progress) {
                    return;
                }

                $batchPercent = (float) ($payload['percent'] ?? 0);
                $overall = (($batch - 1) / max(1, $maxBatches)) * 100 + ($batchPercent / max(1, $maxBatches));
                $payload['percent'] = (int) min(99, round($overall));
                $payload['batch'] = $batch;
                $payload['max_batches'] = $maxBatches;
                $payload['phase'] = $payload['phase'] ?? 'batch_running';
                $progress($payload);
            };

            $result = $this->syncSettlements(
                $store,
                $timeFrom,
                $timeTo,
                $orderSn,
                $resync,
                $limit,
                $afterId,
                true, // backfill harus menunggu cooldown rate limit, bukan gagal cepat
                $batchProgress,
            );

            $totals['batches'] = $batch;
            $totals['found']     += (int) ($result['found'] ?? 0);
            $totals['processed'] += (int) ($result['processed'] ?? 0);
            $totals['synced']    += (int) ($result['synced'] ?? 0);
            $totals['new']       += (int) ($result['new'] ?? 0);
            $totals['updated']   += (int) ($result['updated'] ?? 0);
            $totals['skipped']   += (int) ($result['skipped'] ?? 0);
            $totals['errors']    += (int) ($result['errors'] ?? 0);
            $totals['failed_order_ids'] = array_values(array_unique(array_merge(
                $totals['failed_order_ids'],
                $result['failed_order_ids'] ?? []
            )));
            $totals['last_processed_id'] = $result['last_processed_id'] ?? $totals['last_processed_id'];

            if (($result['processed'] ?? 0) === 0) {
                break;
            }

            if ($orderMode) {
                break;
            }

            $madeProgress = (($result['synced'] ?? 0) > 0) || (($result['last_processed_id'] ?? 0) > $afterId);
            $noProgressStreak = $madeProgress ? 0 : ($noProgressStreak + 1);
            $afterId = max($afterId, (int) ($result['last_processed_id'] ?? $afterId));

            if ($noProgressStreak >= 2) {
                break;
            }

            if ((microtime(true) - $startedAt) >= $maxRuntimeSeconds) {
                break;
            }

            if ($batch < $maxBatches && $pauseSeconds > 0) {
                sleep($pauseSeconds);
            }
        }

        $durationMs = (microtime(true) - $startedAt) * 1000;
        $message = "Settlement backfill — found: {$totals['found']}, processed: {$totals['processed']}, synced: {$totals['synced']} (new: {$totals['new']}, updated: {$totals['updated']}), skipped: {$totals['skipped']}, errors: {$totals['errors']}, batches: {$totals['batches']}.";
        $status = $totals['errors'] > 0 ? ($totals['synced'] > 0 ? 'partial_success' : 'failed') : 'success';

        $this->reportProgress($progress, [
            'status'            => $status === 'success' ? 'success' : ($status === 'partial_success' ? 'warn' : 'error'),
            'phase'             => 'backfill_done',
            'percent'           => 100,
            'label'             => $message,
            'store_id'          => $store->id,
            'store_name'        => $store->name,
            'found'             => $totals['found'],
            'processed'         => $totals['processed'],
            'synced'            => $totals['synced'],
            'new'               => $totals['new'],
            'updated'           => $totals['updated'],
            'skipped'           => $totals['skipped'],
            'errors'            => $totals['errors'],
            'batches'           => $totals['batches'],
            'max_batches'       => $maxBatches,
            'last_processed_id' => $totals['last_processed_id'],
            'failed_order_ids'  => array_slice($totals['failed_order_ids'], 0, 20),
        ]);

        return [
            'found'              => $totals['found'],
            'processed'          => $totals['processed'],
            'synced'             => $totals['synced'],
            'new'                => $totals['new'],
            'updated'            => $totals['updated'],
            'skipped'            => $totals['skipped'],
            'errors'             => $totals['errors'],
            'batches'            => $totals['batches'],
            'last_processed_id'  => $totals['last_processed_id'],
            'failed_order_ids'   => array_slice($totals['failed_order_ids'], 0, 20),
            'duration_ms'        => round($durationMs, 2),
            'status'             => $status,
            'message'            => $message,
        ];
    }

    /**
     * Panggil getEscrowDetail() sekali setelah channel menyelesaikan retry internal.
     * Status HTTP tetap dibawa untuk klasifikasi error dan observabilitas.
     */
    /**
     * @return array{payload:array, meta:array{attempts:int, http_status:mixed, retry_after:mixed, token_refreshed:null, duration_ms:float}}
     */
    private function getEscrowDetailWithRetry(
        MarketplaceApiGateway $driver,
        Store $store,
        string $orderSn,
        bool $waitForRateLimit = false,
        ?callable $progress = null,
    ): array
    {
        // Retry transient dilakukan satu kali di lapisan channel
        // (ShopeeChannel::resilientRequest). Wrapper ini hanya untuk instrumentasi;
        // retry kedua di sini sebelumnya dapat memicu sampai enam panggilan API
        // untuk satu order yang sama.
        $startedAt = hrtime(true);
        $attempts = 1;

        try {
            $response = $driver->getEscrowDetail($store, $orderSn);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $response = [
                'error'   => 'connection_exception',
                'message' => $e->getMessage(),
                '_meta'   => ['http_status' => null, 'retry_after' => null],
            ];
        }

        $durationMs = (hrtime(true) - $startedAt) / 1_000_000;

        return [
            // Payload API asli (ShopeeChannel::withHttpMeta() masih menyisipkan _meta di
            // sini) — TIDAK diubah, supaya validateEscrowIncome()/mapEscrowSettlement()
            // yang sudah ada tidak perlu berubah. _meta di payload ini TIDAK PERNAH ikut
            // ke raw_json (mapEscrowSettlement() hanya mengambil node order_income).
            'payload' => $response,
            'meta'    => [
                'attempts'    => $attempts,
                'http_status' => $response['_meta']['http_status'] ?? null,
                'retry_after' => $response['_meta']['retry_after'] ?? null,
                // SENGAJA null ("tidak diketahui"), BUKAN false. ShopeeChannel belum
                // menyediakan sinyal aman untuk mendeteksi refresh token benar-benar
                // terjadi (menebak dari perubahan token_expires_at berisiko salah, mis.
                // race condition antar proses). Keputusan UAT 23 Juli 2026: jangan klaim
                // false tanpa instrumentasi pasti — caller (command --inspect) menampilkan
                // "unknown/not instrumented" untuk nilai null ini.
                'token_refreshed' => null,
                'duration_ms' => round($durationMs, 2),
            ],
        ];
    }

    /**
     * Validasi response get_escrow_detail SEBELUM mapping. Tidak menentukan kondisi
     * bisnis berdasarkan pencocokan string bebas — mengecek field 'error' resmi
     * Shopee dan struktur node finansial secara eksplisit.
     *
     * @return array{status:'ok'|'skipped'|'error', node?:array, reason?:string, message?:string}
     */
    private function validateEscrowIncome(array $response): array
    {
        if (! empty($response['error'])) {
            return [
                'status'  => 'error',
                'reason'  => (string) $response['error'],
                'message' => (string) ($response['message'] ?? $response['error']),
            ];
        }

        $node = $response['response']['order_income'] ?? $response['response'] ?? null;

        if (! is_array($node)) {
            return [
                'status'  => 'error',
                'reason'  => 'invalid_structure',
                'message' => 'Struktur response finansial tidak ditemukan (response / response.order_income bukan array).',
            ];
        }

        if (empty($node)) {
            // Response kosong TANPA error eksplisit — bukan berarti settlement bernilai
            // nol. Paling mungkin: order belum eligible di sisi Shopee walau status lokal
            // sudah eligible. Dicatat sebagai skipped, BUKAN disimpan sebagai settlement 0.
            return [
                'status'  => 'skipped',
                'reason'  => 'empty_income',
                'message' => 'Response finansial kosong — order kemungkinan belum eligible di sisi Shopee, atau field order_income tidak dikembalikan.',
            ];
        }

        $hasPrimarySignal = array_key_exists('final_income', $node)
            || array_key_exists('escrow_amount', $node)
            || array_key_exists('order_sn', $node);

        if (! $hasPrimarySignal) {
            return [
                'status'  => 'error',
                'reason'  => 'missing_primary_fields',
                'message' => 'Tidak ada field final_income/escrow_amount/order_sn di response — struktur tidak dikenali (perlu verifikasi ulang ke dokumentasi resmi).',
            ];
        }

        return ['status' => 'ok', 'node' => $node];
    }

    /**
     * Mapping terpusat dari node finansial Shopee (`order_income`) ke kolom
     * `marketplace_order_settlements`. SEMUA fallback field (a ?? b ?? c) ada di SATU
     * tempat ini, bukan menyebar.
     *
     * KOREKSI MAPPING BERBASIS UAT NYATA (23 Juli 2026) — order `2607181DCXQSBW`,
     * toko Greatfit.id (store_id=5), lewat `--inspect`. Fallback lama (asumsi, belum
     * pernah diverifikasi) DIPERTAHANKAN sebagai compatibility guard untuk kemungkinan
     * variasi response order/versi API lain — bukan dihapus, hanya diberi prioritas
     * lebih rendah dari field yang sudah terbukti nyata. Ringkasan keputusan:
     *  - buyer_payment_amount: `buyer_total_amount` TERVERIFIKASI ada (81912 di UAT)
     *    dan harus jadi prioritas utama. Field lama seperti `buyer_payment_amount`
     *    / `buyer_paid_amount` hanya fallback kompatibilitas bila response lama
     *    belum mengirim `buyer_total_amount`.
     *  - seller_voucher: `voucher_from_seller` TERVERIFIKASI ada (200 di UAT).
     *  - transaction_fee: Kombinasi `seller_transaction_fee` (beban seller) dan 
     *    `seller_order_processing_fee` (Biaya Penanganan Pesanan). SENGAJA TIDAK
     *    memakai `buyer_transaction_fee` atau `credit_card_transaction_fee` (beban pembeli).
     *    sebagai fallback — biaya pembeli tidak boleh masuk laporan biaya seller.
     *  - activity_fee: HANYA mewakili AMS commission (`order_ams_commission_fee`).
     *    `campaign_fee` SENGAJA TIDAK dipakai — dianggap konsep berbeda sampai terbukti
     *    sebaliknya; tetap tersimpan apa adanya di raw_json, kandidat kolom terpisah di
     *    fase berikutnya (TIDAK dibuat di koreksi ini).
     *  - final_income: `escrow_amount` TERVERIFIKASI ada (68456 di UAT). `final_income`
     *    tidak pernah muncul di response nyata — fallback ini pada dasarnya jadi primary.
     *  - affiliate_fee & shipping_insurance_fee: disimpan dari field pengganti yang
     *    umum dipakai API/response mentah bila tersedia, supaya kolom baru tetap terisi
     *    tanpa merusak backward compatibility kalau field belum ada.
     *  - seller_coin_cash_back: `seller_coin_cash_back` sendiri TERVERIFIKASI ada di UAT
     *    (field asli persis nama kolom lokal) — diprioritaskan di atas fallback lama.
     *  - commission_fee, service_fee, actual_shipping_fee, shopee_shipping_rebate,
     *    reverse_shipping_fee, drc_adjustable_refund, escrow_tax: TIDAK diubah — field
     *    utamanya sudah terbukti tepat di UAT.
     *  - settlement_time: TIDAK diubah (lihat docblock di bawah, sumbernya belum
     *    terbukti dari UAT ini — order yang diuji belum ada timestamp pencairan).
     *
     * ad_cost (TECHNICAL DEBT): kolom ini ada di skema tapi SENGAJA TIDAK dipetakan dari
     * field mana pun di sini. Belum ada field di get_escrow_detail yang terverifikasi
     * sebagai sumbernya — JANGAN diisi pakai campaign_fee, AMS fee, atau biaya lain
     * tanpa verifikasi konsep dulu. Kolom tetap default sesuai skema.
     *
     * `raw_json` HANYA berisi node finansial asli Shopee (`$income`) — TIDAK
     * mengandung `_meta` (metadata HTTP internal).
     *
     * @return array{values: array, missing_financial_fields: array<int,string>}
     */
    private function mapEscrowSettlement(Store $store, MarketplaceOrder $order, array $income, array $rawResponse): array
    {
        $rootResponse = $rawResponse['response'] ?? [];

        $settlementTime = $this->normalizeShopeeTimestamp($income['escrow_release_time'] ?? null)
            ?? $this->normalizeShopeeTimestamp($rootResponse['escrow_release_time'] ?? null)
            ?? $this->normalizeShopeeTimestamp($income['settlement_time'] ?? null);

        // Melacak kolom mana yang nilainya "field tidak tersedia dari API" (BUKAN
        // "field dikirim bernilai 0") — dipakai untuk observability (missing_financial_fields
        // di sync log), supaya dua kondisi ini tidak tercampur padahal keduanya sama-sama
        // tersimpan sebagai 0.00 di kolom NOT NULL (lihat docblock nn()).
        $missingFields = [];
        $val = function (string $localColumn, ?string $decimal) use (&$missingFields): string {
            if ($decimal === null) {
                $missingFields[] = $localColumn;
            }
            return $this->nn($decimal);
        };

        $quality = $this->financialQuality->assessSettlement($income);

        $values = [
            'store_id'   => $store->id,
            'order_id'   => $order->id,

            // Pembayaran customer (Subtotal Pesanan / Harga Produk yg diakui seller sbg gross)
            'buyer_payment_amount'  => $val('buyer_payment_amount', $this->decimalValue(
                $income['buyer_total_amount'] ?? $income['buyer_paid_amount'] ?? $income['buyer_payment_amount'] ?? $income['order_selling_price'] ?? null
            )),

            // Fee marketplace
            'commission_fee'        => $val('commission_fee', $this->decimalValue($income['commission_fee'] ?? null)),
            'service_fee'           => $val('service_fee', $this->decimalValue($income['service_fee'] ?? null)),
            'transaction_fee'       => $val('transaction_fee', $this->decimalValue(
                ($income['seller_transaction_fee'] ?? 0) + ($income['seller_order_processing_fee'] ?? 0) ?: ($income['transaction_fee'] ?? null)
            )),
            'affiliate_fee'         => $val('affiliate_fee', $this->decimalValue(
                $income['affiliate_fee'] ?? $income['affiliate_commission_fee'] ?? $income['affiliate_commission'] ?? $income['seller_affiliate_fee'] ?? null
            )),

            // Voucher & diskon
            'seller_voucher'        => $val('seller_voucher', $this->decimalValue(
                $income['voucher_from_seller'] ?? $income['seller_voucher_rebate'] ?? $income['seller_voucher'] ?? null
            )),
            'seller_coin_cash_back' => $val('seller_coin_cash_back', $this->decimalValue(
                $income['seller_coin_cash_back'] ?? $income['seller_absorbed_coin_discount'] ?? null
            )),

            // Ongkir
            'actual_shipping_fee'   => $val('actual_shipping_fee', $this->decimalValue($income['actual_shipping_fee'] ?? $income['estimated_shipping_fee'] ?? null)),
            'shipping_fee_subsidy'  => $val('shipping_fee_subsidy', $this->decimalValue($income['shopee_shipping_rebate'] ?? $income['shipping_fee_rebate'] ?? null)),
            'reverse_shipping_fee'  => $val('reverse_shipping_fee', $this->decimalValue($income['reverse_shipping_fee'] ?? null)),
            'shipping_insurance_fee' => $val('shipping_insurance_fee', $this->decimalValue(
                $income['shipping_insurance_fee']
                    ?? $income['shipping_insurance']
                    ?? $income['insurance_fee']
                    ?? $income['premi']
                    ?? $income['delivery_seller_protection_fee_premium_amount']
                    ?? $income['shipping_seller_protection_fee_amount']
                    ?? null
            )),

            // Campaign & lainnya — activity_fee = AMS commission SAJA (lihat docblock).
            'activity_fee'          => $val('activity_fee', $this->decimalValue(
                $income['order_ams_commission_fee'] ?? $income['ams_commission_fee'] ?? $income['activity_fee'] ?? null
            )),
            'drc_adjustable_refund' => $val('drc_adjustable_refund', $this->decimalValue($income['drc_adjustable_refund'] ?? $income['seller_return_refund_amount'] ?? null)),
            'escrow_tax'            => $val('escrow_tax', $this->decimalValue($income['escrow_tax'] ?? null)),

            // Dana cair
            'final_income'          => $val('final_income', $this->decimalValue($income['final_income'] ?? $income['escrow_amount'] ?? null)),
            'settlement_time'       => $settlementTime, // NULLABLE — null tetap null, TIDAK di-track sebagai missing_financial_fields (memang boleh null)

            'synced_at' => now(),
            'raw_json'  => $income, // murni payload Shopee, TANPA _meta
            'data_status' => $quality['status'],
            'data_quality_flags' => array_merge($quality['flags'], [
                'source' => 'escrow_detail',
            ]),
            'data_checked_at' => now(),
        ];

        return [
            'values' => $values,
            'missing_financial_fields' => $missingFields,
        ];
    }

    /**
     * "Not-null guard" — SEMUA 15 kolom fee/nominal di marketplace_order_settlements
     * (buyer_payment_amount s/d final_income) adalah NOT NULL di skema saat ini
     * (default '0', TANPA ->nullable() — lihat migration
     * 2026_06_09_013006_create_marketplace_order_settlements_table.php). Insert NULL
     * eksplisit ke kolom ini akan gagal dengan integrity error.
     *
     * decimalValue() SENGAJA tetap mengembalikan null murni untuk "field tidak
     * tersedia dari API" (Koreksi 6) — itu perilaku yang benar & unit-testable
     * secara independen. Guard di sini HANYA memaksa null -> '0.00' di titik
     * PENYIMPANAN, semata-mata karena keterbatasan skema kolom NOT NULL yang
     * sudah ada — BUKAN karena secara semantik "tidak tersedia" == "nol".
     *
     * TECHNICAL DEBT (dicatat, bukan diperbaiki di Fase 1 — di luar scope migration
     * yang disetujui): kalau distingsi "field tidak tersedia" vs "fee memang 0"
     * benar-benar dibutuhkan untuk rekonsiliasi, ke-15 kolom ini perlu migration
     * terpisah untuk dijadikan nullable, disertai keputusan bisnis dulu.
     */
    private function nn(?string $value): string
    {
        return $value ?? '0.00';
    }

    /**
     * Normalisasi nilai nominal finansial dari response API menjadi string decimal
     * aman untuk disimpan (kolom di-cast 'decimal:2' oleh Eloquent).
     *
     * - null / '' → null (BUKAN otomatis 0 — "field tidak tersedia" beda makna
     *   dengan "fee bernilai 0")
     * - int/float/string numerik → string decimal 2 digit
     * - string non-numerik → dianggap invalid, melempar exception (bukan disulap jadi 0)
     *
     * Pakai bcmath (fixed-point, tanpa presisi float) kalau tersedia; fallback ke
     * sprintf kalau bcmath tidak terpasang (bukan dependency wajib project ini).
     */
    private function decimalValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            if (! is_numeric($trimmed)) {
                throw new \UnexpectedValueException("Nilai nominal bukan angka valid: \"{$value}\"");
            }
            $value = $trimmed;
        } elseif (! is_int($value) && ! is_float($value)) {
            throw new \UnexpectedValueException('Nilai nominal harus null, int, float, atau string numerik.');
        }

        if (function_exists('bcadd')) {
            return bcadd((string) $value, '0', 2);
        }

        // Fallback tanpa bcmath — tetap dijalankan lewat string formatting, bukan
        // dipakai untuk KALKULASI (hanya pembulatan tampilan/penyimpanan akhir).
        return sprintf('%.2f', (float) $value);
    }

    /**
     * Normalisasi timestamp dari Shopee (get_escrow_detail belum diverifikasi resmi
     * apakah selalu epoch detik — lihat AUDIT_FASE1_RANCANGAN_FINAL.md Bagian 10).
     *
     * - null / '' / non-numeric → null
     * - 0 → null (dianggap "tidak ada", bukan epoch 1970-01-01 yang valid secara bisnis)
     * - epoch detik wajar (<=10 digit) → dipakai apa adanya
     * - epoch lebih dari 10 digit → DIASUMSIKAN milidetik, dibagi 1000 (heuristik,
     *   diberi komentar jelas karena belum terverifikasi ke response asli)
     */
    private function normalizeShopeeTimestamp(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        $intValue = (int) $value;

        if ($intValue === 0) {
            return null;
        }

        if (abs($intValue) > 9_999_999_999) {
            $intValue = intdiv($intValue, 1000);
        }

        try {
            return Carbon::createFromTimestamp($intValue, config('app.timezone'));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Log (bukan tabel histori permanen — sengaja ditunda, lihat scope Fase 1)
     * perubahan pada field material saat --resync menimpa settlement yang sudah ada.
     * Hanya field finansial numerik yang dicatat — TIDAK ADA data pembeli/token.
     */
    private function logMaterialChanges(MarketplaceOrder $order, MarketplaceOrderSettlement $existing, array $newValues): void
    {
        $changed = [];

        foreach (self::MATERIAL_SETTLEMENT_FIELDS as $field) {
            $oldVal = (string) $existing->{$field};
            $newVal = (string) ($newValues[$field] ?? '');

            if ($oldVal !== $newVal) {
                $changed[$field] = ['old' => $oldVal, 'new' => $newVal];
            }
        }

        if (! empty($changed)) {
            // Bisa dipicu oleh --resync eksplisit ATAU refresh otomatis settlement yang
            // sebelumnya belum final (settlement_time NULL) — keduanya sama-sama "update
            // terhadap row existing", jadi pesan log tidak mengasumsikan salah satu saja.
            Log::info("[sync-settlements] Nilai settlement order {$order->channel_order_id} berubah (update terhadap row existing)", [
                'store_id' => $order->store_id,
                'changed'  => $changed,
            ]);
        }
    }

    /**
     * Sync campaign ads dari Shopee Ads API ke marketplace_ad_campaigns.
     *
     * Langkah:
     *  1. Cek toggle info (apakah ads aktif)
     *  2. Ambil semua campaign ID via get_product_level_campaign_id_list (auto-paginate)
     *  3. Ambil setting info (nama, status, tipe) via get_product_level_campaign_setting_info
     *  4. Ambil performa harian via get_product_campaign_daily_performance
     *  5. Merge + upsert ke DB
     *
     * @param  string  $dateFrom  Format YYYY-MM-DD
     * @param  string  $dateTo    Format YYYY-MM-DD
     * @return array{synced: int, skipped: int, errors: int, message: string}
     */
    public function syncAdCampaigns(Store $store, string $dateFrom, string $dateTo): array
    {
        $driver = $this->gateway;
        $synced = $skipped = $errors = 0;

        // Shopee Ads API pakai format tanggal DD-MM-YYYY
        $startDDMMYYYY = Carbon::parse($dateFrom)->format('d-m-Y');
        $endDDMMYYYY   = Carbon::parse($dateTo)->format('d-m-Y');

        // ── 1. Cek toggle info ────────────────────────────────────────────────
        $toggleRes = $driver->getShopToggleInfo($store);
        if (! empty($toggleRes['error'])) {
            $errCode = $toggleRes['error'] ?? 'unknown';
            $errMsg  = $toggleRes['message'] ?? $errCode;
            if (str_starts_with((string) $errCode, 'error_auth')) {
                throw new \RuntimeException("Token expired — silakan re-authorize toko ini. ({$errCode})");
            }
            // Jika endpoint tidak tersedia / shop belum aktifkan ads — lanjut saja, bukan fatal
            Log::warning("getShopToggleInfo error store #{$store->id}: {$errMsg}");
        } else {
            $adsEnabled = data_get($toggleRes, 'response.is_ads_on', null);
            if ($adsEnabled === false) {
                return [
                    'synced'  => 0, 'skipped' => 0, 'errors' => 0,
                    'message' => 'Iklan di toko ini sedang dinonaktifkan (toggle off).',
                ];
            }
        }

        // ── 2. Ambil semua campaign ID (auto-paginate) ────────────────────────
        $campaignIds = [];
        $pageNo      = 1;

        do {
            $res = $driver->getCampaignIdList($store, $pageNo, 100);

            if (! empty($res['error'])) {
                $errCode = $res['error'] ?? 'unknown';
                $errMsg  = $res['message'] ?? $errCode;
                $detail  = json_encode($res, JSON_UNESCAPED_UNICODE);
                $this->log($store, 'sync_ad_campaigns', 'failed', "getCampaignIdList error: {$errMsg}", $res);

                if (str_starts_with((string) $errCode, 'error_auth')) {
                    throw new \RuntimeException("Token expired — silakan re-authorize toko ini. ({$errCode})");
                }
                if (in_array($errCode, ['error_not_found', 'error_param'])) {
                    return [
                        'synced'  => 0, 'skipped' => 0, 'errors' => 0,
                        'message' => 'Belum ada campaign iklan di toko ini.',
                    ];
                }
                throw new \RuntimeException("Gagal ambil daftar campaign: {$errMsg} | {$detail}");
            }

            // Response key: campaign_list (array of {campaign_id, ad_type})
            $list        = data_get($res, 'response.campaign_list', []);
            $ids         = array_column($list, 'campaign_id');
            $campaignIds = array_merge($campaignIds, array_map('intval', $ids));

            $hasMore = (bool) data_get($res, 'response.has_next_page', false);
            $pageNo++;
        } while ($hasMore && $pageNo <= 20);

        if (empty($campaignIds)) {
            $this->log($store, 'sync_ad_campaigns', 'success', 'Tidak ada campaign.', []);
            return ['synced' => 0, 'skipped' => 0, 'errors' => 0, 'message' => 'Tidak ada campaign iklan ditemukan.'];
        }

        // ── 3. Ambil performa harian dalam batch 50 ──────────────────────────
        // Response: response.campaign_list[].{campaign_id, ad_name, ad_type,
        //   campaign_placement, metrics_list[].{impression, clicks, expense,
        //   broad_gmv, broad_order, direct_gmv, direct_order, ctr, cr, cpc}}
        $perfMap    = []; // campaign_id => {metrics + meta} (rollup rentang)
        $dailyRows  = []; // baris harian mentah untuk marketplace_ad_campaign_dailies
        $perfErrors = 0;
        foreach (array_chunk($campaignIds, 50) as $chunk) {
            $perfRes = $driver->getCampaignDailyPerformance($store, $chunk, $startDDMMYYYY, $endDDMMYYYY);
            if (! empty($perfRes['error'])) {
                Log::warning("getCampaignDailyPerformance error store #{$store->id}: " .
                    ($perfRes['message'] ?? $perfRes['error']));
                $perfErrors++;
                continue;
            }

            foreach (data_get($perfRes, 'response.campaign_list', []) as $row) {
                $cid = (string) ($row['campaign_id'] ?? '');
                if (! $cid) continue;

                if (! isset($perfMap[$cid])) {
                    $perfMap[$cid] = [
                        'ad_name'            => $row['ad_name'] ?? null,
                        'ad_type'            => $row['ad_type'] ?? null,
                        'campaign_placement' => $row['campaign_placement'] ?? null,
                        'expense'     => 0, 'impression' => 0, 'clicks' => 0,
                        'broad_order' => 0, 'broad_gmv'  => 0, 'direct_gmv' => 0,
                        'direct_order'=> 0, 'cpc_sum'    => 0, 'days'       => 0,
                    ];
                }

                foreach ($row['metrics_list'] ?? [] as $d) {
                    $perfMap[$cid]['expense']      += (float) ($d['expense'] ?? 0);
                    $perfMap[$cid]['impression']   += (int)   ($d['impression'] ?? 0);
                    $perfMap[$cid]['clicks']       += (int)   ($d['clicks'] ?? 0);
                    $perfMap[$cid]['broad_order']  += (int)   ($d['broad_order'] ?? 0);
                    $perfMap[$cid]['broad_gmv']    += (float) ($d['broad_gmv'] ?? 0);
                    $perfMap[$cid]['direct_gmv']   += (float) ($d['direct_gmv'] ?? 0);
                    $perfMap[$cid]['direct_order'] += (int)   ($d['direct_order'] ?? 0);
                    $perfMap[$cid]['cpc_sum']      += (float) ($d['cpc'] ?? 0);
                    $perfMap[$cid]['days']++;

                    // ── Simpan baris harian mentah (grain terkecil) ──────────
                    $rawDate = $d['date'] ?? $d['report_date'] ?? null;
                    $date    = $this->parseAdMetricDate($rawDate);
                    if ($date === null) continue; // tanpa tanggal tak bisa disimpan per hari

                    $key = $cid . '|' . $date;
                    if (! isset($dailyRows[$key])) {
                        $dailyRows[$key] = [
                            'store_id'            => $store->id,
                            'channel_campaign_id' => $cid,
                            'date'                => $date,
                            'ad_type'             => $row['ad_type'] ?? null,
                            'impressions'         => 0, 'clicks' => 0, 'expense' => 0,
                            'broad_order'         => 0, 'broad_gmv' => 0,
                            'direct_order'        => 0, 'direct_gmv' => 0,
                            'cpc'                 => null,
                        ];
                    }
                    $dailyRows[$key]['impressions']  += (int)   ($d['impression'] ?? 0);
                    $dailyRows[$key]['clicks']       += (int)   ($d['clicks'] ?? 0);
                    $dailyRows[$key]['expense']      += (float) ($d['expense'] ?? 0);
                    $dailyRows[$key]['broad_order']  += (int)   ($d['broad_order'] ?? 0);
                    $dailyRows[$key]['broad_gmv']    += (float) ($d['broad_gmv'] ?? 0);
                    $dailyRows[$key]['direct_order'] += (int)   ($d['direct_order'] ?? 0);
                    $dailyRows[$key]['direct_gmv']   += (float) ($d['direct_gmv'] ?? 0);
                    if (isset($d['cpc'])) $dailyRows[$key]['cpc'] = (float) $d['cpc'];
                }
            }
        }

        // ── 3b. Ambil item_id produk per campaign (product ads) ───────────────
        // Endpoint: get_product_level_campaign_setting_info dengan info_type_list=1,2,3,4.
        // Path setting terverifikasi dari API nyata (lihat parseCampaignSetting()).
        // Kegagalan setting TIDAK menggagalkan sync performa (partial-failure aman).
        $settingMap = []; // channel_campaign_id => parsed setting
        foreach (array_chunk($campaignIds, 50) as $chunk) {
            try {
                $setRes = $driver->getCampaignSettingInfo($store, $chunk, [1, 2, 3, 4]);
            } catch (\Throwable $e) {
                Log::warning("getCampaignSettingInfo error store #{$store->id}: " . $e->getMessage());
                continue;
            }
            if (! empty($setRes['error'])) {
                Log::warning("getCampaignSettingInfo error store #{$store->id}: " .
                    ($setRes['message'] ?? $setRes['error']));
                continue;
            }
            foreach (data_get($setRes, 'response.campaign_list', []) as $c) {
                $cid = (string) ($c['campaign_id'] ?? '');
                if (! $cid) continue;
                $settingMap[$cid] = self::parseCampaignSetting($c);
            }
        }

        // ── 3c. Simpan baris harian (idempoten, upsert per store+campaign+date) ─
        if (! empty($dailyRows)) {
            $now = now();
            foreach (array_chunk(array_values($dailyRows), 200) as $chunk) {
                foreach ($chunk as &$r) { $r['created_at'] = $now; $r['updated_at'] = $now; }
                unset($r);
                MarketplaceAdCampaignDaily::upsert(
                    $chunk,
                    ['store_id', 'channel_campaign_id', 'date'],
                    ['ad_type', 'impressions', 'clicks', 'expense', 'broad_order',
                     'broad_gmv', 'direct_order', 'direct_gmv', 'cpc', 'updated_at']
                );
            }
        }

        // ── 3d. Log saldo iklan (burn rate) ───────────────────────────────────
        try {
            $balRes = $driver->getAdsTotalBalance($store);
            $bal    = data_get($balRes, 'response.total_balance', data_get($balRes, 'response.balance'));
            if ($bal !== null) {
                MarketplaceAdsBalanceLog::create(['store_id' => $store->id, 'balance' => (float) $bal]);
            }
        } catch (\Throwable $e) {
            Log::warning("getAdsTotalBalance error store #{$store->id}: " . $e->getMessage());
        }

        $mapper = app(\App\Services\AdItemMapper::class);

        // ── 4. Upsert master campaign (1 baris per campaign) + mapping ────────
        foreach ($campaignIds as $campaignId) {
            try {
                $cid     = (string) $campaignId;
                $metrics = $perfMap[$cid] ?? [];

                $spend       = (float) ($metrics['expense'] ?? 0);
                $gmv         = (float) ($metrics['broad_gmv'] ?? 0);
                $impressions = (int)   ($metrics['impression'] ?? 0);
                $clicks      = (int)   ($metrics['clicks'] ?? 0);
                $orders      = (int)   ($metrics['broad_order'] ?? 0);

                $roas = $spend > 0 ? round($gmv / $spend, 4) : null;
                $ctr  = $impressions > 0 ? round($clicks / $impressions * 100, 4) : null;
                $cvr  = $clicks > 0 ? round($orders / $clicks * 100, 4) : null;
                $cpc  = $clicks > 0 ? round($spend / $clicks, 4) : null;

                // placement: search|discovery → gunakan sebagai campaign_type
                $placement = $metrics['campaign_placement'] ?? $metrics['ad_type'] ?? null;

                $campaign = MarketplaceAdCampaign::firstOrNew([
                    'store_id'            => $store->id,
                    'channel_campaign_id' => $cid,
                ]);

                $campaign->fill([
                    'campaign_name'   => $metrics['ad_name'] ?? $campaign->campaign_name,
                    'campaign_type'   => $placement,
                    'status'          => 'ongoing', // aktif karena muncul di API

                    'spend'       => $spend,
                    'impressions' => $impressions,
                    'clicks'      => $clicks,
                    'ctr'         => $ctr,
                    'orders'      => $orders,
                    'items_sold'  => (int) ($metrics['direct_order'] ?? 0),
                    'gmv'         => $gmv,
                    'direct_gmv'  => (float) ($metrics['direct_gmv'] ?? 0),
                    'roas'        => $roas,
                    'direct_roas' => $spend > 0 && ($metrics['direct_gmv'] ?? 0) > 0
                        ? round((float) $metrics['direct_gmv'] / $spend, 4)
                        : null,
                    'cpc'         => $cpc,
                    'cvr'         => $cvr,

                    'last_synced_range_from' => Carbon::parse($dateFrom)->toDateString(),
                    'last_synced_range_to'   => Carbon::parse($dateTo)->toDateString(),
                    'raw_json'  => $metrics,
                    'synced_at' => now(),
                ]);

                // Setting campaign: HANYA di-set bila setting berhasil dibaca.
                // Bila gagal (tak ada di $settingMap), kolom setting lama TIDAK
                // ditimpa null (partial-failure aman).
                if (isset($settingMap[$cid])) {
                    $s = $settingMap[$cid];
                    $campaign->fill([
                        'channel_item_id'    => $s['channel_item_id'] ?? $campaign->channel_item_id,
                        'ad_type'            => $s['ad_type'] ?? $campaign->ad_type,
                        'bidding_method'     => $s['bidding_method'] ?? $campaign->bidding_method,
                        'campaign_status'    => $s['campaign_status'] ?? $campaign->campaign_status,
                        'campaign_placement' => $s['campaign_placement'] ?? $campaign->campaign_placement,
                        'campaign_budget'    => $s['campaign_budget'] ?? $campaign->campaign_budget,
                        'target_roas'        => $s['target_roas'],   // 0 valid; null bila tak ada auto_bidding_info
                        'started_at'         => $s['started_at'] ?? $campaign->started_at,
                        'ended_at'           => $s['ended_at'],      // null legit (end_time=0)
                        'raw_setting_payload'=> $s['raw_setting_payload'],
                        'setting_synced_at'  => now(),
                    ]);
                    if (! empty($s['ad_name'])) {
                        $campaign->campaign_name = $s['ad_name']; // nama dari setting lebih akurat
                    }
                }

                // Resolusi mapping ke item internal (hormati override manual).
                if ($campaign->mapping_status !== 'manual') {
                    $mapper->applyTo($campaign);
                }

                $campaign->save();

                $synced++;
            } catch (\Throwable $e) {
                Log::error("Gagal simpan campaign #{$campaignId} store #{$store->id}: " . $e->getMessage());
                $errors++;
            }
        }

        $skipped = max(0, count($campaignIds) - $synced - $errors);
        $message = "Ad campaigns synced: {$synced}, skipped: {$skipped}, errors: {$errors}"
            . ($perfErrors > 0 ? " (perf batch errors: {$perfErrors})" : '') . '.';
        $this->log($store, 'sync_ad_campaigns', $errors > 0 && $synced === 0 ? 'failed' : 'success', $message, [
            'date_from' => $dateFrom, 'date_to' => $dateTo,
            'synced' => $synced, 'skipped' => $skipped,
            'errors' => $errors, 'perf_batch_errors' => $perfErrors,
        ]);

        return compact('synced', 'skipped', 'errors', 'message');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Parse satu node campaign dari get_product_level_campaign_setting_info
     * (info_type_list=1,2,3,4) menjadi field ternormalisasi.
     *
     * Path terverifikasi dari API nyata (campaign 477707399):
     *   common_info.item_id_list.0  ← path item_id yang BENAR (prioritas 1)
     *   common_info.{ad_type,ad_name,bidding_method,campaign_status,
     *                campaign_placement,campaign_budget,campaign_duration.*}
     *   auto_bidding_info.roas_target
     *
     * Static + tanpa side-effect agar mudah diuji unit.
     */
    public static function parseCampaignSetting(array $node): array
    {
        $common = data_get($node, 'common_info') ?? [];
        $auto   = data_get($node, 'auto_bidding_info'); // null bila bukan auto bidding

        // Path NYATA diprioritaskan; fallback untuk struktur lain/lama.
        $itemId = data_get($node, 'common_info.item_id_list.0')
            ?? data_get($node, 'item_id')
            ?? data_get($node, 'item_id_list.0');

        $tz    = config('app.timezone', 'Asia/Jakarta');
        $start = (int) data_get($common, 'campaign_duration.start_time', 0);
        $end   = (int) data_get($common, 'campaign_duration.end_time', 0);

        return [
            'channel_item_id'     => $itemId !== null ? (int) $itemId : null,
            'ad_type'             => data_get($common, 'ad_type'),
            'ad_name'             => data_get($common, 'ad_name'),
            'bidding_method'      => data_get($common, 'bidding_method'),
            'campaign_status'     => data_get($common, 'campaign_status'),
            'campaign_placement'  => data_get($common, 'campaign_placement'),
            'campaign_budget'     => data_get($common, 'campaign_budget'),
            'target_roas'         => $auto ? data_get($auto, 'roas_target') : null,
            'started_at'          => $start > 0 ? Carbon::createFromTimestamp($start, $tz) : null,
            'ended_at'            => $end   > 0 ? Carbon::createFromTimestamp($end, $tz)   : null, // end_time=0 → null
            'raw_setting_payload' => self::stripSensitive($node),
        ];
    }

    /**
     * Buang key sensitif (defensif) sebelum menyimpan raw payload.
     * Setting node normalnya tidak memuat credential, tapi ini jaminan aman.
     */
    public static function stripSensitive($data)
    {
        static $blocked = ['access_token', 'refresh_token', 'partner_key', 'partner_key_v2', 'sign', 'credentials'];

        if (! is_array($data)) return $data;

        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && in_array($k, $blocked, true)) continue;
            $out[$k] = self::stripSensitive($v);
        }
        return $out;
    }

    /**
     * Parse tanggal metric harian dari Shopee Ads API ke 'Y-m-d'.
     * Menerima 'DD-MM-YYYY', 'YYYY-MM-DD', atau unix timestamp. Null jika gagal.
     */
    private function parseAdMetricDate($raw): ?string
    {
        if (empty($raw)) return null;

        if (is_numeric($raw)) {
            try { return Carbon::createFromTimestamp((int) $raw)->toDateString(); }
            catch (\Throwable $e) { return null; }
        }

        $raw = trim((string) $raw);
        // DD-MM-YYYY (format request Shopee Ads)
        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $raw, $m)) {
            return "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        try { return Carbon::parse($raw)->toDateString(); }
        catch (\Throwable $e) { return null; }
    }

    /**
     * Cek ulang order PROCESSED yang masih tersimpan lokal setelah sync utama.
     * Kandidat tidak dibatasi booking_sn sehingga order biasa dan order booking
     * diperlakukan sama. Dipanggil saat sync agar status lokal selaras dengan API.
     */
    private function verifyProcessedOrdersAfterSync(Store $store, int $limit = 50): array
    {
        $stats = [
            'checked' => 0,
            'moved' => 0,
            'unchanged' => 0,
            'not_found' => 0,
            'unknown_status' => 0,
            'skipped' => 0,
            'errors' => 0,
        ];

        $orders = MarketplaceOrder::query()
            ->where('store_id', $store->id)
            // PROCESSED perlu diverifikasi agar tidak tertahan, sementara
            // SHIPPED/TO_CONFIRM_RECEIVE juga perlu sweep karena webhook bisa
            // terlambat atau datang tidak berurutan sebelum COMPLETED.
            // CANCELLED/IN_CANCEL ikut diverifikasi karena pembatalan bisa
            // ditarik oleh pembeli dan status API kembali ke fulfillment.
            ->whereIn('order_status', [
                'PROCESSED',
                'SHIPPED',
                'TO_CONFIRM_RECEIVE',
                'CANCELLED',
                'IN_CANCEL',
            ])
            ->where(function ($query) {
                $query->whereNull('processed_api_checked_at')
                    ->orWhere('processed_api_checked_at', '<=', now()->subMinutes(10));
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($orders->isEmpty()) {
            return $stats;
        }

        if ($store->connection_status !== 'CONNECTED') {
            $stats['skipped'] = $orders->count();
            Log::warning('Sync order: verifikasi PROCESSED dilewati karena toko tidak terhubung.', [
                'store_id' => $store->id,
                'connection_status' => $store->connection_status,
                'orders' => $orders->count(),
            ]);
            return $stats;
        }

        $detailsByOrder = [];
        foreach (array_chunk($orders->pluck('channel_order_id')->filter()->unique()->values()->all(), 50) as $chunk) {
            try {
                $response = $this->gateway->getOrderDetail($store, $chunk);

                if (! empty($response['error']) || (isset($response['code']) && (int) $response['code'] !== 0)) {
                    throw new \RuntimeException($response['message'] ?? $response['error'] ?? 'API mengembalikan error.');
                }

                $details = data_get($response, 'response.order_list');
                if (! is_array($details)) {
                    $details = data_get($response, 'data.orders', data_get($response, 'data.order_list', []));
                }

                foreach (is_array($details) ? $details : [] as $detail) {
                    if (! is_array($detail)) {
                        continue;
                    }

                    $id = $detail['order_sn'] ?? $detail['order_id'] ?? $detail['id'] ?? null;
                    if ($id !== null && $id !== '') {
                        $detailsByOrder[(string) $id] = $detail;
                    }
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::warning('Sync order: verifikasi PROCESSED gagal.', [
                    'store_id' => $store->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        foreach ($orders as $order) {
            $stats['checked']++;
            $detail = $detailsByOrder[(string) $order->channel_order_id] ?? null;

            if (! $detail) {
                $stats['not_found']++;
                $order->update(['processed_api_checked_at' => now()]);
                continue;
            }

            $status = $this->canonicalProcessedApiStatus($detail['order_status'] ?? $detail['status'] ?? null);
            if ($status === null) {
                $stats['unknown_status']++;
                $order->update(['processed_api_checked_at' => now()]);
                continue;
            }

            $isCancellationRecovery = $this->isCancellationRecoveryStatus($order->order_status, $status);
            if ((! in_array($status, self::PROCESSED_API_ADVANCED_STATUSES, true) && ! $isCancellationRecovery)
                || ! $this->shouldApplyApiStatus($order->order_status, $status)) {
                $stats['unchanged']++;
                $order->update([
                    'processed_api_checked_at' => now(),
                    'raw_json' => $detail,
                    'group_shipment_id' => $this->groupShipmentIdFromDetail($detail),
                    'synced_at' => now(),
                ]);
                continue;
            }

            $stats['moved']++;
            $order->update([
                'order_status' => $status,
                'status' => $this->legacyStatusForProcessedApi($status, $order->status),
                'raw_json' => $detail,
                'group_shipment_id' => $this->groupShipmentIdFromDetail($detail),
                'synced_at' => now(),
                'processed_api_checked_at' => now(),
            ]);
        }

        return $stats;
    }

    private function canonicalProcessedApiStatus(mixed $status): ?string
    {
        if (! is_string($status) || trim($status) === '') {
            return null;
        }

        $status = strtoupper(trim($status));

        return [
            'AWAITING_SHIPMENT' => 'READY_TO_SHIP',
            'AWAITING_COLLECTION' => 'READY_TO_HANDOVER',
            'IN_TRANSIT' => 'SHIPPED',
            'DELIVERED' => 'COMPLETED',
        ][$status] ?? $status;
    }

    private function legacyStatusForProcessedApi(string $status, ?string $current): string
    {
        return [
            'READY_TO_HANDOVER' => 'packed',
            'SHIPPED' => 'shipped',
            'TO_CONFIRM_RECEIVE' => 'shipped',
            'COMPLETED' => 'completed',
            'CANCELLED' => 'cancelled',
            'IN_CANCEL' => 'cancelled',
            'TO_RETURN' => 'shipped',
            'RETURNING' => 'shipped',
            'RETURNED' => 'shipped',
            'REFUNDED' => 'cancelled',
        ][$status] ?? ($current ?: 'packed');
    }

    private function shouldApplyApiStatus(?string $current, string $incoming): bool
    {
        $current = strtoupper(trim((string) $current));
        $incoming = strtoupper(trim($incoming));

        if ($current === $incoming) {
            return true;
        }

        $returnStatuses = ['TO_RETURN', 'RETURNING', 'RETURNED', 'REFUNDED'];
        if (in_array($current, ['RETURNED', 'REFUNDED'], true)) {
            return $incoming === 'REFUNDED' && $current !== 'REFUNDED';
        }
        if (in_array($incoming, $returnStatuses, true)) {
            return ! in_array($current, ['CANCELLED', 'RETURNED', 'REFUNDED'], true);
        }
        if (in_array($current, ['CANCELLED', 'IN_CANCEL'], true)) {
            return in_array($incoming, self::RECOVERABLE_AFTER_CANCELLATION, true);
        }

        return (self::API_STATUS_RANKS[$incoming] ?? -1)
            >= (self::API_STATUS_RANKS[$current] ?? -1);
    }

    private function isCancellationRecoveryStatus(?string $current, string $incoming): bool
    {
        return in_array(strtoupper(trim((string) $current)), ['CANCELLED', 'IN_CANCEL'], true)
            && in_array(strtoupper(trim($incoming)), self::RECOVERABLE_AFTER_CANCELLATION, true);
    }

    /**
     * Simpan status terbaru dari endpoint live Orders bila status lokal sudah
     * tertinggal. Ini terutama memulihkan order CANCELLED setelah pembatalan
     * ditarik, agar request berikutnya (termasuk analytics) membaca DB yang
     * sudah direkonsiliasi.
     */
    public function reconcileLiveOrderStatus(MarketplaceOrder $order, string $incoming): bool
    {
        $status = $this->canonicalProcessedApiStatus($incoming);
        if ($status === null || ! array_key_exists($status, self::API_STATUS_RANKS)) {
            return false;
        }

        if (strtoupper((string) $order->order_status) === $status
            || ! $this->shouldApplyApiStatus($order->order_status, $status)) {
            return false;
        }

        $order->update([
            'order_status' => $status,
            'status' => $this->legacyStatusForProcessedApi($status, $order->status),
            'synced_at' => now(),
            'processed_api_checked_at' => now(),
        ]);

        return true;
    }

    private function upsertOrders(Store $store, array $details, bool $dryRun = false): array
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys=OFF');
        }

        $outerStats = ['new' => 0, 'updated' => 0, 'sku_empty' => 0, 'mapping_not_found' => 0, 'missing_hpp' => 0, 'ready' => 0, 'incomplete' => 0, 'skipped' => 0];

        try {
        // SQLite hanya memiliki satu penulis. Batch kecil mengurangi durasi write
        // lock, sedangkan attempts menangani lock singkat dari sync/queue lain.
        foreach (array_chunk($details, 10) as $chunk) {
        DB::transaction(function () use ($store, $chunk, &$outerStats, $dryRun) {

            foreach ($chunk as $detail) {
                if (empty($detail['order_sn'])) continue;

                // TikTok Shop's order detail response does not include a
                // purchase_channel field. The store channel is authoritative
                // for API-synced orders, so keep the dashboard filterable even
                // when the provider omits that optional field.
                $purchaseChannel = PurchaseChannel::normalize($detail['purchase_channel'] ?? null)
                    ?? PurchaseChannel::normalize($store->channel?->code);

                $orderedAt   = $this->normalizeOrderEventTimestamp($detail['create_time'] ?? null);
                $orderDate   = $orderedAt ? $orderedAt->toDateTimeString() : now()->toDateTimeString();
                $orderStatus = $detail['order_status'] ?? null;

                // ── Buyer & alamat (dari recipient_address) ──────────────────
                $addr            = $detail['recipient_address'] ?? [];
                $buyerName       = $addr['name']         ?? $detail['buyer_username'] ?? null;
                $buyerPhone      = $addr['phone_number'] ?? null;
                $shippingAddress = $addr['full_address'] ?? (isset($addr['street'], $addr['town'])
                    ? trim(($addr['street'] ?? '') . ', ' . ($addr['town'] ?? '') . ', ' . ($addr['district'] ?? ''))
                    : null);
                $shippingCity     = $addr['city']     ?? null;
                $shippingProvince = $addr['state']    ?? null;
                $shippingPostal   = $addr['zip_code'] ?? null;

                // ── Kurir & resi (dari package_list) ─────────────────────────
                $packages  = $detail['package_list'] ?? [];
                $firstPkg  = $packages[0] ?? [];
                $groupShipmentId = $this->groupShipmentIdFromDetail($detail);
                $trackingNo      = $firstPkg['tracking_no'] ?? $firstPkg['tracking_number'] ?? null;
                if (!$trackingNo && !empty($firstPkg['package_number']) && !str_starts_with(strtoupper($firstPkg['package_number']), 'OFG')) {
                    $trackingNo = $firstPkg['package_number'];
                }
                
                if ($trackingNo && str_starts_with(strtoupper($trackingNo), 'OFG')) {
                    $trackingNo = null;
                }
                $shippingCarrier = $firstPkg['shipping_carrier']
                    ?? $detail['shipping_carrier']
                    ?? $detail['checkout_shipping_carrier']
                    ?? null;
                $failedPackage = collect($packages)->first(function ($package) {
                    return is_array($package)
                        && strtoupper((string) ($package['logistics_status'] ?? '')) === 'LOGISTICS_DELIVERY_FAILED';
                });

                // Canonical timeline. Tidak mengarang tanggal dari status; hanya
                // menyimpan timestamp yang benar-benar dikirim API.
                $eventDates = array_filter([
                    'paid_at' => $this->normalizeOrderEventTimestamp(
                        $detail['pay_time'] ?? $detail['payment_time'] ?? $detail['paid_time'] ?? null
                    ),
                    'shipped_at' => $this->normalizeOrderEventTimestamp(
                        $detail['ship_time'] ?? $detail['rts_time'] ?? $firstPkg['ship_time'] ?? $firstPkg['shipping_time'] ?? $firstPkg['rts_time'] ?? null
                    ),
                    'delivered_at' => $this->normalizeOrderEventTimestamp(
                        $detail['delivered_time'] ?? $detail['delivery_time'] ?? $firstPkg['delivered_time'] ?? $firstPkg['delivery_time'] ?? null
                    ),
                    'completed_at' => $this->normalizeOrderEventTimestamp(
                        $detail['completed_time'] ?? ($orderStatus === 'COMPLETED' ? ($detail['update_time'] ?? null) : null)
                    ),
                ], static fn ($value) => $value !== null);
                
                $logisticsStatus = $firstPkg['logistics_status'] ?? '';
                
                // Jika pesanan sudah diserahkan ke kurir (berdasarkan logistics status API Shopee), 
                // tapi order_status-nya telat update dari Shopee dan masih tertahan di PROCESSED atau READY_TO_SHIP,
                // paksa majukan ke SHIPPED agar tidak "nyangkut" di tab Dikemas.
                // Hanya majukan status persiapan. Status konfirmasi, selesai,
                // pembatalan, dan retur tetap mengikuti status order marketplace.
                if (in_array($orderStatus, ['READY_TO_SHIP', 'PROCESSED', 'MATCHED', 'READY_TO_HANDOVER'], true)
                    && in_array($logisticsStatus, ['LOGISTICS_PICKUP_DONE', 'LOGISTICS_DROP_OFF_DONE', 'LOGISTICS_DELIVERY_DONE', 'LOGISTICS_SHIPPED'], true)) {
                    $orderStatus = 'SHIPPED';
                }

                // Jika status dari Shopee adalah READY_TO_SHIP, tetapi logistiknya sudah diatur (REQUEST_CREATED dsb),
                // maka secara logika aplikasi kita (GFID) statusnya adalah PROCESSED
                // [UPDATE]: User meminta agar pesanan instan (atau pesanan yang otomatis ter-arrange)
                // TETAP dibiarkan sebagai READY_TO_SHIP di GFID agar bisa muncul di tab "Perlu Dikirim"
                // dan mereka bisa secara manual meng-klik "Atur Pengiriman" (Acknowledge) di UI.
                // if ($orderStatus === 'READY_TO_SHIP' && in_array($logisticsStatus, ['LOGISTICS_REQUEST_CREATED', 'LOGISTICS_READY_TO_SHIP'])) {
                //     $orderStatus = 'PROCESSED';
                // }

                // ── Finansial ─────────────────────────────────────────────────
                $totalAmount       = (float) ($detail['total_amount'] ?? 0);
                // `actual_shipping_fee` adalah biaya aktual carrier, bukan
                // otomatis ongkir yang dibayar pembeli. Simpan kolom customer
                // hanya jika Shopee benar-benar mengirim field buyer-paid.
                $shippingFee       = (float) ($detail['buyer_paid_shipping_fee'] ?? 0);
                $subtotalItems     = collect($detail['item_list'] ?? [])->sum(function ($item) {
                    return (float) ($item['model_original_price'] ?? $item['model_discounted_price'] ?? 0)
                        * (int) ($item['model_quantity_purchased'] ?? $item['active_qty'] ?? 0);
                });

                // Status lokal READY_TO_HANDOVER adalah hasil workflow scan/packing
                // GFID, bukan status yang dikirim balik oleh API Shopee. Ambil order
                // lama sebelum update supaya sync berikutnya tidak menurunkannya lagi
                // ke PROCESSED/READY_TO_SHIP dan membuat order tampak nyangkut di
                // "Sedang Dikemas".
                $existingOrder = MarketplaceOrder::where('store_id', $store->id)
                    ->where('channel_order_id', $detail['order_sn'])
                    ->first(['id', 'order_status', 'status', 'booking_sn']);

                // Response detail/list Shopee bisa stale dan datang tidak
                // berurutan. Jangan biarkan status API yang lebih rendah
                // menurunkan status lokal yang sudah lebih maju.
                $processedBookingMayReturnToReadyToShip = $existingOrder?->order_status === 'PROCESSED'
                    && filled($existingOrder?->booking_sn)
                    && $orderStatus === 'READY_TO_SHIP';

                if ($existingOrder
                    && $orderStatus !== null
                    && ! $processedBookingMayReturnToReadyToShip
                    && ! $this->shouldApplyApiStatus($existingOrder->order_status, $orderStatus)) {
                    $orderStatus = $existingOrder->order_status;
                }

                if ($existingOrder?->order_status === 'READY_TO_HANDOVER'
                    && in_array($orderStatus, ['READY_TO_SHIP', 'PROCESSED', 'MATCHED'], true)) {
                    $orderStatus = 'READY_TO_HANDOVER';
                }

                // Status return dari webhook juga lebih authoritative daripada
                // response detail order yang terlambat dari Shopee.
                if ($existingOrder?->order_status === 'TO_RETURN'
                    && in_array($orderStatus, ['SHIPPED', 'COMPLETED'], true)) {
                    $orderStatus = 'TO_RETURN';
                }

                // Acknowledge/arrange shipment lokal sudah memajukan order ke
                // PROCESSED; jangan downgrade hanya karena API mengembalikan
                // READY_TO_SHIP pada response berikutnya.
                if ($existingOrder?->order_status === 'PROCESSED'
                    && blank($existingOrder?->booking_sn)
                    && $orderStatus === 'READY_TO_SHIP') {
                    $orderStatus = 'PROCESSED';
                }

                // ── Status legacy mapping ─────────────────────────────────────
                $statusMap  = [
                    'READY_TO_SHIP' => 'packed',
                    'PROCESSED'     => 'packed',
                    'READY_TO_HANDOVER' => 'packed',
                    'SHIPPED'       => 'shipped',
                    'COMPLETED'     => 'completed',
                    'CANCELLED'     => 'cancelled',
                    'IN_CANCEL'     => 'cancelled',
                    'UNPAID'        => 'new',
                    'TO_CONFIRM_RECEIVE' => 'shipped',
                ];
                $statusLegacy = $statusMap[$orderStatus] ?? ($existingOrder?->status ?? 'new');

                if ($dryRun) {
                    $existingOrder = MarketplaceOrder::where('store_id', $store->id)->where('channel_order_id', $detail['order_sn'])->first();
                    if (!$existingOrder) {
                        $outerStats['new']++;
                    } else {
                        $outerStats['updated']++;
                    }
                    
                    $orderHasIncomplete = false;
                    foreach (($detail['item_list'] ?? []) as $item) {
                        $mappingAttrs = $this->issueService->buildMappingAttributes(
                            modelSku:    $item['model_sku'] ?? null,
                            itemSku:     $item['item_sku']  ?? null,
                            externalSku: null,
                            channelCode: $store->channel?->code,
                            itemName:    $item['item_name'] ?? null,
                            variantName: $item['model_name'] ?? null,
                        );
                        if ($mappingAttrs['mapping_status'] === 'marketplace_sku_empty') $outerStats['sku_empty']++;
                        if ($mappingAttrs['mapping_status'] === 'mapping_not_found')     $outerStats['mapping_not_found']++;
                        if ($mappingAttrs['cost_status']    === 'missing_hpp')           $outerStats['missing_hpp']++;
                        if (($mappingAttrs['data_status']   ?? null) === 'incomplete')   $orderHasIncomplete = true;
                    }
                    if ($orderHasIncomplete) {
                        $outerStats['incomplete']++;
                    } elseif (in_array($orderStatus, ['READY_TO_SHIP', 'PROCESSED'])) {
                        $outerStats['ready']++;
                    }
                    continue;
                }

                $order = MarketplaceOrder::updateOrCreate(
                    ['store_id' => $store->id, 'channel_order_id' => $detail['order_sn']],
                    [
                        // Identifiers
                        'external_order_id' => $detail['order_sn'],
                        ...($purchaseChannel !== null ? ['purchase_channel' => $purchaseChannel] : []),
                        'booking_sn'        => $detail['booking_sn'] ?? null,
                        'group_shipment_id' => $groupShipmentId,
                        'order_date'        => $orderDate,
                        'ordered_at'        => $orderedAt,
                        ...$eventDates,

                        // Status
                        'order_status'  => $orderStatus,
                        'status'        => $statusLegacy,
                        'processed_api_checked_at' => $orderStatus === 'PROCESSED' ? now() : null,

                        // Buyer
                        'buyer_username' => $detail['buyer_username'] ?? null,
                        'buyer_name'     => $buyerName,
                        'buyer_phone'    => $buyerPhone,

                        // Pengiriman
                        'shipping_carrier'      => $shippingCarrier,
                        'shipping_courier_code' => $shippingCarrier,
                        'shipping_awb_no'       => $trackingNo,
                        'shipping_address'      => $shippingAddress,
                        'shipping_city'         => $shippingCity,
                        'shipping_province'     => $shippingProvince,
                        'shipping_postal_code'  => $shippingPostal,

                        // Finansial
                        'payment_method'       => $detail['payment_method'] ?? null,
                        'total_amount'         => $totalAmount,
                        'total_paid_customer'  => $totalAmount,
                        'subtotal_items'       => $subtotalItems,
                        'shipping_fee_customer'=> $shippingFee,
                        'currency'             => $detail['currency'] ?? 'IDR',

                        // Meta
                        'synced_at' => now(),
                        'raw_json'  => $detail,
                    ]
                );

                if ($failedPackage) {
                    $order->update([
                        'delivery_failed' => true,
                        'delivery_failed_at' => $order->delivery_failed_at ?: now(),
                        'tracking_status' => 'LOGISTICS_DELIVERY_FAILED',
                        'tracking_description' => $order->tracking_description ?: 'Status paket Shopee: pengiriman gagal.',
                    ]);
                }

                $disputeReason = $detail['dispute_reason'] ?? null;
                if (! empty($disputeReason) || ! empty($detail['has_return_request'])) {
                    $orderMeta = is_array($order->meta) ? $order->meta : [];
                    $orderMeta['has_return_request'] = true;
                    if (! empty($disputeReason)) {
                        $orderMeta['buyer_dispute_reason'] = $disputeReason;
                    }
                    $order->update(['meta' => $orderMeta]);
                }

                // Error order_not_found yang tercatat saat order masih terlalu
                // dini (READY_TO_SHIP/PROCESSED) tidak boleh mengunci settlement
                // selamanya. Begitu sync order melihat status yang sudah eligible,
                // beri kesempatan escrow dicoba ulang.
                if (in_array($orderStatus, self::SETTLEMENT_ELIGIBLE_ORDER_STATUSES, true)
                    && $order->settlement_sync_error_code !== null) {
                    $order->update([
                        'settlement_sync_error_code' => null,
                        'settlement_sync_failed_at' => null,
                    ]);
                }

                if ($order->wasRecentlyCreated) {
                    $outerStats['new']++;
                } else {
                    $outerStats['updated']++;
                }

                // ── [FEATURE] Placeholder Settlement ──────────────────────────
                // Supaya order yang belum COMPLETED tetap masuk ke tab "Belum Cair" 
                // dengan estimasi nominal sementara (dan settlement_time = null).
                if (!in_array($orderStatus, ['CANCELLED', 'BATAL', 'RETURNED'])) {
                    $calcSellerDiscount = 0;
                    if (!empty($detail['item_list'])) {
                        foreach ($detail['item_list'] as $itm) {
                            $orig = $itm['model_original_price'] ?? $itm['original_price'] ?? 0;
                            $disc = $itm['model_discounted_price'] ?? $itm['discounted_price'] ?? $orig;
                            $qty = $itm['model_quantity_purchased'] ?? $itm['quantity_purchased'] ?? 1;
                            if ($disc > 0 && $orig > $disc) {
                                $calcSellerDiscount += ($orig - $disc) * $qty;
                            }
                        }
                    }

                    // Settlement bersifat satu baris per (store, order). Jangan
                    // memasukkan settlement_time=null ke lookup: settlement yang
                    // sudah final memiliki timestamp sehingga lookup tersebut tidak
                    // menemukannya dan mencoba INSERT baris kedua, yang ditolak oleh
                    // unique index.
                    $settlement = MarketplaceOrderSettlement::where([
                        'store_id'          => $store->id,
                        'channel_order_id'  => $detail['order_sn'],
                    ])->first();

                    // Placeholder hanya boleh membuat/memperbarui settlement yang
                    // belum final. Data settlement final berasal dari escrow detail
                    // dan tidak boleh ditimpa oleh sync order biasa.
                    if (! $settlement) {
                        MarketplaceOrderSettlement::create([
                            'store_id'             => $store->id,
                            'channel_order_id'     => $detail['order_sn'],
                            'order_id'             => $order->id,
                            'buyer_payment_amount' => $totalAmount,
                            'raw_json'             => ['seller_discount' => $calcSellerDiscount],
                            'data_status'          => MarketplaceFinancialDataQualityService::SETTLEMENT_INCOMPLETE,
                            'data_quality_flags'   => [
                                'source' => 'order_detail_placeholder',
                                'reason' => 'settlement_not_final',
                            ],
                            'data_checked_at'      => now(),
                        ]);
                    } elseif (
                        $settlement->settlement_time === null
                        && $settlement->data_status !== MarketplaceFinancialDataQualityService::SETTLEMENT_COMPLETE
                        && ! array_key_exists('final_income', (array) $settlement->raw_json)
                        && ! array_key_exists('escrow_amount', (array) $settlement->raw_json)
                    ) {
                        $settlement->update([
                            'order_id'             => $order->id,
                            'buyer_payment_amount' => $totalAmount,
                            'data_status'          => MarketplaceFinancialDataQualityService::SETTLEMENT_INCOMPLETE,
                            'data_quality_flags'   => [
                                'source' => 'order_detail_placeholder',
                                'reason' => 'settlement_not_final',
                            ],
                            'data_checked_at'      => now(),
                            'raw_json'             => ['seller_discount' => $calcSellerDiscount],
                        ]);
                    }
                }

                // Pre-download resi: HANYA order segar (≤7 hari — backfill histori tidak
                // butuh label) dan yang label-nya belum ter-cache. Job-nya sendiri unik
                // per (store, order_sn), jadi sync berulang tidak menumpuk duplikat.
                $channelCode = strtolower(trim((string) ($store->channel?->code ?? '')));
                $isTikTokStore = in_array($channelCode, [
                    'tiktok', 'ttk', 'tkt', 'tt', 'tiktok shop',
                ], true);

                // TikTok tidak boleh mencoba mengunduh/cetak resi otomatis saat
                // order baru masuk. Label TikTok hanya diminta dari aksi cetak
                // manual setelah package/fulfillment benar-benar siap.
                if (! $isTikTokStore && in_array($orderStatus, ['READY_TO_SHIP', 'PROCESSED'])) {
                    $orderedTs = isset($detail['create_time']) ? (int) $detail['create_time'] : null;
                    $isFresh = $orderedTs === null || $orderedTs >= now()->subDays(7)->timestamp;
                    if ($isFresh) {
                        $labelDisk = \Illuminate\Support\Facades\Storage::disk('local');
                        $sn = $detail['order_sn'];
                        if (! $labelDisk->exists("shipping_labels/{$store->id}/{$sn}.pdf.gz")
                            && ! $labelDisk->exists("shipping_labels/{$store->id}/{$sn}_nocard.pdf.gz")) {
                            \App\Jobs\DownloadMarketplaceShippingDocumentJob::dispatch($store->id, $sn);
                        }
                    }
                }

                $existingItems = $order->items->keyBy(function ($item) {
                    return ($item->external_item_id ?: 'null') . '_' . ($item->external_model_id ?: 'null') . '_' . ($item->marketplace_sku ?: 'null');
                });

                // Channel code untuk SKU Mapping lookup
                $channelCode = $store->channel?->code;
                
                $orderHasIncomplete = false;

                // Penomoran baris per pasangan item+model: bundle/add-on deal bisa
                // punya item_id+model_id yang sama dalam 1 order — tanpa line_no
                // baris kedua akan meng-overwrite baris pertama.
                $lineSeq     = [];
                $keptItemIds = [];

                foreach (($detail['item_list'] ?? []) as $item) {
                    $itemExtId = isset($item['item_id']) ? (string) $item['item_id'] : null;
                    $modelExtId = isset($item['model_id']) ? (string) $item['model_id'] : null;
                    $mpSku = $item['model_sku'] ?? $item['item_sku'] ?? null;
                    
                    $itemKey = ($itemExtId ?: 'null') . '_' . ($modelExtId ?: 'null') . '_' . ($mpSku ?: 'null');
                    $existingItem = $existingItems->get($itemKey);

                    // Resolusi mapping + HPP
                    $mappingAttrs = $this->issueService->buildMappingAttributes(
                        modelSku:    $item['model_sku'] ?? null,
                        itemSku:     $item['item_sku']  ?? null,
                        externalSku: null,
                        channelCode: $channelCode,
                        itemName:    $item['item_name'] ?? null,
                        variantName: $item['model_name'] ?? null,
                    );
                    
                    // Proteksi HPP manual override
                    if ($existingItem && $existingItem->hpp_snapshot > 0) {
                        $mappingAttrs['hpp_snapshot'] = $existingItem->hpp_snapshot;
                        $mappingAttrs['cost_status'] = $existingItem->cost_status;
                    }

                    // Deteksi dispute / cancel request dari buyer pada level item (mis. TikTok cancel_reason)
                    $itemCancelReason = trim((string) ($item['cancel_reason'] ?? ''));
                    $itemCancelUser = trim((string) ($item['cancel_user'] ?? ''));
                    if ($itemCancelReason !== '') {
                        $reasonTag = "Dispute: {$itemCancelReason}" . ($itemCancelUser !== '' ? " ({$itemCancelUser})" : '');
                        $mappingAttrs['issue_reason'] = ! empty($mappingAttrs['issue_reason'])
                            ? ($mappingAttrs['issue_reason'] . ' | ' . $reasonTag)
                            : $reasonTag;
                    }

                    // Track item-level stats
                    if ($mappingAttrs['mapping_status'] === 'marketplace_sku_empty') $outerStats['sku_empty']++;
                    if ($mappingAttrs['mapping_status'] === 'mapping_not_found')     $outerStats['mapping_not_found']++;
                    if ($mappingAttrs['cost_status']    === 'missing_hpp')           $outerStats['missing_hpp']++;
                    if (($mappingAttrs['data_status']   ?? null) === 'incomplete')   $orderHasIncomplete = true;

                    $pairKey = ($itemExtId ?: 'null') . '_' . ($modelExtId ?: 'null');
                    $lineSeq[$pairKey] = ($lineSeq[$pairKey] ?? 0) + 1;

                    $itemQty = (int) ($item['model_quantity_purchased'] ?? $item['active_qty'] ?? 0);
                    $itemOriginalPrice = (float) ($item['model_original_price'] ?? $item['original_price'] ?? $item['price'] ?? 0);
                    $itemDiscountedPrice = (float) ($item['model_discounted_price'] ?? $item['discounted_price'] ?? $itemOriginalPrice);

                    $itemRow = MarketplaceOrderItem::updateOrCreate(
                        [
                            'marketplace_order_id' => $order->id,
                            'external_item_id'     => $itemExtId,
                            'external_model_id'    => $modelExtId,
                            'line_no'              => $lineSeq[$pairKey],
                        ],
                        array_merge([
                            'order_id'             => $order->id,
                            'item_name'            => $item['item_name'] ?? '-',
                            'item_sku'             => $item['item_sku']  ?? null,
                            'model_sku'            => $item['model_sku'] ?? null,
                            'variant_name'         => $item['model_name'] ?? null,
                            'qty'                  => $itemQty,
                            'price'                => $itemOriginalPrice,
                            'price_after_discount' => $itemDiscountedPrice,
                            'line_gross_amount'    => $itemOriginalPrice * $itemQty,
                            'line_net_amount'      => $itemDiscountedPrice * $itemQty,
                            'image_url'            => data_get($item, 'image_info.image_url'),
                            // Detail item sudah dinormalisasi ke kolom item.
                            // Jangan menyimpan salinan payload yang sama di setiap baris.
                            'raw_json'             => null,
                        ], $mappingAttrs)
                    );

                    $keptItemIds[] = $itemRow->id;
                    $existingItems->forget($itemKey);
                }

                // Bersihkan baris item lama yang tidak ada lagi di payload terbaru
                // (termasuk baris legacy dengan line_no NULL agar tidak dobel)
                if (!empty($keptItemIds)) {
                    $order->items()->whereNotIn('id', $keptItemIds)->delete();
                }

                // Track order-level ready / incomplete
                if ($orderHasIncomplete) {
                    $outerStats['incomplete']++;
                } elseif (in_array($orderStatus, ['READY_TO_SHIP', 'PROCESSED'])) {
                    $outerStats['ready']++;
                }

                // Income manual dapat tersimpan sebelum order hasil API masuk.
                // Reconcile di sini membuat payout langsung tersambung tanpa
                // upload ulang file income atau tindakan manual tambahan.
                $incomeChannel = $this->incomeChannelForStore($store);
                if ($incomeChannel !== null) {
                    $this->storedIncomeSync->syncStoredIncomeForOrder(
                        (int) $store->id,
                        $incomeChannel,
                        (string) $order->channel_order_id,
                    );
                }
            }
        }, 3);
        } // akhir per-batch (array_chunk)

        if (!$dryRun) {
            $store->update(['last_synced_at' => now()]);
        }
        } finally {
            // WAJIB di-finally: kalau transaction melempar exception,
            // foreign_keys harus tetap dinyalakan kembali di koneksi ini.
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::statement('PRAGMA foreign_keys=ON');
            }
        }

        return $outerStats;
    }

    private function groupShipmentIdFromDetail(array $detail): ?string
    {
        return collect($detail['package_list'] ?? [])
            ->map(fn ($package) => trim((string) ($package['group_shipment_id'] ?? '')))
            ->first(fn ($value) => $value !== '');
    }

    /**
     * TikTok's statement list exposes the actual payment timestamp separately
     * from the statement timestamp. Prefer the payment event for the UI's
     * "tanggal cair", while retaining compatibility with older payloads.
     */
    private function resolveTikTokSettlementTime(array $data, array $skuTransactions = []): ?Carbon
    {
        return $this->resolveTikTokSettlementTimeMetadata($data, $skuTransactions)['time'] ?? null;
    }

    /**
     * @return array{time:Carbon,source:string,precision:string}|null
     */
    private function resolveTikTokSettlementTimeMetadata(array $data, array $skuTransactions = []): ?array
    {
        foreach ([
            ['payment_time', $data['payment_time'] ?? null, 'datetime'],
            ['paid_time', $data['paid_time'] ?? null, 'datetime'],
            ['statement_time', $data['statement_time'] ?? null, 'date'],
            ['settlement_time', $data['settlement_time'] ?? null, 'date'],
            ['payment_time', data_get($skuTransactions, '0.payment_time'), 'datetime'],
            ['paid_time', data_get($skuTransactions, '0.paid_time'), 'datetime'],
            ['statement_time', data_get($skuTransactions, '0.statement_time'), 'date'],
            ['settlement_time', data_get($skuTransactions, '0.settlement_time'), 'date'],
        ] as [$source, $value, $precision]) {
            $timestamp = $this->normalizeOrderEventTimestamp($value);
            if ($timestamp) {
                return [
                    'time' => $timestamp,
                    'source' => $data['_settlement_time_source'] ?? $source,
                    'precision' => $data['_settlement_time_precision'] ?? $precision,
                ];
            }
        }

        return null;
    }

    private function resolveTikTokPaymentStatus(array $data, array $skuTransactions = []): string
    {
        foreach ([
            $data['payment_status'] ?? null,
            $data['status'] ?? null,
            data_get($skuTransactions, '0.payment_status'),
            data_get($skuTransactions, '0.status'),
        ] as $value) {
            $status = strtoupper(trim((string) $value));
            if ($status !== '') {
                return $status;
            }
        }

        return '';
    }

    private function isTikTokFinalPaymentStatus(string $status): bool
    {
        return in_array($status, self::TIKTOK_FINAL_PAYMENT_STATUSES, true);
    }

    private function normalizeOrderEventTimestamp(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (is_numeric($value)) {
            $timestamp = (int) $value;
            if ($timestamp <= 0) {
                return null;
            }

            if ($timestamp > 9_999_999_999) {
                $timestamp = (int) floor($timestamp / 1000);
            }

            return Carbon::createFromTimestamp($timestamp, config('app.timezone'));
        }

        try {
            return Carbon::parse((string) $value, config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    private function autoCreateFulfillments(Store $store): void
    {
        // Buat draft untuk semua order aktif, termasuk yang item-nya belum
        // mapping. Mapping tetap divalidasi sebelum stok dipotong, tetapi
        // masalah mapping tidak boleh membuat order tertahan di status lokal.
        // PROCESSED ikut karena resi bisa diproses langsung di Seller Centre
        // sebelum GFID sempat sync.
        $orders = MarketplaceOrder::where('store_id', $store->id)
            ->whereIn('order_status', ['READY_TO_SHIP', 'PROCESSED'])
            ->whereDoesntHave('fulfillment')
            ->get();

        foreach ($orders as $order) {
            try {
                $this->fulfillment->createDraft($order);
            } catch (\Throwable $e) {
                Log::warning("Gagal buat fulfillment draft order #{$order->id}: " . $e->getMessage());
            }
        }
    }

    private function incomeChannelForStore(Store $store): ?string
    {
        $store->loadMissing('channel');
        $value = strtoupper(trim(
            (string) ($store->channel?->code ?? '').' '.
            (string) ($store->channel?->name ?? '')
        ));

        if (str_contains($value, 'TIKTOK') || in_array(strtok($value, ' '), ['TTK', 'TKT'], true)) {
            return 'tiktok';
        }

        if (str_contains($value, 'SHOPEE') || str_starts_with($value, 'SHP') || str_contains($value, ' SHP')) {
            return 'shopee';
        }

        return null;
    }

    private function log(Store $store, string $action, string $status, string $message, array $payload = []): void
    {
        MarketplaceSyncLog::create([
            'store_id' => $store->id,
            'action'   => $action,
            'status'   => $status,
            'message'  => $message,
            'payload'  => $payload,
        ]);
    }
}
