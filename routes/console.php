<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('production:seed-boms {--force : Jalankan tanpa konfirmasi saat environment production}', function () {
    $this->info('Generate BOM produksi sendiri...');

    $code = $this->call('db:seed', [
        '--class' => Database\Seeders\ItemBomSeeder::class,
        '--force' => (bool) $this->option('force'),
    ]);

    if ($code !== 0) {
        $this->error('Seeder BOM gagal dijalankan.');

        return 1;
    }

    $rows = DB::table('items as i')
        ->join('item_categories as c', 'c.id', '=', 'i.item_category_id')
        ->leftJoin('item_boms as b', 'b.item_id', '=', 'i.id')
        ->where('i.type', 'finished_good')
        ->where('c.code', '!=', 'SHT')
        ->groupBy('c.code')
        ->orderBy('c.code')
        ->selectRaw('
            c.code as kategori,
            COUNT(i.id) as total_fg,
            SUM(CASE WHEN b.id IS NOT NULL AND b.active = 1 THEN 1 ELSE 0 END) as total_bom
        ')
        ->get();

    if ($rows->isNotEmpty()) {
        $this->newLine();
        $this->table(
            ['Kategori', 'FG', 'BOM Aktif'],
            $rows->map(fn ($r) => [
                $r->kategori,
                (int) $r->total_fg,
                (int) $r->total_bom,
            ])->all()
        );
    }

    $this->info('Selesai.');

    return 0;
})->purpose('Generate BOM finished goods produksi sendiri kecuali kategori SHT.');

// ─────────────────────────────────────────────────────────────────────────
// CATATAN: name() harus statis (jangan uniqid) — withoutOverlapping() memakai
// nama event sebagai kunci mutex; nama yang berubah tiap proses membuat
// pencegahan overlap tidak pernah bekerja.
//
// Jadwal sales:rebuild-daily-item-sales & inventory:recalc-ads-from-daily
// didefinisikan SEKALI di bootstrap/app.php (01:00 / 01:10) — jangan
// diduplikasi di sini.
//
// Jadwal ads (marketplace:sync-ads / --hourly) juga ada di bootstrap/app.php.
// ─────────────────────────────────────────────────────────────────────────

// ── Storefront product ranking (setiap jam) ───────────────────────────────
Schedule::call(fn () => Artisan::call('storefront:rank-products'))
    ->hourly()
    ->name('storefront-rank')
    ->withoutOverlapping(30);

// Order: tarik data order terbaru tiap 5 menit
Schedule::call(fn () => Artisan::call('marketplace:sync-orders'))
    ->everyFiveMinutes()
    ->name('sync-orders')
    ->withoutOverlapping(15);

// Sambungkan income yang sudah tersimpan sebelum order tersedia. Hook pada
// proses import/API menangani kasus real-time; scheduler ini menjadi safety-net
// tanpa perlu klik tombol atau menjalankan command secara manual.
Schedule::call(fn () => Artisan::call('marketplace:reconcile-income', [
    '--limit' => 500,
]))
    ->everyFiveMinutes()
    ->name('reconcile-marketplace-income')
    ->withoutOverlapping(15);

Schedule::command('marketplace:run-voucher-automations')
    ->everyMinute()
    ->name('run-voucher-automations')
    ->withoutOverlapping(5);

// Verifikasi status order yang masih aktif ke API setelah sync order. Sweep ini
// juga mencakup SHIPPED/TO_CONFIRM_RECEIVE supaya COMPLETED tidak menunggu
// histori sync besar, serta memakai guard agar response API yang stale tidak
// menurunkan status lokal.
Schedule::command('marketplace:verify-processed-orders --apply --limit=50')
    ->cron('2-59/5 * * * *')
    ->name('verify-processed-orders')
    ->withoutOverlapping(15);

// Tracking pengiriman diperiksa terpisah dari status order agar order gagal
// kirim bisa terlihat lebih awal tanpa memanggil API saat halaman dibuka.
Schedule::command('marketplace:sync-failed-deliveries --apply --limit=30')
    ->cron('11,41 * * * *')
    ->name('sync-failed-deliveries')
    ->withoutOverlapping(30);

Schedule::command('marketplace:sync-failed-deliveries --tiktok-cancelled --apply --limit=30')
    ->cron('16,46 * * * *')
    ->name('sync-tiktok-cancelled-tracking')
    ->withoutOverlapping(30);

// Repair data lokal yang rusak tanpa memajukan status order berdasarkan
// fulfillment lokal saja. Pemindahan status ditangani verifier API di atas.
Schedule::command('marketplace:repair-stuck-orders --apply --limit=500 --only-missing-fulfillment')
    ->cron('3-59/5 * * * *')
    ->name('repair-stuck-orders')
    ->withoutOverlapping(15);

// Pesanan Kilat (booking) + enrichment order_sn tiap jam
// (dipindahkan dari app/Console/Kernel.php yang tidak dipakai Laravel 12)
Schedule::call(fn () => Artisan::call('marketplace:sync-bookings'))
    ->hourlyAt(17) // digeser dari :00 agar tidak tabrakan dengan sync lain
    ->name('sync-bookings')
    ->withoutOverlapping(30);

// Periksa tahap perjalanan booking SHIPPED secara bertahap agar status tiba di
// gudang dapat dibedakan tanpa memanggil API saat daftar pesanan dibuka.
Schedule::command('marketplace:sync-booking-tracking', [
    '--limit' => 30,
    '--stale-minutes' => 60,
])
    ->everyTenMinutes()
    ->name('sync-booking-tracking')
    ->withoutOverlapping(15);

Schedule::call(fn () => Artisan::call('marketplace:sync-returns'))
    ->hourlyAt(37) // digeser dari :00 agar tidak tabrakan dengan sync lain
    ->name('sync-returns')
    ->withoutOverlapping(30);

// Jalur settlement terbaru mengikuti autosync order: cek ulang order 3 hari
// terakhir setiap 5 menit. Mode resync diperlukan karena nilai final dari Shopee
// dapat berubah setelah order sebelumnya sudah tersimpan sebagai CAIR • FINAL.
// Rentang pendek ini sengaja dipisahkan dari --all agar histori lama tidak terus
// dipanggil ulang dan API tidak dibebani seluruh database setiap 5 menit.
Schedule::call(fn () => Artisan::call('marketplace:sync-settlements', [
    '--from' => now()->subDays(3)->toDateString(),
    '--to' => now()->toDateString(),
    '--limit' => 100,
    '--newest-first' => true,
    '--resync' => true,
]))
    ->everyFiveMinutes()
    ->name('sync-recent-settlements')
    ->withoutOverlapping(15);

// TikTok tidak masuk ke sync-settlements karena tidak memiliki endpoint
// escrow Shopee. Jalankan Finance v202501 + estimasi unsettled v202507 pada
// jendela order terbaru. Mode MISSING mencegah order yang sudah final dipanggil
// ulang terus-menerus dan mengurangi risiko rate limit TikTok Finance.
Schedule::call(fn () => Artisan::call('marketplace:sync-finance', [
    '--from' => now()->subDays(3)->toDateString(),
    '--to' => now()->toDateString(),
    '--mode' => 'missing',
    '--channel' => 'tiktok',
    '--store_id' => 'all',
]))
    ->everyFifteenMinutes()
    ->name('sync-recent-tiktok-finance')
    // The finance command has a 45-minute runtime guard. Keep the scheduler
    // mutex alive longer than that guard so a slow statement scan cannot be
    // started again while the previous run is still finishing.
    ->withoutOverlapping(60);

// Daftar mutasi akun dan detail statement TikTok disimpan terpisah dari
// settlement order. Halaman transaksi membaca tabel lokal; scheduler ini
// mengisi/menyegarkan tabel tersebut tanpa memanggil API dari request UI.
Schedule::call(fn () => Artisan::call('marketplace:sync-tiktok-financial-transactions', [
    '--days' => 3,
    '--source' => 'all',
    '--store_id' => 'all',
]))
    ->everyThirtyMinutes()
    ->name('sync-recent-tiktok-financial-transactions')
    ->withoutOverlapping(60);

// Periksa cakupan API iklan dan antrekan hanya rentang yang tertinggal.
Schedule::command('marketplace:ads-sync-health --days=3 --repair --refresh-daily')
    ->everyThirtyMinutes()
    ->name('repair-recent-ads-sync-coverage')
    ->withoutOverlapping(25)
    ->appendOutputTo(storage_path('logs/ads-sync-health.log'));

// Audit angka laporan kemarin per toko setelah sinkronisasi malam.
Schedule::command('marketplace:audit-sales-reconciliation --all-stores')
    ->dailyAt('04:20')
    ->withoutOverlapping(60)
    ->appendOutputTo(storage_path('logs/sales-reconciliation.log'));

// Mutasi wallet Shopee disimpan lokal agar halaman transaksi tidak perlu
// memanggil API Shopee setiap kali filter atau pagination berubah.
Schedule::call(fn () => Artisan::call('marketplace:sync-shopee-wallet-transactions', [
    '--days' => 3,
    '--store_id' => 'all',
]))
    ->everyThirtyMinutes()
    ->name('sync-recent-shopee-wallet-transactions')
    ->withoutOverlapping(60);

// Refresh audit kualitas setelah finance sync selesai. Perintah ini hanya
// membaca settlement/item lokal dan memperbarui status kualitas; tidak memanggil
// API marketplace sehingga aman dijalankan terpisah dari sync TikTok.
Schedule::command('marketplace:refresh-data-quality', [
    '--store_id' => 'all',
])
    ->cron('8,23,38,53 * * * *')
    ->name('refresh-marketplace-finance-quality')
    ->withoutOverlapping(20);

Schedule::call(fn () => Artisan::call('marketplace:sync-settlements', [
    '--all' => true,
]))
    ->cron('7 */4 * * *') // tiap 4 jam di menit :07 (sebelumnya :00, tabrakan dengan sync-finance)
    ->name('sync-settlements')
    ->withoutOverlapping(60);

// Ambil estimated_escrow_amount untuk order pending setelah sync settlement nominal.
Schedule::call(fn () => Artisan::call('marketplace:sync-income-details'))
    ->cron('15 */4 * * *')
    ->name('sync-income-details')
    ->withoutOverlapping();

// Isi tanggal dana cair lewat GetEscrowList setelah settlement nominal
// selesai. Jalur terpisah supaya endpoint release yang bermasalah tidak menggagalkan
// sync settlement utama; lock per toko tetap sama agar tidak overlap.
Schedule::call(fn () => Artisan::call('marketplace:sync-released-settlements'))
    ->cron('22 */4 * * *')
    ->name('sync-released-settlements')
    ->withoutOverlapping();

// Finance: sync order → settlement → COGS setiap 4 jam (profit per order)
Schedule::call(fn () => Artisan::call('marketplace:sync-finance', [
    '--months' => 1,
    '--mode' => 'missing',
]))
    ->cron('37 */4 * * *') // tiap 4 jam di menit :37 (sebelumnya :00, tabrakan dengan sync-settlements)
    ->name('sync-finance')
    ->withoutOverlapping();

// Finance ledger baru: pilot satu toko Shopee, aktif hanya setelah verifikasi
// sumber payout. Backfill + payout API saja; tidak mem-posting jurnal/bank.
Schedule::call(fn () => Artisan::call('marketplace:finance-pilot-sync', [
    '--store' => config('marketplace.finance_pilot_store_name'),
    '--from' => now()->subDays(7)->toDateString(),
    '--to' => now()->toDateString(),
    '--apply' => true,
]))
    ->dailyAt('03:10')
    ->when(fn (): bool => (bool) config('marketplace.finance_pilot_sync_enabled'))
    ->name('sync-greatfit-finance-ledger-pilot')
    ->withoutOverlapping();

// Biaya iklan wallet Shopee adalah sumber subledger terpisah dari order,
// settlement, dan HPP. Ambil rolling 15 hari agar koreksi transaksi terbaru
// ikut tersinkron; service memecah rentang yang lebih panjang saat backfill.
Schedule::call(fn () => Artisan::call('marketplace:sync-shopee-ad-wallet', [
    '--from' => now()->subDays(14)->toDateString(),
    '--to' => now()->toDateString(),
]))
    ->cron('52 */4 * * *')
    ->name('sync-shopee-ad-wallet')
    ->withoutOverlapping();

// Payout wallet withdrawal disimpan sebagai Finance settlement. Statusnya
// tetap WITHDRAWN/belum verifikasi bank sampai ada rekonsiliasi independen;
// command ini tidak membuat jurnal accounting.
Schedule::command('marketplace:sync-wallet-payouts', [
    '--from' => now()->subDays(14)->toDateString(),
    '--to' => now()->toDateString(),
    '--trigger' => 'schedule',
])
    ->cron('59 */4 * * *')
    ->name('sync-wallet-payouts')
    ->withoutOverlapping(30);

Schedule::call(fn () => Artisan::call('marketplace:sync-chats'))
    ->everyMinute()
    ->name('sync-chats')
    ->withoutOverlapping(5);

// Produk: sync dari Shopee + snapshot harian metrik (stok/harga/terjual)
Schedule::call(fn () => Artisan::call('marketplace:snapshot-products', ['--sync' => true]))
    ->dailyAt('23:45')
    ->name('snapshot-products')
    ->withoutOverlapping(60);

// Shopee Brand Portal performance: tarik 7 hari terakhir agar metrik yang
// terlambat final (refund/voucher/order) ikut diperbarui.
Schedule::command('marketplace:sync-shopee-performance')
    ->dailyAt('02:30')
    ->name('sync-shopee-performance')
    ->withoutOverlapping(60);

// Naikkan Produk: mesin boost terjadwal (jam-tetap + rotasi otomatis, maks 5 / 4 jam)
Schedule::call(fn () => Artisan::call('marketplace:run-boosts'))
    ->everyFiveMinutes()
    ->name('run-boosts')
    ->withoutOverlapping(15);

// Claim jadwal pause/resume Ads dan kirim eksekusinya ke queue ads.
Schedule::command('marketplace:run-ads-campaign-schedules')
    ->everyMinute()
    ->name('run-ads-campaign-schedules')
    ->withoutOverlapping(5);

// Proses antrean job CEPAT (order webhook, download resi, quality audit) lewat cron —
// tanpa perlu queue worker daemon terpisah. Drain tiap menit sampai antrean kosong.
// --queue=default,labels,marketplace-quality: queue default (webhook, promosi kilat) SELALU didahulukan;
// unduhan resi ('labels') dan audit kualitas ('marketplace-quality') diproses saat default kosong.
Schedule::call(fn () => Artisan::call('queue:work', ['--queue' => 'default,labels,marketplace-quality', '--stop-when-empty' => true, '--max-time' => 55, '--tries' => 3, '--sleep' => 1]))
    ->everyMinute()
    ->name('queue-work')
    ->withoutOverlapping(5);

// Retur berjalan terpisah karena satu sync dapat mengambil banyak halaman dan
// detail aktif. Retry window lebih panjang dari job timeout agar job tidak
// diambil worker kedua sebelum proses pertama selesai.
Schedule::call(fn () => Artisan::call('queue:work', [
    'connection' => 'marketplace_returns',
    '--queue' => 'marketplace-returns',
    '--stop-when-empty' => true,
    '--max-time' => 280,
    '--timeout' => 1800,
    '--tries' => 3,
    '--sleep' => 1,
]))
    ->everyMinute()
    ->name('queue-work-marketplace-returns')
    ->withoutOverlapping(35);

// Antrean 'ads' khusus sinkronisasi Shopee Ads. Job ini sengaja dipisah dari
// default/labels karena satu rentang tanggal dapat melakukan banyak panggilan
// API dan memiliki timeout job sampai 30 menit.
Schedule::call(fn () => Artisan::call('queue:work', [
    '--queue' => 'ads',
    '--stop-when-empty' => true,
    '--max-time' => 280,
    '--timeout' => 1800,
    '--tries' => 10,
    '--sleep' => 2,
]))
    ->everyMinute()
    ->name('queue-work-ads')
    ->withoutOverlapping(10);

// Settlement/Finance memakai connection khusus dengan retry_after panjang agar
// job ratusan order tidak diambil ulang setelah 90 detik dan tidak dibunuh oleh
// timeout worker default. Semua job pada queue heavy wajib memakai connection
// ini; worker default tidak boleh ikut mengambilnya dengan timeout yang pendek.
Schedule::call(fn () => Artisan::call('queue:work', [
    'connection' => 'heavy',
    '--queue' => 'heavy',
    '--stop-when-empty' => true,
    '--max-time' => 280,
    '--timeout' => 3000,
    '--tries' => 1,
    '--sleep' => 2,
]))
    ->everyFiveMinutes()
    ->name('queue-work-settlement-heavy')
    ->withoutOverlapping(10);

// Audit alokasi inventory harian
// (dipindahkan dari app/Console/Kernel.php yang tidak dipakai Laravel 12)
Schedule::call(fn () => Artisan::call('inventory:audit-allocated'))
    ->dailyAt('00:45')
    ->name('audit-inventory-allocated')
    ->withoutOverlapping();

// Auto-cleanup file resi (.pdf.gz) setiap malam pukul 01:00
Schedule::call(fn () => Artisan::call('marketplace:cleanup-labels'))
    ->dailyAt('01:00')
    ->name('cleanup-labels')
    ->withoutOverlapping();

// Pertahankan log API Shopee hanya 14 hari agar payload metadata tidak
// tumbuh tanpa batas. Command akan membatalkan cleanup jika SQLite korup.
Schedule::command('shopee:cleanup-api-logs --days=14 --redact-days=1 --force')
    ->dailyAt('01:20')
    ->name('cleanup-shopee-api-logs')
    ->withoutOverlapping();
