<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/icones.php';

if (!empty($_SESSION['usuario_id'])) {
    redirecionar('index.php');
}

$erro = '';
$usuario = '';
$flashLogin = flash();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $usuario = strtolower(trim((string) ($_POST['usuario'] ?? '')));
    $senha = (string) ($_POST['senha'] ?? '');

    if ($usuario === '' || $senha === '') {
        $erro = 'Preencha usuário e senha.';
    } else {
        $auth = auth_db();
        $stmt = $auth->prepare('sELECT * FROM usuarios WHERE usuario = ?');
        $stmt->execute([$usuario]);
        $registro = $stmt->fetch();

        if ($registro && password_verify($senha, $registro['senha_hash'])) {
            if ((int) ($registro['bloqueado'] ?? 0) === 1) {
                usleep(400000);
                $erro = 'Conta bloqueada. Fale com o administrador.';
            } else {
                session_regenerate_id(true);
                $_SESSION['usuario_id'] = (int) $registro['id'];
                $_SESSION['usuario_nome'] = $registro['usuario'];
                $_SESSION['credencial_versao'] = (int) ($registro['credencial_versao'] ?? 0);
                try {
                    $stmt = $auth->prepare('UPDATE usuarios SET ultimo_acesso = ? WHERE id = ?');
                    $stmt->execute([date('Y-m-d H:i:s'), (int) $registro['id']]);
                } catch (Throwable $ex) {
                }

                if ((int) ($registro['is_admin'] ?? 0) === 1) {
                    redirecionar('admin.php');
                }

                $destino = (string) ($_GET['next'] ?? 'index.php');
                if ($destino === '' || !str_starts_with($destino, '/') || str_starts_with($destino, '//')) {
                    $destino = 'index.php';
                }
                redirecionar($destino);
            }
        } else {
            usleep(400000);
            $erro = 'Usuário ou senha inválidos.';
        }
    }
}

?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Entrar · <?= e(APP_NOME) ?></title>
    <script>
        try {
            var tema = localStorage.getItem('gastos-tema');
            if (tema === 'light' || tema === 'dark') document.documentElement.dataset.theme = tema;
        } catch (e) {}
    </script>
    <link rel="stylesheet" href="style.css?v=<?= e(APP_VERSAO) ?>">
</head>
<body class="login-pagina">
    <main class="login-card">
        <div class="login-logo">
            <span class="logo-marca">G$</span>
            <h1><?= e(APP_NOME) ?></h1>
            <p><?= e(APP_SUBTITULO) ?></p>
        </div>

        <?php if ($erro !== ''): ?>
            <div class="flash flash-erro" style="margin-bottom:18px">
                <?= icone('alerta', 18) ?>
                <span><?= e($erro) ?></span>
            </div>
        <?php endif; ?>
        <?php if (is_array($flashLogin)): ?>
            <div class="flash <?= $flashLogin['tipo'] === 'erro' ? 'flash-erro' : '' ?>" style="margin-bottom:18px" data-flash>
                <?= icone($flashLogin['tipo'] === 'erro' ? 'alerta' : 'check', 18) ?>
                <span><?= e($flashLogin['mensagem']) ?></span>
            </div>
        <?php endif; ?>

        <form method="post" class="form-grid" autocomplete="on">
            <?= csrf_campo() ?>
            <div class="campo">
                <label for="usuario">Usuário</label>
                <input type="text" id="usuario" name="usuario" value="<?= e($usuario) ?>" autocomplete="username" required autofocus>
            </div>
            <div class="campo">
                <label for="senha">senha</label>
                <input type="password" id="senha" name="senha" autocomplete="current-password" required>
            </div>
            <button class="btn btn-primario" type="submit">Entrar</button>
        </form>

        <p class="login-dica">Ainda não tem conta? <a href="registrar.php">Criar conta</a>.<br><a href="esqueci.php">Esqueci a senha</a>.<br>Seus lançamentos ficam separados dos outros usuários.<br><strong>CONTAS NÃO ACESSADAS EM 30 DIAS SERÃO APAGADAS PERMANENTEMENTE.</strong></p>
    </main>

    <script>
        document.querySelectorAll('[data-flash]').forEach(function (el) {
            setTimeout(function () { el.classList.add('saindo'); }, 6500);
        });
    </script>
</body>
</html>
