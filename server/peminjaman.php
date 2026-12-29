<?php
// =====================================================================
// peminjaman.php  --  Helper & validasi resource kedua (/peminjaman)
// =====================================================================

const DAFTAR_STATUS_PEMINJAMAN = ['menunggu', 'disetujui', 'ditolak', 'dikembalikan', 'dibatalkan'];

function valid_tanggal($tgl)
{
    if (!is_string($tgl) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
        return false;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $tgl);
    return $dt && $dt->format('Y-m-d') === $tgl;
}

function buat_kode_peminjaman()
{
    $tgl  = date('Ymd');
    $acak = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    return "PJM-$tgl-$acak";
}

function format_peminjaman($baris)
{
    $baris['id']      = (int)$baris['id'];
    $baris['alat_id'] = (int)$baris['alat_id'];
    $baris['user_id'] = (int)$baris['user_id'];
    $baris['jumlah']  = (int)$baris['jumlah'];
    return $baris;
}

function validasi_input_peminjaman($input, $is_update = false, $lama = null)
{
    if (!is_array($input)) {
        kirim(['status' => 'error', 'pesan' => 'Kirim data dalam format JSON'], 422);
    }

    $alat_id = $is_update && !isset($input['alat_id'])
        ? (int)$lama['alat_id']
        : ambil_angka($input, 'alat_id', true, null);

    if ($alat_id < 1) {
        kirim(['status' => 'error', 'pesan' => 'alat_id harus bilangan bulat positif'], 422);
    }

    $jumlah = ambil_angka($input, 'jumlah', !$is_update, $lama ? (int)$lama['jumlah'] : null);
    if ($jumlah < 1) {
        kirim(['status' => 'error', 'pesan' => 'jumlah peminjaman minimal 1'], 422);
    }

    $tanggal_pinjam = isset($input['tanggal_pinjam'])
        ? trim((string)$input['tanggal_pinjam'])
        : ($lama ? $lama['tanggal_pinjam'] : '');
    $tanggal_kembali = isset($input['tanggal_kembali'])
        ? trim((string)$input['tanggal_kembali'])
        : ($lama ? $lama['tanggal_kembali'] : '');

    if (!valid_tanggal($tanggal_pinjam) || !valid_tanggal($tanggal_kembali)) {
        kirim(['status' => 'error', 'pesan' => 'tanggal_pinjam dan tanggal_kembali wajib berformat YYYY-MM-DD'], 422);
    }
    if ($tanggal_kembali < $tanggal_pinjam) {
        kirim(['status' => 'error', 'pesan' => 'tanggal_kembali tidak boleh lebih awal dari tanggal_pinjam'], 422);
    }

    $keperluan = isset($input['keperluan'])
        ? trim((string)$input['keperluan'])
        : ($lama ? $lama['keperluan'] : '');
    if (strlen($keperluan) < 3 || strlen($keperluan) > 255) {
        kirim(['status' => 'error', 'pesan' => 'keperluan wajib diisi (3-255 karakter)'], 422);
    }

    return [
        'alat_id'         => $alat_id,
        'jumlah'          => $jumlah,
        'tanggal_pinjam'  => $tanggal_pinjam,
        'tanggal_kembali' => $tanggal_kembali,
        'keperluan'       => $keperluan
    ];
}

// Query dasar peminjaman dengan JOIN alat dan users
function ambil_detail_peminjaman($id)
{
    global $db;
    $sql = "SELECT p.*, a.kode_alat, a.nama_alat, a.lokasi, a.kondisi AS kondisi_alat, a.jumlah AS stok_alat,
                   u.username AS peminjam_username, u.nama AS peminjam_nama, u.email AS peminjam_email
            FROM peminjaman p
            JOIN alat a ON a.id = p.alat_id
            JOIN users u ON u.id = p.user_id
            WHERE p.id = ?";
    $stmt = $db->prepare($sql);
    $stmt->execute([$id]);
    $baris = $stmt->fetch();
    return $baris ? format_peminjaman($baris) : null;
}

// Cek kepemilikan data untuk role peminjam (F2)
function pastikan_pemilik_atau_pengelola($pengguna, $peminjaman)
{
    if (in_array($pengguna['role'], ['admin', 'laboran'], true)) {
        return;
    }
    if ((int)$peminjaman['user_id'] !== (int)$pengguna['sub']) {
        kirim(['status' => 'error', 'pesan' => 'Akses ditolak: Anda hanya boleh mengakses data peminjaman milik sendiri'], 403);
    }
}
