<?php
// =====================================================================
// Penguji Otomatis SiLab REST API (F1–F7)
// Dimas Nugroho Hardianto - NIM 23670044 - Kelas R7B
//
// Jalankan:
//   php client/test_client.php http://localhost/api-alat-lab/server
//   php client/test_client.php http://localhost:8080/server
//   php client/test_client.php http://localhost:8000
// =====================================================================

$base = $argv[1] ?? ($_GET['base'] ?? 'http://localhost/api-alat-lab/server');
$base = rtrim($base, '/');
if (php_sapi_name() !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}

$lulus = 0;
$gagal = 0;
$headerTerakhir = '';

function panggil($method, $path, $data = null, $token = null)
{
    global $base, $headerTerakhir;

    $header = [];
    if ($data !== null) $header[] = 'Content-Type: application/json';
    if ($token !== null) $header[] = 'Authorization: Bearer ' . $token;

    $headerTerakhir = '';
    $ch = curl_init($base . $path);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($c, $h) use (&$headerTerakhir) {
        $headerTerakhir .= $h;
        return strlen($h);
    });
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));

    $isi    = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, json_decode((string)$isi, true), (string)$isi];
}

function cek($nama, $kondisi)
{
    global $lulus, $gagal;
    if ($kondisi) {
        $lulus++;
        echo "  [PASS] $nama\n";
    } else {
        $gagal++;
        echo "  [FAIL] $nama\n";
    }
}

echo "Menguji server SiLab: $base\n";

// 1. F1 PENDAFTARAN
echo "\n1. F1 PENDAFTARAN (/auth/register)\n";
$rand = rand(10000, 99999);
$regUser = 'mhs' . $rand;
$regEmail = "mhs$rand@silab.ac.id";

list($s, $j) = panggil('POST', '/auth/register', [
    'nama' => 'Mahasiswa Uji', 'username' => 'ab', 'email' => $regEmail, 'password' => 'Rahasia#2026'
]);
cek('username < 4 karakter -> 422', $s === 422);

list($s, $j) = panggil('POST', '/auth/register', [
    'nama' => 'Mahasiswa Uji', 'username' => $regUser, 'email' => 'bukan-email', 'password' => 'Rahasia#2026'
]);
cek('email tidak valid -> 422', $s === 422);

list($s, $j) = panggil('POST', '/auth/register', [
    'nama' => 'Mahasiswa Uji', 'username' => $regUser, 'email' => $regEmail, 'password' => '12345'
]);
cek('password < 8 karakter -> 422', $s === 422);

list($s, $j) = panggil('POST', '/auth/register', [
    'nama' => 'Mahasiswa Uji', 'username' => $regUser, 'email' => $regEmail, 'password' => 'Rahasia#2026', 'role' => 'admin'
]);
$regId = $j['data']['id'] ?? 0;
cek('POST /auth/register valid -> 201, role dipaksa peminjam, tanpa password',
    $s === 201 && $regId > 0 && ($j['data']['role'] ?? '') === 'peminjam' && !array_key_exists('password', $j['data'] ?? []));

list($s, $j) = panggil('POST', '/auth/register', [
    'nama' => 'Duplikat', 'username' => $regUser, 'email' => "lain_$regEmail", 'password' => 'Rahasia#2026'
]);
cek('username kembar -> 409', $s === 409);

list($s, $j) = panggil('POST', '/auth/register', [
    'nama' => 'Duplikat', 'username' => 'lain' . $rand, 'email' => $regEmail, 'password' => 'Rahasia#2026'
]);
cek('email kembar -> 409', $s === 409);

// 2. F3 LOGIN & TOKEN
echo "\n2. F3 LOGIN, JWT & RATE LIMIT (/auth/login, /auth/me)\n";
list($s, $j) = panggil('GET', '/alat');
cek('GET /alat tanpa token -> 401', $s === 401);

list($s1, $j1) = panggil('POST', '/auth/login', ['username' => 'admin', 'password' => 'SalahPass']);
list($s2, $j2) = panggil('POST', '/auth/login', ['username' => 'tidakada999', 'password' => 'SalahPass']);
cek('login gagal -> 401 dengan pesan seragam', $s1 === 401 && $s2 === 401 && ($j1['pesan'] ?? '') === ($j2['pesan'] ?? ''));

list($s, $j) = panggil('POST', '/auth/login', ['username' => 'admin', 'password' => 'LabAdmin#2026']);
$tokenAdmin = $j['token'] ?? null;
cek('login admin -> 200 & token', $s === 200 && !empty($tokenAdmin));

list($s, $j) = panggil('POST', '/auth/login', ['username' => 'laboran', 'password' => 'LabPetugas#2026']);
$tokenLaboran = $j['token'] ?? null;
cek('login laboran -> 200 & token', $s === 200 && !empty($tokenLaboran));

list($s, $j) = panggil('POST', '/auth/login', ['username' => 'peminjam', 'password' => 'LabPinjam#2026']);
$tokenPeminjam = $j['token'] ?? null;
cek('login peminjam -> 200 & token', $s === 200 && !empty($tokenPeminjam));

if (!$tokenAdmin || !$tokenLaboran || !$tokenPeminjam) {
    echo "\nLogin gagal. Pastikan database sudah diimpor dan file .env sudah dikonfigurasi.\n";
    exit(1);
}

$bagianJwt = explode('.', $tokenAdmin);
$klaim = json_decode(base64_decode(strtr($bagianJwt[1], '-_', '+/')), true);
cek('JWT berisi sub, username, role, iat, exp (<= 3600 dtk)',
    isset($klaim['sub'], $klaim['username'], $klaim['role'], $klaim['iat'], $klaim['exp']) &&
    ($klaim['exp'] - $klaim['iat']) <= 3600);

list($s, $j) = panggil('GET', '/auth/me', null, $tokenPeminjam);
cek('GET /auth/me -> 200, username peminjam', $s === 200 && ($j['data']['username'] ?? '') === 'peminjam');

list($s, $j) = panggil('GET', '/alat', null, substr($tokenAdmin, 0, -3) . 'xyz');
cek('token tanda tangan diubah -> 401', $s === 401);

// 3. F2 OTORISASI 3 ROLE & MANAJEMEN USER
echo "\n3. F2 OTORISASI 3 ROLE (/users, /users/{id}/role)\n";
list($s, $j) = panggil('GET', '/users', null, $tokenPeminjam);
cek('peminjam GET /users -> 403', $s === 403);

list($s, $j) = panggil('GET', '/users', null, $tokenLaboran);
cek('laboran GET /users -> 403', $s === 403);

list($s, $j) = panggil('GET', '/users', null, $tokenAdmin);
cek('admin GET /users -> 200 tanpa password', $s === 200 && count($j['data'] ?? []) >= 4 && !array_key_exists('password', $j['data'][0] ?? []));

list($s, $j) = panggil('PATCH', "/users/$regId/role", ['role' => 'laboran'], $tokenAdmin);
cek('admin PATCH /users/{id}/role -> 200 jadi laboran', $s === 200 && ($j['data']['role'] ?? '') === 'laboran');

list($s, $j) = panggil('PATCH', "/users/$regId/role", ['role' => 'superadmin'], $tokenAdmin);
cek('PATCH role tidak valid -> 422', $s === 422);

// 4. F4 RESOURCE 1 (/alat) — CRUD, PAGINASI, CARI, SORT, STOK
echo "\n4. F4 RESOURCE 1: ALAT LABORATORIUM (/alat)\n";
list($s, $j) = panggil('GET', '/alat?page=1&limit=5&q=Kimia&sort=-jumlah', null, $tokenPeminjam);
cek('GET /alat?page=&limit=&q=&sort= -> 200 + meta', $s === 200 && isset($j['meta']['total']) && count($j['data'] ?? []) >= 1);

$kodeUji = 'TST-' . rand(10000, 99999);
$alatBaru = ['kode_alat' => $kodeUji, 'nama_alat' => 'Alat Uji Otomatis', 'kategori' => 'Optik', 'kondisi' => 'Baik', 'jumlah' => 10, 'stok_minimum' => 2, 'lokasi' => 'Lab Uji'];

list($s, $j) = panggil('POST', '/alat', $alatBaru, $tokenPeminjam);
cek('peminjam POST /alat -> 403', $s === 403);

list($s, $j) = panggil('POST', '/alat', $alatBaru, $tokenLaboran);
$alatId = $j['id'] ?? 0;
cek('laboran POST /alat -> 201', $s === 201 && $alatId > 0);

list($s, $j) = panggil('POST', '/alat', $alatBaru, $tokenLaboran);
cek('kode alat kembar -> 409', $s === 409);

list($s, $j) = panggil('GET', '/alat/abc', null, $tokenLaboran);
cek('ID alat bukan angka -> 400', $s === 400);

list($s, $j) = panggil('GET', '/alat/999999', null, $tokenLaboran);
cek('ID alat tidak ada -> 404', $s === 404);

list($s, $j) = panggil('POST', "/alat/$alatId/stok", ['tipe' => 'masuk', 'jumlah' => 5, 'catatan' => 'Tambah uji'], $tokenLaboran);
cek('laboran POST /alat/{id}/stok -> 201 (10 jadi 15)', $s === 201 && ($j['data']['stok_sesudah'] ?? 0) === 15);

// 5. F4 & F2 RESOURCE 2 (/peminjaman) + KEPEMILIKAN DATA
echo "\n5. F4 & F2 RESOURCE 2: PEMINJAMAN & KEPEMILIKAN DATA (/peminjaman)\n";
$pjmBaru = [
    'alat_id' => $alatId, 'jumlah' => 3,
    'tanggal_pinjam' => '2026-12-28', 'tanggal_kembali' => '2026-12-30',
    'keperluan' => 'Pengujian otomatis SiLab'
];
list($s, $j) = panggil('POST', '/peminjaman', $pjmBaru, $tokenPeminjam);
$pjmId = $j['id'] ?? 0;
cek('peminjam POST /peminjaman -> 201 (status menunggu)', $s === 201 && $pjmId > 0 && ($j['data']['status'] ?? '') === 'menunggu');

list($s, $j) = panggil('GET', '/peminjaman', null, $tokenPeminjam);
$semuaMilikPeminjam = true;
foreach (($j['data'] ?? []) as $row) {
    if (($row['peminjam_username'] ?? '') !== 'peminjam') $semuaMilikPeminjam = false;
}
cek('kepemilikan: peminjam GET /peminjaman hanya lihat miliknya', $s === 200 && $semuaMilikPeminjam);

list($s, $j) = panggil('GET', '/peminjaman/4', null, $tokenPeminjam);
cek('kepemilikan: peminjam akses peminjaman budi (ID 4) -> 403', $s === 403);

list($s, $j) = panggil('PATCH', "/peminjaman/$pjmId/status", ['status' => 'disetujui'], $tokenPeminjam);
cek('peminjam coba setujui peminjaman -> 403', $s === 403);

list($s, $j) = panggil('PATCH', "/peminjaman/$pjmId/status", ['status' => 'disetujui', 'catatan_petugas' => 'Silakan ambil'], $tokenLaboran);
cek('laboran setujui peminjaman -> 200', $s === 200 && ($j['data']['status'] ?? '') === 'disetujui');

list($s, $j) = panggil('GET', "/alat/$alatId", null, $tokenLaboran);
cek('stok alat otomatis berkurang 3 (15 -> 12)', $s === 200 && ($j['data']['jumlah'] ?? 0) === 12);

list($s, $j) = panggil('DELETE', "/alat/$alatId", null, $tokenAdmin);
cek('FK RESTRICT: hapus alat yg masih punya peminjaman -> 409', $s === 409);

// 6. F6 API PIHAK KETIGA (Nager.Date & QR Server) + FALLBACK
echo "\n6. F6 API PIHAK KETIGA (Nager.Date & QR Server)\n";
list($s, $j) = panggil('GET', '/eksternal/hari-libur?tahun=2026&tanggal=2026-08-17', null, $tokenPeminjam);
cek('GET /eksternal/hari-libur -> 200, sumber Nager.Date, 17 Agu libur',
    $s === 200 && stripos($j['sumber'] ?? '', 'Nager.Date') !== false && ($j['cek_tanggal']['adalah_libur'] ?? false) === true);

list($s, $j) = panggil('GET', '/eksternal/hari-libur?tahun=2026&simulasi_gagal=1', null, $tokenPeminjam);
cek('fallback Nager.Date saat offline (simulasi_gagal=1) -> 200 fallback=true',
    $s === 200 && ($j['fallback'] ?? false) === true && count($j['data'] ?? []) > 0);

list($s, $j) = panggil('GET', '/eksternal/hari-libur?tahun=2026&simulasi_gagal=1&strict=1', null, $tokenPeminjam);
cek('strict mode saat Nager.Date gagal -> 503 rapi', $s === 503);

list($s, $j) = panggil('GET', "/peminjaman/$pjmId/qr", null, $tokenPeminjam);
cek('GET /peminjaman/{id}/qr -> 200, sumber QR Server, data URI image',
    $s === 200 && stripos($j['sumber'] ?? '', 'QR Server') !== false && strpos($j['data']['qr_image'] ?? '', 'data:image/') === 0);

list($s, $j) = panggil('GET', '/peminjaman/4/qr', null, $tokenPeminjam);
cek('kepemilikan QR: peminjam akses QR milik budi -> 403', $s === 403);

list($s, $j) = panggil('GET', "/peminjaman/$pjmId/qr?simulasi_gagal=1", null, $tokenPeminjam);
cek('fallback QR saat offline -> 200 fallback=true', $s === 200 && ($j['fallback'] ?? false) === true);

// Kembalikan & bersihkan data uji
list($s, $j) = panggil('PATCH', "/peminjaman/$pjmId/status", ['status' => 'dikembalikan'], $tokenLaboran);
cek('laboran tandai dikembalikan -> 200', $s === 200 && ($j['data']['status'] ?? '') === 'dikembalikan');

list($s, $j) = panggil('GET', "/alat/$alatId", null, $tokenLaboran);
cek('stok alat otomatis kembali 3 (12 -> 15)', $s === 200 && ($j['data']['jumlah'] ?? 0) === 15);

list($s, $j) = panggil('DELETE', "/peminjaman/$pjmId", null, $tokenAdmin);
cek('admin hapus peminjaman uji -> 200', $s === 200);

list($s, $j) = panggil('DELETE', "/alat/$alatId", null, $tokenAdmin);
cek('admin hapus alat uji -> 200', $s === 200);

// 7. F3 RATE LIMIT LOGIN
echo "\n7. RATE LIMIT LOGIN\n";
$attacker = 'brute' . rand(1000, 9999);
$ke429 = 0;
for ($i = 1; $i <= 7; $i++) {
    list($s, $j) = panggil('POST', '/auth/login', ['username' => $attacker, 'password' => 'salah']);
    if ($s === 429) { $ke429 = $i; break; }
}
cek('percobaan login gagal ke-6 -> 429 + Retry-After', $ke429 === 6 && stripos($headerTerakhir, 'Retry-After') !== false);

// 8. F5 LOGGING & F7 DOCS
echo "\n8. F5 LOGGING (/logs) & F7 DOKUMENTASI (/docs)\n";
list($s, $j) = panggil('GET', '/logs', null, $tokenLaboran);
cek('laboran GET /logs -> 403', $s === 403);

list($s, $j) = panggil('GET', '/logs?page=1&limit=10&method=EXTERNAL', null, $tokenAdmin);
cek('admin GET /logs?method=EXTERNAL -> 200 + log API luar + durasi_ms',
    $s === 200 && isset($j['meta']['total']) && count($j['data'] ?? []) >= 1 && isset($j['data'][0]['durasi_ms']));

list($s, $j, $raw) = panggil('GET', '/docs');
cek('GET /docs (Swagger UI) -> 200', $s === 200 && stripos($raw, 'swagger-ui') !== false);

list($s, $j, $raw) = panggil('GET', '/docs/openapi.yaml');
cek('GET /docs/openapi.yaml -> 200 (OpenAPI 3)', $s === 200 && strpos($raw, 'openapi: 3.0.3') !== false);

echo "\n==================================================\n";
echo "HASIL AKHIR: $lulus dari " . ($lulus + $gagal) . " pengujian LULUS\n";
echo "==================================================\n";
exit($gagal ? 1 : 0);
