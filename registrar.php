<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/icones.php';

if (!empty($_SESSION['usuario_id'])) {
    redirecionar('index.php');
}

$erro = '';
$usuario = '';
$email = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $usuario = strtolower(trim((string) ($_POST['usuario'] ?? '')));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $senha = (string) ($_POST['senha'] ?? '');
    $confirmar = (string) ($_POST['confirmar_senha'] ?? '');

    if (!preg_match('/^[a-z0-9._-]{3,30}$/', $usuario)) {
        $erro = 'Use de 3 a 30 caracteres (Juntos) : Utilize o "_" para espaço';
    } elseif ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $erro = 'Informe um email válido para recuperar a senha.';
    } elseif (nome_reservado($usuario)) {
        $erro = 'Este nome de usuário é reservado. Escolha outro.';
    } elseif (!captcha_validar()) {
        $erro = 'Confirme que você não é um robô respondendo a continha abaixo.';
        captcha_gerar();
    } elseif (limite_excedido('cadastro', 5, 60 * 60)) {
        $erro = 'Muitos cadastros a partir desta conexão. Tente novamente mais tarde.';
    } elseif (mb_strlen($senha) < SENHA_MINIMA) {
        $erro = 'A senha precisa ter pelo menos ' . SENHA_MINIMA . ' caracteres.';
    } elseif ($senha !== $confirmar) {
        $erro = 'As senhas não conferem.';
    } else {
        $stmt = auth_db()->prepare('sELECT COUNT(*) FROM usuarios WHERE usuario = ?');
        $stmt->execute([$usuario]);
        $emailStmt = auth_db()->prepare('sELECT COUNT(*) FROM usuarios WHERE email = ?');
        $emailStmt->execute([$email]);

        if ((int) $stmt->fetchColumn() > 0) {
            $erro = 'Este usuário já está em uso.';
        } elseif ((int) $emailStmt->fetchColumn() > 0) {
            $erro = 'Este email já está em uso.';
        } else {
            try {
                $usuarioId = criar_usuario($usuario, $senha, $email);
                session_regenerate_id(true);
                $_SESSION['usuario_id'] = $usuarioId;
                $_SESSION['usuario_nome'] = $usuario;
                $_SESSION['credencial_versao'] = 0;
                $_SESSION['ultima_atividade'] = time();
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                flash('Conta criada. Seus dados começaram vazios e separados.');
                redirecionar('index.php');
            } catch (Throwable $ex) {
                $erro = 'Não foi possível criar a conta. Tente outro usuário ou email.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Criar conta · <?= e(APP_NOME) ?></title>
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

        <form method="post" class="form-grid" autocomplete="on">
            <?= csrf_campo() ?>
            <div class="campo">
                <label for="usuario">Usuário</label>
                <input type="text" id="usuario" name="usuario" value="<?= e($usuario) ?>" minlength="3" maxlength="30" pattern="[a-z0-9._-]{3,30}" autocomplete="username" required autofocus>
                <span class="dica">Use de 3 a 30 caracteres (Juntos) : Utilize o "_" para espaço</span>
            </div>
            <div class="campo">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" value="<?= e($email) ?>" autocomplete="email" required>
                <span class="dica">Necessário para recuperar a senha.</span>
            </div>
            <div class="campo">
                <label for="senha">Senha</label>
                <input type="password" id="senha" name="senha" minlength="10" autocomplete="new-password" required>
            </div>
            <div class="campo">
                <label for="confirmar_senha">Confirmar senha</label>
                <input type="password" id="confirmar_senha" name="confirmar_senha" minlength="10" autocomplete="new-password" required>
            </div>
            <?= captcha_campo_html() ?>
            <button class="btn btn-primario" type="submit">Criar conta</button>
        </form>

        <p class="login-dica">Já tem conta? <a href="login.php">Entrar</a>.<br>Cada conta tem lançamentos, contas e categorias próprios.</p>
    </main>
</body>
</html>
