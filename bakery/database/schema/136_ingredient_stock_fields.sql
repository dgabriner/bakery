-- Ingredient stock fields for baker counts and receipts (loop 14).
--
-- counted_at / counted_by_user_id record who last counted a row and when.
-- name_es is the Spanish name bakers see. item_kind lets packaging (bags,
-- boxes, trays) live in the same table as recipe ingredients.
--
-- Plain ALTER: Staging and Live are MySQL. Code checks column_exists and
-- keeps working before this file runs. schema_migrations records this id once.
-- Do not re-run it.

ALTER TABLE ingredients ADD COLUMN counted_at DATETIME NULL;
ALTER TABLE ingredients ADD COLUMN counted_by_user_id INT NULL;
ALTER TABLE ingredients ADD COLUMN name_es VARCHAR(100) NULL;
ALTER TABLE ingredients ADD COLUMN item_kind VARCHAR(16) NOT NULL DEFAULT 'ingredient';
