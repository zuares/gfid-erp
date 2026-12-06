<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MarketplaceMarkBookingStubsCommand extends Command
{
    protected $signature = 'marketplace:mark-booking-stubs
        {--date-from= : Tanggal awal YYYY-MM-DD}
        {--date-to= : Tanggal akhir YYYY-MM-DD}
        {--store-id=all : Store ID atau all}
        {--write : Simpan penandaan not_applicable ke database}';

    protected $description = 'Tandai booking-only marketplace order tanpa penjualan sebagai not applicable.';

    public function handle(): int
    {
        $dateFrom = $this->option('date-from');
        $dateTo = $this->option('date-to');
        $storeId = (string) $this->option('store-id');
        $write = (bool) $this->option('write');

        $query = DB::table('marketplace_orders as mo')
            ->join('marketplace_bookings as mb', function ($join): void {
                $join->on('mb.store_id', '=', 'mo.store_id')
                    ->whereNull('mb.order_sn')
                    ->whereRaw("mb.booking_sn = COALESCE(NULLIF(mo.booking_sn, ''), mo.channel_order_id)");
            })
            ->leftJoin('marketplace_order_settlements as ms', 'ms.order_id', '=', 'mo.id')
            ->whereRaw('COALESCE(mo.total_amount, 0) = 0')
            ->whereRaw('COALESCE(mo.total_paid_customer, 0) = 0')
            ->whereRaw('COALESCE(mo.subtotal_items, 0) = 0')
            ->where(function ($query): void {
                $query->whereNull('ms.settlement_time')
                    ->whereRaw('ABS(COALESCE(ms.final_income, 0)) = 0')
                    ->orWhereNull('ms.id');
            })
            ->when($dateFrom, fn ($q) => $q->whereRaw('COALESCE(mo.ordered_at, mo.order_date) >= ?', [$dateFrom.' 00:00:00']))
            ->when($dateTo, fn ($q) => $q->whereRaw('COALESCE(mo.ordered_at, mo.order_date) <= ?', [$dateTo.' 23:59:59']))
            ->when($storeId !== 'all', fn ($q) => $q->where('mo.store_id', (int) $storeId))
            ->select(['mo.id', 'mo.store_id', 'mo.channel_order_id', 'mo.order_status', 'mb.booking_status'])
            ->orderBy('mo.id');

        $rows = $query->get();
        $this->info(($write ? 'Menjalankan penandaan.' : 'DRY-RUN (database belum diubah).'));
        $this->line('Booking stub teridentifikasi: '.$rows->count());

        if ($rows->isEmpty()) {
            return self::SUCCESS;
        }

        $this->table(
            ['store_id', 'order_id', 'channel_order_id', 'order_status', 'booking_status'],
            $rows->take(10)->map(fn ($row) => [
                $row->store_id,
                $row->id,
                $row->channel_order_id,
                $row->order_status,
                $row->booking_status,
            ])->all(),
        );

        if ($write) {
            $now = now();
            foreach ($rows->chunk(200) as $chunk) {
                DB::table('marketplace_orders')
                    ->whereIn('id', $chunk->pluck('id')->all())
                    ->update([
                        'financial_data_status' => 'not_applicable',
                        'financial_issue_reason' => 'booking_stub_without_sale',
                        'financial_checked_at' => $now,
                        'updated_at' => $now,
                    ]);
            }
            $this->info('Penandaan selesai: '.$rows->count().' order.');
        } else {
            $this->comment('Gunakan --write setelah hasil audit disetujui.');
        }

        return self::SUCCESS;
    }
}
