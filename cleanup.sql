DELETE FROM mcpcube_operations WHERE created_at < UNIX_TIMESTAMP() - 2592000;
DELETE FROM mcpcube_audit_log WHERE created_at < UNIX_TIMESTAMP() - 7776000;
