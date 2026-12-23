-- 005: 业务模型与数据完整性修复（可重复执行）

-- 医生主键统一为字符串标识，兼容既有数字 ID 和手机号 ID。
ALTER TABLE `doctors`
    MODIFY COLUMN `id` VARCHAR(11) NOT NULL COMMENT '医生ID（既有ID或手机号）';

ALTER TABLE `doctor_replies`
    MODIFY COLUMN `doctor_id` VARCHAR(11) NOT NULL COMMENT '回复医生ID';

-- 历史环境若已有重复回复，保留最新一条后再建立业务唯一约束。
DELETE old_reply
FROM `doctor_replies` old_reply
JOIN `doctor_replies` new_reply
  ON new_reply.`message_id` = old_reply.`message_id`
 AND new_reply.`id` > old_reply.`id`;

SET @sql = (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE `doctor_replies` ADD UNIQUE INDEX `uq_doctor_replies_message` (`message_id`)',
        'SELECT 1'
    )
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'doctor_replies'
      AND INDEX_NAME = 'uq_doctor_replies_message'
);
PREPARE migration_stmt FROM @sql;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

ALTER TABLE `patient_messages`
    MODIFY COLUMN `antibody` ENUM('yes','no') NOT NULL DEFAULT 'no' COMMENT '是否有抗体';

-- 新注册患者可能以手机号为主键，DICOM 表不能继续使用 INT。
ALTER TABLE `patient_dicom_images`
    MODIFY COLUMN `patient_id` VARCHAR(100) NOT NULL COMMENT '患者ID';

CREATE TABLE IF NOT EXISTS `message_image_uploads` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `path` VARCHAR(500) NOT NULL,
    `uploader_type` VARCHAR(20) NOT NULL,
    `uploader_id` VARCHAR(100) NOT NULL,
    `message_id` INT DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_message_image_path` (`path`),
    KEY `idx_message_image_owner` (`uploader_type`, `uploader_id`),
    KEY `idx_message_image_message` (`message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
