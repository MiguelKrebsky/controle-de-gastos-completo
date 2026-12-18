<?php

function recuperacao_preparar(): void
{
    garantir_auth_schema(auth_db());
}

function usuario_por_email(string $email): ?array
{
    recuperacao_preparar();
    $email = strtolower(trim($email));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }
    $stmt = auth_db()->prepare('sELECT * FROM usuarios WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $registro = $stmt->fetch();
    return $registro ?: null;
}

function recuperacao_tentativas_ip(string $ip): int
{
    recuperacao_preparar();
    $desde = date('Y-m-d H:i:s', time() - 15 * 60);
    $stmt = auth_db()->prepare('sELECT COUNT(*) FROM recuperacoes WHERE ip = ? AND criado_em >= ?');
    $stmt->execute([substr($ip, 0, 45), $desde]);
    return (int) $stmt->fetchColumn();
}

function recuperacao_tentativas_usuario(int $usuarioId): int
{
    recuperacao_preparar();
    $desde = date('Y-m-d H:i:s', time() - 60 * 60);
    $stmt = auth_db()->prepare('SELECT COUNT(*) FROM recuperacoes WHERE usuario_id = ? AND criado_em >= ?');
    $stmt->execute([$usuarioId, $desde]);
    return (int) $stmt->fetchColumn();
}

function recuperacao_criar(int $usuarioId, string $ip): string
{
    recuperacao_preparar();
    $auth = auth_db();
    $agora = date('Y-m-d H:i:s');

    $auth->prepare('UPDATE recuperacoes SET usado_em = ? WHERE usuario_id = ? AND usado_em IS NULL')
        ->execute([$agora, $usuarioId]);

    $codigo = (string) random_int(100000, 999999);
    $stmt = $auth->prepare('INSERT INTO recuperacoes (usuario_id, codigo_hash, expira_em, tentativas, criado_em, ip) VALUES (?, ?, ?, 0, ?, ?)');
    $stmt->execute([
        $usuarioId,
        password_hash($codigo, PASSWORD_DEFAULT),
        date('Y-m-d H:i:s', time() + 10 * 60),
        $agora,
        substr($ip, 0, 45),
    ]);

    return $codigo;
}

function recuperacao_verificar(int $usuarioId, string $codigo): bool
{
    recuperacao_preparar();
    $auth = auth_db();
    $stmt = $auth->prepare('sELECT * FROM recuperacoes WHERE usuario_id = ? AND usado_em IS NULL ORDER BY id DESC LIMIT 1');
    $stmt->execute([$usuarioId]);
    $registro = $stmt->fetch();
    if (!$registro) {
        return false;
    }

    $agora = date('Y-m-d H:i:s');
    if (strtotime((string) $registro['expira_em']) <= time()) {
        $auth->prepare('UPDATE recuperacoes SET usado_em = ? WHERE id = ?')->execute([$agora, $registro['id']]);
        return false;
    }
    if ((int) $registro['tentativas'] >= 5) {
        return false;
    }
    if (!password_verify($codigo, (string) $registro['codigo_hash'])) {
        $auth->prepare('UPDATE recuperacoes SET tentativas = tentativas + 1 WHERE id = ?')->execute([$registro['id']]);
        return false;
    }

    $auth->prepare('UPDATE recuperacoes SET usado_em = ? WHERE id = ?')->execute([$agora, $registro['id']]);
    return true;
}

function recuperacao_redefinir(int $usuarioId, string $senha): void
{
    recuperacao_preparar();
    $auth = auth_db();
    $stmt = $auth->prepare('sELECT credencial_versao FROM usuarios WHERE id = ?');
    $stmt->execute([$usuarioId]);
    $versao = (int) $stmt->fetchColumn() + 1;

    $stmt = $auth->prepare('UPDATE usuarios SET senha_hash = ?, credencial_versao = ? WHERE id = ?');
    $stmt->execute([password_hash($senha, PASSWORD_DEFAULT), $versao, $usuarioId]);

    $auth->prepare('UPDATE recuperacoes SET usado_em = ? WHERE usuario_id = ? AND usado_em IS NULL')
        ->execute([date('Y-m-d H:i:s'), $usuarioId]);
}

function recuperacao_limpar(): void
{
    recuperacao_preparar();
    $limite = date('Y-m-d H:i:s', time() - 24 * 60 * 60);
    auth_db()->prepare('DELETE FROM recuperacoes WHERE criado_em < ?')->execute([$limite]);
}
