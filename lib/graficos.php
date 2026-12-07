<?php
/**
 * Gráficos SVG gerados no servidor (funcionam 100% offline).
 */

function valor_curto(float $valor): string
{
    $abs = abs($valor);
    if ($abs >= 1000000) {
        return number_format($valor / 1000000, 1, ',', '.') . 'M';
    }
    if ($abs >= 1000) {
        $n = $valor / 1000;
        return number_format($n, $n >= 10 ? 0 : 1, ',', '.') . 'k';
    }
    return number_format($valor, 0, ',', '.');
}

function svg_barras(array $dados, int $largura = 680, int $altura = 260): string
{
    $esq = 56;
    $dir = 16;
    $topo = 28;
    $base = 38;
    $areaL = $largura - $esq - $dir;
    $areaA = $altura - $topo - $base;

    $max = 0.0;
    foreach ($dados as $d) {
        $max = max($max, (float) ($d['receita'] ?? 0), (float) ($d['despesa'] ?? 0));
    }
    if ($max <= 0) {
        $max = 100;
    }
    $max *= 1.12;

    $grid = '';
    for ($i = 0; $i <= 4; $i++) {
        $y = $topo + $areaA - ($areaA * $i / 4);
        $valor = $max * $i / 4;
        $grid .= '<line x1="' . $esq . '" y1="' . round($y, 1) . '" x2="' . ($largura - $dir) . '" y2="' . round($y, 1) . '" stroke="currentColor" stroke-opacity="0.08" stroke-width="1"/>';
        $grid .= '<text x="' . ($esq - 10) . '" y="' . round($y + 4, 1) . '" text-anchor="end" class="svg-eixo">' . e(valor_curto($valor)) . '</text>';
    }

    $n = max(1, count($dados));
    $banda = $areaL / $n;
    $barras = '';
    foreach ($dados as $i => $d) {
        $centro = $esq + $banda * ($i + 0.5);
        $receita = (float) ($d['receita'] ?? 0);
        $despesa = (float) ($d['despesa'] ?? 0);
        $lr = $banda * 0.34;
        $gap = $banda * 0.06;
        $xR = $centro - $gap / 2 - $lr;
        $xD = $centro + $gap / 2;
        $hR = $areaA * ($receita / $max);
        $hD = $areaA * ($despesa / $max);
        $yR = $topo + $areaA - $hR;
        $yD = $topo + $areaA - $hD;

        $barras .= '<rect x="' . round($xR, 1) . '" y="' . round($yR, 1) . '" width="' . round($lr, 1) . '" height="' . round(max(0, $hR), 1) . '" rx="4" fill="#22c55e"><title>Receitas: ' . e(moeda($receita)) . '</title></rect>';
        $barras .= '<rect x="' . round($xD, 1) . '" y="' . round($yD, 1) . '" width="' . round($lr, 1) . '" height="' . round(max(0, $hD), 1) . '" rx="4" fill="#f43f5e"><title>Despesas: ' . e(moeda($despesa)) . '</title></rect>';
        $barras .= '<text x="' . round($centro, 1) . '" y="' . ($altura - 14) . '" text-anchor="middle" class="svg-eixo">' . e((string) ($d['rotulo'] ?? '')) . '</text>';
    }

    $legenda = '<g class="svg-legenda">'
        . '<rect x="' . ($esq) . '" y="6" width="10" height="10" rx="2" fill="#22c55e"/>'
        . '<text x="' . ($esq + 16) . '" y="15" class="svg-eixo">Receitas</text>'
        . '<rect x="' . ($esq + 92) . '" y="6" width="10" height="10" rx="2" fill="#f43f5e"/>'
        . '<text x="' . ($esq + 108) . '" y="15" class="svg-eixo">Despesas</text>'
        . '</g>';

    return '<svg viewBox="0 0 ' . $largura . ' ' . $altura . '" role="img" aria-label="Gráfico de barras" preserveAspectRatio="xMidYMid meet">'
        . $grid . $barras . $legenda . '</svg>';
}

function svg_donut(array $fatias, float $total, int $tamanho = 220, float $espessura = 28): string
{
    $cx = $tamanho / 2;
    $cy = $tamanho / 2;
    $r = ($tamanho - $espessura) / 2 - 2;
    $partes = '';
    $angulo = 0.0;

    if ($total <= 0) {
        $partes = '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="none" stroke="currentColor" stroke-opacity="0.12" stroke-width="' . $espessura . '"/>';
    } else {
        foreach ($fatias as $f) {
            $valor = (float) ($f['total'] ?? 0);
            if ($valor <= 0) {
                continue;
            }
            $pct = $valor / $total * 100;
            $cor = $f['cor'] ?? '#64748b';
            $partes .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="none" stroke="' . e($cor) . '" stroke-width="' . $espessura . '" pathLength="100" stroke-dasharray="' . round($pct, 3) . ' ' . round(100 - $pct, 3) . '" transform="rotate(' . round($angulo - 90, 3) . ' ' . $cx . ' ' . $cy . ')"><title>' . e(($f['nome'] ?? 'Sem categoria') . ': ' . moeda($valor) . ' (' . round($pct, 1) . '%)') . '</title></circle>';
            $angulo += $pct * 3.6;
        }
    }

    $textoTotal = '<text x="' . $cx . '" y="' . ($cy - 4) . '" text-anchor="middle" class="svg-donut-rotulo">Gastos</text>'
        . '<text x="' . $cx . '" y="' . ($cy + 20) . '" text-anchor="middle" class="svg-donut-valor">' . e(moeda($total)) . '</text>';

    return '<svg viewBox="0 0 ' . $tamanho . ' ' . $tamanho . '" role="img" aria-label="Gráfico de categorias" class="svg-donut">' . $partes . $textoTotal . '</svg>';
}

function svg_area(array $pontos, int $largura = 680, int $altura = 200): string
{
    if (count($pontos) < 2) {
        return '<div class="vazio">Sem dados suficientes para o gráfico.</div>';
    }

    $esq = 54;
    $dir = 16;
    $topo = 18;
    $base = 28;
    $areaL = $largura - $esq - $dir;
    $areaA = $altura - $topo - $base;

    $valores = array_map(static fn($p) => (float) $p['valor'], $pontos);
    $min = min($valores);
    $max = max($valores);
    if ($min === $max) {
        $min -= 1;
        $max += 1;
    }
    $margem = ($max - $min) * 0.12;
    $min -= $margem;
    $max += $margem;

    $n = count($pontos);
    $coords = [];
    foreach ($pontos as $i => $p) {
        $x = $esq + ($n === 1 ? $areaL / 2 : $areaL * $i / ($n - 1));
        $y = $topo + $areaA - (($valores[$i] - $min) / ($max - $min)) * $areaA;
        $coords[] = [round($x, 1), round($y, 1), $p];
    }

    $linha = 'M ' . $coords[0][0] . ' ' . $coords[0][1];
    foreach (array_slice($coords, 1) as $c) {
        $linha .= ' L ' . $c[0] . ' ' . $c[1];
    }
    $area = $linha . ' L ' . $coords[$n - 1][0] . ' ' . ($topo + $areaA) . ' L ' . $coords[0][0] . ' ' . ($topo + $areaA) . ' Z';

    $grid = '';
    for ($i = 0; $i <= 3; $i++) {
        $y = $topo + $areaA - ($areaA * $i / 3);
        $valor = $min + ($max - $min) * $i / 3;
        $grid .= '<line x1="' . $esq . '" y1="' . round($y, 1) . '" x2="' . ($largura - $dir) . '" y2="' . round($y, 1) . '" stroke="currentColor" stroke-opacity="0.07"/>';
        $grid .= '<text x="' . ($esq - 10) . '" y="' . round($y + 4, 1) . '" text-anchor="end" class="svg-eixo">' . e(valor_curto($valor)) . '</text>';
    }

    $cor = $valores[$n - 1] >= 0 ? '#22c55e' : '#f43f5e';
    $pontosSvg = '';
    foreach ($coords as $c) {
        $pontosSvg .= '<circle cx="' . $c[0] . '" cy="' . $c[1] . '" r="3" fill="' . $cor . '"><title>Dia ' . e((string) $c[2]['rotulo']) . ': ' . e(moeda((float) $c[2]['valor'])) . '</title></circle>';
    }

    $rotulos = '';
    $passo = max(1, (int) floor($n / 6));
    for ($i = 0; $i < $n; $i += $passo) {
        $rotulos .= '<text x="' . $coords[$i][0] . '" y="' . ($altura - 8) . '" text-anchor="middle" class="svg-eixo">' . e((string) $coords[$i][2]['rotulo']) . '</text>';
    }

    return '<svg viewBox="0 0 ' . $largura . ' ' . $altura . '" role="img" aria-label="Evolução do saldo" preserveAspectRatio="xMidYMid meet">'
        . '<defs><linearGradient id="gradSaldo" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="' . $cor . '" stop-opacity="0.35"/><stop offset="100%" stop-color="' . $cor . '" stop-opacity="0"/></linearGradient></defs>'
        . $grid
        . '<path d="' . $area . '" fill="url(#gradSaldo)"/>'
        . '<path d="' . $linha . '" fill="none" stroke="' . $cor . '" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>'
        . $pontosSvg . $rotulos . '</svg>';
}
