<?php
/**
 * 删除注射记录（兼容 patient_id / phone）
 * POST /api/delete_injection_record.php
 * body: { record_id|id, patient_id|phone }
 */

if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
    require_once __DIR__ . '/../../api/includes/cache-wrapper.php';
    require_once __DIR__ . '/../../api/includes/bleeding-risk-state.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
    require_once __DIR__ . '/../../../api/includes/cache-wrapper.php';
    require_once __DIR__ . '/../../../api/includes/bleeding-risk-state.php';
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

$body = getRequestBody();
$recordId = is_scalar($body['record_id'] ?? ($body['id'] ?? 0)) ? intval($body['record_id'] ?? ($body['id'] ?? 0)) : 0;
$identity = trim((string)($body['patient_id'] ?? ($body['phone'] ?? '')));

if ($recordId <= 0) {
    jsonResponse(false, 'record_id 不能为空');
}
if ($identity === '') {
    jsonResponse(false, 'patient_id 不能为空');
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $identity);

    $candidateIds = [$identity];

    // identity 作为患者ID时补手机号
    $phoneStmt = $db->prepare('SELECT phone FROM patients WHERE id = ? LIMIT 1');
    $phoneStmt->execute([$identity]);
    $phone = $phoneStmt->fetchColumn();
    if (!empty($phone) && !in_array((string)$phone, $candidateIds, true)) {
        $candidateIds[] = (string)$phone;
    }

    // identity 作为手机号时补患者ID
    if (preg_match('/^1[3-9]\d{9}$/', $identity)) {
        $idStmt = $db->prepare('SELECT id FROM patients WHERE phone = ? LIMIT 1');
        $idStmt->execute([$identity]);
        $idByPhone = $idStmt->fetchColumn();
        if (!empty($idByPhone) && !in_array((string)$idByPhone, $candidateIds, true)) {
            $candidateIds[] = (string)$idByPhone;
        }
    }

    $recStmt = $db->prepare('SELECT id, patient_id FROM injection_records WHERE id = ? LIMIT 1');
    $recStmt->execute([$recordId]);
    $record = $recStmt->fetch(PDO::FETCH_ASSOC);
    if (!$record) {
        jsonResponse(false, '记录不存在');
    }

    $ownerPatientId = (string)($record['patient_id'] ?? '');
    if (!in_array($ownerPatientId, $candidateIds, true)) {
        jsonResponse(false, '记录不存在或无权限删除');
    }

    try {
        $db->prepare("DELETE FROM risk_alerts WHERE source_record_id = ? AND source IN ('auto_bleeding', 'bleeding_auto_analysis')")
            ->execute([$recordId]);
    } catch (Throwable $e) {
        error_log('delete risk_alerts failed: ' . $e->getMessage());
    }

    try {
        $db->prepare('DELETE FROM bleeding_event_reports WHERE injection_record_id = ?')
            ->execute([$recordId]);
    } catch (Throwable $e) {
        error_log('delete bleeding_event_reports failed: ' . $e->getMessage());
    }

    $delStmt = $db->prepare('DELETE FROM injection_records WHERE id = ? AND patient_id = ?');
    $delStmt->execute([$recordId, $ownerPatientId]);

    if ($delStmt->rowCount() <= 0) {
        jsonResponse(false, '删除失败，记录未变更');
    }

    if (class_exists('CacheWrapper')) {
        $cacheKeys = array_values(array_unique(array_merge($candidateIds, [$ownerPatientId])));
        foreach ($cacheKeys as $pid) {
            CacheWrapper::clearCache('injection_records_' . $pid);
            CacheWrapper::clearCache('injection_records_v2_' . $pid);
        }
    }

    rebuildBleedingDerivedState($db, $ownerPatientId);

    jsonResponse(true, '记录删除成功', [
        'deleted_id' => $recordId,
        'patient_id' => $ownerPatientId
    ]);
} catch (PDOException $e) {
    error_log('删除注射记录错误: ' . $e->getMessage());
    jsonResponse(false, '删除失败，请稍后重试');
}
