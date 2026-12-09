-- Photo integrity, stored once at upload (from #113, renumbered for #176).
-- #113 used 117, which main took for 117_login_audit_actions. This id comes
-- from scripts/next_schema_migration.php.
-- captured_at and capture_source are the capture columns that closed draft
-- #78 also proposed. Only this file adds them, and #78's columns never
-- reached Staging or Live. GPS stays on latitude and longitude. Old rows keep
-- NULL sha256 and NULL flags, and readers treat that as unflagged.
-- Plain ALTER: the hosted database is MySQL, which has no ADD COLUMN IF NOT
-- EXISTS. schema_migrations records this id once. Do not re-run it.

ALTER TABLE driver_photos
  ADD COLUMN sha256 CHAR(64) NULL DEFAULT NULL,
  ADD COLUMN integrity_flags JSON NULL DEFAULT NULL,
  ADD COLUMN captured_at DATETIME NULL DEFAULT NULL,
  ADD COLUMN capture_source VARCHAR(16) NULL DEFAULT NULL,
  ADD INDEX idx_driver_photos_sha256 (sha256);
