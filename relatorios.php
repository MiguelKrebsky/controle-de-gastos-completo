<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/graficos.php';
require_login();

$anoAtual = (int) date('Y');
$ano = (int) ($_GET['ano'] ?? $anoAtual);
if ($ano < 2000 || $ano > 2100) {
    $ano = $anoAtual;
}
$inicio = sprintf('%04d-01-01', $ano);
$fim = sprintf('%04d-12-31', $ano);

$stmt = db()->prepare("sELECT
        COALESCE(sUM(CASE WHEN tipo = 'receita' THEN valor ELSE 0 END), 0) AS receitas,
        COALESCE(sUM(CASE WHEN tipo = 'despesa' THEN valor ELSE 0 END), 0) AS despesas,
        COUNT(*) AS total
    FROM lancamentos WHERE data BETWEEN ? AND ? AND pai_id IS NULL AND origem <> 'fatura_cartao'");
$stmt->execute([$inicio, $fim]);
$resumoAno = $stmt->fetch() ?: ['receitas' => 0, 'despesas' => 0, 'total' => 0];
$receitasAno = (float) $resumoAno['receitas'];
$despesasAno = (float) $resumoAno['despesas'];
$saldoAno = $receitasAno - $despesasAno;
$economiaAno = $receitasAno > 0 ? ($saldoAno / $receitasAno) * 100 : 0.0;

$stmt = db()->prepare("sELECT substr(data, 1, 7) AS mes,
        COALESCE(sUM(CASE WHEN tipo = 'receita' THEN valor ELSE 0 END), 0) AS receitas,
        COALESCE(sUM(CASE WHEN tipo = 'despesa' THEN valor ELSE 0 END), 0) AS despesas
    FROM lancamentos WHERE data BETWEEN ? AND ? AND pai_id IS NULL AND origem <> 'fatura_cartao'
    GROUP BY substr(data, 1, 7) ORDER BY mes");
$stmt->execute([$inicio, $fim]);
$mapaMeses = [];
foreach ($stmt->fetchAll() as $linha) {
    $mapaMeses[$linha['mes']] = $linha;
}

$serie = [];
$tabela = [];
$acumulado = 0.0;
$mesesComDados = 0;
for ($m = 1; $m <= 12; $m++) {
    $chave = sprintf('%04d-%02d', $ano, $m);
    $r = $mapaMeses[$chave] ?? ['receitas' => 0, 'despesas' => 0];
    $receita = (float) $r['receitas'];
    $despesa = (float) $r['despesas'];
    $saldo = $receita - $despesa;
    $acumulado += $saldo;
    if ($receita > 0 || $despesa > 0) {
        $mesesComDados++;
    }
    $serie[] = ['rotulo' => mes_curto($chave), 'receita' => $receita, 'despesa' => $despesa];
    $tabela[] = [
        'mes' => $chave,
        'receitas' => $receita,
        'despesas' => $despesa,
        'saldo' => $saldo,
        'acumulado' => $acumulado,
        'economia' => $receita > 0 ? ($saldo / $receita) * 100 : null,
    ];
}

$stmt = db()->prepare("sELECT c.id, c.nome, c.cor, COALESCE(sUM(l.valor), 0) AS total
    FROM lancamentos l
    LEFT JOIN categorias c ON c.id = l.categoria_id
    WHERE l.tipo = 'despesa' AND l.pai_id IS NULL AND l.origem <> 'fatura_cartao' AND l.data BETWEEN ? AND ?
    GROUP BY l.categoria_id ORDER BY total DESC");
$stmt->execute([$inicio, $fim]);
$categoriasAno = $stmt->fetchAll();

$fatias = [];
$somaCategorias = 0.0;
foreach ($categoriasAno as $cat) {
    $somaCategorias += (float) $cat['total'];
}
$acumuladoCat = 0.0;
foreach ($categoriasAno as $indice => $cat) {
    if ($indice < 7) {
        $fatias[] = [
            'nome' => $cat['nome'] ?: 'sem categoria',
            'total' => (float) $cat['total'],
            'cor' => $cat['cor'] ?: '#64748b',
        ];
        $acumuladoCat += (float) $cat['total'];
    }
}
if (count($categoriasAno) > 7) {
    $fatias[] = ['nome' => 'Outras categorias', 'total' => max(0, $somaCategorias - $acumuladoCat), 'cor' => '#475569'];
}

$stmt = db()->prepare("sELECT ct.nome, ct.cor,
        COALESCE(sUM(CASE WHEN l.tipo = 'receita' THEN l.valor ELSE 0 END), 0) AS receitas,
        COALESCE(sUM(CASE WHEN l.tipo = 'despesa' THEN l.valor ELSE 0 END), 0) AS despesas
    FROM lancamentos l
    JOIN contas ct ON ct.id = l.conta_id
    WHERE l.data BETWEEN ? AND ? AND l.pai_id IS NULL AND l.origem <> 'fatura_cartao'
    GROUP BY ct.id ORDER BY (receitas - despesas) DESC");
$stmt->execute([$inicio, $fim]);
$porConta = $stmt->fetchAll();

$titulo = 'Relatórios';
$subtitulo = 'Visão anual das suas finanças';
$pagina = 'relatorios';
require __DIR__ . '/header.php';
?>

<div class="flex entre centro gap-12 mb-18" style="flex-wrap:wrap">
    <div class="mes-seletor">
        <a class="btn-icone" href="relatorios.php?ano=<?= $ano - 1 ?>" title="Ano anterior"><?= icone('esquerda', 16) ?></a>
        <form method="get" action="relatorios.php">
            <input class="auto-enviar" type="number" name="ano" min="2000" max="2100" value="<?= $ano ?>" style="width:92px;text-align:center" aria-label="Ano">
        </form>
        <a class="btn-icone" href="relatorios.php?ano=<?= $ano + 1 ?>" title="Próximo ano"><?= icone('direita', 16) ?></a>
    </div>
    <div class="flex gap-8 centro">
        <a class="btn btn-secundario" href="exportar.php?ano=<?= $ano ?>"><?= icone('baixar', 16) ?> Exportar CSV</a>
        <a class="btn btn-fantasma" href="relatorios.php?ano=<?= $anoAtual ?>">Ano atual</a>
    </div>
</div>

<div class="grade-stats">
    <article class="stat stat-receita">
        <div class="stat-topo">
            <span class="stat-rotulo">Receitas em <?= $ano ?></span>
            <span class="stat-icone"><?= icone('seta-cima', 18) ?></span>
        </div>
        <div class="stat-valor"><?= e(moeda($receitasAno)) ?></div>
        <div class="stat-extra"><span><?= $resumoAno['total'] ?> lançamentos no ano</span></div>
    </article>

    <article class="stat stat-despesa">
        <div class="stat-topo">
            <span class="stat-rotulo">Despesas em <?= $ano ?></span>
            <span class="stat-icone"><?= icone('seta-baixo', 18) ?></span>
        </div>
        <div class="stat-valor"><?= e(moeda($despesasAno)) ?></div>
        <div class="stat-extra"><span>Média de <?= e(moeda($despesasAno / max(1, $mesesComDados))) ?> por mês ativo</span></div>
    </article>

    <article class="stat stat-economia">
        <div class="stat-topo">
            <span class="stat-rotulo">saldo do ano</span>
            <span class="stat-icone"><?= icone('tendencia', 18) ?></span>
        </div>
        <div class="stat-valor <?= $saldoAno >= 0 ? 'texto-verde' : 'texto-vermelho' ?>"><?= e(moeda($saldoAno)) ?></div>
        <div class="stat-extra">
            <span class="tendencia <?= $economiaAno >= 0 ? 'tendencia-alta' : 'tendencia-baixa' ?>"><?= e(number_format($economiaAno, 1, ',', '.')) ?>%</span>
            <span>do que você recebeu</span>
        </div>
    </article>

    <article class="stat stat-saldo">
        <div class="stat-topo">
            <span class="stat-rotulo">Meses com movimento</span>
            <span class="stat-icone"><?= icone('calendario', 18) ?></span>
        </div>
        <div class="stat-valor"><?= $mesesComDados ?> <span class="texto-mutado" style="font-size:14px;font-weight:500">de 12</span></div>
        <div class="stat-extra"><span>Meses com receitas ou despesas</span></div>
    </article>
</div>

<section class="card mb-18">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">Receitas x Despesas em <?= $ano ?></h2>
            <p class="card-sub">Comparativo mês a mês</p>
        </div>
        <?= icone('relatorios', 20) ?>
    </div>
    <div class="grafico"><?= svg_barras($serie, 900, 280) ?></div>
</section>

<div class="grade-principal">
    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Resumo mês a mês</h2>
                <p class="card-sub">Clique no mês para abrir o painel</p>
            </div>
        </div>
        <div class="tabela-scroll">
            <table class="tabela">
                <thead>
                    <tr>
                        <th>Mês</th>
                        <th class="num">Receitas</th>
                        <th class="num">Despesas</th>
                        <th class="num">saldo</th>
                        <th class="num">Acumulado</th>
                        <th class="num">%</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tabela as $linha): ?>
                        <tr>
                            <td><a href="index.php?mes=<?= e($linha['mes']) ?>"><?= e(mes_br($linha['mes'])) ?></a></td>
                            <td class="num valor-positivo"><?= e(moeda($linha['receitas'])) ?></td>
                            <td class="num valor-negativo"><?= e(moeda($linha['despesas'])) ?></td>
                            <td class="num <?= $linha['saldo'] >= 0 ? 'valor-positivo' : 'valor-negativo' ?>"><?= e(moeda($linha['saldo'])) ?></td>
                            <td class="num texto-suave"><?= e(moeda($linha['acumulado'])) ?></td>
                            <td class="num texto-mutado"><?= $linha['economia'] === null ? '—' : e(number_format($linha['economia'], 1, ',', '.')) . '%' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Despesas por categoria</h2>
                <p class="card-sub">Todo o ano de <?= $ano ?></p>
            </div>
        </div>
        <?php if ($fatias): ?>
            <div class="donut-area">
                <div class="grafico"><?= svg_donut($fatias, $somaCategorias) ?></div>
                <ul class="donut-legenda">
                    <?php foreach ($fatias as $f): ?>
                        <?php $pct = $somaCategorias > 0 ? ((float) $f['total'] / $somaCategorias) * 100 : 0; ?>
                        <li>
                            <span class="legenda-cor" style="background: <?= e($f['cor']) ?>"></span>
                            <span class="legenda-nome"><?= e($f['nome']) ?></span>
                            <span class="legenda-valor"><?= e(moeda($f['total'])) ?></span>
                            <span class="legenda-pct"><?= e(number_format($pct, 0, ',', '.')) ?>%</span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php else: ?>
            <div class="vazio">Nenhuma despesa registrada em <?= $ano ?>.</div>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">Movimentação por conta</h2>
            <p class="card-sub">Quanto passou por cada conta em <?= $ano ?></p>
        </div>
        <?= icone('contas', 20) ?>
    </div>

    <?php if (!$porConta): ?>
        <div class="vazio"><strong>sem movimentação no ano.</strong>OS lançamentos com conta vinculada aparecem aqui.</div>
    <?php else: ?>
        <div class="tabela-scroll">
            <table class="tabela">
                <thead>
                    <tr>
                        <th>Conta</th>
                        <th class="num">Entradas</th>
                        <th class="num">saídas</th>
                        <th class="num">saldo no ano</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($porConta as $c): ?>
                        <?php $saldoConta = (float) $c['receitas'] - (float) $c['despesas']; ?>
                        <tr>
                            <td>
                                <span class="categoria-marca">
                                    <span class="ponto" style="background: <?= e($c['cor']) ?>"></span>
                                    <strong><?= e($c['nome']) ?></strong>
                                </span>
                            </td>
                            <td class="num valor-positivo"><?= e(moeda($c['receitas'])) ?></td>
                            <td class="num valor-negativo"><?= e(moeda($c['despesas'])) ?></td>
                            <td class="num <?= $saldoConta >= 0 ? 'valor-positivo' : 'valor-negativo' ?>"><?= e(moeda($saldoConta)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/footer.php'; ?>
