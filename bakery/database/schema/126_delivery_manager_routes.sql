-- Delivery Manager (delivery_manager.php, includes/delivery_manager.php).
--
-- delivery_route_rules: what the manager knows that the data does not.
--   One row per rule. rule_type is one of pin_first, pin_last, arrive_by,
--   arrive_after, keep_driver, avoid_driver, visit_before, lock_order, note,
--   route_start. day_of_week 1-7 (Sunday 7) or NULL for every day. Removing a
--   rule sets is_active = 0 so the change log can still name it.
-- delivery_route_suggestions: the suggestion ledger. suggestion_key is stable
--   for one kind + driver + weekday + store, so a dismissed or snoozed
--   suggestion stays quiet on the next refresh. payload is JSON text.
-- delivery_route_changes: every route change made from the Delivery Manager,
--   with the order before and after and the projected minutes.
-- delivery_route_refreshes: one row each time suggestions are recomputed
--   (page open, Refresh, or the nightly scripts/delivery_manager_suggestions.php).
--
-- Standing routes stay in standing_routes and dated routes stay in
-- daily_order_assignments. These tables never hold a route.
-- Prefixed product tables. No core columns.
-- Hosted-gate portable: CREATE TABLE IF NOT EXISTS only.

CREATE TABLE IF NOT EXISTS delivery_route_rules (
  id INT NOT NULL AUTO_INCREMENT,
  rule_type VARCHAR(32) NOT NULL,
  customer_id INT NULL DEFAULT NULL,
  driver_id INT NULL DEFAULT NULL,
  day_of_week TINYINT NULL DEFAULT NULL,
  other_customer_id INT NULL DEFAULT NULL,
  time_value TIME NULL DEFAULT NULL,
  latitude DECIMAL(10,8) NULL DEFAULT NULL,
  longitude DECIMAL(11,8) NULL DEFAULT NULL,
  note VARCHAR(500) NULL DEFAULT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by_user_id INT NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_delivery_route_rules_active (is_active, rule_type),
  KEY idx_delivery_route_rules_customer (customer_id),
  KEY idx_delivery_route_rules_driver_day (driver_id, day_of_week),
  CONSTRAINT fk_delivery_route_rules_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
  CONSTRAINT fk_delivery_route_rules_other FOREIGN KEY (other_customer_id) REFERENCES customers(id) ON DELETE CASCADE,
  CONSTRAINT fk_delivery_route_rules_driver FOREIGN KEY (driver_id) REFERENCES drivers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delivery_route_suggestions (
  id INT NOT NULL AUTO_INCREMENT,
  suggestion_key VARCHAR(191) NOT NULL,
  kind VARCHAR(32) NOT NULL,
  day_of_week TINYINT NULL DEFAULT NULL,
  driver_id INT NULL DEFAULT NULL,
  customer_id INT NULL DEFAULT NULL,
  minutes_saved INT NOT NULL DEFAULT 0,
  score INT NOT NULL DEFAULT 0,
  payload MEDIUMTEXT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'open',
  status_note VARCHAR(500) NULL DEFAULT NULL,
  snooze_until DATE NULL DEFAULT NULL,
  first_seen_at DATETIME NOT NULL,
  last_seen_at DATETIME NOT NULL,
  decided_at DATETIME NULL DEFAULT NULL,
  decided_by_user_id INT NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_delivery_route_suggestions_key (suggestion_key),
  KEY idx_delivery_route_suggestions_status (status, score),
  KEY idx_delivery_route_suggestions_driver_day (driver_id, day_of_week)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delivery_route_changes (
  id INT NOT NULL AUTO_INCREMENT,
  change_kind VARCHAR(32) NOT NULL,
  day_of_week TINYINT NULL DEFAULT NULL,
  driver_id INT NULL DEFAULT NULL,
  customer_id INT NULL DEFAULT NULL,
  delivery_date DATE NULL DEFAULT NULL,
  suggestion_id INT NULL DEFAULT NULL,
  before_json MEDIUMTEXT NULL,
  after_json MEDIUMTEXT NULL,
  minutes_before INT NULL DEFAULT NULL,
  minutes_after INT NULL DEFAULT NULL,
  summary VARCHAR(500) NOT NULL,
  user_id INT NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_delivery_route_changes_created (created_at),
  KEY idx_delivery_route_changes_driver_day (driver_id, day_of_week)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delivery_route_refreshes (
  id INT NOT NULL AUTO_INCREMENT,
  source VARCHAR(16) NOT NULL,
  signature CHAR(40) NOT NULL,
  open_count INT NOT NULL DEFAULT 0,
  new_count INT NOT NULL DEFAULT 0,
  duration_ms INT NOT NULL DEFAULT 0,
  refreshed_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_delivery_route_refreshes_at (refreshed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
