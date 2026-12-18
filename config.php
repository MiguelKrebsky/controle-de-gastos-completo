<?php
/**
 * Gastos — controle mensal de salário e despesas
 * Configuração central: banco sQLite, helpers e criação automática das tabelas.
 */

date_default_timezone_set('America/Sao_Paulo');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('gastos_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: DENY');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    // CSP compativel com os scripts/estilos inline atuais (tema e flash);
    // o ganho principal aqui e frame-ancestors/base-uri/form-action.
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

define('APP_NOME', 'Gastos');
define('APP_SUBTITULO', 'Controle mensal do seu dinheiro');
define('APP_VERSAO', '1.8.2');
define('SENHA_MINIMA', 10);
define('SESSAO_INATIVIDADE_SEGUNDOS', 2 * 60 * 60);
define('SCHEMA_VERSAO', 4);
define('AUTH_SCHEMA_VERSAO', 6);
define('BASE_DIR', __DIR__);
define('DADOS_DIR', __DIR__ . DIRECTORY_SEPARATOR . 'dados');
define('AUTH_DB_PATH', DADOS_DIR . DIRECTORY_SEPARATOR . 'auth.db');
define('USUARIOS_DIR', DADOS_DIR . DIRECTORY_SEPARATOR . 'usuarios');
define('LEGACY_DB_PATH', DADOS_DIR . DIRECTORY_SEPARATOR . 'gastos.db');
define('SEGREDOS_PATH', DADOS_DIR . DIRECTORY_SEPARATOR . 'segredos.php');
define('ADMIN_USUARIO', 'admin');

/**
 * Hash da senha do admin: NUNCA fica no código versionado.
 * Ordem de leitura:
 *   1. variável de ambiente GASTOS_ADMIN_HASH;
 *   2. constante GASTOS_ADMIN_HASH definida em dados/segredos.php;
 *   3. chave 'admin_hash' do array retornado por dados/segredos.php.
 * Sem hash válido configurado, a conta admin não é criada nem promovida
 * (login admin falha de forma segura numa instalação nova).
 */
function admin_senha_hash_configurado(): string
{
    static $hash = null;
    if ($hash !== null) {
        return $hash;
    }
    $hash = '';

    $ambiente = getenv('GASTOS_ADMIN_HASH');
    if (is_string($ambiente) && trim($ambiente) !== '') {
        $hash = trim($ambiente);
        return $hash;
    }

    if (is_file(SEGREDOS_PATH)) {
        $carregado = require SEGREDOS_PATH;
        if (is_array($carregado)) {
            // Reaproveitado por lib/email.php (segredos_carregar) para não
            // incluir o arquivo duas vezes.
            $GLOBALS['gastos_segredos'] = $carregado;
            $doArray = trim((string) ($carregado['admin_hash'] ?? $carregado['gastos_admin_hash'] ?? ''));
            if ($doArray !== '') {
                $hash = $doArray;
                return $hash;
            }
        }
        if (defined('GASTOS_ADMIN_HASH')) {
            $daConstante = trim((string) constant('GASTOS_ADMIN_HASH'));
            if ($daConstante !== '') {
                $hash = $daConstante;
            }
        }
    }

    return $hash;
}

function admin_hash_valido(string $hash): bool
{
    return $hash !== '' && (password_get_info($hash)['algo'] ?? null) !== null;
}

define('ADMIN_SENHA_HASH', admin_senha_hash_configurado());
define('EMAIL_API_URL', 'https://api.resend.com/emails');
define('BREVO_API_URL', 'https://api.brevo.com/v3/smtp/email');
define('MAX_BACKUP_BYTES', 30 * 1024 * 1024);
define('PDFTOTEXT', __DIR__ . DIRECTORY_SEPARATOR . 'ferramentas' . DIRECTORY_SEPARATOR . 'poppler' . DIRECTORY_SEPARATOR . 'pdftotext.exe');

define('TIPO_RECEITA', 'receita');
define('TIPO_DESPESA', 'despesa');

function app_online(): bool
{
    return PHP_SAPI !== 'cli-server';
}

/* ------------------------------------------------------------------ */
/* Banco de dados                                                      */
/* ------------------------------------------------------------------ */

function garantir_dados(): void
{
    if (!is_dir(DADOS_DIR)) {
        @mkdir(DADOS_DIR, 0700, true);
    }
    if (!is_dir(USUARIOS_DIR)) {
        @mkdir(USUARIOS_DIR, 0700, true);
    }
}

function abrir_sqlite(string $caminho): PDO
{
    $pdo = new PDO('sqlite:' . $caminho);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    @$pdo->exec('PRAGMA journal_mode = DELETE');
    return $pdo;
}

function usuario_db_path(int $usuarioId): string
{
    return USUARIOS_DIR . DIRECTORY_SEPARATOR . $usuarioId . '.db';
}

function db_path(): string
{
    $usuarioId = (int) ($_SESSION['usuario_id'] ?? 0);
    return $usuarioId > 0 ? usuario_db_path($usuarioId) : '';
}

function auth_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    garantir_dados();
    migrar_banco_legado();
    $pdo = abrir_sqlite(AUTH_DB_PATH);
    garantir_tabelas_seguranca($pdo);
    $versao = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
    if ($versao < AUTH_SCHEMA_VERSAO) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS usuarios (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            usuario TEXT NOT NULL UNIQUE,
            senha_hash TEXT NOT NULL,
            criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
        )');
        garantir_auth_schema($pdo);
        $pdo->exec('PRAGMA user_version = ' . AUTH_SCHEMA_VERSAO);
    } else {
        try {
            garantir_admin($pdo);
        } catch (Throwable $ex) {
            $pdo->exec('CREATE TABLE IF NOT EXISTS usuarios (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                usuario TEXT NOT NULL UNIQUE,
                senha_hash TEXT NOT NULL,
                criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
            )');
            garantir_auth_schema($pdo);
            $pdo->exec('PRAGMA user_version = ' . AUTH_SCHEMA_VERSAO);
        }
    }
    return $pdo;
}

function garantir_auth_schema(PDO $auth): void
{
    $colunas = array_map('strval', array_column($auth->query('PRAGMA table_info(usuarios)')->fetchAll(PDO::FETCH_ASSOC), 'name'));
    if (!in_array('email', $colunas, true)) {
        $auth->exec('ALTER TABLE usuarios ADD COLUMN email TEXT');
    }
    if (!in_array('credencial_versao', $colunas, true)) {
        $auth->exec('ALTER TABLE usuarios ADD COLUMN credencial_versao INTEGER NOT NULL DEFAULT 0');
    }
    if (!in_array('is_admin', $colunas, true)) {
        $auth->exec('ALTER TABLE usuarios ADD COLUMN is_admin INTEGER NOT NULL DEFAULT 0');
    }
    if (!in_array('bloqueado', $colunas, true)) {
        $auth->exec('ALTER TABLE usuarios ADD COLUMN bloqueado INTEGER NOT NULL DEFAULT 0');
    }
    if (!in_array('ultimo_acesso', $colunas, true)) {
        $auth->exec('ALTER TABLE usuarios ADD COLUMN ultimo_acesso TEXT');
    }

    $auth->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_usuarios_email ON usuarios(email) WHERE email IS NOT NULL AND email <> ''");
    $auth->exec('CREATE TABLE IF NOT EXISTS recuperacoes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
        codigo_hash TEXT NOT NULL,
        expira_em TEXT NOT NULL,
        tentativas INTEGER NOT NULL DEFAULT 0,
        usado_em TEXT,
        criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\')),
        ip TEXT
    )');
    $auth->exec('CREATE INDEX IF NOT EXISTS idx_recuperacoes_usuario ON recuperacoes(usuario_id, usado_em, id)');
    $auth->exec('CREATE INDEX IF NOT EXISTS idx_recuperacoes_ip ON recuperacoes(ip, criado_em)');
    $auth->exec('CREATE TABLE IF NOT EXISTS feedback (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        usuario_id INTEGER NOT NULL,
        usuario TEXT NOT NULL,
        mensagem TEXT NOT NULL,
        pagina TEXT,
        criado_em TEXT NOT NULL DEFAULT (strftime(\'%Y-%m-%d %H:%M:%S\',\'now\')),
        lido_em TEXT,
        resposta TEXT,
        respondido_em TEXT,
        resposta_lida_em TEXT
    )');
    $colunasFeedback = array_map('strval', array_column($auth->query('PRAGMA table_info(feedback)')->fetchAll(PDO::FETCH_ASSOC), 'name'));
    if (!in_array('resposta', $colunasFeedback, true)) {
        $auth->exec('ALTER TABLE feedback ADD COLUMN resposta TEXT');
    }
    if (!in_array('respondido_em', $colunasFeedback, true)) {
        $auth->exec('ALTER TABLE feedback ADD COLUMN respondido_em TEXT');
    }
    if (!in_array('resposta_lida_em', $colunasFeedback, true)) {
        $auth->exec('ALTER TABLE feedback ADD COLUMN resposta_lida_em TEXT');
    }
    $auth->exec('CREATE INDEX IF NOT EXISTS idx_feedback_criado ON feedback(criado_em, id)');
    $auth->exec('CREATE INDEX IF NOT EXISTS idx_feedback_lido ON feedback(lido_em)');
    $auth->exec('CREATE INDEX IF NOT EXISTS idx_feedback_usuario ON feedback(usuario_id, criado_em, id)');
    $auth->exec('CREATE INDEX IF NOT EXISTS idx_feedback_resposta ON feedback(usuario_id, respondido_em, resposta_lida_em)');
    garantir_admin($auth);
}

function feedback_respostas_pendentes(int $usuarioId): int
{
    if ($usuarioId <= 0) {
        return 0;
    }
    try {
        $stmt = auth_db()->prepare("SELECT COUNT(*) FROM feedback WHERE usuario_id = ? AND resposta IS NOT NULL AND TRIM(resposta) <> '' AND resposta_lida_em IS NULL");
        $stmt->execute([$usuarioId]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable $ex) {
        return 0;
    }
}

function garantir_admin(PDO $auth): void
{
    $stmt = $auth->prepare('SELECT id, is_admin, senha_hash FROM usuarios WHERE usuario = ?');
    $stmt->execute([ADMIN_USUARIO]);
    $admin = $stmt->fetch();
    $stmt->closeCursor();

    if (!admin_hash_valido(ADMIN_SENHA_HASH)) {
        // Sem hash configurado (ambiente/segredos): não cria nem promove
        // admin. Numa instalação nova o login admin simplesmente falha;
        // uma conta admin já existente no banco não é alterada.
        return;
    }

    // O hash configurado só rotaciona a senha quando ELE muda. Guardamos
    // uma impressão digital (SHA-256 do hash configurado, nunca o hash)
    // da última sincronização: se o valor em segredos/ambiente continua o
    // mesmo, uma senha trocada pela tela do sistema NÃO é revertida.
    $auth->exec('CREATE TABLE IF NOT EXISTS configuracoes_sistema (
        chave TEXT PRIMARY KEY,
        valor TEXT NOT NULL,
        atualizado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
    )');
    $impressao = hash('sha256', ADMIN_SENHA_HASH);
    $stmt = $auth->prepare('SELECT valor FROM configuracoes_sistema WHERE chave = ?');
    $stmt->execute(['admin_hash_impressao']);
    $impressaoRegistrada = $stmt->fetchColumn();
    $stmt->closeCursor();
    $registrarImpressao = static function () use ($auth, $impressao): void {
        $stmt = $auth->prepare('INSERT INTO configuracoes_sistema (chave, valor) VALUES (?, ?)
            ON CONFLICT(chave) DO UPDATE SET valor = excluded.valor, atualizado_em = datetime(\'now\',\'localtime\')');
        $stmt->execute(['admin_hash_impressao', $impressao]);
    };

    if (!$admin) {
        $stmt = $auth->prepare('INSERT INTO usuarios (usuario, senha_hash, email, is_admin, bloqueado, credencial_versao) VALUES (?, ?, NULL, 1, 0, 0)');
        $stmt->execute([ADMIN_USUARIO, ADMIN_SENHA_HASH]);
        $registrarImpressao();
    } elseif ((int) $admin['is_admin'] !== 1) {
        $stmt = $auth->prepare('UPDATE usuarios SET senha_hash = ?, email = NULL, is_admin = 1, bloqueado = 0, credencial_versao = credencial_versao + 1 WHERE id = ?');
        $stmt->execute([ADMIN_SENHA_HASH, (int) $admin['id']]);
        $registrarImpressao();
    } elseif ($impressaoRegistrada === false) {
        // Primeira execução com este controle (migração): preserva a senha
        // que já está no banco e só registra o hash configurado atual.
        // A partir daqui, trocar o hash configurado rotaciona a senha e
        // trocar a senha pela tela não é mais desfeito.
        $registrarImpressao();
    } elseif (!hash_equals((string) $impressaoRegistrada, $impressao)) {
        // O hash configurado mudou desde a última sincronização: rotação
        // de senha do admin trocando o valor em segredos/ambiente.
        $stmt = $auth->prepare('UPDATE usuarios SET senha_hash = ?, credencial_versao = credencial_versao + 1 WHERE id = ?');
        $stmt->execute([ADMIN_SENHA_HASH, (int) $admin['id']]);
        $registrarImpressao();
    }

}

function migrar_banco_legado(): void
{
    $migracaoOk = DADOS_DIR . DIRECTORY_SEPARATOR . 'migracao.ok';
    if (is_file($migracaoOk) && is_file(AUTH_DB_PATH)) {
        return;
    }

    if (is_file(AUTH_DB_PATH)) {
        try {
            $teste = abrir_sqlite(AUTH_DB_PATH);
            $temTabela = $teste->query("sELECT name FROM sqlite_master WHERE type = 'table' AND name = 'usuarios'")->fetchColumn();
            if ($temTabela && (int) $teste->query('sELECT COUNT(*) FROM usuarios')->fetchColumn() > 0 && !is_file(LEGACY_DB_PATH)) {
                $teste = null;
                @touch($migracaoOk);
                return;
            }
            $teste = null;
        } catch (Throwable $ex) {
        }
    }

    garantir_dados();
    $lock = @fopen(DADOS_DIR . DIRECTORY_SEPARATOR . 'migracao.lock', 'c');
    if ($lock) {
        @flock($lock, LOCK_EX);
    }

    try {
        if (is_file(AUTH_DB_PATH)) {
            try {
                $teste = abrir_sqlite(AUTH_DB_PATH);
                $temTabela = $teste->query("sELECT name FROM sqlite_master WHERE type = 'table' AND name = 'usuarios'")->fetchColumn();
                if ($temTabela && (int) $teste->query('sELECT COUNT(*) FROM usuarios')->fetchColumn() > 0 && !is_file(LEGACY_DB_PATH)) {
                    $teste = null;
                    @touch($migracaoOk);
                    return;
                }
                $teste = null;
            } catch (Throwable $ex) {
            }
        }

        $usuarios = [];
        if (is_file(LEGACY_DB_PATH)) {
            try {
                $legado = abrir_sqlite(LEGACY_DB_PATH);
                $temTabela = $legado->query("sELECT name FROM sqlite_master WHERE type = 'table' AND name = 'usuarios'")->fetchColumn();
                if ($temTabela) {
                    $usuarios = $legado->query('sELECT id, usuario, senha_hash, criado_em FROM usuarios ORDER BY id')->fetchAll();
                }
                $legado = null;
            } catch (Throwable $ex) {
                $usuarios = [];
            }
        }

        $auth = abrir_sqlite(AUTH_DB_PATH);
        $auth->exec('CREATE TABLE IF NOT EXISTS usuarios (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            usuario TEXT NOT NULL UNIQUE,
            senha_hash TEXT NOT NULL,
            criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
        )');

        $primeiroId = 0;
        foreach ($usuarios as $u) {
            $id = (int) ($u['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $stmt = $auth->prepare('INSERT OR IGNORE INTO usuarios (id, usuario, senha_hash, criado_em) VALUES (?, ?, ?, ?)');
            $stmt->execute([
                $id,
                (string) $u['usuario'],
                (string) $u['senha_hash'],
                (string) ($u['criado_em'] ?? date('Y-m-d H:i:s')),
            ]);
            if ((string) $u['usuario'] === 'miguel') {
                $primeiroId = $id;
            }
        }
        if ($primeiroId === 0 && $usuarios) {
            $primeiroId = (int) $usuarios[0]['id'];
        }
        $auth = null;

        if ($primeiroId > 0 && is_file(LEGACY_DB_PATH)) {
            $destino = usuario_db_path($primeiroId);
            if (!is_file($destino)) {
                @copy(LEGACY_DB_PATH, $destino);
                try {
                    $usuarioDb = abrir_sqlite($destino);
                    $usuarioDb->exec('DROP TABLE IF EXISTS usuarios');
                    $usuarioDb = null;
                } catch (Throwable $ex) {
                }
            }
            foreach ($usuarios as $u) {
                $id = (int) ($u['id'] ?? 0);
                if ($id <= 0 || $id === $primeiroId) {
                    continue;
                }
                if (!is_file(usuario_db_path($id))) {
                    $usuarioDb = abrir_sqlite(usuario_db_path($id));
                    inicializar_banco($usuarioDb, true);
                    $usuarioDb = null;
                }
            }

            $pastaUsuario = USUARIOS_DIR . DIRECTORY_SEPARATOR . $primeiroId;
            $extratosAntigos = DADOS_DIR . DIRECTORY_SEPARATOR . 'extratos';
            $extratosNovos = $pastaUsuario . DIRECTORY_SEPARATOR . 'extratos';
            if (is_dir($extratosAntigos) && !is_dir($extratosNovos)) {
                if (!is_dir($pastaUsuario)) {
                    @mkdir($pastaUsuario, 0700, true);
                }
                @rename($extratosAntigos, $extratosNovos);
            }

            $backup = DADOS_DIR . DIRECTORY_SEPARATOR . 'gastos-legado-' . date('Ymd-His') . '.db';
            @rename(LEGACY_DB_PATH, $backup);
        }

        if (!is_file(LEGACY_DB_PATH) || ($primeiroId > 0 && is_file(usuario_db_path($primeiroId)))) {
            @touch($migracaoOk);
        }
    } finally {
        if ($lock) {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function db(): PDO
{
    static $pdo = null;
    static $idAtual = 0;

    $usuarioId = (int) ($_SESSION['usuario_id'] ?? 0);
    if ($usuarioId <= 0) {
        throw new RuntimeException('sessão não iniciada.');
    }

    if ($pdo instanceof PDO && $idAtual === $usuarioId) {
        return $pdo;
    }

    auth_db();
    garantir_dados();
    $caminho = usuario_db_path($usuarioId);
    $novo = !is_file($caminho) || filesize($caminho) === 0;
    $pdo = abrir_sqlite($caminho);
    inicializar_banco($pdo, $novo);
    $idAtual = $usuarioId;
    return $pdo;
}

function criar_usuario(string $usuario, string $senha, ?string $email = null): int
{
    if (nome_reservado($usuario)) {
        throw new InvalidArgumentException('Este nome de usuário é reservado.');
    }
    $auth = auth_db();
    $email = $email === null ? null : strtolower(trim($email));
    if ($email !== null && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException('Email inválido.');
    }
    if ($email === '') {
        $email = null;
    }
    $stmt = $auth->prepare('INSERT INTO usuarios (usuario, senha_hash, email) VALUES (?, ?, ?)');
    $stmt->execute([$usuario, password_hash($senha, PASSWORD_DEFAULT), $email]);
    $usuarioId = (int) $auth->lastInsertId();

    $usuarioDb = abrir_sqlite(usuario_db_path($usuarioId));
    inicializar_banco($usuarioDb, true);
    $usuarioDb = null;

    return $usuarioId;
}


/* ------------------------------------------------------------------ */
/* Seguranca: nomes reservados, rate limit, captcha, auditoria         */
/* ------------------------------------------------------------------ */

function ip_cliente(): string
{
    // So REMOTE_ADDR: X-Forwarded-For e falsificavel sem proxy confiavel.
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function garantir_tabelas_seguranca(PDO $auth): void
{
    static $pronto = false;
    if ($pronto) {
        return;
    }
    $pronto = true;
    try {
        $auth->exec('CREATE TABLE IF NOT EXISTS tentativas_login (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ip TEXT NOT NULL,
            usuario TEXT NOT NULL,
            sucesso INTEGER NOT NULL DEFAULT 0,
            criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
        )');
        $auth->exec('CREATE INDEX IF NOT EXISTS idx_tentativas_login ON tentativas_login(ip, usuario, criado_em)');
        $auth->exec('CREATE TABLE IF NOT EXISTS eventos_limite (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            chave TEXT NOT NULL,
            ip TEXT,
            usuario_id INTEGER,
            criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
        )');
        $auth->exec('CREATE INDEX IF NOT EXISTS idx_eventos_limite ON eventos_limite(chave, ip, usuario_id, criado_em)');
        $auth->exec('CREATE TABLE IF NOT EXISTS auditoria_admin (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            admin_id INTEGER,
            admin_usuario TEXT,
            acao TEXT NOT NULL,
            alvo_id INTEGER,
            alvo_usuario TEXT,
            ip TEXT,
            criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
        )');
        $auth->exec('CREATE INDEX IF NOT EXISTS idx_auditoria_admin ON auditoria_admin(criado_em, id)');
    } catch (Throwable $ex) {
        error_log('Falha ao garantir tabelas de seguranca: ' . $ex->getMessage());
    }
}

function nome_reservado(string $usuario): bool
{
    $normalizado = preg_replace('/[^a-z0-9]/', '', strtolower(trim($usuario))) ?? '';
    if ($normalizado === '') {
        return true;
    }
    $reservados = ['admin', 'administrador', 'miguel', 'root', 'suporte', 'sistema', 'gastos', 'moderador', 'webmaster'];
    $adminNorm = preg_replace('/[^a-z0-9]/', '', strtolower(ADMIN_USUARIO)) ?? '';
    if ($adminNorm !== '') {
        $reservados[] = $adminNorm;
    }
    return in_array($normalizado, $reservados, true);
}

function login_falhas_recentes(string $ip, string $usuario, int $minutos = 15): int
{
    try {
        $desde = date('Y-m-d H:i:s', time() - $minutos * 60);
        $stmt = auth_db()->prepare('SELECT COUNT(*) FROM tentativas_login WHERE ip = ? AND usuario = ? AND sucesso = 0 AND criado_em >= ?');
        $stmt->execute([$ip, $usuario, $desde]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable $ex) {
        return 0;
    }
}

function login_falhas_ip(string $ip, int $minutos = 15): int
{
    try {
        $desde = date('Y-m-d H:i:s', time() - $minutos * 60);
        $stmt = auth_db()->prepare('SELECT COUNT(*) FROM tentativas_login WHERE ip = ? AND sucesso = 0 AND criado_em >= ?');
        $stmt->execute([$ip, $desde]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable $ex) {
        return 0;
    }
}

function login_registrar_tentativa(string $ip, string $usuario, bool $sucesso): void
{
    try {
        $auth = auth_db();
        $auth->prepare('INSERT INTO tentativas_login (ip, usuario, sucesso) VALUES (?, ?, ?)')
            ->execute([$ip, substr($usuario, 0, 60), $sucesso ? 1 : 0]);
        if (random_int(1, 50) === 1) {
            $auth->prepare('DELETE FROM tentativas_login WHERE criado_em < ?')
                ->execute([date('Y-m-d H:i:s', time() - 86400)]);
            $auth->prepare('DELETE FROM eventos_limite WHERE criado_em < ?')
                ->execute([date('Y-m-d H:i:s', time() - 7 * 86400)]);
        }
    } catch (Throwable $ex) {
        error_log('Falha ao registrar tentativa de login: ' . $ex->getMessage());
    }
}

/** Retorna true se a acao passou do limite (e registra o evento se permitido). */
function limite_excedido(string $chave, int $maximo, int $janelaSegundos, ?int $usuarioId = null): bool
{
    try {
        $auth = auth_db();
        $desde = date('Y-m-d H:i:s', time() - $janelaSegundos);
        if ($usuarioId !== null && $usuarioId > 0) {
            $stmt = $auth->prepare('SELECT COUNT(*) FROM eventos_limite WHERE chave = ? AND usuario_id = ? AND criado_em >= ?');
            $stmt->execute([$chave, $usuarioId, $desde]);
        } else {
            $stmt = $auth->prepare('SELECT COUNT(*) FROM eventos_limite WHERE chave = ? AND ip = ? AND criado_em >= ?');
            $stmt->execute([$chave, ip_cliente(), $desde]);
        }
        if ((int) $stmt->fetchColumn() >= $maximo) {
            return true;
        }
        $auth->prepare('INSERT INTO eventos_limite (chave, ip, usuario_id) VALUES (?, ?, ?)')
            ->execute([$chave, ip_cliente(), $usuarioId]);
        return false;
    } catch (Throwable $ex) {
        return false;
    }
}

function auditoria_admin(string $acao, ?int $alvoId = null, ?string $alvoUsuario = null): void
{
    try {
        $admin = usuario_logado();
        auth_db()->prepare('INSERT INTO auditoria_admin (admin_id, admin_usuario, acao, alvo_id, alvo_usuario, ip) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([
                $admin ? (int) $admin['id'] : null,
                $admin ? (string) $admin['usuario'] : null,
                substr($acao, 0, 60),
                $alvoId,
                $alvoUsuario !== null ? substr($alvoUsuario, 0, 60) : null,
                ip_cliente(),
            ]);
    } catch (Throwable $ex) {
        error_log('Falha ao registrar auditoria admin: ' . $ex->getMessage());
    }
}

/* "Nao sou um robo" proprio: desafio aritmetico de uso unico na sessao. */

function captcha_gerar(): array
{
    $a = random_int(2, 9);
    $b = random_int(2, 9);
    if (random_int(0, 1) === 1 && $a >= $b) {
        $pergunta = "Quanto é {$a} − {$b}?";
        $resposta = $a - $b;
    } else {
        $pergunta = "Quanto é {$a} + {$b}?";
        $resposta = $a + $b;
    }
    $_SESSION['captcha'] = [
        'hash' => hash('sha256', (string) $resposta),
        'pergunta' => $pergunta,
        'expira' => time() + 10 * 60,
    ];
    return $_SESSION['captcha'];
}

function captcha_atual(): array
{
    $atual = $_SESSION['captcha'] ?? null;
    if (!is_array($atual) || (int) ($atual['expira'] ?? 0) <= time()) {
        return captcha_gerar();
    }
    return $atual;
}

function captcha_validar(): bool
{
    $atual = $_SESSION['captcha'] ?? null;
    unset($_SESSION['captcha']);
    if (!is_array($atual) || (int) ($atual['expira'] ?? 0) <= time()) {
        return false;
    }
    $enviado = trim((string) ($_POST['captcha_resposta'] ?? ''));
    if ($enviado === '' || !preg_match('/^-?\d{1,3}$/', $enviado)) {
        return false;
    }
    return hash_equals((string) $atual['hash'], hash('sha256', (string) (int) $enviado));
}

function captcha_campo_html(): string
{
    $desafio = captcha_atual();
    return '<div class="campo captcha-campo">'
        . '<label for="captcha_resposta">Não sou um robô: ' . e($desafio['pergunta']) . '</label>'
        . '<input type="text" id="captcha_resposta" name="captcha_resposta" inputmode="numeric" pattern="-?[0-9]{1,3}" autocomplete="off" required aria-describedby="captcha-dica">'
        . '<span class="dica" id="captcha-dica">Responda a continha para continuar. Ela muda a cada tentativa.</span>'
        . '</div>';
}

function destino_interno_valido(string $destino): string
{
    $destino = trim($destino);
    if ($destino === '' || str_contains($destino, '\\') || preg_match('/[\r\n]/', $destino)) {
        return 'index.php';
    }
    $partes = parse_url($destino);
    if ($partes === false || isset($partes['scheme']) || isset($partes['host'])) {
        return 'index.php';
    }
    $pagina = basename((string) ($partes['path'] ?? ''));
    $permitidas = ['index.php', 'lancamentos.php', 'importar.php', 'categorias.php', 'contas.php',
        'cartoes.php', 'relatorios.php', 'configuracoes.php', 'senha.php', 'feedback.php', 'admin.php'];
    if (!in_array($pagina, $permitidas, true)) {
        return 'index.php';
    }
    $query = (string) ($partes['query'] ?? '');
    return $pagina . ($query !== '' ? '?' . $query : '');
}

function texto_limitado($valor, int $maximo): string
{
    $texto = trim((string) $valor);
    return mb_strlen($texto) > $maximo ? mb_substr($texto, 0, $maximo) : $texto;
}

function inicializar_banco(PDO $pdo, bool $semear = false): void
{
    $versao = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
    if (!$semear && $versao >= SCHEMA_VERSAO) {
        return;
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS contas (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nome TEXT NOT NULL UNIQUE,
        tipo TEXT NOT NULL DEFAULT \'banco\',
        cor TEXT NOT NULL DEFAULT \'#6366f1\',
        saldo_inicial REAL NOT NULL DEFAULT 0,
        ativo INTEGER NOT NULL DEFAULT 1,
        ordem INTEGER NOT NULL DEFAULT 0,
        criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
    )');

    $colsContas = array_map('strval', array_column($pdo->query('PRAGMA table_info(contas)')->fetchAll(PDO::FETCH_ASSOC), 'name'));
    if (!in_array('fechamento_dia', $colsContas, true)) {
        $pdo->exec('ALTER TABLE contas ADD COLUMN fechamento_dia INTEGER NOT NULL DEFAULT 1');
    }
    if (!in_array('vencimento_dia', $colsContas, true)) {
        $pdo->exec('ALTER TABLE contas ADD COLUMN vencimento_dia INTEGER NOT NULL DEFAULT 10');
    }
    if (!in_array('limite', $colsContas, true)) {
        $pdo->exec('ALTER TABLE contas ADD COLUMN limite REAL NOT NULL DEFAULT 0');
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS categorias (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nome TEXT NOT NULL,
        tipo TEXT NOT NULL DEFAULT \'despesa\',
        cor TEXT NOT NULL DEFAULT \'#64748b\',
        ativo INTEGER NOT NULL DEFAULT 1,
        ordem INTEGER NOT NULL DEFAULT 0,
        criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\')),
        UNIQUE(nome, tipo)
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS importacoes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        arquivo TEXT,
        banco TEXT,
        hash TEXT,
        conta_id INTEGER REFERENCES contas(id) ON DELETE sET NULL,
        total INTEGER NOT NULL DEFAULT 0,
        importados INTEGER NOT NULL DEFAULT 0,
        ignorados INTEGER NOT NULL DEFAULT 0,
        criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS compras_cartao (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cartao_id INTEGER NOT NULL REFERENCES contas(id) ON DELETE CASCADE,
        descricao TEXT NOT NULL,
        valor_total REAL NOT NULL,
        parcelas INTEGER NOT NULL DEFAULT 1,
        data_compra TEXT NOT NULL,
        categoria_id INTEGER REFERENCES categorias(id) ON DELETE sET NULL,
        observacao TEXT,
        criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_compras_cartao ON compras_cartao(cartao_id, data_compra)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS lancamentos (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        data TEXT NOT NULL,
        descricao TEXT NOT NULL,
        valor REAL NOT NULL,
        tipo TEXT NOT NULL CHECK (tipo IN (\'receita\',\'despesa\')),
        categoria_id INTEGER REFERENCES categorias(id) ON DELETE sET NULL,
        conta_id INTEGER REFERENCES contas(id) ON DELETE sET NULL,
        observacao TEXT,
        origem TEXT NOT NULL DEFAULT \'manual\',
        importacao_id INTEGER REFERENCES importacoes(id) ON DELETE sET NULL,
        chave TEXT UNIQUE,
        pai_id INTEGER REFERENCES lancamentos(id) ON DELETE CASCADE,
        criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\')),
        atualizado_em TEXT
    )');

    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lanc_data ON lancamentos(data)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lanc_tipo ON lancamentos(tipo)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lanc_categoria ON lancamentos(categoria_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lanc_conta ON lancamentos(conta_id)');

    // Migração: adiciona coluna pai_id se não existir
    $cols = $pdo->query('PRAGMA table_info(lancamentos)')->fetchAll();
    $temPai = false;
    foreach ($cols as $c) {
        if ($c['name'] === 'pai_id') { $temPai = true; break; }
    }
    if (!$temPai) {
        $pdo->exec('ALTER TABLE lancamentos ADD COLUMN pai_id INTEGER REFERENCES lancamentos(id) ON DELETE CASCADE');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lanc_pai ON lancamentos(pai_id)');

    $colsLanc = array_map('strval', array_column($pdo->query('PRAGMA table_info(lancamentos)')->fetchAll(PDO::FETCH_ASSOC), 'name'));
    if (!in_array('cartao_id', $colsLanc, true)) {
        $pdo->exec('ALTER TABLE lancamentos ADD COLUMN cartao_id INTEGER');
    }
    if (!in_array('fatura_id', $colsLanc, true)) {
        $pdo->exec('ALTER TABLE lancamentos ADD COLUMN fatura_id INTEGER');
    }
    if (!in_array('compra_id', $colsLanc, true)) {
        $pdo->exec('ALTER TABLE lancamentos ADD COLUMN compra_id INTEGER REFERENCES compras_cartao(id) ON DELETE CASCADE');
    }
    if (!in_array('parcela_num', $colsLanc, true)) {
        $pdo->exec('ALTER TABLE lancamentos ADD COLUMN parcela_num INTEGER');
    }
    if (!in_array('parcela_total', $colsLanc, true)) {
        $pdo->exec('ALTER TABLE lancamentos ADD COLUMN parcela_total INTEGER');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lanc_cartao ON lancamentos(cartao_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lanc_fatura ON lancamentos(fatura_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lanc_compra ON lancamentos(compra_id)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS faturas_cartao (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cartao_id INTEGER NOT NULL,
        mes_referencia TEXT NOT NULL,
        data_fechamento TEXT NOT NULL,
        data_vencimento TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT \'aberta\',
        pago_em TEXT,
        conta_pagamento_id INTEGER,
        lancamento_id INTEGER,
        criado_em TEXT NOT NULL DEFAULT (datetime(\'now\',\'localtime\')),
        UNIQUE(cartao_id, mes_referencia)
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_faturas_cartao ON faturas_cartao(cartao_id, mes_referencia)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_faturas_status ON faturas_cartao(status)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS orcamentos (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        categoria_id INTEGER NOT NULL REFERENCES categorias(id) ON DELETE CASCADE,
        mes TEXT NOT NULL,
        valor REAL NOT NULL,
        UNIQUE(categoria_id, mes)
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS configuracoes (
        chave TEXT PRIMARY KEY,
        valor TEXT
    )');

    if (!$semear) {
        $pdo->exec('PRAGMA user_version = ' . SCHEMA_VERSAO);
        return;
    }

    $contas = (int) $pdo->query('sELECT COUNT(*) FROM contas')->fetchColumn();
    if ($contas === 0) {
        $stmt = $pdo->prepare('INSERT INTO contas (nome, tipo, cor, ordem) VALUES (?, ?, ?, ?)');
        $stmt->execute(['santander', 'banco', '#ec0000', 1]);
        $stmt->execute(['Mercado Pago', 'carteira', '#00b1ea', 2]);
        $stmt->execute(['Dinheiro', 'dinheiro', '#22c55e', 3]);
    }

    $categorias = (int) $pdo->query('sELECT COUNT(*) FROM categorias')->fetchColumn();
    if ($categorias === 0) {
        $padrao = [
            ['Alimentação', 'despesa', '#f97316'],
            ['Mercado', 'despesa', '#22c55e'],
            ['Moradia', 'despesa', '#8b5cf6'],
            ['Transporte', 'despesa', '#38bdf8'],
            ['saúde', 'despesa', '#f43f5e'],
            ['Educação', 'despesa', '#eab308'],
            ['Lazer', 'despesa', '#ec4899'],
            ['Assinaturas', 'despesa', '#a855f7'],
            ['Vestuário', 'despesa', '#14b8a6'],
            ['Contas fixas', 'despesa', '#ef4444'],
            ['Cartão', 'despesa', '#64748b'],
            ['Pets', 'despesa', '#84cc16'],
            ['Presentes', 'despesa', '#f472b6'],
            ['Impostos', 'despesa', '#94a3b8'],
            ['Outros', 'despesa', '#475569'],
            ['salário', 'receita', '#22c55e'],
            ['Freelance', 'receita', '#10b981'],
            ['Reembolso', 'receita', '#38bdf8'],
            ['Rendimentos', 'receita', '#eab308'],
            ['Presente', 'receita', '#ec4899'],
            ['Outros', 'receita', '#64748b'],
        ];
        $stmt = $pdo->prepare('INSERT OR IGNORE INTO categorias (nome, tipo, cor, ordem) VALUES (?, ?, ?, ?)');
        foreach ($padrao as $i => $cat) {
            $stmt->execute([$cat[0], $cat[1], $cat[2], $i + 1]);
        }
    }

    $pdo->exec('PRAGMA user_version = ' . SCHEMA_VERSAO);
}

function config_get(string $chave, ?string $padrao = null): ?string
{
    $stmt = db()->prepare('sELECT valor FROM configuracoes WHERE chave = ?');
    $stmt->execute([$chave]);
    $valor = $stmt->fetchColumn();
    return $valor === false ? $padrao : (string) $valor;
}

function config_set(string $chave, string $valor): void
{
    $stmt = db()->prepare('INSERT INTO configuracoes (chave, valor) VALUES (?, ?)
        ON CONFLICT(chave) DO UPDATE sET valor = excluded.valor');
    $stmt->execute([$chave, $valor]);
}

/* ------------------------------------------------------------------ */
/* Helpers gerais                                                      */
/* ------------------------------------------------------------------ */

function e($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_campo(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_verificar(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    $enviado = (string) ($_POST['_csrf'] ?? '');
    $sessao = (string) ($_SESSION['csrf'] ?? '');
    if ($sessao === '' || !hash_equals($sessao, $enviado)) {
        http_response_code(419);
        exit('sessão expirada. Volte à página anterior e tente novamente.');
    }
}

function require_login(): void
{
    $usuario = usuario_logado();
    if ($usuario === null) {
        $destino = $_SERVER['REQUEST_URI'] ?? 'index.php';
        redirecionar('login.php?next=' . rawurlencode($destino));
    }
    if (usuario_e_admin($usuario)) {
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (!in_array($script, ['senha.php', 'logout.php'], true)) {
            redirecionar('admin.php');
        }
    }
}

function usuario_logado(): ?array
{
    if (empty($_SESSION['usuario_id'])) {
        return null;
    }
    $ultima = (int) ($_SESSION['ultima_atividade'] ?? 0);
    if ($ultima > 0 && time() - $ultima > SESSAO_INATIVIDADE_SEGUNDOS) {
        $_SESSION = [];
        return null;
    }
    $_SESSION['ultima_atividade'] = time();
    static $usuario = null;
    if ($usuario === null) {
        $stmt = auth_db()->prepare('sELECT * FROM usuarios WHERE id = ?');
        $stmt->execute([$_SESSION['usuario_id']]);
        $usuario = $stmt->fetch() ?: null;
        $stmt->closeCursor();
    }
    if ($usuario === null) {
        unset($_SESSION['usuario_id'], $_SESSION['usuario_nome'], $_SESSION['credencial_versao']);
        return null;
    }
    if ((int) ($usuario['bloqueado'] ?? 0) === 1) {
        unset($_SESSION['usuario_id'], $_SESSION['usuario_nome'], $_SESSION['credencial_versao']);
        $usuario = null;
        return null;
    }
    $versaoSessao = (int) ($_SESSION['credencial_versao'] ?? 0);
    $versaoAtual = (int) ($usuario['credencial_versao'] ?? 0);
    if ($versaoSessao !== $versaoAtual) {
        unset($_SESSION['usuario_id'], $_SESSION['usuario_nome'], $_SESSION['credencial_versao']);
        $usuario = null;
        return null;
    }
    return $usuario;
}

function usuario_e_admin(?array $usuario = null): bool
{
    $usuario = $usuario ?? usuario_logado();
    return $usuario !== null
        && (int) ($usuario['is_admin'] ?? 0) === 1
        && (int) ($usuario['bloqueado'] ?? 0) === 0;
}

function require_admin(): void
{
    if (!usuario_e_admin()) {
        http_response_code(403);
        exit('Acesso restrito.');
    }
}

function redirecionar(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function flash(?string $mensagem = null, string $tipo = 'sucesso')
{
    if ($mensagem === null) {
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return $flash;
    }
    $_SESSION['flash'] = ['mensagem' => $mensagem, 'tipo' => $tipo];
    return null;
}

function moeda($valor, bool $simbolo = true): string
{
    $texto = number_format((float) $valor, 2, ',', '.');
    return $simbolo ? 'R$ ' . $texto : $texto;
}

/**
 * Converte valores no formato brasileiro (1.234,56) ou internacional (1234.56).
 */
function parse_valor($texto): float
{
    $texto = trim((string) $texto);
    if ($texto === '') {
        return 0.0;
    }

    $negativo = false;
    if (preg_match('/^\s*\(/', $texto)) {
        $negativo = true;
    }
    $texto = preg_replace('/[^0-9,.\-]/', '', $texto);
    if ($texto === null || $texto === '' || $texto === '-') {
        return 0.0;
    }
    if (str_starts_with($texto, '-')) {
        $negativo = true;
        $texto = ltrim($texto, '-');
    }

    if (str_contains($texto, ',')) {
        $texto = str_replace('.', '', $texto);
        $texto = str_replace(',', '.', $texto);
    } else {
        $partes = explode('.', $texto);
        if (count($partes) > 2) {
            $ultimo = array_pop($partes);
            $texto = implode('', $partes) . '.' . $ultimo;
        } elseif (count($partes) === 2 && strlen($partes[1]) === 3 && strlen($partes[0]) >= 1) {
            $texto = $partes[0] . $partes[1];
        }
    }

    $valor = (float) $texto;
    return $negativo ? -abs($valor) : $valor;
}

function agora_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

function data_hora_utc_para_local(?string $valor): string
{
    if ($valor === null || trim($valor) === '') {
        return '—';
    }
    try {
        $dt = new DateTime(trim($valor), new DateTimeZone('UTC'));
        $dt->setTimezone(new DateTimeZone('America/Sao_Paulo'));
        return $dt->format('d/m/Y H:i');
    } catch (Throwable $ex) {
        return trim($valor);
    }
}

function data_br(?string $iso): string
{
    if (!$iso) {
        return '';
    }
    $dt = DateTime::createFromFormat('Y-m-d', substr($iso, 0, 10));
    return $dt ? $dt->format('d/m/Y') : (string) $iso;
}

function data_curta(?string $iso): string
{
    if (!$iso) {
        return '';
    }
    $dt = DateTime::createFromFormat('Y-m-d', substr($iso, 0, 10));
    return $dt ? $dt->format('d/m') : (string) $iso;
}

function data_iso($texto): ?string
{
    $texto = trim((string) $texto);
    if ($texto === '') {
        return null;
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $texto, $m)) {
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
    }
    if (preg_match('#^(\d{1,2})[/.\-](\d{1,2})(?:[/.\-](\d{2,4}))?#', $texto, $m)) {
        $dia = (int) $m[1];
        $mes = (int) $m[2];
        $ano = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : (int) date('Y');
        if ($ano < 100) {
            $ano += 2000;
        }
        return checkdate($mes, $dia, $ano) ? sprintf('%04d-%02d-%02d', $ano, $mes, $dia) : null;
    }
    return null;
}

function mes_br(?string $mes): string
{
    if (!$mes || !preg_match('/^(\d{4})-(\d{2})$/', $mes, $m)) {
        return '';
    }
    $nomes = ['01' => 'Janeiro', '02' => 'Fevereiro', '03' => 'Março', '04' => 'Abril',
        '05' => 'Maio', '06' => 'Junho', '07' => 'Julho', '08' => 'Agosto',
        '09' => 'setembro', '10' => 'Outubro', '11' => 'Novembro', '12' => 'Dezembro'];
    return ($nomes[$m[2]] ?? '') . ' / ' . $m[1];
}

function mes_curto(?string $mes): string
{
    if (!$mes || !preg_match('/^(\d{4})-(\d{2})$/', $mes, $m)) {
        return '';
    }
    $nomes = ['01' => 'Jan', '02' => 'Fev', '03' => 'Mar', '04' => 'Abr',
        '05' => 'Mai', '06' => 'Jun', '07' => 'Jul', '08' => 'Ago',
        '09' => 'set', '10' => 'Out', '11' => 'Nov', '12' => 'Dez'];
    return ($nomes[$m[2]] ?? '') . '/' . substr($m[1], 2);
}

function mes_valido($mes): string
{
    $mes = (string) $mes;
    if (preg_match('/^(\d{4})-(\d{2})$/', $mes, $m) && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
        return $mes;
    }
    return date('Y-m');
}

function mes_atual(): string
{
    return mes_valido($_GET['mes'] ?? date('Y-m'));
}

function mes_anterior(string $mes): string
{
    $dt = DateTime::createFromFormat('Y-m-d', $mes . '-01');
    $dt->modify('-1 month');
    return $dt->format('Y-m');
}

function mes_seguinte(string $mes): string
{
    $dt = DateTime::createFromFormat('Y-m-d', $mes . '-01');
    $dt->modify('+1 month');
    return $dt->format('Y-m');
}

function normalizar($texto): string
{
    $texto = mb_strtolower((string) $texto, 'UTF-8');
    $texto = preg_replace('/[\x{0300}-\x{036f}]/u', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto) ?: $texto);
    $texto = preg_replace('/[^a-z0-9 ]+/', ' ', $texto);
    return trim(preg_replace('/\s+/', ' ', $texto));
}

function chave_dedupe(string $data, float $valor, string $descricao, ?int $contaId, ?int $ocorrencia = null): string
{
    $partes = [$data, number_format(round($valor, 2), 2, '.', ''), normalizar($descricao), (string) ($contaId ?? 0)];
    if ($ocorrencia !== null) {
        $partes[] = 'oc' . $ocorrencia;
    }
    return sha1(implode('|', $partes));
}

function param(string $nome, string $padrao = ''): string
{
    $valor = $_GET[$nome] ?? $_POST[$nome] ?? $padrao;
    return is_array($valor) ? $padrao : trim((string) $valor);
}

/* ------------------------------------------------------------------ */
/* Consultas                                                           */
/* ------------------------------------------------------------------ */

function contas(bool $somenteAtivas = true): array
{
    $sql = 'sELECT * FROM contas';
    if ($somenteAtivas) {
        $sql .= ' WHERE ativo = 1';
    }
    $sql .= ' ORDER BY ordem, nome';
    return db()->query($sql)->fetchAll();
}

function categorias(?string $tipo = null): array
{
    if ($tipo !== null) {
        $stmt = db()->prepare('sELECT * FROM categorias WHERE ativo = 1 AND tipo = ? ORDER BY ordem, nome');
        $stmt->execute([$tipo]);
        return $stmt->fetchAll();
    }
    return db()->query("sELECT * FROM categorias WHERE ativo = 1 ORDER BY tipo DESC, ordem, nome")->fetchAll();
}

function opcoes_categorias(?int $selecionado = null, ?string $tipo = null, bool $todas = false): string
{
    $lista = categorias($tipo);
    $html = $todas ? '<option value="">Todas as categorias</option>' : '<option value="">sem categoria</option>';
    $grupos = ['despesa' => [], 'receita' => []];
    foreach ($lista as $cat) {
        $grupos[$cat['tipo']][] = $cat;
    }
    $rotulos = ['despesa' => 'Despesas', 'receita' => 'Receitas'];
    foreach ($grupos as $t => $itens) {
        if (!$itens) {
            continue;
        }
        if ($tipo === null) {
            $html .= '<optgroup label="' . $rotulos[$t] . '">';
        }
        foreach ($itens as $cat) {
            $sel = $selecionado !== null && (int) $selecionado === (int) $cat['id'] ? ' selected' : '';
            $html .= '<option value="' . (int) $cat['id'] . '"' . $sel . '>' . e($cat['nome']) . '</option>';
        }
        if ($tipo === null) {
            $html .= '</optgroup>';
        }
    }
    return $html;
}

function opcoes_contas(?int $selecionado = null, bool $todas = false): string
{
    $html = $todas ? '<option value="">Todas as contas</option>' : '<option value="">sem conta</option>';
    foreach (contas() as $conta) {
        $sel = $selecionado !== null && (int) $selecionado === (int) $conta['id'] ? ' selected' : '';
        $html .= '<option value="' . (int) $conta['id'] . '"' . $sel . '>' . e($conta['nome']) . '</option>';
    }
    return $html;
}

function categoria_por_id(?int $id): ?array
{
    if (!$id) {
        return null;
    }
    $stmt = db()->prepare('sELECT * FROM categorias WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function conta_por_id(?int $id): ?array
{
    if (!$id) {
        return null;
    }
    $stmt = db()->prepare('sELECT * FROM contas WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function lancamento_por_id(?int $id): ?array
{
    if (!$id) {
        return null;
    }
    $stmt = db()->prepare('sELECT * FROM lancamentos WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function resumo_mes(string $mes): array
{
    $stmt = db()->prepare("sELECT
        COALESCE(sUM(CASE WHEN tipo = 'receita' THEN valor ELSE 0 END), 0) AS receitas,
        COALESCE(sUM(CASE WHEN tipo = 'despesa' THEN valor ELSE 0 END), 0) AS despesas,
        COUNT(*) AS total
        FROM lancamentos WHERE substr(data, 1, 7) = ? AND pai_id IS NULL AND origem <> 'fatura_cartao'");
    $stmt->execute([$mes]);
    $r = $stmt->fetch() ?: ['receitas' => 0, 'despesas' => 0, 'total' => 0];
    $r['saldo'] = (float) $r['receitas'] - (float) $r['despesas'];
    return $r;
}

function saldo_conta(int $contaId): float
{
    $stmt = db()->prepare("sELECT saldo_inicial FROM contas WHERE id = ?");
    $stmt->execute([$contaId]);
    $saldo = (float) $stmt->fetchColumn();
    $stmt = db()->prepare("sELECT
        COALESCE(sUM(CASE WHEN tipo = 'receita' THEN valor ELSE -valor END), 0)
        FROM lancamentos WHERE conta_id = ? AND pai_id IS NULL AND cartao_id IS NULL");
    $stmt->execute([$contaId]);
    return $saldo + (float) $stmt->fetchColumn();
}

function saldo_total(): float
{
    $total = 0.0;
    foreach (contas(false) as $conta) {
        $total += saldo_conta((int) $conta['id']);
    }
    return $total;
}

function saldo_anterior_mes(string $mes): float
{
    $stmt = db()->prepare("sELECT COALESCE(sUM(CASE WHEN tipo = 'receita' THEN valor ELSE -valor END), 0)
        FROM lancamentos
        WHERE data < ? AND pai_id IS NULL AND cartao_id IS NULL AND conta_id IN (sELECT id FROM contas)");
    $stmt->execute([$mes . '-01']);
    $saldo = (float) $stmt->fetchColumn();
    foreach (contas(false) as $conta) {
        $saldo += (float) $conta['saldo_inicial'];
    }
    return $saldo;
}

function despesas_por_categoria(string $mes): array
{
    $stmt = db()->prepare("sELECT c.id, c.nome, c.cor, COALESCE(sUM(l.valor), 0) AS total
        FROM lancamentos l
        LEFT JOIN categorias c ON c.id = l.categoria_id
        WHERE l.tipo = 'despesa' AND l.pai_id IS NULL AND l.origem <> 'fatura_cartao' AND substr(l.data, 1, 7) = ?
        GROUP BY l.categoria_id
        ORDER BY total DESC");
    $stmt->execute([$mes]);
    return $stmt->fetchAll();
}

function receitas_por_categoria(string $mes): array
{
    $stmt = db()->prepare("sELECT c.id, c.nome, c.cor, COALESCE(sUM(l.valor), 0) AS total
        FROM lancamentos l
        LEFT JOIN categorias c ON c.id = l.categoria_id
        WHERE l.tipo = 'receita' AND l.pai_id IS NULL AND l.origem <> 'fatura_cartao' AND substr(l.data, 1, 7) = ?
        GROUP BY l.categoria_id
        ORDER BY total DESC");
    $stmt->execute([$mes]);
    return $stmt->fetchAll();
}

function orcamentos_do_mes(string $mes): array
{
    $stmt = db()->prepare("sELECT o.id, o.valor AS orcado, c.id AS categoria_id, c.nome, c.cor,
            COALESCE((sELECT sUM(l.valor) FROM lancamentos l
                WHERE l.categoria_id = c.id AND l.tipo = 'despesa' AND l.pai_id IS NULL AND l.origem <> 'fatura_cartao' AND substr(l.data, 1, 7) = o.mes), 0) AS gasto
        FROM orcamentos o
        JOIN categorias c ON c.id = o.categoria_id
        WHERE o.mes = ?
        ORDER BY c.ordem, c.nome");
    $stmt->execute([$mes]);
    return $stmt->fetchAll();
}

function meses_com_dados(int $limite = 12): array
{
    $stmt = db()->prepare("sELECT DISTINCT substr(data, 1, 7) AS mes FROM lancamentos ORDER BY mes DESC LIMIT ?");
    $stmt->bindValue(1, $limite, PDO::PARAM_INT);
    $stmt->execute();
    return array_column($stmt->fetchAll(), 'mes');
}

function competencia(string $mes): array
{
    $inicio = $mes . '-01';
    $dt = DateTime::createFromFormat('Y-m-d', $inicio);
    return [$inicio, $dt->format('Y-m-t')];
}

/* ------------------------------------------------------------------ */
/* Categorização automática                                            */
/* ------------------------------------------------------------------ */

function sugerir_categoria(string $descricao, string $tipo): ?int
{
    static $mapa = null;
    if ($mapa === null) {
        $mapa = [
            'Mercado' => ['mercado', 'supermercado', 'carrefour', 'assai', 'atacadao', 'pao de acucar', 'extra', 'big', 'bistek', 'hiper', 'sacolao', 'hortifruti'],
            'Alimentação' => ['ifood', 'restaurante', 'lanchonete', 'padaria', 'cafe', 'pizza', 'burger', 'mcdonald', 'bk ', 'subway', 'acai', 'sorvete', 'bar '],
            'Transporte' => ['uber', '99 ', 'taxi', 'posto', 'combustivel', 'gasolina', 'etanol', 'shell', 'ipiranga', 'petrobras', 'estacionamento', 'pedagio', 'onibus', 'metro'],
            'saúde' => ['farmacia', 'drogaria', 'droga', 'clinica', 'hospital', 'laboratorio', 'dentista', 'medico', 'unimed', 'consulta'],
            'Educação' => ['escola', 'faculdade', 'curso', 'livraria', 'udemy', 'alura', 'mensalidade escolar'],
            'Lazer' => ['cinema', 'netflix', 'spotify', 'steam', 'playstation', 'xbox', 'show', 'ingresso', 'viagem', 'hotel', 'airbnb'],
            'Assinaturas' => ['assinatura', 'prime', 'disney', 'hbo', 'max ', 'youtube premium', 'apple', 'google one', 'icloud', 'crunchyroll', 'globoplay', 'deezer'],
            'Vestuário' => ['renner', 'riachuelo', 'zara', 'shein', 'shopee', 'amazon', 'mercado livre', 'centauro', 'calcado', 'camisa', 'roupa'],
            'Contas fixas' => ['energia', 'enel', 'cemig', 'copel', 'agua', 'sabesp', 'internet', 'vivo', 'claro', 'tim ', 'oi ', 'telefone', 'celular', 'condominio'],
            'Moradia' => ['aluguel', 'moradia', 'casa', 'iptu', 'reforma', 'moveis'],
            'Cartão' => ['fatura', 'cartao', 'credito'],
            'Pets' => ['pet ', 'petz', 'cobasi', 'veterinario', 'racao'],
            'Impostos' => ['imposto', 'das ', 'darf', 'taxa', 'gov br', 'detran'],
        ];
    }

    $texto = ' ' . normalizar($descricao) . ' ';
    foreach ($mapa as $nome => $palavras) {
        foreach ($palavras as $palavra) {
            if (str_contains($texto, ' ' . trim($palavra) . ' ') || str_contains($texto, trim($palavra))) {
                $id = categoria_id_por_nome($nome, $tipo);
                if ($id) {
                    return $id;
                }
            }
        }
    }

    if ($tipo === TIPO_RECEITA) {
        return categoria_id_por_nome('Outros', 'receita');
    }
    return categoria_id_por_nome('Outros', 'despesa');
}

function categoria_id_por_nome(string $nome, string $tipo): ?int
{
    static $cache = [];
    $chave = $tipo . '|' . $nome;
    if (array_key_exists($chave, $cache)) {
        return $cache[$chave];
    }
    $stmt = db()->prepare('sELECT id FROM categorias WHERE nome = ? AND tipo = ? LIMIT 1');
    $stmt->execute([$nome, $tipo]);
    $id = $stmt->fetchColumn();
    $cache[$chave] = $id ? (int) $id : null;
    return $cache[$chave];
}

function sugerir_tipo(string $descricao): string
{
    $texto = ' ' . normalizar($descricao) . ' ';
    $entradas = ['recebido', 'recebeu', 'recebimento', 'credito', 'deposito', 'estorno', 'reembolso', 'rendimento', 'salario', 'provento', 'transferencia recebida', 'pix recebido', 'entrada', 'cashback', 'bonus', 'vale'];
    foreach ($entradas as $p) {
        if (str_contains($texto, $p)) {
            return TIPO_RECEITA;
        }
    }
    return TIPO_DESPESA;
}

/* ------------------------------------------------------------------ */
/* Uploads e arquivos                                                  */
/* ------------------------------------------------------------------ */

function extratos_dir(): string
{
    $usuarioId = (int) ($_SESSION['usuario_id'] ?? 0);
    return USUARIOS_DIR . DIRECTORY_SEPARATOR . $usuarioId . DIRECTORY_SEPARATOR . 'extratos';
}

function upload_dir(): string
{
    return extratos_dir() . DIRECTORY_SEPARATOR . date('Y-m');
}

function garantir_pasta(string $pasta): void
{
    if (!is_dir($pasta)) {
        @mkdir($pasta, 0700, true);
    }
}

function tamanho_legivel(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    }
    return $bytes . ' B';
}
