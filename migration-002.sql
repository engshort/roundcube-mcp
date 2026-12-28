CREATE TABLE IF NOT EXISTS mcpcube_operations (
  op_id CHAR(64) PRIMARY KEY,
  account_id INT UNSIGNED NOT NULL,
  tool VARCHAR(64) NOT NULL,
  fingerprint CHAR(64) NOT NULL,
  outcome VARCHAR(24) NOT NULL,
  receipt MEDIUMTEXT,
  created_at BIGINT NOT NULL
);
CREATE INDEX IF NOT EXISTS mcpcube_ops_created ON mcpcube_operations(created_at);
CREATE TABLE IF NOT EXISTS mcpcube_audit_log (
  account_id INT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  tool VARCHAR(64) NOT NULL,
  op_id CHAR(64) NOT NULL,
  outcome VARCHAR(24) NOT NULL,
  created_at BIGINT NOT NULL
);
CREATE INDEX IF NOT EXISTS mcpcube_audit_created ON mcpcube_audit_log(created_at);
