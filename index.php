<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/graficos.php';
require_login();

$mes = mes_atual();
$mesAnterior = mes_anterior($mes);
$hoje = date('Y-m-d');
$mesHoje = date('Y-m');

$resumo = resumo_mes($mes);
$anterior = resumo_mes($mesAnterior);

$receitas = (float) $resumo['receitas'];
$despesas = (float) $resumo['despesas'];
$saldoMes = (float) $resumo['saldo'];
$saldoAnterior = saldo_anterior_mes($mes);
$saldoAcumulado = $saldoAnterior + $saldoMes;

$diasNoMes = (int) date('t', strtotime($mes . '-01'));
$diasDecorridos = $mes === $mesHoje ? max(1, (int) date('j')) : ($mes < $mesHoje ? $diasNoMes : 1);
$mediaDiaria = $despesas / $diasDecorridos;
$previsao = $mediaDiaria * $diasNoMes;

$variacao = static function (float $atual, float $antes): ?float {
    if ($antes <= 0.009) {
        return null;
    }
    return (($atual - $antes) / $antes) * 100;
};
$varReceitas = $variacao($receitas, (float) $anterior['receitas']);
$varDespesas = $variacao($despesas, (float) $anterior['despesas']);

/* Série dos últimos 6 meses */
$serie = [];
for ($i = 5; $i >= 0; $i--) {
    $m = DateTime::createFromFormat('Y-m-d', $mes . '-01');
    $m->modify("-$i month");
    $chave = $m->format('Y-m');
    $r = resumo_mes($chave);
    $serie[] = [
        'rotulo' => mes_curto($chave),
        'receita' => (float) $r['receitas'],
        'despesa' => (float) $r['despesas'],
    ];
}

/* Donut de despesas */
$porCategoria = despesas_por_categoria($mes);
$fatias = [];
$somaCategorias = 0.0;
foreach ($porCategoria as $cat) {
    $somaCategorias += (float) $cat['total'];
}
$acumulado = 0.0;
foreach ($porCategoria as $indice => $cat) {
    if ($indice < 6) {
        $fatias[] = [
            'nome' => $cat['nome'] ?: 'sem categoria',
            'total' => (float) $cat['total'],
            'cor' => $cat['cor'] ?: '#64748b',
        ];
        $acumulado += (float) $cat['total'];
    }
}
if (count($porCategoria) > 6) {
    $fatias[] = [
        'nome' => 'Outras categorias',
        'total' => max(0, $somaCategorias - $acumulado),
        'cor' => '#475569',
    ];
}

/* Evolução do saldo dentro do mês */
$stmt = db()->prepare("sELECT data, sUM(CASE WHEN tipo = 'receita' THEN valor ELSE -valor END) AS liquido
    FROM lancamentos WHERE substr(data, 1, 7) = ? AND pai_id IS NULL AND cartao_id IS NULL GROUP BY data ORDER BY data");
$stmt->execute([$mes]);
$porDia = [];
foreach ($stmt->fetchAll() as $linha) {
    $porDia[$linha['data']] = (float) $linha['liquido'];
}

$saldoAntes = $saldoAnterior;

$limiteDia = $mes === $mesHoje ? (int) date('j') : $diasNoMes;
$pontos = [];
$saldoCorrente = $saldoAntes;
for ($dia = 1; $dia <= $limiteDia; $dia++) {
    $iso = sprintf('%s-%02d', $mes, $dia);
    $saldoCorrente += $porDia[$iso] ?? 0;
    $pontos[] = ['rotulo' => (string) $dia, 'valor' => $saldoCorrente];
}

/* Orçamentos */
$orcamentos = orcamentos_do_mes($mes);
$estourou = 0;
foreach ($orcamentos as $o) {
    if ((float) $o['gasto'] > (float) $o['orcado']) {
        $estourou++;
    }
}

/* Lançamentos recentes e maiores gastos */
$stmt = db()->prepare("sELECT l.*, c.nome AS categoria_nome, c.cor AS categoria_cor, ct.nome AS conta_nome
    FROM lancamentos l
    LEFT JOIN categorias c ON c.id = l.categoria_id
    LEFT JOIN contas ct ON ct.id = l.conta_id
    WHERE substr(l.data, 1, 7) = ? AND l.pai_id IS NULL AND l.origem <> 'fatura_cartao'
    ORDER BY l.data DESC, l.id DESC LIMIT 8");
$stmt->execute([$mes]);
$recentes = $stmt->fetchAll();

$stmt = db()->prepare("sELECT l.*, c.nome AS categoria_nome, c.cor AS categoria_cor
    FROM lancamentos l
    LEFT JOIN categorias c ON c.id = l.categoria_id
    WHERE l.tipo = 'despesa' AND l.pai_id IS NULL AND l.origem <> 'fatura_cartao' AND substr(l.data, 1, 7) = ?
    ORDER BY l.valor DESC LIMIT 5");
$stmt->execute([$mes]);
$maiores = $stmt->fetchAll();

$titulo = 'Painel';
$subtitulo = mes_br($mes) . ' · visão geral do seu dinheiro';
$pagina = 'painel';
require __DIR__ . '/header.php';
?>

<div class="flex entre centro gap-12 mb-18" style="flex-wrap:wrap">
    <div class="mes-seletor">
        <a class="btn-icone" href="index.php?mes=<?= e(mes_anterior($mes)) ?>" title="Mês anterior"><?= icone('esquerda', 16) ?></a>
        <form method="get" action="index.php">
            <input class="auto-enviar" type="month" name="mes" value="<?= e($mes) ?>" aria-label="Mês">
        </form>
        <a class="btn-icone" href="index.php?mes=<?= e(mes_seguinte($mes)) ?>" title="Próximo Mês"><?= icone('direita', 16) ?></a>
    </div>
    <div class="flex gap-8 centro">
        <a class="btn btn-secundario" href="importar.php"><?= icone('importar', 16) ?><span>Importar extrato</span></a>
        <a class="btn btn-primario" href="lancamentos.php?mes=<?= e($mes) ?>"><?= icone('mais', 16) ?><span>Novo lançamento</span></a>
    </div>
</div>

<?php if ($estourou > 0): ?>
    <div class="aviso aviso-atencao mb-18">
        <?= icone('alerta', 18) ?>
        <div><strong><?= $estourou ?></strong> orçamento(s) estourado(s) em <?= e(mes_br($mes)) ?>. Veja os detalhes no card de orçamentos.</div>
    </div>
<?php endif; ?>

<?php if ((int) $resumo['total'] === 0): ?>
    <div class="aviso mb-18">
        <?= icone('calendario', 18) ?>
        <div>
            Nenhum lançamento em <strong><?= e(mes_br($mes)) ?></strong>.
            <a href="importar.php">Importe um extrato em PDF</a> ou
            <a href="lancamentos.php?mes=<?= e($mes) ?>">cadastre manualmente</a>.
        </div>
    </div>
<?php endif; ?>

<div class="grade-stats">
    <article class="stat stat-receita">
        <div class="stat-topo">
            <span class="stat-rotulo">Receitas</span>
            <span class="stat-icone"><?= icone('seta-cima', 18) ?></span>
        </div>
        <div class="stat-valor"><?= e(moeda($receitas)) ?></div>
        <div class="stat-extra">
            <?php if ($varReceitas === null): ?>
                <span class="texto-mutado">sem base no Mês anterior</span>
            <?php else: ?>
                <span class="tendencia <?= $varReceitas >= 0 ? 'tendencia-alta' : 'tendencia-baixa' ?>">
                    <?= icone($varReceitas >= 0 ? 'seta-cima' : 'seta-baixo', 12) ?><?= e(number_format(abs($varReceitas), 1, ',', '.')) ?>%
                </span>
                <span>vs. Mês anterior</span>
            <?php endif; ?>
        </div>
    </article>

    <article class="stat stat-despesa">
        <div class="stat-topo">
            <span class="stat-rotulo">Despesas</span>
            <span class="stat-icone"><?= icone('seta-baixo', 18) ?></span>
        </div>
        <div class="stat-valor"><?= e(moeda($despesas)) ?></div>
        <div class="stat-extra">
            <?php if ($varDespesas === null): ?>
                <span class="texto-mutado">sem base no Mês anterior</span>
            <?php else: ?>
                <span class="tendencia <?= $varDespesas <= 0 ? 'tendencia-alta' : 'tendencia-baixa' ?>">
                    <?= icone($varDespesas <= 0 ? 'seta-baixo' : 'seta-cima', 12) ?><?= e(number_format(abs($varDespesas), 1, ',', '.')) ?>%
                </span>
                <span>vs. Mês anterior</span>
            <?php endif; ?>
        </div>
    </article>

    <article class="stat stat-acumulado">
        <div class="stat-topo">
            <span class="stat-rotulo">Saldo acumulado</span>
            <span class="stat-icone"><?= icone('tendencia', 18) ?></span>
        </div>
        <div class="stat-valor <?= $saldoAcumulado >= 0 ? 'texto-verde' : 'texto-vermelho' ?>"><?= e(moeda($saldoAcumulado)) ?></div>
        <div class="stat-extra">
            <span>resultado do mês: <strong class="<?= $saldoMes >= 0 ? 'texto-verde' : 'texto-vermelho' ?>"><?= e(moeda($saldoMes)) ?></strong></span>
        </div>
    </article>

    <article class="stat stat-anterior">
        <div class="stat-topo">
            <span class="stat-rotulo">Saldo anterior</span>
            <span class="stat-icone"><?= icone('calendario', 18) ?></span>
        </div>
        <div class="stat-valor <?= $saldoAnterior >= 0 ? 'texto-verde' : 'texto-vermelho' ?>"><?= e(moeda($saldoAnterior)) ?></div>
        <div class="stat-extra"><span>até o fim de <?= e(mes_br($mesAnterior)) ?></span></div>
    </article>

    <article class="stat stat-previsao">
        <div class="stat-topo">
            <span class="stat-rotulo">Gasto médio / dia</span>
            <span class="stat-icone"><?= icone('calendario', 18) ?></span>
        </div>
        <div class="stat-valor"><?= e(moeda($mediaDiaria)) ?></div>
        <div class="stat-extra"><span>Previsão de <strong class="texto-suave"><?= e(moeda($previsao)) ?></strong> no mês</span></div>
    </article>

</div>

<div class="grade-principal">
    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Receitas x Despesas</h2>
                <p class="card-sub">Últimos 6 meses</p>
            </div>
            <?= icone('relatorios', 20) ?>
        </div>
        <div class="grafico"><?= svg_barras($serie) ?></div>
    </section>

    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Para onde foi o dinheiro</h2>
                <p class="card-sub"><?= e(mes_br($mes)) ?></p>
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
            <div class="vazio"><strong>Nenhuma despesa no mês.</strong>Quando você lançar gastos, a divisão por categoria aparece aqui.</div>
        <?php endif; ?>
    </section>
</div>

<div class="grade-principal">
    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Evolução do saldo</h2>
                <p class="card-sub">Dia a dia em <?= e(mes_br($mes)) ?></p>
            </div>
            <?= icone('tendencia', 20) ?>
        </div>
        <div class="grafico"><?= svg_area($pontos) ?></div>
    </section>

    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Orçamentos do Mês</h2>
                <p class="card-sub">Quanto você planejou gastar</p>
            </div>
            <a class="btn btn-fantasma btn-pequeno" href="categorias.php?mes=<?= e($mes) ?>">Gerenciar</a>
        </div>

        <?php if (!$orcamentos): ?>
            <div class="vazio">
                <strong>Nenhum orçamento definido.</strong>
                <a href="categorias.php?mes=<?= e($mes) ?>">Defina limites por categoria</a> e acompanhe aqui.
            </div>
        <?php else: ?>
            <?php foreach ($orcamentos as $o): ?>
                <?php
                $gasto = (float) $o['gasto'];
                $orcado = (float) $o['orcado'];
                $pct = $orcado > 0 ? ($gasto / $orcado) * 100 : 0;
                $classe = $pct > 100 ? 'excedida' : ($pct >= 80 ? 'alerta' : '');
                ?>
                <div class="orcamento">
                    <div class="orcamento-topo">
                        <span class="orcamento-nome">
                            <span class="ponto" style="background: <?= e($o['cor']) ?>"></span>
                            <?= e($o['nome']) ?>
                        </span>
                        <span class="orcamento-valores">
                            <strong><?= e(moeda($gasto)) ?></strong> de <?= e(moeda($orcado)) ?>
                        </span>
                    </div>
                    <div class="barra <?= $classe ?>"><span style="width: <?= e(number_format(min(100, $pct), 1, '.', '')) ?>%"></span></div>
                    <?php if ($pct > 100): ?>
                        <div class="orcamento-alerta">Estourou <?= e(moeda($gasto - $orcado)) ?> do limite.</div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</div>

<div class="grade-dupla">
    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Lançamentos recentes</h2>
                <p class="card-sub">Últimos registros do Mês</p>
            </div>
            <a class="btn btn-fantasma btn-pequeno" href="lancamentos.php?mes=<?= e($mes) ?>">Ver todos</a>
        </div>

        <?php if (!$recentes): ?>
            <div class="vazio">Nada por aqui ainda.</div>
        <?php else: ?>
            <ul class="lista-limpa">
                <?php foreach ($recentes as $l): ?>
                    <?php $receita = $l['tipo'] === TIPO_RECEITA; ?>
                    <li class="item-lista">
                        <span class="item-icone <?= $receita ? 'receita' : 'despesa' ?>">
                            <?= icone($receita ? 'seta-cima' : 'seta-baixo', 17) ?>
                        </span>
                        <div class="item-info">
                            <div class="item-desc"><?= e($l['descricao']) ?></div>
                            <div class="item-meta">
                                <?= e(data_curta($l['data'])) ?> ·
                                <?= e($l['categoria_nome'] ?: 'sem categoria') ?>
                                <?= $l['conta_nome'] ? ' · ' . e($l['conta_nome']) : '' ?>
                            </div>
                        </div>
                        <span class="item-valor <?= $receita ? 'valor-positivo' : 'valor-negativo' ?>">
                            <?= $receita ? '+' : '−' ?><?= e(moeda($l['valor'])) ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo">Maiores gastos</h2>
                <p class="card-sub">AS 5 despesas mais altas do mês</p>
            </div>
            <?= icone('filtro', 19) ?>
        </div>

        <?php if (!$maiores): ?>
            <div class="vazio">Nenhuma despesa registrada em <?= e(mes_br($mes)) ?>.</div>
        <?php else: ?>
            <ul class="lista-limpa">
                <?php foreach ($maiores as $indice => $l): ?>
                    <li class="item-lista">
                        <span class="item-icone despesa"><?= $indice + 1 ?>º</span>
                        <div class="item-info">
                            <div class="item-desc"><?= e($l['descricao']) ?></div>
                            <div class="item-meta">
                                <?= e(data_curta($l['data'])) ?> · <?= e($l['categoria_nome'] ?: 'sem categoria') ?>
                            </div>
                        </div>
                        <span class="item-valor valor-negativo">−<?= e(moeda($l['valor'])) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/footer.php'; ?>
