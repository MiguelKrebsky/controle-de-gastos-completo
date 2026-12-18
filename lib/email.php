<?php

function segredos_carregar(): array
{
    static $segredos = null;
    if ($segredos !== null) {
        return $segredos;
    }
    if (isset($GLOBALS['gastos_segredos']) && is_array($GLOBALS['gastos_segredos'])) {
        // config.php já carregou dados/segredos.php (hash do admin).
        $segredos = $GLOBALS['gastos_segredos'];
        return $segredos;
    }
    $segredos = [];
    if (is_file(SEGREDOS_PATH)) {
        $carregado = require SEGREDOS_PATH;
        if (is_array($carregado)) {
            $segredos = $carregado;
        }
    }
    return $segredos;
}

function email_config(): array
{
    $segredos = segredos_carregar();
    $provedor = strtolower(trim((string) ($segredos['email_provedor'] ?? $segredos['provedor'] ?? '')));
    if ($provedor === '') {
        $provedor = isset($segredos['resend_api_key']) && !isset($segredos['brevo_api_key']) ? 'resend' : 'brevo';
    }
    if (!in_array($provedor, ['brevo', 'resend'], true)) {
        throw new RuntimeException('Provedor de email desconhecido em dados/segredos.php.');
    }

    $chave = '';
    foreach ([$provedor . '_api_key', 'api_key'] as $campo) {
        if (isset($segredos[$campo]) && trim((string) $segredos[$campo]) !== '') {
            $chave = trim((string) $segredos[$campo]);
            break;
        }
    }
    $remetente = trim((string) ($segredos['email_from'] ?? ''));

    if ($chave === '' || $remetente === '') {
        throw new RuntimeException('Envio de email não configurado no servidor.');
    }

    $urlPadrao = $provedor === 'brevo' ? BREVO_API_URL : EMAIL_API_URL;
    $url = trim((string) ($segredos['email_api_url'] ?? $urlPadrao));
    if ($url === '') {
        $url = $urlPadrao;
    }
    $host = (string) parse_url($url, PHP_URL_HOST);
    $seguro = stripos($url, 'https://') === 0;
    $local = in_array($host, ['127.0.0.1', 'localhost'], true);
    if (!$seguro && !$local) {
        throw new RuntimeException('A API de email precisa usar HTTPS.');
    }

    return [
        'provedor' => $provedor,
        'chave' => $chave,
        'remetente' => $remetente,
        'url' => $url,
    ];
}

function email_remetente_dados(string $remetente): array
{
    if (preg_match('/^\s*(.*?)\s*<([^>]+)>\s*$/', $remetente, $partes)) {
        $nome = trim($partes[1]);
        return [
            'nome' => $nome !== '' ? $nome : APP_NOME,
            'email' => trim($partes[2]),
        ];
    }
    return [
        'nome' => APP_NOME,
        'email' => $remetente,
    ];
}

function email_preparar(
    string $provedor,
    string $chave,
    string $remetente,
    string $para,
    string $assunto,
    string $html,
    string $texto
): array {
    if ($provedor === 'brevo') {
        $remetenteDados = email_remetente_dados($remetente);
        $dados = [
            'sender' => [
                'name' => $remetenteDados['nome'],
                'email' => $remetenteDados['email'],
            ],
            'to' => [
                ['email' => $para],
            ],
            'subject' => $assunto,
            'htmlContent' => $html,
        ];
        if ($texto !== '') {
            $dados['textContent'] = $texto;
        }
        $cabecalhos = [
            'api-key: ' . $chave,
            'Content-Type: application/json',
        ];
    } else {
        $dados = [
            'from' => $remetente,
            'to' => [$para],
            'subject' => $assunto,
            'html' => $html,
        ];
        if ($texto !== '') {
            $dados['text'] = $texto;
        }
        $cabecalhos = [
            'Authorization: Bearer ' . $chave,
            'Content-Type: application/json',
            'Idempotency-Key: ' . bin2hex(random_bytes(16)),
        ];
    }

    $corpo = json_encode($dados, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($corpo)) {
        throw new RuntimeException('Não foi possível preparar o email.');
    }

    return [
        'cabecalhos' => $cabecalhos,
        'corpo' => $corpo,
    ];
}

function email_request(string $url, array $cabecalhos, string $corpo): array
{
    $resposta = '';
    $status = 0;

    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $corpo,
            CURLOPT_HTTPHEADER => $cabecalhos,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $resposta = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($resposta === false) {
            $erro = curl_error($curl);
            curl_close($curl);
            return ['status' => 0, 'erro' => $erro, 'resposta' => ''];
        }
        curl_close($curl);
        return ['status' => $status, 'erro' => '', 'resposta' => (string) $resposta];
    }

    $contexto = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $cabecalhos) . "\r\n",
            'content' => $corpo,
            'timeout' => 20,
            'ignore_errors' => true,
        ],
    ]);
    $resposta = @file_get_contents($url, false, $contexto);
    if ($resposta === false) {
        return ['status' => 0, 'erro' => 'file_get_contents falhou', 'resposta' => ''];
    }
    $linha = $http_response_header[0] ?? '';
    if (preg_match('/HTTP\/\S+\s+(\d{3})/', $linha, $partes)) {
        $status = (int) $partes[1];
    }
    return ['status' => $status, 'erro' => '', 'resposta' => (string) $resposta];
}

function email_mensagem_erro(int $status, string $resposta): string
{
    $mensagem = 'HTTP ' . $status;
    $json = json_decode($resposta, true);
    if (is_array($json)) {
        if (isset($json['error']) && is_array($json['error']) && isset($json['error']['message'])) {
            $mensagem = (string) $json['error']['message'];
        } elseif (isset($json['message']) && is_string($json['message'])) {
            $mensagem = $json['message'];
        }
    }
    return $mensagem;
}

function email_enviar(string $para, string $assunto, string $html, string $texto = ''): void
{
    $config = email_config();
    $preparado = email_preparar(
        $config['provedor'],
        $config['chave'],
        $config['remetente'],
        $para,
        $assunto,
        $html,
        $texto
    );
    $retorno = email_request($config['url'], $preparado['cabecalhos'], $preparado['corpo']);

    if ($retorno['erro'] !== '') {
        error_log('Falha de conexão com a API de email: ' . $retorno['erro']);
        throw new RuntimeException('Não foi possível enviar o email. Tente novamente.');
    }

    $json = json_decode($retorno['resposta'], true);
    $falhou = $retorno['status'] < 200 || $retorno['status'] >= 300 || (is_array($json) && isset($json['error']));
    if ($falhou) {
        $mensagem = email_mensagem_erro($retorno['status'], $retorno['resposta']);
        error_log('Falha da API de email (' . $config['provedor'] . '): ' . $mensagem);
        throw new RuntimeException('Não foi possível enviar o email. Tente novamente.');
    }
}

function email_testar(string $para): array
{
    $config = email_config();
    $html = '<p>Se você recebeu este email, o envio está funcionando.</p>';
    $preparado = email_preparar(
        $config['provedor'],
        $config['chave'],
        $config['remetente'],
        $para,
        APP_NOME . ' - teste de email',
        $html,
        strip_tags($html)
    );
    $retorno = email_request($config['url'], $preparado['cabecalhos'], $preparado['corpo']);

    return [
        'provedor' => $config['provedor'],
        'url' => $config['url'],
        'status' => $retorno['status'],
        'erro' => $retorno['erro'],
        'resposta' => str_replace($config['chave'], '***', $retorno['resposta']),
    ];
}
