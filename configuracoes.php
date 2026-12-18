<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/restauro.php';
require_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $acao = param('acao');
    $origemTemporaria = '';
    try {
        if ($acao === 'otimizar') {
            db()->exec('VACUUM');
            flash('Banco otimizado.');
        } elseif ($acao === 'importar') {
            $usuarioAtual = usuario_logado();
            if (!$usuarioAtual || !password_verify((string) ($_POST['senha_atual'] ?? ''), (string) $usuarioAtual['senha_hash'])) {
                throw new RuntimeException('Informe a senha atual para restaurar o banco.');
            }
            $arquivo = $_FILES['arquivo_db'] ?? null;
            if (!is_array($arquivo) || ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Escolha um arquivo de banco para importar.');
            }
            if (empty($_POST['confirmar_importacao'])) {
                throw new RuntimeException('Confirme a substituição dos dados antes de importar.');
            }
            if ((int) ($arquivo['size'] ?? 0) > MAX_BACKUP_BYTES) {
                throw new RuntimeException('Arquivo grande demais. O limite é 30 MB.');
            }
            $extensao = strtolower(pathinfo((string) ($arquivo['name'] ?? ''), PATHINFO_EXTENSION));
            if (!in_array($extensao, ['db', 'db3', 'sqlite', 'sqlite3'], true)) {
                throw new RuntimeException('Use um arquivo de banco .db.');
            }
            if (!is_uploaded_file((string) ($arquivo['tmp_name'] ?? ''))) {
                throw new RuntimeException('Upload inválido. Tente novamente.');
            }

            $origemTemporaria = @tempnam(USUARIOS_DIR, 'imp_');
            if ($origemTemporaria === false || !@move_uploaded_file((string) $arquivo['tmp_name'], $origemTemporaria)) {
                throw new RuntimeException('Não foi possível receber o arquivo enviado.');
            }

            $validacao = restauro_validar($origemTemporaria);
            if (!$validacao['ok']) {
                throw new RuntimeException($validacao['erro']);
            }
            if ($validacao['tem_usuarios']) {
                $_SESSION['restauro_aviso_usuarios'] = true;
            }

            try {
                restauro_preparar($origemTemporaria);
            } catch (Throwable $ex) {
                error_log('Falha ao preparar restauração: ' . $ex->getMessage());
                throw new RuntimeException('Não foi possível preparar o banco importado.');
            }

            $copiaSeguranca = restauro_instalar($origemTemporaria, (int) $_SESSION['usuario_id']);
            $partes = [
                'Banco restaurado com ' . $validacao['lancamentos'] . ' lançamento(s) e ' . $validacao['contas'] . ' conta(s).',
            ];
            if ($copiaSeguranca !== '') {
                $partes[] = 'Cópia do banco anterior: ' . basename($copiaSeguranca) . '.';
            }
            if (!empty($_SESSION['restauro_aviso_usuarios'])) {
                $partes[] = 'A tabela de usuários antiga foi removida; login permanece separado.';
                unset($_SESSION['restauro_aviso_usuarios']);
            }
            flash(implode(' ', $partes));
        }
    } catch (Throwable $ex) {
        unset($_SESSION['restauro_aviso_usuarios']);
        error_log('Falha em configuracoes.php: ' . $ex->getMessage());
        flash($ex instanceof RuntimeException ? $ex->getMessage() : 'Não foi possível concluir a operação. Tente novamente.', 'erro');
    } finally {
        if ($origemTemporaria !== '' && is_file($origemTemporaria)) {
            @unlink($origemTemporaria);
        }
    }
    redirecionar('configuracoes.php');
}

$totalLancamentos = (int) db()->query('sELECT COUNT(*) FROM lancamentos')->fetchColumn();
$totalImportacoes = (int) db()->query('sELECT COUNT(*) FROM importacoes')->fetchColumn();
$totalCategorias = (int) db()->query('sELECT COUNT(*) FROM categorias WHERE ativo = 1')->fetchColumn();
$totalContas = (int) db()->query('sELECT COUNT(*) FROM contas WHERE ativo = 1')->fetchColumn();
$sqliteVersao = (string) db()->query('sELECT sqlite_version()')->fetchColumn();

$pastaExtratos = extratos_dir();
$qtdPdfs = 0;
$tamanhoPdfs = 0;
if (is_dir($pastaExtratos)) {
    $iterador = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pastaExtratos, FilesystemIterator::SKIP_DOTS));
    foreach ($iterador as $arquivo) {
        if ($arquivo->isFile() && strtolower($arquivo->getExtension()) === 'pdf') {
            $qtdPdfs++;
            $tamanhoPdfs += $arquivo->getsize();
        }
    }
}

$tamanhoBanco = is_file(db_path()) ? (int) filesize(db_path()) : 0;
$livre = @disk_free_space(BASE_DIR);
$caminhoBancoRel = str_replace('\\', '/', str_replace(BASE_DIR . DIRECTORY_SEPARATOR, '', db_path()));
$caminhoExtratosRel = str_replace('\\', '/', str_replace(BASE_DIR . DIRECTORY_SEPARATOR, '', extratos_dir()));

$titulo = 'Configurações';
$subtitulo = 'Backup, segurança e informações do sistema';
$pagina = 'config';
require __DIR__ . '/header.php';
?>

<div class="grade-stats mb-18">
    <article class="stat stat-saldo">
        <div class="stat-topo">
            <span class="stat-rotulo">Lançamentos</span>
            <span class="stat-icone"><?= icone('lista', 18) ?></span>
        </div>
        <div class="stat-valor"><?= $totalLancamentos ?></div>
        <div class="stat-extra"><span>Receitas e despesas registradas</span></div>
    </article>

    <article class="stat stat-previsao">
        <div class="stat-topo">
            <span class="stat-rotulo">Importações</span>
            <span class="stat-icone"><?= icone('importar', 18) ?></span>
        </div>
        <div class="stat-valor"><?= $totalImportacoes ?></div>
        <div class="stat-extra"><span><?= $qtdPdfs ?> PDF(s) salvos · <?= e(tamanho_legivel($tamanhoPdfs)) ?></span></div>
    </article>

    <article class="stat stat-receita">
        <div class="stat-topo">
            <span class="stat-rotulo">Categorias ativas</span>
            <span class="stat-icone"><?= icone('categorias', 18) ?></span>
        </div>
        <div class="stat-valor"><?= $totalCategorias ?></div>
        <div class="stat-extra"><span>Organizando seus lançamentos</span></div>
    </article>

    <article class="stat stat-economia">
        <div class="stat-topo">
            <span class="stat-rotulo">Contas ativas</span>
            <span class="stat-icone"><?= icone('contas', 18) ?></span>
        </div>
        <div class="stat-valor"><?= $totalContas ?></div>
        <div class="stat-extra"><span>Bancos, carteiras e dinheiro</span></div>
    </article>
</div>

<div class="grade-dupla">
    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Backup e exportação</h2>
                <p class="card-sub">Leve seus dados para outro computador ou guarde uma cópia.</p>
            </div>
            <?= icone('baixar', 20) ?>
        </div>

        <div class="flex gap-8" style="flex-wrap:wrap">
            <form method="post" action="backup.php" class="flex gap-8" style="align-items:center;flex-wrap:wrap">
                <?= csrf_campo() ?>
                <input type="password" name="senha_atual" placeholder="Senha atual" autocomplete="current-password" aria-label="Senha atual para baixar o backup" required>
                <button class="btn btn-primario" type="submit"><?= icone('baixar', 16) ?> Baixar banco (.db)</button>
            </form>
            <a class="btn btn-secundario" href="exportar.php?mes=todos"><?= icone('arquivo', 16) ?> Exportar tudo em CSV</a>
        </div>

        <div class="divisor"></div>

        <form method="post" action="" class="form-inline">
            <?= csrf_campo() ?>
            <input type="hidden" name="acao" value="otimizar">
            <button class="btn btn-secundario btn-pequeno" type="submit">Otimizar banco (VACUUM)</button>
            <span class="dica">Recupera espaço e reorganiza o arquivo sQLite.</span>
        </form>

        <div class="divisor"></div>

        <h3 class="card-titulo" style="font-size:1rem">Importar/restaurar banco (.db)</h3>
        <p class="card-sub mt-6">Substitui os dados desta conta pelo conteúdo de um backup.</p>

        <form method="post" action="" enctype="multipart/form-data" class="form-grid mt-14">
            <?= csrf_campo() ?>
            <input type="hidden" name="acao" value="importar">
            <div class="campo">
                <label for="arquivo_db">Arquivo de backup</label>
                <input type="file" id="arquivo_db" name="arquivo_db" accept=".db,.db3,.sqlite,.sqlite3" required>
                <span class="dica">Banco SQLite de até 30 MB. Backups antigos com usuários são aceitos.</span>
            </div>
            <div class="campo">
                <label for="senha_atual_importar">Senha atual</label>
                <input type="password" id="senha_atual_importar" name="senha_atual" autocomplete="current-password" required>
            </div>
            <div class="campo">
                <label class="flex gap-8" style="align-items:flex-start">
                    <input type="checkbox" name="confirmar_importacao" value="1" required>
                    <span>Substituir meus lançamentos, contas e categorias atuais.</span>
                </label>
                <button class="btn btn-perigo btn-pequeno mt-14" type="submit" data-confirmar="Substituir todos os dados desta conta pelo banco importado?"><?= icone('arquivo', 16) ?> Importar banco</button>
            </div>
        </form>

        <div class="aviso aviso-atencao mt-14">
            <?= icone('alerta', 18) ?>
            <div>
                Antes de trocar, o app guarda uma cópia do banco atual.
                Esta importação não restaura PDFs de extratos.
            </div>
        </div>

        <div class="aviso mt-14">
            <?= icone('arquivo', 18) ?>
            <div>
                Cada usuário tem um banco e extratos próprios, separados dos demais.
                Use o botão acima para baixar uma cópia do seu banco.
            </div>
        </div>
    </section>

    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">segurança</h2>
                <p class="card-sub"><?= app_online() ? 'Acesso online, protegido por senha.' : 'Acesso local, protegido por senha.' ?></p>
            </div>
            <?= icone('usuario', 20) ?>
        </div>

        <ul class="lista-limpa">
            <li class="item-lista">
                <span class="item-icone"><?= icone('usuario', 17) ?></span>
                <div class="item-info">
                    <div class="item-desc">senha de acesso</div>
                    <div class="item-meta">Senha pessoal da sua conta.</div>
                </div>
                <a class="btn btn-secundario btn-pequeno" href="senha.php">Trocar</a>
            </li>
            <li class="item-lista">
                <span class="item-icone"><?= icone('lua', 17) ?></span>
                <div class="item-info">
                    <div class="item-desc">Tema da interface</div>
                    <div class="item-meta">Use o botão de sol/lua no topo. A escolha fica salva neste navegador.</div>
                </div>
            </li>
            <li class="item-lista">
                <span class="item-icone"><?= icone('alerta', 17) ?></span>
                <div class="item-info">
                    <div class="item-desc"><?= app_online() ? 'servidor online' : 'servidor local' ?></div>
                    <div class="item-meta"><?= app_online() ? 'Acesso por HTTPS. Mantenha a senha forte e faça backups.' : 'Roda em 127.0.0.1:8090 e não fica exposto na rede da escola.' ?></div>
                </div>
            </li>
        </ul>
    </section>
</div>

<section class="card mt-18">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">Informações do sistema</h2>
            <p class="card-sub"><?= app_online() ? 'Roda no servidor, sem instalação no PC.' : 'Roda direto deste computador, sem instalação.' ?></p>
        </div>
        <?= icone('config', 20) ?>
    </div>

    <div class="tabela-scroll">
        <table class="tabela">
            <tbody>
                <tr><td class="texto-suave">Versão do Gastos</td><td class="mono"><?= e(APP_VERSAO) ?></td></tr>
                <tr><td class="texto-suave">Tamanho do seu banco</td><td class="mono"><?= e(tamanho_legivel($tamanhoBanco)) ?></td></tr>
                <tr><td class="texto-suave">PDFs de extrato salvos</td><td class="mono"><?= $qtdPdfs ?> · <?= e(tamanho_legivel($tamanhoPdfs)) ?></td></tr>
            </tbody>
        </table>
    </div>
</section>

<?php require __DIR__ . '/footer.php'; ?>
