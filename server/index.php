<?php
// =====================================================================
// SiLab REST API — Sistem Inventaris & Peminjaman Alat Laboratorium
// Dimas Nugroho Hardianto - NIM 23670044 - Kelas R7B
// Objek UTS: Alat Laboratorium (/alat) | Resource Kedua: /peminjaman
// Role: admin, laboran, peminjam
// API Pihak Ketiga: Nager.Date & QR Server
// =====================================================================

require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/jwt.php';
require_once __DIR__ . '/fungsi.php';
require_once __DIR__ . '/inventaris.php';
require_once __DIR__ . '/peminjaman.php';
require_once __DIR__ . '/eksternal.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Expose-Headers: Retry-After');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Parse path: /peminjaman/3/qr -> ['peminjaman', '3', 'qr']
$path   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$folder = dirname($_SERVER['SCRIPT_NAME']);
if ($folder !== '/' && $folder !== '\\' && strpos($path, $folder) === 0) {
    $path = substr($path, strlen($folder));
}
$pathTrim = trim($path, '/');
$bagian   = ($pathTrim === '') ? [''] : explode('/', $pathTrim);
$resource = $bagian[0];
$id       = $bagian[1] ?? null;
$sub      = $bagian[2] ?? null;
$method   = $_SERVER['REQUEST_METHOD'];

// Endpoint dokumentasi Swagger UI di /docs dan /docs/openapi.yaml (publik, tidak perlu JSON)
if ($resource === 'docs' && $method === 'GET') {
    $docsDir = dirname(__DIR__) . '/docs';
    if ($id === 'openapi.yaml') {
        $yamlFile = $docsDir . '/openapi.yaml';
        if (is_file($yamlFile)) {
            header('Content-Type: application/yaml; charset=utf-8');
            readfile($yamlFile);
            exit;
        }
    } else {
        $htmlFile = $docsDir . '/index.html';
        if (is_file($htmlFile)) {
            header('Content-Type: text/html; charset=utf-8');
            readfile($htmlFile);
            exit;
        }
    }
}

$rawBody = file_get_contents('php://input');
$input   = ($rawBody !== '' && $rawBody !== false) ? json_decode($rawBody, true) : null;

batasi_request();

// Endpoint publik (tanpa token JWT)
$publik = ($resource === '')
    || ($resource === 'auth' && in_array($id, ['register', 'login'], true) && $method === 'POST')
    || ($resource === 'login' && $method === 'POST');

$pengguna = null;
if (!$publik) {
    $pengguna = wajib_login();
}

try {

    // =================================================================
    // ROOT / HEALTH CHECK
    // =================================================================
    if ($resource === '' && $method === 'GET') {
        kirim([
            'status'    => 'sukses',
            'pesan'     => 'SiLab REST API (Inventaris & Peminjaman Alat Laboratorium) aktif',
            'aplikasi'  => 'SiLab',
            'pembuat'   => 'Dimas Nugroho Hardianto (23670044)',
            'dokumentasi' => '/docs'
        ]);
    }

    // =================================================================
    // F1 & F3: AUTH (/auth/register, /auth/login, /auth/me)
    // =================================================================
    elseif (($resource === 'auth' && $id === 'register' && $method === 'POST')) {
        if (!is_array($input)) {
            kirim(['status' => 'error', 'pesan' => 'Kirim data pendaftaran dalam format JSON'], 422);
        }

        $nama     = isset($input['nama']) && is_string($input['nama']) ? trim($input['nama']) : '';
        $username = isset($input['username']) && is_string($input['username']) ? trim($input['username']) : '';
        $email    = isset($input['email']) && is_string($input['email']) ? strtolower(trim($input['email'])) : '';
        $password = isset($input['password']) && is_string($input['password']) ? $input['password'] : '';

        if ($nama === '' || $username === '' || $email === '' || $password === '') {
            kirim(['status' => 'error', 'pesan' => 'nama, username, email, dan password wajib diisi'], 422);
        }
        if (strlen($nama) < 2 || strlen($nama) > 100) {
            kirim(['status' => 'error', 'pesan' => 'nama harus 2 sampai 100 karakter'], 422);
        }
        if (!preg_match('/^[A-Za-z0-9]{4,30}$/', $username)) {
            kirim(['status' => 'error', 'pesan' => 'username harus 4-30 karakter, hanya huruf dan angka'], 422);
        }
        if (strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            kirim(['status' => 'error', 'pesan' => 'Format email tidak valid'], 422);
        }
        if (strlen($password) < 8) {
            kirim(['status' => 'error', 'pesan' => 'password minimal 8 karakter'], 422);
        }

        $username_log = $username;

        // Cek kembar username atau email -> 409
        $stmt = $db->prepare("SELECT id, username, email FROM users WHERE username = ? OR email = ?");
        $stmt->execute([$username, $email]);
        $kembar = $stmt->fetch();
        if ($kembar) {
            $pesanKembar = (strtolower($kembar['username']) === strtolower($username))
                ? 'Username sudah digunakan'
                : 'Email sudah terdaftar';
            kirim(['status' => 'error', 'pesan' => $pesanKembar], 409);
        }

        // Role otomatis terendah ('peminjam'); pengguna tidak boleh memilih role sendiri
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $roleDefault = 'peminjam';

        $stmt = $db->prepare("INSERT INTO users (nama, username, email, password, role) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$nama, $username, $email, $hash, $roleDefault]);
        $idBaru = (int)$db->lastInsertId();

        $stmt = $db->prepare("SELECT id, nama, username, email, role, created_at FROM users WHERE id = ?");
        $stmt->execute([$idBaru]);
        $userBaru = $stmt->fetch();
        $userBaru['id'] = (int)$userBaru['id'];

        kirim([
            'status' => 'sukses',
            'pesan'  => 'Pendaftaran akun berhasil',
            'data'   => $userBaru
        ], 201);
    }

    elseif ((($resource === 'auth' && $id === 'login') || $resource === 'login') && $method === 'POST') {
        if (!is_array($input) || empty($input['username']) || empty($input['password'])
            || !is_string($input['username']) || !is_string($input['password'])) {
            kirim(['status' => 'error', 'pesan' => 'username dan password wajib diisi'], 422);
        }

        $username = trim($input['username']);
        $username_log = $username;

        // Rate limiting login gagal per IP + username
        cek_batas_login($username);

        $stmt = $db->prepare("SELECT id, nama, username, email, password, role FROM users WHERE username = ? OR email = ?");
        $stmt->execute([$username, strtolower($username)]);
        $akun = $stmt->fetch();

        // Pesan gagal login seragam (mencegah enumerasi akun)
        if (!$akun || !password_verify($input['password'], $akun['password'])) {
            kirim(['status' => 'error', 'pesan' => 'Username atau password salah'], 401);
        }

        $username_log = $akun['username'];
        $token = buat_token(
            [
                'sub'      => (int)$akun['id'],
                'username' => $akun['username'],
                'role'     => $akun['role']
            ],
            $jwt_secret,
            $jwt_berlaku
        );

        kirim([
            'status'        => 'sukses',
            'pesan'         => 'Login berhasil',
            'token'         => $token,
            'tipe'          => 'Bearer',
            'berlaku_detik' => $jwt_berlaku,
            'user'          => [
                'id'       => (int)$akun['id'],
                'nama'     => $akun['nama'],
                'username' => $akun['username'],
                'email'    => $akun['email'],
                'role'     => $akun['role']
            ]
        ]);
    }

    elseif ((($resource === 'auth' && $id === 'me') || $resource === 'me') && $method === 'GET') {
        $stmt = $db->prepare("SELECT id, nama, username, email, role, created_at FROM users WHERE id = ?");
        $stmt->execute([$pengguna['sub']]);
        $akun = $stmt->fetch();
        if (!$akun) {
            kirim(['status' => 'error', 'pesan' => 'Akun pengguna tidak ditemukan'], 404);
        }
        $akun['id']               = (int)$akun['id'];
        $akun['token_dibuat']     = date('Y-m-d H:i:s', (int)$pengguna['iat']);
        $akun['token_habis_pada'] = date('Y-m-d H:i:s', (int)$pengguna['exp']);
        $akun['iat']              = (int)$pengguna['iat'];
        $akun['exp']              = (int)$pengguna['exp'];

        kirim(['status' => 'sukses', 'data' => $akun]);
    }

    // =================================================================
    // F2: MANAJEMEN PENGGUNA (/users — KHUSUS ADMIN)
    // =================================================================
    elseif ($resource === 'users') {
        wajib_admin($pengguna);

        if ($id !== null && !ctype_digit($id)) {
            kirim(['status' => 'error', 'pesan' => 'ID pengguna harus berupa angka'], 400);
        }

        // GET /users
        if ($method === 'GET' && $id === null) {
            list($page, $limit, $offset) = ambil_paginasi(10, 100);
            $where = [];
            $p     = [];

            $q = param('q');
            if ($q !== '') {
                $like = '%' . addcslashes($q, '%_\\') . '%';
                $where[] = '(nama LIKE ? OR username LIKE ? OR email LIKE ?)';
                array_push($p, $like, $like, $like);
            }
            $roleFilter = param('role');
            if ($roleFilter !== '') {
                $where[] = 'role = ?';
                $p[]     = $roleFilter;
            }

            $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
            $orderSql = parse_sort(param('sort'), [
                'id'         => 'id',
                'nama'       => 'nama',
                'username'   => 'username',
                'role'       => 'role',
                'created_at' => 'created_at'
            ], 'id ASC');

            $stmtTotal = $db->prepare("SELECT COUNT(*) FROM users" . $whereSql);
            $stmtTotal->execute($p);
            $total = (int)$stmtTotal->fetchColumn();

            $sql  = "SELECT id, nama, username, email, role, created_at FROM users{$whereSql} ORDER BY {$orderSql} LIMIT ? OFFSET ?";
            $stmt = $db->prepare($sql);
            $stmt->execute(array_merge($p, [$limit, $offset]));
            $hasil = $stmt->fetchAll();
            foreach ($hasil as $i => $u) {
                $hasil[$i]['id'] = (int)$u['id'];
            }

            kirim([
                'status' => 'sukses',
                'meta'   => buat_meta($page, $limit, $total),
                'data'   => $hasil
            ]);
        }

        // PATCH /users/{id}/role
        elseif ($method === 'PATCH' && $id !== null && $sub === 'role') {
            if (!is_array($input) || !isset($input['role']) || !is_string($input['role'])) {
                kirim(['status' => 'error', 'pesan' => 'Field role wajib diisi'], 422);
            }
            $roleBaru = trim($input['role']);
            if (!in_array($roleBaru, DAFTAR_ROLE, true)) {
                kirim(['status' => 'error', 'pesan' => 'role harus salah satu dari: ' . implode(', ', DAFTAR_ROLE)], 422);
            }

            $targetId = (int)$id;
            $stmt = $db->prepare("SELECT id, nama, username, email, role FROM users WHERE id = ?");
            $stmt->execute([$targetId]);
            $target = $stmt->fetch();
            if (!$target) {
                kirim(['status' => 'error', 'pesan' => 'Pengguna tidak ditemukan'], 404);
            }

            if ($targetId === (int)$pengguna['sub'] && $roleBaru !== 'admin') {
                kirim(['status' => 'error', 'pesan' => 'Admin tidak boleh menurunkan role akunnya sendiri'], 422);
            }

            $stmt = $db->prepare("UPDATE users SET role = ? WHERE id = ?");
            $stmt->execute([$roleBaru, $targetId]);

            $target['id']   = (int)$target['id'];
            $target['role'] = $roleBaru;

            kirim([
                'status' => 'sukses',
                'pesan'  => "Role pengguna {$target['username']} diubah menjadi $roleBaru",
                'data'   => $target
            ]);
        }

        else {
            kirim(['status' => 'error', 'pesan' => 'Endpoint pengguna tidak ditemukan atau method tidak diizinkan'], 404);
        }
    }

    // =================================================================
    // F4: ALAT LABORATORIUM (/alat — OBJEK UTS)
    // =================================================================
    elseif ($resource === 'alat') {
        if ($id !== null && !ctype_digit($id)) {
            kirim(['status' => 'error', 'pesan' => 'ID alat harus berupa angka'], 400);
        }

        // GET /alat/{id}/riwayat (semua role login)
        if ($sub === 'riwayat' && $id !== null && $method === 'GET') {
            $stmt = $db->prepare("SELECT id FROM alat WHERE id = ?");
            $stmt->execute([(int)$id]);
            if (!$stmt->fetch()) {
                kirim(['status' => 'error', 'pesan' => 'Alat tidak ditemukan'], 404);
            }
            $stmt = $db->prepare("SELECT id, tipe, jumlah, stok_sebelum, stok_sesudah, catatan, oleh, waktu
                                  FROM riwayat_stok WHERE alat_id = ? ORDER BY id DESC LIMIT 50");
            $stmt->execute([(int)$id]);
            kirim(['status' => 'sukses', 'data' => $stmt->fetchAll()]);
        }

        // POST /alat/{id}/stok (admin & laboran)
        elseif ($sub === 'stok' && $id !== null && $method === 'POST') {
            wajib_pengelola($pengguna);
            if (!is_array($input)) {
                kirim(['status' => 'error', 'pesan' => 'Kirim data dalam format JSON'], 422);
            }
            $tipe = $input['tipe'] ?? null;
            if (!in_array($tipe, DAFTAR_MUTASI, true)) {
                kirim(['status' => 'error', 'pesan' => 'tipe harus: ' . implode(', ', DAFTAR_MUTASI)], 422);
            }
            $jumlah = ambil_angka($input, 'jumlah', true, null);
            if ($tipe !== 'koreksi' && $jumlah < 1) {
                kirim(['status' => 'error', 'pesan' => 'jumlah minimal 1'], 422);
            }
            $catatan = null;
            if (isset($input['catatan']) && is_string($input['catatan']) && trim($input['catatan']) !== '') {
                $catatan = substr(trim($input['catatan']), 0, 255);
            }

            $db->beginTransaction();
            $stmt = $db->prepare("SELECT jumlah FROM alat WHERE id = ? FOR UPDATE");
            $stmt->execute([(int)$id]);
            $sebelum = $stmt->fetchColumn();
            if ($sebelum === false) {
                $db->rollBack();
                kirim(['status' => 'error', 'pesan' => 'Alat tidak ditemukan'], 404);
            }
            $sebelum = (int)$sebelum;
            if ($tipe === 'masuk')      $sesudah = $sebelum + $jumlah;
            elseif ($tipe === 'keluar') $sesudah = $sebelum - $jumlah;
            else                        $sesudah = $jumlah;

            if ($sesudah < 0) {
                $db->rollBack();
                kirim(['status' => 'error', 'pesan' => "Stok tidak cukup, tersedia $sebelum"], 422);
            }

            $stmt = $db->prepare("UPDATE alat SET jumlah = ? WHERE id = ?");
            $stmt->execute([$sesudah, (int)$id]);
            catat_mutasi((int)$id, $tipe, abs($sesudah - $sebelum), $sebelum, $sesudah, $catatan, $pengguna['username']);
            $db->commit();

            kirim([
                'status' => 'sukses',
                'pesan'  => 'Stok berhasil dicatat',
                'data'   => ['stok_sebelum' => $sebelum, 'stok_sesudah' => $sesudah]
            ], 201);
        }

        elseif ($sub !== null) {
            kirim(['status' => 'error', 'pesan' => 'Alamat tidak ditemukan'], 404);
        }

        // GET /alat (?page=&limit=&q=&sort=&kondisi=&status=&kategori=)
        elseif ($method === 'GET' && $id === null) {
            list($page, $limit, $offset) = ambil_paginasi(10, 100);
            $where = [];
            $p     = [];

            // Mendukung ?q= (standar F4) dan ?cari= (kompatibel UTS)
            $q = param('q');
            if ($q === '') {
                $q = param('cari');
            }
            if ($q !== '') {
                $like = '%' . addcslashes($q, '%_\\') . '%';
                $where[] = '(kode_alat LIKE ? OR nama_alat LIKE ? OR kategori LIKE ? OR lokasi LIKE ?)';
                array_push($p, $like, $like, $like, $like);
            }
            if (param('kondisi') !== '') {
                $where[] = 'kondisi = ?';
                $p[]     = param('kondisi');
            }
            if (param('kategori') !== '') {
                $where[] = 'kategori = ?';
                $p[]     = param('kategori');
            }
            $status = param('status');
            if ($status === 'habis')        $where[] = 'jumlah = 0';
            elseif ($status === 'menipis')  $where[] = 'jumlah > 0 AND jumlah <= stok_minimum';
            elseif ($status === 'aman')     $where[] = 'jumlah > stok_minimum';

            $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
            $orderSql = parse_sort(param('sort'), [
                'id'         => 'id',
                'kode_alat'  => 'kode_alat',
                'nama_alat'  => 'nama_alat',
                'kategori'   => 'kategori',
                'kondisi'    => 'kondisi',
                'jumlah'     => 'jumlah',
                'lokasi'     => 'lokasi',
                'created_at' => 'created_at'
            ], 'id ASC');

            $stmtTotal = $db->prepare("SELECT COUNT(*) FROM alat" . $whereSql);
            $stmtTotal->execute($p);
            $total = (int)$stmtTotal->fetchColumn();

            $sql  = "SELECT * FROM alat{$whereSql} ORDER BY {$orderSql} LIMIT ? OFFSET ?";
            $stmt = $db->prepare($sql);
            $stmt->execute(array_merge($p, [$limit, $offset]));
            $hasil = $stmt->fetchAll();
            foreach ($hasil as $i => $b) {
                $hasil[$i] = tambah_status($b);
            }

            kirim([
                'status' => 'sukses',
                'meta'   => buat_meta($page, $limit, $total),
                'data'   => $hasil
            ]);
        }

        // GET /alat/{id}
        elseif ($method === 'GET' && $id !== null) {
            $stmt = $db->prepare("SELECT * FROM alat WHERE id = ?");
            $stmt->execute([(int)$id]);
            $baris = $stmt->fetch();
            if (!$baris) {
                kirim(['status' => 'error', 'pesan' => 'Alat tidak ditemukan'], 404);
            }
            kirim(['status' => 'sukses', 'data' => tambah_status($baris)]);
        }

        // POST /alat (admin & laboran)
        elseif ($method === 'POST' && $id === null) {
            wajib_pengelola($pengguna);
            $d = cek_input_alat($input);

            $stmt = $db->prepare("SELECT id FROM alat WHERE kode_alat = ?");
            $stmt->execute([$d['kode_alat']]);
            if ($stmt->fetch()) {
                kirim(['status' => 'error', 'pesan' => 'Kode alat sudah terdaftar'], 409);
            }

            $db->beginTransaction();
            $stmt = $db->prepare("INSERT INTO alat (kode_alat, nama_alat, kategori, kondisi, jumlah, stok_minimum, lokasi)
                                  VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $d['kode_alat'], $d['nama_alat'], $d['kategori'], $d['kondisi'],
                $d['jumlah'], $d['stok_minimum'], $d['lokasi']
            ]);
            $idBaru = (int)$db->lastInsertId();
            if ($d['jumlah'] > 0) {
                catat_mutasi($idBaru, 'masuk', $d['jumlah'], 0, $d['jumlah'], 'Stok awal', $pengguna['username']);
            }
            $db->commit();

            $stmt = $db->prepare("SELECT * FROM alat WHERE id = ?");
            $stmt->execute([$idBaru]);
            $alatBaru = tambah_status($stmt->fetch());

            kirim([
                'status' => 'sukses',
                'pesan'  => 'Alat berhasil ditambahkan',
                'id'     => $idBaru,
                'data'   => $alatBaru
            ], 201);
        }

        // PUT /alat/{id} (admin & laboran)
        elseif ($method === 'PUT' && $id !== null) {
            wajib_pengelola($pengguna);

            $stmt = $db->prepare("SELECT * FROM alat WHERE id = ?");
            $stmt->execute([(int)$id]);
            $lama = $stmt->fetch();
            if (!$lama) {
                kirim(['status' => 'error', 'pesan' => 'Alat tidak ditemukan'], 404);
            }
            $d = cek_input_alat($input, $lama);

            $stmt = $db->prepare("SELECT id FROM alat WHERE kode_alat = ? AND id <> ?");
            $stmt->execute([$d['kode_alat'], (int)$id]);
            if ($stmt->fetch()) {
                kirim(['status' => 'error', 'pesan' => 'Kode alat sudah dipakai alat lain'], 409);
            }

            $db->beginTransaction();
            $stmt = $db->prepare("UPDATE alat SET kode_alat = ?, nama_alat = ?, kategori = ?, kondisi = ?,
                                  jumlah = ?, stok_minimum = ?, lokasi = ? WHERE id = ?");
            $stmt->execute([
                $d['kode_alat'], $d['nama_alat'], $d['kategori'], $d['kondisi'],
                $d['jumlah'], $d['stok_minimum'], $d['lokasi'], (int)$id
            ]);
            if ($d['jumlah'] != $lama['jumlah']) {
                catat_mutasi((int)$id, 'koreksi', abs($d['jumlah'] - $lama['jumlah']), (int)$lama['jumlah'], $d['jumlah'],
                    'Diubah lewat edit data', $pengguna['username']);
            }
            $db->commit();

            $stmt = $db->prepare("SELECT * FROM alat WHERE id = ?");
            $stmt->execute([(int)$id]);
            kirim(['status' => 'sukses', 'pesan' => 'Alat berhasil diubah', 'data' => tambah_status($stmt->fetch())]);
        }

        // DELETE /alat/{id} (admin & laboran)
        elseif ($method === 'DELETE' && $id !== null) {
            wajib_pengelola($pengguna);

            // Cek relasi peminjaman (FK ON DELETE RESTRICT)
            $stmt = $db->prepare("SELECT COUNT(*) FROM peminjaman WHERE alat_id = ?");
            $stmt->execute([(int)$id]);
            if ((int)$stmt->fetchColumn() > 0) {
                kirim(['status' => 'error', 'pesan' => 'Alat tidak dapat dihapus karena masih memiliki riwayat peminjaman'], 409);
            }

            $stmt = $db->prepare("DELETE FROM alat WHERE id = ?");
            $stmt->execute([(int)$id]);
            if ($stmt->rowCount() === 0) {
                kirim(['status' => 'error', 'pesan' => 'Alat tidak ditemukan'], 404);
            }
            kirim(['status' => 'sukses', 'pesan' => 'Alat berhasil dihapus']);
        }

        else {
            kirim(['status' => 'error', 'pesan' => 'Method tidak diizinkan'], 405);
        }
    }

    // =================================================================
    // F4 & F2: PEMINJAMAN ALAT (/peminjaman — RESOURCE KEDUA BERELASI FK)
    // =================================================================
    elseif ($resource === 'peminjaman') {
        if ($id !== null && !ctype_digit($id)) {
            kirim(['status' => 'error', 'pesan' => 'ID peminjaman harus berupa angka'], 400);
        }

        // GET /peminjaman/{id}/qr  (API Pihak Ketiga: QR Server)
        if ($sub === 'qr' && $id !== null && $method === 'GET') {
            $peminjaman = ambil_detail_peminjaman((int)$id);
            if (!$peminjaman) {
                kirim(['status' => 'error', 'pesan' => 'Data peminjaman tidak ditemukan'], 404);
            }
            pastikan_pemilik_atau_pengelola($pengguna, $peminjaman);

            $simulasi = param('simulasi_gagal') === '1';
            $strict   = param('strict') === '1';
            $hasilQr  = ambil_qr_peminjaman($peminjaman, $simulasi, $strict);
            kirim($hasilQr['response'], $hasilQr['http_status']);
        }

        // PATCH /peminjaman/{id}/status  (admin & laboran)
        elseif ($sub === 'status' && $id !== null && $method === 'PATCH') {
            wajib_pengelola($pengguna);
            if (!is_array($input) || !isset($input['status']) || !is_string($input['status'])) {
                kirim(['status' => 'error', 'pesan' => 'Field status wajib diisi'], 422);
            }

            $statusBaru = trim($input['status']);
            if (!in_array($statusBaru, ['disetujui', 'ditolak', 'dikembalikan', 'dibatalkan'], true)) {
                kirim(['status' => 'error', 'pesan' => 'status harus: disetujui, ditolak, dikembalikan, atau dibatalkan'], 422);
            }
            $catatanPetugas = isset($input['catatan_petugas']) && is_string($input['catatan_petugas'])
                ? substr(trim($input['catatan_petugas']), 0, 255)
                : null;

            $db->beginTransaction();
            $stmt = $db->prepare("SELECT * FROM peminjaman WHERE id = ? FOR UPDATE");
            $stmt->execute([(int)$id]);
            $pjm = $stmt->fetch();
            if (!$pjm) {
                $db->rollBack();
                kirim(['status' => 'error', 'pesan' => 'Data peminjaman tidak ditemukan'], 404);
            }

            $statusLama = $pjm['status'];
            $transisiSah = [
                'menunggu'  => ['disetujui', 'ditolak', 'dibatalkan'],
                'disetujui' => ['dikembalikan']
            ];
            if (!isset($transisiSah[$statusLama]) || !in_array($statusBaru, $transisiSah[$statusLama], true)) {
                $db->rollBack();
                kirim(['status' => 'error', 'pesan' => "Status tidak dapat diubah dari '$statusLama' menjadi '$statusBaru'"], 422);
            }

            // Perubahan stok otomatis saat disetujui / dikembalikan
            if ($statusLama === 'menunggu' && $statusBaru === 'disetujui') {
                $stmtAlat = $db->prepare("SELECT jumlah, kondisi FROM alat WHERE id = ? FOR UPDATE");
                $stmtAlat->execute([(int)$pjm['alat_id']]);
                $alat = $stmtAlat->fetch();
                if (!$alat) {
                    $db->rollBack();
                    kirim(['status' => 'error', 'pesan' => 'Alat terkait tidak ditemukan'], 404);
                }
                if ($alat['kondisi'] === 'Rusak Berat') {
                    $db->rollBack();
                    kirim(['status' => 'error', 'pesan' => 'Alat dalam kondisi Rusak Berat dan tidak dapat dipinjamkan'], 422);
                }
                $stokSebelum = (int)$alat['jumlah'];
                if ($stokSebelum < (int)$pjm['jumlah']) {
                    $db->rollBack();
                    kirim(['status' => 'error', 'pesan' => "Stok alat tidak mencukupi (tersedia $stokSebelum, diminta {$pjm['jumlah']})"], 422);
                }
                $stokSesudah = $stokSebelum - (int)$pjm['jumlah'];
                $db->prepare("UPDATE alat SET jumlah = ? WHERE id = ?")->execute([$stokSesudah, (int)$pjm['alat_id']]);
                catat_mutasi((int)$pjm['alat_id'], 'keluar', (int)$pjm['jumlah'], $stokSebelum, $stokSesudah,
                    "Peminjaman {$pjm['kode_peminjaman']} disetujui", $pengguna['username']);
            } elseif ($statusLama === 'disetujui' && $statusBaru === 'dikembalikan') {
                $stmtAlat = $db->prepare("SELECT jumlah FROM alat WHERE id = ? FOR UPDATE");
                $stmtAlat->execute([(int)$pjm['alat_id']]);
                $stokSebelum = (int)$stmtAlat->fetchColumn();
                $stokSesudah = $stokSebelum + (int)$pjm['jumlah'];
                $db->prepare("UPDATE alat SET jumlah = ? WHERE id = ?")->execute([$stokSesudah, (int)$pjm['alat_id']]);
                catat_mutasi((int)$pjm['alat_id'], 'masuk', (int)$pjm['jumlah'], $stokSebelum, $stokSesudah,
                    "Pengembalian {$pjm['kode_peminjaman']}", $pengguna['username']);
            }

            $stmtUpd = $db->prepare("UPDATE peminjaman SET status = ?, catatan_petugas = ?, diproses_oleh = ? WHERE id = ?");
            $stmtUpd->execute([$statusBaru, $catatanPetugas, $pengguna['username'], (int)$id]);
            $db->commit();

            kirim([
                'status' => 'sukses',
                'pesan'  => "Status peminjaman berhasil diubah menjadi $statusBaru",
                'data'   => ambil_detail_peminjaman((int)$id)
            ]);
        }

        elseif ($sub !== null) {
            kirim(['status' => 'error', 'pesan' => 'Alamat tidak ditemukan'], 404);
        }

        // GET /peminjaman (?page=&limit=&q=&sort=&status=&alat_id=)
        elseif ($method === 'GET' && $id === null) {
            list($page, $limit, $offset) = ambil_paginasi(10, 100);
            $where = [];
            $p     = [];

            // Kepemilikan data (F2): peminjam hanya melihat peminjaman miliknya sendiri
            if ($pengguna['role'] === 'peminjam') {
                $where[] = 'p.user_id = ?';
                $p[]     = (int)$pengguna['sub'];
            }

            $q = param('q');
            if ($q !== '') {
                $like = '%' . addcslashes($q, '%_\\') . '%';
                $where[] = '(p.kode_peminjaman LIKE ? OR p.keperluan LIKE ? OR a.kode_alat LIKE ? OR a.nama_alat LIKE ? OR u.username LIKE ? OR u.nama LIKE ?)';
                array_push($p, $like, $like, $like, $like, $like, $like);
            }
            $statusFilter = param('status');
            if ($statusFilter !== '') {
                $where[] = 'p.status = ?';
                $p[]     = $statusFilter;
            }
            $alatFilter = param('alat_id');
            if ($alatFilter !== '' && ctype_digit($alatFilter)) {
                $where[] = 'p.alat_id = ?';
                $p[]     = (int)$alatFilter;
            }

            $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
            $orderSql = parse_sort(param('sort'), [
                'id'              => 'p.id',
                'tanggal_pinjam'  => 'p.tanggal_pinjam',
                'tanggal_kembali' => 'p.tanggal_kembali',
                'status'          => 'p.status',
                'jumlah'          => 'p.jumlah',
                'created_at'      => 'p.created_at'
            ], 'p.id DESC');

            $baseFrom = " FROM peminjaman p JOIN alat a ON a.id = p.alat_id JOIN users u ON u.id = p.user_id ";

            $stmtTotal = $db->prepare("SELECT COUNT(*)" . $baseFrom . $whereSql);
            $stmtTotal->execute($p);
            $total = (int)$stmtTotal->fetchColumn();

            $sql = "SELECT p.*, a.kode_alat, a.nama_alat, a.lokasi, a.kondisi AS kondisi_alat, a.jumlah AS stok_alat,
                           u.username AS peminjam_username, u.nama AS peminjam_nama"
                 . $baseFrom . $whereSql . " ORDER BY {$orderSql} LIMIT ? OFFSET ?";
            $stmt = $db->prepare($sql);
            $stmt->execute(array_merge($p, [$limit, $offset]));
            $hasil = array_map('format_peminjaman', $stmt->fetchAll());

            kirim([
                'status' => 'sukses',
                'meta'   => buat_meta($page, $limit, $total),
                'data'   => $hasil
            ]);
        }

        // GET /peminjaman/{id}
        elseif ($method === 'GET' && $id !== null) {
            $peminjaman = ambil_detail_peminjaman((int)$id);
            if (!$peminjaman) {
                kirim(['status' => 'error', 'pesan' => 'Data peminjaman tidak ditemukan'], 404);
            }
            pastikan_pemilik_atau_pengelola($pengguna, $peminjaman);

            kirim(['status' => 'sukses', 'data' => $peminjaman]);
        }

        // POST /peminjaman (semua role login)
        elseif ($method === 'POST' && $id === null) {
            $d = validasi_input_peminjaman($input, false);

            $stmtAlat = $db->prepare("SELECT id, nama_alat, kondisi, jumlah FROM alat WHERE id = ?");
            $stmtAlat->execute([$d['alat_id']]);
            $alat = $stmtAlat->fetch();
            if (!$alat) {
                kirim(['status' => 'error', 'pesan' => 'Alat yang dipilih tidak ditemukan'], 404);
            }
            if ($alat['kondisi'] === 'Rusak Berat') {
                kirim(['status' => 'error', 'pesan' => 'Alat dalam kondisi Rusak Berat dan tidak dapat dipinjam'], 422);
            }
            if ((int)$alat['jumlah'] < $d['jumlah']) {
                kirim(['status' => 'error', 'pesan' => "Stok alat tidak mencukupi (tersedia {$alat['jumlah']})"], 422);
            }

            $kode = buat_kode_peminjaman();
            $stmt = $db->prepare("INSERT INTO peminjaman
                                  (kode_peminjaman, alat_id, user_id, jumlah, tanggal_pinjam, tanggal_kembali, keperluan, status)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, 'menunggu')");
            $stmt->execute([
                $kode, $d['alat_id'], (int)$pengguna['sub'], $d['jumlah'],
                $d['tanggal_pinjam'], $d['tanggal_kembali'], $d['keperluan']
            ]);
            $idBaru = (int)$db->lastInsertId();

            kirim([
                'status' => 'sukses',
                'pesan'  => 'Pengajuan peminjaman berhasil dibuat',
                'id'     => $idBaru,
                'data'   => ambil_detail_peminjaman($idBaru)
            ], 201);
        }

        // PUT /peminjaman/{id} (pemilik saat menunggu, atau admin/laboran saat menunggu)
        elseif ($method === 'PUT' && $id !== null) {
            $lama = ambil_detail_peminjaman((int)$id);
            if (!$lama) {
                kirim(['status' => 'error', 'pesan' => 'Data peminjaman tidak ditemukan'], 404);
            }
            pastikan_pemilik_atau_pengelola($pengguna, $lama);

            if ($lama['status'] !== 'menunggu') {
                kirim(['status' => 'error', 'pesan' => 'Hanya pengajuan berstatus menunggu yang dapat diubah'], 422);
            }

            $d = validasi_input_peminjaman($input, true, $lama);

            $stmtAlat = $db->prepare("SELECT id, kondisi, jumlah FROM alat WHERE id = ?");
            $stmtAlat->execute([$d['alat_id']]);
            $alat = $stmtAlat->fetch();
            if (!$alat) {
                kirim(['status' => 'error', 'pesan' => 'Alat yang dipilih tidak ditemukan'], 404);
            }
            if ($alat['kondisi'] === 'Rusak Berat') {
                kirim(['status' => 'error', 'pesan' => 'Alat dalam kondisi Rusak Berat dan tidak dapat dipinjam'], 422);
            }
            if ((int)$alat['jumlah'] < $d['jumlah']) {
                kirim(['status' => 'error', 'pesan' => "Stok alat tidak mencukupi (tersedia {$alat['jumlah']})"], 422);
            }

            $stmt = $db->prepare("UPDATE peminjaman
                                  SET alat_id = ?, jumlah = ?, tanggal_pinjam = ?, tanggal_kembali = ?, keperluan = ?
                                  WHERE id = ?");
            $stmt->execute([
                $d['alat_id'], $d['jumlah'], $d['tanggal_pinjam'], $d['tanggal_kembali'], $d['keperluan'], (int)$id
            ]);

            kirim([
                'status' => 'sukses',
                'pesan'  => 'Pengajuan peminjaman berhasil diperbarui',
                'data'   => ambil_detail_peminjaman((int)$id)
            ]);
        }

        // DELETE /peminjaman/{id}
        elseif ($method === 'DELETE' && $id !== null) {
            $lama = ambil_detail_peminjaman((int)$id);
            if (!$lama) {
                kirim(['status' => 'error', 'pesan' => 'Data peminjaman tidak ditemukan'], 404);
            }

            $adalahAdmin   = ($pengguna['role'] === 'admin');
            $adalahPemilik = ((int)$lama['user_id'] === (int)$pengguna['sub']);

            if (!$adalahAdmin) {
                if (!$adalahPemilik) {
                    kirim(['status' => 'error', 'pesan' => 'Akses ditolak: Anda hanya boleh menghapus peminjaman milik sendiri'], 403);
                }
                if (!in_array($lama['status'], ['menunggu', 'dibatalkan'], true)) {
                    kirim(['status' => 'error', 'pesan' => 'Peminjaman yang sudah diproses tidak dapat dihapus oleh peminjam'], 422);
                }
            }

            $db->beginTransaction();
            // Jika admin menghapus peminjaman yang sedang disetujui, kembalikan stok alat
            if ($lama['status'] === 'disetujui') {
                $stmtAlat = $db->prepare("SELECT jumlah FROM alat WHERE id = ? FOR UPDATE");
                $stmtAlat->execute([$lama['alat_id']]);
                $stokSebelum = (int)$stmtAlat->fetchColumn();
                $stokSesudah = $stokSebelum + (int)$lama['jumlah'];
                $db->prepare("UPDATE alat SET jumlah = ? WHERE id = ?")->execute([$stokSesudah, $lama['alat_id']]);
                catat_mutasi($lama['alat_id'], 'masuk', (int)$lama['jumlah'], $stokSebelum, $stokSesudah,
                    "Peminjaman {$lama['kode_peminjaman']} dihapus admin", $pengguna['username']);
            }
            $stmt = $db->prepare("DELETE FROM peminjaman WHERE id = ?");
            $stmt->execute([(int)$id]);
            $db->commit();

            kirim(['status' => 'sukses', 'pesan' => 'Data peminjaman berhasil dihapus']);
        }

        else {
            kirim(['status' => 'error', 'pesan' => 'Method tidak diizinkan'], 405);
        }
    }

    // =================================================================
    // F6: API PIHAK KETIGA — Nager.Date (/eksternal/hari-libur)
    // =================================================================
    elseif ($resource === 'eksternal' && $id === 'hari-libur' && $method === 'GET') {
        $tahunRaw = param('tahun');
        $tahun    = ($tahunRaw !== '') ? $tahunRaw : date('Y');
        if (!ctype_digit((string)$tahun) || (int)$tahun < 2020 || (int)$tahun > 2035) {
            kirim(['status' => 'error', 'pesan' => 'Parameter tahun harus angka antara 2020 sampai 2035'], 422);
        }

        $tanggalCek = param('tanggal');
        if ($tanggalCek !== '') {
            if (!valid_tanggal($tanggalCek)) {
                kirim(['status' => 'error', 'pesan' => 'Parameter tanggal harus berformat YYYY-MM-DD'], 422);
            }
            // Samakan tahun dengan tanggal yang dicek jika tahun tidak dikirim eksplisit
            if ($tahunRaw === '') {
                $tahun = substr($tanggalCek, 0, 4);
            }
        }

        $simulasi = param('simulasi_gagal') === '1';
        $strict   = param('strict') === '1';
        $hasil    = ambil_hari_libur_indonesia((int)$tahun, $tanggalCek, $simulasi, $strict);
        kirim($hasil['response'], $hasil['http_status']);
    }

    // =================================================================
    // F5: LOG API (/logs — KHUSUS ADMIN, DENGAN FILTER & PAGINASI)
    // =================================================================
    elseif (($resource === 'logs' || $resource === 'log') && $method === 'GET') {
        wajib_admin($pengguna);

        list($page, $limit, $offset) = ambil_paginasi(20, 100);
        $where = [];
        $p     = [];

        $statusFilter = param('status');
        if ($statusFilter !== '') {
            if (!ctype_digit($statusFilter)) {
                kirim(['status' => 'error', 'pesan' => 'Filter status harus berupa kode status angka (mis. 200, 403)'], 422);
            }
            $where[] = 'status = ?';
            $p[]     = (int)$statusFilter;
        }
        $userFilter = param('username');
        if ($userFilter !== '') {
            $where[] = 'username LIKE ?';
            $p[]     = '%' . addcslashes($userFilter, '%_\\') . '%';
        }
        $methodFilter = strtoupper(param('method'));
        if ($methodFilter !== '') {
            $where[] = 'method = ?';
            $p[]     = $methodFilter;
        }
        $q = param('q');
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(path LIKE ? OR pesan LIKE ?)';
            array_push($p, $like, $like);
        }

        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $stmtTotal = $db->prepare("SELECT COUNT(*) FROM log_api" . $whereSql);
        $stmtTotal->execute($p);
        $total = (int)$stmtTotal->fetchColumn();

        $sql  = "SELECT id, waktu, method, path, status, ip, username, durasi_ms, pesan
                 FROM log_api{$whereSql} ORDER BY id DESC LIMIT ? OFFSET ?";
        $stmt = $db->prepare($sql);
        $stmt->execute(array_merge($p, [$limit, $offset]));
        $hasil = $stmt->fetchAll();
        foreach ($hasil as $i => $l) {
            $hasil[$i]['id']        = (int)$l['id'];
            $hasil[$i]['status']    = (int)$l['status'];
            $hasil[$i]['durasi_ms'] = (int)$l['durasi_ms'];
        }

        kirim([
            'status' => 'sukses',
            'meta'   => buat_meta($page, $limit, $total),
            'data'   => $hasil
        ]);
    }

    else {
        kirim(['status' => 'error', 'pesan' => 'Alamat endpoint tidak ditemukan'], 404);
    }

} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    if ($e->getCode() == '23000') {
        kirim(['status' => 'error', 'pesan' => 'Konflik data: nilai unik sudah terdaftar atau terikat relasi'], 409);
    }
    kirim(['status' => 'error', 'pesan' => 'Terjadi kesalahan pada database'], 500);
}
