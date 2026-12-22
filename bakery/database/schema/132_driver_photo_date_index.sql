-- Date lookups on driver photos (Route Summary, Photo Journey, My Route).
-- Baseline already indexes (driver_id, delivery_date) and customer_id alone.
-- These two indexes cover delivery_date and (customer_id, delivery_date).
-- Plain ALTER: Staging and Live are MySQL. Do not drop existing indexes;
-- Live index names may differ from the baseline. schema_migrations records
-- this id once. Do not re-run it.

ALTER TABLE driver_photos ADD INDEX idx_driver_photos_delivery_date (delivery_date);
ALTER TABLE driver_photos ADD INDEX idx_driver_photos_customer_date (customer_id, delivery_date);
