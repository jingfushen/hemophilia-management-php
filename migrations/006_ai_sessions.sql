-- 006: 患者 AI 多会话、消息持久化与软删除

CREATE TABLE IF NOT EXISTS `ai_sessions` (
    `id` CHAR(36) NOT NULL,
    `owner_user_id` VARCHAR(100) NOT NULL,
    `owner_login_type` VARCHAR(20) NOT NULL,
    `title` VARCHAR(100) NOT NULL DEFAULT '新对话',
    `summary` MEDIUMTEXT NULL,
    `summary_through_message_id` BIGINT UNSIGNED NULL,
    `status` ENUM('active','deleted') NOT NULL DEFAULT 'active',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ai_sessions_owner_updated` (`owner_user_id`, `owner_login_type`, `status`, `updated_at`),
    KEY `idx_ai_sessions_deleted_at` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='AI 助手持久化会话，不与登录 sessions 表混用';

CREATE TABLE IF NOT EXISTS `ai_messages` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_id` CHAR(36) NOT NULL,
    `role` ENUM('user','assistant','tool') NOT NULL,
    `content` LONGTEXT NULL,
    `status` ENUM('generating','completed','failed') NOT NULL DEFAULT 'completed',
    `attachments_json` JSON NULL,
    `tool_metadata_json` JSON NULL,
    `route_source` VARCHAR(20) NULL,
    `route_groups_json` JSON NULL,
    `knowledge_hashes_json` JSON NULL,
    `model_usage_json` JSON NULL,
    `error_message` VARCHAR(500) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ai_messages_session_id` (`session_id`, `id`),
    KEY `idx_ai_messages_session_status` (`session_id`, `status`, `id`),
    CONSTRAINT `fk_ai_messages_session`
        FOREIGN KEY (`session_id`) REFERENCES `ai_sessions` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='AI 助手会话消息及最小化可观测元数据';
