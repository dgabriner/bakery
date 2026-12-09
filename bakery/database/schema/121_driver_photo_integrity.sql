-- Photo integrity, stored once at upload (from #113, renumbered for #176).
-- #113 used 117, which main took for 117_login_audit_actions. This id comes
-- from scripts/next_schema_migration.php.
-- captured_at and capture_source are the capture columns that closed draft
-- #78 also proposed. Only this file adds them. GPS stays on latitude and
-- longitude. Old rows keep NULL sha256 and NULL flags, and readers treat that
-- as unflagged.
-- IF NOT EXISTS keeps a re-run, or a database that took #78's columns, safe.

ALTER TABLE driver_photos
  ADD COLUMN IF NOT EXISTS sha256 CHAR(64) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS integrity_flags JSON NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS captured_at DATETIME NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS capture_source VARCHAR(16) NULL DEFAULT NULL,
  ADD INDEX IF NOT EXISTS idx_driver_photos_sha256 (sha256);
