<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Models\Store;
use App\Models\MarketplaceReturn;
use App\Models\MarketplaceReturnItem;
use App\Models\MarketplaceOrder;
use App\Models\Item;
use App\Services\Channels\ChannelManager;
use App\Services\Marketplace\MarketplaceReturnTrackingNumber;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class SyncMarketplaceReturns implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $store;
    public $createTimeFrom;
    public $createTimeTo;
    public $fullSync;
    public $timeout = 1800;
    public $tries = 3;
    public $uniqueFor = 3600;

    private const TERMINAL_RETURN_STATUSES = [
        'COMPLETED',
        'CLOSED',
        'CANCELLED',
        'CANCELED',
        'REFUND_PAID',
        'REFUND_OR_RETURN_REQUEST_REJECT',
        'RETURN_OR_REFUND_REQUEST_REJECT',
        'RETURN_OR_REFUND_REQUEST_CANCEL',
        'RETURN_OR_REFUND_REQUEST_COMPLETE',
        'REJECT_RECEIVE_PACKAGE',
        'REPLACEMENT_REQUEST_REJECT',
        'REPLACEMENT_REQUEST_REFUND_SUCCESS',
        'REPLACEMENT_REQUEST_CANCEL',
        'REPLACEMENT_REQUEST_COMPLETE',
        'EXCHANGE_REQUEST_REFUND_SUCCESS',
        'EXCHANGE_REQUEST_CANCEL',
        'EXCHANGE_REQUEST_COMPLETE',
    ];

    public function __construct(Store $store, ?int $createTimeFrom = null, ?int $createTimeTo = null, bool $fullSync = false)
    {
        $this->onConnection('marketplace_returns');
        $this->onQueue('marketplace-returns');
        $this->store = $store;
        $this->createTimeFrom = $createTimeFrom;
        $this->createTimeTo = $createTimeTo;
        $this->fullSync = $fullSync;
    }

    public function uniqueId(): string
    {
        return implode(':', [
            (int) $this->store->getKey(),
            $this->fullSync ? 'full' : 'range',
            $this->createTimeFrom ?? 'recent',
            $this->createTimeTo ?? 'latest',
        ]);
    }

    public function handle(ChannelManager $manager): void
    {
        $statusKey = 'marketplace:returns:auto-sync:'.$this->store->id;
        $previousStatus = Cache::get($statusKey, []);
        $previousStatus = is_array($previousStatus) ? $previousStatus : [];
        $startedAt = now()->toISOString();
        Cache::put($statusKey, [
            'state' => 'running',
            'queued_at' => $previousStatus['queued_at'] ?? null,
            'started_at' => $startedAt,
            'finished_at' => null,
            'last_success_at' => $previousStatus['last_success_at'] ?? null,
            'error' => null,
        ], now()->addDays(7));

        try {
            $this->store->loadMissing('channel');
            $driver = $manager->driver($this->store);
            if (!method_exists($driver, 'getReturnList')) {
                Cache::put($statusKey, [
                    'state' => 'succeeded',
                    'queued_at' => $previousStatus['queued_at'] ?? null,
                    'started_at' => $startedAt,
                    'finished_at' => now()->toISOString(),
                    'last_success_at' => now()->toISOString(),
                    'error' => null,
                ], now()->addDays(7));
                return;
            }

            // Shopee membatasi rentang create_time maksimal 15 hari per panggilan.
            // Untuk fullSync kita pecah ~12 bulan ke belakang menjadi jendela 15 hari,
            // sehingga seluruh riwayat masuk DB tanpa terbentur batas rentang tanggal.
            // Karena penyimpanan pakai updateOrCreate(return_sn), data TIDAK terduplikat.
            $span = 15 * 86400;
            if ($this->fullSync) {
                $end   = time();
                $start = strtotime('-12 months', $end);
            } else {
                $end   = $this->createTimeTo ?? time();
                $start = $this->createTimeFrom ?? ($end - (14 * 86400));
            }

            // Selalu pecah rentang menjadi jendela <=15 hari — bukan hanya saat fullSync.
            // Ini mencegah error batas rentang Shopee saat user memilih rentang lebar
            // di tombol Refresh (mis. 30/90 hari). Karena upsert(return_sn), tidak duplikat.
            $windows = [];
            if ($end <= $start) {
                $windows[] = [$start, max($start, $end)];
            } else {
                for ($s = $start; $s < $end; $s += $span) {
                    $windows[] = [$s, min($s + $span - 1, $end)];
                }
            }

            $syncFloor = $windows[0][0] ?? null; // batas bawah waktu yang sudah dicakup

            $channelCode = strtolower(trim((string) ($this->store->channel?->code ?? '')));
            $isTikTok = in_array($channelCode, ['tiktok', 'ttk', 'tkt', 'tt'], true);
            $syncWindows = array_map(fn (array $window): array => [$window[0], $window[1], 'create_time'], $windows);
            $updateCheckpointKey = 'marketplace:returns:tiktok:update:'.$this->store->id;
            $scheduledRecentSync = $this->createTimeFrom === null && $this->createTimeTo === null;
            $updateUntil = null;
            if ($isTikTok && ! $this->fullSync) {
                $updateUntil = $scheduledRecentSync ? $end : null;
                $updateFrom = $scheduledRecentSync
                    ? min($end, max(0, (int) Cache::get($updateCheckpointKey, $end - (14 * 86400)) - 3600))
                    : $start;
                for ($s = $updateFrom; $s <= $end; $s += $span) {
                    $syncWindows[] = [$s, min($s + $span - 1, $end), 'update_time'];
                }
            }

            foreach ($syncWindows as [$tsFrom, $tsTo, $timeRangeField]) {
                $pageNo   = 0;
                $pageSize = 40;
                $pageToken = '';
                $hasMore  = true;
                $guard    = 0;

                while ($hasMore) {
                    $result = $isTikTok
                        ? $driver->getReturnList($this->store, 0, $pageSize, $tsFrom, $tsTo, $pageToken, $timeRangeField)
                        : $driver->getReturnList($this->store, $pageNo, $pageSize, $tsFrom, $tsTo);

                    if (isset($result['error']) && !empty($result['error'])) {
                        throw new RuntimeException((string) ($result['message'] ?? $result['error']));
                    }

                    $returns = $result['response']['return'] ?? [];
                    $hasMore = $result['response']['more'] ?? false;
                    $nextPageToken = trim((string) ($result['response']['next_cursor'] ?? ''));

                    foreach ($returns as $r) {
                        $return = $this->processReturn($r);

                        // get_return_list tidak selalu menyertakan resi balik.
                        // Lengkapi hanya retur fisik yang belum punya resi, agar
                        // tab Retur dapat menampilkan nomor resi pengembalian.
                        if ($return
                            && ! $isTikTok
                            && ($return->needs_logistics || ($return->return_solution !== null && (int) $return->return_solution === 0))
                            && blank($return->tracking_number)
                            && method_exists($driver, 'getReturnDetail')) {
                            try {
                                $detailResult = $driver->getReturnDetail($this->store, $return->return_sn);
                                if (empty($detailResult['error']) && is_array($detailResult['response'] ?? null)) {
                                    $detail = $detailResult['response'];
                                    if (is_array($detail['return'] ?? null)) {
                                        $detail = array_merge($detail, $detail['return']);
                                    }
                                    $detail['return_sn'] = $detail['return_sn'] ?? $return->return_sn;
                                    $detail['order_sn'] = $detail['order_sn'] ?? $return->order_sn;
                                    $detail['needs_logistics'] = $detail['needs_logistics'] ?? $return->needs_logistics;
                                    $detail['tracking_number'] = MarketplaceReturnTrackingNumber::fromPayload($detail) ?? $return->tracking_number;
                                    $this->processReturn($detail, false);
                                }
                            } catch (\Throwable $e) {
                                Log::warning("Failed to fetch return tracking number {$return->return_sn}: " . $e->getMessage());
                            }

                            if (blank($return->fresh()?->tracking_number) && method_exists($driver, 'getReverseTrackingInfo')) {
                                try {
                                    $trackingResult = $driver->getReverseTrackingInfo($this->store, $return->return_sn);
                                    $tracking = MarketplaceReturnTrackingNumber::fromPayload($trackingResult['response'] ?? []);
                                    if ($tracking !== null) {
                                        $return->update(['tracking_number' => $tracking]);
                                    }
                                } catch (\Throwable $e) {
                                    Log::warning("Failed to fetch reverse tracking for {$return->return_sn}: " . $e->getMessage());
                                }
                            }
                        }
                    }

                    if ($isTikTok) {
                        if ($nextPageToken === '' || $nextPageToken === ($pageToken ?? '')) {
                            $hasMore = false;
                        }
                        $pageToken = $nextPageToken;
                    } else {
                        $pageNo += $pageSize;
                    }
                    if (++$guard > 50) break; // safety net per jendela
                }
            }

            // --- Sync Active Old Returns ---
            // Cari retur di DB lokal yang statusnya masih belum selesai, tapi umurnya lebih tua
            // dari batas bawah sync. Kita fetch ulang per return_sn untuk update status terakhirnya.
            $query = MarketplaceReturn::where('store_id', $this->store->id)
                ->whereRaw(
                    'UPPER(TRIM(COALESCE(status, ?))) NOT IN ('.implode(',', array_fill(0, count(self::TERMINAL_RETURN_STATUSES), '?')).')',
                    array_merge([''], self::TERMINAL_RETURN_STATUSES)
                );

            if ($syncFloor !== null) {
                $query->where('create_time', '<', $syncFloor);
            }
            
            $activeOldReturns = $query->get();

            if ($isTikTok) {
                foreach ($activeOldReturns->chunk(40) as $batch) {
                    $result = $driver->getReturnList(
                        $this->store, 0, 40, null, null, '', 'create_time',
                        $batch->pluck('return_sn')->all()
                    );
                    if (! empty($result['error'])) {
                        throw new RuntimeException((string) ($result['message'] ?? $result['error']));
                    }
                    foreach ($result['response']['return'] ?? [] as $detail) {
                        $this->processReturn($detail, false);
                    }
                }
            } elseif (method_exists($driver, 'getReturnDetail')) {
                foreach ($activeOldReturns as $oldReturn) {
                    try {
                        $detailResult = $driver->getReturnDetail($this->store, $oldReturn->return_sn);
                        if (!isset($detailResult['error']) && isset($detailResult['response'])) {
                            // Hanya perbarui header (status dsb). Item TIDAK di-resync dari
                            // payload detail karena bentuk field item-nya berbeda dari list
                            // (model_sku/model_name/amount) — kalau dipaksa bisa membuat
                            // baris item duplikat ber-SKU null. Item sudah tersimpan dari sync list.
                            $this->processReturn($detailResult['response'], false);
                        }
                    } catch (\Exception $e) {
                        Log::warning("Failed to fetch detail for old return {$oldReturn->return_sn}: " . $e->getMessage());
                    }
                }
            }

            if ($updateUntil !== null) {
                Cache::forever($updateCheckpointKey, $updateUntil);
            }

            $finishedAt = now()->toISOString();
            Cache::put($statusKey, [
                'state' => 'succeeded',
                'queued_at' => $previousStatus['queued_at'] ?? null,
                'started_at' => $startedAt,
                'finished_at' => $finishedAt,
                'last_success_at' => $finishedAt,
                'error' => null,
            ], now()->addDays(7));

        } catch (\Throwable $e) {
            Cache::put($statusKey, [
                'state' => 'failed',
                'queued_at' => $previousStatus['queued_at'] ?? null,
                'started_at' => $startedAt,
                'finished_at' => now()->toISOString(),
                'last_success_at' => $previousStatus['last_success_at'] ?? null,
                'error' => mb_substr($e->getMessage(), 0, 500),
            ], now()->addDays(7));
            Log::error("Exception in SyncMarketplaceReturns for Store {$this->store->id}: " . $e->getMessage());
            throw $e;
        }
    }

    protected function processReturn(array $data, bool $syncItems = true): ?MarketplaceReturn
    {
        $returnSn = $data['return_sn'] ?? null;
        if (!$returnSn) return null;
        $trackingNumber = MarketplaceReturnTrackingNumber::fromPayload($data);

        // Detail API can omit fields present in the list response. Do not erase
        // stored amount, order number, or timestamps during a status refresh.
        $attributes = [];
        foreach (['order_sn', 'status', 'reason', 'reason_text_code', 'return_solution',
            'amount_before_discount', 'needs_logistics', 'create_time', 'update_time'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $attributes[$field] = $data[$field];
            }
        }
        if ($trackingNumber !== null) {
            $attributes['tracking_number'] = $trackingNumber;
        }

        $returnObj = MarketplaceReturn::updateOrCreate(
            [
                'store_id' => $this->store->id,
                'return_sn' => $returnSn,
            ],
            $attributes
        );

        $this->syncLinkedOrderStatus($returnObj);

        if ($syncItems && isset($data['item']) && is_array($data['item'])) {
            // Kita bisa sinkronisasi ulang item-itemnya
            $existingItemIds = [];
            foreach ($data['item'] as $itm) {
                $sku = $itm['item_sku'] ?? $itm['variation_sku'] ?? null;
                $internalItemId = null;
                if ($sku) {
                    $internalItem = Item::where('code', $sku)->first();
                    if ($internalItem) {
                        $internalItemId = $internalItem->id;
                    }
                }

                // Kunci upsert sejajar dengan unique index DB
                // (marketplace_return_id, item_sku, variation_sku) — item_name dipindah
                // ke nilai agar perubahan nama produk tidak memunculkan baris duplikat.
                $retItem = MarketplaceReturnItem::updateOrCreate(
                    [
                        'marketplace_return_id' => $returnObj->id,
                        'item_sku' => $itm['item_sku'] ?? null,
                        'variation_sku' => $itm['variation_sku'] ?? null,
                    ],
                    [
                        'item_id' => $internalItemId,
                        'item_name' => $itm['item_name'] ?? null,
                        'variation_name' => $itm['variation_name'] ?? null,
                        'return_item_quantity' => $itm['return_item_quantity'] ?? 1,
                        'images' => isset($itm['images']) && is_array($itm['images']) ? $itm['images'] : null,
                    ]
                );
                $existingItemIds[] = $retItem->id;
            }
            
            // Hapus item lama yang tidak ada di payload terbaru
            if (!empty($existingItemIds)) {
                MarketplaceReturnItem::where('marketplace_return_id', $returnObj->id)
                    ->whereNotIn('id', $existingItemIds)
                    ->delete();
            }
        }

        return $returnObj;
    }

    private function syncLinkedOrderStatus(MarketplaceReturn $return): void
    {
        $order = MarketplaceOrder::where('store_id', $this->store->id)
            ->where(function ($query) use ($return) {
                $query->where('channel_order_id', $return->order_sn)
                    ->orWhere('external_order_id', $return->order_sn);
            })
            ->first();

        if (! $order) {
            return;
        }

        $current = strtoupper(trim((string) ($order->order_status ?: $order->status ?: '')));
        if (in_array($current, ['CANCELLED', 'CANCELED', 'RETURNED', 'REFUNDED'], true)) {
            return;
        }

        $returnStatus = strtoupper(trim((string) ($return->status ?? '')));
        if (in_array($returnStatus, [
            'CANCELLED', 'CANCELED', 'RETURN_OR_REFUND_REQUEST_CANCEL',
            'RETURN_OR_REFUND_REQUEST_REJECT', 'REFUND_OR_RETURN_REQUEST_REJECT',
        ], true)) {
            return;
        }

        $next = in_array($returnStatus, ['COMPLETED', 'CLOSED', 'REFUND_PAID', 'RETURN_OR_REFUND_REQUEST_COMPLETE'], true)
            ? ((int) $return->return_solution === 1 ? 'REFUNDED' : 'RETURNED')
            : 'TO_RETURN';

        $meta = is_array($order->meta) ? $order->meta : [];
        $meta['return_sn'] = $return->return_sn;
        $meta['return_status'] = $return->status;

        if ($current !== $next) {
            $order->update(['order_status' => $next, 'meta' => $meta]);
            try {
                event(new \App\Events\OrderUpdated($this->store->id, $return->order_sn, $next));
            } catch (\Throwable $e) {
                Log::warning("Failed to broadcast return status for {$return->order_sn}: " . $e->getMessage());
            }
        } elseif ($order->meta !== $meta) {
            $order->update(['meta' => $meta]);
        }
    }
}
