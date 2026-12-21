# SLAX — Site institucional e Portal de Atendimento

Repositório privado do site institucional da Slax e do portal de chamados/atendimento.

- Produção: `https://slax.com.br`
- Staging para validação de novas versões: `https://files.slax.com.br`
- Portal: `https://slax.com.br/portal`
- Repositório: `https://github.com/leandroslax/slax.com.br`

O projeto é **PHP + MySQL/MariaDB puro**, sem Docker, Node.js, Composer ou build step. O guia detalhado de deploy na Hostinger está em [README-DEPLOY.md](README-DEPLOY.md).

## Visão geral

O repositório reúne:

- **Site institucional:** homepage, serviços, formulário de contato, SEO e assets da marca.
- **Portal:** login de clientes e equipe, gestão de chamados, chat, conhecimento, SLA, projetos, agenda, relatórios e administração.
- **Ingestão opcional de e-mail:** leitura de uma caixa IMAP para criar/responder chamados.
- **Assets auxiliares:** logos, imagens de campanha/assinatura e materiais em `logos/` e `new/`.

## Stack

- HTML5, CSS3 e JavaScript vanilla no site.
- PHP 8.1+ (recomendado PHP 8.2/8.3) no portal e no formulário de contato.
- MySQL/MariaDB via PDO.
- Extensões PHP: `pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `json` e, se a ingestão de e-mail for usada, `imap`.
- Envio de e-mail pelo `mail()` do PHP; ingestão opcional via IMAP.
- Sem Docker, Node.js, Composer ou etapa de build em produção.

## Estrutura

```text
.
├── index.html, styles.css, script.js
├── contact.php
├── sitemap.xml, robots.txt
├── README-DEPLOY.md
├── logos/
├── new/
└── portal/
    ├── login.php, setup.php, dashboard.php
    ├── tickets.php, ticket.php, new-ticket.php
    ├── search.php, chat.php, logout.php
    ├── portal.css, portal-v2.css, portal.js, portal-v2.js
    ├── admin/
    │   ├── index.php, tickets.php, ticket.php, new-ticket.php
    │   ├── clients.php, projects.php, project.php
    │   ├── slas.php, agenda.php, reports.php
    │   ├── time-report.php, chat.php, conhecimento.php
    ├── inc/
    │   ├── config.example.php
    │   ├── bootstrap.php, db.php, auth.php, closure.php
    │   ├── mailer.php, email_ingest.php, chat.php
    │   ├── helpers.php, layout.php, portal_v2.php, time.php
    │   └── .htaccess
    ├── uploads/          # dados de runtime, não versionados
    └── sql/
        ├── schema.sql
        └── migrations/
            ├── 20260502_add_knowledge.sql
            └── 20261112_portal_v2.sql
```

## Portal: recursos

- **Clientes:** visão dos próprios chamados, abertura de ticket, anexos, conversa e acompanhamento.
- **Equipe/Admin:** fila de chamados, Kanban/lista, filtros, ações em massa, notas internas, tags, respostas rápidas, atribuição, SLA, projetos, agenda e relatórios.
- **Conhecimento:** base de artigos e busca global.
- **Chat:** conversas vinculadas ao atendimento, com anexos.
- **Portal v2:** papéis, categorias de equipe, perfil do usuário, CSAT, trilha de atividade e índices de performance.
- **E-mail:** ingestão opcional via IMAP; envio de notificações pelo `mail()`.
- **Segurança do portal:** sessão, escopo por papel, `password_hash`, CSRF nas telas do portal e proteção de `inc/`, `sql/` e `uploads/` via `.htaccess`.

## Configuração

O arquivo `portal/inc/config.php` **não é versionado** e contém as credenciais reais do banco/IMAP. Para uma instalação nova:

```bash
cp portal/inc/config.example.php portal/inc/config.php
```

Preencha:

- `db.host`, `db.name`, `db.user`, `db.pass` — dados do MySQL/MariaDB;
- `app.knowledge_secret` e `app.cron_token` — chaves longas e aleatórias;
- `inbound_email` — somente se a ingestão IMAP for usada.

As credenciais de banco também podem vir das variáveis de ambiente `SLAX_DB_HOST`, `SLAX_DB_PORT`, `SLAX_DB_NAME`, `SLAX_DB_USER` e `SLAX_DB_PASS`.

## Banco de dados

Instalação nova, na ordem:

1. `portal/sql/schema.sql`
2. `portal/sql/migrations/20260502_add_knowledge.sql`
3. `portal/sql/migrations/20261112_portal_v2.sql`

Depois abra `/portal/setup.php` para criar o primeiro administrador (CEO). Em instalação existente, importe somente as migrações necessárias e mantenha `portal/inc/config.php` e `portal/uploads/` do servidor.

## Rodar localmente

Com PHP e MySQL/MariaDB configurados:

```bash
cp portal/inc/config.example.php portal/inc/config.php
# preencha o config e importe os SQLs
php -S 127.0.0.1:8000
```

Acesse `http://127.0.0.1:8000/` e `http://127.0.0.1:8000/portal/`.

## Deploy

A produção fica na Hostinger, em `public_html` (PHP 8.2/8.3 + MariaDB), seguindo [README-DEPLOY.md](README-DEPLOY.md). Resumo:

- faça backup dos arquivos e do banco;
- envie o pacote mesclando com os arquivos existentes;
- preserve `portal/inc/config.php` e `portal/uploads/`;
- importe as migrações pendentes;
- valide `/portal/install-check.php`, crie/valide o admin, teste chamados e anexos;
- proteja/remova `install-check.php` após a validação.

O ambiente `https://files.slax.com.br` é usado para validar novas versões antes da migração para o domínio principal. Alterações de DNS, vhost e SSL de produção devem ser feitas com aprovação e backup próprios.

## Segurança

- Repositório **privado**; todos os direitos reservados.
- **Não commitar** `portal/inc/config.php`, credenciais reais, anexos de clientes ou dados de produção.
- O `.gitignore` exclui `portal/inc/config.php` e o conteúdo de `portal/uploads/` (preservando o `.htaccess`).
- Mantenha HTTPS, backups, permissões `755` em pastas e `644` em arquivos (uploads: `755`).
- Proteja `portal/install-check.php` após a instalação e remova-o quando não for mais necessário.
- Os `.htaccess` de `portal/inc/`, `portal/sql/` e `portal/uploads/` bloqueiam acesso direto a configuração, SQL e arquivos enviados.
- Se um segredo já tiver circulado fora do servidor, rotacione-o.

## Pendências conhecidas

- `contact.php`: o formulário público de contato ainda não tem proteção CSRF (achado CWE-352 no relatório de pentest do site). A correção deve adicionar token CSRF e validação de `Origin`/`Referer`, preservando o fluxo visual/atendimento.
- Migração da versão validada em `files.slax.com.br` para o domínio principal — somente após aprovação.
- Ingestão IMAP depende de extensão `imap` e credenciais de caixa habilitadas.

## Licença

Projeto privado e proprietário da SLAX. Todos os direitos reservados.
