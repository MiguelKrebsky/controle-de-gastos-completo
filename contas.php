<?php
require_once __DIR__ . '/config.php';
require_login();

$tiposConta = ['banco' => 'Banco', 'carteira' => 'Carteira digital', 'dinheiro' => 'Dinheiro', 'cartao' => 'Cartão de crédito', 'outro' => 'Outro'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verificar();
    $acao = param('acao');

    try {
        if ($acao === 'nova' || $acao === 'editar') {
            $id = (int) ($_POST['id'] ?? 0);
            $nome = texto_limitado($_POST['nome'] ?? '', 60);
            $tipo = (string) ($_POST['tipo'] ?? 'banco');
            $cor = (string) ($_POST['cor'] ?? '#6366f1');
            $saldoInicial = parse_valor($_POST['saldo_inicial'] ?? '0');
            $ativo = isset($_POST['ativo']) ? 1 : 0;

            if (!isset($tiposConta[$tipo])) {
                $tipo = 'outro';
            }
            if ($nome === '') {
                throw new InvalidArgumentException('Informe o nome da conta.');
            }
            if (!preg_match('/^#[0-9a-f]{6}$/i', $cor)) {
                $cor = '#6366f1';
            }

            if ($acao === 'nova') {
                $ordem = (int) db()->query('sELECT COALESCE(MAX(ordem), 0) + 1 FROM contas')->fetchColumn();
                $stmt = db()->prepare('INSERT INTO contas (nome, tipo, cor, saldo_inicial, ativo, ordem) VALUES (?, ?, ?, ?, ?, ?)');
                $stmt->execute([$nome, $tipo, $cor, $saldoInicial, $ativo, $ordem]);
                flash('Conta criada.');
            } else {
                if ($id <= 0) {
                    throw new InvalidArgumentException('Conta não encontrada.');
                }
                $stmt = db()->prepare('UPDATE contas sET nome = ?, tipo = ?, cor = ?, saldo_inicial = ?, ativo = ? WHERE id = ?');
                $stmt->execute([$nome, $tipo, $cor, $saldoInicial, $ativo, $id]);
                flash('Conta atualizada.');
            }
        } elseif ($acao === 'excluir') {
            $id = (int) ($_POST['id'] ?? 0);
            $stmt = db()->prepare('sELECT COUNT(*) FROM lancamentos WHERE conta_id = ?');
            $stmt->execute([$id]);
            if ((int) $stmt->fetchColumn() > 0) {
                throw new InvalidArgumentException('Essa conta já tem lançamentos. Desative-a em vez de excluir.');
            }
            $stmt = db()->prepare('DELETE FROM contas WHERE id = ?');
            $stmt->execute([$id]);
            flash('Conta excluída.');
        }
    } catch (Throwable $ex) {
        error_log('Falha em contas.php: ' . $ex->getMessage());
        $mensagem = $ex instanceof RuntimeException || $ex instanceof InvalidArgumentException ? $ex->getMessage() : 'Não foi possível concluir a operação. Tente novamente.';
        if (str_contains($ex->getMessage(), 'UNIQUE')) {
            $mensagem = 'Já existe uma conta com esse nome.';
        }
        flash($mensagem, 'erro');
    }

    redirecionar('contas.php');
}

$contas = db()->query("sELECT c.*,
        (sELECT COUNT(*) FROM lancamentos l WHERE l.conta_id = c.id) AS usos,
        c.saldo_inicial + COALESCE((sELECT sUM(CASE WHEN l.tipo = 'receita' THEN l.valor ELSE -l.valor END)
            FROM lancamentos l WHERE l.conta_id = c.id AND l.pai_id IS NULL AND l.cartao_id IS NULL), 0) AS saldo_atual
    FROM contas c
    ORDER BY c.ordem, c.nome")->fetchAll();

$totalAtual = 0.0;
$totalInicial = 0.0;
foreach ($contas as $c) {
    $totalAtual += (float) $c['saldo_atual'];
    $totalInicial += (float) $c['saldo_inicial'];
}

$titulo = 'Contas';
$subtitulo = 'Bancos, carteiras e dinheiro em espécie';
$pagina = 'contas';
require __DIR__ . '/header.php';
?>

<div class="grade-stats mb-18">
    <article class="stat stat-saldo">
        <div class="stat-topo">
            <span class="stat-rotulo">saldo total</span>
            <span class="stat-icone"><?= icone('contas', 18) ?></span>
        </div>
        <div class="stat-valor <?= $totalAtual >= 0 ? 'texto-verde' : 'texto-vermelho' ?>"><?= e(moeda($totalAtual)) ?></div>
        <div class="stat-extra"><span>somatório de todas as contas</span></div>
    </article>

    <article class="stat stat-receita">
        <div class="stat-topo">
            <span class="stat-rotulo">saldo inicial informado</span>
            <span class="stat-icone"><?= icone('calendario', 18) ?></span>
        </div>
        <div class="stat-valor"><?= e(moeda($totalInicial)) ?></div>
        <div class="stat-extra"><span>Base antes dos lançamentos</span></div>
    </article>

    <article class="stat stat-previsao">
        <div class="stat-topo">
            <span class="stat-rotulo">Contas cadastradas</span>
            <span class="stat-icone"><?= icone('lista', 18) ?></span>
        </div>
        <div class="stat-valor"><?= count($contas) ?></div>
        <div class="stat-extra"><span>santander, Mercado Pago e outras</span></div>
    </article>
</div>

<section class="card mb-18">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">Nova conta</h2>
            <p class="card-sub">Cadastre onde o dinheiro fica e o saldo de partida.</p>
        </div>
        <?= icone('mais', 20) ?>
    </div>

    <form method="post" action="" class="form-grid">
        <?= csrf_campo() ?>
        <input type="hidden" name="acao" value="nova">
        <div class="linha-campos">
            <div class="campo span-2">
                <label for="conta-nome">Nome</label>
                <input type="text" id="conta-nome" name="nome" placeholder="Ex.: santander, Mercado Pago, Carteira..." required maxlength="60">
            </div>
            <div class="campo">
                <label for="conta-tipo">Tipo</label>
                <select id="conta-tipo" name="tipo">
                    <?php foreach ($tiposConta as $chave => $rotulo): ?>
                        <option value="<?= e($chave) ?>"><?= e($rotulo) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="campo">
                <label for="conta-cor">Cor</label>
                <input type="color" id="conta-cor" name="cor" value="#6366f1" style="height:41px;padding:4px">
            </div>
            <div class="campo">
                <label for="conta-saldo">saldo inicial (R$)</label>
                <input class="input-valor" type="text" id="conta-saldo" name="saldo_inicial" value="0,00" inputmode="decimal">
            </div>
            <div class="campo campo-check" style="justify-content:flex-end;padding-bottom:9px">
                <input type="checkbox" id="conta-ativa" name="ativo" value="1" checked>
                <label for="conta-ativa">Ativa</label>
            </div>
        </div>
        <div class="form-acoes">
            <button class="btn btn-primario" type="submit"><?= icone('mais', 16) ?> Criar conta</button>
        </div>
    </form>
</section>

<section class="card">
    <div class="card-cabecalho">
        <div>
            <h2 class="card-titulo">suas contas</h2>
            <p class="card-sub">saldo atual = saldo inicial + receitas − despesas.</p>
        </div>
        <?= icone('contas', 20) ?>
    </div>

    <div class="tabela-scroll">
        <table class="tabela">
            <thead>
                <tr>
                    <th>Conta</th>
                    <th>Tipo</th>
                    <th class="num">saldo inicial</th>
                    <th class="num">saldo atual</th>
                    <th class="num">Lançamentos</th>
                    <th>status</th>
                    <th class="col-acoes">Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($contas as $c): ?>
                    <?php
                    $ativa = (int) $c['ativo'] === 1;
                    $saldoAtual = (float) $c['saldo_atual'];
                    ?>
                    <tr>
                        <td>
                            <span class="categoria-marca">
                                <span class="ponto" style="background: <?= e($c['cor']) ?>"></span>
                                <strong><?= e($c['nome']) ?></strong>
                            </span>
                        </td>
                        <td class="texto-suave"><?= e($tiposConta[$c['tipo']] ?? ucfirst($c['tipo'])) ?></td>
                        <td class="num texto-suave"><?= e(moeda($c['saldo_inicial'])) ?></td>
                        <td class="num <?= $saldoAtual >= 0 ? 'valor-positivo' : 'valor-negativo' ?>"><?= e(moeda($saldoAtual)) ?></td>
                        <td class="num texto-suave"><?= (int) $c['usos'] ?></td>
                        <td>
                            <span class="badge <?= $ativa ? 'badge-receita' : 'badge-neutro' ?>"><?= $ativa ? 'Ativa' : 'Inativa' ?></span>
                        </td>
                        <td class="col-acoes">
                            <button class="btn-icone" type="button" data-editar="#conta-<?= (int) $c['id'] ?>" title="Editar"><?= icone('editar', 16) ?></button>
                            <form method="post" action="" style="display:inline">
                                <?= csrf_campo() ?>
                                <input type="hidden" name="acao" value="excluir">
                                <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                <button class="btn-icone btn-perigo-icone" type="submit" title="Excluir"
                                        data-confirmar="Excluir a conta &quot;<?= e($c['nome']) ?>&quot;?"><?= icone('excluir', 16) ?></button>
                            </form>
                        </td>
                    </tr>
                    <tr class="edit-row" id="conta-<?= (int) $c['id'] ?>" hidden>
                        <td colspan="7">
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
                                        <label>Tipo</label>
                                        <select name="tipo">
                                            <?php foreach ($tiposConta as $chave => $rotulo): ?>
                                                <option value="<?= e($chave) ?>" <?= $c['tipo'] === $chave ? 'selected' : '' ?>><?= e($rotulo) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="campo">
                                        <label>Cor</label>
                                        <input type="color" name="cor" value="<?= e($c['cor']) ?>" style="height:41px;padding:4px">
                                    </div>
                                    <div class="campo">
                                        <label>saldo inicial (R$)</label>
                                        <input class="input-valor" type="text" name="saldo_inicial" value="<?= e(number_format((float) $c['saldo_inicial'], 2, ',', '.')) ?>" inputmode="decimal">
                                    </div>
                                    <div class="campo campo-check" style="justify-content:flex-end;padding-bottom:9px">
                                        <input type="checkbox" id="ativa-<?= (int) $c['id'] ?>" name="ativo" value="1" <?= $ativa ? 'checked' : '' ?>>
                                        <label for="ativa-<?= (int) $c['id'] ?>">Ativa</label>
                                    </div>
                                </div>
                                <div class="form-acoes">
                                    <button class="btn btn-secundario" type="button" data-editar="#conta-<?= (int) $c['id'] ?>">Cancelar</button>
                                    <button class="btn btn-primario" type="submit"><?= icone('check', 16) ?> salvar</button>
                                </div>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$contas): ?>
                    <tr><td colspan="7"><div class="vazio">Nenhuma conta cadastrada.</div></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php require __DIR__ . '/footer.php'; ?>
