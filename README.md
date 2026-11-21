# Kasir UMKM (Mini POS) — Atomic Transaction & Zero-Auth Sandbox

Aplikasi **Mini POS (Point of Sale) UMKM** berbasis **Laravel 13** yang dirancang sebagai live demo portofolio interaktif untuk membuktikan pemahaman terhadap **alur logika bisnis ritel, integritas relasional 3 entitas (`products`, `transactions`, `transaction_items`), atomic database transaction (`BEGIN ... COMMIT / ROLLBACK`), row-level locking (`lockForUpdate()`), dan price snapshot (`unit_price`)**.

---

## Prinsip Demo Portofolio (Zero-Auth Sandbox)

1. **Akses Instan Tanpa Login (`Zero-Auth Sandbox`)**:
   - Setiap pengunjung otomatis memperoleh *guest sandbox token* melalui Laravel Session (misal `SBX-A9F2`) sehingga setiap rekruter/HR memiliki ruang uji terisolasi tanpa mengganggu pengunjung lain.
2. **Pre-Seeded Data + Reset Demo 1 Klik**:
   - Saat halaman pertama kali dibuka, `PosSandboxService` otomatis mengisi **10 SKU UMKM** dengan 3 variasi kondisi stok (**6 stok aman**, **2 stok kritis sisa 1–2**, dan **2 stok habis 0**) serta **2 nota awal hari ini** agar ringkasan omzet harian langsung hidup.
   - Tombol **Reset Demo** mengembalikan stok & laporan harian ke kondisi awal dalam 1 klik.
3. **System Log / Proof Indicator Real-Time**:
   - Panel sudut layar menampilkan trace proses backend yang sesungguhnya pada setiap request: `BEGIN TRANSACTION`, `ROW-LEVEL LOCK (lockForUpdate)`, `STOCK VERIFIED / STOCK GUARD FAILED`, `INSERT TRANSACTION`, `PRICE SNAPSHOT`, `ATOMIC DECREMENT`, dan `COMMIT / ROLLBACK` beserta latensi eksekusi (`ms`).

---

## Skema Database & ERD

| Tabel | Kolom Utama | Peran Bisnis |
| :--- | :--- | :--- |
| `products` | `id`, `sandbox_token`, `sku`, `name`, `category`, `price`, `stock`, `initial_stock`, `low_stock_threshold` | Data induk barang dagangan & pantauan persediaan real-time |
| `transactions` | `id`, `sandbox_token`, `invoice_no`, `total_amount`, `payment_method`, `cash_received`, `change_amount`, `created_at` | Nota penjualan berhasil & sumber perhitungan laporan omzet harian |
| `transaction_items` | `id`, `transaction_id`, `product_id`, `qty`, **`unit_price`**, `subtotal` | Rincian item per nota dengan **`unit_price` price snapshot** agar perubahan harga produk di masa depan tidak mengubah laporan historis |

---

## Skenario Uji Cepat HR (30–45 Detik)

1. Buka halaman utama `/` — tanpa login, katalog & ringkasan laporan harian langsung siap.
2. Klik 2 produk dari katalog untuk memasukkannya ke **Struk Termal Interaktif**.
3. Pilih metode bayar (**Tunai / QRIS / Transfer**) lalu klik **PROSES BAYAR**.
4. Amati langsung di layar yang sama (desktop maupun mobile):
   - Angka stok produk terkait berkedip hijau zamrud (`#15803D`) dengan delta `-qty`.
   - Kartu **Omzet Hari Ini**, **Transaksi Berhasil**, dan **Produk Terlaris** langsung bertambah.
   - Struk berubah menampilkan **Stempel LUNAS** + nomor invoice unik + rincian `unit_price` snapshot.
5. Uji edge cases:
   - Klik produk **Stok Habis (0)** untuk melihat penolakan stok.
   - Klik tombol **Uji Rollback** untuk mengirim transaksi campuran (*1 item cukup + 1 item melebihi stok*) ke backend dan melihat bukti **HTTP 422 + DB ROLLBACK** di panel **System Log** tanpa mengurangi stok item pertama.
   - Klik **Reset Demo** untuk kembali ke data awal.

---

## Cara Menjalankan Lokal

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve --port=8002
```

Buka di browser: `http://127.0.0.1:8002`

## Menjalankan Automated Tests

```bash
php artisan test
```
