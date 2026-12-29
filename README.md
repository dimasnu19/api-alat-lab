# SiLab — Sistem Inventaris & Peminjaman Alat Laboratorium

Proyek Akhir Pemrograman Layanan Web (REST API + Client Web + Dokumentasi OpenAPI & Postman + Docker).

- **Nama**: Dimas Nugroho Hardianto
- **NIM**: `23670044`
- **Kelas**: R7B
- **Objek UTS**: Alat Laboratorium (`/alat`)
- **Resource Kedua (berelasi FK)**: Peminjaman Alat (`/peminjaman`) — berelasi ke tabel `alat` (`ON DELETE RESTRICT`) dan `users` (`ON DELETE CASCADE`)
- **Role**: `admin`, `laboran`, `peminjam`
- **API Pihak Ketiga**: Nager.Date Public Holidays API & QR Server API

---

## Struktur Direktori

```text
proyek-akhir-23670044/
├── server/            ← Kode REST API (PHP Native + PDO + cURL)
│   ├── .htaccess      ← Rewrite URL & teruskan header Authorization
│   ├── env.php        ← Pembaca file .env (tanpa pustaka luar)
│   ├── koneksi.php    ← Koneksi PDO & konfigurasi dari .env
│   ├── jwt.php        ← Pembuatan & verifikasi JWT HS256 (sub, username, role, iat, exp)
│   ├── fungsi.php     ← Logging (durasi_ms & EXTERNAL), auth, role, paginasi, sort, rate limit
│   ├── inventaris.php ← Helper & validasi resource /alat
│   ├── peminjaman.php ← Helper, validasi & kepemilikan data /peminjaman
│   ├── eksternal.php  ← Integrasi cURL ke Nager.Date & QR Server + timeout <= 5 dtk + cache/fallback
│   ├── index.php      ← Router utama seluruh endpoint API
│   └── router.php     ← Router untuk PHP built-in server (php -S)
├── client/
│   ├── index.html     ← Client web responsif (daftar, login, CRUD, QR, hari libur, users, log)
│   └── test_client.php← Skrip uji otomatis seluruh fitur F1–F7
├── database/
│   └── alat_lab.sql   ← Struktur tabel + data awal + akun uji semua role
├── docs/
│   ├── openapi.yaml   ← Spesifikasi OpenAPI 3.0.3 lengkap semua endpoint
│   └── index.html     ← Swagger UI
├── postman/
│   └── SiLab_API.postman_collection.json ← 30 request Postman + variabel + chaining + test
├── .env.example       ← Contoh pengaturan lingkungan (TANPA rahasia asli)
├── Dockerfile         ← Image PHP 8.2 + Apache (bonus Docker)
├── docker-compose.yml ← Orkestrasi API + MariaDB satu perintah (bonus Docker)
└── README.md
```

---

## Cara Menjalankan

### Opsi A — Menggunakan Laragon (Apache + MySQL)
1. Salin folder proyek ke `C:\laragon\www\api-alat-lab`.
2. Salin `.env.example` menjadi `.env`, lalu sesuaikan `DB_HOST`, `DB_USER`, `DB_PASS`, dan isi `JWT_SECRET` dengan string acak minimal 32 karakter.
3. Jalankan Apache dan MySQL di Laragon, lalu import file `database/alat_lab.sql` lewat phpMyAdmin / HeidiSQL.
4. Buka di browser:
   - **Client Web**: `http://localhost/api-alat-lab/client/index.html`
   - **REST API**: `http://localhost/api-alat-lab/server`
   - **Swagger UI**: `http://localhost/api-alat-lab/server/docs` (atau `http://localhost/api-alat-lab/docs/`)

### Opsi B — Menggunakan Docker (Bonus)
Jalankan satu perintah dari folder root proyek:
```bash
docker compose up -d --build
```
Periksa container berjalan:
```bash
docker compose ps
```
Akses aplikasi:
- **Client Web**: `http://localhost:8080/client/index.html` (atau langsung `http://localhost:8080/`)
- **REST API**: `http://localhost:8080/server`
- **Swagger UI**: `http://localhost:8080/server/docs`

Untuk menghentikan & menghapus volume database jika ingin reset bersih:
```bash
docker compose down -v
```

### Opsi C — PHP Built-in Server (Tanpa Apache)
1. Pastikan MySQL berjalan dan `database/alat_lab.sql` sudah diimpor serta `.env` sudah dibuat.
2. Jalankan:
   ```bash
   cd server
   php -S localhost:8000 router.php
   ```
3. Buka `client/index.html?api=http://localhost:8000` di browser, dan Swagger UI di `http://localhost:8000/docs`.

---

## Akun Uji (Semua Role)

Semua password pada `database/alat_lab.sql` tersimpan dalam bentuk hash bcrypt (`password_hash()`):

| Username | Email | Password | Role | Keterangan |
|---|---|---|---|---|
| `admin` | `admin@silab.ac.id` | `LabAdmin#2026` | `admin` | Akses penuh: kelola pengguna, role, log API, alat, dan peminjaman |
| `laboran` | `laboran@silab.ac.id` | `LabPetugas#2026` | `laboran` | Kelola alat & stok, lihat & proses semua peminjaman (setujui/tolak/kembalikan) |
| `peminjam` | `peminjam@silab.ac.id` | `LabPinjam#2026` | `peminjam` | Lihat alat, ajukan peminjaman, kelola & lihat QR peminjaman miliknya sendiri |
| `budi` | `budi@silab.ac.id` | `LabBudi#2026` | `peminjam` | Akun peminjam kedua untuk menguji aturan kepemilikan data (403 bila saling akses) |

---

## Matriks Akses (Role vs Endpoint)

| Method & Endpoint | Publik | `peminjam` | `laboran` | `admin` |
|---|:---:|:---:|:---:|:---:|
| `GET /`, `GET /docs`, `GET /docs/openapi.yaml` | Ya | Ya | Ya | Ya |
| `POST /auth/register` | Ya (otomatis `peminjam`) | Ya | Ya | Ya |
| `POST /auth/login` | Ya | Ya | Ya | Ya |
| `GET /auth/me` | 401 | Ya | Ya | Ya |
| `GET /users` | 401 | 403 | 403 | **Ya** |
| `PATCH /users/{id}/role` | 401 | 403 | 403 | **Ya** |
| `GET /alat`, `GET /alat/{id}`, `GET /alat/{id}/riwayat` | 401 | Ya | Ya | Ya |
| `POST /alat`, `PUT /alat/{id}`, `DELETE /alat/{id}` | 401 | 403 | **Ya** | **Ya** |
| `POST /alat/{id}/stok` | 401 | 403 | **Ya** | **Ya** |
| `GET /peminjaman` | 401 | **Milik sendiri** | Semua | Semua |
| `GET /peminjaman/{id}`, `GET /peminjaman/{id}/qr` | 401 | **Milik sendiri** (lainnya 403) | Semua | Semua |
| `POST /peminjaman` | 401 | Ya | Ya | Ya |
| `PUT /peminjaman/{id}` | 401 | **Milik sendiri** (`menunggu`) | Semua (`menunggu`) | Semua (`menunggu`) |
| `PATCH /peminjaman/{id}/status` | 401 | 403 | **Ya** | **Ya** |
| `DELETE /peminjaman/{id}` | 401 | **Milik sendiri** (`menunggu`/`dibatalkan`) | **Milik sendiri** (`menunggu`/`dibatalkan`) | **Semua** |
| `GET /eksternal/hari-libur` | 401 | Ya | Ya | Ya |
| `GET /logs` | 401 | 403 | 403 | **Ya** |

**Aturan Bisnis Tambahan**:
- Saat `PATCH /peminjaman/{id}/status` diubah dari `menunggu` menjadi `disetujui`, stok `alat.jumlah` otomatis berkurang dalam transaksi PDO dan tercatat pada `riwayat_stok`.
- Saat diubah dari `disetujui` menjadi `dikembalikan`, stok `alat.jumlah` otomatis dikembalikan dan tercatat pada `riwayat_stok`.
- `DELETE /alat/{id}` mengembalikan `409 Conflict` bila alat masih direferensikan di tabel `peminjaman` (foreign key `ON DELETE RESTRICT`).

---

## Integrasi API Pihak Ketiga (F6)

Seluruh panggilan ke API pihak ketiga dilakukan **dari sisi server (PHP cURL)** di [`server/eksternal.php`](server/eksternal.php), dengan timeout maksimal **5 detik** (`EXTERNAL_API_TIMEOUT=5` di `.env`), dan setiap panggilan (berhasil/gagal) dicatat ke tabel `log_api` dengan `method = 'EXTERNAL'`.

### 1. Nager.Date Public Holidays API
- **Sumber**: `https://date.nager.at/api/v3/PublicHolidays/{tahun}/ID` (gratis, tanpa API key)
- **Endpoint SiLab**: `GET /eksternal/hari-libur?tahun=2026&tanggal=2026-08-17`
- **Fungsi**: Mengambil daftar hari libur nasional Indonesia dan memeriksa apakah tanggal rencana peminjaman alat jatuh pada hari libur nasional atau akhir pekan (laboratorium tutup).
- **Penanganan Gagal / Fallback**:
  1. Jika berhasil, respons disaring dan disimpan ke tabel `cache_eksternal`.
  2. Jika Nager.Date timeout atau internet putus, server otomatis mengembalikan data dari `cache_eksternal`, atau jika cache kosong memakai daftar hari libur tetap nasional Indonesia dengan penanda `fallback: true` dan `catatan` yang jelas (sehingga aplikasi tidak rusak).
  3. Tambahkan `?strict=1` untuk mengembalikan `503 Service Unavailable` dengan pesan JSON rapi, dan `?simulasi_gagal=1` untuk menguji skenario gangguan saat presentasi/demo.

### 2. QR Server API
- **Sumber**: `https://api.qrserver.com/v1/create-qr-code/` (goqr.me — gratis, tanpa API key)
- **Endpoint SiLab**: `GET /peminjaman/{id}/qr`
- **Fungsi**: Menghasilkan gambar kode QR bukti peminjaman alat laboratorium (`SILAB|kode_peminjaman|kode_alat|username|QTY|jadwal|status`) dalam bentuk base64 data URI agar dapat ditunjukkan ke laboran saat pengambilan/pengembalian alat.
- **Penanganan Gagal / Fallback**:
  1. Jika berhasil, gambar PNG di-encode menjadi `data:image/png;base64,...` dan disimpan ke `cache_eksternal`.
  2. Jika QR Server tidak dapat dihubungi, server mengambil dari cache atau menghasilkan **kartu tiket SVG cadangan** (`fallback: true`, `mode: "fallback_svg"`) di sisi server agar bukti peminjaman tetap tampil.
  3. Mendukung `?simulasi_gagal=1` dan `?strict=1` (mengembalikan `503`).

---

## Pengujian API (Postman & CLI)

### 1. Postman Collection Runner
1. Import file `postman/SiLab_API.postman_collection.json` ke Postman.
2. Pastikan variabel koleksi `baseUrl` sesuai alamat server Anda (default: `http://localhost/api-alat-lab/server`, atau `http://localhost:8080/server` untuk Docker).
3. Jalankan **Run Collection** (30 request mencakup F1–F7, chaining token/ID otomatis, dan `pm.test` di setiap request) dari database baru.

### 2. Pengujian Otomatis via CLI PHP
```bash
php client/test_client.php http://localhost/api-alat-lab/server
# atau untuk Docker:
php client/test_client.php http://localhost:8080/server
```

---

## Pernyataan Penggunaan AI

Sesuai ketentuan integritas akademik, berikut pernyataan transparan penggunaan alat bantu AI selama pengembangan proyek akhir ini:
- **Tujuan penggunaan**: AI digunakan sebagai alat bantu belajar dan pengembangan untuk:
  1. Merancang struktur pengembangan dari proyek UTS (`/alat`) ke aplikasi SiLab dengan 3 role, resource kedua `/peminjaman` berelasi foreign key, dan tabel `cache_eksternal`.
  2. Membantu menyusun template spesifikasi OpenAPI 3 (`docs/openapi.yaml`), koleksi pengujian Postman (`postman/SiLab_API.postman_collection.json`), serta konfigurasi `Dockerfile` dan `docker-compose.yml`.
  3. Membantu memeriksa validasi edge-case (kepemilikan data, transaksi pengurangan/pengembalian stok, dan penanganan fallback cURL).
- **Pemahaman & tanggung jawab**: Seluruh kode telah ditinjau, diuji secara langsung, dan dipahami alurnya (mulai dari pembacaan `.env`, pembentukan/verifikasi JWT di `server/jwt.php`, aturan otorisasi & transaksi di `server/index.php`, hingga fallback API pihak ketiga di `server/eksternal.php`), serta siap dijelaskan dan dimodifikasi secara langsung saat sesi tanya jawab presentasi.
