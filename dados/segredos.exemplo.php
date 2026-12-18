<?php
/**
 * Copie este arquivo para dados/segredos.php e preencha com valores reais.
 * dados/segredos.php NUNCA deve ser versionado nem compartilhado.
 *
 * Hash da senha do admin (obrigatório para o login admin numa instalação
 * nova; sem ele a conta admin não é criada):
 *   1. Gere o hash:
 *        php -r "echo password_hash('SUA-SENHA-FORTE', PASSWORD_DEFAULT), PHP_EOL;"
 *   2. Cole o resultado em 'admin_hash' abaixo
 *      (ou defina a variável de ambiente GASTOS_ADMIN_HASH, que tem
 *      prioridade sobre este arquivo).
 * Trocar o hash aqui rotaciona a senha do admin no próximo acesso.
 * Trocar a senha pela tela do sistema também vale e não é revertida
 * enquanto este hash continuar o mesmo.
 */
return [
    'admin_hash' => 'COLE_AQUI_O_HASH_GERADO',
    'email_provedor' => 'brevo',
    'brevo_api_key' => 'COLOQUE_SUA_CHAVE_BREVO_AQUI',
    'email_from' => 'Gastos <seu-email-verificado@gmail.com>',
];
