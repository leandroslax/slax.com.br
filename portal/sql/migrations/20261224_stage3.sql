-- Existing tickets deliberately have no snapshot or inferred lifecycle.
ALTER TABLE sla_policies
 ADD COLUMN IF NOT EXISTS client_id INT UNSIGNED NULL,
 ADD COLUMN IF NOT EXISTS calendar_json TEXT NULL,
 ADD INDEX IF NOT EXISTS policy_match(priority,client_id,is_active,is_default);
ALTER TABLE tickets
 ADD INDEX IF NOT EXISTS report_owner(user_id,created_at),
 ADD INDEX IF NOT EXISTS report_queue(category,created_at),
 ADD INDEX IF NOT EXISTS report_period(created_at);
ALTER TABLE ticket_time_entries ADD INDEX IF NOT EXISTS report_work(ticket_id,ended_at);

CREATE TABLE IF NOT EXISTS service_snapshot (
 ticket_id INT UNSIGNED PRIMARY KEY,
 source VARCHAR(20) NOT NULL,
 policy_json TEXT NOT NULL,
 response_due DATETIME NOT NULL,
 resolution_due DATETIME NOT NULL,
 FOREIGN KEY(ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS service_event (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 ticket_id INT UNSIGNED NOT NULL,
 happened DATETIME NOT NULL,
 kind ENUM('status','response','escalation','recurrence') NOT NULL,
 value_text VARCHAR(40) NOT NULL,
 reason VARCHAR(500) NULL,
 actor INT UNSIGNED NULL,
 INDEX timeline(ticket_id,happened,id),
 FOREIGN KEY(ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS monthly_config (
 client_id INT UNSIGNED PRIMARY KEY,
 recipients TEXT NOT NULL,
 report_version INT UNSIGNED NOT NULL DEFAULT 1,
 run_day TINYINT UNSIGNED NOT NULL DEFAULT 1,
 run_hour TINYINT UNSIGNED NOT NULL DEFAULT 8,
 preview_hash CHAR(64) NULL,
 activated_hash CHAR(64) NULL,
 FOREIGN KEY(client_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS monthly_outbox (
 job CHAR(64) PRIMARY KEY,
 client_id INT UNSIGNED NOT NULL,
 competence CHAR(7) NOT NULL,
 report_version INT UNSIGNED NOT NULL,
 recipients TEXT NOT NULL,
 attachment MEDIUMBLOB NOT NULL,
 state ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 next_try DATETIME NOT NULL,
 INDEX dispatch(client_id,state,next_try),
 FOREIGN KEY(client_id) REFERENCES monthly_config(client_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS monthly_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 client_id INT UNSIGNED NOT NULL,
 job CHAR(64) NOT NULL,
 action_name VARCHAR(32) NOT NULL,
 happened DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Preserve only dated, current final closures. Never synthesize an opening state,
-- response, resolution or policy from updated_at, comments or today's defaults.
INSERT INTO service_event(ticket_id,happened,kind,value_text)
SELECT t.id,t.closed_at,'status','closed'
FROM tickets t
LEFT JOIN service_snapshot s ON s.ticket_id=t.id
LEFT JOIN service_event e ON e.ticket_id=t.id
WHERE s.ticket_id IS NULL AND e.id IS NULL AND t.status='closed'
  AND t.closed_at>=t.created_at AND t.closed_at<=NOW();

CREATE TABLE IF NOT EXISTS service_policy_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 policy_id INT UNSIGNED NOT NULL,
 actor INT UNSIGNED NOT NULL,
 before_json TEXT NULL,
 after_json TEXT NOT NULL,
 happened DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX policy_history(policy_id,happened,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
