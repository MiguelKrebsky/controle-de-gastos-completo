<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/icones.php';

$titulo = $titulo ?? 'Painel';
$pagina = $pagina ?? '';
$u = usuario_logado();
$ehAdmin = usuario_e_admin($u);
$respostasPendentes = $ehAdmin ? 0 : feedback_respostas_pendentes((int) ($u['id'] ?? 0));

$nav = $ehAdmin ? [
    ['id' => 'admin', 'nome' => 'Usuários', 'url' => 'admin.php', 'icone' => 'usuario'],
] : [
    ['id' => 'painel', 'nome' => 'Painel', 'url' => 'index.php', 'icone' => 'painel'],
    ['id' => 'lancamentos', 'nome' => 'Lançamentos', 'url' => 'lancamentos.php', 'icone' => 'lista'],
    ['id' => 'importar', 'nome' => 'Importar extrato', 'url' => 'importar.php', 'icone' => 'importar'],
    ['id' => 'categorias', 'nome' => 'Categorias', 'url' => 'categorias.php', 'icone' => 'categorias'],
    ['id' => 'contas', 'nome' => 'Contas', 'url' => 'contas.php', 'icone' => 'contas'],
    ['id' => 'cartoes', 'nome' => 'Cartões de crédito', 'url' => 'cartoes.php', 'icone' => 'cartao'],
    ['id' => 'relatorios', 'nome' => 'Relatórios', 'url' => 'relatorios.php', 'icone' => 'relatorios'],
    ['id' => 'config', 'nome' => 'Configurações', 'url' => 'configuracoes.php', 'icone' => 'config'],
];
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($titulo) ?> · <?= e(APP_NOME) ?></title>
    <script>
        try {
            var tema = localStorage.getItem('gastos-tema');
            if (tema === 'light' || tema === 'dark') document.documentElement.dataset.theme = tema;
            var natalAtivo = true;
            try { natalAtivo = localStorage.getItem('gastos-natal') !== '0'; } catch (e) {}
            if (natalAtivo) document.documentElement.dataset.natal = '1';
        } catch (e) {}
    </script>
    <link rel="stylesheet" href="style.css?v=<?= e(APP_VERSAO) ?>">
</head>
<body>
<div class="sidebar-fundo" data-fechar-menu></div>

<aside class="sidebar" id="sidebar">
    <a class="logo" href="<?= $ehAdmin ? 'admin.php' : 'index.php' ?>">
        <span class="logo-marca">G$</span>
        <span class="logo-texto">
            <strong><?= e(APP_NOME) ?></strong>
            <small><?= e(APP_SUBTITULO) ?></small>
        </span>
    </a>

    <nav class="nav">
        <?php foreach ($nav as $item): ?>
            <a class="nav-item <?= $pagina === $item['id'] ? 'ativo' : '' ?>" href="<?= e($item['url']) ?>"
               <?= $pagina === $item['id'] ? 'aria-current="page"' : '' ?>>
                <?= icone($item['icone'], 19) ?>
                <span><?= e($item['nome']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-rodape">
        <?php if (!$ehAdmin): ?>
            <div class="saldo-sidebar">
                <span>saldo total</span>
                <strong><?= e(moeda(saldo_total())) ?></strong>
            </div>
        <?php endif; ?>
        <button class="nav-item natal-item" type="button" id="btn-natal" aria-pressed="false" title="Ativar tema de Natal">
            <?= icone('arvore', 19) ?><span>Tema de Natal</span>
        </button>
        <a class="nav-item" href="senha.php"><?= icone('usuario', 19) ?><span>Trocar senha</span></a>
        <form method="post" action="logout.php" style="margin:0"><?= csrf_campo() ?><button class="nav-item nav-sair" type="submit" style="background:none;border:0;width:100%;text-align:left;font:inherit;cursor:pointer"><?= icone('sair', 19) ?><span>sair</span></button></form>
        <small class="versao">v<?= e(APP_VERSAO) ?> · <?= app_online() ? 'online' : 'uso local' ?></small>
    </div>
</aside>

<div class="conteudo">
    <header class="topo">
        <div class="topo-esq">
            <button class="btn-icone menu-btn" type="button" data-menu aria-label="Abrir menu"><?= icone('menu') ?></button>
            <div>
                <h1><?= e($titulo) ?></h1>
                <p class="topo-sub"><?= e($subtitulo ?? APP_SUBTITULO) ?></p>
            </div>
        </div>
        <div class="topo-dir">
            <button class="btn btn-fantasma novidades-btn" type="button" id="btn-novidades" data-versao="<?= e(APP_VERSAO) ?>"
                    title="Novidades da versão" aria-label="Novidades da versão" aria-haspopup="dialog"
                    aria-controls="novidades-modal" aria-expanded="false">
                <?= icone('novidades', 18) ?>
                <span class="novidades-texto">Novidades</span>
                <span class="novidades-ponto" aria-hidden="true"></span>
            </button>
            <button class="btn-icone tema-btn" type="button" id="btn-tema" title="Alternar tema" aria-label="Alternar tema">
                <span class="tema-no-escuro"><?= icone('sol', 18) ?></span>
                <span class="tema-no-claro"><?= icone('lua', 18) ?></span>
            </button>
            <a class="usuario" href="senha.php">
                <?= icone('usuario', 15) ?>
                <span><?= e($u['usuario'] ?? '') ?></span>
            </a>
            <form method="post" action="logout.php" style="margin:0;display:inline"><?= csrf_campo() ?><button class="btn btn-fantasma btn-sair" type="submit"><?= icone('sair', 15) ?><span>sair</span></button></form>
        </div>
    </header>

    <main class="principal">
        <?php if ($respostasPendentes > 0): ?>
            <a class="feedback-resposta-notificacao" href="feedback.php#historico">
                <?= icone('feedback', 18) ?>
                <span>
                    <strong><?= $respostasPendentes === 1 ? 'Seu feedback foi respondido' : 'Você tem novas respostas no seu feedback' ?></strong>
                    <small>Clique para ver no seu histórico</small>
                </span>
                <?= icone('direita', 16) ?>
            </a>
        <?php endif; ?>

        <?php $f = flash(); if ($f): ?>
            <div class="flash flash-<?= e($f['tipo']) ?>" data-flash>
                <?= icone($f['tipo'] === 'erro' ? 'alerta' : 'check', 18) ?>
                <span><?= e($f['mensagem']) ?></span>
            </div>
        <?php endif; ?>
