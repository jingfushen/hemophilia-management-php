<?php
/**
 * 删除马塔西单抗注射记录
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

if ($patientId === '' || $recordId <= 0) { echo json_encode(['success' => false, 'message' => '参数错误']); exit(); }

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patientId);

    $candidateIds = marstacimabPatientIdentifiers($db, $patientId);
    $placeholders = implode(',', array_fill(0, count($candidateIds), '?'));
    $stmt = $db->prepare("DELETE FROM marstacimab_records WHERE id = ? AND patient_id IN ($placeholders)");
    $stmt->execute(array_merge([$recordId], $candidateIds));
    if ($stmt->rowCount() > 0) {
        echo json_encode(['success' => true, 'message' => '删除成功']);
    } else {
        echo json_encode(['success' => false, 'message' => '记录不存在']);
    }
} catch (Throwable $e) {
    error_log('delete_marstacimab_record failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => '删除失败，请稍后重试']);
}
