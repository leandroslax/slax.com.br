# Service Desk SLAX — etapa 1 em andamento

Base: 2fb3c82cb1e0340f7c28cd6b7f7747b7fdcb37c8.
Branch: homolog/portal-stage1.
Escopo de código: somente portal/. Nenhuma alteração de aplicação implementada ainda.

## Estado da infraestrutura
Acesso EC2 confirmado em 23/12/2026 com verificação estrita do host e identidade SSH autorizada. Não copiar nem imprimir a chave.
Checkout EC2: /home/ubuntu/slax-portal-stage1/source.
Checkout Mac: /private/tmp/slax-portal-stage1; pasta original preservada.
Backup EC2 privado: /var/backups/slax-portal-stage1/20261223T130343Z/{vhost.conf,existing-portal.tar.gz}, diretório 700, arquivos 600.
O vhost files.slax.com.br era estático e continha fontes PHP e configuração preexistentes. Nenhuma configuração ou credencial existente foi lida.
Adicionadas exclusivamente regras fail-closed para /portal e /portal/, retornando 404 antes de qualquer exposição da aplicação. Não habilitar PHP sobre o diretório preexistente.
Nginx -t aprovado; reload bem-sucedido. Avisos preexistentes em analytics e test não foram modificados.
Verificação HTTPS local com certificado validado e --resolve: raiz 200; /portal/, /portal/inc/config.php, /portal/uploads/probe.txt e /portal/setup.php retornam 404.
A configuração dos demais vhosts não foi alterada. Nenhum deploy de produção.

## Próxima tarefa obrigatória
Preparar runtime PHP/MariaDB e SMTP/IMAP sintéticos em projeto Docker separado, com volumes/rede/credenciais/logs próprios, acesso HTTP restrito e sem saída para email real. Não reutilizar banco ou config existente. Somente após testes trocar o bloqueio por proxy para runtime isolado, preservando regras de configuração/uploads/logs/setup. URL reservada: https://files.slax.com.br/portal/; ainda NÃO é prévia funcional.
Depois implementar e testar toda a etapa 1: política central deny-by-default, revogação de sessão, isolamento A/B em todas as rotas, anexos privados/migração, revelação auditada de segredos e proteção da chave; homologar fluxos de tickets/email/chat/horas/encerramento; criar testes reais e matriz de perfis. Tudo isso permanece NÃO VALIDADO.
Não implementar GMUD, CMDB, relatórios mensais, Zabbix ou IA.

## Rollback da infraestrutura
A cópia vhost.conf é a configuração anterior. A restauração simples reintroduz o risco de servir PHP estaticamente, portanto preferir manter o bloqueio fail-closed até haver runtime seguro. Se necessário restaurar, validar nginx -t antes de reload e manter os arquivos do portal sem acesso público.
Portal existente preservado integralmente; não é necessário restaurar seu tar pois não foi modificado.

## Pendências de entrega
Sem alterações funcionais, sem migrations, sem fixtures e sem testes A/B executados. Sem commits de implementação ou push. Copiar este handoff à EC2 antes de continuar e manter SHA sincronizado após commits lógicos. Aprovação expressa é necessária antes de promover o MESMO commit homologado a produção.


## Atualização 23/12/2026 — fronteira segura para troca de executor
Runtime ativo: /home/ubuntu/slax-portal-stage1/runtime; projeto Docker slax-portal-stage1, PHP 8.3.38/Apache, MariaDB 11.4, GreenMail 2.1.3 SMTP/IMAP. Rede Docker internal, sem porta de DB/mail publicada e sem egress de aplicação. mail() desativado (/bin/false). Arquivos secretos fora do Git em runtime/ com modo 600; cópia de execução 600 dentro do container pertence apenas a www-data. Nenhum config existente/produção reutilizado.
A imagem inicial Trixie falhou por biblioteca IMAP ausente; Bookworm compilou. Primeiro bind mount falhou por destino ausente em source readonly; loader sem segredo criado como inc/config.php ignorado pelo Git. Templates seguros em portal/ops; geração automatizada completa ainda pendente. A porta localhost 18089 NÃO funcionou na rede internal; testes HTTP feitos dentro do app. Não expor vhost até resolver ingress sem egress e restrição de acesso.
Mudanças parciais: scope SQL deny-by-default para desconhecidos; cliente apenas user_id próprio; gerente sem categoria somente atribuídos; guard de escopo no detalhe admin; sessão revogada após desativação/mudança de papel/equipe/senha, incluindo sessões anteriores sem stamp. CEO/suporte/comercial preservam visibilidade global preexistente; gerente/coordenador por categoria/atribuição; analista próprio ou não atribuído da categoria. Matriz ainda requer revisão de todas as ações.
Teste REAL: portal/tests/authorization.php — 74 checks em MariaDB com fixtures A/B e seis perfis; paridade SQL/predicado; sessão revogada por desativação e perfil. Fixtures em transação com rollback. Migrations existentes executadas no banco isolado. Corrigido warning de account_type ausente após execução; repetir teste antes do commit. Não é teste de todas as rotas.
HTTP interno: login 200; inc/config.php, uploads, setup.php, tests/authorization.php 403. Vhost público continua bloqueado 404; raiz anterior 200. Nada publicado como prévia funcional.
PENDENTE/NÃO VALIDADO: guard por ação em todas as rotas (incluindo chat, relatórios, busca e gestão de usuários), anexos autenticados e migração, segredos/revelação/auditoria, idempotência, email SMTP/IMAP com imagens, fluxos essenciais, testes HTTP completos A/B/CSRF, upgrade sem perda. Não promover esta revisão parcial.
Codex CLI 0.180.0 da conta slax-codex autenticado com ChatGPT; teste read-only em /home/slax-codex/codex-smoke terminou exit 0 e SLAX_SMOKE_OK. tmux codex-smoke persistiu após SSH desconectar/reconectar. Apenas pwd/id/versões; nenhum código ou segredo acessado pelo teste. Não há sudo/docker na conta dedicada. Futuras operações privilegiadas/testes Docker devem ser human-reviewed. Dot controlar/acompanhamento independente NÃO VALIDADO; documentação SSH app não equivale a integração configurada.
Próxima execução exclusiva deve ler este handoff e continuar a auditoria completa; o executor Mac encerra alterações nesta fronteira ao entregar. Não rodar duas implementações simultâneas. Produção e site institucional não modificados. Novo executor deve trabalhar na branch homolog/portal-stage1 e sincronizar só commits revisados, sem force push.

Checkpoint de implementação: c53d3dadb68a82d0afbb74bd655f4d281a4de888. Push HTTPS falhou por ausência de autenticação GitHub na EC2; nenhum token procurado/copiadо. Bundle Git preserva commits para sincronização. Retomada por conta dedicada em /home/slax-codex/portal-stage1, tmux portal-stage1 (shell aguardando comando, sem implementação concorrente). Não executar Docker/sudo como agente dedicado; solicitar revisão humana quando necessário.
