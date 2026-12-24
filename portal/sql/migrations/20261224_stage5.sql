ALTER TABLE tickets ADD COLUMN IF NOT EXISTS classification_revision BIGINT UNSIGNED NOT NULL DEFAULT 0;
CREATE TRIGGER IF NOT EXISTS classification_revision_update BEFORE UPDATE ON tickets
FOR EACH ROW SET NEW.classification_revision = OLD.classification_revision + 1;

CREATE TABLE IF NOT EXISTS classification_mock (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 ticket_id BIGINT UNSIGNED NOT NULL,
 tenant BIGINT UNSIGNED NOT NULL,
 revision BIGINT UNSIGNED NOT NULL,
 requested_by BIGINT UNSIGNED NULL,
 state ENUM('pending','reserved','running','ready','error','accepted','edited','rejected') NOT NULL DEFAULT 'pending',
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 due DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 failure VARCHAR(24),
 category VARCHAR(24),
 priority VARCHAR(16),
 reviewed_by BIGINT UNSIGNED,
 reviewed_at DATETIME,
 old_category VARCHAR(24),
 old_priority VARCHAR(16),
 new_category VARCHAR(24),
 new_priority VARCHAR(16),
 UNIQUE(ticket_id,revision), KEY work(state,due)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS classification_budget (
 tenant BIGINT UNSIGNED NOT NULL,
 day_key DATE NOT NULL,
 jobs INT NOT NULL DEFAULT 0,
 requests INT NOT NULL DEFAULT 0,
 tokens INT NOT NULL DEFAULT 0,
 next_request DATETIME,
 PRIMARY KEY(tenant,day_key)
) ENGINE=InnoDB;
