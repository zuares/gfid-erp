<?php

namespace App\Services\Inventory;

use App\Models\InventoryMutation;
use App\Models\InventoryStock;
use App\Models\Item;
use App\Models\ItemCostSnapshot;
use App\Models\Warehouse;
use App\Services\Accounting\JournalService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    public function __construct(
        protected LotCostService $lotCost, // service moving average per LOT
    ) {}

    /**
     * Resolve stock by public SKU and optional active warehouse code, then
     * delegate all position calculations to the existing read-only query.
     *
     * @return array{sku:string,warehouses:array,total:array}
     *
     * @throws StockPositionNotFoundException
     */
    public function getStockPositionForSku(string $sku, ?string $warehouseCode = null): array
    {
        $item = Item::query()
            ->whereRaw('UPPER(code) = ?', [strtoupper($sku)])
            ->first();

        if (! $item) {
            throw new StockPositionNotFoundException('sku');
        }

        $warehouse = null;

        if ($warehouseCode !== null) {
            $warehouse = Warehouse::query()
                ->whereRaw('UPPER(code) = ?', [strtoupper($warehouseCode)])
                ->where('active', true)
                ->first();

            if (! $warehouse) {
                throw new StockPositionNotFoundException('warehouse');
            }
        }

        return [
            'sku' => (string) $item->code,
            ...$this->getStockPosition((int) $item->id, $warehouse),
        ];
    }

    /**
     * Tambah stok (IN) ke suatu gudang/item.
     */
    public function stockIn(
        int $warehouseId,
        int $itemId,
        float|int|string $qty,
        string|\DateTimeInterface|null $date = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $notes = null,
        ?int $lotId = null, // optional LOT
        float|int|string|null $unitCost = null, // harga per unit (untuk moving average / nilai mutasi)
        bool $affectLotCost = true, // apakah mutasi ini ikut update LotCost (hanya untuk kain mentah)
        ?int $cuttingJobBundleId = null, // FASE 1: tag dimensi produksi (per bundle) di ledger
        ?int $sourceLineId = null
    ): ?InventoryMutation {
        $qty = $this->num($qty);
        if ($qty <= 0) {
            return null;
        }

        $date = $this->normalizeDate($date);

        /** @var InventoryStock $stock */
        $stock = InventoryStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->lockForUpdate()
            ->first();

        if (! $stock) {
            $stock = InventoryStock::create([
                'warehouse_id' => $warehouseId,
                'item_id' => $itemId,
                'qty' => 0,
            ]);
        }

        // UPDATE SALDO QTY
        $stock->qty = $this->num($stock->qty) + $qty;
        $stock->save();

        // COST
        $unitCostValue = $unitCost !== null ? $this->num($unitCost) : null;
        if ($unitCostValue !== null && $unitCostValue <= 0) {
            $unitCostValue = null;
        }

        $totalCost = $unitCostValue !== null ? $unitCostValue * $qty : null;

        // CATAT MUTASI (IN: qty_change +, total_cost +)
        $mutation = InventoryMutation::create([
            'date' => $date,
            'warehouse_id' => $warehouseId,
            'item_id' => $itemId,
            'qty_change' => $qty,
            'direction' => 'in',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'source_line_id' => $sourceLineId,
            'cutting_job_bundle_id' => $cuttingJobBundleId,
            'notes' => $notes,
            'lot_id' => $lotId ?: null,
            'unit_cost' => $unitCostValue,
            'total_cost' => $totalCost,
            'created_by' => auth()->id(),
        ]);

        // UPDATE LOT COST (HANYA JIKA MEMANG MAU PENGARUHI LOT KAIN)
        if ($affectLotCost && $lotId && $unitCostValue !== null) {
            $this->lotCost->addReceipt($lotId, $qty, $unitCostValue);
        }

        return $mutation;
    }

    /**
     * Kurangi stok (OUT) dari suatu gudang/item.
     */
    public function stockOut(
        int $warehouseId,
        int $itemId,
        float|int|string $qty,
        string|\DateTimeInterface|null $date = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $notes = null,
        bool $allowNegative = false,
        ?int $lotId = null, // optional LOT
        float|int|string|null $unitCostOverride = null, // untuk WIP, bisa pakai unit_cost custom
        bool $affectLotCost = true, // hanya true untuk pemakaian kain mentah
        ?int $cuttingJobBundleId = null, // FASE 1: tag dimensi produksi (per bundle) di ledger
        bool $strictNonNegative = false,
        ?int $sourceLineId = null
    ): ?InventoryMutation {

        $qty = $this->num($qty);
        if ($qty <= 0) {
            return null;
        }

        $date = $this->normalizeDate($date);

        /** @var InventoryStock|null $stock */
        $stock = InventoryStock::where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->lockForUpdate()
            ->first();

        $current = $this->num($stock?->qty ?? 0);

        // toleransi float biar kasus 24.24 vs 24.24 tidak false-negative
        $eps = 0.0000001;

        // Kalau caller tidak eksplisit allow, cek flag allow_negative di master item
        // (bahan baku & bahan pendukung produksi boleh minus)
        if (! $allowNegative && ! $strictNonNegative) {
            $allowNegative = (bool) \DB::table('items')
                ->where('id', $itemId)
                ->value('allow_negative');
        }

        if (! $allowNegative && ($current + $eps) < $qty) {
            throw new \RuntimeException(
                "Stok tidak mencukupi untuk item {$itemId} di gudang {$warehouseId}. "
                ."Stok: {$current}, mau keluar: {$qty} "
                .'(dbg current='.sprintf('%.10f', $current).', qty='.sprintf('%.10f', $qty).')'
            );
        }

        if (! $stock) {
            $stock = InventoryStock::create([
                'warehouse_id' => $warehouseId,
                'item_id' => $itemId,
                'qty' => 0,
            ]);
        }

        // UPDATE SALDO QTY
        $stock->qty = $this->num($stock->qty) - $qty;
        $stock->save();

        // ===== COSTING =====
        $avgCost = null;
        $totalCost = null;

        if ($unitCostOverride !== null) {
            // Kasus WIP/transfer: pakai unit_cost override dari caller
            $avgCost = $this->num($unitCostOverride);
            if ($avgCost > 0.000001) {
                $totalCost = -($avgCost * $qty);
            } else {
                $avgCost = null;
                $totalCost = null;
            }
        } elseif ($lotId && $affectLotCost) {
            // Kasus kain mentah: pakai LotCost (avg cost per lot untuk RM)
            $avgCost = $this->lotCost->getAvgCost($lotId);
            if ($avgCost > 0.000001) {
                $totalCost = -($avgCost * $qty);
            } else {
                $avgCost = null;
                $totalCost = null;
            }
        } else {
            // Kasus FG / item tanpa LOT: MA dari mutasi IN gudang ini
            $avgCost = $this->getItemIncomingUnitCost($warehouseId, $itemId);

            if ($avgCost > 0.000001) {
                $totalCost = -($avgCost * $qty);
            } else {
                $avgCost = null;
                $totalCost = null;
            }
        }

        // CATAT MUTASI (OUT: qty_change -, total_cost -)
        $mutation = InventoryMutation::create([
            'date' => $date,
            'warehouse_id' => $warehouseId,
            'item_id' => $itemId,
            'qty_change' => -$qty,
            'direction' => 'out',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'source_line_id' => $sourceLineId,
            'cutting_job_bundle_id' => $cuttingJobBundleId,
            'notes' => $notes,
            'lot_id' => $lotId,
            'unit_cost' => $avgCost,
            'total_cost' => $totalCost,
            'created_by' => auth()->id(),
        ]);

        // UPDATE LotCost HANYA UNTUK PEMAKAIAN KAIN MENTAH
        if ($lotId && $affectLotCost && $avgCost !== null) {
            $this->lotCost->consume($lotId, $qty);
        }

        return $mutation;
    }

    /**
     * Consume allocated stock and perform stockOut atomically.
     */
    public function consumeAllocationAndStockOut(
        int $warehouseId,
        int $itemId,
        float|int|string $qty,
        string|\DateTimeInterface|null $date = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $notes = null,
        bool $allowNegative = false,
        ?int $lotId = null,
        float|int|string|null $unitCostOverride = null,
        bool $affectLotCost = true,
        ?int $cuttingJobBundleId = null,
        bool $strictNonNegative = false,
        ?int $sourceLineId = null
    ): ?InventoryMutation {
        $qty = $this->num($qty);
        if ($qty <= 0) {
            return null;
        }

        /** @var InventoryStock|null $stock */
        $stock = InventoryStock::where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->lockForUpdate()
            ->first();

        if ($stock) {
            $newAllocated = $this->num($stock->allocated_qty) - $qty;
            $stock->allocated_qty = max(0, $newAllocated); // Prevent negative allocation
            $stock->save();
        }

        return $this->stockOut(
            $warehouseId,
            $itemId,
            $qty,
            $date,
            $sourceType,
            $sourceId,
            $notes,
            $allowNegative,
            $lotId,
            $unitCostOverride,
            $affectLotCost,
            $cuttingJobBundleId,
            $strictNonNegative,
            $sourceLineId
        );
    }

    /**
     * Reserve stock without creating mutations and without deducting physical qty.
     * Increases allocated_qty.
     */
    public function reserveStock(
        int $warehouseId,
        int $itemId,
        float|int|string $qty,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?int $sourceLineId = null,
        bool $allowNegative = false
    ): void {
        $qty = $this->num($qty);
        if ($qty <= 0) {
            return;
        }

        /** @var InventoryStock $stock */
        $stock = InventoryStock::where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->lockForUpdate()
            ->first();

        if (! $stock) {
            $stock = InventoryStock::create([
                'warehouse_id' => $warehouseId,
                'item_id' => $itemId,
                'qty' => 0,
                'allocated_qty' => 0,
            ]);
        }

        // $allowNegative = true => izinkan over-reserve (mis. saat edit shipment),
        // pemblokiran stok kurang dilakukan di tahap submit/post (checkStockSufficiency).
        if (! $allowNegative) {
            $available = $stock->qty - $stock->allocated_qty;
            if (($available + 0.0000001) < $qty) {
                throw new \RuntimeException(
                    "Stok tersedia tidak mencukupi untuk di-reserve. Item {$itemId} Gudang {$warehouseId}. "
                    ."Tersedia: {$available}, Mau di-reserve: {$qty}"
                );
            }
        }

        $stock->allocated_qty = $this->num($stock->allocated_qty) + $qty;
        $stock->save();
    }

    /**
     * Release reserved stock. Decreases allocated_qty.
     */
    public function releaseStock(
        int $warehouseId,
        int $itemId,
        float|int|string $qty,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?int $sourceLineId = null
    ): void {
        $qty = $this->num($qty);
        if ($qty <= 0) {
            return;
        }

        /** @var InventoryStock|null $stock */
        $stock = InventoryStock::where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->lockForUpdate()
            ->first();

        if (! $stock) {
            return;
        }

        $newAllocated = $this->num($stock->allocated_qty) - $qty;
        $stock->allocated_qty = max(0, $newAllocated); // Prevent negative allocation
        $stock->save();
    }

    /**
     * Transfer stok antar gudang. (bisa bawa LOT juga)
     */
    public function transfer(
        int $fromWarehouseId,
        int $toWarehouseId,
        int $itemId,
        float|int|string $qty,
        string|\DateTimeInterface|null $date = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $notes = null,
        bool $allowNegative = false,
        ?int $lotId = null, // kalau lot-nya ikut pindah gudang
        ?int $cuttingJobBundleId = null, // FASE 1: tag dimensi produksi (per bundle)
    ): array {
        $qty = $this->num($qty);
        if ($qty <= 0) {
            return [];
        }

        $date = $this->normalizeDate($date);
        $mutations = [];

        DB::transaction(function () use (
            $fromWarehouseId,
            $toWarehouseId,
            $itemId,
            $qty,
            $date,
            $sourceType,
            $sourceId,
            $notes,
            $allowNegative,
            $lotId,
            $cuttingJobBundleId,
            &$mutations
        ) {
            // 🔹 Tentukan unit cost yang akan dibawa di transfer ini
            if ($lotId) {
                // Kalau ada LOT → pakai moving average per LOT
                $unitCostForTransfer = $this->lotCost->getAvgCost($lotId);
            } else {
                /**
                 * ✅ Non-LOT (FG/WIP) - PRIORITAS:
                 * 1) last known unit_cost dari ledger gudang asal (mutasi terakhir yang punya unit_cost)
                 * 2) snapshot cost (per-warehouse/global)
                 * 3) 0
                 *
                 * Ini penting untuk WIP-FIN → RTS supaya cost yang kebawa nyambung dengan jejak WIP-FIN.
                 */
                $unitCostForTransfer =
                $this->getLastKnownUnitCost($fromWarehouseId, $itemId) ?? $this->resolveUnitCostFromSnapshot($itemId, $fromWarehouseId) ?? 0.0;
            }

            $unitCostOverride = ($unitCostForTransfer > 0.000001) ? $unitCostForTransfer : null;

            // 1️⃣ OUT dari gudang asal
            $mutations['out'] = $this->stockOut(
                warehouseId: $fromWarehouseId,
                itemId: $itemId,
                qty: $qty,
                date: $date,
                sourceType: $sourceType ?? 'transfer_out',
                sourceId: $sourceId,
                notes: $notes,
                allowNegative: $allowNegative,
                lotId: $lotId,
                unitCostOverride: $unitCostOverride, // ✅ total_cost OUT ikut cost ini
                affectLotCost: (bool) $lotId, // LotCost hanya berubah kalau pakai LOT
                cuttingJobBundleId: $cuttingJobBundleId,
            );

            // 2️⃣ IN ke gudang tujuan
            $mutations['in'] = $this->stockIn(
                warehouseId: $toWarehouseId,
                itemId: $itemId,
                qty: $qty,
                date: $date,
                sourceType: $sourceType ?? 'transfer_in',
                sourceId: $sourceId,
                notes: $notes,
                lotId: $lotId,
                unitCost: $unitCostOverride, // ✅ cost ikut kebawa
                affectLotCost: (bool) $lotId,
                cuttingJobBundleId: $cuttingJobBundleId,
            );
        });

        return $mutations;
    }

    /**
     * Sesuaikan stok supaya sama dengan nilai baru (stock opname / physical adjust).
     * Akan membuat mutasi in/out sesuai selisih.
     */
    public function adjustTo(
        int $warehouseId,
        int $itemId,
        float|int|string $newQty,
        string|\DateTimeInterface|null $date = null,
        ?string $sourceType = 'adjustment',
        ?int $sourceId = null,
        ?string $notes = null,
        ?int $lotId = null, // bisa juga per LOT
        float|int|string|null $unitCostOverride = null, // untuk kunci unit_cost mutasi (terutama IN)
        bool $affectLotCost = true, // false untuk SO/adjustment biar LotCost aman
    ): ?InventoryMutation {
        $newQty = $this->num($newQty);
        $date = $this->normalizeDate($date);

        /** @var InventoryStock|null $stock */
        $stock = InventoryStock::where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->lockForUpdate()
            ->first();

        $current = $stock?->qty ?? 0;
        $diff = $newQty - $current;

        if (abs($diff) < 0.0000001) {
            return null;
        }

        $unitCostValue = $unitCostOverride !== null ? $this->num($unitCostOverride) : null;
        if ($unitCostValue !== null && $unitCostValue <= 0) {
            $unitCostValue = null;
        }

        if ($diff > 0) {
            return $this->stockIn(
                warehouseId: $warehouseId,
                itemId: $itemId,
                qty: $diff,
                date: $date,
                sourceType: $sourceType,
                sourceId: $sourceId,
                notes: $notes,
                lotId: $lotId,
                unitCost: $unitCostValue,
                affectLotCost: $affectLotCost,
            );
        }

        return $this->stockOut(
            warehouseId: $warehouseId,
            itemId: $itemId,
            qty: abs($diff),
            date: $date,
            sourceType: $sourceType,
            sourceId: $sourceId,
            notes: $notes,
            allowNegative: false,
            lotId: $lotId,
            unitCostOverride: $unitCostValue,
            affectLotCost: $affectLotCost,
        );
    }

    /**
     * Ambil daftar LOT yang memiliki saldo, bisa difilter per gudang dan per item.
     * Set $includeZeroBalance = true untuk termasuk LOT yang sudah habis (saldo 0/minus).
     * Dipakai di halaman Cutting Job Create agar LOT kosong tetap bisa dipilih (boleh minus di RM).
     */
    public function getAvailableLots(
        ?int $warehouseId = null,
        ?int $itemId = null,
        bool $includeZeroBalance = false,
    ): Collection {
        $q = InventoryMutation::query()
            ->selectRaw('
                lot_id,
                warehouse_id,
                item_id,
                SUM(qty_change) as qty_balance,
                MIN(CASE WHEN direction = \'in\' AND source_type = \'purchase_receipt\' THEN date END) as purchase_date,
                MIN(CASE WHEN direction = \'in\' THEN date END) as first_in_date
            ')
            ->whereNotNull('lot_id')
            ->groupBy('lot_id', 'warehouse_id', 'item_id')
            ->with([
                'lot.item',
                'warehouse',
            ])
            ->orderBy('lot_id')
            ->orderBy('warehouse_id');

        if (! $includeZeroBalance) {
            $q->having('qty_balance', '>', 0);
        }

        if ($warehouseId) {
            $q->where('warehouse_id', $warehouseId);
        }

        if ($itemId) {
            $q->where('item_id', $itemId);
        }

        $rows = $q->get();

        // Kalau include zero balance, langsung return (tidak di-cap ke stock on-hand)
        if ($includeZeroBalance) {
            return $rows;
        }

        return $this->capLotRowsToStock($rows);
    }

    private function capLotRowsToStock(Collection $rows): Collection
    {
        return $rows
            ->groupBy(fn ($row) => ((int) $row->warehouse_id).':'.((int) $row->item_id))
            ->flatMap(function (Collection $group) {
                $first = $group->first();
                if (! $first) {
                    return $group;
                }

                $stockQty = $this->getOnHandQty((int) $first->warehouse_id, (int) $first->item_id);
                $totalLotQty = (float) $group->sum('qty_balance');

                if ($stockQty <= 0) {
                    return collect();
                }

                if ($totalLotQty <= $stockQty + 0.000001) {
                    return $group;
                }

                $used = 0.0;
                $count = $group->count();

                return $group->values()->map(function ($row, int $index) use ($totalLotQty, $stockQty, $count, &$used) {
                    if ($index === $count - 1) {
                        $row->qty_balance = max(round($stockQty - $used, 4), 0);

                        return $row;
                    }

                    $qty = round(((float) $row->qty_balance / $totalLotQty) * $stockQty, 4);
                    $row->qty_balance = max($qty, 0);
                    $used += $qty;

                    return $row;
                });
            })
            ->filter(fn ($row) => (float) ($row->qty_balance ?? 0) > 0.000001)
            ->values();
    }

    // =====================================================================
    // HELPER
    // =====================================================================

    protected function normalizeDate(string|\DateTimeInterface|null $date): string
    {
        if ($date instanceof \DateTimeInterface) {
            return Carbon::instance($date)->toDateString();
        }

        if (is_string($date) && trim($date) !== '') {
            return Carbon::parse($date)->toDateString();
        }

        return now()->toDateString();
    }

    protected function num(float|int|string|null $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $value = trim((string) $value);
        $value = str_replace(' ', '', $value);

        // Kalau ada koma → anggap format Indonesia (1.234,56)
        if (strpos($value, ',') !== false) {
            $value = str_replace('.', '', $value);
            $value = str_replace(',', '.', $value);

            return (float) $value;
        }

        return (float) $value;
    }

    public function getBalance(int $warehouseId, int $itemId): float
    {
        return (float) InventoryMutation::query()
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->sum('qty_change');
    }

    public function getLotBalance(int $warehouseId, int $itemId, int $lotId): float
    {
        return (float) InventoryMutation::query()
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->where('lot_id', $lotId)
            ->sum('qty_change');
    }

    public function getLotPurchaseUnitCost(int $itemId, int $lotId): float
    {
        $query = InventoryMutation::query()
            ->where('item_id', $itemId)
            ->where('lot_id', $lotId)
            ->where('direction', 'in')
            ->where('source_type', 'purchase_receipt')
            ->whereNotNull('unit_cost');

        $totalQty = (float) $query->sum('qty_change');
        $totalCost = (float) $query->sum(DB::raw('qty_change * unit_cost'));

        if ($totalQty <= 0.000001) {
            return 0.0;
        }

        return $totalCost / $totalQty;
    }

    /**
     * Rata-rata unit_cost berdasarkan seluruh mutasi IN (historis) di gudang tsb.
     * Catatan: ini bukan MA "true perpetual" (tidak memperhitungkan OUT),
     * tapi cukup sebagai fallback untuk item tanpa override.
     */
    public function getItemIncomingUnitCost(int $warehouseId, int $itemId): float
    {
        $query = InventoryMutation::query()
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->where('direction', 'in')
            ->whereNotNull('unit_cost');

        $totalQty = (float) $query->sum('qty_change');
        $totalCost = (float) $query->sum('total_cost');

        if ($totalQty <= 0.000001) {
            // Shipment boleh membuat stok minus hanya jika tetap memiliki
            // dasar HPP. Saat belum ada mutasi IN, gunakan HPP master sebagai
            // fallback agar mutasi OUT tetap bisa dijurnal.
            $item = Item::query()
                ->whereKey($itemId)
                ->first(['id', 'base_unit_cost', 'hpp']);

            return (float) ($item?->base_unit_cost ?: $item?->hpp ?: 0);
        }

        return $totalCost / $totalQty;
    }

    /**
     * Nilai unit WIP untuk satu bundle produksi.
     *
     * Cost WIP tidak boleh diambil dari rata-rata seluruh item di gudang,
     * karena gudang WIP-CUT dapat berisi banyak job dengan HPP berbeda.
     * Gunakan hanya mutasi output cutting yang ditag ke bundle tersebut.
     */
    public function getBundleWipUnitCost(int $warehouseId, int $itemId, int $bundleId): float
    {
        $query = InventoryMutation::query()
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->where('cutting_job_bundle_id', $bundleId)
            ->whereIn('source_type', ['cutting_wip', 'cutting_qc_adjust_in'])
            ->where('direction', 'in')
            ->where('qty_change', '>', 0)
            ->whereNotNull('unit_cost');

        $totalQty = (float) $query->sum('qty_change');
        $totalCost = (float) $query->sum('total_cost');

        if ($totalQty <= 0.000001 || $totalCost <= 0.000001) {
            return 0.0;
        }

        return $totalCost / $totalQty;
    }

    public function getMovingAverageFgCost(int $fgWarehouseId, int $itemId): float
    {
        $row = InventoryMutation::query()
            ->selectRaw('
                COALESCE(SUM(CASE WHEN direction = "in"  THEN total_cost ELSE 0 END), 0) AS total_in_cost,
                COALESCE(SUM(CASE WHEN direction = "in"  THEN qty_change ELSE 0 END), 0) AS total_in_qty
            ')
            ->where('warehouse_id', $fgWarehouseId)
            ->where('item_id', $itemId)
            ->first();

        if (! $row || (float) $row->total_in_qty <= 0) {
            return 0.0;
        }

        return (float) ($row->total_in_cost / $row->total_in_qty);
    }

    public function getLotMovingAverageUnitCost(int $warehouseId, int $itemId, int $lotId): ?float
    {
        $mutation = DB::table('inventory_mutations')
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->where('lot_id', $lotId)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();

        if (! $mutation || $mutation->unit_cost === null) {
            return null;
        }

        return (float) $mutation->unit_cost;
    }

    public function getOnHandQty(int $warehouseId, int $itemId): float
    {
        /** @var InventoryStock|null $stock */
        $stock = InventoryStock::where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->first();

        return $this->num($stock?->qty ?? 0);
    }

    public function getAvailableStock(int $warehouseId, int $itemId): float
    {
        return $this->getOnHandQty($warehouseId, $itemId);
    }

    public function getStockSummaryForItem(int $itemId): array
    {
        $rows = InventoryStock::query()
            ->with('warehouse')
            ->where('item_id', $itemId)
            ->where('qty', '!=', 0)
            ->get();

        return $rows->map(function (InventoryStock $row) {
            $onHand = $this->num($row->qty ?? 0);
            $reserved = 0.0;
            $available = $onHand - $reserved;

            return [
                'warehouse_id' => $row->warehouse_id,
                'code' => $row->warehouse->code ?? null,
                'name' => $row->warehouse->name ?? null,
                'on_hand' => $onHand,
                'reserved' => $reserved,
                'available' => $available,
            ];
        })->values()->all();
    }

    /**
     * Return the quantity position for an item, optionally scoped to one
     * active warehouse. Availability is clamped per warehouse so stock in a
     * different warehouse cannot offset an over-allocation here.
     *
     * @return array{
     *   warehouses: array<int, array{warehouse_id:int,warehouse:string,on_hand:float,allocated:float,available:float}>,
     *   total: array{on_hand:float,allocated:float,available:float}
     * }
     */
    public function getStockPosition(int $itemId, ?Warehouse $warehouse = null): array
    {
        $rows = DB::table('inventory_stocks as s')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->where('s.item_id', $itemId)
            ->where('w.active', 1)
            ->when($warehouse, fn ($query) => $query->where('w.id', $warehouse->id))
            ->groupBy('w.id', 'w.code')
            ->orderBy('w.code')
            ->selectRaw('
                w.id as warehouse_id,
                w.code as warehouse,
                COALESCE(SUM(s.qty), 0) as on_hand,
                COALESCE(SUM(s.allocated_qty), 0) as allocated
            ')
            ->get();

        // A valid warehouse with no stock row still has a useful zero position.
        if ($warehouse && $rows->isEmpty()) {
            $rows = collect([(object) [
                'warehouse_id' => $warehouse->id,
                'warehouse' => $warehouse->code,
                'on_hand' => 0,
                'allocated' => 0,
            ]]);
        }

        $positions = $rows->map(function ($row): array {
            $onHand = (float) $row->on_hand;
            $allocated = (float) $row->allocated;

            return [
                'warehouse_id' => (int) $row->warehouse_id,
                'warehouse' => (string) $row->warehouse,
                'on_hand' => $onHand,
                'allocated' => $allocated,
                'available' => max($onHand - $allocated, 0),
            ];
        })->values();

        return [
            'warehouses' => $positions->all(),
            'total' => [
                'on_hand' => (float) $positions->sum('on_hand'),
                'allocated' => (float) $positions->sum('allocated'),
                // Sum per-warehouse availability: quantities in separate
                // warehouses are not fungible for ready-stock purposes.
                'available' => (float) $positions->sum('available'),
            ],
        ];
    }

    /**
     * Wrapper sederhana untuk transfer stok antar gudang.
     */
    public function move(
        int $itemId,
        int $fromWarehouseId,
        int $toWarehouseId,
        float|int|string $qty,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $notes = null,
        string|\DateTimeInterface|null $date = null,
        bool $allowNegative = false,
        ?int $lotId = null,
        ?int $cuttingJobBundleId = null, // FASE 1: tag dimensi produksi (per bundle)
    ): array {
        return $this->transfer(
            fromWarehouseId: $fromWarehouseId,
            toWarehouseId: $toWarehouseId,
            itemId: $itemId,
            qty: $qty,
            date: $date,
            sourceType: $referenceType,
            sourceId: $referenceId,
            notes: $notes,
            allowNegative: $allowNegative,
            lotId: $lotId,
            cuttingJobBundleId: $cuttingJobBundleId,
        );
    }

    /**
     * Adjust berbasis SELISIH qty.
     */
    public function adjustByDifference(
        int $warehouseId,
        int $itemId,
        float|int|string $qtyChange,
        string|\DateTimeInterface|null $date = null,
        ?string $sourceType = 'adjustment',
        ?int $sourceId = null,
        ?string $notes = null,
        ?int $lotId = null,
        bool $allowNegative = false,
        float|int|string|null $unitCostOverride = null,
        bool $affectLotCost = true,
        ?int $cuttingJobBundleId = null, // FASE 1: tag dimensi produksi (per bundle)
    ): ?InventoryMutation {
        $diff = $this->num($qtyChange);
        if (abs($diff) < 0.0000001) {
            return null;
        }

        $date = $this->normalizeDate($date);

        if ($diff > 0) {
            return $this->stockIn(
                warehouseId: $warehouseId,
                itemId: $itemId,
                qty: $diff,
                date: $date,
                sourceType: $sourceType,
                sourceId: $sourceId,
                notes: $notes,
                lotId: $lotId,
                unitCost: $unitCostOverride,
                affectLotCost: $affectLotCost,
                cuttingJobBundleId: $cuttingJobBundleId,
            );
        }

        return $this->stockOut(
            warehouseId: $warehouseId,
            itemId: $itemId,
            qty: abs($diff),
            date: $date,
            sourceType: $sourceType,
            sourceId: $sourceId,
            notes: $notes,
            allowNegative: $allowNegative,
            lotId: $lotId,
            unitCostOverride: $unitCostOverride,
            affectLotCost: $affectLotCost,
            cuttingJobBundleId: $cuttingJobBundleId,
        );
    }

    public function getActiveUnitCost(Item $item, ?int $warehouseId = null): float
    {
        $snapshot = ItemCostSnapshot::getActiveForItem($item->id, $warehouseId);

        return (float) ($snapshot?->unit_cost ?? 0.0);
    }

    protected function resolveUnitCostFromSnapshot(int $itemId, ?int $warehouseId = null): ?float
    {
        $item = Item::find($itemId);
        if (! $item) {
            return null;
        }

        // prioritas: snapshot per-warehouse (kalau ada)
        $cost = (float) ($this->getActiveUnitCost($item, $warehouseId) ?? 0.0);
        if ($cost > 0.000001) {
            return $cost;
        }

        // fallback: snapshot global
        $costGlobal = (float) ($this->getActiveUnitCost($item, null) ?? 0.0);
        if ($costGlobal > 0.000001) {
            return $costGlobal;
        }

        return null;
    }

    /**
     * ✅ NEW: Ambil unit_cost terakhir yang "tercatat" untuk item pada gudang tertentu.
     * Dipakai untuk carry-cost transfer non-LOT (WIP/FG), agar nyambung dengan ledger gudang asal.
     */
    public function getLastKnownUnitCost(int $warehouseId, int $itemId): ?float
    {
        $row = InventoryMutation::query()
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->whereNotNull('unit_cost')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();

        if (! $row) {
            return null;
        }

        $cost = (float) $row->unit_cost;

        return ($cost > 0.000001) ? $cost : null;
    }

    public function getStockQty(int $warehouseId, int $itemId): float
    {
        $stock = \App\Models\InventoryStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->first();

        return (float) ($stock?->qty ?? 0);
    }

    public function reverseBySource(
        array $originalSourceTypes,
        int $originalSourceId,
        string $voidSourceType,
        int $voidSourceId,
        ?string $notesPrefix = null,
        string|\DateTimeInterface|null $date = null,
    ): void {
        $date = $this->normalizeDate($date);

        // Reversal repeatable & idempotent.
        //
        // Dulu: guard keras "sudah pernah di-reverse" yang mengunci reversal
        // seumur (voidSourceType, voidSourceId). Masalahnya untuk siklus yang
        // bisa berulang (mis. QC cutting dibatalkan → QC ulang → batalkan lagi),
        // penanda lama memblok reversal yang sah.
        //
        // Sekarang: hanya membalik mutasi asli yang DIBUAT SETELAH reversal
        // terakhir (id lebih besar dari reversal terakhir). Kalau tidak ada
        // yang baru → no-op (tidak melempar error), sehingga aman diulang.
        $lastReversalId = (int) InventoryMutation::query()
            ->where('source_type', $voidSourceType)
            ->where('source_id', $voidSourceId)
            ->max('id');

        $rows = InventoryMutation::query()
            ->whereIn('source_type', $originalSourceTypes)
            ->where('source_id', $originalSourceId)
            ->when($lastReversalId > 0, fn ($q) => $q->where('id', '>', $lastReversalId))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($rows->isEmpty()) {
            // Sudah ter-reverse sebelumnya & tidak ada mutasi baru → idempotent no-op.
            if ($lastReversalId > 0) {
                return;
            }
            throw new \RuntimeException('Mutasi sumber tidak ditemukan untuk reverse.');
        }

        // Auto BOM QC memakai lot asal sebagai dimensi biaya. Saat dibatalkan,
        // qty dan total cost lot tersebut harus dipulihkan agar saldo lot dan
        // mutasi tetap konsisten. Alur lama lainnya mempertahankan perilaku
        // sebelumnya dan tidak mengubah moving average lot.
        $restoreLotCost = in_array(JournalService::SRC_CUTTING_QC_SEWING_SUPPLY, $originalSourceTypes, true)
            || in_array(\App\Services\Production\SewingPickupRejectSupplyService::SOURCE, $originalSourceTypes, true);

        // Reject Susulan dapat mengembalikan sebagian sewing_supply ke RM
        // sebelum QC Cutting dibatalkan. Kurangi bagian tersebut dari
        // reversal QC agar qty/biaya lot tidak dipulihkan dua kali.
        $returnedQcSupplyByItemLot = [];
        if (in_array(JournalService::SRC_CUTTING_QC_SEWING_SUPPLY, $originalSourceTypes, true)) {
            $bundleIds = DB::table('cutting_job_bundles')
                ->where('cutting_job_id', $originalSourceId)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $lineIds = $bundleIds === []
                ? []
                : DB::table('sewing_pickup_lines')
                    ->whereIn('cutting_job_bundle_id', $bundleIds)
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

            if ($lineIds !== []) {
                $returnedQcSupplyByItemLot = DB::table('inventory_mutations')
                    ->whereIn('source_type', [
                        \App\Services\Production\SewingPickupRejectSupplyService::SOURCE,
                        \App\Services\Production\SewingPickupRejectSupplyService::VOID_SOURCE,
                    ])
                    ->whereIn('source_id', $lineIds)
                    ->when($lastReversalId > 0, fn ($query) => $query->where('id', '>', $lastReversalId))
                    ->groupBy('item_id', 'lot_id')
                    ->selectRaw('item_id, lot_id, SUM(qty_change) as qty')
                    ->get()
                    ->mapWithKeys(fn ($row): array => [
                        (int) $row->item_id.':'.($row->lot_id !== null ? (int) $row->lot_id : 'none') => max((float) $row->qty, 0.0),
                    ])
                    ->all();
            }
        }

        foreach ($rows as $m) {
            $delta = -$this->num($m->qty_change); // reverse

            if (in_array(JournalService::SRC_CUTTING_QC_SEWING_SUPPLY, $originalSourceTypes, true)) {
                $lotKey = (int) $m->item_id.':'.($m->lot_id !== null ? (int) $m->lot_id : 'none');
                $returnedQty = (float) ($returnedQcSupplyByItemLot[$lotKey] ?? 0.0);
                if ($returnedQty > 0.000001) {
                    $originalQty = abs((float) $m->qty_change);
                    $usedReturnQty = min($returnedQty, $originalQty);
                    $delta = $delta > 0
                        ? max($delta - $usedReturnQty, 0.0)
                        : min($delta + $usedReturnQty, 0.0);
                    $returnedQcSupplyByItemLot[$lotKey] = max($returnedQty - $usedReturnQty, 0.0);
                }
            }

            if (abs($delta) <= 0.000001) {
                continue;
            }

            $note = trim(
                ($notesPrefix ? $notesPrefix.' | ' : '')
                ."reverse mut#{$m->id}"
                .($m->notes ? " | {$m->notes}" : '')
            );

            // ✅ unitCostOverride memakai unit_cost lama supaya total_cost
            // kembali dengan cost yang sama.
            $this->adjustByDifference(
                warehouseId: (int) $m->warehouse_id,
                itemId: (int) $m->item_id,
                qtyChange: $delta,
                date: $date,
                sourceType: $voidSourceType,
                sourceId: $voidSourceId,
                notes: $note,
                lotId: $m->lot_id ? (int) $m->lot_id : null,
                allowNegative: false,
                unitCostOverride: $m->unit_cost !== null ? (float) $m->unit_cost : null,
                affectLotCost: $restoreLotCost,
                cuttingJobBundleId: $m->cutting_job_bundle_id ? (int) $m->cutting_job_bundle_id : null,
            );
        }
    }
}
