<?php
$caminho = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$caminho = is_string($caminho) && $caminho !== '' ? rawurldecode($caminho) : '/';
$caminho = str_replace('\\', '/', $caminho);
$relativo = trim(ltrim($caminho, '/'));
$raiz = realpath(__DIR__);
$partes = $relativo === '' ? [] : explode('/', $relativo);

$bloqueado = false;
$diretoriosBloqueados = ['php', 'ferramentas', 'lib', 'dados', '.git', '.opencode'];
if ($partes && in_array(strtolower($partes[0]), $diretoriosBloqueados, true)) {
    $bloqueado = true;
}

$arquivosBloqueados = ['config.php', 'header.php', 'footer.php', 'roteador.php', 'abrir-gastos.bat', 'abrir-gastos.vbs', 'iniciar.bat', 'iniciar.vbs', 'parar.vbs'];
if ($partes && in_array(strtolower(end($partes)), $arquivosBloqueados, true)) {
    $bloqueado = true;
}

$extensao = strtolower(pathinfo($relativo, PATHINFO_EXTENSION));
$extensoesBloqueadas = ['db', 'sqlite', 'sqlite3', 'log', 'pdf', 'ini', 'bat', 'vbs', 'md', 'bak', 'tmp'];
if ($extensao !== '' && in_array($extensao, $extensoesBloqueadas, true)) {
    $bloqueado = true;
}

if (!$bloqueado) {
    if ($relativo === '') {
        require __DIR__ . '/index.php';
        return true;
    }

    $alvo = realpath(__DIR__ . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $partes));
    if ($alvo !== false && strpos($alvo, $raiz) === 0 && is_file($alvo)) {
        if (strtolower(pathinfo($alvo, PATHINFO_EXTENSION)) === 'php') {
            require $alvo;
            return true;
        }
        return false;
    }

    if ($extensao === '' && is_file(__DIR__ . DIRECTORY_SEPARATOR . $relativo . '.php')) {
        require __DIR__ . DIRECTORY_SEPARATOR . $relativo . '.php';
        return true;
    }
}

http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Página não encontrada</title>
<style>
    body { margin:0; min-height:100vh; display:grid; place-ites:center; background:#080c14; color:#e8eefc; font-family:system-ui, -apple-system, "segoe UI", sans-serif; }
    .caixa { text-align:center; padding:32px; }
    .codigo { font-size:90px; font-weight:800; letter-spacing:-4px; color:#1fd97f; line-height:1; }
    h1 { margin:14px 0 8px; font-size:22px; }
    p { margin:0 0 22px; color:#8fa1bd; }
    a { display:inline-block; padding:11px 22px; border-radius:10px; background:#1fd97f; color:#04150d; font-weight:700; text-decoration:none; }
    a:hover { background:#39e895; }
</style>
</head>
<body>
<div class="caixa">
    <div class="codigo">404</div>
    <h1>Essa página não existe</h1>
    <p>O endereço que você tentou abrir não foi encontrado no Gastos.</p>
    <a href="/">Voltar para o painel</a>
</div>
</body>
</html>
