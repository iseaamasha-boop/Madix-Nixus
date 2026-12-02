-- MADIX Guard database (MariaDB 10.3+ / MySQL 5.7+). All server times are Unix seconds (UTC);
-- device times (`t`) are Unix milliseconds. Statements are idempotent so the installer can re-run them.

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(64) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  totp_secret TEXT NULL,
  totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
  totp_last_step BIGINT NULL,
  created_at INT UNSIGNED NOT NULL,
  last_login_at INT UNSIGNED NULL,
  password_changed_at INT UNSIGNED NULL,
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS devices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  state VARCHAR(12) NOT NULL DEFAULT 'pending',
  secret TEXT NULL,
  stream BIGINT UNSIGNED NULL,
  settings_json TEXT NULL,
  status_json MEDIUMTEXT NULL,
  reported_mode VARCHAR(12) NULL,
  fcm_token TEXT NULL,
  manufacturer VARCHAR(64) NULL,
  model VARCHAR(64) NULL,
  android VARCHAR(16) NULL,
  sdk SMALLINT UNSIGNED NULL,
  app_version VARCHAR(32) NULL,
  app_build INT UNSIGNED NULL,
  battery TINYINT UNSIGNED NULL,
  charging TINYINT(1) NULL,
  network VARCHAR(12) NULL,
  last_seen_at INT UNSIGNED NULL,
  last_ip VARCHAR(45) NULL,
  last_lat DOUBLE NULL,
  last_lng DOUBLE NULL,
  last_acc FLOAT NULL,
  last_loc_t BIGINT NULL,
  stale_alerted_at INT UNSIGNED NULL,
  created_at INT UNSIGNED NOT NULL,
  paired_at INT UNSIGNED NULL,
  revoked_at INT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pairing_codes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id INT UNSIGNED NOT NULL,
  code_hash CHAR(64) NOT NULL,
  expires_at INT UNSIGNED NOT NULL,
  used_at INT UNSIGNED NULL,
  created_at INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_pairing_code (code_hash),
  KEY idx_pairing_device (device_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_nonces (
  device_id INT UNSIGNED NOT NULL,
  nonce VARCHAR(64) NOT NULL,
  created_at INT UNSIGNED NOT NULL,
  PRIMARY KEY (device_id, nonce),
  KEY idx_nonce_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin;

CREATE TABLE IF NOT EXISTS locations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id INT UNSIGNED NOT NULL,
  stream BIGINT UNSIGNED NOT NULL,
  seq BIGINT UNSIGNED NOT NULL,
  t BIGINT NOT NULL,
  lat DOUBLE NOT NULL,
  lng DOUBLE NOT NULL,
  acc FLOAT NULL,
  alt FLOAT NULL,
  spd FLOAT NULL,
  brg FLOAT NULL,
  prov VARCHAR(12) NULL,
  src VARCHAR(12) NULL,
  bat TINYINT UNSIGNED NULL,
  received_at INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_location_seq (device_id, stream, seq),
  KEY idx_location_time (device_id, t)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id INT UNSIGNED NOT NULL,
  stream BIGINT UNSIGNED NOT NULL,
  seq BIGINT UNSIGNED NOT NULL,
  t BIGINT NOT NULL,
  type VARCHAR(32) NOT NULL,
  data_json TEXT NULL,
  received_at INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_event_seq (device_id, stream, seq),
  KEY idx_event_time (device_id, t)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commands (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id INT UNSIGNED NOT NULL,
  type VARCHAR(24) NOT NULL,
  args_enc TEXT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  source VARCHAR(16) NOT NULL,
  source_ref VARCHAR(64) NULL,
  created_at INT UNSIGNED NOT NULL,
  sent_at INT UNSIGNED NULL,
  sent_count INT UNSIGNED NOT NULL DEFAULT 0,
  acked_at INT UNSIGNED NULL,
  expires_at INT UNSIGNED NOT NULL,
  result_json TEXT NULL,
  KEY idx_command_queue (device_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS photos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id INT UNSIGNED NOT NULL,
  command_id BIGINT UNSIGNED NULL,
  camera VARCHAR(8) NOT NULL,
  reason VARCHAR(12) NOT NULL,
  path VARCHAR(255) NOT NULL,
  size INT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  t BIGINT NOT NULL,
  received_at INT UNSIGNED NOT NULL,
  KEY idx_photo_time (device_id, t)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS telegram_chats (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  chat_id BIGINT NOT NULL,
  title VARCHAR(128) NULL,
  device_id INT UNSIGNED NULL,
  linked_at INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_telegram_chat (chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  k VARCHAR(64) NOT NULL PRIMARY KEY,
  v MEDIUMTEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  k VARCHAR(160) NOT NULL PRIMARY KEY,
  hits INT UNSIGNED NOT NULL,
  window_start INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  at INT UNSIGNED NOT NULL,
  actor VARCHAR(64) NOT NULL,
  action VARCHAR(64) NOT NULL,
  device_id INT UNSIGNED NULL,
  details TEXT NULL,
  ip VARCHAR(45) NULL,
  KEY idx_audit_time (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
