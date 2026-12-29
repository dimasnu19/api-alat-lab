<?php
// =====================================================================
// fungsi.php  --  Fungsi bantu: logging (durasi ms & eksternal), respons JSON,
//                 autentikasi JWT, otorisasi role, paginasi, sorting, rate limit
// =====================================================================

const DAFTAR_ROLE = ['admin', 'laboran', 'peminjam'];

$username_log = null;
$waktu_mulai  = microtime(true);

// Bersihkan path dari query string sensitif jika ada, pastikan token/password tidak tercatat
function path_aman_log()
{
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($uri, PHP_URL_PATH) ?: '/';
    $query = parse_url($uri, PHP_URL_QUERY);
    if ($query) {
        parse_str($query, $params);
        unset($params['token'], $params['password'], $params['api_key'], $params['key']);
        if (!empty($params)) {
            $path .= '?' . http_build_query($params);
        }
    }
    return substr($path, 0, 255);
}

function ip_client()
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), 0, 45);
}

// Catat setiap request ke tabel log_api (waktu, method, path, status, IP, username, durasi_ms, pesan)
function catat_log($status, $pesan = '')
{
    global $db, $username_log, $waktu_mulai;

    try {
        $waktu     = date('Y-m-d H:i:s');
        $method    = substr((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), 0, 12);
        $path      = path_aman_log();
        $ip        = ip_client();
        $durasi_ms = (int)max(0, round((microtime(true) - $waktu_mulai) * 1000));
        $pesan     = substr((string)$pesan, 0, 255);

        $sql  = "INSERT INTO log_api (waktu, method, path, status, ip, username, durasi_ms, pesan)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $db->prepare($sql);
        $stmt->execute([$waktu, $method, $path, (int)$status, $ip, $username_log, $durasi_ms, $pesan]);
    } catch (Throwable $e) {
        // Jangan menggagalkan respons jika pencatatan log bermasalah
    }
}

// Catat panggilan server ke API pihak ketiga (F5 & F6)
function catat_log_eksternal($url, $status, $durasi_ms, $pesan = '')
{
    global $db, $username_log;

    try {
        // Buang query sensitif (mis. key) sebelum dicatat
        $bagian = parse_url($url);
        $urlBersih = ($bagian['scheme'] ?? 'https') . '://' . ($bagian['host'] ?? '') . ($bagian['path'] ?? '');

        $sql  = "INSERT INTO log_api (waktu, method, path, status, ip, username, durasi_ms, pesan)
                 VALUES (?, 'EXTERNAL', ?, ?, ?, ?, ?, ?)";
        $stmt = $db->prepare($sql);
        $stmt->execute([
            date('Y-m-d H:i:s'),
            substr($urlBersih, 0, 255),
            (int)$status,
            ip_client(),
            $username_log,
            (int)max(0, $durasi_ms),
            substr((string)$pesan, 0, 255)
        ]);
    } catch (Throwable $e) {
        // Abaikan error log eksternal
    }
}

// Kirim jawaban JSON, catat log, lalu berhenti
function kirim($data, $status = 200)
{
    $pesan = isset($data['pesan']) ? (string)$data['pesan'] : 'OK';
    catat_log($status, $pesan);

    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Membaca Bearer token dari header Authorization
function ambil_token()
{
    $header = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $header = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $header = $v;
                break;
            }
        }
    }

    if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $cocok)) {
        return $cocok[1];
    }
    return null;
}

// AUTENTIKASI: verifikasi JWT, isi $username_log, kembalikan payload
function wajib_login()
{
    global $jwt_secret, $username_log;

    $token   = ambil_token();
    $payload = $token ? cek_token($token, $jwt_secret) : null;

    if (!$payload) {
        header('WWW-Authenticate: Bearer');
        kirim(['status' => 'error', 'pesan' => 'Token tidak ada, tidak valid, atau sudah kedaluwarsa'], 401);
    }

    $username_log = $payload['username'];
    return $payload;
}

// OTORISASI: cek apakah role pengguna masuk daftar role yang diizinkan
function wajib_role($pengguna, array $roles_diizinkan)
{
    if (!in_array($pengguna['role'], $roles_diizinkan, true)) {
        $daftar = implode(' atau ', $roles_diizinkan);
        kirim(['status' => 'error', 'pesan' => "Akses ditolak: endpoint ini hanya untuk role $daftar"], 403);
    }
}

function wajib_admin($pengguna)
{
    wajib_role($pengguna, ['admin']);
}

function wajib_pengelola($pengguna)
{
    wajib_role($pengguna, ['admin', 'laboran']);
}

// Rate limit umum per IP dalam 1 menit terakhir
function batasi_request()
{
    global $db, $batas_umum;

    $semenit_lalu = date('Y-m-d H:i:s', time() - 60);
    $stmt = $db->prepare("SELECT COUNT(*) FROM log_api WHERE ip = ? AND method <> 'EXTERNAL' AND waktu >= ?");
    $stmt->execute([ip_client(), $semenit_lalu]);
    $jumlah = (int)$stmt->fetchColumn();

    if ($jumlah >= $batas_umum) {
        header('Retry-After: 60');
        kirim(['status' => 'error', 'pesan' => 'Terlalu banyak request. Coba lagi 1 menit lagi'], 429);
    }
}

// Rate limit khusus login gagal per IP + username dalam 1 menit terakhir
function cek_batas_login($username)
{
    global $db, $batas_login;

    $semenit_lalu = date('Y-m-d H:i:s', time() - 60);
    $stmt = $db->prepare("SELECT COUNT(*) FROM log_api
                          WHERE ip = ? AND username = ? AND status = 401 AND waktu >= ?
                            AND (path LIKE '%/auth/login%' OR path LIKE '%/login%')");
    $stmt->execute([ip_client(), $username, $semenit_lalu]);

    if ((int)$stmt->fetchColumn() >= $batas_login) {
        header('Retry-After: 60');
        kirim(['status' => 'error', 'pesan' => 'Terlalu banyak percobaan login. Coba lagi 1 menit lagi'], 429);
    }
}

// Membaca query parameter string secara aman
function param($nama)
{
    return (isset($_GET[$nama]) && is_string($_GET[$nama])) ? trim($_GET[$nama]) : '';
}

// Membaca parameter paginasi ?page=&limit=
function ambil_paginasi($default_limit = 10, $max_limit = 100)
{
    $page_raw  = param('page');
    $limit_raw = param('limit');

    $page = ($page_raw !== '' && ctype_digit($page_raw) && (int)$page_raw >= 1) ? (int)$page_raw : 1;
    $limit = ($limit_raw !== '' && ctype_digit($limit_raw) && (int)$limit_raw >= 1) ? (int)$limit_raw : $default_limit;
    if ($limit > $max_limit) {
        $limit = $max_limit;
    }
    $offset = ($page - 1) * $limit;

    return [$page, $limit, $offset];
}

function buat_meta($page, $limit, $total)
{
    $total = (int)$total;
    return [
        'page'        => $page,
        'limit'       => $limit,
        'total'       => $total,
        'total_pages' => max(1, (int)ceil($total / $limit))
    ];
}

// Parsing ?sort= dengan whitelist kolom agar 100% aman dari SQL injection.
// Mendukung format: "nama_alat", "-nama_alat", "nama_alat:asc", "nama_alat:desc"
function parse_sort($nilai, array $whitelist, $default_sql)
{
    if ($nilai === '') {
        return $default_sql;
    }

    $arah  = 'ASC';
    $kolom = $nilai;

    if ($kolom[0] === '-') {
        $arah  = 'DESC';
        $kolom = substr($kolom, 1);
    } elseif (strpos($kolom, ':') !== false) {
        list($kolom, $arah_raw) = explode(':', $kolom, 2);
        $arah = (strtolower($arah_raw) === 'desc') ? 'DESC' : 'ASC';
    }

    if (isset($whitelist[$kolom])) {
        return $whitelist[$kolom] . ' ' . $arah;
    }

    return $default_sql;
}
