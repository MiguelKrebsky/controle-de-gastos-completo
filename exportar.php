<?php
require_once __DIR__ . '/config.php';
require_login();

$ano = preg_match('/^\d{4}$/', (string) ($_GET['ano'] ?? '')) ? (string) $_GET['ano'] : '';
if ($ano !== '') {
    $mes = isset($_GET['mes']) && $_GET['mes'] !== '' ? (isset($_GET['mes']) && $_GET['mes'] === 'todos' ? 'todos' : mes_valido($_GET['mes'])) : 'todos';
} else {
    $mes = (isset($_GET['mes']) && $_GET['mes'] === 'todos') ? 'todos' : mes_valido($_GET['mes'] ?? date('Y-m'));
}
$tipo = in_array(param('tipo'), [TIPO_RECEITA, TIPO_DESPESA], true) ? param('tipo') : '';
$categoria = (int) ($_GET['categoria_id'] ?? 0);
$conta = (int) ($_GET['conta_id'] ?? 0);
$busca = trim((string) ($_GET['busca'] ?? ''));

$where = ["l.origem <> 'fatura_cartao'"];
$paras = [];
if ($ano !== '') {
    $where[] = 'substr(l.data, 1, 4) = ?';
    $paras[] = $ano;
} elseif ($mes !== 'todos') {
    $where[] = 'substr(l.data, 1, 7) = ?';
    $paras[] = $mes;
}
if ($tipo !== '') {
    $where[] = 'l.tipo = ?';
    $paras[] = $tipo;
}
if ($categoria > 0) {
    $where[] = 'l.categoria_id = ?';
    $paras[] = $categoria;
}
if ($conta > 0) {
    $where[] = 'l.conta_id = ?';
    $paras[] = $conta;
}
if ($busca !== '') {
    $where[] = '(l.descricao LIKE ? OR l.observacao LIKE ?)';
    $paras[] = '%' . $busca . '%';
    $paras[] = '%' . $busca . '%';
}
$wheresql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$stmt = db()->prepare("sELECT l.*, c.nome AS categoria_nome, ct.nome AS conta_nome
    FROM lancamentos l
    LEFT JOIN categorias c ON c.id = l.categoria_id
    LEFT JOIN contas ct ON ct.id = l.conta_id
    $wheresql
    ORDER BY l.data DESC, l.id DESC");
$stmt->execute($paras);

$nome = 'lancamentos-' . ($ano !== '' ? $ano : ($mes === 'todos' ? 'todos' : $mes)) . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $nome . '"');
header('Pragma: no-cache');

$saida = fopen('php://output', 'w');
fwrite($saida, "\xEF\xBB\xBF");
fputcsv($saida, ['Data', 'Descrição', 'Tipo', 'Categoria', 'Conta', 'Valor', 'Observação', 'Origem'], ';');

$seguro = static function ($texto) {
    $texto = (string) $texto;
    if ($texto !== '' && in_array($texto[0], ['=', '+', '-', '@'], true)) {
        return "'" . $texto;
    }
    return $texto;
};

while ($l = $stmt->fetch()) {
    $valor = $l['tipo'] === TIPO_DESPESA ? -(float) $l['valor'] : (float) $l['valor'];
    fputcsv($saida, [
        data_br($l['data']),
        $seguro($l['descricao']),
        $l['tipo'] === TIPO_RECEITA ? 'Receita' : 'Despesa',
        $seguro($l['categoria_nome'] ?: ''),
        $seguro($l['conta_nome'] ?: ''),
        number_format($valor, 2, ',', '.'),
        $seguro($l['observacao'] ?? ''),
        $seguro($l['origem'] ?? 'manual'),
    ], ';');
}

fclose($saida);
exit;
