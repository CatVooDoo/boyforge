-- После 20261101_checkout.sql. NULL сохраняет неограниченное применение.
SET @bf_limit_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promocodes' AND COLUMN_NAME = 'activation_limit'
), 'SELECT 1', 'ALTER TABLE promocodes ADD COLUMN activation_limit INT UNSIGNED NULL');
PREPARE bf_limit_stmt FROM @bf_limit_sql;
EXECUTE bf_limit_stmt;
DEALLOCATE PREPARE bf_limit_stmt;
SET @bf_limit_sql = NULL;
