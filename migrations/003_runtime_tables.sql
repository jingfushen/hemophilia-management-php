-- Runtime DDL → Migration
-- 将原本在 PHP 运行时代建的表迁移到部署时创建
-- 配合 v3.4 安全更新

-- 1. 会话表（由 security.php 在运行时创建）
CREATE TABLE IF NOT EXISTS `sessions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `token` VARCHAR(128) NOT NULL UNIQUE,
    `user_id` VARCHAR(100) NOT NULL,
    `login_type` VARCHAR(20) NOT NULL COMMENT 'patient|doctor|admin',
    `ip_address` VARCHAR(45) NOT NULL,
    `user_agent` VARCHAR(500) DEFAULT '',
    `created_at` DATETIME NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `last_activity` DATETIME NOT NULL,
    INDEX `idx_token` (`token`),
    INDEX `idx_user` (`user_id`, `login_type`),
    INDEX `idx_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. 出血报告表（由 doctor-management/api/bleeding_report.php 运行时创建）
CREATE TABLE IF NOT EXISTS `bleeding_reports` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `patient_id` VARCHAR(11) NOT NULL,
    `doctor_id` VARCHAR(11) DEFAULT NULL,
    `report_data` JSON DEFAULT NULL,
    `summary` TEXT DEFAULT NULL,
    `report_type` VARCHAR(50) DEFAULT 'bleeding',
    `status` VARCHAR(20) DEFAULT 'active',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_patient` (`patient_id`),
    INDEX `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. 出血风险分析表（由 doctor-management/api/bleeding_risk_analysis.php 运行时创建）
CREATE TABLE IF NOT EXISTS `bleeding_risk_analyses` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `patient_id` VARCHAR(11) NOT NULL,
    `report_id` INT DEFAULT NULL,
    `risk_level` VARCHAR(20) DEFAULT 'medium',
    `analysis_data` JSON DEFAULT NULL,
    `recommendations` TEXT DEFAULT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_patient` (`patient_id`),
    INDEX `idx_risk` (`risk_level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
