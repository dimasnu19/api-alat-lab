<?php
// =====================================================================
// jwt.php  --  Membuat dan memeriksa JSON Web Token (JWT) HS256
//
// Struktur JWT:  HEADER . PAYLOAD . SIGNATURE
//   HEADER    = {"alg":"HS256","typ":"JWT"}
//   PAYLOAD   = {"sub":1,"username":"admin","role":"admin","iat":...,"exp":...}
//   SIGNATURE = HMAC-SHA256(header.payload, JWT_SECRET)
// =====================================================================

function base64url_encode($teks)
{
    return rtrim(strtr(base64_encode($teks), '+/', '-_'), '=');
}

function base64url_decode($teks)
{
    $sisa = strlen($teks) % 4;
    if ($sisa > 0) {
        $teks .= str_repeat('=', 4 - $sisa);
    }
    return base64_decode(strtr($teks, '-_', '+/'));
}

// Membuat JWT dengan klaim wajib: sub, username, role, iat, exp
function buat_token($payload, $rahasia, $detik)
{
    $sekarang = time();
    $payload['iat'] = $sekarang;
    $payload['exp'] = $sekarang + $detik;

    $header = base64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $isi    = base64url_encode(json_encode($payload));

    $tanda_tangan = base64url_encode(hash_hmac('sha256', "$header.$isi", $rahasia, true));

    return "$header.$isi.$tanda_tangan";
}

// Memverifikasi tanda tangan HS256 dan masa berlaku (exp) token
function cek_token($token, $rahasia)
{
    $bagian = explode('.', $token);
    if (count($bagian) !== 3) {
        return null;
    }
    list($header, $isi, $tanda_tangan) = $bagian;

    // Verifikasi header alg wajib HS256 (mencegah serangan alg: none)
    $headerData = json_decode(base64url_decode($header), true);
    if (!is_array($headerData) || ($headerData['alg'] ?? '') !== 'HS256') {
        return null;
    }

    // Verifikasi tanda tangan digital secara timing-safe
    $seharusnya = base64url_encode(hash_hmac('sha256', "$header.$isi", $rahasia, true));
    if (!hash_equals($seharusnya, $tanda_tangan)) {
        return null;
    }

    // Buka payload
    $payload = json_decode(base64url_decode($isi), true);
    if (!is_array($payload)) {
        return null;
    }

    // Pastikan klaim wajib ada dan token belum kedaluwarsa
    if (!isset($payload['sub'], $payload['username'], $payload['role'], $payload['iat'], $payload['exp'])) {
        return null;
    }
    if (!is_numeric($payload['exp']) || (int)$payload['exp'] <= time()) {
        return null;
    }

    return $payload;
}
