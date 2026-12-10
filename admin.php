<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/icones.php';
require_admin();

function admin_remover_pasta(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    try {
        $itens = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($itens as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
    } catch (Throwable $ex) {
    }
    @rmdir($dir);
}

function admin_remover_arquivos_usuario(int $id): void
{
    $base = usuario_db_path($id);
    foreach ([$base, $base . '-wal', $base . '-shm', $base . '-journal'] as $arquivo) {
        if (is_file($arquivo)) {
            @unlink($arquivo);
        }
    }
    admin_remover_pasta(USUARIOS_DIR . DIRECTORY_SEPARATOR . $id);
}

function admin_otimizar_bancos(): array
{
    $bancos = [AUTH_DB_PATH];
    foreach (glob(USUARIOS_DIR . DIRECTORY_SEPARATOR . '*.db') ?: [] as $arquivo) {
        $bancos[] = $arquivo;
    }
    $ok = 0;
    $falhas = [];
    foreach ($bancos as $arquivo) {
        if (!is_file($arquivo)) {
            continue;
        }
        try {
            $proprio = $arquivo !== AUTH_DB_PATH;
            $pdo = $proprio ? abrir_sqlite($arquivo) : auth_db();
            $pdo->exec('PRAGMA optimize');
            $pdo->exec('VACUUM');
            if ($proprio) {
                $pdo = null;
            }
            $ok++;
        } catch (Throwable $ex) {
            $falhas[] = basename($arquivo);
        }
    }
    return ['ok' => $ok, 'falhas' => $falhas];
}

function admin_tamanho_usuario(int $id): string
{
    $arquivo = usuario_db_path($id);
    if (!is_file($arquivo)) {
        return '—';
    }
    return number_format(filesize($arquivo) / 1024, 1, ',', '.') . ' KB';
}

function admin_data_hora(?string $valor): string
{
    if ($valor === null || trim($valor) === '') {
        return '—';
    }
    $ts = strtotime($valor);
    return $ts === false ? $valor : date('d/m/Y H:i', $ts);
}

$erro = '';
$u = usuario_logado();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $acao = (string) ($_POST['acao'] ?? '');

    if ($acao === 'otimizar') {
        $resultado = admin_otimizar_bancos();
        if ($resultado['falhas']) {
            flash('Otimização concluída em ' . $resultado['ok'] . ' banco(s). Falhou em: ' . implode(', ', $resultado['falhas']) . '.', 'erro');
        } else {
            flash('Otimização concluída em ' . $resultado['ok'] . ' banco(s).');
        }
        redirecionar('admin.php');
    }

    if ($acao === 'feedback_lido' || $acao === 'feedback_excluir') {
        $feedbackId = (int) ($_POST['feedback_id'] ?? 0);
        if ($feedbackId > 0) {
            if ($acao === 'feedback_lido') {
                $stmt = auth_db()->prepare("UPDATE feedback SET lido_em = COALESCE(lido_em, datetime('now','localtime')) WHERE id = ?");
                $stmt->execute([$feedbackId]);
                flash('Feedback marcado como lido.');
            } else {
                $stmt = auth_db()->prepare('DELETE FROM feedback WHERE id = ?');
                $stmt->execute([$feedbackId]);
                flash('Feedback excluído.');
            }
        }
        redirecionar('admin.php#feedback');
    }

    $alvoId = (int) ($_POST['id'] ?? 0);
    $stmt = auth_db()->prepare('sELECT * FROM usuarios WHERE id = ?');
    $stmt->execute([$alvoId]);
    $alvo = $stmt->fetch();
    $stmt->closeCursor();

    if (!$alvo) {
        $erro = 'Usuário não encontrado.';
    } else {
        $protegido = (int) $alvo['id'] === (int) $u['id']
            || strtolower((string) $alvo['usuario']) === 'miguel'
            || (int) ($alvo['is_admin'] ?? 0) === 1;

        if ($acao === 'email') {
            $emailNovo = strtolower(trim((string) ($_POST['email'] ?? '')));
            if ($emailNovo === '' || strlen($emailNovo) > 254 || filter_var($emailNovo, FILTER_VALIDATE_EMAIL) === false) {
                $erro = 'Informe um email válido.';
            } else {
                $stmt = auth_db()->prepare('sELECT id FROM usuarios WHERE lower(trim(email)) = ? AND id <> ? LIMIT 1');
                $stmt->execute([$emailNovo, $alvoId]);
                $emailEmUso = $stmt->fetchColumn();
                $stmt->closeCursor();
                if ($emailEmUso !== false) {
                    $erro = 'Este email já está em uso por outra conta.';
                } else {
                    $stmt = auth_db()->prepare('UPDATE usuarios SET email = ? WHERE id = ?');
                    $stmt->execute([$emailNovo, $alvoId]);
                    flash('Email de ' . $alvo['usuario'] . ' atualizado.');
                    redirecionar('admin.php');
                }
            }
        } elseif ($protegido) {
            $erro = 'Este usuário é protegido e não pode ser bloqueado ou excluído.';
        } elseif ($acao === 'bloquear') {
            $stmt = auth_db()->prepare('UPDATE usuarios SET bloqueado = 1, credencial_versao = credencial_versao + 1 WHERE id = ?');
            $stmt->execute([$alvoId]);
            flash('Usuário bloqueado e sessão encerrada.');
            redirecionar('admin.php');
        } elseif ($acao === 'desbloquear') {
            $stmt = auth_db()->prepare('UPDATE usuarios SET bloqueado = 0 WHERE id = ?');
            $stmt->execute([$alvoId]);
            flash('Usuário desbloqueado.');
            redirecionar('admin.php');
        } elseif ($acao === 'derrubar') {
            $stmt = auth_db()->prepare('UPDATE usuarios SET credencial_versao = credencial_versao + 1 WHERE id = ?');
            $stmt->execute([$alvoId]);
            flash('Sessões do usuário encerradas.');
            redirecionar('admin.php');
        } elseif ($acao === 'excluir') {
            $stmt = auth_db()->prepare('DELETE FROM usuarios WHERE id = ?');
            $stmt->execute([$alvoId]);
            admin_remover_arquivos_usuario($alvoId);
            flash('Usuário e dados excluídos.');
            redirecionar('admin.php');
        } else {
            $erro = 'Ação inválida.';
        }
    }
}

$usuarios = auth_db()->query('sELECT id, usuario, email, criado_em, ultimo_acesso, is_admin, bloqueado FROM usuarios ORDER BY id')->fetchAll();
$totalUsuarios = count($usuarios);
$totalBloqueados = 0;
foreach ($usuarios as $item) {
    if ((int) $item['bloqueado'] === 1) {
        $totalBloqueados++;
    }
}

$feedbacks = auth_db()->query('SELECT * FROM feedback ORDER BY (lido_em IS NULL) DESC, criado_em DESC, id DESC')->fetchAll();
$totalFeedbacks = count($feedbacks);
$totalFeedbacksNovos = 0;
foreach ($feedbacks as $item) {
    if (empty($item['lido_em'])) {
        $totalFeedbacksNovos++;
    }
}

$titulo = 'Administração';
$pagina = 'admin';
$subtitulo = 'Controle de usuários e manutenção';
require __DIR__ . '/header.php';
?>
<section class="card">
    <div class="card-cabecalho">
        <div>
            <h1 class="card-titulo">Usuários</h1>
            <p class="card-sub"><?= $totalUsuarios ?> conta(s) · <?= $totalBloqueados ?> bloqueada(s). O email é usado na recuperação de senha. Bloquear encerra a sessão e impede novo login. Excluir apaga o banco e os extratos.</p>
        </div>
        <?= icone('usuario', 20) ?>
    </div>

    <?php if ($erro !== ''): ?>
        <div class="flash flash-erro mb-14"><?= icone('alerta', 18) ?><span><?= e($erro) ?></span></div>
    <?php endif; ?>

    <div class="tabela-scroll">
        <table class="tabela">
            <thead>
                <tr>
                    <th>Usuário</th>
                    <th>Email</th>
                    <th>Criado em</th>
                    <th>Último acesso</th>
                    <th>Banco</th>
                    <th>Situação</th>
                    <th class="col-acoes">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($usuarios as $item): ?>
                    <?php
                    $alvoProtegido = (int) $item['id'] === (int) $u['id']
                        || strtolower((string) $item['usuario']) === 'miguel'
                        || (int) ($item['is_admin'] ?? 0) === 1;
                    $bloqueado = (int) $item['bloqueado'] === 1;
                    ?>
                    <tr>
                        <td>
                            <strong><?= e($item['usuario']) ?></strong>
                            <?php if ((int) ($item['is_admin'] ?? 0) === 1): ?><span class="dica"> · admin</span><?php endif; ?>
                        </td>
                        <td>
                            <form method="post" class="form-email">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
                                <input type="hidden" name="acao" value="email">
                                <input type="email" name="email" value="<?= e($item['email'] ?? '') ?>" placeholder="email@exemplo.com" aria-label="Email de <?= e($item['usuario']) ?>">
                                <button class="btn btn-fantasma btn-pequeno" type="submit">Salvar</button>
                            </form>
                        </td>
                        <td><?= e($item['criado_em']) ?></td>
                        <td><?= e(admin_data_hora($item['ultimo_acesso'] ?? null)) ?></td>
                        <td><?= e(admin_tamanho_usuario((int) $item['id'])) ?></td>
                        <td>
                            <?php if ($alvoProtegido): ?>
                                <span class="dica">protegido</span>
                            <?php elseif ($bloqueado): ?>
                                <span class="flash-erro">bloqueado</span>
                            <?php else: ?>
                                ativo
                            <?php endif; ?>
                        </td>
                        <td class="col-acoes">
                            <?php if ($alvoProtegido): ?>
                                <span class="dica">sem ações</span>
                            <?php else: ?>
                                <form method="post" style="display:inline">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
                                    <input type="hidden" name="acao" value="<?= $bloqueado ? 'desbloquear' : 'bloquear' ?>">
                                    <button class="btn btn-fantasma" type="submit"><?= $bloqueado ? 'Desbloquear' : 'Bloquear' ?></button>
                                </form>
                                <form method="post" style="display:inline">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
                                    <input type="hidden" name="acao" value="derrubar">
                                    <button class="btn btn-fantasma" type="submit">Derrubar sessão</button>
                                </form>
                                <form method="post" style="display:inline">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
                                    <input type="hidden" name="acao" value="excluir">
                                    <button class="btn btn-perigo" type="submit" data-confirmar="Excluir <?= e($item['usuario']) ?> e apagar todos os dados?">Excluir</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card mt-14" id="feedback">
    <div class="card-cabecalho">
        <div>
            <h1 class="card-titulo">Feedback</h1>
            <p class="card-sub"><?= $totalFeedbacks ?> mensagem(ns) · <?= $totalFeedbacksNovos ?> não lida(s). Enviado pelos usuários pelo rodapé do sistema.</p>
        </div>
        <?= icone('feedback', 20) ?>
    </div>

    <?php if (!$feedbacks): ?>
        <p class="dica">Nenhum feedback recebido ainda.</p>
    <?php else: ?>
        <div class="tabela-scroll">
            <table class="tabela">
                <thead>
                    <tr>
                        <th>Usuário</th>
                        <th>Mensagem</th>
                        <th>Página</th>
                        <th>Recebido em</th>
                        <th class="col-acoes feedback-acoes">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($feedbacks as $item): ?>
                        <tr>
                            <td>
                                <strong><?= e($item['usuario']) ?></strong>
                                <?php if (empty($item['lido_em'])): ?><span class="badge badge-azul">novo</span><?php endif; ?>
                            </td>
                            <td class="col-desc">
                                <div class="feedback-mensagem"><?= e($item['mensagem']) ?></div>
                            </td>
                            <td class="dica"><?= e($item['pagina'] ?? '—') ?></td>
                            <td class="col-data"><?= e(admin_data_hora($item['criado_em'] ?? null)) ?></td>
                            <td class="col-acoes feedback-acoes">
                                <?php if (empty($item['lido_em'])): ?>
                                    <form method="post" style="display:inline">
                                        <?= csrf_campo() ?>
                                        <input type="hidden" name="feedback_id" value="<?= (int) $item['id'] ?>">
                                        <input type="hidden" name="acao" value="feedback_lido">
                                        <button class="btn btn-fantasma btn-pequeno" type="submit">Marcar lido</button>
                                    </form>
                                <?php endif; ?>
                                <form method="post" style="display:inline">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="feedback_id" value="<?= (int) $item['id'] ?>">
                                    <input type="hidden" name="acao" value="feedback_excluir">
                                    <button class="btn btn-perigo btn-pequeno" type="submit" data-confirmar="Excluir este feedback?">Excluir</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card mt-14">
    <div class="card-cabecalho">
        <div>
            <h1 class="card-titulo">Manutenção</h1>
            <p class="card-sub">Executa <span class="mono">PRAGMA optimize</span> e <span class="mono">VACUUM</span> no banco de login e nos bancos dos usuários.</p>
        </div>
        <?= icone('config', 20) ?>
    </div>
    <form method="post">
        <?= csrf_campo() ?>
        <input type="hidden" name="acao" value="otimizar">
        <button class="btn btn-primario" type="submit" data-confirmar="Otimizar todos os bancos agora?">Otimizar bancos</button>
    </form>
</section>
<?php require __DIR__ . '/footer.php'; ?>
