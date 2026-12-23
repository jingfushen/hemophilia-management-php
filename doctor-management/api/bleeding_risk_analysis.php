<?php
/**
 * 出血后风险分析 API
 * 
 * 功能：患者上传出血后治疗记录后自动调用
 * 1. 抑制物风险评估：30天内出血次数 > 4 → 生成疑似抑制物风险预警
 * 2. 靶关节风险评估：180天内同一部位出血 ≥ 3次 → 自动提交靶关节记录 + 生成预警
 */
require_once 'config.php';
require_once __DIR__ . '/../../api/includes/bleeding-risk-state.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($method) {
    case 'POST':
        switch ($action) {
            case 'analyze':
                $data = json_decode(file_get_contents('php://input'), true);
                analyzeBleedingRisk($data);
                break;
            default:
                jsonResponse(false, null, '未知操作');
        }
        break;
    default:
        jsonResponse(false, null, '不支持的请求方法');
}

/**
 * 核心分析函数
 * POST body: { patient_id: string, injection_record_id: int }
 */
function analyzeBleedingRisk($data) {
    $patientId = trim($data['patient_id'] ?? '');
    $recordId = intval($data['injection_record_id'] ?? 0);

    if (empty($patientId) || $recordId <= 0) {
        jsonResponse(false, null, 'patient_id 和 injection_record_id 必填');
    }

    // 确保 risk_alerts 和 target_joint_records 表存在
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patientId);
    ensureTables($db);
    $patientIdentifiers = bleedingRiskPatientIdentifiers($db, $patientId);
    $patientId = bleedingRiskCanonicalPatientId($db, $patientId);
    $alerts = [];

    try {
        $recordPlaceholders = implode(',', array_fill(0, count($patientIdentifiers), '?'));
        $recordStmt = $db->prepare("SELECT id FROM injection_records WHERE id = ? AND patient_id IN ({$recordPlaceholders}) LIMIT 1");
        $recordStmt->execute(array_merge([$recordId], $patientIdentifiers));
        if (!$recordStmt->fetch()) {
            jsonResponse(false, null, '注射记录不存在或无权分析');
        }

        // ============ 1. 抑制物风险评估（30天出血 > 4次）============
        $count30d = countBleedingEvents($db, $patientId, 30);
        $count180d = countBleedingEvents($db, $patientId, 180);

        if ($count30d > 4) {
            // 检查24小时内是否已有同类预警（防重复）
            $dupCheck = $db->prepare(
                "SELECT id FROM risk_alerts WHERE patient_id = ? AND risk_type = 'suspected_inhibitor_risk' 
                 AND source = 'bleeding_auto_analysis' AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 1"
            );
            $dupCheck->execute([$patientId]);
            if (!$dupCheck->fetch()) {
                $title = '疑似抑制物风险 - 30天出血' . $count30d . '次';
                $content = "系统自动分析：该患者近30天内共发生{$count30d}次出血事件（阈值：4次），近180天共{$count180d}次。"
                    . "频繁出血可能提示抑制物产生风险，建议进行抑制物检测并评估治疗方案。";
                $stmt = $db->prepare(
                    "INSERT INTO risk_alerts (patient_id, risk_type, risk_level, title, content, status, source, source_record_id) 
                     VALUES (?, 'suspected_inhibitor_risk', 'high', ?, ?, 'open', 'bleeding_auto_analysis', ?)"
                );
                $stmt->execute([$patientId, $title, $content, $recordId]);
                $alerts[] = ['type' => 'suspected_inhibitor_risk', 'alert_id' => intval($db->lastInsertId()), 'count_30d' => $count30d, 'count_180d' => $count180d];
            }

            // 升级该患者所有 bleeding_treatment 预警的风险级别为 high
            try {
                $db->prepare("UPDATE risk_alerts SET risk_level = 'high', updated_at = NOW() WHERE patient_id = ? AND risk_type = 'bleeding_treatment' AND status = 'open' AND risk_level = 'medium'")
                    ->execute([$patientId]);
            } catch (Exception $_) {}
        }

        // ============ 2. 靶关节风险评估（180天同一部位出血 ≥ 3次）============
        $siteStats = getBleedingSiteStats($db, $patientId, 180);
        $targetJointAlerts = [];

        foreach ($siteStats as $site => $count) {
            if ($count < 3) continue;

            $siteDisplay = $site; // 格式如 "左膝"、"右踝" 等

            // 检查是否已标注为靶关节（防重复提交）
            $existingTJ = $db->prepare(
                "SELECT id, site_name, bleeding_count_6m FROM target_joint_records 
                 WHERE patient_id = ? AND site_name = ? AND notes LIKE '系统自动标注：%' LIMIT 1"
            );
            $existingTJ->execute([$patientId, $siteDisplay]);
            $tjRecord = $existingTJ->fetch();

            if ($tjRecord) {
                // 已存在靶关节记录，仅更新出血次数（如果新的次数更大）
                if ($count > intval($tjRecord['bleeding_count_6m'])) {
                    $db->prepare("UPDATE target_joint_records SET bleeding_count_6m = ?, updated_at = NOW() WHERE id = ?")
                        ->execute([$count, intval($tjRecord['id'])]);
                }
            } else {
                // 自动提交靶关节记录
                $db->prepare(
                    "INSERT INTO target_joint_records (patient_id, site_name, bleeding_count_6m, is_pseudotumor, notes) 
                     VALUES (?, ?, ?, 0, ?)"
                )->execute([
                    $patientId,
                    $siteDisplay,
                    $count,
                    "系统自动标注：近180天内该部位出血{$count}次（阈值：≥3次），自动识别为靶关节。"
                ]);
            }

            // 检查24小时内是否已有该部位的靶关节预警（防重复）
            $dupTJ = $db->prepare(
                "SELECT id FROM risk_alerts WHERE patient_id = ? AND risk_type = 'target_joint_risk' 
                 AND source = 'bleeding_auto_analysis' AND content LIKE ? 
                 AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 1"
            );
            $dupTJ->execute([$patientId, '%' . $siteDisplay . '%']);
            if (!$dupTJ->fetch()) {
                $title = '疑似靶关节 - ' . $siteDisplay;
                $content = "系统自动分析：该患者近180天内「{$siteDisplay}」共出血{$count}次（阈值：≥3次）。"
                    . "已自动标注为靶关节记录，建议进行影像学评估并制定预防性治疗方案。";
                $stmt = $db->prepare(
                    "INSERT INTO risk_alerts (patient_id, risk_type, risk_level, title, content, status, source, source_record_id) 
                     VALUES (?, 'target_joint_risk', 'medium', ?, ?, 'open', 'bleeding_auto_analysis', ?)"
                );
                $stmt->execute([$patientId, $title, $content, $recordId]);
                $targetJointAlerts[] = [
                    'site' => $siteDisplay,
                    'count' => $count,
                    'alert_id' => intval($db->lastInsertId()),
                    'auto_submitted' => !$tjRecord
                ];
            }
        }

        if (!empty($targetJointAlerts)) {
            $alerts[] = ['type' => 'target_joint_risk', 'details' => $targetJointAlerts];

            // 升级该患者所有 bleeding_treatment 预警的风险级别为 high
            try {
                $db->prepare("UPDATE risk_alerts SET risk_level = 'high', updated_at = NOW() WHERE patient_id = ? AND risk_type = 'bleeding_treatment' AND status = 'open' AND risk_level = 'medium'")
                    ->execute([$patientId]);
            } catch (Exception $_) {}
        }

        // 该兼容入口也必须以当前全部记录重算，避免它和新增/编辑/删除入口产生不同结果。
        syncBleedingSourceAlert($db, $patientId, $recordId);
        rebuildBleedingDerivedState($db, $patientId);

        jsonResponse(true, [
            'alerts_created' => count($alerts),
            'count_30d' => $count30d,
            'count_180d' => $count180d,
            'alerts' => $alerts
        ], '风险分析完成');

    } catch (PDOException $e) {
        error_log('bleeding risk analysis error: ' . $e->getMessage());
        jsonResponse(false, null, '风险分析失败: ' . $e->getMessage());
    }
}

/**
 * 统计指定天数内的出血后治疗记录数
 */
function countBleedingEvents($db, $patientId, $days) {
    $identifiers = bleedingRiskPatientIdentifiers($db, $patientId);
    $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
    $stmt = $db->prepare(
        "SELECT COUNT(*) as cnt FROM injection_records 
         WHERE patient_id IN ({$placeholders})
         AND injection_site IN ('出血后治疗', 'bleeding_treatment')
         AND injection_time >= DATE_SUB(NOW(), INTERVAL ? DAY)
         AND injection_time <= NOW()"
    );
    $stmt->execute(array_merge($identifiers, [(int)$days]));
    return intval($stmt->fetch()['cnt']);
}

/**
 * 统计180天内按部位分组的出血次数
 * 返回格式: ['左膝' => 5, '右踝' => 3, ...]
 */
function getBleedingSiteStats($db, $patientId, $days) {
    $identifiers = bleedingRiskPatientIdentifiers($db, $patientId);
    $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
    $stmt = $db->prepare(
        "SELECT 
            bleeding_side, bleeding_site, COUNT(*) AS cnt
         FROM injection_records 
         WHERE patient_id IN ({$placeholders})
         AND injection_site IN ('出血后治疗', 'bleeding_treatment')
         AND bleeding_side IN ('左', '右')
         AND bleeding_site IN ('肩', '肘', '腕', '髋', '膝', '踝')
         AND injection_time >= DATE_SUB(NOW(), INTERVAL ? DAY)
         AND injection_time <= NOW()
         GROUP BY bleeding_side, bleeding_site
         HAVING cnt >= 1
         ORDER BY cnt DESC"
    );
    $stmt->execute(array_merge($identifiers, [(int)$days]));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stats = [];
    foreach ($rows as $row) {
        $side = trim($row['bleeding_side'] ?? '');
        $site = trim($row['bleeding_site'] ?? '');
        if ($site === '') continue;
        $siteDisplay = $side ? ($side . $site) : $site;
        $stats[$siteDisplay] = intval($row['cnt']);
    }
    return $stats;
}

/**
 * 确保所需的数据库表存在，patient_id 使用 VARCHAR(11) 手机号主键
 */
function ensureTables($db) {
    // risk_alerts 表
    $db->exec("
        CREATE TABLE IF NOT EXISTS risk_alerts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            patient_id VARCHAR(11) NOT NULL,
            doctor_id VARCHAR(11) DEFAULT NULL,
            risk_type VARCHAR(64) NOT NULL,
            risk_level VARCHAR(16) NOT NULL DEFAULT 'medium',
            title VARCHAR(255) NOT NULL,
            content TEXT NOT NULL,
            html_link VARCHAR(500) DEFAULT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'open',
            source VARCHAR(32) NOT NULL DEFAULT 'manual',
            source_record_id INT DEFAULT NULL,
            closed_at TIMESTAMP NULL DEFAULT NULL,
            closed_by VARCHAR(11) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_patient (patient_id),
            KEY idx_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    // 兼容已有 INT 定义，自动转为 VARCHAR(11)（手机号主键）
    try {
        $col = $db->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='risk_alerts' AND COLUMN_NAME='patient_id'")->fetchColumn();
        if ($col && strtolower($col) !== 'varchar') {
            $db->exec("ALTER TABLE risk_alerts MODIFY COLUMN patient_id VARCHAR(11) NOT NULL");
        }
    } catch (Exception $e) {}

    // doctor_id INT → VARCHAR(11)
    try {
        $col = $db->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='risk_alerts' AND COLUMN_NAME='doctor_id'")->fetchColumn();
        if ($col && strtolower($col) !== 'varchar') {
            $db->exec("ALTER TABLE risk_alerts MODIFY COLUMN doctor_id VARCHAR(11) DEFAULT NULL");
        }
    } catch (Exception $e) {}

    // target_joint_records 表
    $db->exec("
        CREATE TABLE IF NOT EXISTS target_joint_records (
            id INT AUTO_INCREMENT PRIMARY KEY,
            patient_id VARCHAR(11) NOT NULL,
            site_name VARCHAR(100) NOT NULL,
            bleeding_count_6m INT NOT NULL DEFAULT 0,
            is_pseudotumor TINYINT(1) NOT NULL DEFAULT 0,
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_patient (patient_id),
            KEY idx_bleeding_count (bleeding_count_6m)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    try {
        $col = $db->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='target_joint_records' AND COLUMN_NAME='patient_id'")->fetchColumn();
        if ($col && strtolower($col) !== 'varchar') {
            $db->exec("ALTER TABLE target_joint_records MODIFY COLUMN patient_id VARCHAR(11) NOT NULL");
        }
    } catch (Exception $e) {}
}
