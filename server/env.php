<?php
// =====================================================================
// env.php  --  Membaca konfigurasi dari file .env (tanpa pustaka luar)
// Prioritas: environment OS / Docker terlebih dahulu, lalu file .env.
// =====================================================================

function muat_env($path)
{
    if (!is_file($path)) {
        return;
    }

    $baris = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($baris === false) {
        return;
    }

    foreach ($baris as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }
        $kunci = trim(substr($line, 0, $pos));
        $nilai = trim(substr($line, $pos + 1));

        // Buang tanda kutip pembungkus jika ada
        $len = strlen($nilai);
        if ($len >= 2 && (($nilai[0] === '"' && $nilai[$len - 1] === '"') || ($nilai[0] === "'" && $nilai[$len - 1] === "'"))) {
            $nilai = substr($nilai, 1, -1);
        }

        // Jangan menimpa variabel yang sudah diset oleh Docker / sistem
        if (getenv($kunci) === false && !array_key_exists($kunci, $_ENV)) {
            $_ENV[$kunci] = $nilai;
            putenv("$kunci=$nilai");
        }
    }
}

function env_get($kunci, $bawaan = null)
{
    $nilai = getenv($kunci);
    if ($nilai !== false) {
        return $nilai;
    }
    if (array_key_exists($kunci, $_ENV)) {
        return $_ENV[$kunci];
    }
    return $bawaan;
}

// Muat .env dari root proyek (atau folder server jika ada)
muat_env(dirname(__DIR__) . '/.env');
muat_env(__DIR__ . '/.env');
