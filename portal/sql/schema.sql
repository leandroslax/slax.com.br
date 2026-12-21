CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_type ENUM('admin', 'client') NOT NULL DEFAULT 'client',
    company_name VARCHAR(160) NOT NULL,
    full_name VARCHAR(160) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sla_policies (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    priority ENUM('low', 'normal', 'high', 'critical') NOT NULL,
    response_hours INT UNSIGNED NOT NULL,
    resolution_hours INT UNSIGNED NOT NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tickets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_id VARCHAR(20) NOT NULL UNIQUE,
    user_id INT UNSIGNED NOT NULL,
    assigned_to INT UNSIGNED NULL,
    assigned_at DATETIME NULL,
    subject VARCHAR(190) NOT NULL,
    category VARCHAR(60) NOT NULL,
    priority ENUM('low', 'normal', 'high', 'critical') NOT NULL DEFAULT 'normal',
    status ENUM('open', 'in_progress', 'waiting_client', 'waiting_vendor', 'resolved', 'closed') NOT NULL DEFAULT 'open',
    environment VARCHAR(190) NULL,
    description MEDIUMTEXT NOT NULL,
    sla_policy_id INT UNSIGNED NULL,
    sla_due_at DATETIME NULL,
    closure_note MEDIUMTEXT NULL,
    closure_requested_at DATETIME NULL,
    closure_due_at DATETIME NULL,
    closure_decision ENUM('none', 'pending', 'approved', 'rejected', 'auto_closed') NOT NULL DEFAULT 'none',
    closed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT fk_tickets_user     FOREIGN KEY (user_id)     REFERENCES users(id)        ON DELETE CASCADE,
    CONSTRAINT fk_tickets_sla      FOREIGN KEY (sla_policy_id) REFERENCES sla_policies(id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_assigned FOREIGN KEY (assigned_to) REFERENCES users(id)        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_time_entries (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id        INT UNSIGNED NOT NULL,
    user_id          INT UNSIGNED NOT NULL,
    started_at       DATETIME NOT NULL,
    ended_at         DATETIME NULL,
    duration_minutes INT UNSIGNED NULL,
    note             VARCHAR(500) NULL,
    created_at       DATETIME NOT NULL,
    CONSTRAINT fk_time_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_time_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_comments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    author_name VARCHAR(160) NOT NULL,
    author_role ENUM('admin', 'client', 'system') NOT NULL DEFAULT 'client',
    body MEDIUMTEXT NOT NULL,
    is_internal TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    CONSTRAINT fk_comments_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_comments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_attachments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT UNSIGNED NOT NULL,
    comment_id INT UNSIGNED NOT NULL,
    uploaded_by_user_id INT UNSIGNED NULL,
    original_name VARCHAR(255) NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    CONSTRAINT fk_attachments_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_attachments_comment FOREIGN KEY (comment_id) REFERENCES ticket_comments(id) ON DELETE CASCADE,
    CONSTRAINT fk_attachments_user FOREIGN KEY (uploaded_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_email_messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id VARCHAR(255) NOT NULL,
    sender_email VARCHAR(190) NOT NULL,
    email_subject VARCHAR(255) NOT NULL,
    action_type ENUM('new_ticket', 'comment', 'ignored') NOT NULL,
    ticket_id INT UNSIGNED NULL,
    comment_id INT UNSIGNED NULL,
    user_id INT UNSIGNED NULL,
    processing_notes VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_ticket_email_messages_message_id (message_id),
    CONSTRAINT fk_ticket_email_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE SET NULL,
    CONSTRAINT fk_ticket_email_comment FOREIGN KEY (comment_id) REFERENCES ticket_comments(id) ON DELETE SET NULL,
    CONSTRAINT fk_ticket_email_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_threads (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT UNSIGNED NOT NULL,
    client_user_id INT UNSIGNED NOT NULL,
    status ENUM('open', 'closed') NOT NULL DEFAULT 'open',
    last_message_at DATETIME NULL,
    last_read_admin_at DATETIME NULL,
    last_read_client_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_chat_threads_ticket_id (ticket_id),
    CONSTRAINT fk_chat_threads_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_chat_threads_client FOREIGN KEY (client_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    thread_id INT UNSIGNED NOT NULL,
    sender_user_id INT UNSIGNED NOT NULL,
    sender_role ENUM('admin', 'client') NOT NULL,
    sender_name VARCHAR(160) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    CONSTRAINT fk_chat_messages_thread FOREIGN KEY (thread_id) REFERENCES chat_threads(id) ON DELETE CASCADE,
    CONSTRAINT fk_chat_messages_sender FOREIGN KEY (sender_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_message_attachments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id INT UNSIGNED NOT NULL,
    uploaded_by_user_id INT UNSIGNED NULL,
    original_name VARCHAR(255) NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    CONSTRAINT fk_chat_attachment_message FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_chat_attachment_user FOREIGN KEY (uploaded_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO sla_policies (name, priority, response_hours, resolution_hours, is_default, is_active, created_at, updated_at) VALUES
('Baixa · padrão', 'low', 8, 48, 1, 1, NOW(), NOW()),
('Normal · padrão', 'normal', 4, 24, 1, 1, NOW(), NOW()),
('Alta · padrão', 'high', 2, 8, 1, 1, NOW(), NOW()),
('Crítica · padrão', 'critical', 1, 4, 1, 1, NOW(), NOW());
