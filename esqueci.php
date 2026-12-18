<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/icones.php';
require_once __DIR__ . '/lib/email.php';
require_once __DIR__ . '/lib/recuperacao.php';

if (!empty($_SESSION['usuario_id'])) {
    redirecionar('index.php');
}

$erro = '';
$mensagem = '';
$email = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));

    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $erro = 'Informe um email válido.';
    } else {
        recuperacao_limpar();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $generica = 'Se este email estiver cadastrado, enviamos um código de recuperação. Ele expira em 10 minutos. Clique em “Digitar código recebido” abaixo.';

        $usuarioLimite = usuario_por_email($email);
        if (recuperacao_tentativas_ip($ip) >= 3 || ($usuarioLimite && recuperacao_tentativas_usuario((int) $usuarioLimite['id']) >= 3)) {
            $mensagem = $generica;
        } else {
            $usuario = $usuarioLimite;
            if ($usuario) {
                try {
                    $codigo = recuperacao_criar((int) $usuario['id'], $ip);
                    $texto = "Seu codigo de recuperacao e $codigo. Ele expira em 10 minutos. Se nao foi voce, ignore este email.";
                    $html = '<div style="font-family:Arial,sans-serif;line-height:1.5">'
                        . '<h2>Recuperação de senha</h2>'
                        . '<p>Seu código de recuperação é:</p>'
                        . '<p style="font-size:28px;font-weight:700;letter-spacing:6px">' . e($codigo) . '</p>'
                        . '<p>Ele expira em 10 minutos e pode ser usado uma única vez.</p>'
                        . '<p>Se não foi você, ignore este email.</p>'
                        . '</div>';
                    email_enviar($email, APP_NOME . ' - código de recuperação', $html, $texto);
                } catch (Throwable $ex) {
                    error_log('Falha no esqueci.php: ' . $ex->getMessage());
                    $erro = 'Não foi possível enviar o email agora. Tente novamente mais tarde.';
                }
            }
            if ($erro === '') {
                $_SESSION['recuperacao_email'] = $email;
                flash($generica);
                redirecionar('redefinir.php');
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
    <title>Recuperar senha · <?= e(APP_NOME) ?></title>
    <link rel="stylesheet" href="style.css?v=<?= e(APP_VERSAO) ?>">
</head>
<body class="login-page">
    <main class="login-card">
        <div class="login-cabecalho">
            <?= icone('usuario', 34) ?>
            <h1>Recuperar senha</h1>
            <p>Enviaremos um código de 6 dígitos para o seu email.</p>
        </div>

        <?php if ($erro !== ''): ?>
            <div class="flash flash-erro" style="margin-bottom:18px">
                <?= icone('alerta', 18) ?><span><?= e($erro) ?></span>
            </div>
        <?php endif; ?>
        <?php if ($mensagem !== ''): ?>
            <div class="flash" style="margin-bottom:18px">
                <?= icone('check', 18) ?><span><?= e($mensagem) ?></span>
            </div>
            <?php if ($email !== ''): ?>
                <p style="margin-bottom:18px"><a class="btn btn-primario" href="redefinir.php">Digitar código recebido</a></p>
            <?php endif; ?>
        <?php endif; ?>

        <form method="post" class="form-grid" autocomplete="on">
            <?= csrf_campo() ?>
            <div class="campo">
                <label for="email">Email cadastrado</label>
                <input type="email" id="email" name="email" value="<?= e($email) ?>" autocomplete="email" required autofocus>
            </div>
            <button class="btn btn-primario" type="submit">Enviar código</button>
        </form>

        <p class="login-dica"><a href="login.php">Voltar para o login</a>.</p>
    </main>
</body>
</html>
