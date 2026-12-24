CREATE TABLE IF NOT EXISTS portal_requests (
    actor_id INT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    result_id VARCHAR(32) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (actor_id, request_key),
    FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

ALTER TABLE chat_threads
    ADD COLUMN IF NOT EXISTS read_admin_id INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS read_client_id INT UNSIGNED NULL;

UPDATE chat_threads ct SET
    read_admin_id = COALESCE(read_admin_id, (SELECT MAX(m.id) FROM chat_messages m WHERE m.thread_id=ct.id AND m.created_at<=ct.last_read_admin_at), 0),
    read_client_id = COALESCE(read_client_id, (SELECT MAX(m.id) FROM chat_messages m WHERE m.thread_id=ct.id AND m.created_at<=ct.last_read_client_at), 0)
WHERE read_admin_id IS NULL OR read_client_id IS NULL;
