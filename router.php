<?php
$base = __DIR__;
$path = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
$file = $base . '/' . $path;

if ($path === '' || $path === '/') {
    $file = $base . '/index.php';
}

$blockedDirs = ['php', 'ferramentas', 'lib', 'dados', 'deploy', '.git', '.opencode'];
$blockedFiles = ['config.php', 'header.php', 'footer.php', 'roteador.php', 'server-router.php', 'gastos-router.php', 'gastos_router.php', 'abrir-gastos.bat', 'abrir-gastos.vbs', 'iniciar.bat', 'iniciar.vbs', 'parar.vbs'];
$blockedExt = ['db', 'sqlite', 'sqlite3', 'log', 'pdf', 'ini', 'bat', 'vbs', 'md', 'bak', 'tmp'];

$parts = array_values(array_filter(explode('/', $path), static fn($p) => $p !== ''));
$bloqueado = false;
if (($parts[0] ?? '') !== '' && in_array($parts[0], $blockedDirs, true)) {
    $bloqueado = true;
}
if (($parts[0] ?? '') !== '' && in_array($parts[0], $blockedFiles, true)) {
    $bloqueado = true;
}
if (($parts[0] ?? '') !== '') {
    $ext = strtolower(pathinfo($parts[0], PATHINFO_EXTENSION));
    if (in_array($ext, $blockedExt, true)) {
        $bloqueado = true;
    }
}

if ($bloqueado) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>404</title></head><body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#0f1220;color:#eef2ff;font-family:system-ui,sans-serif;"><main style="text-align:center;padding:24px;"><h1>404</h1><p>Esta página não está disponível.</p></main></body></html>';
    exit;
}

// Serve static files (CSS, JS, images, fonts)
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$mimeTypes = [
    'css' => 'text/css; charset=utf-8',
    'js' => 'application/javascript; charset=utf-8',
    'mjs' => 'application/javascript; charset=utf-8',
    'wasm' => 'application/wasm',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif' => 'image/gif',
    'svg' => 'image/svg+xml',
    'ico' => 'image/x-icon',
    'woff' => 'font/woff',
    'woff2' => 'font/woff2',
    'ttf' => 'font/ttf',
    'eot' => 'application/vnd.ms-fontobject',
];

if (file_exists($file) && is_file($file) && isset($mimeTypes[$ext])) {
    header('Content-Type: ' . $mimeTypes[$ext]);
    header('Cache-Control: public, max-age=3600');
    readfile($file);
    return true;
}

// PHP files
if (substr($file, -4) !== '.php') {
    $file = $base . '/' . $path . '.php';
}

if (!file_exists($file) || !is_file($file) || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>404</title></head><body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#0f1220;color:#eef2ff;font-family:system-ui,sans-serif;"><main style="text-align:center;padding:24px;"><h1>404</h1><p>Esta página não está disponível.</p></main></body></html>';
    exit;
}

include $file;
return true;
