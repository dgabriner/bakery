-- Bakery Watcher (claim #304): a background reviewer that reads what the app
-- already records and writes running observations, questions and ideas.
--
-- There is no AI service on the server. Each rule in
-- includes/bakery_watcher_rules.php is plain SQL plus a few lines of PHP. The
-- Watcher only reads business tables. It writes only these four tables.
--
-- watcher_notes       one row per (rule, subject): what the Watcher noticed,
--                     the numbers behind it (params_json), and what the owner
--                     said about it (useful, done, not useful, snooze, answer).
--                     The text is rendered from lang keys watcher.r.<rule>.*
--                     at view time, so it reads in English or Spanish.
-- watcher_rule_state  one row per rule: when it last ran, how long it took,
--                     how often it fired, and whether the owner muted it.
-- watcher_runs        one row per pass (a tick from a page, a poll or the CLI).
-- watcher_journal     the Watcher's own reasoning log: each rule it checked in
--                     a pass, what it found, and what changed. Pruned after
--                     60 days.
--
-- Plain CREATE: Staging and Live are MySQL. The code checks table_exists and
-- shows "not installed yet" without these tables.

CREATE TABLE IF NOT EXISTS watcher_notes (
  id BIGINT NOT NULL AUTO_INCREMENT,
  rule_id VARCHAR(64) NOT NULL,
  subject_key VARCHAR(120) NOT NULL,
  domain VARCHAR(16) NOT NULL,
  kind VARCHAR(12) NOT NULL,
  severity TINYINT NOT NULL DEFAULT 1,
  params_json TEXT NULL,
  link VARCHAR(255) NULL DEFAULT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'open',
  first_seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at TIMESTAMP NULL DEFAULT NULL,
  changed_at TIMESTAMP NULL DEFAULT NULL,
  cleared_at TIMESTAMP NULL DEFAULT NULL,
  seen_count INT NOT NULL DEFAULT 1,
  feedback VARCHAR(12) NULL DEFAULT NULL,
  answer_text VARCHAR(1000) NULL DEFAULT NULL,
  feedback_by_user_id INT NULL DEFAULT NULL,
  feedback_at TIMESTAMP NULL DEFAULT NULL,
  snooze_until DATE NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_watcher_notes_rule_subject (rule_id, subject_key),
  KEY idx_watcher_notes_status_seen (status, last_seen_at),
  KEY idx_watcher_notes_changed (changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS watcher_rule_state (
  rule_id VARCHAR(64) NOT NULL,
  rule_version SMALLINT NOT NULL DEFAULT 1,
  last_run_at TIMESTAMP NULL DEFAULT NULL,
  last_ms INT NOT NULL DEFAULT 0,
  last_hits INT NOT NULL DEFAULT 0,
  last_error VARCHAR(255) NULL DEFAULT NULL,
  runs INT NOT NULL DEFAULT 0,
  fires INT NOT NULL DEFAULT 0,
  errors INT NOT NULL DEFAULT 0,
  muted TINYINT(1) NOT NULL DEFAULT 0,
  muted_by_user_id INT NULL DEFAULT NULL,
  muted_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (rule_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS watcher_runs (
  id BIGINT NOT NULL AUTO_INCREMENT,
  started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at TIMESTAMP NULL DEFAULT NULL,
  trigger_kind VARCHAR(12) NOT NULL DEFAULT 'page',
  rules_run SMALLINT NOT NULL DEFAULT 0,
  rules_skipped SMALLINT NOT NULL DEFAULT 0,
  notes_new SMALLINT NOT NULL DEFAULT 0,
  notes_changed SMALLINT NOT NULL DEFAULT 0,
  notes_reopened SMALLINT NOT NULL DEFAULT 0,
  notes_cleared SMALLINT NOT NULL DEFAULT 0,
  errors SMALLINT NOT NULL DEFAULT 0,
  total_ms INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_watcher_runs_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS watcher_journal (
  id BIGINT NOT NULL AUTO_INCREMENT,
  run_id BIGINT NOT NULL,
  occurred_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  rule_id VARCHAR(64) NOT NULL,
  outcome VARCHAR(10) NOT NULL,
  hits INT NOT NULL DEFAULT 0,
  ms INT NOT NULL DEFAULT 0,
  note_id BIGINT NULL DEFAULT NULL,
  detail VARCHAR(255) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_watcher_journal_time (occurred_at),
  KEY idx_watcher_journal_run (run_id),
  KEY idx_watcher_journal_rule (rule_id, occurred_at),
  KEY idx_watcher_journal_outcome (outcome, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
