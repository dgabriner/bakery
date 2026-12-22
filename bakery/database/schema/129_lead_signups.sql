-- Lead sign-up links (#229).
-- Sales makes a link on a lead. The prospect opens it, sees the catalog,
-- and sets up their own customer account and portal code.
-- One row per link. Only the SHA-256 digest of the token is stored.
-- request_json keeps what the prospect asked for (days, items, delivery
-- window, notes). Nothing reaches standing_orders until a manager confirms;
-- confirmed_at marks that step.
-- New table only. Plain syntax that MySQL (Staging, Live) and MariaDB accept.

CREATE TABLE IF NOT EXISTS lead_signups (
  id INT NOT NULL AUTO_INCREMENT,
  lead_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  created_by_user_id INT NULL,
  expires_at DATETIME NOT NULL,
  opened_at DATETIME NULL,
  completed_at DATETIME NULL,
  customer_id INT NULL,
  request_json TEXT NULL,
  confirmed_at DATETIME NULL,
  confirmed_by_user_id INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lead_signups_token (token_hash),
  KEY idx_lead_signups_lead (lead_id, created_at),
  KEY idx_lead_signups_customer (customer_id),
  KEY idx_lead_signups_waiting (completed_at, confirmed_at),
  CONSTRAINT fk_lead_signups_lead FOREIGN KEY (lead_id) REFERENCES leads (id) ON DELETE CASCADE,
  CONSTRAINT fk_lead_signups_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_signups_creator FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_signups_confirmer FOREIGN KEY (confirmed_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
