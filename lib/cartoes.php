<?php
/**
 * Regras da aba Cartões.
 *
 * Compra de cartão é despesa por competência (mês da compra).
 * A fatura só afeta o caixa quando é paga, com um lançamento normal
 * na conta de pagamento e origem "fatura_cartao".
 */

require_once __DIR__ . '/../config.php';

function cartao_por_id(?int $id): ?array
{
    if (!$id) {
        return null;
    }
    $stmt = db()->prepare("sELECT * FROM contas WHERE id = ? AND tipo = 'cartao'");
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function cartoes_listar(bool $somenteAtivos = false): array
{
    $sql = "sELECT * FROM contas WHERE tipo = 'cartao'";
    if ($somenteAtivos) {
        $sql .= ' AND ativo = 1';
    }
    $sql .= ' ORDER BY ativo DESC, ordem, nome';
    return db()->query($sql)->fetchAll();
}

function cartao_dia_valido($dia): int
{
    return max(1, min(31, (int) $dia));
}

function cartao_datas_ciclo(array $cartao, ?string $data = null): array
{
    $data = $data ?: date('Y-m-d');
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', substr($data, 0, 10));
    if (!$dt) {
        throw new InvalidArgumentException('Data da compra inválida.');
    }

    $fechamentoDia = cartao_dia_valido($cartao['fechamento_dia'] ?? 1);
    $vencimentoDia = cartao_dia_valido($cartao['vencimento_dia'] ?? 10);
    $ano = (int) $dt->format('Y');
    $mes = (int) $dt->format('n');
    $dia = (int) $dt->format('j');
    $ultimoDia = (int) $dt->format('t');
    $fechamentoNoMes = min($fechamentoDia, $ultimoDia);

    if ($dia <= $fechamentoNoMes) {
        $fechamento = $dt->setDate($ano, $mes, $fechamentoNoMes);
    } else {
        $proximo = $dt->modify('first day of next month');
        $anoProximo = (int) $proximo->format('Y');
        $mesProximo = (int) $proximo->format('n');
        $ultimoProximo = (int) $proximo->format('t');
        $fechamento = $proximo->setDate($anoProximo, $mesProximo, min($fechamentoDia, $ultimoProximo));
    }

    $baseVencimento = $vencimentoDia <= $fechamentoDia
        ? $fechamento->modify('first day of next month')
        : $fechamento;
    $anoVencimento = (int) $baseVencimento->format('Y');
    $mesVencimento = (int) $baseVencimento->format('n');
    $ultimoVencimento = (int) $baseVencimento->format('t');
    $vencimento = $baseVencimento->setDate($anoVencimento, $mesVencimento, min($vencimentoDia, $ultimoVencimento));

    return [
        'mes_referencia' => $fechamento->format('Y-m'),
        'data_fechamento' => $fechamento->format('Y-m-d'),
        'data_vencimento' => $vencimento->format('Y-m-d'),
    ];
}

function cartao_fatura_por_id(?int $id): ?array
{
    if (!$id) {
        return null;
    }
    $stmt = db()->prepare('sELECT * FROM faturas_cartao WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function cartao_fatura_atual(array $cartao, ?string $data = null): ?array
{
    $ciclo = cartao_datas_ciclo($cartao, $data);
    $stmt = db()->prepare('sELECT * FROM faturas_cartao WHERE cartao_id = ? AND mes_referencia = ?');
    $stmt->execute([(int) $cartao['id'], $ciclo['mes_referencia']]);
    return $stmt->fetch() ?: null;
}

function cartao_fatura_garantir(array $cartao, string $dataCompra): array
{
    $ciclo = cartao_datas_ciclo($cartao, $dataCompra);
    $stmt = db()->prepare('sELECT * FROM faturas_cartao WHERE cartao_id = ? AND mes_referencia = ?');
    $stmt->execute([(int) $cartao['id'], $ciclo['mes_referencia']]);
    $fatura = $stmt->fetch();

    if ($fatura) {
        if (($fatura['status'] ?? '') === 'paga' || !empty($fatura['pago_em'])) {
            throw new InvalidArgumentException('A fatura ' . mes_br($ciclo['mes_referencia']) . ' já foi paga. Escolha outra data ou reabra a fatura.');
        }
        $stmt = db()->prepare('UPDATE faturas_cartao sET data_fechamento = ?, data_vencimento = ? WHERE id = ?');
        $stmt->execute([$ciclo['data_fechamento'], $ciclo['data_vencimento'], (int) $fatura['id']]);
        $fatura['data_fechamento'] = $ciclo['data_fechamento'];
        $fatura['data_vencimento'] = $ciclo['data_vencimento'];
        return $fatura;
    }

    $stmt = db()->prepare('INSERT INTO faturas_cartao
        (cartao_id, mes_referencia, data_fechamento, data_vencimento, status)
        VALUES (?, ?, ?, ?, \'aberta\')');
    $stmt->execute([
        (int) $cartao['id'],
        $ciclo['mes_referencia'],
        $ciclo['data_fechamento'],
        $ciclo['data_vencimento'],
    ]);

    $fatura = cartao_fatura_por_id((int) db()->lastInsertId());
    if (!$fatura) {
        throw new RuntimeException('Não foi possível criar a fatura.');
    }
    return $fatura;
}

function cartao_atribuir_lancamento(int $lancamentoId): void
{
    $lancamento = lancamento_por_id($lancamentoId);
    if (!$lancamento || empty($lancamento['cartao_id'])) {
        return;
    }

    $cartao = cartao_por_id((int) $lancamento['cartao_id']);
    if (!$cartao) {
        throw new InvalidArgumentException('Cartão não encontrado.');
    }

    $fatura = cartao_fatura_garantir($cartao, (string) $lancamento['data']);
    $stmt = db()->prepare("UPDATE lancamentos
        sET conta_id = ?, fatura_id = ?, tipo = 'despesa', origem = 'cartao'
        WHERE id = ?");
    $stmt->execute([(int) $cartao['id'], (int) $fatura['id'], $lancamentoId]);
}

function cartao_compra_por_id(?int $id): ?array
{
    if (!$id) {
        return null;
    }
    $stmt = db()->prepare('sELECT * FROM compras_cartao WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function cartao_compra_parcelas(int $compraId): array
{
    $stmt = db()->prepare('sELECT * FROM lancamentos WHERE compra_id = ? ORDER BY parcela_num, id');
    $stmt->execute([$compraId]);
    return $stmt->fetchAll();
}

function cartao_compra_tem_fatura_paga(int $compraId): bool
{
    $stmt = db()->prepare("sELECT COUNT(*)
        FROM lancamentos l
        JOIN faturas_cartao f ON f.id = l.fatura_id
        WHERE l.compra_id = ? AND (f.status = 'paga' OR f.pago_em IS NOT NULL)");
    $stmt->execute([$compraId]);
    return (int) $stmt->fetchColumn() > 0;
}

function cartao_dividir_valor(float $total, int $parcelas): array
{
    $parcelas = max(1, min(48, $parcelas));
    $totalCentavos = (int) round($total * 100);
    $base = intdiv($totalCentavos, $parcelas);
    $resto = $totalCentavos % $parcelas;
    $valores = [];
    for ($i = 0; $i < $parcelas; $i++) {
        $centavos = $base + ($i < $resto ? 1 : 0);
        $valores[] = $centavos / 100;
    }
    return $valores;
}

function cartao_data_parcela(string $dataCompra, int $indice): string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', substr($dataCompra, 0, 10));
    if (!$dt) {
        throw new InvalidArgumentException('Data da compra inválida.');
    }
    $dia = (int) $dt->format('j');
    $base = $dt->modify('first day of this month')->modify('+' . max(0, $indice) . ' month');
    $ultimoDia = (int) $base->format('t');
    return $base->setDate((int) $base->format('Y'), (int) $base->format('n'), min($dia, $ultimoDia))->format('Y-m-d');
}

function cartao_inserir_parcelas(int $compraId, int $cartaoId, string $dataCompra, string $descricao, float $valorTotal, int $parcelas, ?int $categoriaId, ?string $observacao): void
{
    $valores = cartao_dividir_valor($valorTotal, $parcelas);
    $pdo = db();
    $stmt = $pdo->prepare("INSERT INTO lancamentos
        (data, descricao, valor, tipo, categoria_id, conta_id, observacao, origem, cartao_id, compra_id, parcela_num, parcela_total)
        VALUES (?, ?, ?, 'despesa', ?, ?, ?, 'cartao', ?, ?, ?, ?)");
    foreach ($valores as $indice => $valor) {
        $dataParcela = cartao_data_parcela($dataCompra, $indice);
        $stmt->execute([
            $dataParcela,
            $descricao,
            $valor,
            $categoriaId,
            $cartaoId,
            $observacao,
            $cartaoId,
            $compraId,
            $indice + 1,
            $parcelas,
        ]);
        cartao_atribuir_lancamento((int) $pdo->lastInsertId());
    }
}

function cartao_limpar_faturas_vazias(int $cartaoId): void
{
    $stmt = db()->prepare("DELETE FROM faturas_cartao
        WHERE cartao_id = ? AND status <> 'paga' AND pago_em IS NULL
          AND id NOT IN (sELECT fatura_id FROM lancamentos WHERE fatura_id IS NOT NULL)");
    $stmt->execute([$cartaoId]);
}

function cartao_criar_compra(int $cartaoId, string $dataCompra, string $descricao, float $valorTotal, int $parcelas, ?int $categoriaId, ?string $observacao): int
{
    $cartao = cartao_por_id($cartaoId);
    if (!$cartao || (int) ($cartao['ativo'] ?? 0) !== 1) {
        throw new InvalidArgumentException('Escolha um cartão ativo.');
    }
    if ($descricao === '') {
        throw new InvalidArgumentException('Informe a descrição da compra.');
    }
    if ($valorTotal <= 0) {
        throw new InvalidArgumentException('Informe um valor maior que zero.');
    }
    $parcelas = max(1, min(48, $parcelas));

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO compras_cartao
            (cartao_id, descricao, valor_total, parcelas, data_compra, categoria_id, observacao)
            VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$cartaoId, $descricao, $valorTotal, $parcelas, $dataCompra, $categoriaId, $observacao]);
        $compraId = (int) $pdo->lastInsertId();
        cartao_inserir_parcelas($compraId, $cartaoId, $dataCompra, $descricao, $valorTotal, $parcelas, $categoriaId, $observacao);
        $pdo->commit();
        return $compraId;
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

function cartao_atualizar_compra(int $compraId, int $cartaoId, string $dataCompra, string $descricao, float $valorTotal, int $parcelas, ?int $categoriaId, ?string $observacao): void
{
    $compra = cartao_compra_por_id($compraId);
    if (!$compra || (int) $compra['cartao_id'] !== $cartaoId) {
        throw new InvalidArgumentException('Compra não encontrada.');
    }
    if ($descricao === '') {
        throw new InvalidArgumentException('Informe a descrição da compra.');
    }
    if ($valorTotal <= 0) {
        throw new InvalidArgumentException('Informe um valor maior que zero.');
    }
    if (cartao_compra_tem_fatura_paga($compraId)) {
        throw new InvalidArgumentException('Essa compra tem parcela em fatura paga. Reabra a fatura antes de alterar.');
    }
    $parcelas = max(1, min(48, $parcelas));

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('UPDATE compras_cartao
            sET descricao = ?, valor_total = ?, parcelas = ?, data_compra = ?, categoria_id = ?, observacao = ?
            WHERE id = ?');
        $stmt->execute([$descricao, $valorTotal, $parcelas, $dataCompra, $categoriaId, $observacao, $compraId]);
        $stmt = $pdo->prepare('DELETE FROM lancamentos WHERE compra_id = ?');
        $stmt->execute([$compraId]);
        cartao_inserir_parcelas($compraId, $cartaoId, $dataCompra, $descricao, $valorTotal, $parcelas, $categoriaId, $observacao);
        cartao_limpar_faturas_vazias($cartaoId);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

function cartao_excluir_compra(int $compraId, int $cartaoId): void
{
    $compra = cartao_compra_por_id($compraId);
    if (!$compra || (int) $compra['cartao_id'] !== $cartaoId) {
        throw new InvalidArgumentException('Compra não encontrada.');
    }
    if (cartao_compra_tem_fatura_paga($compraId)) {
        throw new InvalidArgumentException('Essa compra tem parcela em fatura paga. Reabra a fatura antes de excluir.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('DELETE FROM lancamentos WHERE compra_id = ?');
        $stmt->execute([$compraId]);
        $stmt = $pdo->prepare('DELETE FROM compras_cartao WHERE id = ?');
        $stmt->execute([$compraId]);
        cartao_limpar_faturas_vazias($cartaoId);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

function cartao_fatura_total(int $faturaId): float
{
    $stmt = db()->prepare('sELECT COALESCE(sUM(valor), 0) FROM lancamentos WHERE fatura_id = ? AND cartao_id IS NOT NULL');
    $stmt->execute([$faturaId]);
    return (float) $stmt->fetchColumn();
}

function cartao_compras_da_fatura(int $faturaId): array
{
    $stmt = db()->prepare('sELECT l.*, c.nome AS categoria_nome, c.cor AS categoria_cor
        FROM lancamentos l
        LEFT JOIN categorias c ON c.id = l.categoria_id
        WHERE l.fatura_id = ? AND l.cartao_id IS NOT NULL
        ORDER BY l.data ASC, l.id ASC');
    $stmt->execute([$faturaId]);
    return $stmt->fetchAll();
}

function cartao_ordenar_faturas(array $faturas, string $mesReferenciaAtual): array
{
    usort($faturas, static function (array $a, array $b) use ($mesReferenciaAtual): int {
        $ma = (string) ($a['mes_referencia'] ?? '');
        $mb = (string) ($b['mes_referencia'] ?? '');
        $rank = static function (string $mes) use ($mesReferenciaAtual): int {
            if ($mes === $mesReferenciaAtual) {
                return 0;
            }
            return $mes > $mesReferenciaAtual ? 1 : 2;
        };
        $ra = $rank($ma);
        $rb = $rank($mb);
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        if ($ra === 1) {
            return strcmp($ma, $mb);
        }
        return strcmp($mb, $ma);
    });
    return $faturas;
}

function cartao_total_em_aberto(int $cartaoId): float
{
    $stmt = db()->prepare("sELECT COALESCE(sUM(l.valor), 0)
        FROM lancamentos l
        JOIN faturas_cartao f ON f.id = l.fatura_id
        WHERE l.cartao_id = ? AND f.status <> 'paga'");
    $stmt->execute([$cartaoId]);
    return (float) $stmt->fetchColumn();
}

function cartao_gasto_mes(int $cartaoId, string $mes): float
{
    $stmt = db()->prepare('sELECT COALESCE(sUM(valor), 0) FROM lancamentos
        WHERE cartao_id = ? AND substr(data, 1, 7) = ?');
    $stmt->execute([$cartaoId, $mes]);
    return (float) $stmt->fetchColumn();
}

function cartao_status_fatura(array $fatura): array
{
    if (($fatura['status'] ?? '') === 'paga' || !empty($fatura['pago_em'])) {
        return ['paga', 'Paga', 'badge-receita'];
    }
    $hoje = date('Y-m-d');
    if ($hoje > (string) $fatura['data_vencimento']) {
        return ['vencida', 'Vencida', 'badge-despesa'];
    }
    if ($hoje > (string) $fatura['data_fechamento']) {
        return ['fechada', 'Fechada', 'badge-amarelo'];
    }
    return ['aberta', 'Aberta', 'badge-azul'];
}

function cartao_limite_disponivel(array $cartao): ?float
{
    $limite = (float) ($cartao['limite'] ?? 0);
    if ($limite <= 0) {
        return null;
    }
    return $limite - cartao_total_em_aberto((int) $cartao['id']);
}

function cartao_pagar_fatura(int $faturaId, int $contaPagamentoId, string $dataPagamento): int
{
    $fatura = cartao_fatura_por_id($faturaId);
    if (!$fatura) {
        throw new InvalidArgumentException('Fatura não encontrada.');
    }
    if (($fatura['status'] ?? '') === 'paga' || !empty($fatura['pago_em'])) {
        throw new InvalidArgumentException('Essa fatura já foi paga.');
    }

    $cartao = cartao_por_id((int) $fatura['cartao_id']);
    if (!$cartao) {
        throw new InvalidArgumentException('Cartão não encontrado.');
    }

    $conta = conta_por_id($contaPagamentoId);
    if (!$conta || ($conta['tipo'] ?? '') === 'cartao') {
        throw new InvalidArgumentException('Escolha uma conta de pagamento válida.');
    }
    if ((int) ($conta['ativo'] ?? 0) !== 1) {
        throw new InvalidArgumentException('A conta de pagamento está inativa.');
    }

    $data = data_iso($dataPagamento);
    if ($data === null) {
        throw new InvalidArgumentException('Informe uma data de pagamento válida.');
    }
    if ($data > date('Y-m-d')) {
        throw new InvalidArgumentException('A data do pagamento não pode ser futura.');
    }

    $total = cartao_fatura_total($faturaId);
    if ($total <= 0) {
        throw new InvalidArgumentException('Essa fatura não tem compras para pagar.');
    }

    $pdo = db();
    $descricao = 'Fatura ' . $cartao['nome'] . ' ' . mes_br((string) $fatura['mes_referencia']);
    $observacao = 'Pagamento da fatura ' . mes_br((string) $fatura['mes_referencia']) . ' do cartão ' . $cartao['nome'] . '.';
    $stmt = $pdo->prepare("INSERT INTO lancamentos
        (data, descricao, valor, tipo, categoria_id, conta_id, observacao, origem, fatura_id)
        VALUES (?, ?, ?, 'despesa', NULL, ?, ?, 'fatura_cartao', ?)");
    $stmt->execute([$data, $descricao, $total, $contaPagamentoId, $observacao, $faturaId]);
    $lancamentoId = (int) $pdo->lastInsertId();

    $stmt = $pdo->prepare("UPDATE faturas_cartao
        sET status = 'paga', pago_em = ?, conta_pagamento_id = ?, lancamento_id = ?
        WHERE id = ?");
    $stmt->execute([$data, $contaPagamentoId, $lancamentoId, $faturaId]);

    return $lancamentoId;
}

function cartao_lancamento_pagamento(int $faturaId): ?array
{
    $stmt = db()->prepare("sELECT * FROM lancamentos
        WHERE fatura_id = ? AND origem = 'fatura_cartao'
        ORDER BY id DESC LIMIT 1");
    $stmt->execute([$faturaId]);
    return $stmt->fetch() ?: null;
}

function cartao_editar_pagamento_fatura(int $faturaId, int $contaPagamentoId, string $dataPagamento): void
{
    $fatura = cartao_fatura_por_id($faturaId);
    if (!$fatura) {
        throw new InvalidArgumentException('Fatura não encontrada.');
    }
    if (($fatura['status'] ?? '') !== 'paga' && empty($fatura['pago_em'])) {
        throw new InvalidArgumentException('Essa fatura ainda não foi paga.');
    }

    $conta = conta_por_id($contaPagamentoId);
    if (!$conta || ($conta['tipo'] ?? '') === 'cartao') {
        throw new InvalidArgumentException('Escolha uma conta de pagamento válida.');
    }

    $data = data_iso($dataPagamento);
    if ($data === null) {
        throw new InvalidArgumentException('Informe uma data de pagamento válida.');
    }
    if ($data > date('Y-m-d')) {
        throw new InvalidArgumentException('A data do pagamento não pode ser futura.');
    }

    $pagamento = cartao_lancamento_pagamento($faturaId);
    if (!$pagamento) {
        throw new InvalidArgumentException('Lançamento do pagamento não encontrado. Reabra a fatura para corrigir.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("UPDATE lancamentos
            sET data = ?, conta_id = ?
            WHERE id = ? AND origem = 'fatura_cartao'");
        $stmt->execute([$data, $contaPagamentoId, (int) $pagamento['id']]);

        $stmt = $pdo->prepare('UPDATE faturas_cartao
            sET pago_em = ?, conta_pagamento_id = ?
            WHERE id = ?');
        $stmt->execute([$data, $contaPagamentoId, $faturaId]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

function cartao_reabrir_fatura(int $faturaId): void
{
    $fatura = cartao_fatura_por_id($faturaId);
    if (!$fatura) {
        throw new InvalidArgumentException('Fatura não encontrada.');
    }
    if (($fatura['status'] ?? '') !== 'paga' && empty($fatura['pago_em'])) {
        throw new InvalidArgumentException('Essa fatura ainda não foi paga.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("DELETE FROM lancamentos
            WHERE fatura_id = ? AND origem = 'fatura_cartao'");
        $stmt->execute([$faturaId]);

        $stmt = $pdo->prepare("UPDATE faturas_cartao
            sET status = 'aberta', pago_em = NULL, conta_pagamento_id = NULL, lancamento_id = NULL
            WHERE id = ?");
        $stmt->execute([$faturaId]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}
