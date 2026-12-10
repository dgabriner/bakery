-- Portal tips: one row per $1 tip payment link a customer opens from the
-- customer portal. bakery_portal_create_tip_checkout() writes the row once
-- Square returns the link (status pending). Only the signature-checked Square
-- webhook moves it to paid, failed, canceled, or refunded
-- (bakery_portal_tip_handle_webhook). Billing Center's customer account reads
-- the paid total for a period. Read-only there; no invoice or statement uses it.
--
-- Prefixed product table with a foreign key to customers. No core columns.

CREATE TABLE IF NOT EXISTS square_portal_tips (
  id INT NOT NULL AUTO_INCREMENT,
  customer_id INT NOT NULL,
  idempotency_key VARCHAR(100) NOT NULL,
  amount_cents INT NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  status ENUM('pending', 'paid', 'failed', 'canceled', 'refunded') NOT NULL DEFAULT 'pending',
  square_payment_link_id VARCHAR(64) NULL DEFAULT NULL,
  square_order_id VARCHAR(64) NULL DEFAULT NULL,
  square_payment_id VARCHAR(64) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_at DATETIME NULL DEFAULT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_square_portal_tips_key (idempotency_key),
  KEY idx_square_portal_tips_order (square_order_id),
  KEY idx_square_portal_tips_payment (square_payment_id),
  KEY idx_square_portal_tips_customer_paid (customer_id, status, paid_at),
  CONSTRAINT fk_square_portal_tips_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
