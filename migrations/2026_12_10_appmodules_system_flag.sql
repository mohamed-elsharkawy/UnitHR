-- UnitHR migration: 2026-12-10
-- Adds the `system` flag to uhr_appmodules.
--
-- A system module cannot be disabled from the Application Modules screen
-- (it is defined by 'system' => true in modules/<folder>/info.php).
-- Existing data is preserved; the column is added only if it is missing.
--
-- Run once against the application database:
--   mysql -u root -p unithr < migrations/2026_12_10_appmodules_system_flag.sql

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'uhr_appmodules'
    AND COLUMN_NAME = 'system'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE `uhr_appmodules` ADD COLUMN `system` tinyint(1) NOT NULL DEFAULT 0 AFTER `enabled`',
  'SELECT ''uhr_appmodules.system already exists'' AS note'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- System modules (can never be disabled).
UPDATE `uhr_appmodules`
   SET `system` = 1
 WHERE `modulefolder` IN ('users','userprofile','permissions','home',
                          'accesslog','appmodules','ess','notifications','reports');

-- Everything else stays a regular, disableable module.
UPDATE `uhr_appmodules`
   SET `system` = 0
 WHERE `modulefolder` NOT IN ('users','userprofile','permissions','home',
                              'accesslog','appmodules','ess','notifications','reports');
