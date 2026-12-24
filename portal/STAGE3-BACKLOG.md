# Etapa 3 · homologação publicada e PDF entregue · 24/12/2026

Código funcional revisado: c442983368cb94f80692e6e21e1af1b5785fb04c, base c6eeedaebb4920e94817c53533717d06b5769094, branch homolog/portal-stage1. HEAD posterior contém somente este handoff. Consulte git rev-parse HEAD para SHA final. Um executor; CLI remoto encerrado, nenhum segundo trabalho em tmux. Não iniciar etapa nova automaticamente.

Prévia exclusiva: https://files.slax.com.br/portal/. Relatório CEO: https://files.slax.com.br/portal/admin/reports.php?reference=1&source=demo. Basic Auth e login existentes preservados, sem rotação. Segredos ficam apenas nos arquivos privados já existentes, nunca no Git. Produção, raiz files e site institucional intocados. Fora do bloco proxy /portal/, vhost comparado com backup e idêntico.

Publicado no runtime slax-portal-stage1. Source readonly /home/ubuntu/slax-portal-stage3-review/source/portal, cópia administrada /home/ubuntu/slax-portal-stage1/source, Mac /private/tmp/slax-portal-stage1. Candidate original /home/slax-codex/portal-stage3 e backups preservados. O source stage2-review continua intacto c6eeeda para rollback. Runtime privado PHP/MariaDB/GreenMail isolado sem egress. Serviço PDF usuário 65534, readonly, cap_drop ALL, no-new-privileges, 256MiB/1CPU/64PIDs, sem portas/DB/SMTP. Somente nginx encaminha rotas permitidas e autenticadas do portal. mail()=/bin/false. Não instalar cron/SMTP externo.

PASS de revisão: lint integral PHP; 962 políticas; 74 autorização MariaDB; 3 migrações de anexos; 669 HTTP (A/B, seis perfis, sessão revogada, relatórios/PDF, CSRF, notas, downloads, busca, ciclo, concorrência); 23 SMTP/IMAP GreenMail; PHP calendário/DST/pausas/percentis/CSV/histórico; MariaDB seed 72/0, políticas/snapshot e EXPLAIN; outbox isolada/retry terminal/alteração de configuração; dois processos mensais simultâneos = um job; PDF recebido no GreenMail com SHA igual; 8 rotas/SQLite, 4 SQLite/seed; JS/chat; JPEG/PNG/GIF/WebP e nome legado longo. Estes números não representam cobertura total. Comandos no checkpoint abaixo e logs privados runtime/regression.

HTTPS REAL do Mac, sem Host/resolver override: /portal/ sem Basic 401; inc/config.php, inc/metrics.php, ops/pdf-render.py, tests/stage3-db.php, sql/schema.sql, uploads/test.png, setup.php, install-check.php e .env 404; relatório/PDF sem sessão redireciona ao login; oito perfis entraram e abriram painel/relatório HTTP200; A/B sem interseção e sem técnico no payload do cliente. CEO JSON/PDF e tela reconciliados. Chrome real: login CEO, Indicadores, referência, drilldown DE30260A-0000; desktop e 390x844, scrollWidth=390. Campos/filtros/exportações visíveis e sem overflow horizontal. Confirmação do evento automático de download do Chrome NÃO VALIDADA por travamento da ferramenta; o mesmo endpoint real format=pdf foi baixado/autenticado HTTP200 e validado como application/pdf.

Seed HML 72 novos, segundo seed 0, sem apagar fixtures antigas. Outubro/novembro/dezembro: 24 cada; 36 por cliente. Estado atual após autoaprovações existentes: 12 abertos, 24 em andamento, 12 aguardando e 24 fechados. Referência fixa 01–24/12 às 10h São Paulo preserva estado histórico: backlog 32→48; 24 aberturas, 12 resoluções, 8 fechamentos, 4 reaberturas, 10h, 24 vencidos, 12 pausados; resposta 15/20=75%, resolução 6/12=50%. Sem satisfação/uptime inventados. Histórico de fixtures antigas sem snapshot é explicitamente parcial, não reconstruído.

PDF REAL baixado da HML: /private/tmp/SLAX-ServiceDesk-Relatorio-Homologacao.pdf, modo0600, 104528 bytes, SHA256 3f02ec95e2d2e9a8914fb34a4b82c128fb29424868c6b7eb4051a2be8e5f5fdd. Dez páginas A4 revisadas visualmente, tabelas/gráfico/cabeçalhos/rodapés sem corte. Cópia EC2 privada em /home/ubuntu/slax-portal-stage1/runtime/SLAX-ServiceDesk-Relatorio-Homologacao.pdf (0600). Somente Dot deve enviar UMA vez a leandrolps@gmail.com pelo canal conectado; este executor não enviou e-mail externo. O PDF não está no Git nem em URL pública.

Mensal: mecanismo de competência civil anterior, default dia1 às08 São Paulo, destinatários explícitos .test, assinatura de prévia/ativação local, idempotência por tenant/mês/versão/destinos, BLOB PDF congelado, 3 tentativas e auditoria. Ensaios só coletor e GreenMail. HML final monthly_config=0, monthly_outbox=0; nenhuma ativação, envio externo ou cron. Integração com scheduler/SMTP produtivo e deduplicação após aceite remoto/crash permanecem PENDÊNCIA DE PRODUÇÃO e exigem autorização. Não há garantia exactly-once externa.

Backup /var/backups/slax-portal-stage1/stage3-release-20261224T152547Z contém dump sintético, uploads, compose, vhost, código anterior e rollback.py privado. Restauração do dump testada em banco separado slax_stage3_rollback_probe no MariaDB descartável de regressão; migration repetida duas vezes preservou 8 usuários/3 tickets/1 comentário/0 anexos/0 horas do backup. Script rollback compilado; nginx -t PASS, reload seguro executado. Não foi provocado rollback da prévia ativa; NÃO VALIDADO o exercício de falha/reload real com tráfego ou rollback produtivo. Para voltar, operador revisa script e novas escritas; rollback de código mantém tabelas aditivas, não restaura dump automaticamente. Source anterior permanece intacto.

Pendências explícitas de produção: contratos/SLA reais, turno noturno ou múltiplos turnos, volume/carga representativa e retenção/paginação, privilégios SQL garantindo imutabilidade fora da aplicação, recuperação de crash pós-aceite SMTP, agendador e transporte real. Não promover a slax.com.br sem aprovação expressa. Revogar/rotacionar contas de teste ao concluir a revisão conforme orientação de Leandro, não agora.

Próxima ação: Leandro validar Indicadores → Referência DEMO → filtros → chamado → Baixar PDF e visão cliente. Dot enviar somente o PDF acima ao destinatário autorizado. Harness futuro deve começar deste checkout/HEAD e backlog, preservar o candidato antigo e não repetir implementação nem iniciar executor concorrente. Não existe nova etapa autorizada por este handoff.

---
## Histórico de checkpoints anteriores (não representa o estado atual)

# Etapa 3 · checkpoint do revisor · 24/12/2026

Base c6eeedaebb4920e94817c53533717d06b5769094; branch homolog/portal-stage1. Executor CLI encerrou; somente revisor ativo. Escopo Git exclusivo portal/. Produção e site institucional intocados.

Revisão PHP/MariaDB executada em /home/ubuntu/slax-portal-stage3-review/source, runtime e regression separados da prévia ativa, redes Docker internal, sem portas ou egress, mail()=/bin/false. O candidato original permanece em /home/slax-codex/portal-stage3 e backups privados.

PASS: lint PHP integral; 962 política; 74 autorização MariaDB; 3 migração de anexos; 669 HTTP incluindo A/B, seis perfis, sessão revogada, PDFs autenticados, CSRF, ciclo completo e concorrência de criação/chat/aprovação; 23 SMTP/IMAP GreenMail; testes PHP de calendário/DST/pausas/percentis/CSV/DEMO/histórico ausente; MariaDB seed 72/0, precedência/snapshot, EXPLAIN e outbox/retries/isolamento; duas filas mensais simultâneas resultam em um job e PDF recebido em GreenMail com hash idêntico; 8 SQLite/rotas e 4 SQLite/seed; JS syntax/chat; JPEG/PNG/GIF/WebP e nome legado longo preservados. Log privado regression/regression.log. Testes não são garantia de cobertura total.

Correções do revisor: estado final do seed, data padrão primeiro dia, PDF real em serviço interno ReportLab 4.4.10 sem acesso ao DB, download autenticado format=pdf, PDF congelado na outbox e suporte a relatórios vazios, escala de gráficos/paginação, trilha transacional service_policy_audit antes/depois e teste HTTP, agregação por técnico/fila apenas interna. Uploads continuam imagens JPEG/PNG/GIF/WebP e TXT UTF-8; PDF/Office de usuário não foram adicionados.

Seed persistente apenas no runtime de revisão: 72 DEMO, repetição 0, outubro/novembro/dezembro 24 cada; referência 01–24/12 às 10h São Paulo: backlog 32→48, 24 aberturas, 12 resoluções, 8 fechamentos, 4 reaberturas, 10 h, 24 vencidos e 12 pausados; resposta 15/20=75%, resolução 6/12=50%. Somente metas sintéticas; sem uptime ou satisfação inventados.

Backup pré-publicação privado: /var/backups/slax-portal-stage1/stage3-release-20261224T152547Z (dump DB sintético, uploads, código c6eeeda, compose, vhost, rollback.py). Rollback de código preserva tabelas aditivas e dados; reconciliar novas escritas antes de restaurar dump. Nunca restaurar sobre mudanças novas automaticamente.

PENDENTE NESTE CHECKPOINT: publicar/testar UI e HTTPS reais com gate preservado, seed no banco HML, gerar PDF final da HML e revisar todas páginas, sincronizar SHA final GitHub/Mac. A prévia pública ainda está na etapa 2. Atualização posterior substituirá este estado.

Mensal: competência anterior completa, padrão dia 1 às 08h America/Sao_Paulo; configuração explícita por tenant e destinatário .test, prévia + assinatura exigidas antes da fila local. Outbox durável/idempotente, 3 tentativas e auditoria; SMTP real e cron NÃO instalados/ativados. Testes usam coletor e GreenMail interno. Preparação de produção, contratos, turnos noturnos/múltiplos, volume representativo, imutabilidade contra SQL privilegiado, retenção e recuperação após aceite SMTP/crash NÃO VALIDADOS. Não promover para produção.


---

# SLAX Service Desk · etapa 3 · candidato de 24/12/2026

Base limpa c6eeedaebb4920e94817c53533717d06b5769094, homolog/portal-stage1. Somente portal/. Um executor. Sem commit porque .git está somente leitura. Transferir arquivos novos junto com o diff. A prévia permanece na etapa 2.

## Auditoria e decisões

|Base e risco|Evidência no candidato|Aceite do revisor|
|---|---|---|
|admin/reports.php:10–40 confundia fechamento com resolução, admitia updated_at e misturava pendentes no denominador. meu-relatorio.php:23–45 e dashboard.php:14–36 comparavam closed_at com prazo técnico.|inc/metrics.php:5–83,85–240, inc/report.php:5–149, admin/reports.php:6–18, meu-relatorio.php:6–21, admin/index.php:6–11,170 e dashboard.php:12–13,103. Uma leitura transacional em três consultas e um cálculo para tela filtrada, JSON, CSV e impressão. Blocos operacionais atuais separados, tempo até fechamento rotulado. Gráficos locais em inc/report.php:151–180.|P0 · comparar os quatro formatos com os mesmos parâmetros e corte. Verificar UTF-8, fórmulas, acesso anônimo, A/B, seis papéis, equipe vazia, filtros e troca de atribuição. Confirmar que impressão e HTML não fazem requisições.|
|inc/db.php:148–164 buscava prioridade global e até outra prioridade. admin/ticket.php:103–138 recalculava em cada edição.|inc/service.php:17–113 e admin/slas.php:8–94,124–136. Política ativa do cliente prevalece, depois escolha compatível, padrão e menor ID da mesma prioridade. Sem linha válida disponível por ausência de cadastro, metas sintéticas resposta/resolução P1 critical 1/4, P2 high 2/8, P3 normal 4/16, P4 low 8/32 horas. Políticas ativas do schema conservam valores próprios. Seg–sex 09–18 São Paulo sem feriado implícito. new-ticket.php:56–83, admin/new-ticket.php:74–108 e inc/email_ingest.php:579–605 gravam uma única cópia por ticket dentro da transação.|P0 · alterar política, prioridade e calendário após abertura nos três canais e comparar JSON e prazos originais byte a byte. Imutabilidade na aplicação por INSERT único e ausência de UPDATE. Validar permissões de banco contra edição direta.|
|Ausência de histórico estruturado e pausas.|inc/service.php:115–161, admin/ticket.php:135–155,233, admin/tickets.php:94–124, inc/requests.php:76, chat-api.php:109, inc/closure.php:142–143,172,207,248, ticket.php:130, inc/email_ingest.php:545–546. Espera exige motivo, inclusive em lote. Resposta do cliente retoma atendimento. Escalação registra destino e motivo internos. Recorrência requer código anterior autorizado do mesmo dono. Reabertura não reinicia SLA. tickets.sla_due_at é projeção operacional de resolução. Snapshot e eventos preservados.|P0 · testar mudanças simultâneas, aprovação, rejeição, expiração, email, espera após atraso, pausa cruzando feriado e mudança de horário. Conferir motivo interno ausente no payload do cliente. Validar regra comercial de proposta pública como resposta humana.|
|Sem agendamento seguro ou base reproduzível.|inc/demo.php:5–104, ops/stage3.php:3–29, inc/monthly.php:6–96, sql/migrations/20261224_stage3.sql:1–72. Sem transporte de rede. Fila desativada até prévia e ativação local explícita.|P0 · repetir seed, testar colisão, rollback, concorrência na chave da fila, destinatário alterado, arquivo por cliente, falha terminal e recuperação. Sem habilitar entrega real.|

Tenant corresponde a users.id de cliente. CEO e papéis globais mantêm a política anterior. Gerente e coordenação conservam equipe ou atribuição. Analista conserva a própria atribuição ou fila livre da equipe. A consulta usa inc/auth.php:133–165. Cliente não filtra outros donos ou técnicos. Estado é reconstruído no corte e demais dimensões usam o cadastro atual. Fila free ou assigned representa atribuição. Categorias continuam a definir equipe. Máximo 366 dias, fim inclusivo limitado ao relógio. Semana ISO. Aberturas usam created_at. Fluxo conta transições e saldo mede diferença de filas ativas, excluindo resolvidos e fechados. Idade desde abertura em dias corridos. Horas lançadas por término de entrada com duração registrada. Permanência por intervalos observados no período em segundos no JSON.

Primeira resposta pública interna, inclusive chat e proposta de encerramento, exclui notas e sistema. Primeira resolução é envio para validação. Cada denominador contém somente o primeiro marco ocorrido no período com snapshot e abertura documentados. Atraso prevalece sobre vencimento em até duas horas corridas. Espera suspende só resolução e não resgata prazo já perdido. TMR e MTTR em horas úteis e corridas, P90 e P95 por posto superior com mínimos de 10 e 20. N/D por ausência de amostra. Sem uptime derivado, sem inferir recorrência por título ou criar satisfação. CSAT operacional existente usa apenas notas reais registradas. Histórico parcial quantificado em unknown. Contagens históricas são observações parciais quando houver lacunas. Não tratar zero observado como prova de ausência.

## Validação neste checkout

PASS em python3 -B tests/route_scope.py (8 testes incluindo execução das três consultas com escopos substituídos), python3 -B tests/stage3_offline.py (4 testes de backfill repetido, INSERT e colisão, precedência e aritmética independente), node --check portal.js, node tests/chat-ui.js e git diff --check. SQLite em memória não executa PHP nem comprova o DDL MariaDB.

**NOT VALIDATED** para lint e execução PHP, MariaDB, migrations e planos reais, concorrência, HTTP, GreenMail, anexos mensais no coletor de teste, geração e inspeção visual de PDF, navegador, proxy e HTTPS. Sem acesso à rede, seed persistente, correio, instalação ou operação privilegiada. Resultados anteriores não se transferem ao candidato.

## P0 · sequência no runtime descartável do revisor

1. Preservar cópia integral do candidato, código, banco e armazenamento privado antes de integrar. Confirmar ambiente isolado sem egress, mail desativado, fixtures fictícias, MariaDB slax_stage1 descartável, sessão SQL -03:00 e PHP America/Sao_Paulo. O nome do banco sozinho não garante isolamento. Executar a partir de portal/. Não usar a prévia ativa.
2. Banco vazio recebe schema e migrations em ordem. Em cópia já na etapa 2 aplicar apenas a última migration. Repetir a última e comparar contagens. Backfill só importa fechamento final datado coerente sem eventos ou snapshot. Não cria prazos, abertura histórica ou resposta. Conferir InnoDB e chaves. Exemplo em cliente local já configurado pelo operador, sem senha na linha de comando.

```sh
# Apenas para banco vazio
mariadb slax_stage1 < sql/schema.sql
for file in sql/migrations/*.sql; do mariadb slax_stage1 < "$file" || exit 1; done
# Upgrade da etapa 2 ou repetição
mariadb slax_stage1 < sql/migrations/20261224_stage3.sql
find . -name '*.php' -exec php -l {} \;
php tests/policy.php
php tests/stage3.php
php tests/authorization.php
php tests/migration.php
php tests/attachment-compatibility.php
SLAX_HML=synthetic-only php tests/stage3-db.php
php tests/http.php
php tests/email.php
```

authorization.php reaplica migrations. stage3-db.php:14–75 usa transação com rollback e exige ausência de DEMO anterior. tests/stage3.php:11–61 cobre relógios, DST, percentis, CSV e plano. tests/http.php:26 inclui tests/stage3-http.php para cada papel e tests/stage2-http.php:70–150 amplia a corrida existente. HTTP requer workers locais. email.php exige caixa GreenMail interna exclusiva descartável pois limpa mensagens. Não executar contra outra caixa.

3. Selecionar dois IDs de clientes ativos distintos e um interno ativo já fictícios em example.test. Substituir variáveis locais. Guardas CLI, opt-in sintético, nome do banco na configuração e conexão, papéis e domínio. Nenhuma conta criada pela seed. IDs determinísticos, colisão estranha aborta, repetição preserva chamados existentes até se editados.

```sh
SLAX_HML=synthetic-only php ops/stage3.php seed "$A" "$B" "$TECNICO"
SLAX_HML=synthetic-only php ops/stage3.php seed "$A" "$B" "$TECNICO"
SLAX_HML=synthetic-only php ops/stage3.php plan "$A"
```

Esperado 72 novos e depois 0. Outubro, novembro e dezembro têm 24 aberturas cada, 12 por cliente por mês, 6 por prioridade por mês. 20 lançamentos mensais de 30 minutos. No consolidado source=demo com reference=1, período 01–24/12/2026, corte sintético inclusivo 10:00:00 America/Sao_Paulo, esperar 32 iniciais + 24 abertos − 12 resoluções + 4 reaberturas = 48 finais. Oito fechamentos já saíram da fila na resolução. Dez horas, 12 pausas, 24 vencidos, zero a vencer em 2 h. Resposta 15/20 e resolução 6/12. Quatro propostas de dezembro aguardam aprovação no corte. Bootstrap pode encerrá-las depois. Conferir antes de editar fixtures. Totais previstos, sem execução PHP local.

4. CEO autenticado abre admin/reports.php?reference=1&source=demo&format=print e compara com format=json e admin/index.php com mesmos parâmetros. Para cliente específico acrescentar &client=ID na visão interna. Para distribuição ao cliente usar meu-relatorio.php?reference=1&source=demo&format=print na sessão do próprio cliente, sem campos internos. dashboard.php compartilha o payload. format=download baixa HTML autônomo e format=csv baixa atividades. Renderizar localmente em A4 com cabeçalhos automáticos do navegador desligados. Revisar todas as páginas, contadores, rodapé, contraste, cortes, tabelas longas, ausência de dados cruzados e igualdade com JSON. Só após validar arquivo real, tamanho e abertura copiar para o destino Mac solicitado. Nenhum PDF gerado aqui. Apenas Dot envia externamente.

## Mensal local e recuperação

Configuração por operador autorizado apenas no banco sintético. Exemplo SQL com ID fictício a substituir pelo dono verificado. Nunca usar destinatários reais.

```sql
INSERT INTO monthly_config(client_id,recipients,run_day,run_hour,report_version)
VALUES (123,'relatorio-a@example.test',1,8,1);
```

```sh
SLAX_HML=synthetic-only php ops/stage3.php dry-run "$A"
SLAX_HML=synthetic-only php ops/stage3.php preview "$A"
# Somente para ensaio da fila local, após revisar destinatários e conteúdo
SLAX_HML=synthetic-only php ops/stage3.php activate "$A" "$CONFIRM_DA_PREVIA"
SLAX_HML=synthetic-only php ops/stage3.php queue "$A"
```

Dry-run não grava. Preview registra assinatura e auditoria. Activate autoriza somente enfileiramento local. Para desativar, zerar activated_hash e preview_hash com NULL no registro do tenant. Mudança de versão, horário ou lista exige nova confirmação. Dia 1–28 e hora 0–23 de São Paulo. Mês civil anterior completo. Exemplo conceitual de scheduler sem instalar nada, avaliar diariamente às 08:00 locais com dry-run para a configuração padrão. Fila usa chave por dono, competência, versão e lista normalizada. Repetir preserva conteúdo HTML congelado. Coletor exclusivamente de testes verifica bytes e isolamento, simula pending, sent e failed em até três tentativas com intervalos de 5 e 10 minutos. Sem comando de envio, SMTP ou scheduler. Para correção após falha terminal revisar auditoria, incrementar versão e repetir prévia. Antes de transporte futuro exigir deduplicação no destino e recuperação de crash após aceite.

## Gates restantes e rollback

P0 · comparar EXPLAIN das três consultas e memória em volume representativo. Leitura em lote inclui histórico anterior ao início. Validar fuso e calendário de turno único diurno, feriados e grandes janelas. Revisar escopo de políticas, ações concorrentes, backfill, integridade e exposição de motivos e HTML. Revalidar regressões da etapa 2. Operador autorizado deve testar Basic Auth, cookies, negativas anônimas, A/B, CEO, gerente, mobile e bloqueio de inc, tests, ops, sql, uploads, documentos e fontes pelo proxy antes da publicação. Nenhuma autorização de produção. P1 · dimensionar retenção e paginação de dados, delegação de configuração mensal, restrições de escrita nos snapshots, recuperação de falhas e regras contratuais.

Rollback de código em conjunto com assets para a base c6eeeda após preservar worktree e alterações posteriores. Manter tabelas e registros. A versão anterior não conhece pausas ou políticas por cliente e pode recalcular prazos. Bloquear escrita durante reconciliação antes de voltar a servir. Não restaurar dump sobre trabalho novo, limpar fixtures ou reverter exposição por conta própria. Histórico operacional em HANDOFF.md.
