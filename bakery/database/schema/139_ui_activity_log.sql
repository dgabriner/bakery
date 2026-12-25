-- How each signed-in person uses each screen, written by includes/ui_activity_log.php
-- from the beacon includes/login_audit.js already sends (no extra page requests).
--
-- ui_page_views: one row per page view. Time the screen was on, time the person
-- was actually using it, how far they scrolled, taps, form starts and saves, and
-- friction signals: repeated angry taps, taps that changed nothing, slow taps,
-- pinch zoom, sideways scroll, offline time. Updated in place each time the
-- phone hides the page (a driver switching to Maps) and when it leaves.
--
-- ui_events: the taps and form steps inside a page view, in order. A control is
-- named by its developer-written id, name, data attribute or class, never by
-- its text. label_hash is a 32-bit FNV-1a of the visible button label with
-- digits removed; the report turns it back into the UI string from lang/*.php,
-- and anything else (a customer name on a button) stays an unreadable number.
--
-- Never stored: typed text, field values, quantities, names, phone numbers,
-- query strings, IP address, the user agent string.

CREATE TABLE IF NOT EXISTS ui_page_views (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  view_id CHAR(12) NOT NULL,
  login_audit_id BIGINT NOT NULL,
  user_id INT NULL DEFAULT NULL,
  role VARCHAR(24) NOT NULL DEFAULT '',
  page VARCHAR(80) NOT NULL,
  view_key VARCHAR(40) NULL DEFAULT NULL,
  req_token CHAR(12) NULL DEFAULT NULL,
  opened_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL,
  nav_type VARCHAR(12) NULL DEFAULT NULL,
  from_page VARCHAR(80) NULL DEFAULT NULL,
  exit_kind VARCHAR(12) NULL DEFAULT NULL,
  exit_to VARCHAR(80) NULL DEFAULT NULL,
  visible_ms INT UNSIGNED NOT NULL DEFAULT 0,
  active_ms INT UNSIGNED NOT NULL DEFAULT 0,
  hidden_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  max_scroll_pct TINYINT UNSIGNED NOT NULL DEFAULT 0,
  taps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  rage_taps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  dead_taps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  slow_taps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  worst_tap_ms INT UNSIGNED NULL DEFAULT NULL,
  form_starts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  form_submits SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  invalid_fields SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  js_errors SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  offline_ms INT UNSIGNED NOT NULL DEFAULT 0,
  zoom_pct SMALLINT UNSIGNED NULL DEFAULT NULL,
  overflow_px SMALLINT UNSIGNED NULL DEFAULT NULL,
  viewport_w SMALLINT UNSIGNED NULL DEFAULT NULL,
  viewport_h SMALLINT UNSIGNED NULL DEFAULT NULL,
  orientation CHAR(1) NULL DEFAULT NULL,
  dark TINYINT(1) NOT NULL DEFAULT 0,
  standalone TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ui_page_views_view (login_audit_id, view_id),
  KEY idx_ui_page_views_time (opened_at),
  KEY idx_ui_page_views_user (user_id, opened_at),
  KEY idx_ui_page_views_page (page, opened_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ui_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  occurred_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  login_audit_id BIGINT NOT NULL,
  view_id CHAR(12) NOT NULL,
  user_id INT NULL DEFAULT NULL,
  page VARCHAR(80) NOT NULL,
  kind VARCHAR(12) NOT NULL,
  target VARCHAR(80) NOT NULL DEFAULT '',
  region VARCHAR(40) NULL DEFAULT NULL,
  label_hash INT UNSIGNED NULL DEFAULT NULL,
  to_page VARCHAR(80) NULL DEFAULT NULL,
  value_ms INT UNSIGNED NULL DEFAULT NULL,
  at_ms INT UNSIGNED NOT NULL DEFAULT 0,
  x_pct TINYINT UNSIGNED NULL DEFAULT NULL,
  y_pct TINYINT UNSIGNED NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_ui_events_view (login_audit_id, view_id),
  KEY idx_ui_events_page (page, occurred_at),
  KEY idx_ui_events_user (user_id, occurred_at),
  KEY idx_ui_events_time (occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
