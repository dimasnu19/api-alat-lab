<?php
// =====================================================================
// koneksi.php  --  Koneksi database PDO & pengaturan dari file .env
// Tidak ada rahasia JWT atau password database yang ditulis langsung di kode.
// =====================================================================

require_once __DIR__ . '/env.php';

$timezone = env_get('APP_TIMEZONE', 'Asia/Jakarta');
if ($timezone) {
    date_default_timezone_set($timezone);
}

// Pengaturan database dari .env
$host    = env_get('DB_HOST', '127.0.0.1');
$port    = env_get('DB_PORT', '3306');
$user    = env_get('DB_USER', 'root');
$pass    = env_get('DB_PASS', '');
$nama_db = env_get('DB_NAME', 'alat_lab_db');

// Pengaturan JWT dari .env (masa berlaku maksimal 3600 detik / 1 jam)
$jwt_secret  = env_get('JWT_SECRET', '');
$jwt_berlaku = (int)env_get('JWT_EXPIRE', 3600);
if ($jwt_berlaku <= 0 || $jwt_berlaku > 3600) {
    $jwt_berlaku = 3600;
}

// Rate limit per menit
$batas_login = max(1, (int)env_get('RATE_LIMIT_LOGIN', 5));
$batas_umum  = max(10, (int)env_get('RATE_LIMIT_GENERAL', 120));

// Konfigurasi API pihak ketiga dari .env (timeout wajib <= 5 detik)
$nager_api_url    = rtrim((string)env_get('NAGER_API_URL', 'https://date.nager.at/api/v3/PublicHolidays'), '/');
$qrserver_api_url = (string)env_get('QRSERVER_API_URL', 'https://api.qrserver.com/v1/create-qr-code/');
$external_timeout = (int)env_get('EXTERNAL_API_TIMEOUT', 5);
if ($external_timeout <= 0 || $external_timeout > 5) {
    $external_timeout = 5;
}
$external_api_key = (string)env_get('EXTERNAL_API_KEY', '');

if ($jwt_secret === '') {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => 'error',
        'pesan'  => 'Konfigurasi JWT_SECRET di file .env belum diatur'
    ]);
    exit;
}

try {
    $dsn = "mysql:host=$host;port=$port;dbname=$nama_db;charset=utf8mb4";
    $db  = new PDO($dsn, $user, $pass);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false); // prepared statement asli
} catch (PDOException $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => 'error',
        'pesan'  => 'Tidak bisa terhubung ke database'
    ]);
    exit;
}
