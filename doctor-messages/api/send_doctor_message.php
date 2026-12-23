<?php
/**
 * 医生主动给patient-messages API
 * POST /api/send_doctor_message.php
 */

if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

$body = getRequestBody();

foreach (['doctor_id', 'patient_id', 'content'] as $field) {
    if (array_key_exists($field, $body) && $body[$field] !== null && !is_scalar($body[$field])) {
        jsonResponse(false, $field . '格式不正确');
    }
}

$auth = getCurrentAuthContext();
$loginType = $auth['login_type'] ?? '';
$bodyDoctorId = trim(strval($body['doctor_id'] ?? ''));
$doctor_id = $loginType === 'doctor' ? trim(strval($auth['user_id'] ?? '')) : $bodyDoctorId;
$patient_id = isset($body['patient_id']) ? trim((string)$body['patient_id']) : '';
$content = trim((string)($body['content'] ?? ''));

if ($loginType === 'doctor' && $bodyDoctorId !== '' && $bodyDoctorId !== $doctor_id) {
    jsonResponse(false, '无权以其他医生身份发送留言');
}
if (empty($doctor_id)) {
    jsonResponse(false, '医生ID不能为空');
}
if (empty($patient_id)) {
    jsonResponse(false, '患者ID不能为空');
}
if ($content === '') {
    jsonResponse(false, '留言内容不能为空');
}
if (mb_strlen($content, 'UTF-8') > 2000) {
    jsonResponse(false, '留言内容过长，请控制在2000字以内');
}

try {
    $db = getDBConnection();

    $doctorStmt = $db->prepare("SELECT id, department FROM doctors WHERE id = ? AND status = 1 LIMIT 1");
    $doctorStmt->execute([$doctor_id]);
    $doctor = $doctorStmt->fetch();
    if (!$doctor) {
        jsonResponse(false, '医生不存在或已禁用');
    }

    $patientStmt = $db->prepare("
        SELECT id, name, phone, age, province, city, inhibitor
        FROM patients
        WHERE id = ?
        LIMIT 1
    ");
    $patientStmt->execute([$patient_id]);
    $patient = $patientStmt->fetch();
    if (!$patient) {
        jsonResponse(false, '患者不存在');
    }

    $antibody = intval($patient['inhibitor']) === 1 ? 'yes' : 'no';
    $department = $doctor['department'] ?: '血液内科';

    $db->beginTransaction();

    $insertStmt = $db->prepare("
        INSERT INTO patient_messages
        (
            patient_id,
            patient_name,
            phone,
            age,
            province,
            city,
            antibody,
            department,
            content,
            images,
            status,
            created_at,
            updated_at
        )
        VALUES
        (?, ?, ?, ?, ?, ?, ?, ?, '医生主动留言', NULL, 'replied', NOW(), NOW())
    ");

    $insertStmt->execute([
        strval($patient['id']),
        $patient['name'],
        $patient['phone'],
        intval($patient['age']),
        $patient['province'],
        $patient['city'],
        $antibody,
        $department
    ]);

    $messageId = intval($db->lastInsertId());

    // 复用患者端现有的“留言 + 医生回复”展示模型，避免把正文误写入 images 字段。
    $replyStmt = $db->prepare("
        INSERT INTO doctor_replies (message_id, doctor_id, reply_content, created_at)
        VALUES (?, ?, ?, NOW())
    ");
    $replyStmt->execute([$messageId, $doctor_id, $content]);

    $db->commit();

    jsonResponse(true, '发送成功', [
        'message_id' => $messageId
    ]);
} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('send_doctor_message.php error: ' . $e->getMessage());
    jsonResponse(false, '发送失败，请稍后重试');
}

