<?php

namespace App\Console\Commands\Marketplace;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillReceivedReturnHppCommand extends Command
{
    protected $signature = 'marketplace:backfill-received-return-hpp {--apply : Simpan status layak jual untuk item yang sudah diposting}';

    protected $description = 'Selaraskan HPP penerimaan WH-RTS yang sudah diperiksa dengan status layak jual';

    public function handle(): int
    {
        $query = DB::table('shipment_return_lines')
            ->whereIn('shipment_return_id', DB::table('shipment_returns')->select('id')->where('status', 'posted'))
            ->where(function ($query) {
                $query->whereNull('profit_disposition')->orWhereIn('profit_disposition', ['', 'pending']);
            });

        $count = $this->option('apply')
            ? $query->update(['profit_disposition' => 'sellable'])
            : $query->count();

        // Preserve explicit damage decisions and historical review metadata.
        $this->info(($this->option('apply') ? 'Diperbarui' : 'Pratinjau').' '.$count.' item retur posted.');
        return self::SUCCESS;
    }
}
