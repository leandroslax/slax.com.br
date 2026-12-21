# Deploy do Portal SLAX na Hostinger

Este pacote é **PHP + MySQL/MariaDB puro**. Ele não usa Docker, Node.js, Composer ou build step. É o mesmo código que roda na Hostinger; o Docker foi usado apenas como banco de testes local durante o desenvolvimento.

## O que vem no pacote

```
public_html/
├── index.html, styles.css, script.js, contact.php
├── favicon-slax.png, og-slax.jpg
├── logo-slax-wordmark.png/.webp
├── logo-slax-wordmark-light.png/.webp
├── robots.txt, sitemap.xml
└── portal/
    ├── login.php, setup.php, dashboard.php, tickets.php, ticket.php
    ├── new-ticket.php, search.php, chat.php, ...
    ├── admin/ (visão geral, chamados, clientes, SLAs, projetos, agenda, relatórios, conhecimento)
    ├── inc/ (config.example.php, layout.php, helpers, auth, db, mailer, ...)
    ├── portal.css, portal-v2.css, portal.js, portal-v2.js
    ├── uploads/.htaccess
    └── sql/
        ├── schema.sql
        └── migrations/
            ├── 20260502_add_knowledge.sql
            └── 20261112_portal_v2.sql
```

**Importante:** o arquivo `portal/inc/config.php` **não** está no pacote. Ele contém as credenciais reais da Hostinger e deve ser preservado no servidor. Se você estiver instalando em uma pasta nova, copie `portal/inc/config.example.php` para `portal/inc/config.php` e preencha os dados.

## Requisitos da Hostinger

- PHP **8.2 ou 8.3** (o código exige 8.1+ por causa de `never`/`mixed`).
- Extensões: `pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `json` e, se for usar o ingest de e-mail, `imap`.
- Banco MySQL/MariaDB (a Hostinger usa MariaDB; os SQLs são compatíveis).
- HTTPS ativo (já deve estar no domínio).

## Antes de começar

1. Faça **backup dos arquivos** atuais (`public_html` ou a pasta do site).
2. Faça **backup do banco** pelo phpMyAdmin (Exportar).
3. Tenha em mãos o `portal/inc/config.php` atual — ele não será sobrescrito.

## Passo a passo — portal que já está na Hostinger

1. **Envie o conteúdo do pacote** para `public_html` (ou para a pasta do domínio), mesclando com os arquivos existentes. Pode subir o ZIP e extrair pelo File Manager.
2. **Não substitua** `portal/inc/config.php` e **não apague** `portal/uploads/`.
3. No phpMyAdmin, selecione o banco do portal e importe, nesta ordem:
   1. `portal/sql/migrations/20260502_add_knowledge.sql` — garante as tabelas de conhecimento; é idempotente e seguro se já existirem.
   2. `portal/sql/migrations/20261112_portal_v2.sql` — tags, respostas rápidas, atividades, CSAT e papéis.
4. Abra `https://slax.com.br/portal/install-check.php` e confirme:
   - conexão com o banco OK;
   - tabelas principais OK.
5. Abra `https://slax.com.br/portal/setup.php` e crie o **primeiro administrador**. Ele é criado automaticamente como **CEO**, com visão de toda a operação.
6. Entre em `https://slax.com.br/portal/login.php` e valide:
   - visão geral;
   - fila de chamados;
   - abrir um chamado de teste;
   - respostas rápidas, tags, CSAT e notificações.
7. Depois de validar, **remova ou proteja** o `portal/install-check.php`. O link de setup some da tela de login quando existir um admin; o arquivo `setup.php` também passa a redirecionar.

### Se o banco já tem as migrações antigas

Rode **somente** a `20261112_portal_v2.sql`. Ela é idempotente e cobre:
- perfil do usuário (cargo/telefone);
- papéis (`role`) e categorias de equipe, caso ainda não existam;
- tags e vínculo chamado↔tag;
- respostas rápidas;
- trilha de atividade;
- CSAT (`csat_score`, `csat_comment`, `csat_at`);
- índices de performance.

## Instalação nova (banco vazio)

No phpMyAdmin, na ordem:

1. `portal/sql/schema.sql`
2. `portal/sql/migrations/20260502_add_knowledge.sql`
3. `portal/sql/migrations/20261112_portal_v2.sql`

Depois abra `/portal/setup.php` e crie o primeiro admin. O schema base já inclui chamados, comentários, anexos, chat, horas e aprovação de encerramento.

## Configuração

O pacote traz `portal/inc/config.example.php`. Em uma instalação nova:

```bash
cp portal/inc/config.example.php portal/inc/config.php
```

Preencha:

- `db.name`, `db.user`, `db.pass` — dados do MySQL da Hostinger;
- `app.knowledge_secret` e `app.cron_token` — chaves longas e aleatórias;
- `inbound_email` — somente se for usar o ingest de e-mail (IMAP).

As credenciais também podem vir de variáveis de ambiente (`SLAX_DB_HOST`, `SLAX_DB_PORT`, `SLAX_DB_NAME`, `SLAX_DB_USER`, `SLAX_DB_PASS`), o que é o formato recomendado.

## Permissões

- Pastas: `755`
- Arquivos: `644`
- `portal/uploads/`: `755` (o PHP precisa gravar anexos)
- `portal/inc/config.php`: `644` (ou `600`, se a Hostinger permitir)

## Segurança

- **Não versionar** `portal/inc/config.php`: ele tem banco e IMAP em texto puro.
- Depois do deploy, rotacione a senha do banco e do e-mail se o arquivo já tiver circulado.
- Remova/proteja `portal/install-check.php` após a validação.
- Confirme que os arquivos `.htaccess` de `portal/inc/`, `portal/sql/` e `portal/uploads/` foram enviados; eles bloqueiam acesso direto a configuração, SQL e uploads.
- Crie o primeiro admin imediatamente: enquanto não existir admin, `/portal/setup.php` fica acessível.
- O portal já usa CSRF, `password_hash`, sessão e escopo por papel; mantenha o HTTPS e backups periódicos.

## Testes rápidos

- `/portal/login.php` — login admin e cliente.
- `/portal/admin/index.php` — KPIs, fila e gráficos.
- `/portal/admin/tickets.php` — filtros, ações em massa e Kanban.
- `/portal/admin/ticket.php?id=...` — timeline, notas internas, tags, respostas rápidas, CSAT.
- `/portal/tickets.php` — visão do cliente.
- `/portal/search.php?q=SQL` — busca global.
- Em celular: sidebar, cards de chamado, detalhe em coluna única e composer.

## Problemas comuns

| Sintoma | Causa provável | Solução |
|---|---|---|
| Tela “Configuração pendente” | `portal/inc/config.php` ausente/incompleto | Preserve o config da Hostinger ou copie o exemplo e preencha |
| Erro 500 ao abrir o portal | PHP abaixo de 8.1 ou extensão `pdo_mysql` desativada | Selecione PHP 8.2/8.3 no hPanel e ative as extensões |
| Tags/respostas/CSAT não aparecem | Migration v2 não rodou | Importe `20261112_portal_v2.sql` no phpMyAdmin |
| Upload de anexo falha | Permissão em `portal/uploads` | Ajuste para `755` e o proprietário correto |
| E-mail não chega | `mail()` ou SMTP da Hostinger | Valide o e-mail `contato@slax.com.br` e o limite de envio |
| Kanban sem a coluna Fechados | Kanban mostra só fila ativa | Use a visão em lista com a aba “Fechados” |

## Rollback

1. Restaure os arquivos do backup.
2. Restaure o banco pelo dump do phpMyAdmin.

A migration v2 é aditiva; ela não remove dados existentes. Ainda assim, faça o backup antes.

## Versão

- Pacote: `2026-11-12`
- Assets com cache-busting `?v=20261112b`
- Migração: `20261112_portal_v2.sql`
