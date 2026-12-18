<?php
require_once __DIR__ . '/config.php';
require_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirecionar('configuracoes.php');
}
csrf_verificar();
$usuarioAtual = usuario_logado();
if (!$usuarioAtual || !password_verify((string) ($_POST['senha_atual'] ?? ''), (string) $usuarioAtual['senha_hash'])) {
    flash('Informe a senha atual para baixar o backup.', 'erro');
    redirecionar('configuracoes.php');
}

$conta = preg_replace('/[^a-z0-9._-]+/', '-', strtolower((string) ($_SESSION['usuario_nome'] ?? 'usuario')));
$nome = 'gastos-backup-' . $conta . '-' . date('Y-m-d-Hi') . '.db';
$temporario = tempnam(sys_get_temp_dir(), 'gastos_bkp_');
if ($temporario === false) {
    http_response_code(500);
    exit('Não foi possível criar o arquivo temporário.');
}
@unlink($temporario);

$gerado = false;
try {
    $stmt = db()->prepare('VACUUM INTO ?');
    $stmt->execute([$temporario]);
    $gerado = is_file($temporario) && filesize($temporario) > 0;
} catch (Throwable $ex) {
    $gerado = false;
}

if (!$gerado) {
    $gerado = @copy(db_path(), $temporario);
}

if (!$gerado || !is_file($temporario)) {
    http_response_code(500);
    exit('Não foi possível gerar o backup do banco.');
}

header('Content-Type: application/x-sqlite3');
header('Content-Disposition: attachment; filename="' . $nome . '"');
header('Content-Length: ' . filesize($temporario));
header('Cache-Control: no-store');
header('Pragma: no-cache');

readfile($temporario);
@unlink($temporario);
exit;
