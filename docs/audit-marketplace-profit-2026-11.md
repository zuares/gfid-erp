# Audit estimasi profit marketplace — November 2026

Tanggal audit: 6 Desember 2026, Asia/Jakarta. Status: **direview untuk analytics; belum merupakan laba bersih atau laba operasional perusahaan yang final**.

## Cakupan dan bukti

- Halaman: `/marketplace/analytics?date_from=2026-11-01&date_to=2026-11-30&compare_mode=prev_month&view=overview`.
- Sumber: database produksi dibaca melalui Laravel dengan SQLite `PRAGMA query_only = ON`; angka halaman juga diperiksa melalui sesi browser Owner.
- Commit produksi saat audit: `bf4b53e6`. SHA-256 service analytics produksi cocok dengan checkout sebelum perubahan: `976bb7276e14b760aabe886d6f8311d609deb1e9e0738b1e9c9d37902492f865`.
- Database lokal hanya memiliki order sampai 3 November. Karena itu angka di bawah berasal dari pembacaan server, bukan database lokal.
- Simulasi menjalankan class koreksi dengan nama berbeda melalui stdin, dalam proses terpisah yang hanya boleh membaca database. Tidak mengubah source server, order, settlement, jurnal, atau snapshot HPP.
- Scope order berdasarkan `COALESCE(ordered_at, order_date)`, semua toko aktif. Payout berarti settlement order pada kelompok tanggal order tersebut, **bukan transfer bank pada November**.
- `prev_month` berarti tanggal sama bulan lalu: pembanding 1–30 Oktober, bukan seluruh 31 hari Oktober. Ini sesuai label filter yang ada.

## Rekonsiliasi utama

Nilai IDR; dua angka desimal dipertahankan untuk biaya iklan dan estimasi.

| Variabel | Sebelum koreksi | Simulasi koreksi | Penjelasan |
|---|---:|---:|---|
| Order eligible | 1.076 | 1.076 | Tidak termasuk belum bayar, batal, dan order berindikasi retur |
| Order cair | 924 | 924 | `settlement_time` tersedia dan bukan `TO_CONFIRM_RECEIVE` |
| Order pending | 152 | 152 | Komplemen kelompok cair |
| Payout cair | 61.213.023,00 | 61.213.023,00 | Settlement aktual; fee tidak dikurangkan lagi |
| Estimasi payout pending | 8.340.225,93 | 8.297.763,74 | Prioritas estimasi provider, fallback potongan aktual per toko |
| Total estimasi payout | 69.553.248,93 | 69.510.786,74 | Cair + estimasi pending |
| Total HPP eligible | 43.306.100,00 | 43.306.100,00 | Snapshot biaya yang tersedia |
| HPP cair | 41.636.600,00 | 38.424.800,00 | Partisi disamakan dengan payout cair |
| HPP pending | 1.669.500,00 | 4.881.300,00 | Total HPP − HPP cair |
| Iklan termasuk perlakuan PPN aplikasi | 23.189.684,07 | 23.189.684,07 | Sumber per toko/hari, tidak ditambahkan dua kali |
| Estimasi profit marketplace | 3.057.464,86 | **3.015.002,67** | Total estimasi payout − total HPP − iklan |
| Profit operasional versi lama / kontribusi cair setelah koreksi | -131.223,07 | **-401.461,07** | Setelah koreksi: payout cair − HPP cair − seluruh iklan periode |

Jembatan hitung:

```text
Estimasi = 61.213.023 + 8.297.763,74 − 43.306.100 − 23.189.684,07
         = 3.015.002,67

Kontribusi cair = 61.213.023 − 38.424.800 − 23.189.684,07
               = -401.461,07

Selisih estimasi dengan kontribusi cair
= estimasi payout pending − HPP pending
= 8.297.763,74 − 4.881.300 = 3.416.463,74
```

Nilai `settled_profit`/alias `realized_net_profit` yang lama juga tersedia untuk kompatibilitas: angka itu mengalokasikan iklan secara proporsional terhadap omzet cair/pending, berbeda dari kontribusi cair yang membebankan seluruh iklan periode. Jangan menjumlahkan kedua ukuran ini. Nama alias API tidak berarti seluruh biaya perusahaan sudah tercakup.

## Pemeriksaan setiap kelompok variabel

| Kelompok | Hasil audit dan tindakan |
|---|---|
| Pendapatan / GMV | GMV order Rp85.873.510 berbeda dari net sales sumber item/income Rp91.903.285. Angka berasal dari field berbeda; tidak dipaksakan sama. Dasar profit adalah payout, bukan GMV dikurangi fee estimasi sekali lagi. |
| Diskon seller | Net sales cair Rp81.138.482, dari gross Rp81.563.482 dikurangi diskon Rp425.000. Pending net Rp10.764.803. Placeholder `buyer_payment_amount=0` kini tidak menutup fallback nilai order yang positif. |
| Payout | Agregat lama financial-ready Rp61.563.661 bercampur dengan HPP financial-ready dan mencakup sebagian order konfirmasi. Tabel toko kini memakai sumber payout cair yang sama dengan KPI, Rp61.213.023. |
| Fee marketplace | Fee cair Rp16.857.139; administrasi Rp9.288.272, layanan Rp6.716.164, transaksi Rp820.000, asuransi Rp32.703, escrow tax Rp0. Komponen ini sudah tercermin dalam payout. |
| Affiliate / aktivitas | Rp3.300.270 pada kelompok cair. Fallback pending lama hanya memakai fee marketplace; koreksi memakai rasio potongan neto aktual toko yang mencakup affiliate/potongan lain. |
| Ongkir, subsidi, adjustment | `81.138.482 − 16.857.139 − 3.300.270 + 231.950 = 61.213.023`. Rp231.950 adalah residual adjustment neto yang **belum seluruhnya diklasifikasikan**; bukan otomatis pendapatan baru. Field audit residual disediakan. |
| Estimasi pending | 96 dari 152 order mempunyai `estimated_escrow_amount`; 56 memakai fallback. Rate fallback dihitung per toko sehingga filter semua toko menjumlah konsisten dengan filter toko. Jika tidak ada omzet cair, fallback 21% tetap asumsi, bukan tarif marketplace terverifikasi. Estimasi negatif provider dipertahankan. |
| HPP | Prioritas `hpp_total_snapshot`, lalu `hpp_snapshot × qty positif`; tanggal order legacy ikut terbaca. Partisi cair tidak lagi memakai `data_status=complete`, karena status itu tidak membuktikan dana sudah cair. |
| Kelengkapan HPP | **42 baris yang semula terbaca sebagai HPP hilang ternyata booking-only stub**, seluruhnya store Insight Corps: `booking_sn = channel_order_id`, `order_sn` booking null, nilai order 0, tanpa settlement. Tidak ada penjualan yang aman untuk ditebak HPP-nya. Setelah ditandai `not_applicable / booking_stub_without_sale`, backlog HPP penjualan nyata menjadi **0 dari cohort ini**; item stub tidak masuk revenue, HPP, atau profit. |
| Qty | Total 1.257 pada basis item analytics. Qty cair/pending berubah dari 1.215/42 menjadi 1.123/134 karena partisinya disamakan dengan payout. Bundle marketplace dan unit internal perlu tetap dibedakan. |
| Iklan Shopee | Ads Daily ada 30 hari untuk masing-masing dua toko Shopee. Spend sebelum pajak Rp12.162.756 dan Rp3.283.890; aplikasi menambahkan 11%. Wallet top-up tidak ditambahkan di atas Ads Daily. Tarif dan status pajak ini adalah kebijakan existing aplikasi, belum validasi faktur/perlakuan pajak badan. |
| Iklan TikTok | GFID Rp3.785.197 dan Greatfull.id Rp2.258.710 dari mutasi `GMV_PAYMENT_FOR_TIKTOK_ADS`. Hari transaksi wallet masing-masing 6 dan 18; ini tanggal penagihan, tidak membuktikan kelengkapan konsumsi iklan harian. Rekonsiliasi invoice/Ads Manager tetap diperlukan untuk akrual bulanan. |
| Retur / refund | Ditemukan 10 order Shopee berstatus `TO_RETURN` (store 4: 8; store 5: 2) dengan payout settlement **Rp325.006**, `drc_adjustable_refund` **Rp338.840**, dan reverse shipping **Rp56.200**. Payout sudah merupakan angka settlement neto; refund/reverse-shipping ditampilkan sebagai jejak komponen, bukan dikurangkan sekali lagi. HPP snapshot order tersebut **Rp447.100**. |
| Retur TikTok dan recovery stok | Ada 59 `return_requested` TikTok (54 settlement lengkap, 5 incomplete) dengan final income/refund nol pada data yang tersedia—ini status proses, bukan dampak kas final. Ada 1 `settlement_reversal` lengkap (order 15881): final income **-Rp13.658**, reversal **Rp13.658**, HPP **Rp66.000**. Pemeriksaan retur stok November menemukan 33 scan posted yang semuanya `matched_order_id = NULL`; recovery HPP yang bisa dibuktikan **Rp0**. Total mutasi shipment-return November **Rp8.251.552,41** sengaja tidak diatribusikan ke marketplace karena tidak ada link order. Jadi dampak retur yang aman diakui saat ini adalah payout settlement di atas dan reversal TikTok; potensi kehilangan HPP tetap **belum terselesaikan** sampai scan/AWB dipetakan ke order. |
| Overhead | Tidak ada input gaji admin, sewa, utilitas, depresiasi, packing di luar HPP, dan biaya operasional lain pada rumus analytics. Ada 5 cash expense posted November total Rp195.400; belum dipetakan kelayakannya sebagai beban marketplace dan belum direkonsiliasi dengan ledger. Tidak otomatis dikurangkan karena berisiko salah klasifikasi/dobel dengan HPP. |
| Duplikasi settlement | Tidak ditemukan lebih dari satu settlement untuk `order_id` pada pemeriksaan server. Ini bukan audit seluruh idempotensi upstream. |
| Pembulatan | Angka backend dibulatkan dua desimal, UI rupiah bulat. Rekonsiliasi harus memakai payload dua desimal sebelum pembulatan tampilan. |

## Koreksi aplikasi

1. Samakan HPP dan qty cair/pending dengan predicate payout; gunakan snapshot total HPP dan tanggal fallback secara konsisten.
2. Samakan payout dan fee aktual tabel toko dengan KPI. Tampilkan COGS cair sebagai pengurang payout cair, disertai total HPP eligible sebagai detail.
3. Gunakan potongan neto per toko untuk fallback payout pending; gunakan estimasi provider lebih dahulu.
4. UI memakai nilai profit backend dan pecahan payout backend. Hilangkan pengurangan jumlah retur kedua kali dari order cair/pending yang sudah difilter.
5. Endpoint KPI awal dan summary lengkap mengirim angka/detail yang sama.
6. Tampilkan jumlah order dengan HPP belum lengkap dan keterangan sebelum overhead/dampak neto retur. Label kontribusi cair tidak lagi menyatakan laba operasional perusahaan.
7. Sediakan total potongan neto dan residual settlement sebagai jejak rekonsiliasi.

## Verifikasi dan batas penerimaan

- 42 test lulus, 272 assertions pada baseline sebelumnya; setelah klasifikasi booking stub ditambahkan, suite regresi terkait lulus **15 test / 52 assertions** dan formatter bersih.
- Regresi baru mencakup settlement complete yang masih pending, rekonsiliasi total toko/KPI, snapshot total dan tanggal legacy, placeholder nol, HPP parsial meski order berstatus ready, retur dibatalkan, dan estimasi provider negatif.
- JavaScript renderer diuji memakai payload simulasi server: angka profit, detail cair/pending, jumlah order, dan COGS tabel mengikuti backend.
- Simulasi server: seluruh nilai `current` endpoint KPI sama dengan summary; jumlah payout, HPP, iklan, estimasi profit dan kontribusi cair per toko merekonsiliasi total. Satu pengukuran summary simulasi sekitar 6,2 detik, bukan benchmark beban produksi.
- `git diff --check` bersih. Source dan command penandaan sudah dibuat lokal. Pada 6 Desember 2026, 42 target produksi (ID 15673–15714) sudah ditandai `financial_data_status=not_applicable` dan `financial_issue_reason=booking_stub_without_sale`; tidak ada nominal, settlement, stok, atau jurnal yang diubah. Perubahan source belum di-commit, push, atau deployment.
- Perbaikan ini berfokus pada overview/KPI/tabel toko. Grafik harian dan produk masih mempunyai basis financial-ready/operasional masing-masing; jangan menganggap seluruh tab/laporan profit lain sudah direkonsiliasi dengan forecast overview.

## Syarat memperoleh laba operasional final

Deploy perubahan source dan validasi ulang angka overview agar predicate booking stub aktif di analytics. Selanjutnya selesaikan income pending, rekonsiliasi konsumsi iklan TikTok terhadap tagihan dan saldo wallet, petakan 33 scan retur/AWB ke order dan catat recovery stok, lalu map overhead dari ledger tanpa menggandakan biaya produksi yang sudah menjadi HPP. Sampai langkah itu selesai, angka Rp3.015.002,67 adalah **estimasi kontribusi marketplace sebelum biaya dan recovery retur yang belum terukur**, bukan nilai laba final untuk closing atau keputusan pembagian laba.
