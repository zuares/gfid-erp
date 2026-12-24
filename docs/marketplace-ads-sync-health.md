# Pemantauan sinkronisasi iklan

Riwayat `marketplace_ads_sync_health_runs` mencatat cakupan API per toko untuk
Shopee Ads Daily, wallet Shopee, dan Finance TikTok. Respons kosong yang valid
tetap dicatat sebagai berhasil. Status tersebut membuktikan rentang telah
diperiksa, bukan memastikan biaya final sudah dilaporkan platform.

## Penerapan

Jalankan migration sebelum menjalankan versi aplikasi ini. Pastikan scheduler
Laravel dipanggil setiap menit dan worker memproses antrean `ads` serta
`heavy`. Gunakan cache bersama untuk lock dan deduplikasi pada semua server.
Jadwal pemeriksaan berjalan setiap 30 menit dan menulis
`storage/logs/ads-sync-health.log`.

```sh
php artisan migrate --force
php artisan schedule:list
php artisan marketplace:ads-sync-health --days=3
```

Perintah terakhir hanya membaca status dan mengembalikan exit code 1 bila
cakupan belum sehat. Tambahkan `--store=8` untuk satu toko. Gunakan
`--repair` untuk mengantrekan pemulihan, yang memanggil API marketplace dan
memperbarui data lokal melalui job sinkronisasi biasa.

## Perilaku pemulihan

- Rentang otomatis mencakup hari ini dan dua hari sebelumnya.
- Hari berjalan dianggap terlambat setelah 120 menit. Hari yang sudah lewat
  perlu satu sinkronisasi setelah pergantian hari.
- Kegagalan, pagination terpotong, dan cakupan hilang dijadwalkan ulang dengan
  jeda minimal 60 menit per toko dan sumber.
- Maksimal satu rentang berurutan per toko dan sumber dalam satu pemeriksaan.
- Riwayat `running` yang lebih tua dari 90 menit dianggap tersendat.
- Antrean database yang menunggu 90 menit ditandai dalam log. Untuk driver
  antrean lain, gunakan pemantauan worker dari infrastruktur.

Pantau exit code perintah kesehatan dari luar scheduler agar scheduler yang
berhenti juga terdeteksi. Pastikan akun layanan memiliki akses menulis log dan
tabel riwayat. Pada penerapan pertama, cakupan lama belum tercatat sehingga
rentang terbaru akan diperiksa ulang.

## Status kualitas iklan di analytics

Ringkasan menyediakan `ads_data_quality` pada KPI, ledger harian, toko, produk, dan KPI fee.

| Status | Arti |
| --- | --- |
| `complete` | Semua pasangan toko dan tanggal memiliki data yang terverifikasi melalui sinkronisasi. |
| `zero` | Semua pasangan toko dan tanggal terverifikasi tanpa biaya iklan. |
| `estimated` | Ada data sementara, termasuk hari berjalan atau fallback. |
| `partial` | Sebagian pasangan toko dan tanggal belum tersedia. |
| `unavailable` | Belum ada data atau bukti sinkronisasi yang cukup. |

Nol historis memerlukan sinkronisasi sukses setelah tanggal tersebut berakhir. Untuk Shopee, verifikasi nol memerlukan Ads Daily dan wallet. Untuk TikTok, verifikasi nol menggunakan sinkronisasi finance. Profit dan margin setelah iklan ditampilkan sebagai sementara ketika data belum lengkap. Jika data tidak tersedia, tampilan menggunakan tanda pisah.

Penilaian mencakup maksimal 366 hari terakhir dari rentang yang dipilih. Rentang lebih lama ditandai tidak lengkap melalui `truncated` dan `checked_from`.
