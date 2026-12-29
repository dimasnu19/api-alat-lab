<?php
// =====================================================================
// inventaris.php  --  Helper & validasi resource /alat (Objek UTS)
// =====================================================================

const DAFTAR_KONDISI  = ['Baik', 'Rusak Ringan', 'Rusak Berat'];
const DAFTAR_KATEGORI = ['Optik', 'Gelas & Kaca', 'Elektronik', 'Pengukur', 'Pemanas', 'Jaringan', 'Umum'];
const DAFTAR_MUTASI   = ['masuk', 'keluar', 'koreksi'];

function status_stok($jumlah, $minimum)
{
    if ((int)$jumlah === 0) return 'Habis';
    if ((int)$jumlah <= (int)$minimum) return 'Menipis';
    return 'Aman';
}

function tambah_status($baris)
{
    $baris['id']           = (int)$baris['id'];
    $baris['jumlah']       = (int)$baris['jumlah'];
    $baris['stok_minimum'] = (int)$baris['stok_minimum'];
    $baris['status_stok']  = status_stok($baris['jumlah'], $baris['stok_minimum']);
    return $baris;
}

function catat_mutasi($id_alat, $tipe, $jumlah, $sebelum, $sesudah, $catatan, $oleh)
{
    global $db;
    $stmt = $db->prepare("INSERT INTO riwayat_stok (alat_id, tipe, jumlah, stok_sebelum, stok_sesudah, catatan, oleh, waktu)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$id_alat, $tipe, $jumlah, $sebelum, $sesudah, $catatan, $oleh, date('Y-m-d H:i:s')]);
}

// Bilangan bulat 0..100000, boleh dikirim sebagai integer atau string digit
function ambil_angka($input, $field, $wajib, $bawaan)
{
    if (!array_key_exists($field, $input) || $input[$field] === null || $input[$field] === '') {
        if ($wajib) {
            kirim(['status' => 'error', 'pesan' => "Field $field wajib diisi"], 422);
        }
        return $bawaan;
    }
    $nilai = $input[$field];
    if (is_string($nilai) && ctype_digit($nilai)) {
        $nilai = (int)$nilai;
    }
    if (!is_int($nilai) || $nilai < 0 || $nilai > 100000) {
        kirim(['status' => 'error', 'pesan' => "$field harus bilangan bulat 0 sampai 100000"], 422);
    }
    return $nilai;
}

// Validasi data alat untuk POST dan PUT ($lama diisi saat PUT)
function cek_input_alat($input, $lama = null)
{
    if (!is_array($input)) {
        kirim(['status' => 'error', 'pesan' => 'Kirim data dalam format JSON'], 422);
    }

    $d = [];
    foreach (['kode_alat', 'nama_alat', 'kondisi', 'lokasi'] as $field) {
        if (!isset($input[$field]) || !is_string($input[$field]) || trim($input[$field]) === '') {
            kirim(['status' => 'error', 'pesan' => "Field $field wajib diisi"], 422);
        }
        $d[$field] = trim($input[$field]);
    }

    if (!preg_match('/^[A-Za-z0-9\-]{3,20}$/', $d['kode_alat'])) {
        kirim(['status' => 'error', 'pesan' => 'kode_alat harus 3-20 karakter (huruf, angka, atau tanda minus)'], 422);
    }
    $d['kode_alat'] = strtoupper($d['kode_alat']);

    if (strlen($d['nama_alat']) > 100 || strlen($d['lokasi']) > 100) {
        kirim(['status' => 'error', 'pesan' => 'nama_alat dan lokasi maksimal 100 karakter'], 422);
    }
    if (!in_array($d['kondisi'], DAFTAR_KONDISI, true)) {
        kirim(['status' => 'error', 'pesan' => 'kondisi harus: ' . implode(', ', DAFTAR_KONDISI)], 422);
    }

    $d['jumlah']       = ambil_angka($input, 'jumlah', true, null);
    $d['stok_minimum'] = ambil_angka($input, 'stok_minimum', false, $lama ? (int)$lama['stok_minimum'] : 0);

    $kategori = isset($input['kategori']) ? $input['kategori'] : ($lama ? $lama['kategori'] : 'Umum');
    if (is_string($kategori)) {
        $kategori = trim($kategori);
    }
    if (!in_array($kategori, DAFTAR_KATEGORI, true)) {
        kirim(['status' => 'error', 'pesan' => 'kategori harus: ' . implode(', ', DAFTAR_KATEGORI)], 422);
    }
    $d['kategori'] = $kategori;

    return $d;
}
