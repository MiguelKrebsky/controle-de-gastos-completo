<?php
require_once __DIR__ . '/config.php';
require_login();

$erro = '';
$usuarioAtual = usuario_logado();
$email = (string) ($usuarioAtual['email'] ?? '');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $acao = param('acao', 'alterar_senha');

    if ($acao === 'salvar_email') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $senhaAtualEmail = (string) ($_POST['senha_atual'] ?? '');
        if (!$usuarioAtual || !password_verify($senhaAtualEmail, $usuarioAtual['senha_hash'])) {
            $erro = 'Informe a senha atual para trocar o email de recuperação.';
        } elseif ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $erro = 'Informe um email válido.';
        } else {
            $stmt = auth_db()->prepare('sELECT COUNT(*) FROM usuarios WHERE email = ? AND id <> ?');
            $stmt->execute([$email, (int) $usuarioAtual['id']]);
            if ((int) $stmt->fetchColumn() > 0) {
                $erro = 'Este email já está em uso por outra conta.';
            } else {
                $stmt = auth_db()->prepare('UPDATE usuarios sET email = ? WHERE id = ?');
                $stmt->execute([$email, (int) $usuarioAtual['id']]);
                flash('Email de recuperação salvo.');
                redirecionar('senha.php');
            }
        }
    } else {
        $atual = (string) ($_POST['senha_atual'] ?? '');
        $nova = (string) ($_POST['senha_nova'] ?? '');
        $confirma = (string) ($_POST['senha_confirma'] ?? '');

        if (!$usuarioAtual || !password_verify($atual, $usuarioAtual['senha_hash'])) {
            $erro = 'A senha atual está incorreta.';
        } elseif (mb_strlen($nova) < SENHA_MINIMA) {
            $erro = 'A nova senha precisa ter pelo menos ' . SENHA_MINIMA . ' caracteres.';
        } elseif ($nova !== $confirma) {
            $erro = 'A confirmação não bate com a nova senha.';
        } else {
            $versao = (int) ($usuarioAtual['credencial_versao'] ?? 0) + 1;
            $stmt = auth_db()->prepare('UPDATE usuarios sET senha_hash = ?, credencial_versao = ? WHERE id = ?');
            $stmt->execute([password_hash($nova, PASSWORD_DEFAULT), $versao, (int) $usuarioAtual['id']]);
            $_SESSION['credencial_versao'] = $versao;
            flash('senha alterada com sucesso.');
            redirecionar('senha.php');
        }
    }

    if ($erro !== '') {
        flash($erro, 'erro');
    }
}

$titulo = 'Trocar senha';
$subtitulo = 'Proteja o acesso ao sistema';
$pagina = 'config';
require __DIR__ . '/header.php';
?>

<div class="grade-dupla">
    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Nova senha</h2>
                <p class="card-sub">A senha protege todos os seus lançamentos.</p>
            </div>
            <?= icone('usuario', 20) ?>
        </div>

        <form method="post" class="form-grid">
            <?= csrf_campo() ?>
            <input type="hidden" name="acao" value="alterar_senha">
            <div class="campo">
                <label for="senha_atual">senha atual</label>
                <input type="password" id="senha_atual" name="senha_atual" autocomplete="current-password" required>
            </div>
            <div class="campo">
                <label for="senha_nova">Nova senha</label>
                <input type="password" id="senha_nova" name="senha_nova" minlength="10" autocomplete="new-password" required>
                <span class="dica">Mínimo de 10 caracteres.</span>
            </div>
            <div class="campo">
                <label for="senha_confirma">Confirmar nova senha</label>
                <input type="password" id="senha_confirma" name="senha_confirma" minlength="10" autocomplete="new-password" required>
            </div>
            <div class="form-acoes">
                <a class="btn btn-secundario" href="configuracoes.php">Voltar</a>
                <button class="btn btn-primario" type="submit"><?= icone('check', 16) ?> salvar senha</button>
            </div>
        </form>

        <div class="divisor"></div>

        <h3 class="card-titulo" style="font-size:1rem">Email de recuperação</h3>
        <p class="card-sub mt-6">Usado para receber o código quando você esquecer a senha.</p>

        <form method="post" class="form-grid mt-14">
            <?= csrf_campo() ?>
            <input type="hidden" name="acao" value="salvar_email">
            <div class="campo">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" value="<?= e($email) ?>" autocomplete="email" required>
                <span class="dica">Cada conta precisa ter um email próprio.</span>
            </div>
            <div class="campo">
                <label for="senha_atual_email">Senha atual</label>
                <input type="password" id="senha_atual_email" name="senha_atual" autocomplete="current-password" required>
                <span class="dica">Confirmação necessária para trocar o email de recuperação.</span>
            </div>
            <div class="form-acoes">
                <button class="btn btn-secundario" type="submit"><?= icone('check', 16) ?> salvar email</button>
            </div>
        </form>
    </section>

    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Dicas de segurança</h2>
                <p class="card-sub">Cuidados com o acesso</p>
            </div>
            <?= icone('config', 20) ?>
        </div>
        <ul class="lista-limpa">
            <li class="item-lista">
                <span class="item-icone"><?= icone('usuario', 17) ?></span>
                <div class="item-info">
                    <div class="item-desc">Use uma senha só sua</div>
                    <div class="item-meta">Use uma senha forte e não compartilhe.</div>
                </div>
            </li>
            <li class="item-lista">
                <span class="item-icone"><?= icone('usuario', 17) ?></span>
                <div class="item-info">
                    <div class="item-desc">Recuperação por email</div>
                    <div class="item-meta">Se esquecer a senha, use “Esqueci a senha” na tela de login.</div>
                </div>
            </li>
            <li class="item-lista">
                <span class="item-icone"><?= icone('arquivo', 17) ?></span>
                <div class="item-info">
                    <div class="item-desc">Faça backups</div>
                    <div class="item-meta">Em Configurações você baixa uma cópia do banco.</div>
                </div>
            </li>
            <li class="item-lista">
                <span class="item-icone"><?= icone('alerta', 17) ?></span>
                <div class="item-info">
                    <div class="item-desc">Acesso compartilhado</div>
                    <div class="item-meta">Cada conta vê apenas os próprios dados.</div>
                </div>
            </li>
        </ul>
    </section>
</div>

<?php require __DIR__ . '/footer.php'; ?>
