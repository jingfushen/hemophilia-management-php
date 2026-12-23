-- 注意：本文件中所有业务数据（INSERT 语句）已移除，仅保留表结构，避免公开个人健康信息。
-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- 主机： localhost
-- 生成日期： 2026-04-10 11:18:48
-- 服务器版本： 5.7.44
-- PHP 版本： 7.4.33

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- 数据库： `hemophilia_db`
--

DELIMITER $$
--
-- 存储过程
--
CREATE DEFINER=`root`@`localhost` PROCEDURE `CalculateCurrentActivity` (IN `p_patient_id` INT, IN `p_injection_time` DATETIME, IN `p_injection_dosage` DECIMAL(8,2), OUT `p_calculated_activity` DECIMAL(5,2))   BEGIN
            DECLARE v_baseline_activity DECIMAL(5,2);
            DECLARE v_half_life DECIMAL(5,2);
            DECLARE v_recovery_rate DECIMAL(5,2);
            DECLARE v_weight DECIMAL(5,2);
            DECLARE v_last_injection_time DATETIME;
            DECLARE v_last_post_activity DECIMAL(5,2);
            DECLARE v_hours_diff DECIMAL(10,2);
            DECLARE v_decay_factor DECIMAL(10,4);

            SELECT baseline_activity, half_life, recovery_rate, weight
            INTO v_baseline_activity, v_half_life, v_recovery_rate, v_weight
            FROM patients WHERE id = p_patient_id;

            SELECT injection_time, post_injection_activity
            INTO v_last_injection_time, v_last_post_activity
            FROM injection_records
            WHERE patient_id = p_patient_id
            ORDER BY injection_time DESC LIMIT 1;

            SET v_hours_diff = TIMESTAMPDIFF(MINUTE, v_last_injection_time, p_injection_time) / 60.0;
            SET v_decay_factor = POW(2, v_hours_diff / v_half_life);

            SET p_calculated_activity =
                v_baseline_activity +
                (p_injection_dosage * v_recovery_rate / v_weight) +
                (v_last_post_activity / v_decay_factor) -
                v_baseline_activity;

            IF p_calculated_activity > 100 THEN SET p_calculated_activity = 100;
            ELSEIF p_calculated_activity < 0 THEN SET p_calculated_activity = 0;
            END IF;
        END$$

DELIMITER ;

-- --------------------------------------------------------

--
-- 表的结构 `admins`
--

CREATE TABLE `admins` (
  `id` int NOT NULL COMMENT '管理员ID',
  `username` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '管理员账号',
  `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '密码',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '管理员姓名',
  `role` enum('super_admin','doctor','nurse') COLLATE utf8mb4_unicode_ci DEFAULT 'doctor' COMMENT '角色',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='管理员表';

--
-- 转存表中的数据 `admins`
--

-- --------------------------------------------------------

--
-- 表的结构 `adverse_event_reports`
--

CREATE TABLE `adverse_event_reports` (
  `id` int NOT NULL,
  `patient_id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL,
  `surgery_monitoring_id` int DEFAULT NULL,
  `content` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `severity` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'medium',
  `need_doctor_intervention` tinyint NOT NULL DEFAULT '0',
  `source_type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'manual',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 表的结构 `api_request_logs`
--

CREATE TABLE `api_request_logs` (
  `id` bigint UNSIGNED NOT NULL,
  `api_endpoint` varchar(255) NOT NULL,
  `method` varchar(10) NOT NULL,
  `response_time_ms` decimal(10,2) NOT NULL,
  `status_code` int NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- 表的结构 `bleeding_event_reports`
--

CREATE TABLE `bleeding_event_reports` (
  `id` int NOT NULL,
  `patient_id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL,
  `injection_record_id` int NOT NULL,
  `report_link` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `report_type` enum('low_risk_bleeding','auto_detected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'low_risk_bleeding',
  `bleeding_site` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `bleeding_side` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `factor_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `injection_dosage` decimal(10,2) DEFAULT NULL,
  `post_injection_activity` decimal(5,2) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 表的结构 `doctors`
--

CREATE TABLE `doctors` (
  `id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '医生ID（手机号）',
  `phone` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '手机号（登录账号）',
  `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '密码（哈希加密存储）',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '医生姓名',
  `hospital` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '隶属医院',
  `department` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '科室',
  `status` tinyint DEFAULT '1' COMMENT '账号状态（0=禁用，1=启用）',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '注册时间',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='医生信息表';

--
-- 转存表中的数据 `doctors`
--

-- --------------------------------------------------------

--
-- 表的结构 `doctor_invites`
--

CREATE TABLE `doctor_invites` (
  `id` int NOT NULL,
  `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `hospital` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `department` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `used_doctor_id` varchar(11) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- 转存表中的数据 `doctor_invites`
--

-- --------------------------------------------------------

--
-- 表的结构 `doctor_replies`
--

CREATE TABLE `doctor_replies` (
  `id` int NOT NULL COMMENT '回复ID',
  `message_id` int NOT NULL COMMENT '关联的留言ID（外键）',
  `doctor_id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '回复医生ID（手机号）',
  `reply_content` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '回复内容',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '回复时间',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='医生回复表';

-- --------------------------------------------------------

--
-- 表的结构 `marstacimab_records`
--

CREATE TABLE `marstacimab_records` (
  `id` int UNSIGNED NOT NULL,
  `patient_id` varchar(50) NOT NULL,
  `drug_spec_mg` int NOT NULL DEFAULT '150',
  `injection_time` datetime NOT NULL,
  `is_protected` tinyint DEFAULT '1',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- 转存表中的数据 `marstacimab_records`
--

-- --------------------------------------------------------

--
-- 表的结构 `injection_records`
--

CREATE TABLE `injection_records` (
  `id` int NOT NULL COMMENT '记录ID',
  `patient_id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '患者ID（手机号）',
  `injection_time` datetime NOT NULL COMMENT '注射时间',
  `injection_dosage` decimal(8,2) NOT NULL COMMENT '注射剂量（IU）',
  `factor_type` enum('VIII','VIII_RECOMB','IX','IX_RECOMB','VWF') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '因子类型（VIII、VIII重组、IX、IX重组、VWF）',
  `current_activity` decimal(5,2) DEFAULT NULL COMMENT '注射后当前活性（%）',
  `post_injection_activity` decimal(5,2) DEFAULT NULL COMMENT '注射后活性（%）',
  `injection_site` enum('规律性替代治疗','出血后治疗','围手术期治疗') COLLATE utf8mb4_unicode_ci DEFAULT '规律性替代治疗' COMMENT '注射部位（治疗类型）',
  `notes` text COLLATE utf8mb4_unicode_ci COMMENT '备注说明',
  `recorded_by` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '记录人员',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '记录创建时间',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  `bleeding_site` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '出血部位：肩、肘、腕、髋、膝、踝、髂腰肌、其他肌肉',
  `bleeding_side` varchar(4) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '出血侧：左、右'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='注射记录表';

--
-- 转存表中的数据 `injection_records`
--

-- --------------------------------------------------------

--
-- 表的结构 `login_attempts`
--

CREATE TABLE `login_attempts` (
  `id` int NOT NULL,
  `identifier` varchar(100) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `created_at` datetime NOT NULL,
  `locked_until` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- 转存表中的数据 `login_attempts`
--

-- --------------------------------------------------------

--
-- 表的结构 `login_logs`
--

CREATE TABLE `login_logs` (
  `id` int NOT NULL,
  `user_type` enum('patient','admin','doctor') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '用户类型',
  `user_id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '用户ID（手机号）',
  `login_time` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '登录时间',
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'IP地址',
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '浏览器信息',
  `status` enum('success','failed') COLLATE utf8mb4_unicode_ci DEFAULT 'success' COMMENT '登录状态'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='登录日志表';

--
-- 转存表中的数据 `login_logs`
--

-- --------------------------------------------------------

--
-- 表的结构 `patients`
--

CREATE TABLE `patients` (
  `id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '患者ID（手机号）',
  `phone` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '手机号（登录账号）',
  `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '密码（哈希加密存储）',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '患者姓名',
  `gender` enum('male','female') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '性别',
  `age` int NOT NULL COMMENT '年龄',
  `hemophilia_type` enum('A','B','VWD') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '血友病类型',
  `province` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '省份',
  `city` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '城市',
  `half_life` decimal(5,2) DEFAULT NULL COMMENT '半衰期（小时）',
  `recovery_rate` decimal(5,2) DEFAULT NULL COMMENT '回收率（%）',
  `inhibitor` tinyint NOT NULL DEFAULT '0' COMMENT '是否有抑制物（0=无，1=有）',
  `baseline_activity` decimal(5,2) NOT NULL COMMENT '基础活性（%）',
  `weight` decimal(5,2) NOT NULL COMMENT '体重（kg）',
  `registration_date` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '注册时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='患者信息表';

--
-- 转存表中的数据 `patients`
--

-- --------------------------------------------------------

--
-- 表的结构 `patient_activity`
--

CREATE TABLE `patient_activity` (
  `id` int NOT NULL COMMENT '记录ID',
  `patient_id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '患者ID（手机号）',
  `current_activity` decimal(5,2) NOT NULL COMMENT '当前活性（%）',
  `measured_time` datetime NOT NULL COMMENT '测量时间',
  `measurement_method` enum('laboratory','estimate') COLLATE utf8mb4_unicode_ci DEFAULT 'laboratory' COMMENT '测量方式（实验室检测/估算）',
  `notes` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '备注',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '记录创建时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='患者当前活性表';

-- --------------------------------------------------------

--
-- 表的结构 `patient_dicom_images`
--

CREATE TABLE `patient_dicom_images` (
  `id` int NOT NULL COMMENT '记录ID',
  `patient_id` int NOT NULL COMMENT '患者ID（自增主键）',
  `study_instance_uid` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'DICOM Study Instance UID',
  `series_instance_uid` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'DICOM Series Instance UID',
  `sop_instance_uid` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'DICOM SOP Instance UID',
  `folder_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '文件夹名称（上传时的文件夹名）',
  `file_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '原始文件名',
  `file_path` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '服务器存储路径',
  `file_size` bigint DEFAULT '0' COMMENT '文件大小（字节）',
  `file_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT 'dicom' COMMENT '文件类型（dicom/jpg/png等）',
  `modality` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '影像模式（CT/MR/CR/DR/US等）',
  `patient_name_dicom` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'DICOM中的患者姓名',
  `study_date` date DEFAULT NULL COMMENT '检查日期',
  `study_description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '检查描述',
  `series_description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '序列描述',
  `institution_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '医疗机构名称',
  `upload_batch_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '上传批次ID（同一次上传的文件共用）',
  `status` enum('active','deleted') COLLATE utf8mb4_unicode_ci DEFAULT 'active' COMMENT '文件状态',
  `notes` text COLLATE utf8mb4_unicode_ci COMMENT '备注说明',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '上传时间',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='患者DICOM影像存储表';

--
-- 转存表中的数据 `patient_dicom_images`
--

-- --------------------------------------------------------

--
-- 表的结构 `patient_messages`
--

CREATE TABLE `patient_messages` (
  `id` int NOT NULL COMMENT '留言ID',
  `patient_id` varchar(11) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '关联的患者ID（外键，可为空，支持游客留言）',
  `patient_name` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '患者姓名',
  `phone` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '联系电话',
  `age` int NOT NULL COMMENT '年龄',
  `province` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '省份',
  `city` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '城市',
  `antibody` enum('yes','no') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'no' COMMENT '是否有抗体',
  `department` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '咨询科室（血液内科/关节与运动医学科/康复科/普通外科/牙科/心理与精神科/神经内科或外科）',
  `medical_insurance_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT '',
  `content` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '留言内容',
  `images` json DEFAULT NULL COMMENT '图片URL数组（JSON格式）',
  `dicom_batch_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'DICOM影像批次ID',
  `status` enum('pending','replied','withdrawn') COLLATE utf8mb4_unicode_ci DEFAULT 'pending' COMMENT '留言状态（pending=待回复, replied=已回复, withdrawn=已撤回）',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='患者留言表';

--
-- 转存表中的数据 `patient_messages`
--

-- --------------------------------------------------------

--
-- 表的结构 `query_cache`
--

CREATE TABLE `query_cache` (
  `cache_key` varchar(255) NOT NULL,
  `cache_data` longtext NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` timestamp NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- 表的结构 `risk_alerts`
--

CREATE TABLE `risk_alerts` (
  `id` int NOT NULL,
  `patient_id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL,
  `doctor_id` varchar(11) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `risk_type` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `risk_level` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'medium',
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `content` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `html_link` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `source` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'manual',
  `source_record_id` int DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `closed_by` varchar(11) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- 转存表中的数据 `risk_alerts`
--

-- --------------------------------------------------------

--
-- 表的结构 `slow_query_logs`
--

CREATE TABLE `slow_query_logs` (
  `id` bigint UNSIGNED NOT NULL,
  `query_text` text NOT NULL,
  `execution_time_ms` decimal(10,2) NOT NULL,
  `query_params` text,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- 表的结构 `surgery_monitoring`
--

CREATE TABLE `surgery_monitoring` (
  `id` int NOT NULL,
  `patient_id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL,
  `surgery_date` datetime DEFAULT NULL,
  `hospital_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `surgeon_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `surgery_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `post_op_feeling` text COLLATE utf8mb4_unicode_ci,
  `pain_level` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `surgery_history_html_link` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `high_risk_until` datetime DEFAULT NULL,
  `is_high_risk` tinyint NOT NULL DEFAULT '1',
  `monitor_status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `source_type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'manual',
  `record_type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'recent',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `diagnosis` text COLLATE utf8mb4_unicode_ci,
  `anesthesia_method` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `factor_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `factor_dosage` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `factor_replacement` text COLLATE utf8mb4_unicode_ci,
  `surgery_findings` text COLLATE utf8mb4_unicode_ci,
  `post_op_plan` text COLLATE utf8mb4_unicode_ci,
  `ai_confidence` int DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- 转存表中的数据 `surgery_monitoring`
--

-- --------------------------------------------------------

--
-- 表的结构 `target_joint_records`
--

CREATE TABLE `target_joint_records` (
  `id` int NOT NULL,
  `patient_id` varchar(11) COLLATE utf8mb4_unicode_ci NOT NULL,
  `site_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `bleeding_count_6m` int NOT NULL DEFAULT '0',
  `is_pseudotumor` tinyint NOT NULL DEFAULT '0',
  `notes` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- 转存表中的数据 `target_joint_records`
--

-- --------------------------------------------------------

--
-- 替换视图以便查看 `v_messages_with_replies`
-- （参见下面的实际视图）
--
CREATE TABLE `v_messages_with_replies` (
`message_id` int
,`patient_id` varchar(11)
,`patient_name` varchar(50)
,`phone` varchar(11)
,`age` int
,`province` varchar(50)
,`city` varchar(50)
,`antibody` enum('yes','no')
,`department` varchar(50)
,`medical_insurance_type` varchar(50)
,`content` text
,`images` json
,`status` enum('pending','replied','withdrawn')
,`message_created_at` timestamp
,`message_updated_at` timestamp
,`reply_id` int
,`doctor_id` int
,`doctor_name` varchar(50)
,`doctor_hospital` varchar(100)
,`doctor_department` varchar(50)
,`reply_content` text
,`reply_created_at` timestamp
);

-- --------------------------------------------------------

--
-- 替换视图以便查看 `v_patient_dicom_batches`
-- （参见下面的实际视图）
--
CREATE TABLE `v_patient_dicom_batches` (
`patient_id` int
,`upload_batch_id` varchar(64)
,`folder_name` varchar(255)
,`file_count` bigint
,`total_size` decimal(41,0)
,`modality` varchar(16)
,`study_date` date
,`study_description` varchar(255)
,`institution_name` varchar(100)
,`upload_time` timestamp
,`patient_name` varchar(50)
);

-- --------------------------------------------------------

--
-- 替换视图以便查看 `v_patient_full_info`
-- （参见下面的实际视图）
--
CREATE TABLE `v_patient_full_info` (
`patient_id` varchar(11)
,`phone` varchar(11)
,`name` varchar(50)
,`gender` enum('male','female')
,`age` int
,`hemophilia_type` enum('A','B','VWD')
,`half_life` decimal(5,2)
,`recovery_rate` decimal(5,2)
,`baseline_activity` decimal(5,2)
,`weight` decimal(5,2)
,`inhibitor` tinyint
,`last_injection_id` int
,`last_injection_time` datetime
,`last_injection_dosage` decimal(8,2)
,`last_factor_type` enum('VIII','VIII_RECOMB','IX','IX_RECOMB','VWF')
,`last_post_activity` decimal(5,2)
,`latest_measured_activity` decimal(5,2)
,`latest_activity_time` datetime
);

-- --------------------------------------------------------

--
-- 视图结构 `v_messages_with_replies`
--
DROP TABLE IF EXISTS `v_messages_with_replies`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_messages_with_replies`  AS SELECT `pm`.`id` AS `message_id`, `pm`.`patient_id` AS `patient_id`, `pm`.`patient_name` AS `patient_name`, `pm`.`phone` AS `phone`, `pm`.`age` AS `age`, `pm`.`province` AS `province`, `pm`.`city` AS `city`, `pm`.`antibody` AS `antibody`, `pm`.`department` AS `department`, `pm`.`medical_insurance_type` AS `medical_insurance_type`, `pm`.`content` AS `content`, `pm`.`images` AS `images`, `pm`.`status` AS `status`, `pm`.`created_at` AS `message_created_at`, `pm`.`updated_at` AS `message_updated_at`, `dr`.`id` AS `reply_id`, `dr`.`doctor_id` AS `doctor_id`, `d`.`name` AS `doctor_name`, `d`.`hospital` AS `doctor_hospital`, `d`.`department` AS `doctor_department`, `dr`.`reply_content` AS `reply_content`, `dr`.`created_at` AS `reply_created_at` FROM ((`patient_messages` `pm` left join `doctor_replies` `dr` on((`pm`.`id` = `dr`.`message_id`))) left join `doctors` `d` on((`dr`.`doctor_id` = `d`.`id`))) ORDER BY `pm`.`created_at` DESC ;

-- --------------------------------------------------------

--
-- 视图结构 `v_patient_dicom_batches`
--
DROP TABLE IF EXISTS `v_patient_dicom_batches`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_patient_dicom_batches`  AS SELECT `pdi`.`patient_id` AS `patient_id`, `pdi`.`upload_batch_id` AS `upload_batch_id`, `pdi`.`folder_name` AS `folder_name`, count(0) AS `file_count`, sum(`pdi`.`file_size`) AS `total_size`, min(`pdi`.`modality`) AS `modality`, min(`pdi`.`study_date`) AS `study_date`, min(`pdi`.`study_description`) AS `study_description`, min(`pdi`.`institution_name`) AS `institution_name`, min(`pdi`.`created_at`) AS `upload_time`, `p`.`name` AS `patient_name` FROM (`patient_dicom_images` `pdi` left join `patients` `p` on((`pdi`.`patient_id` = `p`.`id`))) WHERE (`pdi`.`status` = 'active') GROUP BY `pdi`.`patient_id`, `pdi`.`upload_batch_id`, `pdi`.`folder_name` ORDER BY `upload_time` DESC ;

-- --------------------------------------------------------

--
-- 视图结构 `v_patient_full_info`
--
DROP TABLE IF EXISTS `v_patient_full_info`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_patient_full_info`  AS SELECT `p`.`id` AS `patient_id`, `p`.`phone` AS `phone`, `p`.`name` AS `name`, `p`.`gender` AS `gender`, `p`.`age` AS `age`, `p`.`hemophilia_type` AS `hemophilia_type`, `p`.`half_life` AS `half_life`, `p`.`recovery_rate` AS `recovery_rate`, `p`.`baseline_activity` AS `baseline_activity`, `p`.`weight` AS `weight`, `p`.`inhibitor` AS `inhibitor`, `latest_inj`.`id` AS `last_injection_id`, `latest_inj`.`injection_time` AS `last_injection_time`, `latest_inj`.`injection_dosage` AS `last_injection_dosage`, `latest_inj`.`factor_type` AS `last_factor_type`, `latest_inj`.`post_injection_activity` AS `last_post_activity`, `latest_act`.`current_activity` AS `latest_measured_activity`, `latest_act`.`measured_time` AS `latest_activity_time` FROM ((`patients` `p` left join (select `ir`.`id` AS `id`,`ir`.`patient_id` AS `patient_id`,`ir`.`injection_time` AS `injection_time`,`ir`.`injection_dosage` AS `injection_dosage`,`ir`.`factor_type` AS `factor_type`,`ir`.`current_activity` AS `current_activity`,`ir`.`post_injection_activity` AS `post_injection_activity`,`ir`.`injection_site` AS `injection_site`,`ir`.`notes` AS `notes`,`ir`.`recorded_by` AS `recorded_by`,`ir`.`created_at` AS `created_at`,`ir`.`updated_at` AS `updated_at` from (`injection_records` `ir` join (select `injection_records`.`patient_id` AS `patient_id`,max(`injection_records`.`injection_time`) AS `max_time` from `injection_records` group by `injection_records`.`patient_id`) `latest` on(((`ir`.`patient_id` = `latest`.`patient_id`) and (`ir`.`injection_time` = `latest`.`max_time`))))) `latest_inj` on((`p`.`id` = `latest_inj`.`patient_id`))) left join (select `pa`.`id` AS `id`,`pa`.`patient_id` AS `patient_id`,`pa`.`current_activity` AS `current_activity`,`pa`.`measured_time` AS `measured_time`,`pa`.`measurement_method` AS `measurement_method`,`pa`.`notes` AS `notes`,`pa`.`created_at` AS `created_at` from (`patient_activity` `pa` join (select `patient_activity`.`patient_id` AS `patient_id`,max(`patient_activity`.`measured_time`) AS `max_time` from `patient_activity` group by `patient_activity`.`patient_id`) `latest` on(((`pa`.`patient_id` = `latest`.`patient_id`) and (`pa`.`measured_time` = `latest`.`max_time`))))) `latest_act` on((`p`.`id` = `latest_act`.`patient_id`))) ;

--
-- 转储表的索引
--

--
-- 表的索引 `admins`
--
ALTER TABLE `admins`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`);

--
-- 表的索引 `adverse_event_reports`
--
ALTER TABLE `adverse_event_reports`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_patient` (`patient_id`),
  ADD KEY `idx_severity` (`severity`);

--
-- 表的索引 `api_request_logs`
--
ALTER TABLE `api_request_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_endpoint` (`api_endpoint`),
  ADD KEY `idx_created_at` (`created_at`),
  ADD KEY `idx_response_time` (`response_time_ms`);

--
-- 表的索引 `bleeding_event_reports`
--
ALTER TABLE `bleeding_event_reports`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_patient` (`patient_id`),
  ADD KEY `idx_injection` (`injection_record_id`),
  ADD KEY `idx_created` (`created_at`);

--
-- 表的索引 `doctors`
--
ALTER TABLE `doctors`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `phone` (`phone`),
  ADD KEY `idx_phone` (`phone`),
  ADD KEY `idx_hospital` (`hospital`),
  ADD KEY `idx_department` (`department`),
  ADD KEY `idx_doctor_phone` (`phone`),
  ADD KEY `idx_doctor_status` (`status`),
  ADD KEY `idx_doctor_hospital` (`hospital`);

--
-- 表的索引 `doctor_invites`
--
ALTER TABLE `doctor_invites`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `token` (`token`),
  ADD KEY `idx_token` (`token`),
  ADD KEY `idx_expires_at` (`expires_at`);

--
-- 表的索引 `doctor_replies`
--
ALTER TABLE `doctor_replies`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_doctor_replies_message` (`message_id`),
  ADD KEY `idx_message_id` (`message_id`),
  ADD KEY `idx_doctor_id` (`doctor_id`),
  ADD KEY `idx_created_at` (`created_at`),
  ADD KEY `idx_dr_message_id` (`message_id`),
  ADD KEY `idx_dr_doctor_id` (`doctor_id`),
  ADD KEY `idx_dr_created_at` (`created_at`),
  ADD KEY `idx_dr_message_created` (`message_id`,`created_at`);

--
-- 表的索引 `marstacimab_records`
--
ALTER TABLE `marstacimab_records`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_patient_time` (`patient_id`,`injection_time`);

--
-- 表的索引 `injection_records`
--
ALTER TABLE `injection_records`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_patient_id` (`patient_id`),
  ADD KEY `idx_injection_time` (`injection_time`),
  ADD KEY `idx_patient_time` (`patient_id`,`injection_time`),
  ADD KEY `idx_factor_type` (`factor_type`),
  ADD KEY `idx_patient_injection` (`patient_id`,`injection_time`),
  ADD KEY `idx_time_factor` (`injection_time`,`factor_type`);

--
-- 表的索引 `login_attempts`
--
ALTER TABLE `login_attempts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_identifier` (`identifier`),
  ADD KEY `idx_created` (`created_at`);

--
-- 表的索引 `login_logs`
--
ALTER TABLE `login_logs`
  ADD PRIMARY KEY (`id`);

--
-- 表的索引 `patients`
--
ALTER TABLE `patients`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_name` (`name`),
  ADD KEY `idx_province_city` (`province`,`city`),
  ADD KEY `idx_hemophilia_type` (`hemophilia_type`),
  ADD KEY `idx_baseline_activity` (`baseline_activity`),
  ADD KEY `idx_registration_date` (`registration_date`);

--
-- 表的索引 `patient_activity`
--
ALTER TABLE `patient_activity`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_patient_id` (`patient_id`),
  ADD KEY `idx_measured_time` (`measured_time`);

--
-- 表的索引 `patient_dicom_images`
--
ALTER TABLE `patient_dicom_images`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_patient_id` (`patient_id`),
  ADD KEY `idx_study_instance_uid` (`study_instance_uid`),
  ADD KEY `idx_upload_batch_id` (`upload_batch_id`),
  ADD KEY `idx_created_at` (`created_at`),
  ADD KEY `idx_modality` (`modality`),
  ADD KEY `idx_dicom_patient_id` (`patient_id`),
  ADD KEY `idx_dicom_batch_id` (`upload_batch_id`),
  ADD KEY `idx_dicom_status` (`status`),
  ADD KEY `idx_dicom_created_at` (`created_at`),
  ADD KEY `idx_dicom_patient_batch_status` (`patient_id`,`upload_batch_id`,`status`);

--
-- 表的索引 `patient_messages`
--
ALTER TABLE `patient_messages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_patient_id` (`patient_id`),
  ADD KEY `idx_phone` (`phone`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_department` (`department`),
  ADD KEY `idx_created_at` (`created_at`),
  ADD KEY `idx_dicom_batch_id` (`dicom_batch_id`),
  ADD KEY `idx_pm_patient_id` (`patient_id`),
  ADD KEY `idx_pm_status` (`status`),
  ADD KEY `idx_pm_created_at` (`created_at`),
  ADD KEY `idx_pm_patient_created` (`patient_id`,`created_at`),
  ADD KEY `idx_pm_dicom_batch` (`dicom_batch_id`);

--
-- 表的索引 `query_cache`
--
ALTER TABLE `query_cache`
  ADD PRIMARY KEY (`cache_key`),
  ADD KEY `idx_expires` (`expires_at`);

--
-- 表的索引 `risk_alerts`
--
ALTER TABLE `risk_alerts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_patient` (`patient_id`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_type` (`risk_type`),
  ADD KEY `idx_source` (`source`,`source_record_id`);

--
-- 表的索引 `slow_query_logs`
--
ALTER TABLE `slow_query_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_execution_time` (`execution_time_ms`),
  ADD KEY `idx_created_at` (`created_at`);

--
-- 表的索引 `surgery_monitoring`
--
ALTER TABLE `surgery_monitoring`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_patient` (`patient_id`),
  ADD KEY `idx_high_risk` (`is_high_risk`,`high_risk_until`),
  ADD KEY `idx_record_type` (`record_type`);

--
-- 表的索引 `target_joint_records`
--
ALTER TABLE `target_joint_records`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_patient` (`patient_id`),
  ADD KEY `idx_bleeding_count` (`bleeding_count_6m`);

--
-- 在导出的表使用AUTO_INCREMENT
--

--
-- 使用表AUTO_INCREMENT `admins`
--
ALTER TABLE `admins`
  MODIFY `id` int NOT NULL AUTO_INCREMENT COMMENT '管理员ID', AUTO_INCREMENT=2;

--
-- 使用表AUTO_INCREMENT `adverse_event_reports`
--
ALTER TABLE `adverse_event_reports`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用表AUTO_INCREMENT `api_request_logs`
--
ALTER TABLE `api_request_logs`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- 使用表AUTO_INCREMENT `bleeding_event_reports`
--
ALTER TABLE `bleeding_event_reports`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用表AUTO_INCREMENT `doctor_invites`
--
ALTER TABLE `doctor_invites`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- 使用表AUTO_INCREMENT `doctor_replies`
--
ALTER TABLE `doctor_replies`
  MODIFY `id` int NOT NULL AUTO_INCREMENT COMMENT '回复ID';

--
-- 使用表AUTO_INCREMENT `marstacimab_records`
--
ALTER TABLE `marstacimab_records`
  MODIFY `id` int UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=22;

--
-- 使用表AUTO_INCREMENT `injection_records`
--
ALTER TABLE `injection_records`
  MODIFY `id` int NOT NULL AUTO_INCREMENT COMMENT '记录ID', AUTO_INCREMENT=24;

--
-- 使用表AUTO_INCREMENT `login_attempts`
--
ALTER TABLE `login_attempts`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- 使用表AUTO_INCREMENT `login_logs`
--
ALTER TABLE `login_logs`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=69;

--
-- 使用表AUTO_INCREMENT `patient_activity`
--
ALTER TABLE `patient_activity`
  MODIFY `id` int NOT NULL AUTO_INCREMENT COMMENT '记录ID';

--
-- 使用表AUTO_INCREMENT `patient_dicom_images`
--
ALTER TABLE `patient_dicom_images`
  MODIFY `id` int NOT NULL AUTO_INCREMENT COMMENT '记录ID', AUTO_INCREMENT=3;

--
-- 使用表AUTO_INCREMENT `patient_messages`
--
ALTER TABLE `patient_messages`
  MODIFY `id` int NOT NULL AUTO_INCREMENT COMMENT '留言ID', AUTO_INCREMENT=3;

--
-- 使用表AUTO_INCREMENT `risk_alerts`
--
ALTER TABLE `risk_alerts`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- 使用表AUTO_INCREMENT `slow_query_logs`
--
ALTER TABLE `slow_query_logs`
  MODIFY `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- 使用表AUTO_INCREMENT `surgery_monitoring`
--
ALTER TABLE `surgery_monitoring`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=30;

--
-- 使用表AUTO_INCREMENT `target_joint_records`
--
ALTER TABLE `target_joint_records`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- 限制导出的表
--

--
-- 限制表 `doctor_replies`
--
ALTER TABLE `doctor_replies`
  ADD CONSTRAINT `doctor_replies_ibfk_1` FOREIGN KEY (`message_id`) REFERENCES `patient_messages` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
