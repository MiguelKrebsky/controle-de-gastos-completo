    </main>
    <footer class="rodape">
        <span><?= e(APP_NOME) ?> v<?= e(APP_VERSAO) ?> — <?= app_online() ? 'dados no seu servidor' : 'seus dados ficam só neste pendrive' ?> · Desenvolvido por: Miguel Krebsky | Gastos&reg; um sistema registrado sem fins lucrativos.</span>
    </footer>
</div>
<script src="app.js?v=<?= e(APP_VERSAO) ?>"></script>
<?php if (($pagina ?? '') === 'importar'): ?>
<script type="module" src="js/pdf-import.js?v=<?= e(APP_VERSAO) ?>"></script>
<?php endif; ?>
</body>
</html>
