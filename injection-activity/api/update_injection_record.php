<?php
/**
 * 更新注射记录 API
 * POST /api/update_injection_record.php
 * 
 * 请求参数:
 * - record_id: 记录ID（必填）
 * - patient_id: 患者ID（必填，用于验证权限）
 * - injection_time: 注射时间（必填）
 * - injection_dosage: 注射剂量（必填）
 * - factor_type: 因子类型（必填）
 * - injection_site: 注射部位（必填）
 * - notes: 备注（可选）
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "记录更新成功"
 * }
 */

// 动态确定 config.php 路径
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
    require_once __DIR__ . '/../../api/includes/cache-wrapper.php';
    require_once __DIR__ . '/../../api/includes/bleeding-risk-state.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
    require_once __DIR__ . '/../../../api/includes/cache-wrapper.php';
    require_once __DIR__ . '/../../../api/includes/bleeding-risk-state.php';
}

// 只允许 POST 请求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

// 获取请求参数
$body = getRequestBody();

// 必填字段验证
$required_fields = ['record_id', 'patient_id', 'injection_time', 'injection_dosage', 'factor_type', 'injection_site'];
foreach ($required_fields as $field) {
    if (empty($body[$field]) && $body[$field] !== '0' && $body[$field] !== 0) {
        jsonResponse(false, "{$field} 不能为空");
    }
}

// 提取参数
$record_id = isset($body['record_id']) ? (is_scalar($body['record_id']) ? intval($body['record_id']) : 0) : 0;
foreach (['patient_id', 'injection_time', 'injection_dosage', 'factor_type', 'injection_site'] as $field) {
    if (!is_scalar($body[$field])) {
        jsonResponse(false, "{$field} 格式不正确");
    }
}
if (!is_numeric($body['injection_dosage'])) {
    jsonResponse(false, '注射剂量格式不正确');
}
if (array_key_exists('post_injection_activity', $body)
    && $body['post_injection_activity'] !== null
    && $body['post_injection_activity'] !== ''
    && (!is_scalar($body['post_injection_activity']) || !is_numeric($body['post_injection_activity']))) {
    jsonResponse(false, '注射后活性格式不正确');
}
foreach (['bleeding_site', 'bleeding_side', 'notes'] as $field) {
    if (array_key_exists($field, $body) && $body[$field] !== null && !is_scalar($body[$field])) {
        jsonResponse(false, "{$field} 格式不正确");
    }
}

$patient_id = trim((string)$body['patient_id']);
$injection_time = trim((string)$body['injection_time']);
$injection_dosage = floatval($body['injection_dosage']);
$factor_type = trim((string)$body['factor_type']);
$injection_site = trim((string)$body['injection_site']);
$notes = !empty($body['notes']) ? trim((string)$body['notes']) : null;

// 验证ID
if ($record_id <= 0 || empty($patient_id)) {
    jsonResponse(false, 'ID无效');
}
if ($injection_dosage <= 0 || $injection_dosage > 100000) {
    jsonResponse(false, '注射剂量必须在 0-100000 IU 之间');
}
$injectionDate = DateTime::createFromFormat('Y-m-d H:i:s', $injection_time)
    ?: DateTime::createFromFormat('Y-m-d H:i', $injection_time);
if (!$injectionDate || $injectionDate->format(strlen($injection_time) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s') !== $injection_time) {
    jsonResponse(false, '注射时间格式不正确');
}
if ($injectionDate->getTimestamp() > time() + 300) {
    jsonResponse(false, '注射时间不能晚于当前时间5分钟');
}
$injection_time = $injectionDate->format('Y-m-d H:i:s');
if (array_key_exists('post_injection_activity', $body)
    && $body['post_injection_activity'] !== null
    && $body['post_injection_activity'] !== ''
    && (!is_scalar($body['post_injection_activity']) || floatval($body['post_injection_activity']) < 0 || floatval($body['post_injection_activity']) > 250)) {
    jsonResponse(false, '注射后活性必须在 0-250% 之间');
}

// 验证因子类型
$valid_types = ['VIII', 'VIII_RECOMB', 'IX', 'IX_RECOMB', 'VWF'];
if (!in_array($factor_type, $valid_types)) {
    jsonResponse(false, '因子类型不正确');
}

// 验证注射部位
$valid_sites = ['规律性替代治疗', '出血后治疗', '围手术期治疗'];
if (!in_array($injection_site, $valid_sites)) {
    jsonResponse(false, '注射部位不正确');
}

// 出血部位和出血侧（仅"出血后治疗"时需要）
$bleeding_site = !empty($body['bleeding_site']) ? trim((string)$body['bleeding_site']) : null;
$bleeding_side = !empty($body['bleeding_side']) ? trim((string)$body['bleeding_side']) : null;

// 如果是出血后治疗，验证出血部位和出血侧
if ($injection_site === '出血后治疗') {
    $valid_bleeding_sites = ['肩', '肘', '腕', '髋', '膝', '踝', '髂腰肌', '其他肌肉'];
    if (!$bleeding_site || !in_array($bleeding_site, $valid_bleeding_sites, true)) {
        jsonResponse(false, '出血后治疗必须选择有效的出血部位');
    }
    $valid_bleeding_sides = ['左', '右'];
    if (!$bleeding_side || !in_array($bleeding_side, $valid_bleeding_sides, true)) {
        jsonResponse(false, '出血后治疗必须选择出血侧');
    }
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patient_id);

    $candidate_patient_ids = [$patient_id];
    try {
        $patientStmt = $db->prepare("SELECT id, phone FROM patients WHERE id = ? OR phone = ? LIMIT 1");
        $patientStmt->execute([$patient_id, $patient_id]);
        $patient = $patientStmt->fetch(PDO::FETCH_ASSOC);
        if ($patient) {
            if (!empty($patient['id'])) $candidate_patient_ids[] = strval($patient['id']);
            if (!empty($patient['phone'])) $candidate_patient_ids[] = strval($patient['phone']);
        }
    } catch (PDOException $lookupErr) {
        error_log('更新注射记录患者标识解析失败: ' . $lookupErr->getMessage());
    }
    $candidate_patient_ids = array_values(array_unique(array_filter($candidate_patient_ids, function($value) {
        return $value !== null && $value !== '';
    })));
    $patientPlaceholders = implode(',', array_fill(0, count($candidate_patient_ids), '?'));
    
    // 检查记录是否存在且属于该患者（同时获取原始 injection_site）
    $checkStmt = $db->prepare("SELECT id, patient_id, injection_site FROM injection_records WHERE id = ? AND patient_id IN ({$patientPlaceholders})");
    $checkParams = array_merge([$record_id], $candidate_patient_ids);
    $checkStmt->execute($checkParams);
    $existingRecord = $checkStmt->fetch();
    if (!$existingRecord) {
        jsonResponse(false, '记录不存在或无权限修改');
    }
    $ownerPatientId = strval($existingRecord['patient_id']);
    if (!in_array($ownerPatientId, $candidate_patient_ids, true)) {
        $candidate_patient_ids[] = $ownerPatientId;
    }

    // 如果从"出血后治疗"改为非出血类型，级联删除关联的预警和报告
    $wasBleedingTreatment = ($existingRecord['injection_site'] === '出血后治疗');
    $isBleedingTreatment = ($injection_site === '出血后治疗');
    if ($wasBleedingTreatment && !$isBleedingTreatment) {
        try {
            $db->prepare("DELETE FROM risk_alerts WHERE source_record_id = ? AND source IN ('auto_bleeding', 'bleeding_auto_analysis')")
                ->execute([$record_id]);
        } catch (Exception $e) {
            error_log('级联删除 risk_alerts 失败: ' . $e->getMessage());
        }
        try {
            $db->prepare("DELETE FROM bleeding_event_reports WHERE injection_record_id = ?")
                ->execute([$record_id]);
        } catch (Exception $e) {
            error_log('级联删除 bleeding_event_reports 失败: ' . $e->getMessage());
        }
    }
    
    // post_injection_activity 可选：未传则不更新
    $hasActivity = array_key_exists('post_injection_activity', $body) && $body['post_injection_activity'] !== null && $body['post_injection_activity'] !== '';
    
    if ($hasActivity) {
        $updateStmt = $db->prepare("UPDATE injection_records SET 
            injection_time = ?,
            injection_dosage = ?,
            factor_type = ?,
            post_injection_activity = ?,
            injection_site = ?,
            bleeding_site = ?,
            bleeding_side = ?,
            notes = ?,
            updated_at = NOW()
            WHERE id = ? AND patient_id = ?");
        
        $updateStmt->execute([
            $injection_time,
            $injection_dosage,
            $factor_type,
            floatval($body['post_injection_activity']),
            $injection_site,
            $bleeding_site,
            $bleeding_side,
            $notes,
            $record_id,
            $ownerPatientId
        ]);
    } else {
        $updateStmt = $db->prepare("UPDATE injection_records SET 
            injection_time = ?,
            injection_dosage = ?,
            factor_type = ?,
            injection_site = ?,
            bleeding_site = ?,
            bleeding_side = ?,
            notes = ?,
            updated_at = NOW()
            WHERE id = ? AND patient_id = ?");
        
        $updateStmt->execute([
            $injection_time,
            $injection_dosage,
            $factor_type,
            $injection_site,
            $bleeding_site,
            $bleeding_side,
            $notes,
            $record_id,
            $ownerPatientId
        ]);
    }

    // 清除该患者的注射记录缓存
    foreach ($candidate_patient_ids as $cachePatientId) {
        CacheWrapper::clearCache('injection_records_' . $cachePatientId);
        CacheWrapper::clearCache('injection_records_v2_' . $cachePatientId);
    }

    // 如果从非出血改为出血后治疗，创建风险预警
    if (!$wasBleedingTreatment && ($isBleedingTreatment || !empty($bleeding_site))) {
        try {
            // 确保 risk_alerts 表存在
            $db->exec("CREATE TABLE IF NOT EXISTS risk_alerts (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $siteDisplay = ($bleeding_side ? $bleeding_side : '') . ($bleeding_site ?: '未记录部位');
            $alertTitle = ($isBleedingTreatment ? '出血后治疗记录 - ' : '出血相关记录 - ') . $siteDisplay;
            $alertContent = '患者' . $siteDisplay . '出血后治疗（记录已更新），注射剂量：' . $injection_dosage . ' IU。';

            $db->prepare("INSERT INTO risk_alerts (patient_id, risk_type, risk_level, title, content, status, source, source_record_id) VALUES (?, ?, 'medium', ?, ?, 'open', 'auto_bleeding', ?)")
                ->execute([
                    $ownerPatientId,
                    ($isBleedingTreatment ? 'bleeding_treatment' : 'bleeding_event'),
                    $alertTitle,
                    $alertContent,
                    $record_id
                ]);
        } catch (Exception $e) {
            error_log('update_injection_record createBleedingRiskAlert failed: ' . $e->getMessage());
        }
    }

    syncBleedingSourceAlert($db, $ownerPatientId, $record_id);
    rebuildBleedingDerivedState($db, $ownerPatientId);
    
    jsonResponse(true, '记录更新成功');
    
} catch (PDOException $e) {
    error_log('更新注射记录错误: ' . $e->getMessage());
    jsonResponse(false, '更新失败，请稍后重试');
}
