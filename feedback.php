<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_login();

$u = usuario_logado();
$titulo = 'Feedback';
$subtitulo = 'Sugestões, ideias e problemas';
$pagina = 'feedback';
$erro = '';
$mensagem = '';
$origem = substr(trim((string) ($_GET['pagina'] ?? '')), 0, 120);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $mensagem = trim((string) ($_POST['mensagem'] ?? ''));
    $origem = substr(trim((string) ($_POST['pagina'] ?? '')), 0, 120);

    if (strlen($mensagem) < 5) {
        $erro = 'Escreva uma mensagem com pelo menos 5 caracteres.';
    } elseif (strlen($mensagem) > 2000) {
        $erro = 'A mensagem pode ter no máximo 2000 caracteres.';
    } else {
        $stmt = auth_db()->prepare('INSERT INTO feedback (usuario_id, usuario, mensagem, pagina) VALUES (?, ?, ?, ?)');
        $stmt->execute([
            (int) ($u['id'] ?? 0),
            (string) ($u['usuario'] ?? ''),
            $mensagem,
            $origem !== '' ? $origem : null,
        ]);
        flash('Feedback enviado. Obrigado!');
        redirecionar('feedback.php?enviado=1');
    }
}

require __DIR__ . '/header.php';
?>
<section class="card">
    <div class="card-cabecalho">
        <div>
            <h1 class="card-titulo">Enviar feedback</h1>
            <p class="card-sub">Conte o que pode melhorar, uma ideia nova ou um problema que encontrou.</p>
        </div>
        <?= icone('feedback', 20) ?>
    </div>

    <?php if ($erro !== ''): ?>
        <div class="flash flash-erro">
            <?= icone('alerta', 18) ?>
            <span><?= e($erro) ?></span>
        </div>
    <?php endif; ?>

    <form method="post" class="form-grid">
        <?= csrf_campo() ?>
        <input type="hidden" name="pagina" value="<?= e($origem) ?>">
        <div class="campo">
            <label for="mensagem">Sua mensagem</label>
            <textarea id="mensagem" name="mensagem" rows="7" maxlength="2000" required
                      placeholder="Escreva aqui sua sugestão, ideia ou problema..."><?= e($mensagem) ?></textarea>
            <span class="dica">Enviando como <?= e($u['usuario'] ?? '') ?>. Você não precisa informar seu nome.</span>
        </div>
        <div class="form-acoes">
            <a class="btn btn-secundario" href="index.php">Voltar</a>
            <button class="btn btn-primario" type="submit"><?= icone('enviar', 16) ?> Enviar feedback</button>
        </div>
    </form>
</section>
</main>
<?php require __DIR__ . '/footer.php'; ?>
