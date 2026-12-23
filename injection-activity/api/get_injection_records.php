<?php
/**
 * 获取患者注射记录（实时，无缓存）
 * 支持 GET / POST：patient_id 或 phone
 */

// 动态确定 config.php 路径
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}

// 禁止任何层缓存，确保注射页实时刷新
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    jsonResponse(false, '请求方法不允许');
}

$body = [];
if ($method === 'POST') {
    $body = getRequestBody();
}

$patientId = '';
if ($method === 'GET') {
    $patientId = trim((string)($_GET['patient_id'] ?? ($_GET['phone'] ?? '')));
} else {
    $patientId = trim((string)($body['patient_id'] ?? ($body['phone'] ?? '')));
}

if ($patientId === '') {
    jsonResponse(false, 'patient_id 不能为空');
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patientId);

    // 兼容：patient_id 可能是自增ID，也可能是手机号
    $candidateIds = [$patientId];

    // 入参是患者ID时，补充手机号
    $phoneStmt = $db->prepare('SELECT phone FROM patients WHERE id = ? LIMIT 1');
    $phoneStmt->execute([$patientId]);
    $phone = $phoneStmt->fetchColumn();
    if (!empty($phone) && !in_array((string)$phone, $candidateIds, true)) {
        $candidateIds[] = (string)$phone;
    }

    // 入参是手机号时，补充患者ID
    if (preg_match('/^1[3-9]\d{9}$/', $patientId)) {
        $idStmt = $db->prepare('SELECT id FROM patients WHERE phone = ? LIMIT 1');
        $idStmt->execute([$patientId]);
        $idByPhone = $idStmt->fetchColumn();
        if (!empty($idByPhone) && !in_array((string)$idByPhone, $candidateIds, true)) {
            $candidateIds[] = (string)$idByPhone;
        }
    }

    $placeholders = implode(',', array_fill(0, count($candidateIds), '?'));
    $sql = "
        SELECT
            id,
            patient_id,
            injection_time,
            injection_dosage,
            factor_type,
            post_injection_activity,
            injection_site,
            bleeding_site,
            bleeding_side,
            notes,
            created_at
        FROM injection_records
        WHERE patient_id IN ($placeholders)
        ORDER BY injection_time DESC
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute($candidateIds);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 兼容前端旧字段
    foreach ($records as &$row) {
        $row['injection_date'] = isset($row['injection_time']) ? (string)$row['injection_time'] : '';
        $row['dose'] = isset($row['injection_dosage']) ? floatval($row['injection_dosage']) : 0;
    }

    jsonResponse(true, '获取成功', $records);
} catch (PDOException $e) {
    error_log('获取注射记录错误: ' . $e->getMessage());
    jsonResponse(false, '获取失败，请稍后重试');
}
