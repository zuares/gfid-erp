# Biaya iklan TikTok GMV Max

Laporan kampanye menggunakan [TikTok Business API](https://business-api.tiktok.com/portal/docs/run-a-gmv-max-campaign-report/v2.0), endpoint GET /open_api/v2.0/gmv_max/report/get/. Integrasi ini memerlukan token TikTok Business dengan izin laporan GMV Max, advertiser ID, dan ID shop yang diotorisasi. Token TikTok Shop untuk Finance tidak dapat digunakan sebagai pengganti token Business.

## Koneksi melalui OAuth

Atur `TIKTOK_BUSINESS_APP_ID`, `TIKTOK_BUSINESS_APP_SECRET`, dan `TIKTOK_BUSINESS_REDIRECT_URI` di server. Daftarkan URL redirect yang sama di TikTok Business. Setelah migrasi dan konfigurasi cache diperbarui, login ke GFID pada domain yang sama lalu buka `/tiktok/ads-connection`. Klik **Hubungkan TikTok Ads**. Di Linux pertukaran kode dilakukan saat callback. Pada macOS Herd, queue worker memproses pertukaran kode. Halaman menampilkan ID koneksi dan advertiser ID setelah berhasil. Token disimpan terenkripsi menggunakan `APP_KEY`.

Untuk memakai token tersimpan, isi `TIKTOK_BUSINESS_ADS_CONNECTIONS` dengan `authorization_id` dari halaman koneksi, advertiser ID yang ditampilkan, ID TikTok Shop, dan basis pajak. Contoh berikut memakai ID contoh.

```dotenv
TIKTOK_BUSINESS_ADS_CONNECTIONS='{"12":{"authorization_id":"UUID_KONEKSI","advertiser_id":"123","shop_id":"456","cost_includes_tax":false}}'
```

Sinkronisasi memvalidasi advertiser ID terhadap koneksi. Pastikan shop tersedia untuk GMV Max pada akun tersebut. Konfigurasi token langsung di bawah tetap didukung untuk koneksi lama.

Atur TIKTOK_BUSINESS_ADS_CONNECTIONS di environment server sebagai JSON dengan kunci ID toko lokal. Contoh berikut memakai nilai contoh. Jangan memasukkan token asli ke Git.

```dotenv
TIKTOK_BUSINESS_ADS_CONNECTIONS='{"12":{"access_token":"REPLACE","advertiser_id":"123","shop_id":"456","cost_includes_tax":false}}'
```

Tentukan cost_includes_tax berdasarkan invoice dan basis biaya akun. Laporan cost adalah estimasi biaya kampanye dalam mata uang akun, sesuai [definisi metrik](https://business-api.tiktok.com/portal/docs/metrics-in-gmv-max-campaign-reports/v2.0). Hanya IDR diterima. Sistem menyimpan spend sebelum pajak dan memakai MARKETPLACE_ADS_VAT_PERCENT untuk perhitungan pajak. Cocokkan dengan invoice sebelum mengaktifkan sinkronisasi.

```sh
php artisan config:clear
php artisan marketplace:sync-tiktok-gmv-max --store=12 --from=2026-11-01 --to=2026-11-30
```

Scheduler menjalankan sinkronisasi per jam untuk delapan hari terakhir jika koneksi dikonfigurasi. Jika menggunakan config cache di produksi, bangun ulang cache sesuai prosedur deployment. Baris Ads Daily dari sumber lain tidak ditimpa. Data yang tidak dikembalikan API tidak dihapus. Periksa konflik atau data lama sebelum mengganti sumber secara manual.

KPI memilih Ads Daily per toko dan hari, lalu potongan GMV Max dari settlement TikTok, lalu transaksi iklan wallet yang teridentifikasi. Finance dan wallet memakai tanggal kejadian masing-masing. Data kampanye dan potongan Finance dapat berbeda karena tanggal atribusi, kredit iklan, dan pajak. Top-up wallet bukan biaya iklan.
