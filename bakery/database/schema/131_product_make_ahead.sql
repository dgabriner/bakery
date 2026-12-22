-- Make-ahead baking (loop 03, claim #237).
--
-- Some products (cookies, puercos, and others) are baked one day for several
-- delivery days, not only for the next delivery. 0 keeps today's behaviour:
-- the bake list is demand for exactly one delivery date. N from 1 to 6 means
-- a bake covers the next delivery day and N further delivery days
-- (N = 2 pools 3 delivery days). The Products form is the only writer.
-- Every product ships at 0. Which products get N > 0 is an owner decision.
--
-- owner-approved-core-column: products.make_ahead_days
-- The loop prompt assigns this column on products.
--
-- Plain ALTER: the hosted database is MySQL, which has no ADD COLUMN IF NOT EXISTS.
-- schema_migrations records this id once. Do not re-run it.
-- Code checks column_exists and treats a missing column as 0.

ALTER TABLE products
  ADD COLUMN make_ahead_days TINYINT UNSIGNED NOT NULL DEFAULT 0;
