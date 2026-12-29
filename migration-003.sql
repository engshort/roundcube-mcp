CREATE TABLE IF NOT EXISTS mcpcube_passkeys (
    credential_hash CHAR(64) CHARACTER SET ascii PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    enrollment CHAR(64) CHARACTER SET ascii NOT NULL,
    label VARCHAR(80) NOT NULL,
    record_json MEDIUMTEXT NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL,
    last_used BIGINT DEFAULT NULL,
    INDEX mcpcube_keys_user (user_id, enrollment)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mcpcube_challenges (
    challenge_hash CHAR(64) CHARACTER SET ascii PRIMARY KEY,
    expires BIGINT NOT NULL,
    INDEX mcpcube_challenges_expiry (expires)
) ENGINE=InnoDB;
