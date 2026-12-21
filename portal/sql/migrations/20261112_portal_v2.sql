-- ─────────────────────────────────────────────────────────────────────────────
-- Portal v2 — recursos de service desk profissional
-- Tags, respostas rápidas, trilha de atividade, perfil e índices de performance.
-- Compatível com MariaDB/MySQL (Hostinger).
-- ─────────────────────────────────────────────────────────────────────────────

-- Perfil do usuário
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS job_title VARCHAR(120) NULL AFTER full_name,
    ADD COLUMN IF NOT EXISTS phone VARCHAR(40) NULL AFTER email;

-- Papéis e categorias de equipe (idempotente; também cobre bases que ainda
-- não rodaram a migration 20260502_add_user_roles).
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS role ENUM('ceo','manager','coordinator','analyst','commercial','support')
        DEFAULT 'analyst' AFTER account_type,
    ADD COLUMN IF NOT EXISTS team_categories JSON DEFAULT NULL AFTER role;

UPDATE users SET role = 'analyst' WHERE account_type = 'admin' AND (role IS NULL OR role = '');

-- CSAT (pesquisa de satisfação)
ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS csat_score TINYINT UNSIGNED NULL AFTER closure_decision,
    ADD COLUMN IF NOT EXISTS csat_comment VARCHAR(500) NULL AFTER csat_score,
    ADD COLUMN IF NOT EXISTS csat_at DATETIME NULL AFTER csat_comment;

CREATE TABLE IF NOT EXISTS tags (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(60)  NOT NULL,
    slug       VARCHAR(60)  NOT NULL,
    color      VARCHAR(20)  NOT NULL DEFAULT 'slate',
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tags_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_tags (
    ticket_id INT UNSIGNED NOT NULL,
    tag_id    INT UNSIGNED NOT NULL,
    PRIMARY KEY (ticket_id, tag_id),
    CONSTRAINT fk_ticket_tags_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_tags_tag    FOREIGN KEY (tag_id)    REFERENCES tags(id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS canned_responses (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title      VARCHAR(120) NOT NULL,
    body       MEDIUMTEXT   NOT NULL,
    category   VARCHAR(60)  NOT NULL DEFAULT 'general',
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_canned_title (title),
    CONSTRAINT fk_canned_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_activity (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id  INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NULL,
    user_name  VARCHAR(160) NOT NULL,
    action     VARCHAR(60)  NOT NULL,
    detail     VARCHAR(500) NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_activity_ticket (ticket_id, created_at),
    CONSTRAINT fk_activity_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_activity_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Índices de operação
ALTER TABLE tickets
    ADD INDEX IF NOT EXISTS idx_tickets_status_updated (status, updated_at),
    ADD INDEX IF NOT EXISTS idx_tickets_assigned_status (assigned_to, status),
    ADD INDEX IF NOT EXISTS idx_tickets_sla (sla_due_at, status);

ALTER TABLE ticket_comments
    ADD INDEX IF NOT EXISTS idx_comments_ticket_created (ticket_id, created_at);

ALTER TABLE users
    ADD INDEX IF NOT EXISTS idx_users_account_active (account_type, is_active);

-- Tags iniciais
INSERT INTO tags (name, slug, color) VALUES
    ('SLA crítico',   'sla-critico',   'red'),
    ('DBA',           'dba',           'green'),
    ('Data pipeline', 'data-pipeline', 'cyan'),
    ('Cloud',         'cloud',         'blue'),
    ('IA aplicada',   'ia-aplicada',   'violet'),
    ('Governança',    'governanca',    'amber'),
    ('Incidente',     'incidente',     'red'),
    ('Melhoria',      'melhoria',      'teal')
ON DUPLICATE KEY UPDATE name = VALUES(name), color = VALUES(color);

-- Respostas rápidas iniciais
INSERT INTO canned_responses (title, body, category, is_active) VALUES
    ('Saudação inicial',
     "Olá, {{cliente}}!\n\nRecebemos o chamado {{chamado}} e já estamos analisando o contexto. Em breve retornamos com o diagnóstico e os próximos passos.\n\nEquipe SLAX",
     'triagem', 1),
    ('Diagnóstico em andamento',
     "Olá, {{cliente}}!\n\nSeguimos com a análise técnica do chamado {{chamado}}. Já identificamos os primeiros pontos e estamos validando o plano de ação antes de qualquer alteração no ambiente.\n\nAssim que tivermos uma atualização concreta, retornamos por aqui.",
     'andamento', 1),
    ('Solicitação de informações',
     "Olá, {{cliente}}!\n\nPara avançarmos no diagnóstico do chamado {{chamado}}, precisamos de algumas informações:\n\n• Horário aproximado da ocorrência;\n• Mensagem de erro completa (print ou log);\n• Ambiente afetado (produção, homologação, etc.);\n• Última alteração realizada no ambiente.\n\nAssim que recebermos, seguimos com a análise.",
     'triagem', 1),
    ('Aguardando janela de manutenção',
     "Olá, {{cliente}}!\n\nO plano de ação do chamado {{chamado}} está definido. Para executar com segurança, precisamos de uma janela de manutenção alinhada com o seu time.\n\nSugerimos uma janela fora do horário de pico. Por favor, confirme a melhor data e horário.",
     'andamento', 1),
    ('Resolução aplicada',
     "Olá, {{cliente}}!\n\nA atuação técnica do chamado {{chamado}} foi concluída.\n\nResumo do que foi feito:\n• Diagnóstico da causa raiz;\n• Ajuste aplicado no ambiente;\n• Validação do cenário após a correção.\n\nPedimos que valide do seu lado. Se estiver tudo certo, você pode aprovar o encerramento no portal. Caso identifique qualquer comportamento diferente, responda por aqui que seguimos com a análise.",
     'encerramento', 1),
    ('Encerramento',
     "Olá, {{cliente}}!\n\nEstamos encerrando o chamado {{chamado}} após a validação das ações realizadas. O histórico completo fica disponível no portal para consulta.\n\nSe precisar de algo adicional, é só abrir um novo chamado ou responder por aqui.\n\nEquipe SLAX",
     'encerramento', 1),
    ('Escalonamento técnico',
     "Olá, {{cliente}}!\n\nO chamado {{chamado}} foi escalado para o especialista responsável pela frente técnica envolvida. Mantemos o mesmo prazo de SLA e retornaremos com a evolução da análise.\n\nObrigado pela paciência.",
     'andamento', 1),
    ('Confirmação de acesso',
     "Olá, {{cliente}}!\n\nPara acessar o ambiente com segurança, confirme por favor:\n\n• Usuário e perfil de acesso necessários;\n• Janela autorizada para a atividade;\n• Responsável que acompanhará a execução.\n\nApós a confirmação, seguimos com o atendimento.",
     'triagem', 1)
ON DUPLICATE KEY UPDATE body = VALUES(body), category = VALUES(category);
