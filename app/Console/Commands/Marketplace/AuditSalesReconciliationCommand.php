<?php

namespace App\Console\Commands\Marketplace;

use App\Models\Store;
use App\Services\Marketplace\MarketplaceSalesReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class AuditSalesReconciliationCommand extends Command
{
    protected $signature = 'marketplace:audit-sales-reconciliation
        {--date= : Tanggal laporan YYYY-MM-DD, default kemarin}
        {--store= : ID toko}
        {--all-stores : Periksa setiap toko Shopee dan TikTok aktif secara terpisah}';

    protected $description = 'Bandingkan KPI, rincian harian dan detail penjualan tanpa mengubah data marketplace.';

    public function handle(MarketplaceSalesReconciliationService $audit): int
    {
        $date = $this->option('date') ?? now()->subDay()->toDateString();
        $store = $this->option('store');
        if (! is_string($date) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || ($store !== null && (! ctype_digit((string) $store) || (int) $store < 1))) {
            $this->error('Tanggal atau ID toko tidak valid.');

            return self::INVALID;
        }

        if ($this->option('all-stores') && $store !== null) {
            $this->error('Pilih --store atau --all-stores.');

            return self::INVALID;
        }
        $stores = $this->option('all-stores')
            ? Store::query()->where('is_active', true)->where('status', 'active')
                ->whereHas('channel', fn ($q) => $q->whereRaw("LOWER(code) IN ('shopee','shp','tiktok','ttk','tkt','tt')"))
                ->orderBy('id')->pluck('id')->all()
            : [$store === null ? null : (int) $store];
        if ($stores === []) {
            $this->warn('Tidak ada toko aktif untuk diperiksa.');

            return 2;
        }

        $exit = self::SUCCESS;
        foreach ($stores as $storeId) {
            try {
                $result = $audit->audit($date, $storeId === null ? null : (int) $storeId);
            } catch (\Throwable $exception) {
                Log::warning('Audit penjualan gagal', [
                    'date' => $date, 'store_id' => $storeId, 'exception' => class_basename($exception),
                ]);
                $this->error("Audit gagal untuk toko ".($storeId ?? 'semua').". Periksa log aplikasi.");
                $exit = self::FAILURE;

                continue;
            }
            $this->line("{$date} | toko=".($storeId ?? 'semua')." | status={$result['status']}");
            foreach ($result['checks'] as $field => $check) {
                if (! $check['ok']) {
                    $this->warn("Selisih: {$field}".(isset($check['daily'])
                        ? " | harian={$check['daily']} KPI={$check['kpi']} detail={$check['detail']}" : ''));
                }
            }
            if ($result['estimated']) {
                $this->warn('Data masih estimasi atau belum lengkap. Periksa status sinkronisasi dan HPP.');
            }
            if ($result['status'] === 'mismatch') {
                $exit = self::FAILURE;
            } elseif ($result['status'] !== 'consistent' && $exit === self::SUCCESS) {
                $exit = 2;
            }
        }

        return $exit;
    }
}
