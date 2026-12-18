    </main>
    <footer class="rodape">
        <span><?= e(APP_NOME) ?> v<?= e(APP_VERSAO) ?> — <?= app_online() ? 'dados no seu servidor' : 'seus dados ficam só neste pendrive' ?> · Desenvolvido por: Miguel Krebsky | Gastos&reg; um sistema registrado sem fins lucrativos.</span>
        <?php if (empty($ehAdmin)): ?>
            <a class="rodape-feedback" href="feedback.php?pagina=<?= e(basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'))) ?>">
                <?= icone('feedback', 14) ?>
                <span>Feedback</span>
            </a>
        <?php endif; ?>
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
            <span class="novidade-versao">1.8.1</span>
            <div>
                <h3>Correção na troca de senha do admin</h3>
                <p>Corrigimos um problema em que a senha do admin, mesmo após a mensagem de sucesso, voltava para a anterior. Agora a nova senha definida na tela de troca de senha é mantida normalmente.</p>
            </div>
        </article>
        <article class="novidade">
            <span class="novidade-versao">1.8.0</span>
            <div>
                <h3>Verificação anti-robô e conta mais protegida</h3>
                <p>O cadastro e os acessos suspeitos agora pedem uma continha simples para confirmar que é você, não um robô. Também reforçamos a proteção da sua conta: limite de tentativas de login e confirmação com a senha atual para trocar o email de recuperação, baixar backup e restaurar dados, além de melhorias gerais de segurança, estabilidade e um polimento visual com leitura mais confortável.</p>
            </div>
        </article>
        <article class="novidade">
            <span class="novidade-versao">1.7.0</span>
            <div>
                <h3>Histórico e respostas de feedback</h3>
                <p>Agora suas mensagens ficam salvas no seu histórico. O admin pode responder, você vê o status lido e recebe um aviso quando houver resposta nova. Também é possível excluir mensagens do seu histórico.</p>
            </div>
        </article>
        <article class="novidade">
            <span class="novidade-versao">1.6.3</span>
            <div>
                <h3>Feedback no rodapé</h3>
                <p>O link Feedback agora fica em destaque. Envie sugestões, ideias ou problemas e o admin recebe em Administração &gt; Feedback.</p>
            </div>
        </article>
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
        <span>Atualizado em 18/12/2026</span>
        <button class="btn btn-primario" type="button" data-fechar-novidades>Entendi</button>
    </div>
</dialog>
<?php if (empty($ehAdmin)): ?>
<dialog class="modal-novidades modal-feedback-aviso" id="feedback-aviso-modal" aria-labelledby="feedback-aviso-titulo">
    <div class="modal-novidades-topo">
        <div>
            <span class="modal-novidades-etiqueta"><?= icone('feedback', 14) ?> Feedback</span>
            <h2 id="feedback-aviso-titulo">Ajude a melhorar o Gastos</h2>
        </div>
        <button class="btn-icone" type="button" data-fechar-feedback-aviso aria-label="Fechar aviso de feedback"><?= icone('x', 18) ?></button>
    </div>
    <div class="modal-novidades-corpo">
        <article class="novidade">
            <span class="novidade-versao">Dica</span>
            <div>
                <h3>Envie sua sugestão</h3>
                <p>Encontrou um problema ou tem uma ideia? Use o link Feedback no rodapé. Escreva em poucos minutos e acompanhe o histórico, o status e as respostas do admin na mesma página.</p>
            </div>
        </article>
    </div>
    <div class="modal-novidades-rodape">
        <button class="btn btn-secundario" type="button" data-fechar-feedback-aviso>Agora não</button>
        <a class="btn btn-primario" href="feedback.php?pagina=<?= e(basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'))) ?>" data-fechar-feedback-aviso><?= icone('enviar', 16) ?> Enviar feedback</a>
    </div>
</dialog>
<?php endif; ?>
<script src="app.js?v=<?= e(APP_VERSAO) ?>"></script>
<?php if (($pagina ?? '') === 'importar'): ?>
<script type="module" src="js/pdf-import.js?v=<?= e(APP_VERSAO) ?>"></script>
<?php endif; ?>
</body>
</html>
