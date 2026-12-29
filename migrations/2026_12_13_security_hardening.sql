-- UnitHR migration 2026-12-13: security hardening
--
-- 1) OTP verification codes become single-use per account (otp_last_step).
-- 2) Rotate every persistent API token. The previous values started as the
--    account rguid and the schema dump was reachable over HTTP, so they must
--    be considered compromised. Users can read their new token in My Profile.
--
-- Run once against the application database:
--   mysql -u root -p unithr < migrations/2026_12_13_security_hardening.sql

-- 1) otp_last_step column (added only if missing)
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'uhr_users'
    AND COLUMN_NAME = 'otp_last_step'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE `uhr_users` ADD COLUMN `otp_last_step` int DEFAULT NULL AFTER `otp_enabled`',
  'SELECT ''uhr_users.otp_last_step already exists'' AS note'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2) Rotate API tokens (SHA2(UUID(),256) is evaluated per row -> unique 64-char hex)
UPDATE `uhr_users` SET `api_token` = SHA2(UUID(), 256);
