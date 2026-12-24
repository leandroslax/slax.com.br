# Revisão de interface do portal · 24/12/2026

Candidato local sobre `c1392ec`, com a etapa 5 já presente. Inspeção de código e testes offline. **Browser, screenshots e revisão visual — NOT VALIDATED.** A CLI remota não tem navegador nem PHP. Nenhuma captura produzida. Não há aceite da etapa 5, publicação, migração ou evidência de layout renderizado neste checkpoint.

## Inventário de rotas e limites

Caminhos relativos a `portal/`. Manter Basic Auth no proxy, sessão e revalidação no aplicativo. A política está em `inc/auth.php` linhas 133–171 e 307–365. “Interno” inclui CEO, suporte e comercial com escopo global de chamados, gerente e coordenador por atribuição própria ou categorias da equipe, analista por atribuição própria ou chamados sem responsável nas categorias da equipe. Sem categorias, os três últimos ficam só com atribuição própria. Técnico corresponde a analista, sem papel ou rota independente. Cliente acessa apenas chamados da própria conta e não entra em `admin/`.

| Rotas ou componente | Quem acessa e o que conferir |
|---|---|
| `index.php`, `login.php`, `logout.php` | Entrada por sessão, autenticação e saída. Login com rótulos e preenchimento automático. |
| `search.php`, barra superior e lateral | Sessão obrigatória. Chamados no escopo, clientes para CEO e comercial, notas de conhecimento apenas para os três perfis globais. Notificações e perfil são menus do layout, sem páginas próprias. |
| `dashboard.php`, `meu-relatorio.php`, `time-report.php` | Cliente, panorama, indicadores próprios e horas. Internos são redirecionados. Sem seletores de pessoas para cliente. |
| `tickets.php`, `new-ticket.php`, `ticket.php` | Cliente, lista, abertura, respostas públicas, anexos, chat no detalhe, decisão de encerramento, reabertura e satisfação conforme estado. Internos são redirecionados. Sem edição administrativa ou notas internas. |
| `chat.php`, `chat-api.php`, `download.php` | Primeiro é redirecionamento para lista do cliente ou chat interno. API e arquivos dependem de sessão e acesso ao chamado. Restringir anexos internos e conferir vínculo da conversa. |
| `admin/index.php`, `admin/reports.php`, `admin/time-report.php` | Internos, GET. Painel, indicadores e horas no escopo. Resumo de integrações sintéticas somente no painel CEO quando habilitado. |
| `admin/tickets.php`, `admin/new-ticket.php`, `admin/ticket.php` | Internos. Lista, quadro, lote, abertura em nome do cliente, edição no detalhe, atribuição, respostas, notas, atividade, anexos e horas. Ações sujeitas à política e ao ciclo do chamado. Sem página separada de edição ou anexos. |
| Classificação em `admin/ticket.php` | Apenas CEO e analista autorizados, MOCK ligado e revisão elegível. Analista mantém categoria. Sem rota de triagem, tela do cliente ou ação automática. |
| `admin/chat.php`, `admin/agenda.php` | Internos, GET. Conversas por chamado, agenda com chamados no escopo e projetos de demonstração. |
| `admin/projects.php`, `admin/project.php` | Internos, GET. Lista e plano de demonstração, chamados relacionados no escopo. Código ausente ou desconhecido resulta em 404. Não existe criação ou edição de projeto. |
| `admin/clients.php` | CEO gerencia clientes e internos. Comercial apenas clientes. Demais internos proibidos. |
| `admin/slas.php` | CEO consulta e salva. Outros internos consultam somente políticas globais, POST proibido. |
| `admin/conhecimento.php`, `admin/reveal-secret.php` | Conhecimento para CEO, comercial e suporte. Cadastro e acessos restritos a CEO e comercial. Revelação separada apenas CEO por POST com CSRF. Demais perfis proibidos. Controles de revelação e carregamento de valores não foram alterados. |
| `setup.php`, `install-check.php`, `chat-check.php` | Configuração inicial condicionada à ausência de administrador e diagnóstico de instalação existem no código. Manter ambos bloqueados no proxy, sem abrir para teste visual em HML. Chat check retorna 404. Não existe página geral de configurações. |
| `email-ingest.php`, `zabbix.php` | Ingresso técnico, sem tela. Não acionar serviços. Preservar bloqueios, autenticação específica e Basic. |

## Defeitos e correções

Linhas de origem em c1392ec, exceto o componente MOCK que vem do snapshot recebido.

- `inc/report.php` 61–115 e 140–153, `admin/index.php` 170 e `dashboard.php` 105. Estilo de impressão incondicional, cartões flexíveis de 115 px com distribuição 9+5 relatada, filtros por ID, consulta serializada e instruções técnicas na tela. O estilo .brief agora pertence a report_document. A tela usa .p-report em portal-v2.css a partir da linha 6019, grade de 2, 4 ou 7 colunas conforme largura útil, seletores, ações, tabelas com rolagem local e definições expansíveis. O título vem antes do período. A operação atual fica identificada à parte. Mesmos cálculos e dados de exportação, sem listas de pessoas nos formatos exportados.
- `admin/tickets.php` 169–177, 326 e 446. O filtro usava candidatos à atribuição em lote. Agora os filtros de pessoas usam chamados visíveis e contas ativas, com consultas parametrizadas em `inc/portal_v2.php` 522. As opções abrangem todos os períodos do escopo. Sem busca por ID fornecido. Atribuição, abertura e configuração de SLA não são filtros. A configuração do CEO deve atender inclusive clientes ativos sem chamados. Nomes iguais podem aparecer repetidos, com valores distintos.
- `portal-v2.css` 5789 e 5978–6008, `admin/clients.php` 308 e `admin/slas.php` 193. Regra que alterna tabela e cartões ocultava tabelas de gestão sem substituto e o painel do cliente suprimia colunas. Rolagem local e foco preservam os dados. Em `admin/time-report.php` 93, 129, 161 e 195 também faltavam contêineres. `new-ticket.php` 170 e `admin/new-ticket.php` 162 tinham colunas fixadas no HTML que venciam o CSS móvel.
- `inc/layout.php` 68–69 e `search.php` 44 ofereciam conhecimento sem conferir a rota. `inc/portal_v2.php` 458 buscava notas para todos os internos. Aplicada a política existente também à consulta. Adicionado acesso a Horas. Removido rótulo fixo de produção no perfil. `portal-v2.js` 45–57 e 146–147 não gerenciava foco do menu e limitava cliques por linha às tabelas em lote. Ajustados foco, Escape, fundo inerte e link de teclado em `dashboard.php` 229.
- `admin/projects.php` 30 e 62–81 tinha atalho de criação para a própria lista e campos desconectados. Agora há filtros GET sobre os exemplos, com início mínimo e término máximo, e âncora do plano. `admin/project.php` 182 exibia exceção. `ticket.php` 242–256 e `admin/chat.php` 65 exibiam instruções de banco em falhas. Mensagens locais sem detalhes técnicos.
- `inc/classification_review.php` 56–93 tinha botões sem estilo e estados sem indicação acessível. Ajustes limitados à apresentação, preservando POST, CSRF, revisão, proposta e decisões.

## Manifesto para integração

O diretório .git é protegido. Não houve staging ou commit. Comparar com o snapshot privado do operador para separar os trechos compartilhados. Incluir arquivos não rastreados na revisão.

**Etapa 5 original, sem edição de UI nestes arquivos**

- `admin/ticket.php`, `inc/db.php`, `inc/email_ingest.php`, `inc/zabbix.php`, `tests/email.php`, `tests/http.php`, `tests/stage2-http.php`, `tests/stage4-db.php`
- `STAGE5-BACKLOG.md`, `inc/classification.php`, `inc/classifier.php`, `ops/classification.php`, `sql/migrations/20261224_stage5.sql`, `tests/stage5.php`, `tests/stage5-db.php`, `tests/stage5-http.php`, `tests/stage5_offline.py`

**Arquivos compartilhados entre os dois checkpoints**

- `HANDOFF.md` mantém o histórico e acrescenta a seção UI. Em `new-ticket.php` e `admin/new-ticket.php`, classification_opened pertence à etapa 5 e as grades à UI. Em `inc/classification_review.php`, o arquivo novo pertence à etapa 5 e somente a apresentação de classification_panel mudou nesta revisão.

**Somente UI**

- `admin/agenda.php`, `admin/chat.php`, `admin/clients.php`, `admin/index.php`, `admin/project.php`, `admin/projects.php`, `admin/slas.php`, `admin/tickets.php`, `admin/time-report.php`
- `dashboard.php`, `inc/layout.php`, `inc/portal_v2.php`, `inc/report.php`, `login.php`, `portal-v2.css`, `portal-v2.js`, `search.php`, `ticket.php`, `tests/ui_offline.py`, `UI-REVIEW.md`

## Roteiro pendente do revisor

Repetir a matriz de rotas acima em **1440, 1280, 390 e 375 px** com dados sintéticos, incluindo CEO, analista, demais internos e clientes A/B. Registrar perfil, rota, largura, navegador e evidência sem dados sensíveis. Não reutilizar capturas de versões anteriores.

- [ ] Em cada tela verificar `document.documentElement.scrollWidth <= document.documentElement.clientWidth`, inclusive com nomes longos, anexos, campos preenchidos, mensagens e menus abertos. Verificar quebra de texto, contraste, foco visível, zoom, leitura e rolagem local por teclado.
- [ ] Login, erro, saída, revogação, barra recolhida, menu móvel, Tab, Shift+Tab, Escape, retorno de foco, busca, perfil e notificações vazias e preenchidas. Confirmar bloqueios diretos e ausência de títulos de notas para perfis proibidos.
- [ ] Comparar grade interna de 14 cartões e cliente de 13, SLA, período e operação atual. Abrir definições, testar filtros combinados, datas inválidas, estados vazios e cobertura parcial. Conferir opções no HTML de cada seletor com atribuição própria, equipe, sem equipe, inativos e identidades fora de escopo. Forjar parâmetros sem ampliar escopo. Testar texto com aspas e marcação inerte.
- [ ] Fixar DEMO de 01 a 24/12/2026 às 10h de São Paulo. Desmarcar referência e reaplicar datas. Conciliar painel e relatório com JSON, CSV, PDF, impressão e HTML offline, inclusive detalhe, horas, recortes e ausência de técnicos no relatório do cliente.
- [ ] Percorrer lista, filtros, cartões, quadro, paginação, lote, criação interna e cliente, edição, comentário público, nota privada, anexos permitidos e negados, cronômetro, chat, falha, reenvio, encerramento, rejeição, reabertura e avaliação. Verificar isolamento A/B também nos downloads.
- [ ] Conferir agenda mensal e foco dos eventos, lista de projetos com filtros e resultado vazio, plano, relacionados, cadastro e edição de contas, SLAs globais e por cliente, horas e impressão. Conhecimento deve continuar mascarado sem valores antecipados. Verificar políticas de revelação apenas com fixtures autorizadas.
- [ ] Seguir STAGE5-BACKLOG.md em ambiente descartável. Testar MOCK desligado, solicitação, pendência, erro, proposta, aceitar, editar, rejeitar, mudança de categoria restrita, versão vencida, corrida entre revisores e ausência no cliente. Sem transporte NVIDIA, serviços reais ou publicação.

`python3 tests/ui_offline.py` cobre estrutura de templates, CSS, controles e SQL extraído com SQLite sintético. Não executa PHP, MariaDB, JS no navegador ou renderização. Os demais testes e gates estão em HANDOFF.md e STAGE5-BACKLOG.md.
