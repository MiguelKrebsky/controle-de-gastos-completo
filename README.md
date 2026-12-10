# Gastos

Sistema web de controle financeiro pessoal feito em **PHP + SQLite**, sem framework e sem dependência de banco externo. O projeto cobre lançamentos, contas, categorias, orçamentos, cartões de crédito com parcelamento, importação de extratos em PDF, relatórios, backup e administração de usuários.

Esta é a versão de portfólio do projeto. Dados reais, bancos SQLite, chaves de API e backups **não são versionados**.

Versão atual: **1.6.3**.

## Funcionalidades

- **Painel financeiro** com receitas, despesas, saldo acumulado, saldo anterior, média diária, previsão e gráficos.
- **Lançamentos** com filtros, edição, exclusão, ações em lote e categorização.
- **Contas** bancárias, carteiras e cartões, com saldo inicial.
- **Cartões de crédito** com fechamento, vencimento, limite, faturas automáticas e compras parceladas em até 48x.
- **Faturas pagas** com correção da conta/data do pagamento ou exclusão do pagamento e reabertura da fatura, sem perder as compras.
- **Novidades da versão** no topo, ao lado do tema claro/escuro, com o resumo das últimas atualizações e abertura automática no primeiro acesso após cada atualização.
- **Feedback no rodapé** em destaque para usuários logados, com aviso no primeiro acesso, envio sem pedir nome e leitura pelo painel admin.
- **Ping anti-504** (`ping.php`) para monitor externo manter o PHP acordado no primeiro acesso.
- **Orçamentos mensais** por categoria e alerta de estouro.
- **Importação de extratos em PDF** do Santander e Mercado Pago, com prévia editável e detecção de duplicados.
- **Relatórios anuais** por mês, categoria e conta, com exportação CSV.
- **Multiusuário**: cada conta tem seu próprio banco SQLite e seus dados ficam isolados.
- **Autenticação** com senha via `password_hash`, CSRF, regeneração de sessão e recuperação de senha por email.
- **Administração** de contas, bloqueio, encerramento de sessões e exclusão de usuários, sem acesso aos dados financeiros.
- **Backup e restauração** do banco da conta logada.
- **Tema claro/escuro** e interface responsiva.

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
  segredos.php         chaves de email (não versionado)
```

O `config.php` concentra conexão, schema, migrações automáticas, sessão e helpers. Os módulos de domínio ficam em `lib/`:

- `lib/cartoes.php`: faturas, ciclos, parcelas e pagamentos.
- `lib/extrato.php`: leitura e normalização de PDFs.
- `lib/graficos.php`: gráficos SVG.
- `lib/icones.php`: ícones SVG.
- `lib/recuperacao.php`: códigos de recuperação de senha.
- `lib/email.php`: integração com Brevo/Resend.
- `lib/restauro.php`: validação e restauração de bancos.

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

Defina o hash e, se necessário, o caminho do Poppler:

```powershell
$env:GASTOS_ADMIN_HASH = '$2y$10$...'
$env:GASTOS_PDFTOTEXT = 'C:\caminho\para\pdftotext.exe'

php -S 127.0.0.1:8090 router.php
```

Abra `http://127.0.0.1:8090`.

O usuário admin é opcional. Sem `GASTOS_ADMIN_HASH`, o app não cria nem altera a conta administrativa. O usuário padrão pode ser alterado com `GASTOS_ADMIN_USUARIO`.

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
- Arquivos de dados, bancos, logs e configuração bloqueados pelo `.htaccess`.
- Admin sem acesso aos lançamentos financeiros dos usuários.

## O que este projeto demonstra

- Organização de uma aplicação PHP sem framework.
- Modelagem relacional e migrações incrementais em SQLite.
- Isolamento multiusuário por banco.
- Regras de negócio não triviais para cartões, faturas e parcelamento.
- Integração com arquivos PDF e APIs externas.
- Preocupação com segurança, backup e recuperação de dados.
- Interface responsiva construída com HTML, CSS e JavaScript puros.

## Licença

MIT. Veja [LICENSE](LICENSE).
