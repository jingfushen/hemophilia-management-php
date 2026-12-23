<?php
/**
 * 修改马塔西单抗注射记录
 */
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} elseif (file_exists(__DIR__ . '/../../common/config.php')) {
    require_once __DIR__ . '/../../common/config.php';
}
require_once __DIR__ . '/../../api/includes/marstacimab-state.php';

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
$patientId = (string)($body['patient_id'] ?? '');
$recordId = (int)($body['record_id'] ?? 0);
$specMg = is_scalar($body['drug_spec_mg'] ?? 0) ? intval($body['drug_spec_mg']) : 0;
$injTime = trim((string)($body['injection_time'] ?? ''));

if ($patientId === '') { echo json_encode(['success' => false, 'message' => '缺少患者信息']); exit(); }
if ($recordId <= 0) { echo json_encode(['success' => false, 'message' => '缺少记录ID']); exit(); }
if ($specMg !== 150 && $specMg !== 300) { echo json_encode(['success' => false, 'message' => '药物规格无效']); exit(); }
if ($injTime === '') { echo json_encode(['success' => false, 'message' => '请选择注射时间']); exit(); }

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
    $injTime = marstacimabNormalizeInjectionTime($injTime);

    // 建表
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

    $candidateIds = marstacimabPatientCandidates($db, $patientId);
    $placeholders = implode(',', array_fill(0, count($candidateIds), '?'));
    $stmt = $db->prepare("UPDATE marstacimab_records SET drug_spec_mg = ?, injection_time = ? WHERE id = ? AND patient_id IN ($placeholders)");
    $stmt->execute(array_merge([$specMg, $injTime, $recordId], $candidateIds));

    if ($stmt->rowCount() > 0) {
        echo json_encode(['success' => true, 'message' => '修改成功']);
    } else {
        $check = $db->prepare("SELECT id FROM marstacimab_records WHERE id = ? AND patient_id IN ($placeholders) LIMIT 1");
        $check->execute(array_merge([$recordId], $candidateIds));
        echo json_encode($check->fetchColumn()
            ? ['success' => true, 'message' => '记录未发生变化']
            : ['success' => false, 'message' => '记录不存在']);
    }
} catch (InvalidArgumentException $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('update_marstacimab_record failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => '修改失败，请稍后重试']);
}
