<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/icones.php';
require_once __DIR__ . '/lib/recuperacao.php';

if (!empty($_SESSION['usuario_id'])) {
    redirecionar('index.php');
}

$erro = '';
$mensagemFlash = flash();
$email = strtolower(trim((string) ($_POST['email'] ?? $_SESSION['recuperacao_email'] ?? $_GET['email'] ?? '')));
$codigo = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $codigo = preg_replace('/\D/', '', (string) ($_POST['codigo'] ?? '')) ?? '';
    $senha = (string) ($_POST['senha'] ?? '');
    $confirmar = (string) ($_POST['confirmar_senha'] ?? '');

    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $erro = 'Informe um email válido.';
    } elseif (!preg_match('/^\d{6}$/', $codigo)) {
        $erro = 'O código precisa ter 6 dígitos.';
    } elseif (mb_strlen($senha) < SENHA_MINIMA) {
        $erro = 'A nova senha precisa ter pelo menos ' . SENHA_MINIMA . ' caracteres.';
    } elseif ($senha !== $confirmar) {
        $erro = 'As senhas não conferem.';
    } else {
        recuperacao_limpar();
        $usuario = usuario_por_email($email);
        if (!$usuario || !recuperacao_verificar((int) $usuario['id'], $codigo)) {
            usleep(300000);
            $erro = 'Código inválido, expirado ou já usado. Peça um novo código.';
        } else {
            recuperacao_redefinir((int) $usuario['id'], $senha);
            flash('Senha redefinida. Entre com a nova senha.');
            redirecionar('login.php');
        }
    }
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Redefinir senha · <?= e(APP_NOME) ?></title>
    <link rel="stylesheet" href="style.css?v=<?= e(APP_VERSAO) ?>">
</head>
<body class="login-page">
    <main class="login-card">
        <div class="login-cabecalho">
            <?= icone('check', 34) ?>
            <h1>Redefinir senha</h1>
            <p>Digite o código recebido por email e escolha uma nova senha.</p>
        </div>

        <?php if ($erro !== ''): ?>
            <div class="flash flash-erro" style="margin-bottom:18px">
                <?= icone('alerta', 18) ?><span><?= e($erro) ?></span>
            </div>
        <?php endif; ?>
        <?php if (is_array($mensagemFlash)): ?>
            <div class="flash <?= $mensagemFlash['tipo'] === 'erro' ? 'flash-erro' : '' ?>" style="margin-bottom:18px" data-flash>
                <?= icone($mensagemFlash['tipo'] === 'erro' ? 'alerta' : 'check', 18) ?>
                <span><?= e($mensagemFlash['mensagem']) ?></span>
            </div>
        <?php endif; ?>

        <form method="post" class="form-grid" autocomplete="on">
            <?= csrf_campo() ?>
            <div class="campo">
                <label for="email">Email cadastrado</label>
                <input type="email" id="email" name="email" value="<?= e($email) ?>" autocomplete="email" required autofocus>
            </div>
            <div class="campo">
                <label for="codigo">Código de 6 dígitos</label>
                <input type="text" id="codigo" name="codigo" value="<?= e($codigo) ?>" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" required>
                <span class="dica">Válido por 10 minutos e utilizável uma vez.</span>
            </div>
            <div class="campo">
                <label for="senha">Nova senha</label>
                <input type="password" id="senha" name="senha" minlength="10" autocomplete="new-password" required>
            </div>
            <div class="campo">
                <label for="confirmar_senha">Confirmar nova senha</label>
                <input type="password" id="confirmar_senha" name="confirmar_senha" minlength="10" autocomplete="new-password" required>
            </div>
            <button class="btn btn-primario" type="submit">Salvar nova senha</button>
        </form>

        <p class="login-dica">
            <a href="esqueci.php">Pedir outro código</a> · <a href="login.php">Voltar para o login</a>
        </p>
    </main>

    <script>
        document.querySelectorAll('[data-flash]').forEach(function (el) {
            setTimeout(function () { el.classList.add('saindo'); }, 6500);
        });
    </script>
</body>
</html>
