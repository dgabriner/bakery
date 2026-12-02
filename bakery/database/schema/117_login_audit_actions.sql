-- In-page steps for a signed-in session.
-- Stores the control and named choices only: date, tab, view, filter, step, status.
-- Free-typed text, quantities, credentials, and page contents are never written here.

CREATE TABLE IF NOT EXISTS login_audit_actions (
  id BIGINT NOT NULL AUTO_INCREMENT,
  login_audit_id BIGINT NOT NULL,
  page_key VARCHAR(80) NOT NULL,
  action_key VARCHAR(80) NOT NULL,
  choices_json JSON NULL DEFAULT NULL,
  outcome VARCHAR(20) NOT NULL,
  duration_ms INT UNSIGNED NULL DEFAULT NULL,
  source VARCHAR(16) NOT NULL,
  occurred_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_login_audit_actions_session (login_audit_id, occurred_at),
  KEY idx_login_audit_actions_job (page_key, action_key, occurred_at),
  KEY idx_login_audit_actions_time (occurred_at),
  CONSTRAINT fk_login_audit_actions_session
    FOREIGN KEY (login_audit_id) REFERENCES login_audit(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
