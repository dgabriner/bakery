-- One row per dated stop a manager moves between drivers (route command
-- center, claim #289).
--
-- Rows that share a change_set were one action: a single Move, a multi-move,
-- or a "Driver out today" split. Undo reverses one change_set on the server,
-- and only for stops still where that action put them. Undo sets undone_at
-- and keeps the row, so the history stays. A repeated submit with the same
-- change_set finds its rows and returns the first result instead of moving
-- again. Route rebuilds can read these rows to know a stop was placed by hand.
--
-- Route-only: nothing here touches quantities, prices or standing routes.
-- Plain CREATE: Staging and Live are MySQL. Code checks table_exists and
-- works without the table (no server Undo, no change history).

CREATE TABLE IF NOT EXISTS route_stop_changes (
  id BIGINT NOT NULL AUTO_INCREMENT,
  change_set CHAR(16) NOT NULL,
  delivery_date DATE NOT NULL,
  assignment_id INT NOT NULL,
  daily_order_id INT NOT NULL,
  customer_id INT NOT NULL,
  from_driver_id INT NULL DEFAULT NULL,
  to_driver_id INT NULL DEFAULT NULL,
  from_route_order INT NULL DEFAULT NULL,
  to_route_order INT NULL DEFAULT NULL,
  source VARCHAR(40) NOT NULL,
  changed_by_user_id INT NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  undone_at TIMESTAMP NULL DEFAULT NULL,
  undone_by_user_id INT NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_route_stop_changes_set_assignment (change_set, assignment_id),
  KEY idx_route_stop_changes_date_customer (delivery_date, customer_id),
  KEY idx_route_stop_changes_date_driver (delivery_date, to_driver_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
