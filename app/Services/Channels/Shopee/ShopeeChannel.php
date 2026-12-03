<?php

namespace App\Services\Channels\Shopee;

use App\Models\Store;
use App\Services\Channels\Contracts\MarketplaceChannel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ShopeeChannel implements MarketplaceChannel
{
    protected function baseUrl(Store $store): string
    {
        return rtrim($store->credential('base_url', config('shopee.base_url', 'https://partner.shopeemobile.com')), '/');
    }

    protected function partnerId(Store $store): string
    {
        return trim((string) $store->credential('partner_id', config('shopee.partner_id')));
    }

    protected function partnerKey(Store $store): string
    {
        return trim((string) $store->credential('partner_key', config('shopee.partner_key')));
    }

    protected function shopId(Store $store): string
    {
        return trim((string) $store->credential('shop_id', $store->external_shop_id));
    }

    /**
     * Principal ID used by Brand Portal / principal-level APIs.
     * Prefer the encrypted per-store credential so a principal can own more
     * than one shop; keep the config fallback for the existing single-principal
     * deployment setup.
     */
    protected function principalId(Store $store): string
    {
        return trim((string) $store->credential(
            'principal_id',
            data_get($store->meta ?? [], 'principal_id', config('shopee.principal_id'))
        ));
    }

    protected function accessToken(Store $store): string
    {
        return trim((string) $store->credential('access_token'));
    }

    protected function sign(Store $store, string $path, int $timestamp, bool $shopApi = true): string
    {
        $baseString = $this->partnerId($store) . $path . $timestamp;

        if ($shopApi) {
            $baseString .= $this->accessToken($store) . $this->shopId($store);
        }

        return hash_hmac('sha256', $baseString, $this->partnerKey($store));
    }

    protected function principalSign(Store $store, string $path, int $timestamp): string
    {
        $baseString = $this->partnerId($store)
            . $path
            . $timestamp
            . $this->accessToken($store)
            . $this->principalId($store);

        return hash_hmac('sha256', $baseString, $this->partnerKey($store));
    }

    // ─── Lapisan resiliensi terpusat ─────────────────────────────────────────
    // SEMUA panggilan API Shopee (orders, chat, returns, bookings, logistics,
    // ads, escrow, dst.) lewat get()/post() di bawah — jadi pacing antar-request,
    // retry dengan backoff, dan cooldown rate-limit otomatis berlaku untuk semua
    // halaman & proses (web, cron, queue) tanpa perlu diubah satu-satu.

    protected function get(Store $store, string $path, array $params = []): array
    {
        // GET aman di-retry untuk gangguan koneksi/5xx. Rate-limit dikembalikan
        // ke caller setelah cooldown global diset agar tidak membuat burst retry.
        return $this->resilientRequest($store, fn () => $this->doGet($store, $path, $params), true, $path);
    }

    protected function post(Store $store, string $path, array $body = []): array
    {
        if ($store->hasReadOnlyAdsIntegration() && $this->isMutationEndpoint($path)) {
            return [
                'error' => 'read_only_integration',
                'message' => 'Integrasi API toko ini bersifat read-only; endpoint perubahan data dinonaktifkan.',
                '_meta' => ['http_status' => 403],
            ];
        }

        // POST TIDAK di-retry untuk 5xx/timeout — request bisa saja sudah diproses
        // server (mis. kirim chat, atur pengiriman) dan retry akan menduplikasi aksi.
        // Hanya 429 yang aman di-retry (request pasti ditolak sebelum diproses).
        return $this->resilientRequest($store, fn () => $this->doPost($store, $path, $body), false, $path);
    }

    /**
     * POST for principal-level read APIs. Principal endpoints use principal_id
     * in both the query string and signature instead of shop_id.
     */
    protected function postPrincipal(Store $store, string $path, array $body = []): array
    {
        return $this->resilientRequest($store, fn () => $this->doPrincipalPost($store, $path, $body), false, $path);
    }

    /**
     * Endpoint POST yang mengubah state provider. Endpoint POST untuk membaca
     * data (sebagian Ads API Shopee memang POST) tetap diizinkan.
     */
    protected function isMutationEndpoint(string $path): bool
    {
        return (bool) preg_match(
            '#/(?:returns/confirm|ads/edit_|media_space/upload_image|logistics/(?:ship_|create_)|sellerchat/(?:send_|read_)|product/(?:add_item|update_|unlist_item|boost_item)|discount/(?:add_|update_|end_|delete_|set_)|voucher/(?:add_|update_|end_|delete_))#',
            $path
        );
    }

    /**
     * Sisa detik cooldown rate-limit global untuk toko ini (0 = tidak ada).
     * Di-set saat Shopee menjawab 429 supaya SEMUA proses ikut menahan diri.
     */
    protected function cooldownRemaining(Store $store): int
    {
        return ShopeeRateLimiter::remaining($store);
    }

    /**
     * Pacing lintas-proses: jaga jarak minimum antar panggilan API per toko
     * (default 150 ms ≈ 6-7 req/detik, aman di bawah batas ±10 QPS Shopee).
     * Best-effort — kegagalan lock tidak pernah menggagalkan request.
     */
    protected function pace(Store $store, ?string $path = null): void
    {
        $isAds = is_string($path) && str_contains($path, '/api/v2/ads/');
        $minGapMs = $isAds
            ? max(
                (int) config('shopee.min_gap_ms', 150),
                (int) config('shopee.ads_min_gap_ms', 1000),
            )
            : max(0, (int) config('shopee.min_gap_ms', 150));
        if ($minGapMs === 0) {
            return;
        }

        $shopId = $this->shopId($store) ?: $store->id;
        $key    = "shopee:last_call:{$shopId}";
        $lock   = Cache::lock("shopee:pace:{$shopId}", max(5, (int) ceil($minGapMs / 1000) + 3));
        $locked = false;

        try {
            $locked = $lock->block(max(5, (int) ceil($minGapMs / 1000) + 3));
            $last = (float) Cache::get($key, 0);
            $wait = ($last + $minGapMs / 1000) - microtime(true);
            if ($wait > 0) {
                usleep((int) round(min($wait, 2.0) * 1_000_000));
            }
            Cache::put($key, microtime(true), max(30, (int) ceil($minGapMs / 1000) + 5));
        } catch (\Throwable $e) {
            // Tetap beri jeda lokal bila shared lock/cache sedang bermasalah;
            // request tidak boleh berubah menjadi burst tanpa jeda sama sekali.
            usleep($minGapMs * 1000);
            Log::warning('[shopee] Shared pacing lock unavailable; using local delay.', [
                'store_id' => $store->id,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
        } finally {
            if ($locked) {
                optional($lock)->release();
            }
        }
    }

    /**
     * Eksekusi request dengan: refresh token proaktif + auto-refresh saat expired,
     * cooldown rate-limit global per toko, pacing antar panggilan, dan retry
     * eksponensial (dengan jitter) untuk error transien.
     *
     * @param bool $retryTransient true (GET): retry juga untuk 5xx/koneksi putus.
     *                             false (POST): hanya retry untuk 429.
     */
    protected function resilientRequest(Store $store, callable $call, bool $retryTransient = true, ?string $path = null): array
    {
        $this->ensureFreshToken($store); // proaktif: refresh sebelum kedaluwarsa

        $isConsole   = app()->runningInConsole();
        $maxAttempts = max(1, (int) (config('shopee.retry_max_attempts') ?: ($isConsole ? 3 : 2)));
        $result      = [];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            // 1) Hormati cooldown 429 yang di-set proses lain
            $remaining = $this->cooldownRemaining($store);
            if ($remaining > 0) {
                // Untuk request web, cooldown pendek harus ditunggu sampai
                // benar-benar selesai. Sebelumnya hanya menunggu maksimal 2
                // detik lalu mengembalikan error walaupun tinggal ±1 detik;
                // import payout akhirnya gagal padahal request aman untuk
                // dicoba ulang. Cooldown panjang tetap dikembalikan ke UI.
                $maxWebWait = max(0, (int) config('shopee.web_rate_limit_max_wait', 10));
                if (! $isConsole && $remaining > $maxWebWait) {
                    return [
                        'error'   => 'rate_limit_cooldown',
                        'message' => "Shopee sedang membatasi permintaan (rate limit). Coba lagi ±{$remaining} detik lagi.",
                        '_meta'   => ['http_status' => 429, 'retry_after' => $remaining],
                    ];
                }

                $wait = min($remaining, $isConsole ? 60 : $maxWebWait);
                // Grace period mencegah pembulatan time() membuat cooldown
                // terlihat masih aktif tepat di batas kedaluwarsa.
                usleep((int) round(($wait + 0.25) * 1_000_000));
                $remaining = $this->cooldownRemaining($store);
                if ($remaining > 0 && ! $isConsole) {
                    // Cache eksternal dapat terlambat menghapus entry. Jangan
                    // mengirim request sebelum cooldown benar-benar habis.
                    return [
                        'error'   => 'rate_limit_cooldown',
                        'message' => "Shopee sedang membatasi permintaan (rate limit). Coba lagi ±{$remaining} detik lagi.",
                        '_meta'   => ['http_status' => 429, 'retry_after' => $remaining],
                    ];
                }
            }

            // 2) Jaga jarak antar panggilan
            $this->pace($store, $path);

            try {
                $result = $call();
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $result = [
                    'error'   => 'connection_exception',
                    'message' => $e->getMessage(),
                    '_meta'   => ['http_status' => null, 'retry_after' => null],
                ];
            }

            // 3) Token kedaluwarsa → refresh sekali lalu ulangi panggilan
            $error = (string) ($result['error'] ?? '');
            $msg   = strtolower((string) ($result['message'] ?? ''));
            if ($error === 'error_auth' || str_contains($msg, 'expired') || str_contains($msg, 'access_token') || str_contains($error, 'access_token')) {
                $refreshed = $this->refreshToken($store, true);
                if (empty($refreshed['error'])) {
                    $store->refresh(); // reload credentials dari DB
                    // Refresh token adalah request Shopee juga; request ulang
                    // harus melewati gate yang sama agar tidak burst setelah
                    // refresh berhasil.
                    $this->pace($store, $path);
                    try {
                        $result = $call();
                    } catch (\Illuminate\Http\Client\ConnectionException $e) {
                        $result = [
                            'error'   => 'connection_exception',
                            'message' => $e->getMessage(),
                            '_meta'   => ['http_status' => null, 'retry_after' => null],
                        ];
                    }
                    $error = (string) ($result['error'] ?? '');
                    $msg   = strtolower((string) ($result['message'] ?? ''));
                }
            }

            // 4) Klasifikasi error
            $status        = $result['_meta']['http_status'] ?? null;
            $isRateLimited = $status === 429
                || str_contains(strtolower($error), 'rate_limit')
                || str_contains($msg, 'rate limit');
            $isTransient   = $error === 'connection_exception'
                || ($status !== null && $status >= 500);

            if ($isRateLimited) {
                // Set cooldown global per toko supaya proses lain ikut menahan diri.
                $retryAfter = (int) ($result['_meta']['retry_after'] ?? 0);
                if ($retryAfter <= 0) {
                    $retryAfter = is_string($path) && str_contains($path, '/api/v2/ads/')
                        ? (int) config('shopee.ads_rate_limit_cooldown', 300)
                        : (int) config('shopee.rate_limit_cooldown', 30);
                }
                $retryAfter += random_int(1, 5); // jitter antar proses
                ShopeeRateLimiter::setCooldown($store, $retryAfter);
                Log::warning("[shopee] Rate limit (429) toko #{$store->id}; cooldown {$retryAfter}s (attempt {$attempt}/{$maxAttempts}).");
            }

            // Jangan retry rate-limit di dalam request yang sama. Cooldown
            // global sudah diset; queue/caller akan mencoba ulang setelahnya.
            $shouldRetry = ! $isRateLimited && ($retryTransient && $isTransient);
            if (! $shouldRetry || $attempt >= $maxAttempts) {
                break;
            }

            // 5) Backoff eksponensial + jitter; request web dibatasi ketat agar tidak menggantung
            $cap   = $isConsole ? max(1, (int) config('shopee.retry_max_sleep', 15)) : 3;
            $sleep = min((2 ** $attempt) + random_int(0, 1000) / 1000, $cap);
            usleep((int) round($sleep * 1_000_000));
        }

        return $result;
    }

    protected function doGet(Store $store, string $path, array $params = []): array
    {
        $timestamp = time();

        $query = array_merge([
            'partner_id'   => (int) $this->partnerId($store),
            'timestamp'    => $timestamp,
            'access_token' => $this->accessToken($store),
            'shop_id'      => (int) $this->shopId($store),
            'sign'         => $this->sign($store, $path, $timestamp),
        ], $params);

        $response = Http::connectTimeout(10)->timeout(30)->get($this->baseUrl($store) . $path, $query);

        return $this->withHttpMeta($response);
    }

    protected function doPost(Store $store, string $path, array $body = []): array
    {
        $timestamp = time();

        $query = [
            'partner_id'   => (int) $this->partnerId($store),
            'timestamp'    => $timestamp,
            'access_token' => $this->accessToken($store),
            'shop_id'      => (int) $this->shopId($store),
            'sign'         => $this->sign($store, $path, $timestamp),
        ];

        $response = Http::connectTimeout(10)->timeout(30)->post($this->baseUrl($store) . $path . '?' . http_build_query($query), $body);

        return $this->withHttpMeta($response);
    }

    protected function doPrincipalPost(Store $store, string $path, array $body = []): array
    {
        $timestamp = time();

        $query = [
            'partner_id'   => (int) $this->partnerId($store),
            'timestamp'    => $timestamp,
            'access_token' => $this->accessToken($store),
            'principal_id' => (int) $this->principalId($store),
            'sign'         => $this->principalSign($store, $path, $timestamp),
        ];

        $response = Http::connectTimeout(10)
            ->timeout(30)
            ->post($this->baseUrl($store) . $path . '?' . http_build_query($query), $body);

        return $this->withHttpMeta($response);
    }

    /**
     * POST multipart untuk endpoint Shopee yang menerima file.
     * Isi file dikirim sebagai string supaya request dapat dibuat ulang setelah
     * refresh token tanpa bergantung pada pointer stream yang sudah terbaca.
     */
    protected function doMultipartPost(
        Store $store,
        string $path,
        string $field,
        string $contents,
        string $filename,
        string $mimeType,
        array $body = []
    ): array {
        $timestamp = time();

        $query = [
            'partner_id'   => (int) $this->partnerId($store),
            'timestamp'    => $timestamp,
            'access_token' => $this->accessToken($store),
            'shop_id'      => (int) $this->shopId($store),
            'sign'         => $this->sign($store, $path, $timestamp),
        ];

        $response = Http::connectTimeout(10)
            ->timeout(60)
            ->attach($field, $contents, $filename, ['Content-Type' => $mimeType])
            ->post($this->baseUrl($store) . $path . '?' . http_build_query($query), $body);

        return $this->withHttpMeta($response);
    }

    /**
     * Bungkus response HTTP mentah menjadi array payload Shopee, ditambah metadata
     * HTTP internal aplikasi di key `_meta` (http_status, retry_after).
     *
     * PENTING: `_meta` BUKAN bagian dari response asli Shopee — ini murni metadata
     * internal supaya lapisan retry (lihat MarketplaceSyncService::getEscrowDetailWithRetry())
     * bisa membaca kode status HTTP asli. Sebelumnya status HTTP hilang setiap kali
     * Shopee mengembalikan body JSON valid (kasus umum untuk error 429/5xx yang tetap
     * berbentuk JSON) — hanya tersimpan saat body BUKAN JSON valid.
     *
     * Perubahan ini aditif murni: field 'error'/'message'/'response'/dll milik Shopee
     * tidak diubah/dihapus, hanya ditambah satu key baru di root. Sudah diaudit: tidak
     * ada caller lain di project yang mengiterasi seluruh root response atau menyimpan
     * root response mentah-mentah ke kolom raw_json (semua pemanggil mengambil sub-key
     * spesifik seperti 'response'/'order_income'). Caller yang menyimpan raw_json HARUS
     * memisahkan `_meta` dulu sebelum menyimpan (lihat mapEscrowSettlement()) supaya
     * raw_json tetap murni response asli Shopee.
     */
    protected function withHttpMeta(\Illuminate\Http\Client\Response $response): array
    {
        $payload = $response->json();

        if (! is_array($payload)) {
            $payload = [
                'error'   => 'invalid_response',
                'message' => $response->body(),
                'status'  => $response->status(), // dipertahankan untuk backward-compat
            ];
        }

        $payload['_meta'] = array_merge(
            is_array($payload['_meta'] ?? null) ? $payload['_meta'] : [],
            [
                'http_status' => $response->status(),
                'retry_after' => $response->header('Retry-After'),
            ]
        );

        return $payload;
    }

    public function getShopInfo(Store $store): array
    {
        return $this->get($store, '/api/v2/shop/get_shop_info');
    }

    public function getOrders(Store $store, int $timeFrom, int $timeTo, int $pageSize = 20, string $cursor = '', string $orderStatus = '', string $timeRangeField = 'update_time'): array
    {
        // INVOICE_PENDING bukan filter yang valid untuk get_order_list.
        // Shopee menyediakan endpoint khusus yang tidak menerima order_status.
        if (strtoupper(trim($orderStatus)) === 'INVOICE_PENDING') {
            return $this->getPendingBuyerInvoiceOrderList(
                $store,
                $timeFrom,
                $timeTo,
                $pageSize,
                $cursor,
                $timeRangeField,
            );
        }

        // Shopee get_order_list hanya menerima 'create_time' atau 'update_time'
        // (rentang maksimal 15 hari per panggilan — dipecah di MarketplaceSyncService).
        $params = [
            'time_range_field' => in_array($timeRangeField, ['create_time', 'update_time'], true)
                ? $timeRangeField
                : 'update_time',
            'time_from' => $timeFrom,
            'time_to' => $timeTo,
            'page_size' => $pageSize,
            'response_optional_fields' => 'order_status',
        ];
        if ($cursor) {
            $params['cursor'] = $cursor;
        }
        if ($orderStatus) {
            $params['order_status'] = $orderStatus;
        }
        return $this->get($store, '/api/v2/order/get_order_list', $params);
    }

    /**
     * Ambil pesanan yang menunggu invoice pembeli.
     *
     * Endpoint khusus ini tidak menerima parameter order_status. Jangan
     * menambahkan filter status ke request karena Shopee akan mengembalikan
     * "order_status is invalid".
     */
    public function getPendingBuyerInvoiceOrderList(
        Store $store,
        int $timeFrom,
        int $timeTo,
        int $pageSize = 20,
        string $cursor = '',
        string $timeRangeField = 'update_time'
    ): array {
        $params = [
            'time_range_field' => in_array($timeRangeField, ['create_time', 'update_time'], true)
                ? $timeRangeField
                : 'update_time',
            'time_from' => $timeFrom,
            'time_to' => $timeTo,
            'page_size' => min(100, max(1, $pageSize)),
        ];

        if ($cursor) {
            $params['cursor'] = $cursor;
        }

        return $this->get($store, '/api/v2/order/get_pending_buyer_invoice_order_list', $params);
    }

    public function getOrderDetail(Store $store, array $orderSnList): array
    {
        return $this->get($store, '/api/v2/order/get_order_detail', [
            'order_sn_list' => implode(',', $orderSnList),
            'response_optional_fields' => implode(',', [
                'buyer_user_id',
                'buyer_username',
                'recipient_address',
                'actual_shipping_fee',
                'buyer_paid_shipping_fee',
                'item_list',
                'pay_time',
                'package_list',
                'shipping_carrier',
                'payment_method',
                'total_amount',
                'checkout_shipping_carrier',
                'estimated_shipping_fee',
                'cancel_reason',
                'cancel_by'
            ]),
        ]);
    }

    public function getPackageDetail(Store $store, string $packageNumber): array
    {
        return $this->get($store, '/api/v2/order/get_package_detail', [
            'package_number_list' => $packageNumber,
        ]);
    }

    public function getReturnList(Store $store, int $pageNo = 0, int $pageSize = 40, ?int $createTimeFrom = null, ?int $createTimeTo = null): array
    {
        $params = [
            'page_no' => $pageNo,
            'page_size' => $pageSize,
        ];
        
        if ($createTimeFrom !== null && $createTimeTo !== null) {
            $params['create_time_from'] = $createTimeFrom;
            $params['create_time_to'] = $createTimeTo;
        }
        
        return $this->get($store, '/api/v2/returns/get_return_list', $params);
    }

    public function getReturnDetail(Store $store, string $returnSn): array
    {
        return $this->get($store, '/api/v2/returns/get_return_detail', [
            'return_sn' => $returnSn,
        ]);
    }

    public function getReverseTrackingInfo(Store $store, string $returnSn): array
    {
        return $this->get($store, '/api/v2/returns/get_reverse_tracking_info', [
            'return_sn' => $returnSn,
        ]);
    }

    public function confirmReturn(Store $store, string $returnSn): array
    {
        return $this->post($store, '/api/v2/returns/confirm', [
            'return_sn' => $returnSn,
        ]);
    }

    public function getEscrowDetail(Store $store, string $orderSn): array
    {
        return $this->post($store, '/api/v2/payment/get_escrow_detail', [
            'order_sn' => $orderSn,
        ]);
    }

    public function getEscrowDetailBatch(Store $store, array $orderSnList): array
    {
        return $this->post($store, '/api/v2/payment/get_escrow_detail_batch', [
            'order_sn_list' => array_values(array_unique(array_map('strval', $orderSnList))),
        ]);
    }

    /**
     * Ambil rincian penghasilan Seller Center berdasarkan status payout.
     *
     * Untuk status pending/to-release, rentang tanggal diwajibkan oleh API
     * tetapi diabaikan oleh Shopee; tetap dikirim agar kontrak request valid.
     */
    public function getIncomeDetail(
        Store $store,
        string $dateFrom,
        string $dateTo,
        int $incomeStatus = 2,
        int $pageSize = 100,
        string $cursor = ''
    ): array {
        $params = [
            'date_from'     => $dateFrom,
            'date_to'       => $dateTo,
            'income_status' => $incomeStatus,
            'page_size'     => min(100, max(1, $pageSize)),
            'cursor'        => $cursor,
        ];

        return $this->get($store, '/api/v2/payment/get_income_detail', $params);
    }

    /**
     * GetEscrowList mengembalikan daftar escrow berdasarkan waktu pencairan.
     * Endpoint ini dipisahkan dari get_escrow_detail karena detail escrow tidak
     * selalu mengirim timestamp pencairan.
     */
    public function getEscrowList(
        Store $store,
        int $releaseTimeFrom,
        int $releaseTimeTo,
        int $pageNo = 1,
        int $pageSize = 100
    ): array {
        return $this->post($store, '/api/v2/payment/get_escrow_list', [
            'release_time_from' => $releaseTimeFrom,
            'release_time_to'   => $releaseTimeTo,
            'page_no'           => max(1, $pageNo),
            'page_size'         => min(100, max(1, $pageSize)),
        ]);
    }

    /**
     * Ambil daftar ringkas payout Cross-Border.
     * Endpoint resmi menggunakan cursor pagination dan POST body.
     */
    public function getPayoutInfo(
        Store $store,
        int $payoutTimeFrom,
        int $payoutTimeTo,
        string $cursor = '',
        int $pageSize = 100
    ): array {
        return $this->post($store, '/api/v2/payment/get_payout_info', [
            'cursor'          => $cursor,
            'page_size'       => min(100, max(1, $pageSize)),
            'payout_time_from' => $payoutTimeFrom,
            'payout_time_to'   => $payoutTimeTo,
        ]);
    }

    /**
     * Ambil rincian payout Cross-Border beserta order escrow dan adjustment.
     */
    public function getPayoutDetail(
        Store $store,
        int $payoutTimeFrom,
        int $payoutTimeTo,
        int $pageNo = 1,
        int $pageSize = 100
    ): array {
        return $this->post($store, '/api/v2/payment/get_payout_detail', [
            'page_no'         => max(1, $pageNo),
            'page_size'       => min(100, max(1, $pageSize)),
            'payout_time_from' => $payoutTimeFrom,
            'payout_time_to'   => $payoutTimeTo,
        ]);
    }

    /**
     * Ambil mutasi wallet toko local dari Shopee.
     *
     * Page number di endpoint ini menggunakan offset (mulai dari 0), bukan
     * cursor seperti beberapa endpoint order Shopee.
     */
    public function getWalletTransactionList(
        Store $store,
        int $pageNo = 0,
        int $pageSize = 100,
        ?int $createTimeFrom = null,
        ?int $createTimeTo = null,
        ?string $moneyFlow = null,
        ?string $transactionType = null,
        ?string $walletType = null,
        ?string $transactionTabType = null
    ): array {
        $params = [
            'page_no'   => max(0, $pageNo),
            'page_size' => min(100, max(1, $pageSize)),
        ];

        if ($createTimeFrom !== null) {
            $params['create_time_from'] = $createTimeFrom;
        }
        if ($createTimeTo !== null) {
            $params['create_time_to'] = $createTimeTo;
        }
        if ($moneyFlow !== null && $moneyFlow !== '') {
            $params['money_flow'] = $moneyFlow;
        }
        if ($transactionType !== null && $transactionType !== '') {
            $params['transaction_type'] = $transactionType;
        }
        if ($walletType !== null && $walletType !== '') {
            $params['wallet_type'] = $walletType;
        }
        if ($transactionTabType !== null && $transactionTabType !== '') {
            $params['transaction_tab_type'] = $transactionTabType;
        }

        $res = $this->post($store, '/api/v2/payment/get_wallet_transaction_list', $params);
        if (($res['_meta']['http_status'] ?? null) === 405 || ($res['error'] ?? '') === 'method_not_allowed') {
            $res = $this->get($store, '/api/v2/payment/get_wallet_transaction_list', $params);
        }

        return $res;
    }

    // ─── Affiliate Marketing Solutions (AMS) ────────────────────────────────

    public function getAmsPerformanceDataUpdateTime(Store $store, string $markerType = 'AmsMarker'): array
    {
        return $this->post($store, '/api/v2/ams/get_performance_data_update_time', [
            'marker_type' => $markerType,
        ]);
    }

    public function getAmsShopPerformance(Store $store, array $params): array
    {
        return $this->post($store, '/api/v2/ams/get_shop_performance', $params);
    }

    public function getAmsProductPerformance(Store $store, array $params): array
    {
        return $this->post($store, '/api/v2/ams/get_product_performance', $params);
    }

    public function getAmsAffiliatePerformance(Store $store, array $params): array
    {
        return $this->post($store, '/api/v2/ams/get_affiliate_performance', $params);
    }

    public function getAmsContentPerformance(Store $store, array $params): array
    {
        return $this->post($store, '/api/v2/ams/get_content_performance', $params);
    }

    public function getAmsCampaignKeyMetricsPerformance(Store $store, array $params): array
    {
        return $this->post($store, '/api/v2/ams/get_campaign_key_metrics_performance', $params);
    }

    public function getAmsOpenCampaignPerformance(Store $store, array $params): array
    {
        return $this->post($store, '/api/v2/ams/get_open_campaign_performance', $params);
    }

    public function getAmsTargetedCampaignPerformance(Store $store, array $params): array
    {
        return $this->post($store, '/api/v2/ams/get_targeted_campaign_performance', $params);
    }

    public function getAmsConversionReport(Store $store, array $params): array
    {
        return $this->post($store, '/api/v2/ams/get_conversion_report', $params);
    }

    public function getAmsValidationList(Store $store): array
    {
        return $this->post($store, '/api/v2/ams/get_validation_list', []);
    }

    public function getAmsValidationReport(Store $store, array $params): array
    {
        return $this->post($store, '/api/v2/ams/get_validation_report', $params);
    }

    // ─── Brand Portal / Principal APIs ──────────────────────────────────────

    /**
     * Retrieve shop-level sales performance metrics for a principal.
     *
     * Endpoint permission: Brand Portal Service.
     */
    public function getShopSalesPerformanceDetail(Store $store, array $params): array
    {
        if ($this->principalId($store) === '') {
            return [
                'error' => 'principal_id_missing',
                'message' => 'Principal ID Shopee belum dikonfigurasi untuk toko ini.',
            ];
        }

        return $this->postPrincipal(
            $store,
            '/api/v2/principal/get_shop_sales_performance_detail',
            $params
        );
    }

    // ─── Ads API ──────────────────────────────────────────────────────────────

    /**
     * Cek apakah iklan aktif di toko ini.
     * Endpoint: GET /api/v2/ads/get_shop_toggle_info
     */
    public function getShopToggleInfo(Store $store): array
    {
        return $this->get($store, '/api/v2/ads/get_shop_toggle_info', []);
    }

    /**
     * Ambil daftar ID campaign.
     * Endpoint: GET /api/v2/ads/get_product_level_campaign_id_list
     */
    public function getCampaignIdList(Store $store, int $pageNo = 1, int $pageSize = 100): array
    {
        return $this->get($store, '/api/v2/ads/get_product_level_campaign_id_list', [
            'page_no'   => $pageNo,
            'page_size' => $pageSize,
            'ad_type'   => 'all',
        ]);
    }

    /**
     * Ambil info pengaturan campaign (nama, tipe, status, budget, target ROAS).
     * Endpoint: GET /api/v2/ads/get_product_level_campaign_setting_info
     *
     * PENTING (terverifikasi dari API nyata): Shopee MEWAJIBKAN `info_type_list`
     * dan HARUS berupa comma-separated string ("1,2,3,4"). Format PHP array
     * (yang di-encode Guzzle jadi info_type_list[0]=..) DITOLAK (error_param).
     * Info type: 1=common_info, 2=manual_bidding_info, 3=auto_bidding_info,
     * 4=auto_product_ads_info.
     *
     * Backward compatible: pemanggil 2-argumen lama tetap jalan (default 1..4).
     */
    public function getCampaignSettingInfo(
        Store $store,
        array $campaignIds,
        array|string $infoTypeList = [1, 2, 3, 4]
    ): array {
        return $this->get($store, '/api/v2/ads/get_product_level_campaign_setting_info', [
            'campaign_id_list' => implode(',', $campaignIds),
            'info_type_list'   => self::normalizeInfoTypeList($infoTypeList),
        ]);
    }

    /**
     * Normalisasi info_type_list → comma-separated string dari int positif unik.
     * Aturan: buang kosong, cast int (untuk array), hilangkan duplikat, hanya
     * positif; jika hasil kosong → default "1,2,3,4". Tidak pernah kirim array
     * mentah ke Guzzle. Dibuat public+static agar mudah diuji unit.
     */
    public static function normalizeInfoTypeList(array|string $infoTypeList): string
    {
        $raw = is_string($infoTypeList)
            ? array_map('trim', explode(',', $infoTypeList))
            : $infoTypeList;

        $types = [];
        foreach ($raw as $v) {
            if ($v === '' || $v === null) continue;
            $n = (int) $v;
            if ($n > 0) $types[$n] = true; // key = dedup otomatis
        }

        $types = array_keys($types);
        if (empty($types)) $types = [1, 2, 3, 4];

        return implode(',', $types);
    }

    /**
     * Ambil performa harian per campaign untuk rentang tanggal.
     * Endpoint: GET /api/v2/ads/get_product_campaign_daily_performance
     * Date format: DD-MM-YYYY
     */
    public function getCampaignDailyPerformance(
        Store  $store,
        array  $campaignIds,
        string $startDate,
        string $endDate
    ): array {
        return $this->get($store, '/api/v2/ads/get_product_campaign_daily_performance', [
            'campaign_id_list' => implode(',', $campaignIds),
            'start_date'       => $startDate,
            'end_date'         => $endDate,
        ]);
    }

    /**
     * Saldo iklan (ads credit) toko.
     * Endpoint: GET /api/v2/ads/get_total_balance
     */
    public function getAdsTotalBalance(Store $store): array
    {
        return $this->get($store, '/api/v2/ads/get_total_balance', []);
    }

    /**
     * Status Auto Top-up dan toggle toko lainnya.
     * Endpoint: GET /api/v2/ads/get_shop_toggle_info
     */
    public function getAdsShopToggleInfo(Store $store): array
    {
        return $this->get($store, '/api/v2/ads/get_shop_toggle_info', []);
    }

    /**
     * Data Ads Fácil (Layanan iklan Shopee untuk negara tertentu).
     * Endpoint: GET /api/v2/ads/get_ads_facil_shop_rate
     */
    public function getAdsFacilShopRate(Store $store): array
    {
        return $this->get($store, '/api/v2/ads/get_ads_facil_shop_rate', []);
    }

    /**
     * Performa iklan harian level TOKO (semua campaign CPC digabung).
     * Endpoint: GET /api/v2/ads/get_all_cpc_ads_daily_performance
     * Date format: DD-MM-YYYY
     */
    public function getAdsShopDailyPerformance(Store $store, string $startDate, string $endDate): array
    {
        return $this->get($store, '/api/v2/ads/get_all_cpc_ads_daily_performance', [
            'start_date' => $startDate,
            'end_date'   => $endDate,
        ]);
    }

    /**
     * Endpoint: POST /api/v2/ads/edit_gms_item_product_campaign
     * Add/remove items to/from the GMS Campaign
     */
    public function editGmsItemProductCampaign(Store $store, string $action, array $itemIds, ?int $campaignId = null): array
    {
        $payload = [
            'edit_action' => $action,
            'item_id_list' => array_values(array_map('intval', $itemIds)),
        ];
        
        if ($campaignId) {
            $payload['campaign_id'] = (int) $campaignId;
        }

        return $this->post($store, '/api/v2/ads/edit_gms_item_product_campaign', $payload);
    }

    /**
     * Endpoint: POST /api/v2/ads/edit_gms_product_campaign
     * Edit a GMS campaign (Budget, ROAS Target, Status)
     */
    public function editGmsProductCampaign(Store $store, string $action, array $params = []): array
    {
        $payload = array_merge([
            'edit_action' => $action,
        ], $params);

        return $this->post($store, '/api/v2/ads/edit_gms_product_campaign', $payload);
    }

    public function editManualProductAds(Store $store, int $campaignId, string $action, array $params = []): array
    {
        $payload = array_merge([
            'reference_id' => uniqid('cpc-'),
            'campaign_id' => $campaignId,
            'edit_action' => $action,
        ], $params);

        return $this->post($store, '/api/v2/ads/edit_manual_product_ads', $payload);
    }

    /**
     * Performa per jam level toko (semua campaign CPC digabung).
     * Endpoint: GET /api/v2/ads/get_all_cpc_ads_hourly_performance
     * Date format: DD-MM-YYYY (only 1 day)
     */
    public function getAdsShopHourlyPerformance(Store $store, string $performanceDate): array
    {
        return $this->get($store, '/api/v2/ads/get_all_cpc_ads_hourly_performance', [
            'performance_date' => $performanceDate,
        ]);
    }

    /**
     * Performa per jam level campaign.
     * Endpoint: GET /api/v2/ads/get_product_campaign_hourly_performance
     * Date format: DD-MM-YYYY (only 1 day)
     */
    public function getCampaignHourlyPerformance(Store $store, array $campaignIds, string $performanceDate): array
    {
        return $this->get($store, '/api/v2/ads/get_product_campaign_hourly_performance', [
            'campaign_id_list' => implode(',', $campaignIds),
            'performance_date' => $performanceDate,
        ]);
    }

    /**
     * Performa campaign GMV Max (GMS).
     * Endpoint: POST /api/v2/ads/get_gms_campaign_performance
     * Date format: DD-MM-YYYY
     */
    public function getGmsCampaignPerformance(Store $store, ?int $campaignId, string $startDate, string $endDate): array
    {
        $payload = [
            'start_date' => $startDate,
            'end_date'   => $endDate,
        ];

        if ($campaignId !== null && $campaignId > 0) {
            $payload['campaign_id'] = $campaignId;
        }

        return $this->post($store, '/api/v2/ads/get_gms_campaign_performance', $payload);
    }

    /**
     * Performa item pada GMV Max (GMS).
     * Endpoint: POST /api/v2/ads/get_gms_item_performance
     * Date format: DD-MM-YYYY
     */
    public function getGmsItemPerformance(Store $store, ?int $campaignId, string $startDate, string $endDate, int $offset = 0, int $limit = 50): array
    {
        $payload = [
            'start_date' => $startDate,
            'end_date'   => $endDate,
            'offset'     => $offset,
            'limit'      => $limit,
        ];
        if ($campaignId) {
            $payload['campaign_id'] = $campaignId;
        }

        return $this->post($store, '/api/v2/ads/get_gms_item_performance', $payload);
    }

    /**
     * Refresh proaktif: kalau token tinggal ≤2 menit lagi (atau tidak diketahui
     * kapan kedaluwarsa), segarkan dulu sebelum memanggil API. Mencegah error
     * "Invalid access_token" yang muncul saat token pas kedaluwarsa.
     */
    protected function ensureFreshToken(Store $store): void
    {
        if (! $store->is_active) {
            return; // toko nonaktif: jangan ambil/refresh token
        }
        if ($store->token_expires_at && $store->token_expires_at->isAfter(now()->addMinutes(2))) {
            return; // masih segar
        }
        if (blank($store->credential('refresh_token'))) {
            return; // tak ada refresh_token — biarkan API menjawab dengan error jelas
        }
        $this->refreshToken($store);
    }

    /**
     * Tukar refresh_token → access_token baru.
     *
     * PENTING: refresh_token Shopee sekali-pakai dan BEROTASI. Kalau beberapa
     * request menabrak bersamaan saat token kedaluwarsa (mis. halaman chat yang
     * polling + sync + kirim sekaligus), refresh paralel akan saling membatalkan
     * dan menghasilkan "Invalid access_token". Karena itu refresh dikunci: hanya
     * SATU proses yang benar-benar menukar token; sisanya menunggu lalu memakai
     * token baru yang sudah tersimpan.
     */
    public function refreshToken(Store $store, bool $force = false): array
    {
        if (! $store->is_active) {
            // Toko nonaktif: jangan hubungi API auth Shopee sama sekali.
            return ['error' => 'store_inactive', 'message' => 'Toko nonaktif, refresh token dilewati'];
        }

        if (blank($store->credential('refresh_token')) || blank($this->shopId($store))) {
            // Toko belum terkonfigurasi (record placeholder tanpa shop_id/refresh_token).
            // Memanggil API auth dengan kredensial kosong hanya menghasilkan warning
            // "refresh token or shop_id is wrong" yang membanjiri log. Lewati saja.
            return ['error' => 'not_configured', 'message' => 'Kredensial toko belum lengkap, refresh dilewati'];
        }

        $lock    = Cache::lock("shopee:refresh:{$store->id}", 35); // > HTTP timeout (30s)
        $gotLock = false;
        try { $gotLock = $lock->block(15); } catch (\Throwable $e) { $gotLock = false; }

        try {
            // Proses lain mungkin sudah menyegarkan token selagi kita menunggu.
            $store->refresh();
            if (! $force
                && $store->token_expires_at
                && $store->token_expires_at->isAfter(now()->addMinutes(2))
                && filled($store->credential('access_token'))) {
                return ['access_token' => $store->credential('access_token'), 'reused' => true];
            }

            $path      = '/api/v2/auth/access_token/get';
            $timestamp = time();

            $this->pace($store, $path);

            $url = $this->baseUrl($store) . $path . '?' . http_build_query([
                'partner_id' => (int) $this->partnerId($store),
                'timestamp'  => $timestamp,
                'sign'       => $this->sign($store, $path, $timestamp, false),
            ]);

            $response = Http::timeout(30)->post($url, [
                'refresh_token' => $store->credential('refresh_token'),
                'partner_id'    => (int) $this->partnerId($store),
                'shop_id'       => (int) $this->shopId($store),
            ]);

            $data = $response->json() ?? [];

            if (empty($data['error']) && !empty($data['access_token'])) {
                $credentials = $store->credentials ?? [];
                $credentials['access_token']  = $data['access_token'];
                $credentials['refresh_token'] = $data['refresh_token'] ?? $credentials['refresh_token'] ?? null;

                $store->update([
                    'credentials'      => $credentials,
                    'token_expires_at' => now()->addSeconds((int) ($data['expire_in'] ?? 0)),
                ]);
            } else {
                Log::warning("[shopee] refresh token store #{$store->id} gagal: "
                    . ($data['message'] ?? $data['error'] ?? 'unknown'));
            }

            return $data;
        } finally {
            if ($gotLock) { optional($lock)->release(); }
        }
    }

    // ─── Logistics / Fulfillment ──────────────────────────────────────────────

    public function getShippingParameter(Store $store, string $orderSn): array
    {
        return $this->get($store, '/api/v2/logistics/get_shipping_parameter', [
            'order_sn' => $orderSn
        ]);
    }

    public function getBookingDetail(Store $store, string $bookingSn): array
    {
        // Shopee get_booking_detail memakai booking_sn_list (bukan order_sn).
        return $this->get($store, '/api/v2/order/get_booking_detail', [
            'booking_sn_list' => $bookingSn,
            'response_optional_fields' => 'item_list,cancel_by,cancel_reason,fulfillment_flag,pickup_done_time,shipping_carrier,recipient_address,dropshipper,dropshipper_phone',
        ]);
    }

    public function getBookingList(Store $store, int $timeFrom, int $timeTo, int $pageSize = 20, string $cursor = '', string $bookingStatus = ''): array
    {
        $params = [
            'time_range_field' => 'create_time',
            'time_from' => $timeFrom,
            'time_to' => $timeTo,
            'page_size' => $pageSize,
            'response_optional_fields' => 'booking_status',
        ];
        if ($cursor) {
            $params['cursor'] = $cursor;
        }
        if ($bookingStatus) {
            $params['booking_status'] = $bookingStatus;
        }
        return $this->get($store, '/api/v2/order/get_booking_list', $params);
    }

    // ─── Booking / Pesanan Kilat: pengiriman ──────────────────────────────────

    /** Parameter pengiriman untuk booking (pickup/dropoff yang tersedia). */
    public function getBookingShippingParameter(Store $store, string $bookingSn): array
    {
        // PERBAIKAN: Shopee PUNYA endpoint khusus booking — satu keluarga dengan
        // ship_booking, get_booking_tracking_number, create_booking_shipping_document,
        // dst. yang semuanya sudah dipakai di file ini. Implementasi lama salah
        // meneruskan ke get_shipping_parameter?order_sn={booking_sn}, yang SELALU
        // dijawab Shopee "The order_sn {order_sn} is not exist." untuk booking
        // yang belum MATCHED — itulah error di modal Atur Pengiriman kilat.
        $res = $this->get($store, '/api/v2/logistics/get_booking_shipping_parameter', [
            'booking_sn' => $bookingSn,
        ]);

        // Fallback kompatibilitas: bila endpoint booking tidak dikenal (region/versi
        // API tertentu) ATAU sn yang dikirim ternyata order_sn biasa, coba jalur order.
        $err = strtolower((string) ($res['error'] ?? ''));
        if ($err !== '' && (str_contains($err, 'not_found') || str_contains($err, 'error_path') || str_contains($err, 'invalid_path') || str_contains($err, 'booking_sn'))) {
            return $this->getShippingParameter($store, $bookingSn);
        }

        return $res;
    }

    /** Atur pengiriman booking. $params berisi salah satu dari pickup / dropoff. */
    public function shipBooking(Store $store, string $bookingSn, array $params = []): array
    {
        $body = array_merge(['booking_sn' => $bookingSn], $params);
        return $this->post($store, '/api/v2/logistics/ship_booking', $body);
    }

    /** Ambil nomor resi (tracking number) sebuah booking. */
    public function getBookingTrackingNumber(Store $store, string $bookingSn): array
    {
        return $this->get($store, '/api/v2/logistics/get_booking_tracking_number', [
            'booking_sn' => $bookingSn,
        ]);
    }

    /** Timeline pelacakan sebuah booking (get_booking_tracking_info, pakai booking_sn). */
    public function getBookingTrackingInfo(Store $store, string $bookingSn): array
    {
        return $this->get($store, '/api/v2/logistics/get_booking_tracking_info', [
            'booking_sn' => $bookingSn,
        ]);
    }

    public function shipOrder(Store $store, string $orderSn, array $params = []): array
    {
        // Parameter utama ship_order: order_sn, dan salah satu dari pickup/dropoff
        $body = array_merge(['order_sn' => $orderSn], $params);
        return $this->post($store, '/api/v2/logistics/ship_order', $body);
    }

    public function getTrackingNumber(Store $store, string $orderSn): array
    {
        return $this->get($store, '/api/v2/logistics/get_tracking_number', ['order_sn' => $orderSn]);
    }

    /** Timeline pelacakan pengiriman (get_tracking_info). */
    public function getTrackingInfo(Store $store, string $orderSn, ?string $packageNumber = null): array
    {
        $params = ['order_sn' => $orderSn];
        if ($packageNumber) {
            $params['package_number'] = $packageNumber;
        }
        return $this->get($store, '/api/v2/logistics/get_tracking_info', $params);
    }

    public function createShippingDocument(Store $store, array $orderSnList): array
    {
        $defaultFormat = \App\Models\SystemSetting::get('marketplace_print_default_format', 'THERMAL_AIR_WAYBILL');
        $docType = $store->meta['shipping_document_type'] ?? $defaultFormat;
        $body = [
            'order_list' => array_map(function($item) {
                return is_array($item) ? $item : ['order_sn' => $item];
            }, $orderSnList),
            'shipping_document_type' => $docType
        ];
        return $this->post($store, '/api/v2/logistics/create_shipping_document', $body);
    }

    public function getShippingDocument(Store $store, array $orderSnList): array
    {
        $defaultFormat = \App\Models\SystemSetting::get('marketplace_print_default_format', 'THERMAL_AIR_WAYBILL');
        $docType = $store->meta['shipping_document_type'] ?? $defaultFormat;
        $body = [
            'order_list' => array_map(function($item) {
                return is_array($item) ? $item : ['order_sn' => $item];
            }, $orderSnList),
            'shipping_document_type' => $docType
        ];

        // Poll get_shipping_document_result up to 5 times
        for ($i = 0; $i < 5; $i++) {
            $result = $this->post($store, '/api/v2/logistics/get_shipping_document_result', $body);
            
            $allReady = true;
            if (isset($result['response']['result_list']) && is_array($result['response']['result_list'])) {
                foreach ($result['response']['result_list'] as $resItem) {
                    if (isset($resItem['status']) && $resItem['status'] !== 'READY') {
                        $allReady = false;
                        break;
                    }
                }
            } else {
                $allReady = false; // Invalid response format, try again
            }

            if ($allReady) {
                break;
            }

            sleep(1);
        }

        if (!$allReady) {
            return [
                'error' => 'timeout',
                'message' => 'Dokumen resi sedang diproses oleh Shopee dan belum siap. Silakan coba cetak lagi beberapa saat lagi.'
            ];
        }

        return $this->post($store, '/api/v2/logistics/download_shipping_document', $body);
    }

    // ─── Booking / Pesanan Kilat: cetak dokumen resi ─────────────────────────

    /**
     * Ambil parameter dokumen resi booking (tipe dokumen yang tersedia).
     * Shopee endpoint: /api/v2/logistics/get_booking_shipping_document_parameter
     */
    public function getBookingShippingDocumentParameter(Store $store, array $bookingList): array
    {
        $body = [
            'booking_list' => array_map(function ($item) {
                return is_array($item) ? $item : ['booking_sn' => $item];
            }, $bookingList),
        ];
        return $this->post($store, '/api/v2/logistics/get_booking_shipping_document_parameter', $body);
    }

    /**
     * Minta Shopee membuat dokumen resi booking.
     * Shopee endpoint: /api/v2/logistics/create_booking_shipping_document
     *
     * PENTING: booking_list harus berisi booking_sn + tracking_number.
     */
    public function createBookingShippingDocument(Store $store, array $bookingList, ?string $docType = null): array
    {
        if (!$docType) {
            $defaultFormat = \App\Models\SystemSetting::get('marketplace_print_default_format', 'THERMAL_AIR_WAYBILL');
            $docType = $store->meta['shipping_document_type'] ?? $defaultFormat;
        }
        $body = [
            'booking_list' => $bookingList,
            'shipping_document_type' => $docType,
        ];
        return $this->post($store, '/api/v2/logistics/create_booking_shipping_document', $body);
    }

    /**
     * Download dokumen resi booking (PDF).
     * Shopee endpoint: /api/v2/logistics/download_booking_shipping_document
     *
     * Alur: create → poll result → download.
     * Method ini menggabungkan poll + download.
     */
    public function downloadBookingShippingDocument(Store $store, array $bookingList, ?string $docType = null): mixed
    {
        if (!$docType) {
            $defaultFormat = \App\Models\SystemSetting::get('marketplace_print_default_format', 'THERMAL_AIR_WAYBILL');
            $docType = $store->meta['shipping_document_type'] ?? $defaultFormat;
        }
        $body = [
            'booking_list' => $bookingList,
            'shipping_document_type' => $docType,
        ];

        // Poll get_booking_shipping_document_result up to 5 times
        $allReady = false;
        for ($i = 0; $i < 5; $i++) {
            $result = $this->post($store, '/api/v2/logistics/get_booking_shipping_document_result', $body);

            $allReady = true;
            if (isset($result['response']['result_list']) && is_array($result['response']['result_list'])) {
                foreach ($result['response']['result_list'] as $resItem) {
                    if (isset($resItem['status']) && $resItem['status'] !== 'READY') {
                        $allReady = false;
                        break;
                    }
                }
            } else {
                $allReady = false;
            }

            if ($allReady) {
                break;
            }

            sleep(1);
        }

        if (!$allReady) {
            return [
                'error' => 'timeout',
                'message' => 'Dokumen resi booking sedang diproses oleh Shopee dan belum siap. Silakan coba cetak lagi beberapa saat lagi.',
            ];
        }

        // Download returns raw PDF bytes, not JSON
        $timestamp = time();
        $path = '/api/v2/logistics/download_booking_shipping_document';
        $query = [
            'partner_id'   => (int) $this->partnerId($store),
            'timestamp'    => $timestamp,
            'access_token' => $this->accessToken($store),
            'shop_id'      => (int) $this->shopId($store),
            'sign'         => $this->sign($store, $path, $timestamp),
        ];

        $response = \Illuminate\Support\Facades\Http::timeout(30)
            ->post($this->baseUrl($store) . $path . '?' . http_build_query($query), $body);

        // If response is JSON, it's an error
        $contentType = $response->header('Content-Type');
        if (str_contains($contentType ?? '', 'application/json')) {
            return $response->json() ?? [
                'error'   => 'download_failed',
                'message' => 'Gagal download dokumen resi booking.',
            ];
        }

        // Return raw PDF bytes
        return $response->body();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Seller Chat (butuh permission Chat API di Shopee Open Platform Console)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Daftar percakapan. type: all | pinned | unread
     */
    public function getConversationList(Store $store, int $pageSize = 25, string $nextTimestampNano = '', string $type = 'all'): array
    {
        $params = [
            'direction' => 'latest',
            'type'      => $type,
            'page_size' => $pageSize,
        ];
        if ($nextTimestampNano !== '') {
            $params['next_timestamp_nano'] = $nextTimestampNano;
        }

        return $this->get($store, '/api/v2/sellerchat/get_conversation_list', $params);
    }

    public function getOneConversation(Store $store, string $conversationId): array
    {
        return $this->get($store, '/api/v2/sellerchat/get_one_conversation', [
            'conversation_id' => $conversationId,
        ]);
    }

    /**
     * Riwayat pesan sebuah percakapan (terbaru dulu, offset untuk paging).
     */
    public function getChatMessages(Store $store, string $conversationId, int $pageSize = 25, string $offset = ''): array
    {
        $params = [
            'conversation_id' => $conversationId,
            'page_size'       => $pageSize,
        ];
        if ($offset !== '') {
            $params['offset'] = $offset;
        }

        return $this->get($store, '/api/v2/sellerchat/get_message', $params);
    }

    /**
     * Kirim pesan teks ke buyer. $toId = buyer user id (to_id).
     */
    public function sendChatMessage(Store $store, $toId, string $text): array
    {
        return $this->post($store, '/api/v2/sellerchat/send_message', [
            'to_id'        => (int) $toId,
            'message_type' => 'text',
            'content'      => ['text' => $text],
        ]);
    }

    public function readConversation(Store $store, string $conversationId, string $lastReadMessageId): array
    {
        return $this->post($store, '/api/v2/sellerchat/read_conversation', [
            'conversation_id'      => $conversationId,
            'last_read_message_id' => $lastReadMessageId,
        ]);
    }

    public function getUnreadConversationCount(Store $store): array
    {
        return $this->get($store, '/api/v2/sellerchat/get_unread_conversation_count');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Product (v2.product.*)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Daftar item per status. item_status: NORMAL | BANNED | UNLIST | SELLER_DELETE
     * Catatan: API hanya menerima 1 status per panggilan yang aman lintas region,
     * jadi sync dilakukan per status.
     */
    public function getItemList(Store $store, string $itemStatus = 'NORMAL', int $offset = 0, int $pageSize = 100, ?int $updateTimeFrom = null, ?int $updateTimeTo = null): array
    {
        $params = [
            'offset'      => $offset,
            'page_size'   => $pageSize,
            'item_status' => $itemStatus,
        ];
        if ($updateTimeFrom) $params['update_time_from'] = $updateTimeFrom;
        if ($updateTimeTo)   $params['update_time_to']   = $updateTimeTo;

        return $this->get($store, '/api/v2/product/get_item_list', $params);
    }

    /**
     * Detail item (max 50 item_id per panggilan).
     */
    public function getItemBaseInfo(Store $store, array $itemIds): array
    {
        return $this->get($store, '/api/v2/product/get_item_base_info', [
            'item_id_list'          => implode(',', $itemIds),
            'need_tax_info'         => 'false',
            'need_complaint_policy' => 'false',
        ]);
    }

    /**
     * Statistik item: sales, views, likes, rating (max 50 item_id).
     */
    public function getItemExtraInfo(Store $store, array $itemIds): array
    {
        return $this->get($store, '/api/v2/product/get_item_extra_info', [
            'item_id_list' => implode(',', $itemIds),
        ]);
    }

    /**
     * Daftar model/varian sebuah item.
     */
    public function getProductModelList(Store $store, $itemId): array
    {
        return $this->get($store, '/api/v2/product/get_model_list', [
            'item_id' => (int) $itemId,
        ]);
    }

    /**
     * Update stok. $stockList: [['model_id' => 0, 'stock' => 10], ...]
     * model_id 0 untuk item tanpa varian.
     */
    public function updateProductStock(Store $store, $itemId, array $stockList): array
    {
        return $this->post($store, '/api/v2/product/update_stock', [
            'item_id'    => (int) $itemId,
            'stock_list' => array_map(fn ($s) => [
                'model_id'     => (int) ($s['model_id'] ?? 0),
                'seller_stock' => [['stock' => (int) $s['stock']]],
            ], $stockList),
        ]);
    }

    /**
     * Update harga. $priceList: [['model_id' => 0, 'original_price' => 125000], ...]
     */
    public function updateProductPrice(Store $store, $itemId, array $priceList): array
    {
        return $this->post($store, '/api/v2/product/update_price', [
            'item_id'    => (int) $itemId,
            'price_list' => array_map(fn ($p) => [
                'model_id'       => (int) ($p['model_id'] ?? 0),
                'original_price' => (float) $p['original_price'],
            ], $priceList),
        ]);
    }

    /**
     * Unlist / list kembali item. $items: [['item_id' => x, 'unlist' => true], ...]
     */
    public function unlistItems(Store $store, array $items): array
    {
        return $this->post($store, '/api/v2/product/unlist_item', [
            'item_list' => array_map(fn ($i) => [
                'item_id' => (int) $i['item_id'],
                'unlist'  => (bool) $i['unlist'],
            ], $items),
        ]);
    }

    /**
     * Endpoint: POST /api/v2/product/update_item_base_info
     */
    public function updateItemBaseInfo(Store $store, int $itemId, array $data): array
    {
        return $this->post($store, '/api/v2/product/update_item_base_info', array_merge([
            'item_id' => $itemId,
        ], $data));
    }

    /**
     * Endpoint: POST /api/v2/product/update_model
     */
    public function updateModel(Store $store, int $itemId, array $models): array
    {
        return $this->post($store, '/api/v2/product/update_model', [
            'item_id' => $itemId,
            'model' => $models,
        ]);
    }

    /**
     * Upload satu gambar ke media space Shopee.
     */
    public function uploadProductImage(
        Store $store,
        string $contents,
        string $filename,
        string $mimeType
    ): array {
        return $this->resilientRequest(
            $store,
            fn () => $this->doMultipartPost(
                $store,
                '/api/v2/media_space/upload_image',
                'image',
                $contents,
                $filename,
                $mimeType,
            ),
            false,
            '/api/v2/media_space/upload_image'
        );
    }

    /**
     * Update urutan gallery produk.
     */
    public function updateProductImages(Store $store, int $itemId, array $imageIds): array
    {
        return $this->post($store, '/api/v2/product/update_item', [
            'item_id' => $itemId,
            'image' => [
                'image_id_list' => array_values($imageIds),
            ],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Discount APIs (Shopee v2.discount)
    // ─────────────────────────────────────────────────────────────────────────

    public function getDiscountList(
        Store $store,
        string $status = 'ongoing',
        int $pageNo = 1,
        int $pageSize = 100,
        ?int $updateTimeFrom = null,
        ?int $updateTimeTo = null
    ): array {
        $params = [
            'discount_status' => $status,
            'page_no' => $pageNo,
            'page_size' => $pageSize,
        ];

        if ($updateTimeFrom !== null) {
            $params['update_time_from'] = $updateTimeFrom;
        }

        if ($updateTimeTo !== null) {
            $params['update_time_to'] = $updateTimeTo;
        }

        return $this->get($store, '/api/v2/discount/get_discount_list', $params);
    }

    public function addDiscount(Store $store, string $discountName, int $startTime, int $endTime): array
    {
        return $this->post($store, '/api/v2/discount/add_discount', [
            'discount_name' => $discountName,
            'start_time' => $startTime,
            'end_time' => $endTime,
        ]);
    }

    public function addDiscountItem(Store $store, int $discountId, array $itemList): array
    {
        return $this->post($store, '/api/v2/discount/add_discount_item', [
            'discount_id' => $discountId,
            'item_list' => $itemList,
        ]);
    }

    public function updateDiscountItem(Store $store, int $discountId, array $itemList): array
    {
        return $this->post($store, '/api/v2/discount/update_discount_item', [
            'discount_id' => $discountId,
            'item_list' => $itemList,
        ]);
    }

    public function endDiscount(Store $store, int $discountId): array
    {
        return $this->post($store, '/api/v2/discount/end_discount', [
            'discount_id' => $discountId,
        ]);
    }

    public function getDiscount(Store $store, int $discountId, int $pageNo = 1, int $pageSize = 50): array
    {
        return $this->get($store, '/api/v2/discount/get_discount', [
            'discount_id' => $discountId,
            'page_no' => $pageNo,
            'page_size' => $pageSize,
        ]);
    }

    public function updateDiscount(
        Store $store,
        int $discountId,
        ?string $discountName = null,
        ?int $startTime = null,
        ?int $endTime = null
    ): array {
        $body = array_filter([
            'discount_id' => $discountId,
            'discount_name' => $discountName,
            'start_time' => $startTime,
            'end_time' => $endTime,
        ], static fn ($value) => $value !== null);

        return $this->post($store, '/api/v2/discount/update_discount', $body);
    }

    public function deleteDiscount(Store $store, int $discountId): array
    {
        return $this->post($store, '/api/v2/discount/delete_discount', [
            'discount_id' => $discountId,
        ]);
    }

    public function deleteDiscountItem(Store $store, int $discountId, int $itemId, int $modelId = 0): array
    {
        return $this->post($store, '/api/v2/discount/delete_discount_item', [
            'discount_id' => $discountId,
            'item_id' => $itemId,
            'model_id' => $modelId,
        ]);
    }

    public function getSipDiscounts(Store $store, ?string $region = null): array
    {
        $params = [];

        if ($region !== null && $region !== '') {
            $params['region'] = $region;
        }

        return $this->get($store, '/api/v2/discount/get_sip_discounts', $params);
    }

    public function setSipDiscount(Store $store, string $region, int $sipDiscountRate): array
    {
        return $this->post($store, '/api/v2/discount/set_sip_discount', [
            'region' => $region,
            'sip_discount_rate' => $sipDiscountRate,
        ]);
    }

    public function deleteSipDiscount(Store $store, string $region): array
    {
        return $this->post($store, '/api/v2/discount/delete_sip_discount', [
            'region' => $region,
        ]);
    }

    // Voucher APIs (Shopee v2.voucher)
    public function getVoucherList(Store $store, string $status = 'all', int $pageNo = 1, int $pageSize = 100): array
    {
        return $this->get($store, '/api/v2/voucher/get_voucher_list', [
            'status' => $status,
            'page_no' => $pageNo,
            'page_size' => $pageSize,
        ]);
    }

    public function addVoucher(Store $store, array $payload): array
    {
        return $this->post($store, '/api/v2/voucher/add_voucher', $payload);
    }

    public function updateVoucher(Store $store, int $voucherId, array $payload = []): array
    {
        return $this->post($store, '/api/v2/voucher/update_voucher', array_merge(['voucher_id' => $voucherId], $payload));
    }

    public function getVoucher(Store $store, int $voucherId): array
    {
        return $this->get($store, '/api/v2/voucher/get_voucher', ['voucher_id' => $voucherId]);
    }

    public function endVoucher(Store $store, int $voucherId): array
    {
        return $this->post($store, '/api/v2/voucher/end_voucher', ['voucher_id' => $voucherId]);
    }

    public function deleteVoucher(Store $store, int $voucherId): array
    {
        return $this->post($store, '/api/v2/voucher/delete_voucher', ['voucher_id' => $voucherId]);
    }

    /**
     * Pohon kategori Shopee.
     */
    public function getProductCategory(Store $store, string $language = 'id'): array
    {
        return $this->get($store, '/api/v2/product/get_category', [
            'language' => $language,
        ]);
    }

    /**
     * Atribut wajib dan pilihan atribut berdasarkan kategori.
     */
    public function getProductAttributeTree(Store $store, int $categoryId, string $language = 'id'): array
    {
        return $this->get($store, '/api/v2/product/get_attribute_tree', [
            'category_id' => $categoryId,
            'language' => $language,
        ]);
    }

    /**
     * Channel logistik yang tersedia untuk toko.
     */
    public function getProductLogistics(Store $store): array
    {
        return $this->get($store, '/api/v2/logistics/get_channel_list');
    }

    /**
     * Publish item baru ke Shopee.
     */
    public function addProduct(Store $store, array $payload): array
    {
        return $this->post($store, '/api/v2/product/add_item', $payload);
    }

    // ─── Boost / Naikkan Produk ───────────────────────────────────────────────

    /**
     * Naikkan (boost) produk ke urutan teratas toko.
     * Endpoint: POST /api/v2/product/boost_item
     * Batas Shopee: maksimal 5 item per panggilan, durasi boost 4 jam,
     * item baru bisa di-boost lagi setelah 4 jam.
     *
     * @param  array<int|string>  $itemIds  daftar item_id (maks 5)
     */
    public function boostItems(Store $store, array $itemIds): array
    {
        return $this->post($store, '/api/v2/product/boost_item', [
            'item_id_list' => array_values(array_map('intval', $itemIds)),
        ]);
    }

    /**
     * Daftar produk yang sedang di-boost (maks 5).
     * Endpoint: GET /api/v2/product/get_boosted_list
     * Response: response.item_list = [item_id, ...]
     */
    public function getBoostedList(Store $store): array
    {
        return $this->get($store, '/api/v2/product/get_boosted_list', []);
    }
}
