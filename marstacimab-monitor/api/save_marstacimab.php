<?php
/**
 * 保存马塔西单抗注射记录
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
$specMg = is_scalar($body['drug_spec_mg'] ?? 0) ? intval($body['drug_spec_mg']) : 0;
$injTime = trim((string)($body['injection_time'] ?? ''));

if ($patientId === '') { echo json_encode(['success' => false, 'message' => '缺少患者信息']); exit(); }
if ($specMg !== 150 && $specMg !== 300) { echo json_encode(['success' => false, 'message' => '药物规格无效']); exit(); }
if ($injTime === '') { echo json_encode(['success' => false, 'message' => '请选择注射时间']); exit(); }

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patientId);
    $patientId = marstacimabCanonicalPatientId($db, $patientId);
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

    $stmt = $db->prepare("INSERT INTO marstacimab_records (patient_id, drug_spec_mg, injection_time, is_protected) VALUES (?, ?, ?, 1)");
    $stmt->execute([$patientId, $specMg, $injTime]);
    $insertId = $db->lastInsertId();

    // 计算保护状态
    $protection = marstacimabProtectionState($injTime);
    $isProtected = $protection['is_protected'] ? 1 : 0;
    $remainH = $protection['remaining_hours'];

    echo json_encode([
        'success' => true,
        'message' => '保存成功',
        'data' => [
            'id' => intval($insertId),
            'drug_spec_mg' => $specMg,
            'injection_time' => $injTime,
            'is_protected' => $isProtected,
            'remaining_hours' => $remainH,
            'protection_period_hours' => 168
        ]
    ]);
} catch (InvalidArgumentException $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('save_marstacimab failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => '保存失败，请稍后重试']);
}
