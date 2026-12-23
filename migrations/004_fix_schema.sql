-- 004: Schema fixes
-- 1. 添加 risk_alerts.risk_level 索引（高频预警查询优化）
-- 2. 添加 marstacimab_records.updated_at 字段

-- 本迁移会在每次容器启动时运行，因此所有操作必须幂等。
SET @sql = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE `risk_alerts` ADD INDEX `idx_risk_level` (`risk_level`), ALGORITHM=INPLACE, LOCK=NONE',
        'SELECT 1'
    )
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'risk_alerts'
      AND INDEX_NAME = 'idx_risk_level'
);
PREPARE migration_stmt FROM @sql;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

SET @sql = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE `marstacimab_records` ADD COLUMN `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `injection_time`, ALGORITHM=INPLACE, LOCK=NONE',
        'SELECT 1'
    )
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'marstacimab_records'
      AND COLUMN_NAME = 'updated_at'
);
PREPARE migration_stmt FROM @sql;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;
