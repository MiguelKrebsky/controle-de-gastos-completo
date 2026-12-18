# Gastos

Sistema web de controle financeiro pessoal feito em **PHP + SQLite**, sem framework e sem dependência de banco externo. O projeto cobre lançamentos, contas, categorias, orçamentos, cartões de crédito com parcelamento, importação de extratos em PDF, relatórios, backup e administração de usuários.

Esta é a versão de portfólio do projeto. Dados reais, bancos SQLite, chaves de API e backups **não são versionados**.

Versão atual: **1.8.1**.

## Funcionalidades

- **Painel financeiro** com receitas, despesas, saldo acumulado, saldo anterior, média diária, previsão e gráficos.
- **Lançamentos** com filtros, edição, exclusão, ações em lote e categorização.
- **Contas** bancárias, carteiras e cartões, com saldo inicial.
- **Cartões de crédito** com fechamento, vencimento, limite, faturas automáticas e compras parceladas em até 48x.
- **Faturas pagas** com correção da conta/data do pagamento ou exclusão do pagamento e reabertura da fatura, sem perder as compras.
- **Novidades da versão** no topo, ao lado do tema claro/escuro, com o resumo das últimas atualizações e abertura automática no primeiro acesso após cada atualização.
- **Feedback com histórico**: o usuário acompanha suas mensagens, vê quando foram lidas e recebe a resposta do admin dentro do sistema, com aviso de resposta nova.
- **Ping anti-504** (`ping.php`) para monitor externo manter o PHP acordado no primeiro acesso.
- **Orçamentos mensais** por categoria e alerta de estouro.
- **Importação de extratos em PDF** do Santander e Mercado Pago, com prévia editável e detecção de duplicados.
- **Relatórios anuais** por mês, categoria e conta, com exportação CSV.
- **Multiusuário**: cada conta tem seu próprio banco SQLite e seus dados ficam isolados.
- **Autenticação** com senha via `password_hash` (mínimo de 10 caracteres para senhas novas), CSRF, regeneração de sessão, timeout de inatividade, limite de tentativas de login, verificação anti-robô própria (continha gerada no servidor, sem serviço externo) no cadastro, após falhas de login e sempre para o admin, e recuperação de senha por email.
- **Administração** de contas, bloqueio, encerramento de sessões e exclusão de usuários, sem acesso aos dados financeiros.
- **Backup e restauração** do banco da conta logada.
- **Tema claro/escuro** (com tema sazonal de Natal), interface responsiva, ícones SVG próprios, números tabulares nas tabelas e foco visível para navegação por teclado.

## Stack

- PHP 8+
- SQLite com PDO
- HTML, CSS e JavaScript sem framework
- Gráficos SVG gerados no servidor
- PDF.js para pré-visualização no navegador
- Poppler (`pdftotext`) para extração de texto dos extratos

## Arquitetura

O projeto usa um banco central de autenticação e um banco SQLite separado por usuário:

```text
dados/
  auth.db              autenticação, administração e feedback
  usuarios/
    1.db               dados financeiros do usuário 1
    2.db               dados financeiros do usuário 2
  segredos.php         hash do admin e chaves de email (não versionado)
```

O `config.php` concentra conexão, schema, migrações automáticas, sessão e helpers. Os módulos de domínio ficam em `lib/`:

- `lib/cartoes.php`: faturas, ciclos, parcelas e pagamentos.
- `lib/extrato.php`: leitura e normalização de PDFs.
- `lib/graficos.php`: gráficos SVG.
- `lib/icones.php`: ícones SVG.
- `lib/recuperacao.php`: códigos de recuperação de senha.
- `lib/email.php`: integração com Brevo/Resend.
- `lib/restauro.php`: validação e restauração de bancos.

## Estrutura do projeto

```text
*.php            telas e endpoints (painel, lançamentos, cartões, admin...)
lib/             módulos de domínio (cartões, extrato, gráficos, ícones, email, restauração)
js/              importação de PDF no navegador
assets/pdfjs/    PDF.js vendorizado
style.css        tema claro/escuro e layout responsivo
app.js           interações da interface
dados/           bancos e segredos em runtime (não versionado, só o exemplo)
```

## Como rodar localmente

### Requisitos

- PHP 8.1 ou superior com `pdo_sqlite`, `curl` e `mbstring`.
- Poppler com `pdftotext` para importar PDFs (opcional para as demais telas).

### Passos

```powershell
git clone https://github.com/MiguelKrebsky/controle-de-gastos-completo.git
cd SEU_REPOSITORIO

mkdir dados
copy dados\segredos.exemplo.php dados\segredos.php

# Gere o hash da senha do usuário admin
php -r "echo password_hash('uma-senha-forte', PASSWORD_DEFAULT), PHP_EOL;"
```

Antes do primeiro uso, configure o hash da senha do admin — ele nunca fica
no código. Gere o hash e cole em `admin_hash` dentro de `dados/segredos.php`
(o arquivo de exemplo já traz o campo), ou defina a variável de ambiente
`GASTOS_ADMIN_HASH`, que tem prioridade:

```powershell
$env:GASTOS_ADMIN_HASH = 'COLE_O_HASH_GERADO_AQUI'

php -S 127.0.0.1:8090 router.php
```

Abra `http://127.0.0.1:8090`.

Sem hash válido configurado, a conta admin não é criada nem promovida e o
login admin falha de forma segura; o restante do sistema funciona
normalmente. Trocar o hash configurado rotaciona a senha do admin; trocar a
senha pela tela do sistema também funciona e não é revertida pelo hash
configurado enquanto ele não mudar.

## Banco de dados

O schema é criado e migrado automaticamente na primeira inicialização. Cada usuário tem um banco isolado, o que reduz o risco de vazamento entre contas e simplifica backup e restauração.

Entre as tabelas principais estão:

- `usuarios`, `recuperacoes`, `feedback`
- `lancamentos`, `contas`, `categorias`, `orcamentos`
- `cartoes`, `faturas_cartao`, `compras_cartao`
- `configuracoes`

## Segurança

- Consultas com prepared statements.
- Senhas com `password_hash`/`password_verify`.
- Token CSRF em formulários.
- Sessão com cookie `HttpOnly`, `SameSite=Lax` e `Secure` quando em HTTPS.
- Regeneração de sessão após login.
- Separação de dados por usuário em bancos SQLite distintos.
- Arquivos de dados, bancos, logs e configuração bloqueados pelo `.htaccess`, com pastas criadas em 0700 e banco restaurado em 0600.
- Headers de segurança (CSP, `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy`, `Permissions-Policy` e HSTS em HTTPS).
- Logout via POST com CSRF e parâmetro de retorno do login validado contra páginas internas.
- Ações sensíveis (trocar email de recuperação, baixar/restaurar backup) exigem a senha atual; ações do admin sobre terceiros exigem a senha do admin e ficam registradas em auditoria.
- Restauração valida o schema e rejeita bancos com triggers, views ou objetos fora do esperado.
- Admin sem acesso aos lançamentos financeiros dos usuários.

## O que este projeto demonstra

- Organização de uma aplicação PHP sem framework.
- Modelagem relacional e migrações incrementais em SQLite.
- Isolamento multiusuário por banco.
- Regras de negócio não triviais para cartões, faturas e parcelamento.
- Integração com arquivos PDF e APIs externas.
- Preocupação com segurança, backup e recuperação de dados.
- Interface responsiva construída com HTML, CSS e JavaScript puros.

## Roadmap

- MFA/TOTP para a conta admin.
- Verificação do novo email por código ao trocar o email de recuperação.
- Mover a pasta de dados para fora da raiz web com caminho configurável.
- Cota de disco por usuário e expiração de PDFs de extrato.
- CSP estrita sem `unsafe-inline`, com scripts/estilos em arquivos com nonce.

## Licença

MIT. Veja [LICENSE](LICENSE).
