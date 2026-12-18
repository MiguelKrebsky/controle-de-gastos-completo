<?php
/**
 * Leitura de extratos PDF (Santander / Mercado Pago / genérico).
 *
 * O texto é extraído com pdftotext (Poppler portable) e interpretado por
 * parágrafos. Extratos costumam separar cada lançamento por linhas em branco,
 * com a descrição antes e/ou depois da linha que contém data e valores.
 */

function extrair_texto_pdf(string $caminho): array
{
    if (!is_file($caminho)) {
        return ['ok' => false, 'texto' => '', 'erro' => 'Arquivo não encontrado.'];
    }
    if (!function_exists('proc_open')) {
        return ['ok' => false, 'texto' => '', 'erro' => 'Leitura de PDF no servidor indisponível. Use um navegador atualizado para ler o PDF.'];
    }
    if (!is_file(PDFTOTEXT)) {
        return ['ok' => false, 'texto' => '', 'erro' => 'pdftotext.exe não encontrado em ferramentas/poppler.'];
    }

    $tentativas = [['-layout', '-enc', 'UTF-8'], ['-raw', '-enc', 'UTF-8'], ['-enc', 'UTF-8']];
    $ultimoErro = '';

    foreach ($tentativas as $argumentos) {
        $comando = array_merge([PDFTOTEXT], $argumentos, [$caminho, '-']);
        $descritores = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $processo = @proc_open($comando, $descritores, $pipes);
        if (!is_resource($processo)) {
            $ultimoErro = 'Não foi possível executar o pdftotext.';
            continue;
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $saida = '';
        $erro = '';
        $limiteSaida = 5 * 1024 * 1024;
        $prazo = microtime(true) + 10;
        $excedeu = false;
        while (true) {
            $status = proc_get_status($processo);
            $trecho = stream_get_contents($pipes[1]);
            if (is_string($trecho) && $trecho !== '') {
                $saida .= $trecho;
            }
            $trechoErro = stream_get_contents($pipes[2]);
            if (is_string($trechoErro) && $trechoErro !== '' && strlen($erro) < 65536) {
                $erro .= substr($trechoErro, 0, 65536 - strlen($erro));
            }
            if (strlen($saida) > $limiteSaida) {
                $excedeu = true;
                proc_terminate($processo);
                break;
            }
            if (!$status['running']) {
                $restante = stream_get_contents($pipes[1]);
                if (is_string($restante)) {
                    $saida .= $restante;
                }
                break;
            }
            if (microtime(true) > $prazo) {
                $excedeu = true;
                proc_terminate($processo);
                break;
            }
            usleep(20000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $codigo = proc_close($processo);
        if ($excedeu) {
            return ['ok' => false, 'texto' => '', 'erro' => 'O PDF demorou demais ou gerou texto demais para ler no servidor. Tente um extrato menor ou leia pelo navegador.'];
        }
        if ($codigo === 0 && trim($saida) !== '') {
            return ['ok' => true, 'texto' => $saida, 'erro' => ''];
        }
        error_log('pdftotext falhou (codigo ' . $codigo . '): ' . substr(trim((string) $erro), 0, 300));
        $ultimoErro = 'Não foi possível ler o texto deste PDF no servidor. Tente ler pelo navegador.';
    }

    return ['ok' => false, 'texto' => '', 'erro' => $ultimoErro ?: 'Não foi possível extrair texto do PDF.'];
}

function detectar_banco(string $texto, string $nomeArquivo = ''): string
{
    $arquivo = normalizar($nomeArquivo);
    if (str_contains($arquivo, 'mercado') || str_contains($arquivo, 'mercadopago')) {
        return 'mercadopago';
    }
    if (str_contains($arquivo, 'santander')) {
        return 'santander';
    }
    if (str_contains($arquivo, 'nubank')) {
        return 'nubank';
    }
    if (str_contains($arquivo, 'banco do brasil') || str_contains($arquivo, 'bb')) {
        return 'bb';
    }
    if (str_contains($arquivo, 'caixa')) {
        return 'caixa';
    }
    if (str_contains($arquivo, 'itau')) {
        return 'itau';
    }
    if (str_contains($arquivo, 'bradesco')) {
        return 'bradesco';
    }

    $t = normalizar($texto);
    if (str_contains($t, 'id da operacao') || str_contains($t, 'mercado pago') || str_contains($t, 'mercadopago')) {
        return 'mercadopago';
    }
    if (str_contains($t, 'santander')) {
        return 'santander';
    }
    if (str_contains($t, 'nubank')) {
        return 'nubank';
    }
    if (str_contains($t, 'banco do brasil')) {
        return 'bb';
    }
    if (str_contains($t, 'caixa economica') || str_contains($t, 'caixa federal')) {
        return 'caixa';
    }
    if (str_contains($t, 'itau')) {
        return 'itau';
    }
    if (str_contains($t, 'bradesco')) {
        return 'bradesco';
    }
    return 'generico';
}

function nome_banco(string $banco): string
{
    $nomes = [
        'santander' => 'Santander',
        'mercadopago' => 'Mercado Pago',
        'nubank' => 'Nubank',
        'bb' => 'Banco do Brasil',
        'caixa' => 'Caixa',
        'itau' => 'Itaú',
        'bradesco' => 'Bradesco',
        'generico' => 'Banco',
    ];
    return $nomes[$banco] ?? ucfirst($banco);
}

function detectar_ano(string $texto, ?int $padrao = null): int
{
    $padrao = $padrao ?? (int) date('Y');
    if (preg_match_all('/\b(20\d{2})\b/', $texto, $m)) {
        $contagem = array_count_values($m[1]);
        arsort($contagem);
        $ano = (int) array_key_first($contagem);
        if ($ano >= 2000 && $ano <= 2100) {
            return $ano;
        }
    }
    return $padrao;
}

function mes_nome_numero(string $nome): ?int
{
    $nomes = [
        'janeiro' => 1, 'fevereiro' => 2, 'marco' => 3, 'março' => 3, 'abril' => 4,
        'maio' => 5, 'junho' => 6, 'julho' => 7, 'agosto' => 8, 'setembro' => 9,
        'outubro' => 10, 'novembro' => 11, 'dezembro' => 12,
    ];
    return $nomes[normalizar($nome)] ?? null;
}

function data_no_inicio(string $linha, int $anoPadrao): ?array
{
    $limpa = trim($linha);
    $limpa = preg_replace('/^(?:segunda|terca|terça|quarta|quinta|sexta|sabado|sábado|domingo)[a-zç]*[,\s\-]+/iu', '', $limpa) ?? $limpa;

    if (preg_match('#^(\d{1,2})[/.\-](\d{1,2})(?:[/.\-](\d{2,4}))?#', $limpa, $m)) {
        $dia = (int) $m[1];
        $mes = (int) $m[2];
        $ano = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : $anoPadrao;
        if ($ano < 100) {
            $ano += 2000;
        }
        if (checkdate($mes, $dia, $ano)) {
            $resto = ltrim(substr($limpa, strlen($m[0])));
            return [sprintf('%04d-%02d-%02d', $ano, $mes, $dia), $resto];
        }
    }

    if (preg_match('/^(\d{1,2})\s+de\s+([a-zçãéêíóôú]+)(?:\s+de\s+(\d{2,4}))?/iu', $limpa, $m)) {
        $dia = (int) $m[1];
        $mes = mes_nome_numero($m[2]);
        $ano = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : $anoPadrao;
        if ($ano < 100) {
            $ano += 2000;
        }
        if ($mes && checkdate($mes, $dia, $ano)) {
            $resto = ltrim(substr($limpa, strlen($m[0])));
            return [sprintf('%04d-%02d-%02d', $ano, $mes, $dia), $resto];
        }
    }

    return null;
}

function extrair_valores(string $linha): array
{
    $regex = '/(?<![\d])(?<sinal>[+\-])?\s*(?:R\$\s*)?(?<num>(?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d{2})|\d+\.\d{2})(?:\s*(?<sufixo>CR|DB|C|D))?(?![\p{L}\d])/iu';
    $achados = [];
    if (preg_match_all($regex, $linha, $ocorrencias, PREG_SET_ORDER)) {
        foreach ($ocorrencias as $o) {
            $valor = abs(parse_valor($o['num']));
            $sinal = null;
            $pre = $o['sinal'] ?? '';
            $suf = strtoupper(trim($o['sufixo'] ?? ''));
            if ($pre === '-') {
                $sinal = '-';
            } elseif ($pre === '+') {
                $sinal = '+';
            }
            if ($suf === 'C' || $suf === 'CR') {
                $sinal = '+';
            } elseif ($suf === 'D' || $suf === 'DB') {
                $sinal = '-';
            }
            $achados[] = [
                'valor' => $valor,
                'sinal' => $sinal,
                'sufixo' => $suf,
                'texto' => $o[0],
            ];
        }
    }
    return $achados;
}

function linha_de_cabecalho(string $linha): bool
{
    $t = trim(normalizar($linha));
    if ($t === '') {
        return true;
    }
    if (extrair_valores($linha)) {
        return false;
    }

    $padroes = [
        '/^data\b/', '/^descricao\b/', '/^historico\b/', '/^valor(es)?\b/', '/^saldo\b/',
        '/^periodo\b/', '/^extrato\b/', '/^agencia\b/', '/^cliente\b/', '/^cpf\b/',
        '/^cnpj\b/', '/^pagina\b/', '/^total\b/', '/^resumo\b/', '/^limite\b/',
        '/^disponivel\b/', '/^filtro\b/', '/^tipo\b/', '/^documento\b/', '/^docto\b/',
        '/^lancamento\b/', '/^detalhe\b/', '/^titular\b/', '/^conta\s*[:0-9]/',
        '/^banco\s+(santander|do brasil|itau|bradesco|caixa|nubank|mercado pago)\b/',
    ];
    foreach ($padroes as $padrao) {
        if (preg_match($padrao, $t)) {
            return true;
        }
    }
    return false;
}

function limpar_descricao(string $linha): string
{
    $regex = '/(?<![\d])(?<sinal>[+\-])?\s*(?:R\$\s*)?(?<num>(?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d{2})|\d+\.\d{2})(?:\s*(?<sufixo>CR|DB|C|D))?(?![\p{L}\d])/iu';
    $texto = preg_replace($regex, ' ', $linha) ?? $linha;
    $texto = str_replace(['R$', '§', '•', '|'], ' ', $texto);
    $texto = preg_replace('/\s+/u', ' ', $texto) ?? $texto;
    $texto = trim($texto, " \t\n\r\0\x0B-–—:;,.@");
    return trim($texto);
}

/**
 * Analisa os valores encontrados em uma linha/parágrafo.
 * O primeiro valor é o lançamento; o último, quando existe, é o saldo.
 */
function analisar_valores(array $achados, ?float $saldoAnterior): array
{
    $principal = $achados[0] ?? [];
    $valor = (float) ($principal['valor'] ?? 0);

    $saldo = null;
    if (count($achados) >= 2) {
        $ultimo = end($achados);
        $saldo = (float) $ultimo['valor'] * (($ultimo['sinal'] ?? null) === '-' ? -1 : 1);
    }

    $tipo = null;
    if (($principal['sinal'] ?? null) === '-') {
        $tipo = TIPO_DESPESA;
    } elseif (($principal['sinal'] ?? null) === '+') {
        $tipo = TIPO_RECEITA;
    } elseif ($saldo !== null && $saldoAnterior !== null) {
        $delta = $saldo - $saldoAnterior;
        if (abs(abs($delta) - $valor) <= 0.011) {
            $tipo = $delta >= 0 ? TIPO_RECEITA : TIPO_DESPESA;
        }
    }

    return ['valor' => $valor, 'saldo' => $saldo, 'tipo' => $tipo];
}

/**
 * Interpreta o texto de um extrato. Retorna linhas normalizadas.
 *
 * @return array<int, array{data:string,descricao:string,valor:float,tipo:string,bruto:string}>
 */
function interpretar_extrato(string $texto, string $banco = 'generico', ?int $ano = null): array
{
    $anoPadrao = detectar_ano($texto, $ano);
    $texto = str_replace(["\r\n", "\r", "\f"], "\n", $texto);
    $linhasBrutas = explode("\n", $texto);

    $paragrafos = [];
    $atual = [];
    foreach ($linhasBrutas as $linhaOriginal) {
        $linha = str_replace(["\xC2\xA0", "\t", "\xEF\xBB\xBF"], ' ', (string) $linhaOriginal);
        $linha = preg_replace('/[\x{2212}\x{2013}\x{2014}]/u', '-', $linha) ?? $linha;
        $linha = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', ' ', $linha) ?? $linha;
        $linha = preg_replace('/\s+/u', ' ', $linha) ?? $linha;
        $linha = trim($linha);

        if ($linha === '') {
            if ($atual) {
                $paragrafos[] = $atual;
                $atual = [];
            }
            continue;
        }
        $atual[] = $linha;
    }
    if ($atual) {
        $paragrafos[] = $atual;
    }

    $resultado = [];
    $vistos = [];
    $secao = null;
    $saldoAnterior = null;

    $registrar = function (string $iso, array $partes, ?string $secaoAtual) use (&$resultado, &$vistos, &$saldoAnterior, $banco): void {
        $partes = array_values(array_filter(array_map('trim', $partes), static fn($p) => $p !== ''));
        $descricao = limpar_descricao(implode(' ', $partes));
        $descricao = preg_replace('/\b\d{8,}\b/u', ' ', $descricao) ?? $descricao;
        $descricao = preg_replace('/\s+/u', ' ', $descricao) ?? $descricao;
        $descricao = trim($descricao, " \t\n\r\0\x0B-–—:;,.@");

        $bruto = trim(implode(' ', $partes));
        $achados = extrair_valores($bruto);
        if (!$achados) {
            return;
        }

        $info = analisar_valores($achados, $saldoAnterior);
        if ($info['saldo'] !== null) {
            $saldoAnterior = $info['saldo'];
        }
        if ($info['valor'] <= 0) {
            return;
        }
        if ($descricao !== '' && str_contains(normalizar($descricao), 'saldo')) {
            return;
        }
        if ($descricao === '') {
            $descricao = 'Lançamento ' . nome_banco($banco);
        }

        $tipo = $info['tipo'] ?? ($secaoAtual ?? sugerir_tipo($descricao));
        $saldoChave = $info['saldo'] !== null ? number_format($info['saldo'], 2, '.', '') : '';
        $chave = $iso . '|' . number_format($info['valor'], 2, '.', '') . '|' . normalizar($descricao) . '|' . $saldoChave;
        if (isset($vistos[$chave])) {
            return;
        }
        $vistos[$chave] = true;

        $resultado[] = [
            'data' => $iso,
            'descricao' => $descricao,
            'valor' => $info['valor'],
            'tipo' => $tipo,
            'bruto' => $bruto,
        ];
    };

    foreach ($paragrafos as $linhas) {
        $datas = [];
        foreach ($linhas as $indice => $linha) {
            $data = data_no_inicio($linha, $anoPadrao);
            if ($data !== null) {
                $datas[$indice] = $data;
            }
        }

        if (!$datas) {
            foreach ($linhas as $linha) {
                $t = normalizar($linha);
                if (!extrair_valores($linha) && preg_match('/^(entradas?|creditos?|recebimentos?)(?:\s+(?:do|no)\s+periodo)?\s*:?$/', $t)) {
                    $secao = TIPO_RECEITA;
                } elseif (!extrair_valores($linha) && preg_match('/^(saidas?|debitos?|pagamentos?)(?:\s+(?:do|no)\s+periodo)?\s*:?$/', $t)) {
                    $secao = TIPO_DESPESA;
                }
            }
            continue;
        }

        $indices = array_keys($datas);
        $quantidade = count($indices);

        foreach ($indices as $posicao => $indice) {
            [$iso, $resto] = $datas[$indice];
            $partes = [];

            if ($quantidade === 1) {
                foreach ($linhas as $j => $linha) {
                    if ($j === $indice) {
                        if (trim($resto) !== '') {
                            $partes[] = $resto;
                        }
                        continue;
                    }
                    if (!linha_de_cabecalho($linha)) {
                        $partes[] = $linha;
                    }
                }
            } else {
                $inicio = $posicao === 0 ? 0 : $indices[$posicao - 1] + 1;
                for ($j = $inicio; $j < $indice; $j++) {
                    if (!linha_de_cabecalho($linhas[$j])) {
                        $partes[] = $linhas[$j];
                    }
                }
                if (trim($resto) !== '') {
                    $partes[] = $resto;
                }
                if ($posicao === $quantidade - 1) {
                    for ($j = $indice + 1; $j < count($linhas); $j++) {
                        if (!linha_de_cabecalho($linhas[$j])) {
                            $partes[] = $linhas[$j];
                        }
                    }
                }
            }

            $registrar($iso, $partes, $secao);
        }
    }

    return $resultado;
}

function ler_extrato_texto(string $texto, string $nomeArquivo = '', ?int $ano = null): array
{
    $texto = str_replace(["\r\n", "\r"], "\n", $texto);
    if (trim($texto) === '') {
        return [
            'ok' => false,
            'erro' => 'O texto extraído do PDF está vazio.',
            'texto' => '',
            'banco' => 'generico',
            'linhas' => [],
        ];
    }

    $banco = detectar_banco($texto, $nomeArquivo);
    $linhas = interpretar_extrato($texto, $banco, $ano);

    return [
        'ok' => true,
        'erro' => '',
        'texto' => $texto,
        'banco' => $banco,
        'linhas' => $linhas,
    ];
}

function ler_extrato_pdf(string $caminho, ?int $ano = null): array
{
    $extracao = extrair_texto_pdf($caminho);
    if (!$extracao['ok']) {
        return [
            'ok' => false,
            'erro' => $extracao['erro'],
            'texto' => '',
            'banco' => 'generico',
            'linhas' => [],
        ];
    }

    return ler_extrato_texto($extracao['texto'], basename($caminho), $ano);
}
