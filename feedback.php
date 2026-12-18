<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_login();

function feedback_data_hora(?string $valor): string
{
    return data_hora_utc_para_local($valor);
}

$u = usuario_logado();
$usuarioId = (int) ($u['id'] ?? 0);
$titulo = 'Feedback';
$subtitulo = 'Sugestões, ideias, problemas e respostas';
$pagina = 'feedback';
$erro = '';
$mensagem = '';
$origem = substr(trim((string) ($_GET['pagina'] ?? '')), 0, 120);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $acao = (string) ($_POST['acao'] ?? '');

    if ($acao === 'feedback_excluir') {
        $feedbackId = (int) ($_POST['feedback_id'] ?? 0);
        if ($feedbackId > 0 && $usuarioId > 0) {
            $stmt = auth_db()->prepare('DELETE FROM feedback WHERE id = ? AND usuario_id = ?');
            $stmt->execute([$feedbackId, $usuarioId]);
            flash('Feedback removido do seu histórico.');
        }
        redirecionar('feedback.php#historico');
    }

    $mensagem = trim((string) ($_POST['mensagem'] ?? ''));
    $origem = substr(trim((string) ($_POST['pagina'] ?? '')), 0, 120);

    if (limite_excedido('feedback', 10, 60 * 60, (int) ($u['id'] ?? 0))) {
        $erro = 'Muitos feedbacks enviados. Tente novamente mais tarde.';
    } elseif (strlen($mensagem) < 5) {
        $erro = 'Escreva uma mensagem com pelo menos 5 caracteres.';
    } elseif (strlen($mensagem) > 2000) {
        $erro = 'A mensagem pode ter no máximo 2000 caracteres.';
    } else {
        $stmt = auth_db()->prepare('INSERT INTO feedback (usuario_id, usuario, mensagem, pagina, criado_em) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([
            $usuarioId,
            (string) ($u['usuario'] ?? ''),
            $mensagem,
            $origem !== '' ? $origem : null,
            agora_utc(),
        ]);
        flash('Feedback enviado. Obrigado!');
        redirecionar('feedback.php?enviado=1#historico');
    }
}

$historico = [];
$respostasNovas = 0;

if ($usuarioId > 0) {
    $stmt = auth_db()->prepare('SELECT id, mensagem, pagina, criado_em, lido_em, resposta, respondido_em, resposta_lida_em
        FROM feedback WHERE usuario_id = ? ORDER BY criado_em DESC, id DESC');
    $stmt->execute([$usuarioId]);
    $historico = $stmt->fetchAll();
    $stmt->closeCursor();

    foreach ($historico as $item) {
        if (!empty($item['resposta']) && empty($item['resposta_lida_em'])) {
            $respostasNovas++;
        }
    }

    $stmt = auth_db()->prepare("UPDATE feedback SET resposta_lida_em = COALESCE(resposta_lida_em, ?)
        WHERE usuario_id = ? AND resposta IS NOT NULL AND TRIM(resposta) <> '' AND resposta_lida_em IS NULL");
    $stmt->execute([agora_utc(), $usuarioId]);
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

<section class="card mt-14" id="historico">
    <div class="card-cabecalho">
        <div>
            <h1 class="card-titulo">Seu histórico</h1>
            <p class="card-sub">
                <?= count($historico) ?> mensagem(ns) salva(s).
                <?php if ($respostasNovas > 0): ?>Você tem <?= $respostasNovas ?> nova(s) resposta(s) do admin.<?php endif; ?>
            </p>
        </div>
        <?= icone('arquivo', 20) ?>
    </div>

    <?php if (!$historico): ?>
        <p class="dica">Você ainda não enviou nenhum feedback.</p>
    <?php else: ?>
        <div class="feedback-historico">
            <?php foreach ($historico as $item): ?>
                <?php
                $respondida = !empty($item['resposta']);
                $respostaNova = $respondida && empty($item['resposta_lida_em']);
                $lida = !empty($item['lido_em']);
                ?>
                <article class="feedback-item <?= $respostaNova ? 'feedback-item-novo' : '' ?>">
                    <div class="feedback-item-topo">
                        <div class="feedback-item-id">
                            <strong>#<?= (int) $item['id'] ?></strong>
                            <span><?= e(feedback_data_hora($item['criado_em'] ?? null)) ?></span>
                            <?php if (!empty($item['pagina'])): ?><span class="dica">em <?= e($item['pagina']) ?></span><?php endif; ?>
                        </div>
                        <div class="feedback-item-status">
                            <?php if ($lida): ?>
                                <span class="badge badge-receita">lido</span>
                            <?php else: ?>
                                <span class="badge badge-amarelo">aguardando leitura</span>
                            <?php endif; ?>
                            <?php if ($respondida): ?>
                                <span class="badge badge-azul">respondida</span>
                                <?php if ($respostaNova): ?><span class="badge badge-violeta">nova resposta</span><?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="feedback-mensagem"><?= e($item['mensagem']) ?></div>

                    <?php if ($respondida): ?>
                        <div class="feedback-resposta">
                            <div class="feedback-resposta-topo">
                                <strong><?= icone('feedback', 14) ?> Resposta do admin</strong>
                                <span><?= e(feedback_data_hora($item['respondido_em'] ?? null)) ?></span>
                            </div>
                            <div class="feedback-mensagem"><?= e($item['resposta']) ?></div>
                        </div>
                    <?php endif; ?>

                    <form method="post" class="feedback-item-acoes">
                        <?= csrf_campo() ?>
                        <input type="hidden" name="acao" value="feedback_excluir">
                        <input type="hidden" name="feedback_id" value="<?= (int) $item['id'] ?>">
                        <button class="btn btn-perigo btn-pequeno" type="submit"
                                data-confirmar="Excluir este feedback do seu histórico?">Excluir do histórico</button>
                    </form>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
</main>
<?php require __DIR__ . '/footer.php'; ?>
