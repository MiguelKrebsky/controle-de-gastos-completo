    </main>
    <footer class="rodape">
        <span><?= e(APP_NOME) ?> v<?= e(APP_VERSAO) ?> — <?= app_online() ? 'dados no seu servidor' : 'seus dados ficam só neste pendrive' ?> · Desenvolvido por: Miguel Krebsky | Gastos&reg; um sistema registrado sem fins lucrativos.</span>
    </footer>
</div>
<dialog class="modal-novidades" id="novidades-modal" aria-labelledby="novidades-titulo">
    <div class="modal-novidades-topo">
        <div>
            <span class="modal-novidades-etiqueta"><?= icone('novidades', 14) ?> Novidades</span>
            <h2 id="novidades-titulo">Gastos v<?= e(APP_VERSAO) ?></h2>
        </div>
        <button class="btn-icone" type="button" data-fechar-novidades aria-label="Fechar novidades"><?= icone('x', 18) ?></button>
    </div>
    <div class="modal-novidades-corpo">
        <article class="novidade">
            <span class="novidade-versao">1.6.3</span>
            <div>
                <h3>Faturas na ordem certa</h3>
                <p>A fatura do mês atual aparece primeiro, as futuras logo abaixo e as antigas por último.</p>
            </div>
        </article>
        <article class="novidade">
            <span class="novidade-versao">1.6.2</span>
            <div>
                <h3>Faturas pagas editáveis</h3>
                <p>Agora você pode corrigir a conta e a data do pagamento ou excluir o pagamento e reabrir a fatura. O valor volta ao saldo da conta e as compras continuam na fatura.</p>
            </div>
        </article>
    </div>
    <div class="modal-novidades-rodape">
        <span>Atualizado em 09/12/2026</span>
        <button class="btn btn-primario" type="button" data-fechar-novidades>Entendi</button>
    </div>
</dialog>
<script src="app.js?v=<?= e(APP_VERSAO) ?>"></script>
<?php if (($pagina ?? '') === 'importar'): ?>
<script type="module" src="js/pdf-import.js?v=<?= e(APP_VERSAO) ?>"></script>
<?php endif; ?>
</body>
</html>
