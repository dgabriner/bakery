-- Owner setting for "Left from yesterday" copies.
-- 1 (default): copy a stop only when the driver marked it not delivered
--    (daily_order_assignments.delivery_status = failed), or a manager
--    stored a carry request for that stop. Stops nobody closed are not copied.
-- 0: previous rule. Open stops on a route where the driver recorded at least
--    one outcome are copied. A not-delivered stop is not copied.
-- schema_migrations tracks apply-once; do not re-run after recorded.
-- Plain ADD COLUMN so MySQL on Staging and Live accepts the file.

ALTER TABLE route_load_settings
  ADD COLUMN carry_only_real_misses TINYINT(1) NOT NULL DEFAULT 1;
