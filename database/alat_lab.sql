-- =====================================================================
-- Database SiLab — Sistem Inventaris & Peminjaman Alat Laboratorium
-- Dimas Nugroho Hardianto - NIM 23670044 - Kelas R7B
-- Objek UTS: Alat Laboratorium (/alat) + Resource Kedua: Peminjaman (/peminjaman)
--
-- Cara import:
--   - phpMyAdmin / Laragon: buat/import file ini (otomatis membuat database alat_lab_db)
--   - Docker: dimuat otomatis saat inisialisasi container database
-- =====================================================================

CREATE DATABASE IF NOT EXISTS alat_lab_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE alat_lab_db;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS peminjaman;
DROP TABLE IF EXISTS riwayat_stok;
DROP TABLE IF EXISTS cache_eksternal;
DROP TABLE IF EXISTS log_api;
DROP TABLE IF EXISTS alat;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

-- 1. Akun pengguna (3 role: admin, laboran, peminjam; default terendah: peminjam)
CREATE TABLE users (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  nama       VARCHAR(100) NOT NULL,
  username   VARCHAR(30)  NOT NULL UNIQUE,
  email      VARCHAR(100) NOT NULL UNIQUE,
  password   VARCHAR(255) NOT NULL,
  role       ENUM('admin', 'laboran', 'peminjam') NOT NULL DEFAULT 'peminjam',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 2. Objek UTS: Data alat laboratorium (kode_alat unik)
CREATE TABLE alat (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  kode_alat    VARCHAR(20)  NOT NULL UNIQUE,
  nama_alat    VARCHAR(100) NOT NULL,
  kategori     VARCHAR(30)  NOT NULL DEFAULT 'Umum',
  kondisi      VARCHAR(20)  NOT NULL DEFAULT 'Baik',
  jumlah       INT UNSIGNED NOT NULL DEFAULT 0,
  stok_minimum INT UNSIGNED NOT NULL DEFAULT 0,
  lokasi       VARCHAR(100) NOT NULL,
  created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 3. Riwayat perubahan stok alat
CREATE TABLE riwayat_stok (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  alat_id      INT          NOT NULL,
  tipe         VARCHAR(10)  NOT NULL,
  jumlah       INT UNSIGNED NOT NULL,
  stok_sebelum INT UNSIGNED NOT NULL,
  stok_sesudah INT UNSIGNED NOT NULL,
  catatan      VARCHAR(255) NULL,
  oleh         VARCHAR(50)  NOT NULL,
  waktu        DATETIME     NOT NULL,
  FOREIGN KEY (alat_id) REFERENCES alat(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 4. Resource Kedua: Peminjaman alat laboratorium (berelasi FK ke alat dan users)
CREATE TABLE peminjaman (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  kode_peminjaman VARCHAR(30)  NOT NULL UNIQUE,
  alat_id         INT          NOT NULL,
  user_id         INT          NOT NULL,
  jumlah          INT UNSIGNED NOT NULL,
  tanggal_pinjam  DATE         NOT NULL,
  tanggal_kembali DATE         NOT NULL,
  keperluan       VARCHAR(255) NOT NULL,
  status          ENUM('menunggu', 'disetujui', 'ditolak', 'dikembalikan', 'dibatalkan') NOT NULL DEFAULT 'menunggu',
  catatan_petugas VARCHAR(255) NULL,
  diproses_oleh   VARCHAR(30)  NULL,
  created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_peminjaman_alat FOREIGN KEY (alat_id) REFERENCES alat(id) ON DELETE RESTRICT,
  CONSTRAINT fk_peminjaman_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_peminjaman_user (user_id),
  INDEX idx_peminjaman_alat (alat_id),
  INDEX idx_peminjaman_status (status)
) ENGINE=InnoDB;

-- 5. Catatan setiap request API & panggilan API pihak ketiga (termasuk durasi ms)
CREATE TABLE log_api (
  id        INT AUTO_INCREMENT PRIMARY KEY,
  waktu     DATETIME     NOT NULL,
  method    VARCHAR(12)  NOT NULL,
  path      VARCHAR(255) NOT NULL,
  status    INT          NOT NULL,
  ip        VARCHAR(45)  NOT NULL,
  username  VARCHAR(50)  NULL,
  durasi_ms INT UNSIGNED NOT NULL DEFAULT 0,
  pesan     VARCHAR(255) NULL,
  INDEX idx_log_waktu (waktu),
  INDEX idx_log_status (status),
  INDEX idx_log_username (username),
  INDEX idx_log_ip_waktu (ip, waktu)
) ENGINE=InnoDB;

-- 6. Cache respons API pihak ketiga (untuk fallback jika layanan eksternal tidak aktif)
CREATE TABLE cache_eksternal (
  kunci       VARCHAR(100) PRIMARY KEY,
  sumber      VARCHAR(100) NOT NULL,
  payload     LONGTEXT     NOT NULL,
  diperbarui  DATETIME     NOT NULL
) ENGINE=InnoDB;

-- =====================================================================
-- Data Awal: Akun Uji (password di-hash dengan bcrypt / password_hash)
--   admin    / LabAdmin#2026    (role: admin)
--   laboran  / LabPetugas#2026  (role: laboran)
--   peminjam / LabPinjam#2026   (role: peminjam)
--   budi     / LabBudi#2026     (role: peminjam - untuk uji kepemilikan data)
-- =====================================================================
INSERT INTO users (nama, username, email, password, role) VALUES
  ('Dimas Nugroho Hardianto', 'admin',    'admin@silab.ac.id',    '$2y$10$AAvqrdpZSOdTHT9jF/cus.MGrTtd4Pco0CfClYzS3qtsifA8kONem', 'admin'),
  ('Siti Rahmawati',          'laboran',  'laboran@silab.ac.id',  '$2y$10$t8EmOCbnNE1xj.nZu/4QqeJXYefoLM078Utj2Lnmn6ZK5h8pBgyom', 'laboran'),
  ('Andi Pratama',            'peminjam', 'peminjam@silab.ac.id', '$2y$10$6nLZDCZzdLjQBRL8Vp16q.ZVvsIcGHog5bPB4obDVe47nNscnrw9C', 'peminjam'),
  ('Budi Santoso',            'budi',     'budi@silab.ac.id',     '$2y$10$siWLsSFAFLxNPW5QBVf9jeh/Wk1G3sAGAS7o6wTsY8pL7YtOnqbXK', 'peminjam');

-- =====================================================================
-- Data Awal: 12 Alat Laboratorium (Objek UTS)
-- =====================================================================
INSERT INTO alat (kode_alat, nama_alat, kategori, kondisi, jumlah, stok_minimum, lokasi) VALUES
  ('LAB-001', 'Mikroskop Binokuler',     'Optik',        'Baik',         12,  5, 'Lab Biologi - Lemari A1'),
  ('LAB-002', 'Gelas Ukur 100 mL',       'Gelas & Kaca', 'Baik',         40, 20, 'Lab Kimia - Rak 2'),
  ('LAB-003', 'Neraca Analitik Digital', 'Pengukur',     'Rusak Ringan',  3,  2, 'Lab Kimia - Meja Timbang'),
  ('LAB-004', 'Multimeter Digital',      'Elektronik',   'Baik',         15,  8, 'Lab Elektronika - Laci 4'),
  ('LAB-005', 'Osiloskop 2 Kanal',       'Elektronik',   'Rusak Berat',   2,  2, 'Lab Elektronika - Gudang'),
  ('LAB-006', 'Bunsen Burner',           'Pemanas',      'Baik',         20, 10, 'Lab Kimia - Lemari B3'),
  ('LAB-007', 'Router Mikrotik RB951',   'Jaringan',     'Rusak Ringan',  6,  4, 'Lab Jaringan - Rak Server'),
  ('LAB-008', 'Sentrifuge Mini',         'Umum',         'Baik',          4,  2, 'Lab Biologi - Lemari A3'),
  ('LAB-009', 'Tabung Reaksi Pyrex',     'Gelas & Kaca', 'Baik',          8, 50, 'Lab Kimia - Rak 1'),
  ('LAB-010', 'Pipet Volume 10 mL',      'Gelas & Kaca', 'Baik',          0, 10, 'Lab Kimia - Rak 3'),
  ('LAB-011', 'Kabel Jumper Set',        'Elektronik',   'Baik',         30, 15, 'Lab Elektronika - Laci 2'),
  ('LAB-012', 'Termometer Digital',      'Pengukur',     'Baik',          5,  5, 'Lab Biologi - Lemari A2');

-- Riwayat stok awal
INSERT INTO riwayat_stok (alat_id, tipe, jumlah, stok_sebelum, stok_sesudah, catatan, oleh, waktu) VALUES
  (2,  'masuk',  50,  0, 50, 'Stok awal',                 'admin',   NOW() - INTERVAL 45 DAY),
  (2,  'keluar', 10, 50, 40, 'Praktikum Kimia Dasar',     'laboran', NOW() - INTERVAL 12 DAY),
  (9,  'masuk',  60,  0, 60, 'Stok awal',                 'admin',   NOW() - INTERVAL 40 DAY),
  (9,  'keluar', 52, 60,  8, 'Praktikum Titrasi',         'laboran', NOW() - INTERVAL 5 DAY),
  (10, 'masuk',  30,  0, 30, 'Stok awal',                 'admin',   NOW() - INTERVAL 40 DAY),
  (10, 'keluar', 30, 30,  0, 'Praktikum Volumetri',       'laboran', NOW() - INTERVAL 3 DAY),
  (12, 'masuk',   8,  0,  8, 'Stok awal',                 'admin',   NOW() - INTERVAL 30 DAY),
  (12, 'keluar',  3,  8,  5, 'Dipinjam Lab Mikrobiologi', 'laboran', NOW() - INTERVAL 8 DAY);

INSERT INTO riwayat_stok (alat_id, tipe, jumlah, stok_sebelum, stok_sesudah, catatan, oleh, waktu)
SELECT id, 'masuk', jumlah, 0, jumlah, 'Stok awal', 'admin', NOW() - INTERVAL 60 DAY
FROM alat WHERE id NOT IN (2, 9, 10, 12) AND jumlah > 0;

-- =====================================================================
-- Data Awal: Peminjaman Alat (relasi ke users & alat)
-- user_id 3 = peminjam (Andi Pratama), user_id 4 = budi (Budi Santoso)
-- =====================================================================
INSERT INTO peminjaman (kode_peminjaman, alat_id, user_id, jumlah, tanggal_pinjam, tanggal_kembali, keperluan, status, catatan_petugas, diproses_oleh) VALUES
  ('PJM-20261201-0001', 1, 3, 2, '2026-12-01', '2026-12-03', 'Praktikum Biologi Sel',            'dikembalikan', 'Alat kembali lengkap dan bersih', 'laboran'),
  ('PJM-20261215-0002', 4, 3, 3, '2026-12-15', '2026-12-24', 'Pengukuran Rangkaian Elektronika', 'disetujui',    'Diambil di Lab Elektronika',      'laboran'),
  ('PJM-20261220-0003', 2, 3, 5, '2026-12-23', '2026-12-26', 'Praktikum Titrasi Asam Basa',      'menunggu',     NULL,                              NULL),
  ('PJM-20261221-0004', 6, 4, 2, '2026-12-23', '2026-12-25', 'Uji Pemanasan Sampel Kimia',       'menunggu',     NULL,                              NULL);
