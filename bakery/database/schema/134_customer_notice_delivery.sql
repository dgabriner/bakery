-- Customer notice delivery: queue email instead of sending on the request,
-- remember the customer's language, and keep attempt/error on the notice row.
-- Code works before this file runs: missing columns fall back.
-- MySQL and MariaDB: plain ADD COLUMN, MODIFY, ADD INDEX. No IF NOT EXISTS.
-- Comments must not contain semicolons. The migration runner splits on them.

ALTER TABLE customer_notification_preferences
    ADD COLUMN locale VARCHAR(8) NULL DEFAULT NULL;

ALTER TABLE customer_notifications
    ADD COLUMN email_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0;

ALTER TABLE customer_notifications
    ADD COLUMN email_error VARCHAR(255) NULL DEFAULT NULL;

-- queued means waiting for the send script. off means the customer turned email off.
-- expired means older than 48 hours and never sent.
ALTER TABLE customer_notifications
    MODIFY COLUMN email_status ENUM('none','pending','queued','sent','failed','skipped','off','expired') NOT NULL DEFAULT 'none';

ALTER TABLE customer_notifications
    ADD INDEX idx_customer_notice_email_queue (email_status, created_at);
