(function () {
    'use strict';

    var raiz = document.documentElement;

    /* Tema claro/escuro -------------------------------------------------- */
    var btnTema = document.getElementById('btn-tema');
    if (btnTema) {
        btnTema.addEventListener('click', function () {
            var atual = raiz.dataset.theme === 'light' ? 'light' : 'dark';
            var novo = atual === 'light' ? 'dark' : 'light';
            raiz.dataset.theme = novo;
            try { localStorage.setItem('gastos-tema', novo); } catch (e) {}
        });
    }

    /* Tema de Natal ------------------------------------------------------- */
    var btnNatal = document.getElementById('btn-natal');
    if (btnNatal) {
        var atualizarNatal = function () {
            var ativo = raiz.dataset.natal === '1';
            btnNatal.setAttribute('aria-pressed', ativo ? 'true' : 'false');
            btnNatal.title = ativo ? 'Desativar tema de Natal' : 'Ativar tema de Natal';
        };

        atualizarNatal();

        btnNatal.addEventListener('click', function () {
            var ativo = raiz.dataset.natal === '1';
            if (ativo) {
                raiz.removeAttribute('data-natal');
            } else {
                raiz.dataset.natal = '1';
            }
            try { localStorage.setItem('gastos-natal', ativo ? '0' : '1'); } catch (e) {}
            atualizarNatal();
        });
    }

    /* Novidades da versao + aviso de feedback ----------------------------- */
    var btnNovidades = document.getElementById('btn-novidades');
    var modalNovidades = document.getElementById('novidades-modal');
    var chaveNovidades = 'gastos-novidades-vistas-v2';

    var modalFeedbackAviso = document.getElementById('feedback-aviso-modal');
    var chaveFeedbackAviso = 'gastos-feedback-aviso-visto';
    var feedbackAvisoVisto = true;

    try {
        feedbackAvisoVisto = !modalFeedbackAviso || localStorage.getItem(chaveFeedbackAviso) === '1';
    } catch (e) {}

    function abrirFeedbackAviso() {
        if (!modalFeedbackAviso || feedbackAvisoVisto) return false;
        if (window.location.pathname.indexOf('feedback.php') !== -1) {
            feedbackAvisoVisto = true;
            try { localStorage.setItem(chaveFeedbackAviso, '1'); } catch (e) {}
            return false;
        }
        if (modalNovidades && modalNovidades.open) {
            window.setTimeout(abrirFeedbackAviso, 500);
            return true;
        }
        if (typeof modalFeedbackAviso.showModal === 'function') {
            if (!modalFeedbackAviso.open) modalFeedbackAviso.showModal();
        } else {
            modalFeedbackAviso.setAttribute('open', '');
        }
        feedbackAvisoVisto = true;
        try { localStorage.setItem(chaveFeedbackAviso, '1'); } catch (e) {}
        return true;
    }

    function fecharFeedbackAviso() {
        if (!modalFeedbackAviso) return;
        if (typeof modalFeedbackAviso.close === 'function') {
            if (modalFeedbackAviso.open) modalFeedbackAviso.close();
        } else {
            modalFeedbackAviso.removeAttribute('open');
        }
    }

    if (modalFeedbackAviso) {
        document.querySelectorAll('[data-fechar-feedback-aviso]').forEach(function (botao) {
            botao.addEventListener('click', function () {
                fecharFeedbackAviso();
            });
        });

        modalFeedbackAviso.addEventListener('click', function (e) {
            if (e.target === modalFeedbackAviso) fecharFeedbackAviso();
        });
    }

    if (btnNovidades && modalNovidades) {
        var versaoNovidades = btnNovidades.getAttribute('data-versao') || '';
        var novidadesVistas = true;
        var novidadesAutoAberta = false;

        try {
            novidadesVistas = !versaoNovidades || localStorage.getItem(chaveNovidades) === versaoNovidades;
        } catch (e) {}

        if (!novidadesVistas) {
            btnNovidades.classList.add('tem-novidade');
        }

        function abrirNovidades(auto) {
            if (typeof modalNovidades.showModal === 'function') {
                if (!modalNovidades.open) modalNovidades.showModal();
            } else {
                modalNovidades.setAttribute('open', '');
            }
            novidadesAutoAberta = !!auto;
            btnNovidades.setAttribute('aria-expanded', 'true');
            btnNovidades.classList.remove('tem-novidade');
            try { localStorage.setItem(chaveNovidades, versaoNovidades); } catch (e) {}
        }

        function depoisDeNovidades() {
            if (novidadesAutoAberta) {
                novidadesAutoAberta = false;
                window.setTimeout(abrirFeedbackAviso, 300);
            }
        }

        function fecharNovidades() {
            if (typeof modalNovidades.close === 'function') {
                if (modalNovidades.open) modalNovidades.close();
            } else {
                modalNovidades.removeAttribute('open');
                depoisDeNovidades();
            }
            btnNovidades.setAttribute('aria-expanded', 'false');
        }

        btnNovidades.addEventListener('click', function () {
            abrirNovidades(false);
        });

        document.querySelectorAll('[data-fechar-novidades]').forEach(function (botao) {
            botao.addEventListener('click', fecharNovidades);
        });

        modalNovidades.addEventListener('close', function () {
            btnNovidades.setAttribute('aria-expanded', 'false');
            depoisDeNovidades();
        });

        modalNovidades.addEventListener('click', function (e) {
            if (e.target === modalNovidades) fecharNovidades();
        });

        if (!novidadesVistas) {
            window.setTimeout(function () { abrirNovidades(true); }, 350);
        } else {
            window.setTimeout(abrirFeedbackAviso, 700);
        }
    } else {
        window.setTimeout(abrirFeedbackAviso, 700);
    }

    /* Menu lateral no celular -------------------------------------------- */
    var btnMenu = document.querySelector('[data-menu]');
    var sidebar = document.getElementById('sidebar');
    var fundo = document.querySelector('[data-fechar-menu]');

    function fecharMenu() {
        document.body.classList.remove('menu-aberto');
        if (sidebar) sidebar.classList.remove('aberta');
    }

    if (btnMenu && sidebar) {
        btnMenu.addEventListener('click', function () {
            var aberto = sidebar.classList.toggle('aberta');
            document.body.classList.toggle('menu-aberto', aberto);
        });
    }
    if (fundo) fundo.addEventListener('click', fecharMenu);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') fecharMenu();
    });

    /* Formulários com envio automático ----------------------------------- */
    document.querySelectorAll('.auto-enviar').forEach(function (campo) {
        campo.addEventListener('change', function () {
            var form = campo.closest('form');
            if (form) form.submit();
        });
    });

    /* Linhas de edição ---------------------------------------------------- */
    document.querySelectorAll('[data-editar]').forEach(function (botao) {
        botao.addEventListener('click', function () {
            var alvo = document.querySelector(botao.getAttribute('data-editar'));
            if (!alvo) return;
            var abrir = alvo.hasAttribute('hidden');
            document.querySelectorAll('.edit-row').forEach(function (linha) {
                if (linha !== alvo) linha.setAttribute('hidden', '');
            });
            if (abrir) {
                alvo.removeAttribute('hidden');
                var primeiro = alvo.querySelector('input:not([type=hidden]), select');
                if (primeiro) primeiro.focus();
            } else {
                alvo.setAttribute('hidden', '');
            }
        });
    });

    /* Seleção em lote ----------------------------------------------------- */
    var formLote = document.getElementById('form-lote');
    var marcarTodos = document.getElementById('marcar-todos');
    var contagem = document.getElementById('lote-contagem');

    function caixasLote() {
        return Array.prototype.slice.call(document.querySelectorAll('.item-lote'));
    }

    function atualizarLote() {
        var caixas = caixasLote();
        var marcadas = caixas.filter(function (c) { return c.checked; });
        if (contagem) {
            contagem.innerHTML = '<strong>' + marcadas.length + '</strong> de ' + caixas.length + ' selecionado(s)';
        }
        if (marcarTodos) {
            marcarTodos.checked = caixas.length > 0 && marcadas.length === caixas.length;
            marcarTodos.indeterminate = marcadas.length > 0 && marcadas.length < caixas.length;
        }
        caixas.forEach(function (c) {
            var linha = c.closest('tr');
            if (linha) linha.classList.toggle('selecionada', c.checked);
        });
    }

    if (marcarTodos) {
        marcarTodos.addEventListener('change', function () {
            caixasLote().forEach(function (c) { c.checked = marcarTodos.checked; });
            atualizarLote();
        });
    }

    document.querySelectorAll('.item-lote').forEach(function (c) {
        c.addEventListener('change', atualizarLote);
    });

    if (formLote) {
        formLote.addEventListener('submit', function (e) {
            var marcadas = caixasLote().filter(function (c) { return c.checked; });
            if (marcadas.length === 0) {
                e.preventDefault();
                window.alert('Selecione pelo menos um lançamento.');
                return;
            }
            var acao = formLote.querySelector('[name="acao_lote"]');
            if (acao && !acao.value) {
                e.preventDefault();
                window.alert('Escolha uma ação para aplicar aos selecionados.');
                return;
            }
            if (acao && acao.value === 'excluir' && !window.confirm('Excluir ' + marcadas.length + ' lançamento(s)? Essa ação não pode ser desfeita.')) {
                e.preventDefault();
            }
        });
    }

    atualizarLote();

    /* Confirmações -------------------------------------------------------- */
    document.querySelectorAll('[data-confirmar]').forEach(function (el) {
        el.addEventListener('click', function (e) {
            var msg = el.getAttribute('data-confirmar') || 'Tem certeza?';
            if (!window.confirm(msg)) {
                e.preventDefault();
            }
        });
    });

    /* Mensagens que somem -------------------------------------------------- */
    document.querySelectorAll('[data-flash]').forEach(function (el) {
        window.setTimeout(function () {
            el.classList.add('saindo');
            window.setTimeout(function () {
                if (el.parentNode) el.parentNode.removeChild(el);
            }, 350);
        }, 6500);
    });

    /* Upload de extrato ---------------------------------------------------- */
    var inputArquivo = document.getElementById('arquivo-pdf');
    var dropzone = document.getElementById('dropzone');
    var nomeArquivo = document.querySelector('[data-arquivo-nome]');

    function mostrarArquivo() {
        if (!inputArquivo || !nomeArquivo) return;
        if (inputArquivo.files && inputArquivo.files.length === 1) {
            nomeArquivo.textContent = inputArquivo.files[0].name + ' · ' + formatarTamanho(inputArquivo.files[0].size);
            nomeArquivo.classList.add('visivel');
        } else {
            nomeArquivo.classList.remove('visivel');
        }
    }

    function formatarTamanho(bytes) {
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(1).replace('.', ',') + ' MB';
        if (bytes >= 1024) return Math.round(bytes / 1024) + ' KB';
        return bytes + ' B';
    }

    if (inputArquivo) {
        inputArquivo.addEventListener('change', mostrarArquivo);
    }

    if (dropzone && inputArquivo) {
        ['dragenter', 'dragover'].forEach(function (evento) {
            dropzone.addEventListener(evento, function (e) {
                e.preventDefault();
                dropzone.classList.add('arrastando');
            });
        });
        ['dragleave', 'drop'].forEach(function (evento) {
            dropzone.addEventListener(evento, function (e) {
                e.preventDefault();
                dropzone.classList.remove('arrastando');
            });
        });
        dropzone.addEventListener('drop', function (e) {
            if (e.dataTransfer && e.dataTransfer.files.length) {
                inputArquivo.files = e.dataTransfer.files;
                mostrarArquivo();
            }
        });
    }

    /* Prévia da importação -------------------------------------------------- */
    var previaTodos = document.getElementById('previa-todos');
    var linhasPrevia = Array.prototype.slice.call(document.querySelectorAll('.linha-previa'));

    function atualizarPrevia() {
        var marcadas = linhasPrevia.filter(function (c) { return c.checked; });
        var alvo = document.querySelector('[data-previa-contagem]');
        if (alvo) {
            alvo.innerHTML = '<strong>' + marcadas.length + '</strong> de ' + linhasPrevia.length + ' lançamento(s) serão importados';
        }
        var botao = document.getElementById('btn-importar');
        if (botao) {
            botao.disabled = marcadas.length === 0;
        }
        if (previaTodos) {
            previaTodos.checked = linhasPrevia.length > 0 && marcadas.length === linhasPrevia.length;
            previaTodos.indeterminate = marcadas.length > 0 && marcadas.length < linhasPrevia.length;
        }
    }

    if (previaTodos) {
        previaTodos.addEventListener('change', function () {
            linhasPrevia.forEach(function (c) {
                if (!c.disabled) c.checked = previaTodos.checked;
            });
            atualizarPrevia();
        });
    }

    linhasPrevia.forEach(function (c) {
        c.addEventListener('change', atualizarPrevia);
    });

    atualizarPrevia();
})();
