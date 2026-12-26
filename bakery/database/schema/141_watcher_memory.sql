-- Bakery Watcher memory (claim #306): what the Watcher said at the time, how
-- sure it is, what the owner taught it, and who has looked at what.
--
-- Watcher-owned tables only. No business table changes, no role changes.
--
-- watcher_notes, new columns:
--   evidence        verified | estimate | missing | opportunity | question | context
--   amount, pieces  the money (booked prices) and physical pieces one finding is about
--   act_by          the operating date the finding concerns, when it is about one day
--   entities        "customer:12 driver:3 day:2026-12-26": ids only, for grouping
--   cleared_reason  gone (the condition went away), overflow (still true but past
--                   the routine's limit), retired (routine removed), explained
--                   (an owner rule now covers it)
--   work_state      acknowledged | investigating | waiting: a person is on it
--   rev             bumped by every person's action, so two managers cannot
--                   overwrite each other without seeing it
--   answer_choice   the structured answer to a question
--   answered_params_json  the numbers when the owner answered, so a later change
--                   in the evidence can be pointed out
--   knowledge_id    the owner rule that currently explains this note
--   reopen_count    how many times it came back after clearing or Done
--   rule_version    the routine version that last wrote it
-- watcher_journal, new columns: the numbers each event showed at the time
--   (params_json, prev_params_json), its severity and routine version, and the
--   person behind owner actions.
-- watcher_rule_state: last_shown (findings kept after the limit), last_ok_at
--   (last successful check), last_nodata (the source had no data).
-- watcher_runs: rules_due and status (complete, partial, errors, stopped).
-- watcher_feedback: every vote with its reason and who gave it.
-- watcher_knowledge: owner explanations from a fixed list of kinds. Free text
--   is kept for people to read only. Nothing in it is executed.
-- watcher_user_state: what each person had seen on their last visit.
--
-- Plain ALTER and CREATE: Staging and Live are MySQL. The code checks
-- column_exists and keeps working before this file runs. schema_migrations
-- records this id once. Do not re-run it.

ALTER TABLE watcher_notes ADD COLUMN evidence VARCHAR(12) NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN amount DECIMAL(12,2) NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN pieces INT NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN act_by DATE NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN entities VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN cleared_reason VARCHAR(12) NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN work_state VARCHAR(14) NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN work_by_user_id INT NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN work_at TIMESTAMP NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN rev INT NOT NULL DEFAULT 0;
ALTER TABLE watcher_notes ADD COLUMN answer_choice VARCHAR(16) NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN answered_params_json TEXT NULL;
ALTER TABLE watcher_notes ADD COLUMN knowledge_id BIGINT NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD COLUMN reopen_count INT NOT NULL DEFAULT 0;
ALTER TABLE watcher_notes ADD COLUMN rule_version SMALLINT NULL DEFAULT NULL;
ALTER TABLE watcher_notes ADD KEY idx_watcher_notes_act_by (act_by);

ALTER TABLE watcher_journal ADD COLUMN params_json TEXT NULL;
ALTER TABLE watcher_journal ADD COLUMN prev_params_json TEXT NULL;
ALTER TABLE watcher_journal ADD COLUMN severity TINYINT NULL DEFAULT NULL;
ALTER TABLE watcher_journal ADD COLUMN rule_version SMALLINT NULL DEFAULT NULL;
ALTER TABLE watcher_journal ADD COLUMN user_id INT NULL DEFAULT NULL;
ALTER TABLE watcher_journal ADD KEY idx_watcher_journal_note (note_id, id);

ALTER TABLE watcher_rule_state ADD COLUMN last_shown INT NULL DEFAULT NULL;
ALTER TABLE watcher_rule_state ADD COLUMN last_ok_at TIMESTAMP NULL DEFAULT NULL;
ALTER TABLE watcher_rule_state ADD COLUMN last_nodata VARCHAR(255) NULL DEFAULT NULL;

ALTER TABLE watcher_runs ADD COLUMN rules_due SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE watcher_runs ADD COLUMN status VARCHAR(10) NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS watcher_feedback (
  id BIGINT NOT NULL AUTO_INCREMENT,
  note_id BIGINT NULL DEFAULT NULL,
  rule_id VARCHAR(64) NOT NULL,
  subject_key VARCHAR(120) NULL DEFAULT NULL,
  user_id INT NULL DEFAULT NULL,
  user_role VARCHAR(24) NULL DEFAULT NULL,
  action VARCHAR(16) NOT NULL,
  reason VARCHAR(16) NULL DEFAULT NULL,
  scope VARCHAR(10) NOT NULL DEFAULT 'note',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_watcher_feedback_rule (rule_id, created_at),
  KEY idx_watcher_feedback_note (note_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS watcher_knowledge (
  id BIGINT NOT NULL AUTO_INCREMENT,
  kind VARCHAR(24) NOT NULL,
  scope_type VARCHAR(12) NOT NULL,
  scope_id VARCHAR(120) NOT NULL DEFAULT '',
  rule_id VARCHAR(64) NULL DEFAULT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'proposed',
  valid_from DATE NULL DEFAULT NULL,
  valid_until DATE NULL DEFAULT NULL,
  note_text VARCHAR(1000) NULL DEFAULT NULL,
  source_note_id BIGINT NULL DEFAULT NULL,
  basis_json TEXT NULL,
  proposed_by_user_id INT NULL DEFAULT NULL,
  proposed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  confirmed_by_user_id INT NULL DEFAULT NULL,
  confirmed_at TIMESTAMP NULL DEFAULT NULL,
  revoked_by_user_id INT NULL DEFAULT NULL,
  revoked_at TIMESTAMP NULL DEFAULT NULL,
  rev INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_watcher_knowledge_scope (scope_type, scope_id, status),
  KEY idx_watcher_knowledge_status (status, valid_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS watcher_user_state (
  user_id INT NOT NULL,
  seen_event_id BIGINT NOT NULL DEFAULT 0,
  seen_at TIMESTAMP NULL DEFAULT NULL,
  prev_event_id BIGINT NOT NULL DEFAULT 0,
  prev_seen_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
