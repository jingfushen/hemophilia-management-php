<?php
/**
 * 获取马塔西单抗注射记录列表（含保护状态）
 */
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} elseif (file_exists(__DIR__ . '/../../common/config.php')) {
    require_once __DIR__ . '/../../common/config.php';
}
require_once __DIR__ . '/../../api/includes/marstacimab-state.php';

$patientId = (string)($_GET['patient_id'] ?? '');
if ($patientId === '') { echo json_encode(['success' => false, 'message' => '缺少患者信息']); exit(); }

function marstacimabPatientCandidates($db, $patientId) {
    $candidates = [(string)$patientId];

    try {
        $stmt = $db->prepare("SELECT id, phone FROM patients WHERE id = ? OR phone = ? LIMIT 1");
        $stmt->execute([$patientId, $patientId]);
        $patient = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($patient) {
            if (!empty($patient['id'])) $candidates[] = (string)$patient['id'];
            if (!empty($patient['phone'])) $candidates[] = (string)$patient['phone'];
        }
    } catch (Throwable $e) {
        error_log('marstacimabPatientCandidates failed: ' . $e->getMessage());
    }

    return array_values(array_unique(array_filter($candidates, function($value) {
        return $value !== null && $value !== '';
    })));
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patientId);

    try {
        $db->exec("CREATE TABLE IF NOT EXISTS marstacimab_records (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            patient_id VARCHAR(11) NOT NULL COMMENT '患者ID（手机号）',
            drug_spec_mg INT NOT NULL DEFAULT 150 COMMENT '药物规格（150mg/300mg）',
            injection_time DATETIME NOT NULL COMMENT '注射时间',
            is_protected TINYINT DEFAULT 1 COMMENT '是否在保护期内',
            notes TEXT COMMENT '备注',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_patient_time (patient_id, injection_time DESC)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {}

    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 0;
    if ($limit < 0 || $limit > 1000) {
        $limit = 0;
    }
    $candidateIds = marstacimabPatientCandidates($db, $patientId);
    $placeholders = implode(',', array_fill(0, count($candidateIds), '?'));
    $sql = "SELECT id, patient_id, drug_spec_mg, injection_time, is_protected, created_at FROM marstacimab_records WHERE patient_id IN ($placeholders) ORDER BY injection_time DESC";
    if ($limit > 0) {
        $sql .= " LIMIT ?";
    }
    $stmt = $db->prepare($sql);
    $bindIndex = 1;
    foreach ($candidateIds as $candidateId) {
        $stmt->bindValue($bindIndex++, $candidateId);
    }
    if ($limit > 0) {
        $stmt->bindValue($bindIndex, $limit, PDO::PARAM_INT);
    }
    $stmt->execute();
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 计算每条记录的保护状态
    foreach ($records as &$r) {
        $protection = marstacimabProtectionState($r['injection_time']);
        $r['is_protected'] = $protection['is_protected'] ? 1 : 0;
        $r['remaining_hours'] = $protection['remaining_hours'];
    }

    echo json_encode(['success' => true, 'records' => $records], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('get_marstacimab_records failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => '获取记录失败，请稍后重试']);
}
