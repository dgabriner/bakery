-- One small row per server request: page loads, form saves, API calls and
-- background jobs. Written once, at the end of the request, by
-- includes/request_log.php. The page_view beacon that login_audit.js already
-- sends fills the client_* columns for the same page load (matched by
-- req_token and the session), so browser timing costs no extra request.
--
-- Stored: user id, role, page, a named view or action, status, timing, error
-- id, and coarse device fields (phone/tablet/desktop, OS and browser family
-- with major version, network class, Save-Data). Never stored: query strings,
-- form values, IP address, the user agent string, names or phone numbers.
-- Rows older than 120 days are pruned in small batches.

CREATE TABLE IF NOT EXISTS request_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  occurred_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  req_token CHAR(12) NOT NULL,
  login_audit_id BIGINT NULL DEFAULT NULL,
  user_id INT NULL DEFAULT NULL,
  role VARCHAR(24) NOT NULL DEFAULT '',
  actor VARCHAR(10) NOT NULL DEFAULT 'anon',
  page VARCHAR(80) NOT NULL,
  view_key VARCHAR(40) NULL DEFAULT NULL,
  method VARCHAR(7) NOT NULL DEFAULT 'GET',
  kind VARCHAR(8) NOT NULL DEFAULT 'page',
  status SMALLINT UNSIGNED NOT NULL DEFAULT 200,
  server_ms INT UNSIGNED NOT NULL DEFAULT 0,
  mem_mb SMALLINT UNSIGNED NULL DEFAULT NULL,
  warnings SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(12) NULL DEFAULT NULL,
  error_id VARCHAR(16) NULL DEFAULT NULL,
  device VARCHAR(8) NOT NULL DEFAULT 'unknown',
  os VARCHAR(10) NOT NULL DEFAULT 'other',
  os_major SMALLINT UNSIGNED NULL DEFAULT NULL,
  browser VARCHAR(10) NOT NULL DEFAULT 'other',
  browser_major SMALLINT UNSIGNED NULL DEFAULT NULL,
  ect VARCHAR(8) NULL DEFAULT NULL,
  save_data TINYINT(1) NOT NULL DEFAULT 0,
  locale CHAR(2) NULL DEFAULT NULL,
  client_ttfb_ms INT UNSIGNED NULL DEFAULT NULL,
  client_dom_ms INT UNSIGNED NULL DEFAULT NULL,
  client_load_ms INT UNSIGNED NULL DEFAULT NULL,
  client_kb INT UNSIGNED NULL DEFAULT NULL,
  client_requests SMALLINT UNSIGNED NULL DEFAULT NULL,
  client_viewport_w SMALLINT UNSIGNED NULL DEFAULT NULL,
  client_mem_gb DECIMAL(4,2) NULL DEFAULT NULL,
  client_net VARCHAR(8) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_request_log_time (occurred_at),
  KEY idx_request_log_page (page, occurred_at),
  KEY idx_request_log_token (req_token),
  KEY idx_request_log_session (login_audit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
