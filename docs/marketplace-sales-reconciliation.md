# Audit rekonsiliasi penjualan

KPI penjualan, rincian harian, dan detail menggunakan ledger penjualan berdasarkan tanggal order. Payout final sudah memperhitungkan potongan marketplace. HPP dan iklan dikurangkan satu kali. Margin memakai net sales sebagai dasar.

## Pemeriksaan

```sh
php artisan marketplace:audit-sales-reconciliation --date=2026-12-24 --store=5
php artisan marketplace:audit-sales-reconciliation --date=2026-12-24 --all-stores
```

Tanpa tanggal, perintah memeriksa kemarin. Tanpa opsi toko, hasil digabung untuk semua toko aktif. Gunakan `--all-stores` untuk mendeteksi selisih per toko yang dapat saling menutup pada agregat.

Status `consistent` berarti angka antartampilan cocok dan tidak ditandai estimasi. `estimated` berarti angka cocok tetapi data belum lengkap atau masih estimasi. `mismatch` menandai selisih, sedangkan `no_data` berarti tidak ada baris yang dapat diperiksa. Exit code 0 untuk consistent, 1 untuk mismatch atau kegagalan, dan 2 untuk estimated/no_data atau argumen tidak valid.

Audit membandingkan KPI, baris harian, detail yang dihitung ulang, rumus profit, dan iklan terhadap fakta biaya terpilih sebelum dan sesudah pajak. Pemeriksaan ini memverifikasi konsistensi perhitungan lokal. Validasi nominal terhadap laporan final marketplace tetap memerlukan rekonsiliasi sumber eksternal.

Scheduler menjalankan audit per toko setiap hari pukul 04.20 sesuai zona waktu aplikasi. Hasil ditulis ke `storage/logs/sales-reconciliation.log`. Scheduler Laravel harus aktif. Audit tidak mengubah transaksi atau memanggil API marketplace. Periksa status sinkronisasi dan HPP jika hasil estimated. Untuk mismatch, periksa sumber dan jalankan ulang setelah proses sinkronisasi selesai.
