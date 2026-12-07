    </main>
    <footer class="rodape">
        <span><?= e(APP_NOME) ?> v<?= e(APP_VERSAO) ?> — <?= app_online() ? 'dados no seu servidor' : 'seus dados ficam só neste pendrive' ?> · Desenvolvido por: Miguel Krebsky</span>
    </footer>
</div>
<script src="app.js?v=<?= e(APP_VERSAO) ?>"></script>
<?php if (($pagina ?? '') === 'importar'): ?>
<script type="module" src="js/pdf-import.js?v=<?= e(APP_VERSAO) ?>"></script>
<?php endif; ?>
</body>
</html>
