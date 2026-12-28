# Pickup Order

Pickup Order mencatat perpindahan paket dari tim internal ke jasa kirim. Data sumbernya adalah nomor order pada Shipment yang sudah diposting, termasuk gelombang harian yang sudah diposting. Pencatatan pickup tidak mengubah stok atau status pengiriman marketplace.

## Alur

1. Buat sesi dan pilih petugas serta cara serah terima. Jasa kirim tidak diisi manual.
2. Scan satu label unik per paket. Jika label adalah resi marketplace yang tertaut ke Shipment, sistem mencari nomor order otomatis. Jika tidak, isi nomor order di kolom tambahan. Jasa kirim sesi mengikuti order pertama; paket dari jasa kirim lain ditolak dan perlu sesi terpisah.
3. Setelah seluruh paket cocok, tandai sesi siap diserahkan atau mulai dibawa.
4. Paket yang tertinggal, ditolak, atau bermasalah ditandai selisih dengan alasan.
5. Isi penerima dan jumlah paket yang diterima. Jumlah tersebut harus sama dengan paket yang belum ditandai selisih. Foto bukti opsional disimpan privat dan hanya dapat dibuka pengguna yang memiliki akses modul Sales.

Satu baris scan berarti satu **paket fisik**. Jumlah paket berbeda dari jumlah item dalam order. Label paket harus unik agar satu paket tidak tercatat pada dua sesi. Sesi yang selesai tidak dapat diubah oleh alur operator.

Sumber jasa kirim adalah `shipping_carrier` pada order marketplace, dengan `shipping_courier_code` sebagai cadangan. Jika order belum tertaut ke Shipment, sistem mencari order marketplace berdasarkan nomor order/resi dan toko. Scan ditolak bila jasa kirim tidak ditemukan, tidak sama dengan sesi, atau order cocok dengan beberapa data marketplace. Menghapus satu-satunya paket pada sesi draft akan mengosongkan jasa kirim agar sesi bisa dipakai untuk scan ulang.

## Route dan respons

Seluruh route menggunakan `auth` dan `access:sales`.

| Method | Path | Kegunaan |
| --- | --- | --- |
| GET | `/sales/order-pickups` | Daftar berpaginasi, filter `q` dan `status` |
| GET, POST | `/sales/order-pickups/create`, `/sales/order-pickups` | Form dan pembuatan sesi |
| GET | `/sales/order-pickups/{pickup}` | Detail, ringkasan, dan paket berpaginasi |
| POST | `/sales/order-pickups/{pickup}/scans` | Scan `package_code`, opsional `order_no` |
| DELETE | `/sales/order-pickups/{pickup}/scans/{package}` | Hapus scan ketika sesi masih draft |
| POST | `/sales/order-pickups/{pickup}/dispatch` | Ubah sesi menjadi dalam proses |
| POST | `/sales/order-pickups/{pickup}/scans/{package}/exception` | Catat `exception_reason` |
| POST | `/sales/order-pickups/{pickup}/scans/{package}/restore` | Kembalikan paket dari selisih sebelum sesi selesai |
| POST | `/sales/order-pickups/{pickup}/handover` | Simpan `receiver_name`, `received_count`, `handover_note`, dan `proof` opsional |
| GET | `/sales/order-pickups/{pickup}/proof` | Buka bukti privat |

Scan dengan header `Accept: application/json` mengembalikan HTTP 201 berisi `message`, HTML kartu paket, dan `summary` (`total`, `ready`, `handed_over`, `exception`). Validasi gagal mengembalikan HTTP 422 dengan `errors` per field. Form biasa memakai redirect dan pesan sesi.

Status paket internal menunjukkan hasil pencatatan staf. Status order dan pelacakan pada halaman detail berasal dari data marketplace **terakhir yang tersinkron**, bukan konfirmasi langsung dari sistem jasa kirim.
