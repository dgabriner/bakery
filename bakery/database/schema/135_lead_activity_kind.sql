-- Lead activity kind for one-tap visit logging.
-- Sales records Visit, Call, Text, Sample left, No answer, or Not interested
-- on the lead page. kind is optional so older rows and code that runs before
-- this migration stay valid.
-- Plain ALTER TABLE ADD COLUMN: Staging and Live are MySQL.

ALTER TABLE lead_activity
  ADD COLUMN kind VARCHAR(16) NULL;
