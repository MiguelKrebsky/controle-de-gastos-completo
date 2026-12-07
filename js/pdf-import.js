import * as pdfjsLib from '../assets/pdfjs/pdf.min.mjs';

pdfjsLib.GlobalWorkerOptions.workerSrc = new URL('../assets/pdfjs/pdf.worker.min.mjs', import.meta.url).href;

const form = document.getElementById('form-importar');
const input = document.getElementById('arquivo-pdf');
const texto = document.getElementById('texto-pdf');
const status = document.querySelector('[data-pdf-status]');

function agruparLinhas(items) {
    const validos = items.filter((item) => 'str' in item && item.str !== '');
    const linhas = [];

    for (const item of validos) {
        const y = item.transform[5];
        let linha = linhas.find((atual) => Math.abs(atual.y - y) <= 2.5);
        if (!linha) {
            linha = { y, items: [] };
            linhas.push(linha);
        }
        linha.items.push(item);
    }

    linhas.sort((a, b) => b.y - a.y);

    const saida = [];
    let yAnterior = null;

    for (const linha of linhas) {
        if (yAnterior !== null && yAnterior - linha.y > 15) {
            saida.push('');
        }
        yAnterior = linha.y;

        linha.items.sort((a, b) => a.transform[4] - b.transform[4]);

        let conteudo = '';
        let xAnterior = null;
        for (const item of linha.items) {
            const x = item.transform[4];
            if (xAnterior !== null) {
                const espaco = x - xAnterior;
                if (espaco > 18) {
                    conteudo += '\t';
                } else if (!conteudo.endsWith(' ') && !item.str.startsWith(' ')) {
                    conteudo += ' ';
                }
            }
            conteudo += item.str;
            xAnterior = x + (item.width ?? 0);
        }

        saida.push(conteudo.replace(/[ \t]+$/g, ''));
    }

    return saida;
}

async function extrairTexto(arquivo) {
    const dados = new Uint8Array(await arquivo.arrayBuffer());
    const tarefa = pdfjsLib.getDocument({ data: dados, useSystemFonts: true });

    tarefa.onPassword = (atualizarSenha) => {
        const senha = window.prompt('Este PDF tem senha. Digite a senha para abrir:');
        if (senha === null) {
            tarefa.destroy();
            return;
        }
        atualizarSenha(senha);
    };

    const pdf = await tarefa.promise;
    const paginas = [];

    try {
        for (let numero = 1; numero <= pdf.numPages; numero++) {
            const pagina = await pdf.getPage(numero);
            const conteudo = await pagina.getTextContent();
            paginas.push(agruparLinhas(conteudo.items).join('\n'));
        }
    } finally {
        try {
            await tarefa.destroy();
        } catch (erro) {
            console.warn('Falha ao liberar o PDF:', erro);
        }
    }

    return paginas.join('\n\n') + '\n';
}

function avisar(mensagem) {
    if (status) status.textContent = mensagem;
}

if (form && input && texto) {
    let enviando = false;

    input.addEventListener('change', () => {
        texto.value = '';
        avisar('');
    });

    form.addEventListener('submit', async (event) => {
        if (enviando || !input.files || input.files.length !== 1) {
            return;
        }

        event.preventDefault();
        enviando = true;
        const botao = form.querySelector('button[type="submit"]');
        if (botao) botao.disabled = true;
        avisar('Lendo o PDF no navegador...');

        try {
            const extraido = await extrairTexto(input.files[0]);
            if (extraido.trim() === '') {
                throw new Error('O PDF não contém texto selecionável.');
            }
            texto.value = extraido;
            avisar('PDF lido. Enviando para análise...');
            form.submit();
        } catch (erro) {
            console.error(erro);
            texto.value = '';
            avisar('Não foi possível ler no navegador. Tentando no servidor...');
            enviando = false;
            if (botao) botao.disabled = false;
            form.submit();
        }
    });
}
