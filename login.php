<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/icones.php';

if (!empty($_SESSION['usuario_id'])) {
    redirecionar('index.php');
}

$erro = '';
$usuario = '';
$flashLogin = flash();
$exigirCaptcha = !empty($_SESSION['login_exigir_captcha']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $usuario = strtolower(trim((string) ($_POST['usuario'] ?? '')));
    $senha = (string) ($_POST['senha'] ?? '');

    $ip = ip_cliente();
    $ehAdminInformado = $usuario !== '' && hash_equals(strtolower(ADMIN_USUARIO), $usuario);
    $falhas = $usuario !== '' ? login_falhas_recentes($ip, $usuario) : 0;

    if ($usuario === '' || $senha === '') {
        $erro = 'Preencha usuário e senha.';
    } elseif ($falhas >= 8 || login_falhas_ip($ip) >= 30) {
        $erro = 'Muitas tentativas de login. Aguarde alguns minutos e tente novamente.';
        $exigirCaptcha = true;
        $_SESSION['login_exigir_captcha'] = true;
    } elseif (($ehAdminInformado || $exigirCaptcha || $falhas >= 2) && !captcha_validar()) {
        $erro = 'Confirme que você não é um robô respondendo a continha abaixo.';
        $exigirCaptcha = true;
        $_SESSION['login_exigir_captcha'] = true;
        captcha_gerar();
    } else {
        $auth = auth_db();
        $stmt = $auth->prepare('sELECT * FROM usuarios WHERE usuario = ?');
        $stmt->execute([$usuario]);
        $registro = $stmt->fetch();

        if ($registro && password_verify($senha, $registro['senha_hash'])) {
            if ((int) ($registro['bloqueado'] ?? 0) === 1) {
                login_registrar_tentativa($ip, $usuario, false);
                usleep(400000);
                $erro = 'Conta bloqueada. Fale com o administrador.';
            } else {
                login_registrar_tentativa($ip, $usuario, true);
                unset($_SESSION['login_exigir_captcha'], $_SESSION['captcha']);
                session_regenerate_id(true);
                $_SESSION['usuario_id'] = (int) $registro['id'];
                $_SESSION['usuario_nome'] = $registro['usuario'];
                $_SESSION['credencial_versao'] = (int) ($registro['credencial_versao'] ?? 0);
                $_SESSION['ultima_atividade'] = time();
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                try {
                    $stmt = $auth->prepare('UPDATE usuarios SET ultimo_acesso = ? WHERE id = ?');
                    $stmt->execute([date('Y-m-d H:i:s'), (int) $registro['id']]);
                } catch (Throwable $ex) {
                }

                if ((int) ($registro['is_admin'] ?? 0) === 1) {
                    redirecionar('admin.php');
                }

                redirecionar(destino_interno_valido((string) ($_GET['next'] ?? 'index.php')));
            }
        } else {
            login_registrar_tentativa($ip, $usuario, false);
            if ($falhas + 1 >= 2) {
                $exigirCaptcha = true;
                $_SESSION['login_exigir_captcha'] = true;
                captcha_gerar();
            }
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
            var natalAtivo = true;
            try { natalAtivo = localStorage.getItem('gastos-natal') !== '0'; } catch (e) {}
            if (natalAtivo) document.documentElement.dataset.natal = '1';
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
            <?php if ($exigirCaptcha): ?><?= captcha_campo_html() ?><?php endif; ?>
            <button class="btn btn-primario" type="submit">Entrar</button>
        </form>

        <p class="login-dica">Ainda não tem conta? <a href="registrar.php">Criar conta</a>.<br><a href="esqueci.php">Esqueci a senha</a>.<br>Seus lançamentos ficam separados dos outros usuários.<br>Contas sem acesso por muito tempo podem ser revisadas pelo administrador.</p>
    </main>

    <script>
        document.querySelectorAll('[data-flash]').forEach(function (el) {
            setTimeout(function () { el.classList.add('saindo'); }, 6500);
        });
    </script>
</body>
</html>
