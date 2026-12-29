<?php
// router.php -- Digunakan saat menjalankan server bawaan PHP ("php -S") tanpa Apache.
// Jalankan dari folder server:  php -S localhost:8000 router.php
//   API        -> http://localhost:8000/...
//   Swagger UI -> http://localhost:8000/docs

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
if ($uri === '/docs/openapi.yaml') {
    header('Content-Type: application/yaml; charset=utf-8');
    readfile(dirname(__DIR__) . '/docs/openapi.yaml');
    return true;
}
if ($uri === '/docs' || $uri === '/docs/') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(dirname(__DIR__) . '/docs/index.html');
    return true;
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
require __DIR__ . '/index.php';
