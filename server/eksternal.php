<?php
// =====================================================================
// eksternal.php  --  Integrasi API Pihak Ketiga dari Server (PHP cURL)
//   1. Nager.Date Public Holidays API (https://date.nager.at)
//   2. QR Server API (https://goqr.me/api/)
//
// Fitur wajib F6:
//   - Dipanggil dari server via cURL (bukan dari browser)
//   - Timeout <= 5 detik
//   - Hasil diolah/disaring sebelum dikirim ke client
//   - Penanganan gagal: cache database / fallback cadangan rapi atau 503
//   - Setiap panggilan dicatat di tabel log_api (berhasil/gagal)
//   - Sumber dicantumkan di respons dan README
// =====================================================================

function simpan_cache_eksternal($kunci, $sumber, $payload)
{
    global $db;
    try {
        $stmt = $db->prepare("INSERT INTO cache_eksternal (kunci, sumber, payload, diperbarui)
                              VALUES (?, ?, ?, ?)
                              ON DUPLICATE KEY UPDATE sumber = VALUES(sumber), payload = VALUES(payload), diperbarui = VALUES(diperbarui)");
        $stmt->execute([$kunci, $sumber, $payload, date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
        // Cache bersifat opsional; jangan hentikan proses
    }
}

function baca_cache_eksternal($kunci)
{
    global $db;
    try {
        $stmt = $db->prepare("SELECT sumber, payload, diperbarui FROM cache_eksternal WHERE kunci = ?");
        $stmt->execute([$kunci]);
        return $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function nama_hari_id($tanggal)
{
    $hari = [
        'Sunday'    => 'Minggu',
        'Monday'    => 'Senin',
        'Tuesday'   => 'Selasa',
        'Wednesday' => 'Rabu',
        'Thursday'  => 'Kamis',
        'Friday'    => 'Jumat',
        'Saturday'  => 'Sabtu'
    ];
    $ts = strtotime($tanggal);
    return $ts ? ($hari[date('l', $ts)] ?? '') : '';
}

// Helper cURL terpusat dengan timeout <= 5 detik & pencatatan log otomatis
function curl_eksternal($url, $simulasi_gagal = false)
{
    global $external_timeout, $external_api_key;

    $mulai = microtime(true);

    if ($simulasi_gagal) {
        $durasi = (int)round((microtime(true) - $mulai) * 1000);
        catat_log_eksternal($url, 503, $durasi, 'Simulasi gangguan layanan API pihak ketiga');
        return ['ok' => false, 'http_code' => 503, 'body' => null, 'error' => 'Simulasi layanan eksternal tidak dapat dihubungi', 'durasi_ms' => $durasi];
    }

    if (!function_exists('curl_init')) {
        $durasi = (int)round((microtime(true) - $mulai) * 1000);
        catat_log_eksternal($url, 503, $durasi, 'Ekstensi PHP cURL tidak aktif');
        return ['ok' => false, 'http_code' => 503, 'body' => null, 'error' => 'Ekstensi cURL tidak tersedia di server', 'durasi_ms' => $durasi];
    }

    $headers = [
        'Accept: application/json, image/png, */*',
        'User-Agent: SiLab-API/1.0 (NIM-23670044)'
    ];
    if ($external_api_key !== '') {
        $headers[] = 'X-API-Key: ' . $external_api_key;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_CONNECTTIMEOUT => min(3, $external_timeout),
        CURLOPT_TIMEOUT        => $external_timeout,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_SSL_VERIFYPEER => true
    ]);

    $body   = curl_exec($ch);
    $errno  = curl_errno($ch);
    $err    = curl_error($ch);
    $code   = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ctype  = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    $durasi = (int)max(0, round((microtime(true) - $mulai) * 1000));

    if ($errno !== 0 || $body === false || $code < 200 || $code >= 300) {
        $pesan = $errno !== 0 ? "cURL error ($errno): $err" : "HTTP status $code dari layanan luar";
        catat_log_eksternal($url, $code ?: 503, $durasi, "Gagal memanggil API eksternal: $pesan");
        return ['ok' => false, 'http_code' => $code ?: 503, 'body' => null, 'content_type' => $ctype, 'error' => $pesan, 'durasi_ms' => $durasi];
    }

    catat_log_eksternal($url, $code, $durasi, 'Berhasil memanggil API eksternal');
    return ['ok' => true, 'http_code' => $code, 'body' => $body, 'content_type' => $ctype, 'error' => null, 'durasi_ms' => $durasi];
}

// Data cadangan hari libur nasional Indonesia jika Nager.Date & cache tidak tersedia
function data_cadangan_hari_libur($tahun)
{
    $daftar = [
        ["$tahun-01-01", "Tahun Baru Masehi",             "New Year's Day"],
        ["$tahun-05-01", "Hari Buruh Internasional",      "International Workers' Day"],
        ["$tahun-06-01", "Hari Lahir Pancasila",          "Pancasila Day"],
        ["$tahun-08-17", "Hari Kemerdekaan RI",           "Indonesian Independence Day"],
        ["$tahun-12-25", "Hari Raya Natal",               "Christmas Day"],
    ];
    $hasil = [];
    foreach ($daftar as $item) {
        $hasil[] = [
            'tanggal'            => $item[0],
            'hari'               => nama_hari_id($item[0]),
            'nama_lokal'         => $item[1],
            'nama_internasional' => $item[2],
            'nasional'           => true
        ];
    }
    return $hasil;
}

// =====================================================================
// 1. Nager.Date Public Holidays API (GET /eksternal/hari-libur)
// =====================================================================
function ambil_hari_libur_indonesia($tahun, $tanggal_cek = '', $simulasi_gagal = false, $strict = false)
{
    global $nager_api_url;

    $sumberNama = 'Nager.Date Public Holidays API (https://date.nager.at)';
    $url        = "$nager_api_url/$tahun/ID";
    $kunciCache = "nager_holidays_ID_$tahun";

    $res = curl_eksternal($url, $simulasi_gagal);

    $daftarLibur = null;
    $mode        = 'live';
    $fallback    = false;
    $catatan     = 'Data langsung diambil dari layanan Nager.Date.';
    $diperbarui  = date('Y-m-d H:i:s');

    if ($res['ok']) {
        $json = json_decode($res['body'], true);
        if (is_array($json)) {
            $daftarLibur = [];
            foreach ($json as $row) {
                if (empty($row['date'])) continue;
                $daftarLibur[] = [
                    'tanggal'            => $row['date'],
                    'hari'               => nama_hari_id($row['date']),
                    'nama_lokal'         => $row['localName'] ?? ($row['name'] ?? '-'),
                    'nama_internasional' => $row['name'] ?? '-',
                    'nasional'           => (bool)($row['global'] ?? true)
                ];
            }
            simpan_cache_eksternal($kunciCache, $sumberNama, json_encode($daftarLibur));
        }
    }

    if ($daftarLibur === null) {
        if ($strict) {
            return [
                'http_status' => 503,
                'response'    => [
                    'status'  => 'error',
                    'pesan'   => 'Layanan Nager.Date sedang tidak dapat dihubungi. Silakan coba lagi nanti.',
                    'sumber'  => $sumberNama,
                    'detail'  => $res['error']
                ]
            ];
        }

        // Coba fallback ke cache database
        $cache = baca_cache_eksternal($kunciCache);
        if ($cache) {
            $decoded = json_decode($cache['payload'], true);
            if (is_array($decoded)) {
                $daftarLibur = $decoded;
                $mode        = 'cache';
                $fallback    = true;
                $diperbarui  = $cache['diperbarui'];
                $catatan     = 'Layanan Nager.Date sedang tidak dapat dihubungi; menampilkan data cadangan dari cache server.';
            }
        }
    }

    // Jika cache juga belum ada, gunakan data cadangan bawaan server
    if ($daftarLibur === null) {
        $daftarLibur = data_cadangan_hari_libur($tahun);
        $mode        = 'fallback_statis';
        $fallback    = true;
        $catatan     = 'Layanan Nager.Date sedang tidak dapat dihubungi dan cache kosong; menampilkan daftar hari libur tetap nasional Indonesia sebagai cadangan.';
    }

    // Cek status tanggal tertentu bila parameter ?tanggal=YYYY-MM-DD diberikan
    $cekTanggal = null;
    if ($tanggal_cek !== '') {
        $hariNama    = nama_hari_id($tanggal_cek);
        $akhirPekan  = in_array($hariNama, ['Sabtu', 'Minggu'], true);
        $infoLibur   = null;
        foreach ($daftarLibur as $h) {
            if ($h['tanggal'] === $tanggal_cek) {
                $infoLibur = $h;
                break;
            }
        }
        $libur = ($infoLibur !== null) || $akhirPekan;
        $alasan = $infoLibur
            ? 'Hari libur nasional: ' . $infoLibur['nama_lokal']
            : ($akhirPekan ? "Akhir pekan ($hariNama) — laboratorium tutup" : 'Hari kerja — laboratorium beroperasi');

        $cekTanggal = [
            'tanggal'      => $tanggal_cek,
            'hari'         => $hariNama,
            'adalah_libur' => $libur,
            'akhir_pekan'  => $akhirPekan,
            'info_libur'   => $infoLibur,
            'keterangan'   => $alasan
        ];
    }

    return [
        'http_status' => 200,
        'response'    => [
            'status'      => 'sukses',
            'pesan'       => $fallback ? 'Berhasil memuat hari libur (mode cadangan)' : 'Berhasil memuat hari libur nasional Indonesia',
            'sumber'      => $sumberNama,
            'mode'        => $mode,
            'fallback'    => $fallback,
            'catatan'     => $catatan,
            'diperbarui'  => $diperbarui,
            'tahun'       => $tahun,
            'total'       => count($daftarLibur),
            'cek_tanggal' => $cekTanggal,
            'data'        => $daftarLibur
        ]
    ];
}

// Membuat SVG cadangan di server jika QR Server tidak dapat dihubungi
function buat_svg_cadangan_qr($peminjaman)
{
    $kode   = htmlspecialchars($peminjaman['kode_peminjaman'], ENT_QUOTES, 'UTF-8');
    $alat   = htmlspecialchars(substr($peminjaman['kode_alat'] . ' - ' . $peminjaman['nama_alat'], 0, 32), ENT_QUOTES, 'UTF-8');
    $user   = htmlspecialchars($peminjaman['peminjam_username'], ENT_QUOTES, 'UTF-8');
    $status = htmlspecialchars(strtoupper($peminjaman['status']), ENT_QUOTES, 'UTF-8');

    $svg = <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="240" height="240" viewBox="0 0 240 240">
  <rect width="240" height="240" rx="14" fill="#f3f7f6" stroke="#0f766e" stroke-width="3"/>
  <rect x="16" y="16" width="208" height="34" rx="8" fill="#0e2a2f"/>
  <text x="120" y="38" text-anchor="middle" font-family="monospace" font-size="13" font-weight="bold" fill="#f2a900">SILAB TICKET FALLBACK</text>
  <text x="120" y="88" text-anchor="middle" font-family="monospace" font-size="14" font-weight="bold" fill="#0e2a2f">{$kode}</text>
  <text x="120" y="114" text-anchor="middle" font-family="sans-serif" font-size="11" fill="#5b706f">{$alat}</text>
  <text x="120" y="138" text-anchor="middle" font-family="sans-serif" font-size="12" fill="#0e2a2f">Peminjam: {$user}</text>
  <rect x="48" y="156" width="144" height="28" rx="14" fill="#d8f3ec"/>
  <text x="120" y="175" text-anchor="middle" font-family="sans-serif" font-size="12" font-weight="bold" fill="#0f766e">{$status}</text>
  <text x="120" y="214" text-anchor="middle" font-family="sans-serif" font-size="10" fill="#8e1b1b">QR Server offline (mode cadangan)</text>
</svg>
SVG;
    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}

// =====================================================================
// 2. QR Server API (GET /peminjaman/{id}/qr)
// =====================================================================
function ambil_qr_peminjaman($peminjaman, $simulasi_gagal = false, $strict = false)
{
    global $qrserver_api_url;

    $sumberNama = 'QR Server API (https://goqr.me/api/)';
    $teksQr     = implode('|', [
        'SILAB',
        $peminjaman['kode_peminjaman'],
        $peminjaman['kode_alat'],
        $peminjaman['peminjam_username'],
        'QTY:' . $peminjaman['jumlah'],
        $peminjaman['tanggal_pinjam'] . '..' . $peminjaman['tanggal_kembali'],
        strtoupper($peminjaman['status'])
    ]);

    $url = $qrserver_api_url . '?size=240x240&margin=10&format=png&data=' . rawurlencode($teksQr);
    $kunciCache = 'qr_peminjaman_' . $peminjaman['id'] . '_' . md5($teksQr);

    $res = curl_eksternal($url, $simulasi_gagal);

    $dataUri    = null;
    $mode       = 'live';
    $fallback   = false;
    $catatan    = 'Gambar kode QR dihasilkan oleh server melalui QR Server API.';
    $diperbarui = date('Y-m-d H:i:s');

    if ($res['ok'] && !empty($res['body']) && strpos($res['content_type'], 'image/') !== false) {
        $dataUri = 'data:image/png;base64,' . base64_encode($res['body']);
        simpan_cache_eksternal($kunciCache, $sumberNama, $dataUri);
    }

    if ($dataUri === null) {
        if ($strict) {
            return [
                'http_status' => 503,
                'response'    => [
                    'status' => 'error',
                    'pesan'  => 'Layanan QR Server sedang tidak dapat dihubungi. Silakan coba lagi nanti.',
                    'sumber' => $sumberNama,
                    'detail' => $res['error']
                ]
            ];
        }

        // Coba ambil dari cache database
        $cache = baca_cache_eksternal($kunciCache);
        if ($cache && !empty($cache['payload'])) {
            $dataUri    = $cache['payload'];
            $mode       = 'cache';
            $fallback   = true;
            $diperbarui = $cache['diperbarui'];
            $catatan    = 'QR Server sedang tidak dapat dihubungi; menampilkan gambar QR dari cache server.';
        } else {
            // Gunakan kartu tiket SVG cadangan buatan server
            $dataUri  = buat_svg_cadangan_qr($peminjaman);
            $mode     = 'fallback_svg';
            $fallback = true;
            $catatan  = 'QR Server sedang tidak dapat dihubungi; menampilkan kartu tiket cadangan dari server agar bukti peminjaman tetap dapat ditunjukkan.';
        }
    }

    return [
        'http_status' => 200,
        'response'    => [
            'status'     => 'sukses',
            'pesan'      => $fallback ? 'Bukti QR dibuat dalam mode cadangan' : 'Kode QR bukti peminjaman berhasil dibuat',
            'sumber'     => $sumberNama,
            'mode'       => $mode,
            'fallback'   => $fallback,
            'catatan'    => $catatan,
            'diperbarui' => $diperbarui,
            'data'       => [
                'peminjaman_id'   => $peminjaman['id'],
                'kode_peminjaman' => $peminjaman['kode_peminjaman'],
                'kode_alat'       => $peminjaman['kode_alat'],
                'nama_alat'       => $peminjaman['nama_alat'],
                'peminjam'        => $peminjaman['peminjam_nama'] . ' (' . $peminjaman['peminjam_username'] . ')',
                'status'          => $peminjaman['status'],
                'isi_qr'          => $teksQr,
                'qr_image'        => $dataUri
            ]
        ]
    ];
}
