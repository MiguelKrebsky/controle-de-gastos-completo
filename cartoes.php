<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/cartoes.php';
require_login();

$cartaoId = (int) ($_GET['cartao'] ?? $_POST['cartao_id'] ?? 0);
$editarCompraId = (int) ($_GET['editar_compra'] ?? 0);
$editarCartao = isset($_GET['editar_cartao']) && $_GET['editar_cartao'] !== '';

/* ---------------------------------------------------------------------- */
/* Ações (POST)                                                           */
/* ---------------------------------------------------------------------- */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $acao = param('acao');
    $cartaoPost = (int) ($_POST['cartao_id'] ?? 0);
    $voltar = 'cartoes.php' . ($cartaoPost > 0 ? '?cartao=' . $cartaoPost : '');

    try {
        if ($acao === 'novo_cartao' || $acao === 'editar_cartao') {
            $id = (int) ($_POST['id'] ?? 0);
            $nome = texto_limitado($_POST['nome'] ?? '', 60);
            $cor = (string) ($_POST['cor'] ?? '#6366f1');
            $fechamento = cartao_dia_valido($_POST['fechamento_dia'] ?? 1);
            $vencimento = cartao_dia_valido($_POST['vencimento_dia'] ?? 10);
            $limite = max(0.0, parse_valor($_POST['limite'] ?? '0'));
            $ativo = isset($_POST['ativo']) ? 1 : 0;

            if ($nome === '') {
                throw new InvalidArgumentException('Informe o nome do cartão.');
            }
            if (!preg_match('/^#[0-9a-f]{6}$/i', $cor)) {
                $cor = '#6366f1';
            }

            if ($acao === 'novo_cartao') {
                $ordem = (int) db()->query('sELECT COALESCE(MAX(ordem), 0) + 1 FROM contas')->fetchColumn();
                $stmt = db()->prepare('INSERT INTO contas
                    (nome, tipo, cor, saldo_inicial, ativo, ordem, fechamento_dia, vencimento_dia, limite)
                    VALUES (?, \'cartao\', ?, 0, ?, ?, ?, ?, ?)');
                $stmt->execute([$nome, $cor, $ativo, $ordem, $fechamento, $vencimento, $limite]);
                $novoId = (int) db()->lastInsertId();
                flash('Cartão criado.');
                redirecionar('cartoes.php?cartao=' . $novoId);
            }

            $cartao = cartao_por_id($id);
            if (!$cartao) {
                throw new InvalidArgumentException('Cartão não encontrado.');
            }
            $stmt = db()->prepare('UPDATE contas
                sET nome = ?, cor = ?, ativo = ?, fechamento_dia = ?, vencimento_dia = ?, limite = ?
                WHERE id = ? AND tipo = \'cartao\'');
            $stmt->execute([$nome, $cor, $ativo, $fechamento, $vencimento, $limite, $id]);
            flash('Cartão atualizado.');
            redirecionar('cartoes.php?cartao=' . $id);
        } elseif ($acao === 'excluir_cartao') {
            $id = (int) ($_POST['id'] ?? 0);
            $cartao = cartao_por_id($id);
            if (!$cartao) {
                throw new InvalidArgumentException('Cartão não encontrado.');
            }
            $stmt = db()->prepare('sELECT COUNT(*) FROM lancamentos WHERE conta_id = ?');
            $stmt->execute([$id]);
            if ((int) $stmt->fetchColumn() > 0) {
                throw new InvalidArgumentException('Esse cartão já tem lançamentos. Desative-o em vez de excluir.');
            }
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('DELETE FROM faturas_cartao WHERE cartao_id = ?');
                $stmt->execute([$id]);
                $stmt = $pdo->prepare('DELETE FROM contas WHERE id = ? AND tipo = \'cartao\'');
                $stmt->execute([$id]);
                $pdo->commit();
            } catch (Throwable $ex) {
                $pdo->rollBack();
                throw $ex;
            }
            flash('Cartão excluído.');
            redirecionar('cartoes.php');
        } elseif ($acao === 'nova_compra' || $acao === 'editar_compra') {
            $id = (int) ($_POST['id'] ?? 0);
            $cartao = cartao_por_id($cartaoPost);
            if (!$cartao || (int) ($cartao['ativo'] ?? 0) !== 1) {
                throw new InvalidArgumentException('Escolha um cartão ativo.');
            }

            $data = data_iso($_POST['data'] ?? '');
            $descricao = texto_limitado($_POST['descricao'] ?? '', 180);
            $valor = abs(parse_valor($_POST['valor'] ?? ''));
            $parcelas = max(1, min(48, (int) ($_POST['parcelas'] ?? 1)));
            $categoriaId = (int) ($_POST['categoria_id'] ?? 0) ?: null;
            $observacao = texto_limitado($_POST['observacao'] ?? '', 250);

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
            if (!$categoria || $categoria['tipo'] !== TIPO_DESPESA) {
                $categoriaId = null;
            }

            if ($acao === 'nova_compra') {
                cartao_criar_compra($cartaoPost, $data, $descricao, $valor, $parcelas, $categoriaId, $observacao !== '' ? $observacao : null);
                flash($parcelas > 1 ? 'Compra parcelada adicionada ao cartão.' : 'Compra adicionada ao cartão.');
            } else {
                $compra = lancamento_por_id($id);
                if (!$compra || (int) ($compra['cartao_id'] ?? 0) !== $cartaoPost) {
                    throw new InvalidArgumentException('Compra não encontrada nesse cartão.');
                }
                $faturaAnterior = cartao_fatura_por_id((int) ($compra['fatura_id'] ?? 0));
                if ($faturaAnterior && (($faturaAnterior['status'] ?? '') === 'paga' || !empty($faturaAnterior['pago_em']))) {
                    throw new InvalidArgumentException('Essa compra pertence a uma fatura já paga.');
                }

                if (!empty($compra['compra_id'])) {
                    cartao_atualizar_compra((int) $compra['compra_id'], $cartaoPost, $data, $descricao, $valor, $parcelas, $categoriaId, $observacao !== '' ? $observacao : null);
                } else {
                    if ($parcelas > 1) {
                        throw new InvalidArgumentException('Essa compra antiga não tem parcelamento. Exclua e crie novamente para dividir.');
                    }
                    $stmt = db()->prepare("UPDATE lancamentos
                        sET data = ?, descricao = ?, valor = ?, categoria_id = ?, conta_id = ?,
                            observacao = ?, origem = 'cartao', atualizado_em = datetime('now','localtime')
                        WHERE id = ? AND cartao_id = ?");
                    $stmt->execute([
                        $data,
                        $descricao,
                        $valor,
                        $categoriaId,
                        $cartaoPost,
                        $observacao !== '' ? $observacao : null,
                        $id,
                        $cartaoPost,
                    ]);
                    cartao_atribuir_lancamento($id);
                }
                flash('Compra atualizada.');
            }
        } elseif ($acao === 'excluir_compra') {
            $id = (int) ($_POST['id'] ?? 0);
            $compra = lancamento_por_id($id);
            if (!$compra || (int) ($compra['cartao_id'] ?? 0) !== $cartaoPost) {
                throw new InvalidArgumentException('Compra não encontrada nesse cartão.');
            }
            $fatura = cartao_fatura_por_id((int) ($compra['fatura_id'] ?? 0));
            if ($fatura && (($fatura['status'] ?? '') === 'paga' || !empty($fatura['pago_em']))) {
                throw new InvalidArgumentException('Essa compra pertence a uma fatura já paga.');
            }
            if (!empty($compra['compra_id'])) {
                cartao_excluir_compra((int) $compra['compra_id'], $cartaoPost);
            } else {
                $stmt = db()->prepare('DELETE FROM lancamentos WHERE id = ? AND cartao_id = ?');
                $stmt->execute([$id, $cartaoPost]);
            }
            flash('Compra excluída.');
        } elseif ($acao === 'pagar_fatura') {
            $faturaId = (int) ($_POST['fatura_id'] ?? 0);
            $fatura = cartao_fatura_por_id($faturaId);
            if (!$fatura || (int) $fatura['cartao_id'] !== $cartaoPost) {
                throw new InvalidArgumentException('Fatura não encontrada nesse cartão.');
            }
            $contaPagamento = (int) ($_POST['conta_pagamento_id'] ?? 0);
            $dataPagamento = (string) ($_POST['data_pagamento'] ?? date('Y-m-d'));
            $pdo = db();
            $pdo->beginTransaction();
            try {
                cartao_pagar_fatura($faturaId, $contaPagamento, $dataPagamento);
                $pdo->commit();
            } catch (Throwable $ex) {
                $pdo->rollBack();
                throw $ex;
            }
            flash('Fatura paga. O valor saiu do caixa na conta escolhida.');
        } elseif ($acao === 'editar_pagamento_fatura') {
            $faturaId = (int) ($_POST['fatura_id'] ?? 0);
            $fatura = cartao_fatura_por_id($faturaId);
            if (!$fatura || (int) $fatura['cartao_id'] !== $cartaoPost) {
                throw new InvalidArgumentException('Fatura não encontrada nesse cartão.');
            }
            cartao_editar_pagamento_fatura(
                $faturaId,
                (int) ($_POST['conta_pagamento_id'] ?? 0),
                (string) ($_POST['data_pagamento'] ?? '')
            );
            flash('Pagamento da fatura atualizado.');
        } elseif ($acao === 'reabrir_fatura') {
            $faturaId = (int) ($_POST['fatura_id'] ?? 0);
            $fatura = cartao_fatura_por_id($faturaId);
            if (!$fatura || (int) $fatura['cartao_id'] !== $cartaoPost) {
                throw new InvalidArgumentException('Fatura não encontrada nesse cartão.');
            }
            cartao_reabrir_fatura($faturaId);
            flash('Pagamento excluído. A fatura foi reaberta e o valor voltou ao saldo da conta.');
        }
    } catch (Throwable $ex) {
        error_log('Falha em cartoes.php: ' . $ex->getMessage());
        $mensagem = $ex instanceof RuntimeException || $ex instanceof InvalidArgumentException ? $ex->getMessage() : 'Não foi possível concluir a operação. Tente novamente.';
        if (str_contains($ex->getMessage(), 'UNIQUE')) {
            $mensagem = 'Já existe uma conta ou cartão com esse nome.';
        }
        flash($mensagem, 'erro');
    }

    redirecionar($voltar);
}

/* ---------------------------------------------------------------------- */
/* Dados                                                                  */
/* ---------------------------------------------------------------------- */

$cartoes = cartoes_listar();
$hoje = date('Y-m-d');
$mesAtual = date('Y-m');
$totalLimite = 0.0;
$totalEmAberto = 0.0;
$totalGastoMes = 0.0;
$temLimite = false;

foreach ($cartoes as &$c) {
    $c['em_aberto'] = cartao_total_em_aberto((int) $c['id']);
    $c['limite_disponivel'] = cartao_limite_disponivel($c);
    $c['gasto_mes'] = cartao_gasto_mes((int) $c['id'], $mesAtual);
    $c['ciclo'] = cartao_datas_ciclo($c, $hoje);
    $faturaAtual = cartao_fatura_atual($c, $hoje);
    $c['fatura_atual_total'] = $faturaAtual ? cartao_fatura_total((int) $faturaAtual['id']) : 0.0;
    $c['fatura_atual'] = $faturaAtual;

    $totalEmAberto += $c['em_aberto'];
    $totalGastoMes += $c['gasto_mes'];
    if ((float) ($c['limite'] ?? 0) > 0) {
        $temLimite = true;
        $totalLimite += (float) $c['limite'];
    }
}
unset($c);

if ($cartaoId <= 0 && $cartoes) {
    $cartaoId = (int) $cartoes[0]['id'];
}
$cartao = $cartaoId > 0 ? cartao_por_id($cartaoId) : null;
if ($cartao) {
    $cartao['ciclo'] = cartao_datas_ciclo($cartao, $hoje);
}
$contasPagamento = array_values(array_filter(contas(false), static function ($conta) {
    return ($conta['tipo'] ?? '') !== 'cartao' && (int) ($conta['ativo'] ?? 0) === 1;
}));
$contasPagamentoEdicao = array_values(array_filter(contas(false), static function ($conta) {
    return ($conta['tipo'] ?? '') !== 'cartao';
}));

$faturas = [];
$compraEdicao = null;
if ($cartao) {
    $stmt = db()->prepare('sELECT * FROM faturas_cartao WHERE cartao_id = ? ORDER BY mes_referencia DESC');
    $stmt->execute([(int) $cartao['id']]);
    foreach ($stmt->fetchAll() as $fatura) {
        $fatura['total'] = cartao_fatura_total((int) $fatura['id']);
        if ($fatura['total'] <= 0.0001 && empty($fatura['pago_em'])) {
            continue;
        }
        $fatura['status_info'] = cartao_status_fatura($fatura);
        $fatura['compras'] = cartao_compras_da_fatura((int) $fatura['id']);
        $faturas[] = $fatura;
    }
    $faturas = cartao_ordenar_faturas($faturas, (string) $cartao['ciclo']['mes_referencia']);

    if ($editarCompraId > 0) {
        $compraEdicao = lancamento_por_id($editarCompraId);
        if (!$compraEdicao || (int) ($compraEdicao['cartao_id'] ?? 0) !== (int) $cartao['id']) {
            $compraEdicao = null;
            flash('Compra não encontrada para edição.', 'erro');
        } elseif (!empty($compraEdicao['compra_id'])) {
            $compraGrupo = cartao_compra_por_id((int) $compraEdicao['compra_id']);
            if ($compraGrupo) {
                $compraEdicao['valor'] = $compraGrupo['valor_total'];
                $compraEdicao['data'] = $compraGrupo['data_compra'];
                $compraEdicao['descricao'] = $compraGrupo['descricao'];
                $compraEdicao['categoria_id'] = $compraGrupo['categoria_id'];
                $compraEdicao['observacao'] = $compraGrupo['observacao'];
                $compraEdicao['parcelas'] = $compraGrupo['parcelas'];
            }
        }
    }
}

$stmt = db()->query("sELECT COUNT(*) FROM lancamentos l
    JOIN contas c ON c.id = l.conta_id
    WHERE c.tipo = 'cartao' AND l.cartao_id IS NULL AND l.pai_id IS NULL");
$legado = (int) $stmt->fetchColumn();

$editandoCartao = $cartao && $editarCartao;
$titulo = 'Cartões de crédito';
$subtitulo = 'Compras parceladas, faturas e pagamento no caixa';
$pagina = 'cartoes';
require __DIR__ . '/header.php';
?>

<div class="grade-stats mb-18">
    <article class="stat stat-previsao">
        <div class="stat-topo">
            <span class="stat-rotulo">Limite total</span>
            <span class="stat-icone"><?= icone('cartao', 18) ?></span>
        </div>
        <div class="stat-valor"><?= $temLimite ? e(moeda($totalLimite)) : '—' ?></div>
        <div class="stat-extra"><span>soma dos limites cadastrados</span></div>
    </article>

    <article class="stat stat-despesa">
        <div class="stat-topo">
            <span class="stat-rotulo">Em aberto</span>
            <span class="stat-icone"><?= icone('lista', 18) ?></span>
        </div>
        <div class="stat-valor texto-vermelho"><?= e(moeda($totalEmAberto)) ?></div>
        <div class="stat-extra"><span>compras ainda não pagas</span></div>
    </article>

    <article class="stat stat-acumulado">
        <div class="stat-topo">
            <span class="stat-rotulo">Limite disponível</span>
            <span class="stat-icone"><?= icone('tendencia', 18) ?></span>
        </div>
        <div class="stat-valor <?= ($totalLimite - $totalEmAberto) >= 0 ? 'texto-verde' : 'texto-vermelho' ?>">
            <?= $temLimite ? e(moeda($totalLimite - $totalEmAberto)) : '—' ?>
        </div>
        <div class="stat-extra"><span>limite total menos faturas em aberto</span></div>
    </article>

    <article class="stat stat-anterior">
        <div class="stat-topo">
            <span class="stat-rotulo">Compras no mês</span>
            <span class="stat-icone"><?= icone('calendario', 18) ?></span>
        </div>
        <div class="stat-valor"><?= e(moeda($totalGastoMes)) ?></div>
        <div class="stat-extra"><span><?= e(mes_br($mesAtual)) ?> por data da compra</span></div>
    </article>
</div>

<?php if ($legado > 0): ?>
    <div class="aviso mb-18">
        <?= icone('alerta', 18) ?>
        <div>
            Ainda existem <strong><?= $legado ?></strong> lançamento(s) antigos feitos diretamente na conta do cartão.
            Eles continuam no saldo como antes; use a aba Cartões de crédito para as novas compras e faturas.
            <a href="lancamentos.php?mes=todos">Ver lançamentos antigos</a>
        </div>
    </div>
<?php endif; ?>

<section class="card mb-18" id="cartao-form">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo"><?= $editandoCartao ? 'Editar cartão' : 'Novo cartão' ?></h2>
            <p class="card-sub">Informe fechamento, vencimento e limite para calcular as faturas.</p>
        </div>
        <?= icone($editandoCartao ? 'editar' : 'mais', 20) ?>
    </div>

    <form method="post" action="cartoes.php" class="form-grid">
        <?= csrf_campo() ?>
        <input type="hidden" name="acao" value="<?= $editandoCartao ? 'editar_cartao' : 'novo_cartao' ?>">
        <?php if ($editandoCartao): ?>
            <input type="hidden" name="id" value="<?= (int) $cartao['id'] ?>">
            <input type="hidden" name="cartao_id" value="<?= (int) $cartao['id'] ?>">
        <?php endif; ?>
        <div class="linha-campos">
            <div class="campo span-2">
                <label for="cartao-nome">Nome</label>
                <input type="text" id="cartao-nome" name="nome" maxlength="60" required
                       value="<?= e($editandoCartao ? $cartao['nome'] : '') ?>"
                       placeholder="Ex.: Santander, Nubank, Mercado Pago...">
            </div>
            <div class="campo">
                <label for="cartao-cor">Cor</label>
                <input type="color" id="cartao-cor" name="cor" style="height:41px;padding:4px"
                       value="<?= e($editandoCartao ? $cartao['cor'] : '#6366f1') ?>">
            </div>
            <div class="campo">
                <label for="cartao-fechamento">Fecha dia</label>
                <input type="number" id="cartao-fechamento" name="fechamento_dia" min="1" max="31"
                       value="<?= (int) ($editandoCartao ? ($cartao['fechamento_dia'] ?? 1) : 1) ?>" required>
            </div>
            <div class="campo">
                <label for="cartao-vencimento">Vence dia</label>
                <input type="number" id="cartao-vencimento" name="vencimento_dia" min="1" max="31"
                       value="<?= (int) ($editandoCartao ? ($cartao['vencimento_dia'] ?? 10) : 10) ?>" required>
            </div>
            <div class="campo">
                <label for="cartao-limite">Limite (R$)</label>
                <input class="input-valor" type="text" id="cartao-limite" name="limite" inputmode="decimal"
                       value="<?= e(number_format((float) ($editandoCartao ? ($cartao['limite'] ?? 0) : 0), 2, ',', '.')) ?>">
            </div>
            <div class="campo campo-check" style="justify-content:flex-end;padding-bottom:9px">
                <input type="checkbox" id="cartao-ativo" name="ativo" value="1"
                       <?= (!$editandoCartao || (int) ($cartao['ativo'] ?? 0) === 1) ? 'checked' : '' ?>>
                <label for="cartao-ativo">Ativo</label>
            </div>
        </div>
        <div class="form-acoes">
            <?php if ($editandoCartao): ?>
                <a class="btn btn-secundario" href="cartoes.php?cartao=<?= (int) $cartao['id'] ?>">Cancelar</a>
            <?php endif; ?>
            <button class="btn btn-primario" type="submit"><?= icone('check', 16) ?> <?= $editandoCartao ? 'Salvar cartão' : 'Criar cartão' ?></button>
        </div>
    </form>

    <?php if ($editandoCartao): ?>
        <form method="post" action="cartoes.php" style="margin-top:14px">
            <?= csrf_campo() ?>
            <input type="hidden" name="acao" value="excluir_cartao">
            <input type="hidden" name="id" value="<?= (int) $cartao['id'] ?>">
            <button class="btn btn-fantasma btn-pequeno" type="submit"
                    data-confirmar="Excluir o cartão &quot;<?= e($cartao['nome']) ?>&quot;? Só é possível se não houver lançamentos.">
                <?= icone('excluir', 15) ?> Excluir cartão
            </button>
        </form>
    <?php endif; ?>
</section>

<section class="card mb-18">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">Seus cartões de crédito</h2>
            <p class="card-sub">Abra um cartão para lançar compras e pagar faturas.</p>
        </div>
        <?= icone('cartao', 20) ?>
    </div>

    <?php if (!$cartoes): ?>
        <div class="vazio"><strong>Nenhum cartão cadastrado.</strong> Crie o primeiro no formulário acima.</div>
    <?php else: ?>
        <div class="tabela-scroll">
            <table class="tabela">
                <thead>
                    <tr>
                        <th>Cartão</th>
                        <th>Fechamento</th>
                        <th>Vencimento</th>
                        <th class="num">Limite</th>
                        <th class="num">Em aberto</th>
                        <th class="num">Fatura atual</th>
                        <th>Status</th>
                        <th class="col-acoes">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($cartoes as $c): ?>
                        <tr>
                            <td>
                                <span class="categoria-marca">
                                    <span class="ponto" style="background: <?= e($c['cor']) ?>"></span>
                                    <strong><?= e($c['nome']) ?></strong>
                                </span>
                            </td>
                            <td class="texto-suave">dia <?= (int) ($c['fechamento_dia'] ?? 1) ?></td>
                            <td class="texto-suave">dia <?= (int) ($c['vencimento_dia'] ?? 10) ?></td>
                            <td class="num texto-suave"><?= (float) ($c['limite'] ?? 0) > 0 ? e(moeda($c['limite'])) : '—' ?></td>
                            <td class="num valor-negativo"><?= e(moeda($c['em_aberto'])) ?></td>
                            <td class="num"><?= $c['fatura_atual_total'] > 0 ? e(moeda($c['fatura_atual_total'])) : '—' ?></td>
                            <td>
                                <span class="badge <?= (int) ($c['ativo'] ?? 0) === 1 ? 'badge-receita' : 'badge-neutro' ?>">
                                    <?= (int) ($c['ativo'] ?? 0) === 1 ? 'Ativo' : 'Inativo' ?>
                                </span>
                            </td>
                            <td class="col-acoes">
                                <a class="btn-icone" href="cartoes.php?cartao=<?= (int) $c['id'] ?>" title="Abrir"><?= icone('direita', 16) ?></a>
                                <a class="btn-icone" href="cartoes.php?cartao=<?= (int) $c['id'] ?>&editar_cartao=1#cartao-form" title="Editar"><?= icone('editar', 16) ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php if ($cartao): ?>
    <section class="card mb-18">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo"><?= e($cartao['nome']) ?></h2>
                <p class="card-sub">
                    Fecha dia <?= (int) ($cartao['fechamento_dia'] ?? 1) ?> e vence dia <?= (int) ($cartao['vencimento_dia'] ?? 10) ?>.
                    Fatura atual: <?= e(mes_br($cartao['ciclo']['mes_referencia'])) ?>.
                </p>
            </div>
            <span class="badge <?= (int) ($cartao['ativo'] ?? 0) === 1 ? 'badge-receita' : 'badge-neutro' ?>">
                <?= (int) ($cartao['ativo'] ?? 0) === 1 ? 'Ativo' : 'Inativo' ?>
            </span>
        </div>

        <div class="resumo-previa">
            <div class="mini">
                <span>Limite</span>
                <strong><?= (float) ($cartao['limite'] ?? 0) > 0 ? e(moeda($cartao['limite'])) : '—' ?></strong>
            </div>
            <div class="mini">
                <span>Em aberto</span>
                <strong class="texto-vermelho"><?= e(moeda(cartao_total_em_aberto((int) $cartao['id']))) ?></strong>
            </div>
            <div class="mini">
                <span>Limite disponível</span>
                <strong class="<?= (cartao_limite_disponivel($cartao) ?? 0) >= 0 ? 'texto-verde' : 'texto-vermelho' ?>">
                    <?= cartao_limite_disponivel($cartao) === null ? '—' : e(moeda((float) cartao_limite_disponivel($cartao))) ?>
                </strong>
            </div>
            <div class="mini">
                <span>Compras no mês</span>
                <strong><?= e(moeda(cartao_gasto_mes((int) $cartao['id'], $mesAtual))) ?></strong>
            </div>
        </div>
    </section>

    <section class="card mb-18" id="compra">
        <div class="card-cabecalho">
            <div>
                <h2 class="card-titulo"><?= $compraEdicao ? 'Editar compra' : 'Nova compra' ?></h2>
                <p class="card-sub">A compra entra na fatura do ciclo pelo dia de fechamento. Parcelas são distribuídas nas faturas seguintes.</p>
            </div>
            <?= icone($compraEdicao ? 'editar' : 'mais', 20) ?>
        </div>

        <?php if ((int) ($cartao['ativo'] ?? 0) !== 1): ?>
            <div class="aviso aviso-atencao mb-18">
                <?= icone('alerta', 18) ?>
                <div>Este cartão está inativo. Ative-o no formulário acima para lançar novas compras.</div>
            </div>
        <?php endif; ?>

        <form method="post" action="cartoes.php" class="form-grid">
            <?= csrf_campo() ?>
            <input type="hidden" name="acao" value="<?= $compraEdicao ? 'editar_compra' : 'nova_compra' ?>">
            <input type="hidden" name="cartao_id" value="<?= (int) $cartao['id'] ?>">
            <?php if ($compraEdicao): ?>
                <input type="hidden" name="id" value="<?= (int) $compraEdicao['id'] ?>">
            <?php endif; ?>
            <div class="linha-campos">
                <div class="campo">
                    <label for="compra-data">Data da compra</label>
                    <input type="date" id="compra-data" name="data" required
                           value="<?= e($compraEdicao ? $compraEdicao['data'] : $hoje) ?>">
                </div>
                <div class="campo span-2">
                    <label for="compra-descricao">Descrição</label>
                    <input type="text" id="compra-descricao" name="descricao" maxlength="180" required
                           value="<?= e($compraEdicao ? $compraEdicao['descricao'] : '') ?>"
                           placeholder="Ex.: mercado, farmácia, assinatura...">
                </div>
                <div class="campo">
                    <label for="compra-valor"><?= $compraEdicao && empty($compraEdicao['compra_id']) ? 'Valor (R$)' : 'Valor total (R$)' ?></label>
                    <input class="input-valor" type="text" id="compra-valor" name="valor" inputmode="decimal" required
                           value="<?= e($compraEdicao ? number_format((float) $compraEdicao['valor'], 2, ',', '.') : '') ?>"
                           placeholder="0,00">
                </div>
                <div class="campo">
                    <label for="compra-parcelas">Parcelas</label>
                    <?php $maxParcelas = $compraEdicao && empty($compraEdicao['compra_id']) ? 1 : 48; ?>
                    <input type="number" id="compra-parcelas" name="parcelas" min="1" max="<?= $maxParcelas ?>" required
                           value="<?= (int) ($compraEdicao['parcelas'] ?? 1) ?>">
                    <span class="texto-mutado"><?= $maxParcelas === 1 ? 'Compra antiga: exclua e crie novamente para parcelar.' : '1 a 48 parcelas' ?></span>
                </div>
                <div class="campo">
                    <label for="compra-categoria">Categoria</label>
                    <select id="compra-categoria" name="categoria_id">
                        <?= opcoes_categorias($compraEdicao ? (int) $compraEdicao['categoria_id'] : null, TIPO_DESPESA) ?>
                    </select>
                </div>
            </div>
            <div class="campo">
                <label for="compra-obs">Observação <span class="texto-mutado">(opcional)</span></label>
                <input type="text" id="compra-obs" name="observacao" maxlength="250"
                       value="<?= e($compraEdicao['observacao'] ?? '') ?>" placeholder="Parcelas, loja, detalhe...">
            </div>
            <div class="form-acoes">
                <?php if ($compraEdicao): ?>
                    <a class="btn btn-secundario" href="cartoes.php?cartao=<?= (int) $cartao['id'] ?>#compra">Cancelar</a>
                <?php endif; ?>
                <button class="btn btn-primario" type="submit" <?= (int) ($cartao['ativo'] ?? 0) === 1 ? '' : 'disabled' ?>>
                    <?= icone('check', 16) ?> <?= $compraEdicao ? 'Salvar compra' : 'Adicionar compra' ?>
                </button>
            </div>
        </form>
    </section>

    <?php if (!$faturas): ?>
        <section class="card">
            <div class="vazio"><strong>Nenhuma fatura ainda.</strong> Adicione uma compra para abrir a primeira fatura.</div>
        </section>
    <?php else: ?>
        <?php foreach ($faturas as $fatura): ?>
            <?php
            $status = $fatura['status_info'];
            $paga = $status[0] === 'paga';
            $pagamentoConta = !empty($fatura['conta_pagamento_id']) ? conta_por_id((int) $fatura['conta_pagamento_id']) : null;
            ?>
            <section class="card mb-18">
                <div class="card-cabecalho">
                    <div>
                        <h2 class="card-titulo">
                            Fatura <?= e(mes_br((string) $fatura['mes_referencia'])) ?>
                            <span class="badge <?= e($status[2]) ?>"><?= e($status[1]) ?></span>
                        </h2>
                        <p class="card-sub">
                            Fecha em <?= e(data_br((string) $fatura['data_fechamento'])) ?>
                            · vence em <?= e(data_br((string) $fatura['data_vencimento'])) ?>
                        </p>
                    </div>
                    <div style="text-align:right">
                        <div class="texto-suave pequeno">Total da fatura</div>
                        <strong style="font-size:20px"><?= e(moeda($fatura['total'])) ?></strong>
                    </div>
                </div>

                <?php if ($paga): ?>
                    <div class="aviso mb-18">
                        <?= icone('check', 18) ?>
                        <div>
                            Paga em <strong><?= e(data_br((string) $fatura['pago_em'])) ?></strong>
                            <?= $pagamentoConta ? ' na conta ' . e($pagamentoConta['nome']) : '' ?>.
                        </div>
                    </div>

                    <form method="post" action="cartoes.php" class="form-grid mb-18">
                        <?= csrf_campo() ?>
                        <input type="hidden" name="acao" value="editar_pagamento_fatura">
                        <input type="hidden" name="cartao_id" value="<?= (int) $cartao['id'] ?>">
                        <input type="hidden" name="fatura_id" value="<?= (int) $fatura['id'] ?>">
                        <div class="linha-campos">
                            <div class="campo span-2">
                                <label for="editar-pagamento-conta-<?= (int) $fatura['id'] ?>">Conta do pagamento</label>
                                <select id="editar-pagamento-conta-<?= (int) $fatura['id'] ?>" name="conta_pagamento_id"
                                        <?= $contasPagamentoEdicao ? '' : 'disabled' ?> required>
                                    <option value="">Escolha a conta...</option>
                                    <?php foreach ($contasPagamentoEdicao as $conta): ?>
                                        <option value="<?= (int) $conta['id'] ?>" <?= (int) $fatura['conta_pagamento_id'] === (int) $conta['id'] ? 'selected' : '' ?>>
                                            <?= e($conta['nome']) ?><?= (int) ($conta['ativo'] ?? 0) !== 1 ? ' (inativa)' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="campo">
                                <label for="editar-pagamento-data-<?= (int) $fatura['id'] ?>">Data do pagamento</label>
                                <input type="date" id="editar-pagamento-data-<?= (int) $fatura['id'] ?>" name="data_pagamento"
                                       value="<?= e(substr((string) $fatura['pago_em'], 0, 10)) ?>" max="<?= e($hoje) ?>" required>
                            </div>
                            <div class="campo campo-acao">
                                <button class="btn btn-secundario" type="submit" <?= $contasPagamentoEdicao ? '' : 'disabled' ?>>
                                    <?= icone('check', 15) ?> Salvar pagamento
                                </button>
                            </div>
                        </div>
                        <p class="card-sub">Corrija a conta ou a data em que o pagamento foi lançado.</p>
                    </form>

                    <form method="post" action="cartoes.php" class="mb-18">
                        <?= csrf_campo() ?>
                        <input type="hidden" name="acao" value="reabrir_fatura">
                        <input type="hidden" name="cartao_id" value="<?= (int) $cartao['id'] ?>">
                        <input type="hidden" name="fatura_id" value="<?= (int) $fatura['id'] ?>">
                        <button class="btn btn-perigo" type="submit"
                                data-confirmar="Excluir o pagamento desta fatura? O valor volta ao saldo da conta e as compras continuam na fatura, que será reaberta.">
                            <?= icone('excluir', 15) ?> Excluir pagamento e reabrir fatura
                        </button>
                    </form>
                <?php else: ?>
                    <form method="post" action="cartoes.php" class="form-grid mb-18">
                        <?= csrf_campo() ?>
                        <input type="hidden" name="acao" value="pagar_fatura">
                        <input type="hidden" name="cartao_id" value="<?= (int) $cartao['id'] ?>">
                        <input type="hidden" name="fatura_id" value="<?= (int) $fatura['id'] ?>">
                        <div class="linha-campos">
                            <div class="campo span-2">
                                <label for="pagamento-conta-<?= (int) $fatura['id'] ?>">Conta de pagamento</label>
                                <select id="pagamento-conta-<?= (int) $fatura['id'] ?>" name="conta_pagamento_id" required>
                                    <option value="">Escolha a conta...</option>
                                    <?php foreach ($contasPagamento as $conta): ?>
                                        <option value="<?= (int) $conta['id'] ?>"><?= e($conta['nome']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="campo">
                                <label for="pagamento-data-<?= (int) $fatura['id'] ?>">Data do pagamento</label>
                                <input type="date" id="pagamento-data-<?= (int) $fatura['id'] ?>" name="data_pagamento"
                                       value="<?= e($hoje) ?>" max="<?= e($hoje) ?>" required>
                            </div>
                            <div class="campo campo-acao">
                                <button class="btn btn-primario" type="submit" <?= $contasPagamento ? '' : 'disabled' ?>>
                                    <?= icone('check', 15) ?> Pagar fatura
                                </button>
                            </div>
                        </div>
                        <p class="card-sub">O caixa só é reduzido quando a fatura é paga; a compra já entrou no orçamento pela data.</p>
                        <?php if (!$contasPagamento): ?>
                            <div class="aviso aviso-atencao">Cadastre uma conta ativa (banco, carteira ou dinheiro) para pagar a fatura.</div>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>

                <div class="tabela-scroll">
                    <table class="tabela">
                        <thead>
                            <tr>
                                <th class="col-data">Data</th>
                                <th>Descrição</th>
                                <th>Categoria</th>
                                <th class="num">Valor</th>
                                <th class="col-acoes">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($fatura['compras'] as $compra): ?>
                                <tr>
                                    <td class="col-data"><?= e(data_br((string) $compra['data'])) ?></td>
                                    <td>
                                        <div class="desc-principal">
                                            <?= e($compra['descricao']) ?>
                                            <?php if (!empty($compra['parcela_total']) && (int) $compra['parcela_total'] > 1): ?>
                                                <span class="badge badge-neutro"><?= (int) $compra['parcela_num'] ?>/<?= (int) $compra['parcela_total'] ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($compra['observacao'])): ?>
                                            <div class="desc-obs"><?= e($compra['observacao']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="categoria-marca">
                                            <span class="ponto" style="background: <?= e($compra['categoria_cor'] ?: '#64748b') ?>"></span>
                                            <?= e($compra['categoria_nome'] ?: 'sem categoria') ?>
                                        </span>
                                    </td>
                                    <td class="num valor-negativo">-<?= e(moeda($compra['valor'])) ?></td>
                                    <td class="col-acoes">
                                        <?php if (!$paga): ?>
                                            <a class="btn-icone" href="cartoes.php?cartao=<?= (int) $cartao['id'] ?>&editar_compra=<?= (int) $compra['id'] ?>#compra" title="Editar"><?= icone('editar', 16) ?></a>
                                            <form method="post" action="cartoes.php" style="display:inline">
                                                <?= csrf_campo() ?>
                                                <input type="hidden" name="acao" value="excluir_compra">
                                                <input type="hidden" name="cartao_id" value="<?= (int) $cartao['id'] ?>">
                                                <input type="hidden" name="id" value="<?= (int) $compra['id'] ?>">
                                                <button class="btn-icone btn-perigo-icone" type="submit" title="Excluir"
                                                        data-confirmar="Excluir a compra &quot;<?= e($compra['descricao']) ?>&quot;<?= !empty($compra['parcela_total']) && (int) $compra['parcela_total'] > 1 ? ' e as demais parcelas' : '' ?>?">
                                                    <?= icone('excluir', 16) ?>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="texto-mutado pequeno">fatura paga</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$fatura['compras']): ?>
                                <tr><td colspan="5"><div class="vazio">Nenhuma compra nesta fatura.</div></td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/footer.php'; ?>
