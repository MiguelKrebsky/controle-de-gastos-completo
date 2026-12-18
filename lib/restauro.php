<?php

function restauro_validar(string $caminho): array
{
    $falha = static function (string $erro): array {
        return ['ok' => false, 'erro' => $erro, 'lancamentos' => 0, 'contas' => 0, 'tem_usuarios' => false];
    };

    if (!is_file($caminho)) {
        return $falha('Arquivo não encontrado.');
    }

    clearstatcache(true, $caminho);
    $tamanho = (int) @filesize($caminho);
    if ($tamanho < 512) {
        return $falha('Arquivo muito pequeno para ser um banco SQLite.');
    }
    if ($tamanho > MAX_BACKUP_BYTES) {
        return $falha('Arquivo grande demais. O limite é 30 MB.');
    }

    $cabecalho = @file_get_contents($caminho, false, null, 0, 20);
    if ($cabecalho === false || substr($cabecalho, 0, 16) !== "SQLite format 3\x00") {
        return $falha('Esse arquivo não é um banco SQLite válido.');
    }

    $pagina = unpack('n', substr($cabecalho, 16, 2))[1] ?? 0;
    if ($pagina === 1) {
        $pagina = 65536;
    }
    if ($pagina < 512 || $pagina > 65536 || $tamanho % $pagina !== 0) {
        return $falha('Estrutura SQLite incompatível.');
    }

    try {
        $pdo = new PDO('sqlite:' . $caminho);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA query_only = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');

        $integridade = array_map('strval', array_column($pdo->query('PRAGMA integrity_check')->fetchAll(), 'integrity_check'));
        if (implode(' ', $integridade) !== 'ok') {
            return $falha('O banco está corrompido ou incompleto.');
        }

        $objetos = $pdo->query("SELECT type, name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'")->fetchAll();
        foreach ($objetos as $objeto) {
            if (in_array((string) $objeto['type'], ['trigger', 'view'], true)) {
                return $falha('O banco contém objetos não permitidos (gatilhos ou visões).');
            }
        }
        $tabelas = array_map('strval', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN));
        $permitidas = ['contas', 'categorias', 'importacoes', 'compras_cartao', 'lancamentos', 'faturas_cartao', 'orcamentos', 'configuracoes', 'usuarios'];
        $extras = array_values(array_diff($tabelas, $permitidas));
        if ($extras) {
            return $falha('O banco contém tabelas não reconhecidas.');
        }
        $indicesPermitidos = ['idx_compras_cartao', 'idx_lanc_data', 'idx_lanc_tipo', 'idx_lanc_categoria', 'idx_lanc_conta', 'idx_lanc_pai', 'idx_lanc_cartao', 'idx_lanc_fatura', 'idx_lanc_compra', 'idx_faturas_cartao', 'idx_faturas_status'];
        foreach ($objetos as $objeto) {
            if ((string) $objeto['type'] === 'index' && !in_array((string) $objeto['name'], $indicesPermitidos, true)) {
                return $falha('O banco contém índices não reconhecidos.');
            }
        }
        foreach ($permitidas as $tabela) {
            if (!in_array($tabela, $tabelas, true)) {
                continue;
            }
            foreach ($pdo->query('PRAGMA table_xinfo(' . $tabela . ')')->fetchAll() as $coluna) {
                if ((int) ($coluna['hidden'] ?? 0) >= 2) {
                    return $falha('O banco contém colunas geradas não permitidas.');
                }
            }
        }
        $obrigatorias = ['contas', 'categorias', 'importacoes', 'lancamentos', 'orcamentos', 'configuracoes'];
        $faltando = array_values(array_diff($obrigatorias, $tabelas));
        if ($faltando) {
            return $falha('Faltam tabelas obrigatórias no banco: ' . implode(', ', $faltando) . '.');
        }

        $colunasLancamentos = array_map('strval', array_column($pdo->query('PRAGMA table_info(lancamentos)')->fetchAll(), 'name'));
        foreach (['data', 'descricao', 'valor', 'tipo', 'conta_id', 'categoria_id'] as $coluna) {
            if (!in_array($coluna, $colunasLancamentos, true)) {
                return $falha('A tabela de lançamentos está incompleta.');
            }
        }

        $colunasContas = array_map('strval', array_column($pdo->query('PRAGMA table_info(contas)')->fetchAll(), 'name'));
        foreach (['nome', 'saldo_inicial'] as $coluna) {
            if (!in_array($coluna, $colunasContas, true)) {
                return $falha('A tabela de contas está incompleta.');
            }
        }

        if ($pdo->query('PRAGMA foreign_key_check')->fetch() !== false) {
            return $falha('O banco tem referências quebradas entre tabelas.');
        }

        return [
            'ok' => true,
            'erro' => '',
            'lancamentos' => (int) $pdo->query('SELECT COUNT(*) FROM lancamentos')->fetchColumn(),
            'contas' => (int) $pdo->query('SELECT COUNT(*) FROM contas')->fetchColumn(),
            'tem_usuarios' => in_array('usuarios', $tabelas, true),
        ];
    } catch (Throwable $ex) {
        error_log('Falha ao validar banco importado: ' . $ex->getMessage());
        return $falha('Não foi possível ler o banco. Verifique se o arquivo está íntegro.');
    }
}

function restauro_preparar(string $caminho): void
{
    $pdo = new PDO('sqlite:' . $caminho);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA foreign_keys = OFF');
    $pdo->exec('DROP TABLE IF EXISTS usuarios');
    inicializar_banco($pdo, false);
    $pdo->exec('PRAGMA journal_mode = DELETE');
    $pdo->exec('PRAGMA foreign_keys = ON');
    if ($pdo->query('PRAGMA foreign_key_check')->fetch() !== false) {
        throw new RuntimeException('O banco importado tem referências inválidas.');
    }
    $pdo->exec('VACUUM');
    $pdo = null;
    gc_collect_cycles();
}

function restauro_instalar(string $origem, int $usuarioId): string
{
    garantir_dados();

    $destino = usuario_db_path($usuarioId);
    $diretorio = realpath(USUARIOS_DIR);
    if ($usuarioId <= 0 || $diretorio === false || realpath(dirname($destino)) !== $diretorio) {
        throw new RuntimeException('Destino do banco inválido.');
    }

    $bloqueio = @fopen(USUARIOS_DIR . DIRECTORY_SEPARATOR . $usuarioId . '.restauro.lock', 'c');
    if ($bloqueio === false) {
        throw new RuntimeException('Não foi possível bloquear a restauração.');
    }
    flock($bloqueio, LOCK_EX);

    $marca = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    $seguro = USUARIOS_DIR . DIRECTORY_SEPARATOR . $usuarioId . '.db.pre-importe-' . $marca . '.db';
    $anterior = USUARIOS_DIR . DIRECTORY_SEPARATOR . $usuarioId . '.db.anterior-' . $marca;
    $modo = 0600;

    try {
        if (is_file($destino)) {
            if (!@copy($destino, $seguro)) {
                throw new RuntimeException('Não foi possível guardar uma cópia do banco atual.');
            }
            clearstatcache(true, $destino);
            if (!@rename($destino, $anterior)) {
                throw new RuntimeException('Não foi possível substituir o banco atual.');
            }
        }

        if (!@rename($origem, $destino)) {
            if (is_file($anterior)) {
                @rename($anterior, $destino);
            }
            throw new RuntimeException('Não foi possível instalar o banco importado.');
        }

        foreach (['-wal', '-shm', '-journal'] as $sufixo) {
            if (is_file($destino . $sufixo)) {
                @unlink($destino . $sufixo);
            }
        }
        if ($modo > 0) {
            @chmod($destino, $modo);
        }
        if (is_file($anterior)) {
            @unlink($anterior);
        }
        // Retencao: manter so a copia pre-importacao mais recente.
        foreach (glob(USUARIOS_DIR . DIRECTORY_SEPARATOR . $usuarioId . '.db.pre-importe-*.db') ?: [] as $copiaAntiga) {
            if ($copiaAntiga !== $seguro && is_file($copiaAntiga)) {
                @unlink($copiaAntiga);
            }
        }

        return $seguro;
    } finally {
        flock($bloqueio, LOCK_UN);
        fclose($bloqueio);
    }
}
