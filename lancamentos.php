<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/cartoes.php';
require_login();

function url_lanc(array $mudancas = []): string
{
    $q = array_merge($_GET, $mudancas);
    foreach ($q as $k => $v) {
        if ($v === '' || $v === null || $v === 0 || $v === '0') {
            unset($q[$k]);
        }
    }
    return 'lancamentos.php' . ($q ? '?' . http_build_query($q) : '');
}

/* ---------------------------------------------------------------------- */
/* Ações (POST)                                                           */
/* ---------------------------------------------------------------------- */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $acao = param('acao');

    try {
        if ($acao === 'novo' || $acao === 'editar') {
            $id = (int) ($_POST['id'] ?? 0);
            $data = data_iso($_POST['data'] ?? '');
            $descricao = texto_limitado($_POST['descricao'] ?? '', 180);
            $valor = abs(parse_valor($_POST['valor'] ?? ''));
            $tipo = ($_POST['tipo'] ?? '') === TIPO_RECEITA ? TIPO_RECEITA : TIPO_DESPESA;
            $categoriaId = (int) ($_POST['categoria_id'] ?? 0) ?: null;
            $contaId = (int) ($_POST['conta_id'] ?? 0) ?: null;
            $observacao = texto_limitado($_POST['observacao'] ?? '', 250);
            $paiId = (int) ($_POST['pai_id'] ?? 0) ?: null;

            if ($data === null) {
                throw new InvalidArgumentException('Informe uma data válida.');
            }
            if ($descricao === '') {
                throw new InvalidArgumentException('A descrição é obrigatória.');
            }
            if ($valor <= 0) {
                throw new InvalidArgumentException('Informe um valor maior que zero.');
            }
            $categoria = $categoriaId !== null ? categoria_por_id($categoriaId) : null;
            if (!$categoria || $categoria['tipo'] !== $tipo) {
                $categoriaId = null;
            }
            if ($contaId !== null && !conta_por_id($contaId)) {
                $contaId = null;
            }
            if ($paiId !== null) {
                $pai = lancamento_por_id($paiId);
                if (!$pai || $pai['pai_id'] !== null) {
                    $paiId = null;
                }
            }

            if ($acao === 'novo') {
                $stmt = db()->prepare('INSERT INTO lancamentos
                    (data, descricao, valor, tipo, categoria_id, conta_id, observacao, origem, pai_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, \'manual\', ?)');
                $stmt->execute([$data, $descricao, $valor, $tipo, $categoriaId, $contaId, $observacao !== '' ? $observacao : null, $paiId]);
                flash('Lançamento adicionado com sucesso.');
            } else {
                if ($id <= 0) {
                    throw new InvalidArgumentException('Lançamento não encontrado.');
                }
                $original = lancamento_por_id($id);
                if (!$original) {
                    throw new InvalidArgumentException('Lançamento não encontrado.');
                }
                if (($original['origem'] ?? '') === 'fatura_cartao') {
                    throw new InvalidArgumentException('Pagamentos de fatura são alterados pela aba Cartões de crédito.');
                }
                if (!empty($original['cartao_id'])) {
                    $faturaOriginal = cartao_fatura_por_id((int) ($original['fatura_id'] ?? 0));
                    if ($faturaOriginal && (($faturaOriginal['status'] ?? '') === 'paga' || !empty($faturaOriginal['pago_em']))) {
                        throw new InvalidArgumentException('Essa compra pertence a uma fatura já paga.');
                    }
                }
                $stmt = db()->prepare('UPDATE lancamentos sET data = ?, descricao = ?, valor = ?, tipo = ?,
                    categoria_id = ?, conta_id = ?, observacao = ?, pai_id = ?, atualizado_em = datetime(\'now\',\'localtime\')
                    WHERE id = ?');
                $stmt->execute([$data, $descricao, $valor, $tipo, $categoriaId, $contaId, $observacao !== '' ? $observacao : null, $paiId, $id]);
                if (!empty($original['cartao_id'])) {
                    cartao_atribuir_lancamento($id);
                }
                flash('Lançamento atualizado.');
            }
        } elseif ($acao === 'excluir') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                throw new InvalidArgumentException('Lançamento não encontrado.');
            }
            $lancamento = lancamento_por_id($id);
            if ($lancamento && ($lancamento['origem'] ?? '') === 'fatura_cartao') {
                throw new InvalidArgumentException('Pagamentos de fatura são alterados pela aba Cartões de crédito.');
            }
            if ($lancamento && !empty($lancamento['cartao_id'])) {
                $fatura = cartao_fatura_por_id((int) ($lancamento['fatura_id'] ?? 0));
                if ($fatura && (($fatura['status'] ?? '') === 'paga' || !empty($fatura['pago_em']))) {
                    throw new InvalidArgumentException('Essa compra pertence a uma fatura já paga.');
                }
            }
            $stmt = db()->prepare('DELETE FROM lancamentos WHERE id = ?');
            $stmt->execute([$id]);
            flash('Lançamento excluído.');
        } elseif ($acao === 'lote') {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
            if (!$ids) {
                throw new InvalidArgumentException('selecione pelo menos um lançamento.');
            }
            $marcadores = implode(',', array_fill(0, count($ids), '?'));
            $acaoLote = (string) ($_POST['acao_lote'] ?? '');

            if ($acaoLote === 'excluir') {
                $stmt = db()->prepare("sELECT COUNT(*) FROM lancamentos
                    WHERE id IN ($marcadores) AND origem = 'fatura_cartao'");
                $stmt->execute($ids);
                if ((int) $stmt->fetchColumn() > 0) {
                    throw new InvalidArgumentException('Pagamentos de fatura são alterados pela aba Cartões de crédito.');
                }
                $stmt = db()->prepare("sELECT COUNT(*) FROM lancamentos
                    WHERE id IN ($marcadores) AND cartao_id IS NOT NULL
                      AND fatura_id IN (sELECT id FROM faturas_cartao WHERE status = 'paga')");
                $stmt->execute($ids);
                if ((int) $stmt->fetchColumn() > 0) {
                    throw new InvalidArgumentException('Há compras de faturas já pagas na seleção.');
                }
                $stmt = db()->prepare("DELETE FROM lancamentos WHERE id IN ($marcadores)");
                $stmt->execute($ids);
                flash(count($ids) . ' lançamento(s) excluído(s).');
            } elseif ($acaoLote === 'tipo_receita' || $acaoLote === 'tipo_despesa') {
                $stmt = db()->prepare("sELECT COUNT(*) FROM lancamentos WHERE id IN ($marcadores) AND cartao_id IS NOT NULL");
                $stmt->execute($ids);
                if ((int) $stmt->fetchColumn() > 0) {
                    throw new InvalidArgumentException('Compras de cartão são sempre despesas; edite pela aba Cartões de crédito.');
                }
                $novoTipo = $acaoLote === 'tipo_receita' ? TIPO_RECEITA : TIPO_DESPESA;
                $stmt = db()->prepare("UPDATE lancamentos sET tipo = ? WHERE id IN ($marcadores)");
                $stmt->execute(array_merge([$novoTipo], $ids));
                flash(count($ids) . ' lançamento(s) atualizado(s).');
            } elseif ($acaoLote === 'categoria') {
                $cat = (int) ($_POST['categoria_lote'] ?? 0);
                if ($cat <= 0) {
                    throw new InvalidArgumentException('Escolha a categoria de destino.');
                }
                $stmt = db()->prepare("UPDATE lancamentos sET categoria_id = ? WHERE id IN ($marcadores)");
                $stmt->execute(array_merge([$cat], $ids));
                flash('Categoria alterada em ' . count($ids) . ' lançamento(s).');
            } elseif ($acaoLote === 'conta') {
                $conta = (int) ($_POST['conta_lote'] ?? 0);
                if ($conta <= 0) {
                    throw new InvalidArgumentException('Escolha a conta de destino.');
                }
                $stmt = db()->prepare("sELECT COUNT(*) FROM lancamentos WHERE id IN ($marcadores) AND cartao_id IS NOT NULL");
                $stmt->execute($ids);
                if ((int) $stmt->fetchColumn() > 0) {
                    throw new InvalidArgumentException('A conta de compras de cartão é definida pela aba Cartões de crédito.');
                }
                $stmt = db()->prepare("UPDATE lancamentos sET conta_id = ? WHERE id IN ($marcadores)");
                $stmt->execute(array_merge([$conta], $ids));
                flash('Conta alterada em ' . count($ids) . ' lançamento(s).');
            } else {
                throw new InvalidArgumentException('Escolha uma ação em lote.');
            }
        }
    } catch (Throwable $ex) {
        error_log('Falha em lancamentos.php: ' . $ex->getMessage());
        flash($ex instanceof RuntimeException || $ex instanceof InvalidArgumentException ? $ex->getMessage() : 'Não foi possível concluir a operação. Tente novamente.', 'erro');
    }

    redirecionar(url_lanc(['p' => null]));
}

/* ---------------------------------------------------------------------- */
/* Filtros e consulta                                                     */
/* ---------------------------------------------------------------------- */

$mes = (isset($_GET['mes']) && $_GET['mes'] === 'todos') ? 'todos' : mes_valido($_GET['mes'] ?? date('Y-m'));
$tipoFiltro = in_array(param('tipo'), [TIPO_RECEITA, TIPO_DESPESA], true) ? param('tipo') : '';
$catFiltro = (int) ($_GET['categoria_id'] ?? 0);
$contaFiltro = (int) ($_GET['conta_id'] ?? 0);
$busca = trim((string) ($_GET['busca'] ?? ''));

$where = ['l.pai_id IS NULL', "l.origem <> 'fatura_cartao'"];
$paras = [];
if ($mes !== 'todos') {
    $where[] = 'substr(l.data, 1, 7) = ?';
    $paras[] = $mes;
}
if ($tipoFiltro !== '') {
    $where[] = 'l.tipo = ?';
    $paras[] = $tipoFiltro;
}
if ($catFiltro > 0) {
    $where[] = 'l.categoria_id = ?';
    $paras[] = $catFiltro;
}
if ($contaFiltro > 0) {
    $where[] = 'l.conta_id = ?';
    $paras[] = $contaFiltro;
}
if ($busca !== '') {
    $where[] = '(l.descricao LIKE ? OR l.observacao LIKE ?)';
    $paras[] = '%' . $busca . '%';
    $paras[] = '%' . $busca . '%';
}
$wheresql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$stmt = db()->prepare("sELECT COUNT(*) AS total,
        COALESCE(sUM(CASE WHEN l.pai_id IS NULL AND l.tipo = 'receita' THEN l.valor ELSE 0 END), 0) AS receitas,
        COALESCE(sUM(CASE WHEN l.pai_id IS NULL AND l.tipo = 'despesa' THEN l.valor ELSE 0 END), 0) AS despesas
    FROM lancamentos l $wheresql");
$stmt->execute($paras);
$resumo = $stmt->fetch() ?: ['total' => 0, 'receitas' => 0, 'despesas' => 0];
$total = (int) $resumo['total'];
$saldoFiltro = (float) $resumo['receitas'] - (float) $resumo['despesas'];

$porPagina = 40;
$paginaAtual = max(1, (int) ($_GET['p'] ?? 1));
$totalPaginas = max(1, (int) ceil($total / $porPagina));
$paginaAtual = min($paginaAtual, $totalPaginas);
$offset = ($paginaAtual - 1) * $porPagina;

$stmt = db()->prepare("sELECT l.*, c.nome AS categoria_nome, c.cor AS categoria_cor,
        ct.nome AS conta_nome, ct.cor AS conta_cor, ct.tipo AS conta_tipo
    FROM lancamentos l
    LEFT JOIN categorias c ON c.id = l.categoria_id
    LEFT JOIN contas ct ON ct.id = l.conta_id
    $wheresql
    ORDER BY l.data DESC, l.id DESC
    LIMIT $porPagina OFFSET $offset");
$stmt->execute($paras);
$lancamentos = $stmt->fetchAll();

// Agrupa filhos por pai para exibição expansível.
// Os filhos são buscados pelo vínculo, não pela data: assim o detalhamento
// pode ter a data real da compra, inclusive de outro mês.
$filhosPorPai = [];
if ($lancamentos) {
    $idsPais = array_map(static fn($l) => (int) $l['id'], $lancamentos);
    $marcadores = implode(',', array_fill(0, count($idsPais), '?'));
    $stmtFilhos = db()->prepare("sELECT l.*, c.nome AS categoria_nome, c.cor AS categoria_cor,
            ct.nome AS conta_nome, ct.cor AS conta_cor, ct.tipo AS conta_tipo
        FROM lancamentos l
        LEFT JOIN categorias c ON c.id = l.categoria_id
        LEFT JOIN contas ct ON ct.id = l.conta_id
        WHERE l.pai_id IN ($marcadores)
        ORDER BY l.data ASC, l.id ASC");
    $stmtFilhos->execute($idsPais);
    foreach ($stmtFilhos->fetchAll() as $f) {
        $filhosPorPai[(int) $f['pai_id']][] = $f;
    }
}

$hoje = date('Y-m-d');
$dataPadrao = $mes === 'todos' || $mes !== date('Y-m') ? (($mes === 'todos' ? date('Y-m') : $mes) . '-01') : $hoje;

$filtrosExport = array_filter([
    'mes' => $mes,
    'tipo' => $tipoFiltro,
    'categoria_id' => $catFiltro ?: null,
    'conta_id' => $contaFiltro ?: null,
    'busca' => $busca,
], static fn($v) => $v !== '' && $v !== null);
$linkExport = 'exportar.php?' . http_build_query($filtrosExport);

/* ---------------------------------------------------------------------- */
/* Layout                                                                 */
/* ---------------------------------------------------------------------- */

$titulo = 'Lançamentos';
$subtitulo = 'Cada entrada e saída do seu dinheiro';
$pagina = 'lancamentos';
require __DIR__ . '/header.php';
?>

<section class="card mb-18">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">Novo lançamento</h2>
            <p class="card-sub">Registre uma receita ou despesa avulsa.<?= !empty($_GET['pai_id']) ? ' (item vinculado ao lançamento #' . (int) $_GET['pai_id'] . ')' : '' ?></p>
            <?php if (!empty($_GET['pai_id'])): ?>
                <a class="btn btn-fantasma btn-pequeno" href="lancamentos.php#novo" title="Sair da vinculação">✕ Sair da vinculação</a>
                <p class="card-sub" style="margin-top:6px">Item de detalhamento: não entra nos totais nem no saldo. Pode usar a data real da compra, inclusive de outro mês.</p>
            <?php endif; ?>
        </div>
        <?= icone('mais', 20) ?>
    </div>

    <form method="post" class="form-grid" action="" id="novo">
        <?= csrf_campo() ?>
        <input type="hidden" name="acao" value="novo">
        <input type="hidden" name="pai_id" value="<?= (int) ($_GET['pai_id'] ?? 0) ?>">
        <div class="linha-campos">
            <div class="campo">
                <label for="novo-data">Data</label>
                <input type="date" id="novo-data" name="data" value="<?= e($dataPadrao) ?>" required>
            </div>
            <div class="campo span-2">
                <label for="novo-descricao">Descrição</label>
                <input type="text" id="novo-descricao" name="descricao" placeholder="Ex.: salário, mercado, internet..." required maxlength="180">
            </div>
            <div class="campo">
                <label for="novo-valor">Valor (R$)</label>
                <input class="input-valor" type="text" id="novo-valor" name="valor" placeholder="0,00" inputmode="decimal" required>
            </div>
            <div class="campo">
                <label for="novo-tipo">Tipo</label>
                <select id="novo-tipo" name="tipo">
                    <option value="despesa">Despesa</option>
                    <option value="receita">Receita</option>
                </select>
            </div>
            <div class="campo">
                <label for="novo-categoria">Categoria</label>
                <select id="novo-categoria" name="categoria_id"><?= opcoes_categorias() ?></select>
            </div>
            <div class="campo">
                <label for="novo-conta">Conta</label>
                <select id="novo-conta" name="conta_id"><?= opcoes_contas() ?></select>
            </div>
        </div>
        <div class="campo">
            <label for="novo-obs">Observação <span class="texto-mutado">(opcional)</span></label>
            <input type="text" id="novo-obs" name="observacao" placeholder="Algum detalhe a mais..." maxlength="250">
        </div>
        <div class="form-acoes">
            <button class="btn btn-primario" type="submit"><?= icone('mais', 16) ?> Adicionar lançamento</button>
        </div>
    </form>
</section>

<section class="card mb-18">
    <form method="get" class="filtros">
        <div class="campo">
            <label for="f-mes">Mês</label>
            <input class="auto-enviar" type="month" id="f-mes" name="mes" value="<?= e($mes === 'todos' ? date('Y-m') : $mes) ?>">
        </div>
        <div class="campo">
            <label for="f-tipo">Tipo</label>
            <select class="auto-enviar" id="f-tipo" name="tipo">
                <option value="">Todos</option>
                <option value="despesa" <?= $tipoFiltro === 'despesa' ? 'selected' : '' ?>>Despesas</option>
                <option value="receita" <?= $tipoFiltro === 'receita' ? 'selected' : '' ?>>Receitas</option>
            </select>
        </div>
        <div class="campo">
            <label for="f-categoria">Categoria</label>
            <select class="auto-enviar" id="f-categoria" name="categoria_id"><?= opcoes_categorias($catFiltro ?: null, null, true) ?></select>
        </div>
        <div class="campo">
            <label for="f-conta">Conta</label>
            <select class="auto-enviar" id="f-conta" name="conta_id"><?= opcoes_contas($contaFiltro ?: null, true) ?></select>
        </div>
        <div class="campo campo-busca">
            <label for="f-busca">Buscar</label>
            <?= icone('buscar', 16) ?>
            <input type="search" id="f-busca" name="busca" value="<?= e($busca) ?>" placeholder="Descrição ou observação">
        </div>
        <div class="campo campo-acao">
            <div class="flex gap-8">
                <button class="btn btn-secundario" type="submit"><?= icone('filtro', 15) ?> Filtrar</button>
                <a class="btn btn-fantasma" href="lancamentos.php">Limpar</a>
            </div>
        </div>
    </form>
    <div class="chips mt-14">
        <a class="chip <?= $mes === date('Y-m') ? 'ativo' : '' ?>" href="lancamentos.php?mes=<?= e(date('Y-m')) ?>">Mês atual</a>
        <a class="chip <?= $mes === 'todos' ? 'ativo' : '' ?>" href="lancamentos.php?mes=todos">Todos os meses</a>
        <?php if ($mes !== 'todos' && $mes !== date('Y-m')): ?>
            <span class="chip ativo"><?= e(mes_br($mes)) ?></span>
        <?php endif; ?>
        <span class="texto-mutado pequeno" style="margin-left:10px;align-self:center">Tipo:</span>
        <a class="chip <?= $tipoFiltro === '' ? 'ativo' : '' ?>" href="<?= e(url_lanc(['tipo' => null])) ?>">Todas</a>
        <a class="chip <?= $tipoFiltro === 'despesa' ? 'ativo' : '' ?>" href="<?= e(url_lanc(['tipo' => 'despesa'])) ?>">Despesas</a>
        <a class="chip <?= $tipoFiltro === 'receita' ? 'ativo' : '' ?>" href="<?= e(url_lanc(['tipo' => 'receita'])) ?>">Receitas</a>
    </div>
</section>

<section class="card">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">Lançamentos</h2>
            <p class="card-sub"><?= $total ?> registro(s)<?= $mes !== 'todos' ? ' em ' . e(mes_br($mes)) : '' ?></p>
        </div>
        <div class="flex gap-8 centro">
            <a class="btn btn-secundario btn-pequeno" href="<?= e($linkExport) ?>"><?= icone('baixar', 15) ?> CSV</a>
        </div>
    </div>

    <div class="resumo-previa">
        <div class="mini">
            <span>Receitas</span>
            <strong class="texto-verde"><?= e(moeda($resumo['receitas'])) ?></strong>
        </div>
        <div class="mini">
            <span>Despesas</span>
            <strong class="texto-vermelho"><?= e(moeda($resumo['despesas'])) ?></strong>
        </div>
        <div class="mini">
            <span>saldo do filtro</span>
            <strong class="<?= $saldoFiltro >= 0 ? 'texto-verde' : 'texto-vermelho' ?>"><?= e(moeda($saldoFiltro)) ?></strong>
        </div>
    </div>

    <form id="form-lote" method="post" action="">
        <?= csrf_campo() ?>
        <input type="hidden" name="acao" value="lote">
        <div class="barra-lote">
            <span class="contagem" id="lote-contagem">0 de 0 selecionado(s)</span>
            <div class="lote-acoes">
                <select name="acao_lote" required>
                    <option value="">Ação em lote...</option>
                    <option value="excluir">Excluir selecionados</option>
                    <option value="categoria">Mudar categoria</option>
                    <option value="conta">Mudar conta</option>
                    <option value="tipo_receita">Marcar como receita</option>
                    <option value="tipo_despesa">Marcar como despesa</option>
                </select>
                <select name="categoria_lote" title="Categoria de destino"><?= opcoes_categorias(null, null, false) ?></select>
                <select name="conta_lote" title="Conta de destino"><?= opcoes_contas() ?></select>
                <button class="btn btn-secundario btn-pequeno" type="submit">Aplicar</button>
            </div>
        </div>
    </form>

    <?php if (!$lancamentos): ?>
        <div class="vazio">
            <strong>Nenhum lançamento encontrado.</strong>
            Ajuste os filtros ou cadastre o primeiro lançamento acima.
        </div>
    <?php else: ?>
        <div class="tabela-scroll">
            <table class="tabela">
                <thead>
                    <tr>
                        <th class="col-check"><input type="checkbox" id="marcar-todos" title="Marcar todos"></th>
                        <th class="col-data">Data</th>
                        <th class="col-desc">Descrição</th>
                        <th>Tipo</th>
                        <th>Categoria</th>
                        <th>Conta</th>
                        <th class="num">Valor</th>
                        <th class="col-acoes">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lancamentos as $l): ?>
                        <?php
                        if (!empty($l['pai_id'])) {
                            continue; // filhos são exibidos sob o pai
                        }
                        $receita = $l['tipo'] === TIPO_RECEITA;
                        $corCat = $l['categoria_cor'] ?: '#64748b';
                        $temFilhos = !empty($filhosPorPai[$l['id']]);
                        $totalFilhos = 0.0;
                        if ($temFilhos) {
                            foreach ($filhosPorPai[$l['id']] as $f) {
                                $totalFilhos += (float) $f['valor'];
                            }
                        }
                        ?>
                        <tr class="linha-pai" id="pai-<?= (int) $l['id'] ?>" data-pai="<?= (int) $l['id'] ?>">
                            <td class="col-check">
                                <?php if ($temFilhos): ?>
                                    <button type="button" class="btn-expandir" data-expandir="<?= (int) $l['id'] ?>" title="Mostrar detalhes">▶</button>
                                <?php endif; ?>
                                <input class="item-lote" form="form-lote" type="checkbox" name="ids[]" value="<?= (int) $l['id'] ?>">
                            </td>
                            <td class="col-data"><?= e(data_br($l['data'])) ?></td>
                            <td class="col-desc">
                                <div class="desc-principal"><?= e($l['descricao']) ?> <span class="texto-suave pequeno">#<?= (int) $l['id'] ?></span></div>
                                <?php if (!empty($l['observacao'])): ?>
                                    <div class="desc-obs"><?= e($l['observacao']) ?></div>
                                <?php endif; ?>
                                <?php if (($l['origem'] ?? 'manual') === 'pdf'): ?>
                                    <span class="badge badge-neutro" title="Importado de um extrato PDF">PDF</span>
                                <?php endif; ?>
                                <?php if (!empty($l['cartao_id'])): ?>
                                    <span class="badge badge-violeta" title="Compra de cartão; edite na aba Cartões de crédito">Cartão</span>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge badge-<?= $receita ? 'receita' : 'despesa' ?>"><?= $receita ? 'Receita' : 'Despesa' ?></span></td>
                            <td>
                                <span class="categoria-marca">
                                    <span class="ponto" style="background: <?= e($corCat) ?>"></span>
                                    <?= e($l['categoria_nome'] ?: 'sem categoria') ?>
                                </span>
                            </td>
                            <td class="texto-suave"><?= e($l['conta_nome'] ?: '—') ?></td>
                            <td class="num <?= $receita ? 'valor-positivo' : 'valor-negativo' ?>">
                                <?= $receita ? '+' : '−' ?> <?= e(moeda($l['valor'])) ?>
                            </td>
                            <td class="col-acoes">
                                <?php if (($l['conta_tipo'] ?? '') === 'cartao' && empty($l['cartao_id'])): ?>
                                    <a class="btn-icone" href="lancamentos.php?pai_id=<?= (int) $l['id'] ?>#novo" title="Adicionar item"><?= icone('mais', 14) ?></a>
                                <?php endif; ?>
                                <button class="btn-icone" type="button" data-editar="#editar-<?= (int) $l['id'] ?>" title="Editar"><?= icone('editar', 16) ?></button>
                                <form method="post" action="" style="display:inline">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="acao" value="excluir">
                                    <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                                    <button class="btn-icone btn-perigo-icone" type="submit" title="Excluir"
                                            data-confirmar="Excluir o lançamento &quot;<?= e($l['descricao']) ?>&quot;?"><?= icone('excluir', 16) ?></button>
                                </form>
                            </td>
                        </tr>
                        <tr class="edit-row" id="editar-<?= (int) $l['id'] ?>" hidden>
                            <td colspan="8">
                                <form method="post" class="form-grid" action="">
                                    <?= csrf_campo() ?>
                                    <input type="hidden" name="acao" value="editar">
                                    <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                                    <input type="hidden" name="pai_id" value="<?= (int) ($l['pai_id'] ?? 0) ?>">
                                    <div class="linha-campos">
                                        <div class="campo">
                                            <label>Data</label>
                                            <input type="date" name="data" value="<?= e($l['data']) ?>" required>
                                        </div>
                                        <div class="campo span-2">
                                            <label>Descrição</label>
                                            <input type="text" name="descricao" value="<?= e($l['descricao']) ?>" required maxlength="180">
                                        </div>
                                        <div class="campo">
                                            <label>Valor (R$)</label>
                                            <input class="input-valor" type="text" name="valor" value="<?= e(number_format((float) $l['valor'], 2, ',', '.')) ?>" required>
                                        </div>
                                        <div class="campo">
                                            <label>Tipo</label>
                                            <select name="tipo">
                                                <option value="despesa" <?= $l['tipo'] === TIPO_DESPESA ? 'selected' : '' ?>>Despesa</option>
                                                <option value="receita" <?= $l['tipo'] === TIPO_RECEITA ? 'selected' : '' ?>>Receita</option>
                                            </select>
                                        </div>
                                        <div class="campo">
                                            <label>Categoria</label>
                                            <select name="categoria_id"><?= opcoes_categorias((int) $l['categoria_id']) ?></select>
                                        </div>
                                        <div class="campo">
                                            <label>Conta</label>
                                            <select name="conta_id"><?= opcoes_contas((int) $l['conta_id']) ?></select>
                                        </div>
                                    </div>
                                    <div class="campo">
                                        <label>Observação</label>
                                        <input type="text" name="observacao" value="<?= e($l['observacao'] ?? '') ?>" maxlength="250">
                                    </div>
                                    <div class="form-acoes">
                                        <button class="btn btn-secundario" type="button" data-editar="#editar-<?= (int) $l['id'] ?>">Cancelar</button>
                                        <button class="btn btn-primario" type="submit"><?= icone('check', 16) ?> salvar</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                        <?php if ($temFilhos): ?>
                            <?php foreach ($filhosPorPai[$l['id']] as $f): ?>
                                <?php $rf = $f['tipo'] === TIPO_RECEITA; ?>
                                <tr class="linha-filho linha-filho-<?= (int) $l['id'] ?>" hidden>
                                    <td class="col-check"></td>
                                    <td class="col-data"><?= e(data_br($f['data'])) ?></td>
                                    <td class="col-desc">
                                        <div class="desc-principal" style="padding-left:18px">↳ <?= e($f['descricao']) ?> <span class="texto-suave pequeno">#<?= (int) $f['id'] ?></span></div>
                                    </td>
                                    <td><span class="badge badge-<?= $rf ? 'receita' : 'despesa' ?>"><?= $rf ? 'Receita' : 'Despesa' ?></span></td>
                                    <td>
                                        <span class="categoria-marca">
                                            <span class="ponto" style="background: <?= e($f['categoria_cor'] ?: '#64748b') ?>"></span>
                                            <?= e($f['categoria_nome'] ?: 'sem categoria') ?>
                                        </span>
                                    </td>
                                    <td class="texto-suave"><?= e($f['conta_nome'] ?: '—') ?></td>
                                    <td class="num <?= $rf ? 'valor-positivo' : 'valor-negativo' ?>">
                                        <?= $rf ? '+' : '-' ?> <?= e(moeda($f['valor'])) ?>
                                    </td>
                                    <td class="col-acoes">
                                        <button class="btn-icone btn-icone-mini" type="button" data-editar="#editar-<?= (int) $f['id'] ?>" title="Editar"><?= icone('editar', 14) ?></button>
                                        <form method="post" action="" style="display:inline">
                                            <?= csrf_campo() ?>
                                            <input type="hidden" name="acao" value="excluir">
                                            <input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
                                            <button class="btn-icone btn-icone-mini btn-perigo-icone" type="submit" title="Excluir"
                                                    data-confirmar="Excluir o item &quot;<?= e($f['descricao']) ?>&quot;?"><?= icone('excluir', 14) ?></button>
                                        </form>
                                    </td>
                                </tr>
                                <tr class="edit-row linha-filho linha-filho-<?= (int) $l['id'] ?>" id="editar-<?= (int) $f['id'] ?>" hidden>
                                    <td colspan="8">
                                        <form method="post" class="form-grid" action="">
                                            <?= csrf_campo() ?>
                                            <input type="hidden" name="acao" value="editar">
                                            <input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
                                            <input type="hidden" name="pai_id" value="<?= (int) ($f['pai_id'] ?? 0) ?>">
                                            <div class="linha-campos">
                                                <div class="campo">
                                                    <label>Data</label>
                                                    <input type="date" name="data" value="<?= e($f['data']) ?>" required>
                                                </div>
                                                <div class="campo span-2">
                                                    <label>Descrição</label>
                                                    <input type="text" name="descricao" value="<?= e($f['descricao']) ?>" required maxlength="180">
                                                </div>
                                                <div class="campo">
                                                    <label>Valor (R$)</label>
                                                    <input class="input-valor" type="text" name="valor" value="<?= e(number_format((float) $f['valor'], 2, ',', '.')) ?>" required>
                                                </div>
                                                <div class="campo">
                                                    <label>Tipo</label>
                                                    <select name="tipo">
                                                        <option value="despesa" <?= $f['tipo'] === TIPO_DESPESA ? 'selected' : '' ?>>Despesa</option>
                                                        <option value="receita" <?= $f['tipo'] === TIPO_RECEITA ? 'selected' : '' ?>>Receita</option>
                                                    </select>
                                                </div>
                                                <div class="campo">
                                                    <label>Categoria</label>
                                                    <select name="categoria_id"><?= opcoes_categorias((int) $f['categoria_id']) ?></select>
                                                </div>
                                                <div class="campo">
                                                    <label>Conta</label>
                                                    <select name="conta_id"><?= opcoes_contas((int) $f['conta_id']) ?></select>
                                                </div>
                                            </div>
                                            <div class="campo">
                                                <label>Observação</label>
                                                <input type="text" name="observacao" value="<?= e($f['observacao'] ?? '') ?>" maxlength="250">
                                            </div>
                                            <div class="form-acoes">
                                                <button class="btn btn-secundario" type="button" data-editar="#editar-<?= (int) $f['id'] ?>">Cancelar</button>
                                                <button class="btn btn-primario" type="submit"><?= icone('check', 16) ?> salvar</button>
                                            </div>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="linha-filho linha-filho-<?= (int) $l['id'] ?> linha-total-filho" hidden>
                                <td colspan="6" class="texto-suave" style="padding-left:34px">Total dos itens (informativo, não somado)</td>
                                <td class="num valor-negativo"><?= e(moeda($totalFilhos)) ?></td>
                                <td></td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPaginas > 1): ?>
            <div class="paginacao">
                <span>Página <?= $paginaAtual ?> de <?= $totalPaginas ?> · <?= $total ?> registro(s)</span>
                <div class="paginas">
                    <?php if ($paginaAtual > 1): ?>
                        <a href="<?= e(url_lanc(['p' => $paginaAtual - 1])) ?>" title="Anterior"><?= icone('esquerda', 15) ?></a>
                    <?php endif; ?>
                    <?php
                    $inicio = max(1, $paginaAtual - 2);
                    $fim = min($totalPaginas, $paginaAtual + 2);
                    for ($i = $inicio; $i <= $fim; $i++):
                        if ($i === $paginaAtual):
                            ?><span class="pag atual"><?= $i ?></span><?php
                        else:
                            ?><a href="<?= e(url_lanc(['p' => $i])) ?>"><?= $i ?></a><?php
                        endif;
                    endfor;
                    ?>
                    <?php if ($paginaAtual < $totalPaginas): ?>
                        <a href="<?= e(url_lanc(['p' => $paginaAtual + 1])) ?>" title="Próxima"><?= icone('direita', 15) ?></a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<script>
document.querySelectorAll('[data-expandir]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var id = this.getAttribute('data-expandir');
        var filhos = document.querySelectorAll('.linha-filho-' + id);
        var aberto = this.textContent === '▼';
        filhos.forEach(function (tr) { tr.hidden = aberto || tr.classList.contains('edit-row'); });
        this.textContent = aberto ? '▶' : '▼';
    });
});
</script>
<?php require __DIR__ . '/footer.php'; ?>
