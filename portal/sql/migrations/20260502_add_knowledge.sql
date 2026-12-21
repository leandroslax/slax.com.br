-- Módulo: Gestão do Conhecimento
-- Armazena dados cadastrais de clientes, credenciais de acesso (criptografadas) e notas operacionais.

CREATE TABLE IF NOT EXISTS knowledge_clients (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NULL COMMENT 'Vínculo opcional com o usuário do portal',
    company_name    VARCHAR(200) NOT NULL,
    trading_name    VARCHAR(200) NULL,
    cnpj            VARCHAR(20)  NULL,
    segment         VARCHAR(120) NULL COMMENT 'Ex: Varejo, Financeiro, Saúde…',
    contact_name    VARCHAR(200) NULL,
    contact_email   VARCHAR(200) NULL,
    contact_phone   VARCHAR(50)  NULL,
    tech_contact_name  VARCHAR(200) NULL,
    tech_contact_email VARCHAR(200) NULL,
    tech_contact_phone VARCHAR(50)  NULL,
    address         TEXT         NULL,
    general_notes   MEDIUMTEXT   NULL,
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_company_name (company_name),
    INDEX idx_user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS knowledge_accesses (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id       INT UNSIGNED NOT NULL,
    access_type     VARCHAR(50)  NOT NULL COMMENT 'cloud | vpn | database | bastion | bi | etl | observability | repository | other',
    label           VARCHAR(200) NOT NULL COMMENT 'Nome descritivo, ex: AWS Produção, VPN Principal',
    environment     VARCHAR(50)  NULL COMMENT 'production | staging | development | other',
    url             TEXT         NULL,
    username        TEXT         NULL COMMENT 'Usuário/login — armazenado criptografado',
    secret          MEDIUMTEXT   NULL COMMENT 'Senha, token ou chave — armazenado criptografado (AES-256-CBC)',
    mfa_info        TEXT         NULL COMMENT 'Dados de MFA — armazenado criptografado',
    extra_info      TEXT         NULL COMMENT 'Informações extras não-sensíveis: porta, região, projeto…',
    notes           TEXT         NULL,
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_client_id (client_id),
    INDEX idx_access_type (access_type),
    CONSTRAINT fk_ka_client FOREIGN KEY (client_id) REFERENCES knowledge_clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS knowledge_notes (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id   INT UNSIGNED NOT NULL,
    title       VARCHAR(300) NOT NULL,
    body        MEDIUMTEXT   NOT NULL,
    author_id   INT UNSIGNED NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_kn_client_id (client_id),
    CONSTRAINT fk_kn_client FOREIGN KEY (client_id) REFERENCES knowledge_clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
