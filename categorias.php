<?php
require_once __DIR__ . '/config.php';
require_login();

$mes = mes_valido($_GET['mes'] ?? date('Y-m'));
$voltar = 'categorias.php?mes=' . $mes;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $acao = param('acao');

    try {
        if ($acao === 'nova' || $acao === 'editar') {
            $id = (int) ($_POST['id'] ?? 0);
            $nome = texto_limitado($_POST['nome'] ?? '', 60);
            $tipo = ($_POST['tipo'] ?? '') === TIPO_RECEITA ? TIPO_RECEITA : TIPO_DESPESA;
            $cor = (string) ($_POST['cor'] ?? '#64748b');
            $ativo = isset($_POST['ativo']) ? 1 : 0;

            if ($nome === '') {
                throw new InvalidArgumentException('Informe o nome da categoria.');
            }
            if (!preg_match('/^#[0-9a-f]{6}$/i', $cor)) {
                $cor = '#64748b';
            }

            if ($acao === 'nova') {
                $ordem = (int) db()->query('sELECT COALESCE(MAX(ordem), 0) + 1 FROM categorias')->fetchColumn();
                $stmt = db()->prepare('INSERT INTO categorias (nome, tipo, cor, ativo, ordem) VALUES (?, ?, ?, ?, ?)');
                $stmt->execute([$nome, $tipo, $cor, $ativo, $ordem]);
                flash('Categoria criada.');
            } else {
                if ($id <= 0) {
                    throw new InvalidArgumentException('Categoria não encontrada.');
                }
                $stmt = db()->prepare('UPDATE categorias sET nome = ?, cor = ?, ativo = ? WHERE id = ?');
                $stmt->execute([$nome, $cor, $ativo, $id]);
                flash('Categoria atualizada.');
            }
        } elseif ($acao === 'excluir') {
            $id = (int) ($_POST['id'] ?? 0);
            $stmt = db()->prepare('sELECT COUNT(*) FROM lancamentos WHERE categoria_id = ?');
            $stmt->execute([$id]);
            if ((int) $stmt->fetchColumn() > 0) {
                throw new InvalidArgumentException('Essa categoria já tem lançamentos. Desative-a em vez de excluir.');
            }
            $stmt = db()->prepare('DELETE FROM categorias WHERE id = ?');
            $stmt->execute([$id]);
            flash('Categoria excluída.');
        } elseif ($acao === 'orcamento') {
            $cat = (int) ($_POST['categoria_id'] ?? 0);
            $valor = parse_valor($_POST['valor'] ?? '');
            $mesOrc = mes_valido($_POST['mes'] ?? $mes);
            if ($cat <= 0) {
                throw new InvalidArgumentException('Categoria inválida.');
            }
            if ($valor <= 0) {
                $stmt = db()->prepare('DELETE FROM orcamentos WHERE categoria_id = ? AND mes = ?');
                $stmt->execute([$cat, $mesOrc]);
                flash('Orçamento removido.');
            } else {
                $stmt = db()->prepare('INSERT INTO orcamentos (categoria_id, mes, valor) VALUES (?, ?, ?)
                    ON CONFLICT(categoria_id, mes) DO UPDATE sET valor = excluded.valor');
                $stmt->execute([$cat, $mesOrc, $valor]);
                flash('Orçamento salvo.');
            }
        }
    } catch (Throwable $ex) {
        error_log('Falha em categorias.php: ' . $ex->getMessage());
        $mensagem = $ex instanceof RuntimeException || $ex instanceof InvalidArgumentException ? $ex->getMessage() : 'Não foi possível concluir a operação. Tente novamente.';
        if (str_contains($ex->getMessage(), 'UNIQUE')) {
            $mensagem = 'Já existe uma categoria com esse nome e tipo.';
        }
        flash($mensagem, 'erro');
    }

    redirecionar($voltar);
}

$stmt = db()->query('sELECT c.*,
        (sELECT COUNT(*) FROM lancamentos l WHERE l.categoria_id = c.id) AS usos
    FROM categorias c
    ORDER BY c.tipo DESC, c.ordem, c.nome');
$todas = $stmt->fetchAll();

$stmt = db()->prepare('sELECT categoria_id, valor FROM orcamentos WHERE mes = ?');
$stmt->execute([$mes]);
$orcamentos = [];
foreach ($stmt->fetchAll() as $o) {
    $orcamentos[(int) $o['categoria_id']] = (float) $o['valor'];
}

$stmt = db()->prepare("sELECT categoria_id, sUM(valor) AS total FROM lancamentos
    WHERE substr(data, 1, 7) = ? AND tipo = 'despesa' AND pai_id IS NULL AND origem <> 'fatura_cartao' GROUP BY categoria_id");
$stmt->execute([$mes]);
$gastos = [];
foreach ($stmt->fetchAll() as $g) {
    $gastos[(int) $g['categoria_id']] = (float) $g['total'];
}

$despesas = array_values(array_filter($todas, static fn($c) => $c['tipo'] === TIPO_DESPESA));
$receitas = array_values(array_filter($todas, static fn($c) => $c['tipo'] === TIPO_RECEITA));
$totalOrcado = array_sum($orcamentos);

$titulo = 'Categorias e orçamentos';
$subtitulo = 'Organize seus gastos e defina limites mensais';
$pagina = 'categorias';
require __DIR__ . '/header.php';
?>

<div class="flex entre centro gap-12 mb-18" style="flex-wrap:wrap">
    <div class="mes-seletor">
        <a class="btn-icone" href="categorias.php?mes=<?= e(mes_anterior($mes)) ?>" title="Mês anterior"><?= icone('esquerda', 16) ?></a>
        <form method="get" action="categorias.php">
            <input class="auto-enviar" type="month" name="mes" value="<?= e($mes) ?>" aria-label="Mês do orçamento">
        </form>
        <a class="btn-icone" href="categorias.php?mes=<?= e(mes_seguinte($mes)) ?>" title="Próximo Mês"><?= icone('direita', 16) ?></a>
    </div>
    <span class="badge badge-azul">Orçamentos de <?= e(mes_br($mes)) ?> · total <?= e(moeda($totalOrcado)) ?></span>
</div>

<section class="card mb-18">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">Nova categoria</h2>
            <p class="card-sub">Crie categorias para separar melhor seus gastos e receitas.</p>
        </div>
        <?= icone('mais', 20) ?>
    </div>

    <form method="post" action="" class="form-grid">
        <?= csrf_campo() ?>
        <input type="hidden" name="acao" value="nova">
        <div class="linha-campos">
            <div class="campo span-2">
                <label for="cat-nome">Nome</label>
                <input type="text" id="cat-nome" name="nome" placeholder="Ex.: Academia, streaming, Combustível..." required maxlength="60">
            </div>
            <div class="campo">
                <label for="cat-tipo">Tipo</label>
                <select id="cat-tipo" name="tipo">
                    <option value="despesa">Despesa</option>
                    <option value="receita">Receita</option>
                </select>
            </div>
            <div class="campo">
                <label for="cat-cor">Cor</label>
                <input type="color" id="cat-cor" name="cor" value="#22c55e" style="height:41px;padding:4px">
            </div>
            <div class="campo campo-check" style="justify-content:flex-end;padding-bottom:9px">
                <input type="checkbox" id="cat-ativa" name="ativo" value="1" checked>
                <label for="cat-ativa">Ativa</label>
            </div>
        </div>
        <div class="form-acoes">
            <button class="btn btn-primario" type="submit"><?= icone('mais', 16) ?> Criar categoria</button>
        </div>
    </form>
</section>

<section class="card mb-18">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">Categorias de despesa</h2>
            <p class="card-sub">Defina o orçamento de <?= e(mes_br($mes)) ?> direto na tabela.</p>
        </div>
        <?= icone('seta-baixo', 20) ?>
    </div>

    <div class="tabela-scroll">
        <table class="tabela">
            <thead>
                <tr>
                    <th>Categoria</th>
                    <th>Lançamentos</th>
                    <th>Orçamento do mês</th>
                    <th class="col-acoes">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($despesas as $c): ?>
                    <?php
                    $orcado = $orcamentos[(int) $c['id']] ?? 0.0;
                    $gasto = $gastos[(int) $c['id']] ?? 0.0;
                    $inativa = (int) $c['ativo'] === 0;
                    ?>
                    <tr>
                        <td>
                            <span class="categoria-marca">
                                <span class="ponto" style="background: <?= e($c['cor']) ?>"></span>
                                <strong><?= e($c['nome']) ?></strong>
                                <?php if ($inativa): ?><span class="badge badge-neutro">inativa</span><?php endif; ?>
                            </span>
                        </td>
                        <td class="texto-suave"><?= (int) $c['usos'] ?></td>
                        <td>
                            <form method="post" action="" class="form-inline" style="gap:6px">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="orcamento">
                                <input type="hidden" name="categoria_id" value="<?= (int) $c['id'] ?>">
                                <input type="hidden" name="mes" value="<?= e($mes) ?>">
                                <input class="input-valor" type="text" name="valor" inputmode="decimal"
                                       value="<?= $orcado > 0 ? e(number_format($orcado, 2, ',', '.')) : '' ?>"
                                       placeholder="sem limite" style="width:118px;padding:7px 9px">
                                <button class="btn btn-secundario btn-pequeno" type="submit" title="salvar orçamento"><?= icone('check', 14) ?></button>
                                <span class="dica" style="white-space:nowrap">gasto <?= e(moeda($gasto)) ?></span>
                            </form>
                        </td>
                        <td class="col-acoes">
                            <button class="btn-icone" type="button" data-editar="#cat-<?= (int) $c['id'] ?>" title="Editar"><?= icone('editar', 16) ?></button>
                            <form method="post" action="" style="display:inline">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="excluir">
                                <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                <button class="btn-icone btn-perigo-icone" type="submit" title="Excluir"
                                        data-confirmar="Excluir a categoria &quot;<?= e($c['nome']) ?>&quot;?"><?= icone('excluir', 16) ?></button>
                            </form>
                        </td>
                    </tr>
                    <tr class="edit-row" id="cat-<?= (int) $c['id'] ?>" hidden>
                        <td colspan="4">
                            <form method="post" action="" class="form-grid">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="editar">
                                <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                <div class="linha-campos">
                                    <div class="campo span-2">
                                        <label>Nome</label>
                                        <input type="text" name="nome" value="<?= e($c['nome']) ?>" required maxlength="60">
                                    </div>
                                    <div class="campo">
                                        <label>Cor</label>
                                        <input type="color" name="cor" value="<?= e($c['cor']) ?>" style="height:41px;padding:4px">
                                    </div>
                                    <div class="campo campo-check" style="justify-content:flex-end;padding-bottom:9px">
                                        <input type="checkbox" id="ativa-<?= (int) $c['id'] ?>" name="ativo" value="1" <?= (int) $c['ativo'] === 1 ? 'checked' : '' ?>>
                                        <label for="ativa-<?= (int) $c['id'] ?>">Ativa</label>
                                    </div>
                                </div>
                                <div class="form-acoes">
                                    <button class="btn btn-secundario" type="button" data-editar="#cat-<?= (int) $c['id'] ?>">Cancelar</button>
                                    <button class="btn btn-primario" type="submit"><?= icone('check', 16) ?> salvar</button>
                                </div>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$despesas): ?>
                    <tr><td colspan="4"><div class="vazio">Nenhuma categoria de despesa.</div></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">Categorias de receita</h2>
            <p class="card-sub">salário, freelance, reembolsos e outros ganhos.</p>
        </div>
        <?= icone('seta-cima', 20) ?>
    </div>

    <div class="tabela-scroll">
        <table class="tabela">
            <thead>
                <tr>
                    <th>Categoria</th>
                    <th>Lançamentos</th>
                    <th class="col-acoes">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($receitas as $c): ?>
                    <?php $inativa = (int) $c['ativo'] === 0; ?>
                    <tr>
                        <td>
                            <span class="categoria-marca">
                                <span class="ponto" style="background: <?= e($c['cor']) ?>"></span>
                                <strong><?= e($c['nome']) ?></strong>
                                <?php if ($inativa): ?><span class="badge badge-neutro">inativa</span><?php endif; ?>
                            </span>
                        </td>
                        <td class="texto-suave"><?= (int) $c['usos'] ?></td>
                        <td class="col-acoes">
                            <button class="btn-icone" type="button" data-editar="#cat-<?= (int) $c['id'] ?>" title="Editar"><?= icone('editar', 16) ?></button>
                            <form method="post" action="" style="display:inline">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="excluir">
                                <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                <button class="btn-icone btn-perigo-icone" type="submit" title="Excluir"
                                        data-confirmar="Excluir a categoria &quot;<?= e($c['nome']) ?>&quot;?"><?= icone('excluir', 16) ?></button>
                            </form>
                        </td>
                    </tr>
                    <tr class="edit-row" id="cat-<?= (int) $c['id'] ?>" hidden>
                        <td colspan="3">
                            <form method="post" action="" class="form-grid">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="editar">
                                <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                <div class="linha-campos">
                                    <div class="campo span-2">
                                        <label>Nome</label>
                                        <input type="text" name="nome" value="<?= e($c['nome']) ?>" required maxlength="60">
                                    </div>
                                    <div class="campo">
                                        <label>Cor</label>
                                        <input type="color" name="cor" value="<?= e($c['cor']) ?>" style="height:41px;padding:4px">
                                    </div>
                                    <div class="campo campo-check" style="justify-content:flex-end;padding-bottom:9px">
                                        <input type="checkbox" id="ativa-<?= (int) $c['id'] ?>" name="ativo" value="1" <?= (int) $c['ativo'] === 1 ? 'checked' : '' ?>>
                                        <label for="ativa-<?= (int) $c['id'] ?>">Ativa</label>
                                    </div>
                                </div>
                                <div class="form-acoes">
                                    <button class="btn btn-secundario" type="button" data-editar="#cat-<?= (int) $c['id'] ?>">Cancelar</button>
                                    <button class="btn btn-primario" type="submit"><?= icone('check', 16) ?> salvar</button>
                                </div>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$receitas): ?>
                    <tr><td colspan="3"><div class="vazio">Nenhuma categoria de receita.</div></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php require __DIR__ . '/footer.php'; ?>
