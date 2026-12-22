-- Customer portal "keep me signed in" devices, plus invite lifetime.
-- The raw token lives only in the phone's HttpOnly cookie. The database stores
-- its SHA-256 hash. 90-day sliding expiry. Revoke on sign-out, code change,
-- or when staff turn portal access off.
-- ttl_minutes on QR invites: 30 for an in-person QR, 4320 (72 hours) for a
-- texted invite. expires_at already exists from 029.
-- Plain CREATE TABLE / ALTER TABLE ADD COLUMN. MySQL (Staging, Live) and
-- MariaDB both accept this. Code checks table_exists / column_exists and
-- keeps working before this file runs.

CREATE TABLE IF NOT EXISTS customer_trusted_devices (
  id BIGINT NOT NULL AUTO_INCREMENT,
  customer_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME NULL DEFAULT NULL,
  expires_at DATETIME NOT NULL,
  user_agent_hint VARCHAR(120) NULL DEFAULT NULL,
  revoked_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_customer_trusted_device_token (token_hash),
  KEY idx_customer_trusted_device_customer (customer_id, revoked_at, expires_at),
  KEY idx_customer_trusted_device_expiry (expires_at, revoked_at),
  CONSTRAINT fk_customer_trusted_device_customer
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE customer_qr_login_invites ADD COLUMN ttl_minutes INT NOT NULL DEFAULT 30;
