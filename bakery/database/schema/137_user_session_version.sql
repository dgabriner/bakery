-- Staff session version (loop 22).
--
-- Each staff row carries a session version. Sign-in stores that number.
-- Deactivate, reactivate, role change, sign-in code change, and Sign out
-- everywhere raise it, so older sessions stop working.
--
-- Plain ALTER: Staging and Live are MySQL. schema_migrations records this
-- id once. Do not re-run it.
-- Code checks column_exists and keeps the previous session check when the
-- column is missing. Existing sessions without a stored version adopt the
-- current number on their next request, so deploy does not sign anyone out.

ALTER TABLE users
  ADD COLUMN session_version INT NOT NULL DEFAULT 1;
