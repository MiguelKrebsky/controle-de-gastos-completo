<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/extrato.php';
require_login();

/**
 * Conta quantos lançamentos iguais já existem no banco.
 * Necessário porque duas compras idênticas no mesmo dia são válidas.
 */
function contar_lancamentos_similares(string $data, float $valor, string $descricao, ?int $contaId): int
{
    $sql = 'sELECT descricao FROM lancamentos WHERE data = ? AND valor = ? AND ';
    $sql .= $contaId ? 'conta_id = ?' : 'conta_id IS NULL';
    $stmt = db()->prepare($sql);
    $paras = [$data, $valor];
    if ($contaId) {
        $paras[] = $contaId;
    }
    $stmt->execute($paras);
    $alvo = normalizar($descricao);
    $total = 0;
    foreach ($stmt->fetchAll() as $registro) {
        if (normalizar($registro['descricao']) === $alvo) {
            $total++;
        }
    }
    return $total;
}

function limpar_previas_antigas(): void
{
    if (empty($_SESSION['importacao']) || !is_array($_SESSION['importacao'])) {
        $_SESSION['importacao'] = [];
        return;
    }
    $agora = time();
    foreach ($_SESSION['importacao'] as $chave => $item) {
        if (!is_array($item) || ($agora - (int) ($item['criado'] ?? 0)) > 7200) {
            unset($_SESSION['importacao'][$chave]);
        }
    }
    if (count($_SESSION['importacao']) > 4) {
        uasort($_SESSION['importacao'], static fn($a, $b) => (int) ($a['criado'] ?? 0) <=> (int) ($b['criado'] ?? 0));
        while (count($_SESSION['importacao']) > 4) {
            array_shift($_SESSION['importacao']);
        }
    }
}

/* ---------------------------------------------------------------------- */
/* Ações                                                                  */
/* ---------------------------------------------------------------------- */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $acao = param('acao');
    limpar_previas_antigas();

    if ($acao === 'analisar') {
        $contaId = (int) ($_POST['conta_id'] ?? 0) ?: null;
        if ($contaId !== null && !conta_por_id($contaId)) {
            $contaId = null;
        }

        $arquivo = $_FILES['arquivo'] ?? null;
        if (!$arquivo || ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $codigos = [
                UPLOAD_ERR_INI_SIZE => 'O arquivo é maior que o limite do PHP.',
                UPLOAD_ERR_FORM_SIZE => 'O arquivo é maior que o limite permitido.',
                UPLOAD_ERR_PARTIAL => 'O envio foi interrompido. Tente de novo.',
                UPLOAD_ERR_NO_FILE => 'Escolha um arquivo PDF.',
                UPLOAD_ERR_NO_TMP_DIR => 'Pasta temporária indisponível.',
                UPLOAD_ERR_CANT_WRITE => 'Não foi possível gravar o arquivo.',
            ];
            $erro = $codigos[$arquivo['error'] ?? UPLOAD_ERR_NO_FILE] ?? 'Falha no envio do arquivo.';
            flash($erro, 'erro');
            redirecionar('importar.php');
        }

        if (($arquivo['size'] ?? 0) > 25 * 1024 * 1024) {
            flash('O PDF precisa ter no máximo 25 MB.', 'erro');
            redirecionar('importar.php');
        }

        $nomeOriginal = basename((string) ($arquivo['name'] ?? 'extrato.pdf'));
        $extensao = strtolower(pathinfo($nomeOriginal, PATHINFO_EXTENSION));
        if ($extensao !== 'pdf') {
            flash('Envie um arquivo .pdf do extrato.', 'erro');
            redirecionar('importar.php');
        }

        $conteudoInicio = @file_get_contents($arquivo['tmp_name'], false, null, 0, 5);
        if ($conteudoInicio !== '%PDF-') {
            flash('O arquivo não parece ser um PDF válido.', 'erro');
            redirecionar('importar.php');
        }

        $pasta = upload_dir();
        garantir_pasta($pasta);
        $nomeFisico = date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.pdf';
        $destino = $pasta . DIRECTORY_SEPARATOR . $nomeFisico;

        if (!@move_uploaded_file($arquivo['tmp_name'], $destino)) {
            flash('Não foi possível salvar o PDF na pasta de extratos da sua conta.', 'erro');
            redirecionar('importar.php');
        }

        $hash = sha1_file($destino) ?: '';
        $textoNavegador = (string) ($_POST['texto_pdf'] ?? '');
        if (strlen($textoNavegador) > 5 * 1024 * 1024) {
            flash('O texto extraído do PDF é grande demais.', 'erro');
            redirecionar('importar.php');
        }
        $resultado = trim($textoNavegador) !== ''
            ? ler_extrato_texto($textoNavegador, $nomeOriginal)
            : ler_extrato_pdf($destino);

        if (!$resultado['ok']) {
            $_SESSION['extrato_debug'] = [
                'arquivo' => $nomeOriginal,
                'banco' => 'generico',
                'texto' => '',
                'erro' => $resultado['erro'],
            ];
            flash('Não foi possível ler o PDF: ' . $resultado['erro'], 'erro');
            redirecionar('importar.php');
        }

        $linhas = $resultado['linhas'];
        $texto = $resultado['texto'];

        if (!$linhas) {
            $_SESSION['extrato_debug'] = [
                'arquivo' => $nomeOriginal,
                'banco' => $resultado['banco'],
                'texto' => mb_substr($texto, 0, 40000),
                'erro' => '',
            ];
            flash('Não encontrei lançamentos no PDF. Confira o texto extraído abaixo e me avise para ajustar o leitor.', 'erro');
            redirecionar('importar.php');
        }

        $ocorrencias = [];
        $jaNoBanco = [];
        $preparadas = [];
        $duplicadas = 0;
        foreach ($linhas as $linha) {
            $base = chave_dedupe($linha['data'], (float) $linha['valor'], $linha['descricao'], $contaId);
            if (!isset($jaNoBanco[$base])) {
                $jaNoBanco[$base] = contar_lancamentos_similares($linha['data'], (float) $linha['valor'], $linha['descricao'], $contaId);
                $ocorrencias[$base] = 0;
            }
            $ocorrencia = ++$ocorrencias[$base];
            $duplicada = $ocorrencia <= $jaNoBanco[$base];
            if ($duplicada) {
                $duplicadas++;
            }
            $categoriaId = sugerir_categoria($linha['descricao'], $linha['tipo']);
            $preparadas[] = [
                'data' => $linha['data'],
                'descricao' => $linha['descricao'],
                'valor' => (float) $linha['valor'],
                'tipo' => $linha['tipo'],
                'categoria_id' => $categoriaId,
                'duplicada' => $duplicada,
                'ocorrencia' => $ocorrencia,
                'bruto' => $linha['bruto'],
            ];
        }

        $token = bin2hex(random_bytes(10));
        $_SESSION['importacao'][$token] = [
            'arquivo' => $nomeOriginal,
            'caminho' => $destino,
            'hash' => $hash,
            'banco' => $resultado['banco'],
            'conta_id' => $contaId,
            'linhas' => $preparadas,
            'duplicadas' => $duplicadas,
            'texto' => mb_substr($texto, 0, 40000),
            'criado' => time(),
        ];
        unset($_SESSION['extrato_debug']);

        flash(count($preparadas) . ' lançamento(s) encontrado(s) no PDF. Revise antes de importar.', 'info');
        redirecionar('importar.php?token=' . $token);
    }

    if ($acao === 'confirmar') {
        $token = param('token');
        $previa = $_SESSION['importacao'][$token] ?? null;
        if (!$previa) {
            flash('A prévia expirou. Envie o PDF novamente.', 'erro');
            redirecionar('importar.php');
        }

        $contaId = $previa['conta_id'] ?? null;
        $linhasPost = $_POST['linhas'] ?? [];
        $processar = [];
        $invalidas = 0;
        $jaNoBanco = [];

        foreach ((array) $linhasPost as $linha) {
            if (empty($linha['incluir'])) {
                continue;
            }
            $data = data_iso($linha['data'] ?? '');
            $descricao = trim((string) ($linha['descricao'] ?? ''));
            $valor = abs(parse_valor($linha['valor'] ?? ''));
            $tipo = ($linha['tipo'] ?? '') === TIPO_RECEITA ? TIPO_RECEITA : TIPO_DESPESA;
            $catId = (int) ($linha['categoria_id'] ?? 0) ?: null;
            $ocorrencia = max(1, (int) ($linha['ocorrencia'] ?? 1));

            if ($data === null || $descricao === '' || $valor <= 0) {
                $invalidas++;
                continue;
            }
            $cat = categoria_por_id($catId);
            if (!$cat || $cat['tipo'] !== $tipo) {
                $catId = sugerir_categoria($descricao, $tipo);
            }

            $base = chave_dedupe($data, $valor, $descricao, $contaId);
            if (!isset($jaNoBanco[$base])) {
                $jaNoBanco[$base] = contar_lancamentos_similares($data, $valor, $descricao, $contaId);
            }
            if ($ocorrencia <= $jaNoBanco[$base]) {
                $invalidas++;
                continue;
            }

            $processar[] = [
                'data' => $data,
                'descricao' => $descricao,
                'valor' => $valor,
                'tipo' => $tipo,
                'categoria_id' => $catId,
                'chave' => chave_dedupe($data, $valor, $descricao, $contaId, $ocorrencia),
            ];
        }

        if (!$processar) {
            flash('Nenhuma linha nova selecionada. AS linhas repetidas foram ignoradas.', 'erro');
            redirecionar('importar.php?token=' . $token);
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $stmtImp = $pdo->prepare('INSERT INTO importacoes (arquivo, banco, hash, conta_id, total, importados, ignorados)
                VALUES (?, ?, ?, ?, ?, 0, 0)');
            $stmtImp->execute([
                $previa['arquivo'] ?? 'extrato.pdf',
                $previa['banco'] ?? 'generico',
                $previa['hash'] ?? '',
                $contaId,
                count($processar),
            ]);
            $importacaoId = (int) $pdo->lastInsertId();

            $stmtIns = $pdo->prepare('INSERT OR IGNORE INTO lancamentos
                (data, descricao, valor, tipo, categoria_id, conta_id, origem, importacao_id, chave)
                VALUES (?, ?, ?, ?, ?, ?, \'pdf\', ?, ?)');
            $importados = 0;
            $ignorados = $invalidas;
            foreach ($processar as $linha) {
                $stmtIns->execute([
                    $linha['data'],
                    $linha['descricao'],
                    $linha['valor'],
                    $linha['tipo'],
                    $linha['categoria_id'],
                    $contaId,
                    $importacaoId,
                    $linha['chave'],
                ]);
                if ($stmtIns->rowCount() > 0) {
                    $importados++;
                } else {
                    $ignorados++;
                }
            }

            $stmtAtualiza = $pdo->prepare('UPDATE importacoes sET importados = ?, ignorados = ? WHERE id = ?');
            $stmtAtualiza->execute([$importados, $ignorados, $importacaoId]);
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Falha ao importar: ' . $ex->getMessage());
            flash($ex instanceof RuntimeException || $ex instanceof InvalidArgumentException ? $ex->getMessage() : 'Erro ao importar. Verifique o arquivo e tente novamente.', 'erro');
            redirecionar('importar.php?token=' . $token);
        }

        unset($_SESSION['importacao'][$token]);
        $primeiroMes = substr($processar[0]['data'], 0, 7);
        $mensagem = $importados . ' lançamento(s) importado(s).';
        if ($ignorados > 0) {
            $mensagem .= ' ' . $ignorados . ' linha(s) ignorada(s) por já existirem.';
        }
        flash($mensagem);
        redirecionar('lancamentos.php?mes=' . $primeiroMes);
    }

    if ($acao === 'cancelar') {
        $token = param('token');
        unset($_SESSION['importacao'][$token]);
        flash('Importação cancelada. O PDF continua salvo na pasta de extratos da sua conta.', 'info');
        redirecionar('importar.php');
    }
}

/* ---------------------------------------------------------------------- */
/* Tela                                                                   */
/* ---------------------------------------------------------------------- */

$token = param('token');
$previa = null;
if ($token !== '') {
    $previa = $_SESSION['importacao'][$token] ?? null;
    if (!$previa) {
        flash('A prévia expirou. Envie o PDF novamente.', 'erro');
        redirecionar('importar.php');
    }
}

$debug = null;
if (!$previa && !empty($_SESSION['extrato_debug'])) {
    $debug = $_SESSION['extrato_debug'];
    unset($_SESSION['extrato_debug']);
}

$contas = contas();
$contaPadrao = (int) ($contas[0]['id'] ?? 0);
$historico = db()->query("sELECT i.*, c.nome AS conta_nome FROM importacoes i
    LEFT JOIN contas c ON c.id = i.conta_id
    ORDER BY i.id DESC LIMIT 12")->fetchAll();

$titulo = 'Importar extrato';
$subtitulo = 'Traga os lançamentos do santander e do Mercado Pago em PDF';
$pagina = 'importar';
require __DIR__ . '/header.php';
?>

<div class="passos">
    <div class="passo <?= !$previa ? 'ativo' : 'feito' ?>"><span class="passo-num">1</span> Enviar PDF</div>
    <div class="passo <?= $previa ? 'ativo' : '' ?>"><span class="passo-num">2</span> Revisar lançamentos</div>
    <div class="passo"><span class="passo-num">3</span> Importar</div>
</div>

<?php if ($previa): ?>
    <?php
    $totalLinhas = count($previa['linhas']);
    $duplicadas = (int) ($previa['duplicadas'] ?? 0);
    $novas = $totalLinhas - $duplicadas;
    $contaEscolhida = conta_por_id($previa['conta_id'] ?? null);
    ?>
    <section class="card mb-18">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Revisar antes de importar</h2>
                <p class="card-sub"><?= e($previa['arquivo']) ?> · <?= e(nome_banco($previa['banco'])) ?><?= $contaEscolhida ? ' · ' . e($contaEscolhida['nome']) : '' ?></p>
            </div>
            <span class="badge badge-azul"><?= e(tamanho_legivel((int) @filesize($previa['caminho'] ?? ''))) ?></span>
        </div>

        <div class="resumo-previa">
            <div class="mini">
                <span>Encontrados</span>
                <strong><?= $totalLinhas ?></strong>
            </div>
            <div class="mini">
                <span>Novos</span>
                <strong class="texto-verde"><?= $novas ?></strong>
            </div>
            <div class="mini">
                <span>Já existem</span>
                <strong class="texto-vermelho"><?= $duplicadas ?></strong>
            </div>
        </div>

        <div class="aviso mb-18">
            <?= icone('check', 18) ?>
            <div>Confira data, descrição, valor e categoria. AS linhas marcadas como <strong>já existe</strong> ficam desmarcadas e não serão duplicadas.</div>
        </div>

        <form method="post" action="">
            <?= csrf_campo() ?>
            <input type="hidden" name="acao" value="confirmar">
            <input type="hidden" name="token" value="<?= e($token) ?>">

            <div class="tabela-scroll previa">
                <table class="tabela">
                    <thead>
                        <tr>
                            <th class="col-check"><input type="checkbox" id="previa-todos" title="Marcar todos"></th>
                            <th>Data</th>
                            <th>Descrição</th>
                            <th>Tipo</th>
                            <th>Categoria</th>
                            <th class="num">Valor</th>
                            <th>status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($previa['linhas'] as $i => $linha): ?>
                            <?php $dup = !empty($linha['duplicada']); ?>
                            <tr class="<?= $dup ? 'duplicada' : '' ?>">
                                <td class="col-check">
                                    <input class="linha-previa" type="checkbox" name="linhas[<?= $i ?>][incluir]" value="1"
                                           <?= $dup ? 'disabled' : 'checked' ?>>
                                </td>
                                <td><input class="inp-data" type="date" name="linhas[<?= $i ?>][data]" value="<?= e($linha['data']) ?>" required></td>
                                <td><input class="inp-desc" type="text" name="linhas[<?= $i ?>][descricao]" value="<?= e($linha['descricao']) ?>" maxlength="180" required></td>
                                <td>
                                    <select class="sel-tipo" name="linhas[<?= $i ?>][tipo]">
                                        <option value="despesa" <?= $linha['tipo'] === TIPO_DESPESA ? 'selected' : '' ?>>Despesa</option>
                                        <option value="receita" <?= $linha['tipo'] === TIPO_RECEITA ? 'selected' : '' ?>>Receita</option>
                                    </select>
                                </td>
                                <td><select class="sel-categoria" name="linhas[<?= $i ?>][categoria_id]"><?= opcoes_categorias((int) ($linha['categoria_id'] ?? 0)) ?></select></td>
                                <td><input class="inp-valor input-valor" type="text" name="linhas[<?= $i ?>][valor]" value="<?= e(number_format((float) $linha['valor'], 2, ',', '.')) ?>" required>
                                    <input type="hidden" name="linhas[<?= $i ?>][ocorrencia]" value="<?= (int) ($linha['ocorrencia'] ?? 1) ?>"></td>
                                <td>
                                    <?php if ($dup): ?>
                                        <span class="badge badge-amarelo">Já existe</span>
                                    <?php else: ?>
                                        <span class="badge badge-receita">Novo</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="flex entre centro gap-12 mt-18" style="flex-wrap:wrap">
                <span class="texto-mutado pequeno" data-previa-contagem></span>
                <div class="flex gap-8">
                    <a class="btn btn-fantasma" href="importar.php">Cancelar</a>
                    <button class="btn btn-primario" type="submit" id="btn-importar"><?= icone('importar', 16) ?> Importar selecionados</button>
                </div>
            </div>
        </form>

        <form method="post" action="" class="mt-8">
            <?= csrf_campo() ?>
            <input type="hidden" name="acao" value="cancelar">
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <button class="btn btn-fantasma btn-pequeno" type="submit">Descartar esta prévia</button>
        </form>

        <details class="texto-bruto">
            <summary>Ver texto extraído do PDF (para conferência)</summary>
            <pre><?= e($previa['texto'] ?? '') ?></pre>
        </details>
    </section>
<?php else: ?>
    <?php if ($debug): ?>
        <div class="aviso aviso-erro mb-18">
            <?= icone('alerta', 18) ?>
            <div>
                <strong>Não consegui interpretar <?= e($debug['arquivo']) ?>.</strong>
                <?= $debug['erro'] !== '' ? e($debug['erro']) : 'O texto foi extraído, mas nenhum lançamento foi reconhecido.' ?>
                salve este texto e me envie para eu calibrar o leitor deste banco.
            </div>
        </div>
    <?php endif; ?>

    <div class="grade-principal">
        <section class="card">
            <div class="card-cabecalho">
                <div>
                    <h2 class="card-titulo">Enviar extrato em PDF</h2>
                    <p class="card-sub">santander, Mercado Pago e outros bancos com texto selecionável.</p>
                </div>
                <?= icone('importar', 20) ?>
            </div>

            <form method="post" action="" enctype="multipart/form-data" class="form-grid" id="form-importar">
                <?= csrf_campo() ?>
                <input type="hidden" name="acao" value="analisar">
                <input type="hidden" name="texto_pdf" id="texto-pdf" value="">

                <label class="dropzone" id="dropzone" for="arquivo-pdf">
                    <span class="dropzone-icone"><?= icone('arquivo', 26) ?></span>
                    <strong>Arraste o PDF aqui ou clique para escolher</strong>
                    <small>Extrato de conta ou cartão em PDF (até 25 MB). O arquivo fica salvo na pasta de extratos da sua conta para consulta.</small>
                    <input class="escondido" type="file" id="arquivo-pdf" name="arquivo" accept="application/pdf,.pdf" required>
                    <span class="arquivo-escolhido" data-arquivo-nome></span>
                </label>

                <div class="linha-campos">
                    <div class="campo span-2">
                        <label for="imp-conta">Conta de destino</label>
                        <select id="imp-conta" name="conta_id" required>
                            <?php foreach ($contas as $c): ?>
                                <option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === $contaPadrao ? 'selected' : '' ?>><?= e($c['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="dica">se o banco não estiver na lista, cadastre em Contas primeiro.</span>
                    </div>
                </div>

                <div class="form-acoes">
                    <span class="texto-mutado pequeno" data-pdf-status></span>
                    <button class="btn btn-primario" type="submit"><?= icone('buscar', 16) ?> Analisar PDF</button>
                </div>
            </form>

            <?php if ($debug && $debug['texto'] !== ''): ?>
                <details class="texto-bruto" open>
                    <summary>Texto extraído do PDF</summary>
                    <pre><?= e($debug['texto']) ?></pre>
                </details>
            <?php endif; ?>
        </section>

        <section class="card">
            <div class="card-cabecalho">
                <div>
                    <h2 class="card-titulo">Como funciona</h2>
                    <p class="card-sub">O PDF é lido no navegador; o texto vai para o seu servidor.</p>
                </div>
                <?= icone('config', 20) ?>
            </div>
            <ul class="lista-limpa">
                <li class="item-lista">
                    <span class="item-icone"><?= icone('arquivo', 17) ?></span>
                    <div class="item-info">
                        <div class="item-desc">1. Envie o PDF</div>
                        <div class="item-meta">Baixe o extrato no site ou app do banco.</div>
                    </div>
                </li>
                <li class="item-lista">
                    <span class="item-icone"><?= icone('buscar', 17) ?></span>
                    <div class="item-info">
                        <div class="item-desc">2. Revise a leitura</div>
                        <div class="item-meta">O sistema mostra data, descrição e valor de cada linha.</div>
                    </div>
                </li>
                <li class="item-lista">
                    <span class="item-icone"><?= icone('check', 17) ?></span>
                    <div class="item-info">
                        <div class="item-desc">3. Importe sem duplicar</div>
                        <div class="item-meta">Lançamentos já existentes são identificados e ignorados.</div>
                    </div>
                </li>
                <li class="item-lista">
                    <span class="item-icone"><?= icone('alerta', 17) ?></span>
                    <div class="item-info">
                        <div class="item-desc">PDF digitalizado?</div>
                        <div class="item-meta">se for foto/scan, o texto não é extraído. Nesse caso, lance manualmente.</div>
                    </div>
                </li>
            </ul>
        </section>
    </div>

    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Importações recentes</h2>
                <p class="card-sub">Histórico dos PDFS processados</p>
            </div>
            <?= icone('lista', 20) ?>
        </div>

        <?php if (!$historico): ?>
            <div class="vazio"><strong>Nenhuma importação ainda.</strong>Envie o primeiro extrato acima.</div>
        <?php else: ?>
            <div class="tabela-scroll">
                <table class="tabela">
                    <thead>
                        <tr>
                            <th>Quando</th>
                            <th>Arquivo</th>
                            <th>Banco</th>
                            <th>Conta</th>
                            <th class="num">Encontrados</th>
                            <th class="num">Importados</th>
                            <th class="num">Ignorados</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($historico as $h): ?>
                            <tr>
                                <td class="col-data"><?= e(date('d/m/Y H:i', strtotime($h['criado_em']))) ?></td>
                                <td class="col-desc"><?= e($h['arquivo'] ?: '—') ?></td>
                                <td><span class="badge badge-neutro"><?= e(nome_banco($h['banco'] ?: 'generico')) ?></span></td>
                                <td class="texto-suave"><?= e($h['conta_nome'] ?: '—') ?></td>
                                <td class="num"><?= (int) $h['total'] ?></td>
                                <td class="num valor-positivo"><?= (int) $h['importados'] ?></td>
                                <td class="num texto-mutado"><?= (int) $h['ignorados'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php require __DIR__ . '/footer.php'; ?>
