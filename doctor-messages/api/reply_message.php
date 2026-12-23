<?php
/**
 * 医生回复留言 API
 * POST /api/reply_message.php
 * 
 * 请求参数:
 * - message_id: 留言ID
 * - doctor_id: 医生ID
 * - reply_content: 回复内容
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "回复成功",
 *   "data": {
 *     "reply_id": 1
 *   }
 * }
 */

// 动态确定 config.php 路径
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}

// 只允许 POST 请求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

// 获取请求参数
$body = getRequestBody();

foreach (['message_id', 'doctor_id', 'reply_content'] as $field) {
    if (array_key_exists($field, $body) && $body[$field] !== null && !is_scalar($body[$field])) {
        jsonResponse(false, $field . '格式不正确');
    }
}

// 必填字段验证
$required_fields = [
    'message_id' => '留言ID',
    'reply_content' => '回复内容'
];

foreach ($required_fields as $field => $label) {
    if (empty($body[$field])) {
        jsonResponse(false, $label . '不能为空');
    }
}

$message_id = isset($body['message_id']) ? (is_scalar($body['message_id']) ? intval($body['message_id']) : 0) : 0;
$auth = getCurrentAuthContext();
$loginType = $auth['login_type'] ?? '';
$bodyDoctorId = trim(strval($body['doctor_id'] ?? ''));
$doctor_id = $loginType === 'doctor' ? trim(strval($auth['user_id'] ?? '')) : $bodyDoctorId;
if ($loginType === 'doctor' && $bodyDoctorId !== '' && $bodyDoctorId !== $doctor_id) {
    jsonResponse(false, '无权以其他医生身份回复');
}
if ($doctor_id === '') {
    jsonResponse(false, '医生ID不能为空');
}
$reply_content = trim((string)$body['reply_content']);
if (mb_strlen($reply_content, 'UTF-8') > 2000) {
    jsonResponse(false, '回复内容过长，请控制在2000字以内');
}

try {
    $db = getDBConnection();

    // 在读取状态前先锁定留言行，防止两个医生同时通过“待回复”检查。
    $db->beginTransaction();
    $stmt = $db->prepare("SELECT id, status FROM patient_messages WHERE id = ? FOR UPDATE");
    $stmt->execute([$message_id]);
    $message = $stmt->fetch();
    
    if (!$message) {
        $db->rollBack();
        jsonResponse(false, '留言不存在');
    }
    
    // 检查是否已经回复
    if ($message['status'] !== 'pending') {
        $db->rollBack();
        jsonResponse(false, '该留言已回复或不可回复');
    }
    
    // 检查医生是否存在
    $stmt = $db->prepare("SELECT id FROM doctors WHERE id = ? AND status = 1");
    $stmt->execute([$doctor_id]);
    $doctor = $stmt->fetch();
    
    if (!$doctor) {
        $db->rollBack();
        jsonResponse(false, '医生不存在或已禁用');
    }
    
    // 插入回复
    $stmt = $db->prepare("
        INSERT INTO doctor_replies 
        (message_id, doctor_id, reply_content, created_at)
        VALUES 
        (?, ?, ?, NOW())
    ");
    $stmt->execute([$message_id, $doctor_id, $reply_content]);
    $reply_id = $db->lastInsertId();
    
    // 更新留言状态
    $stmt = $db->prepare("
        UPDATE patient_messages 
        SET status = 'replied', updated_at = NOW()
        WHERE id = ? AND status = 'pending'
    ");
    $stmt->execute([$message_id]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('留言状态更新失败');
    }
    
    // 提交事务
    $db->commit();
    
    jsonResponse(true, '回复成功', [
        'reply_id' => $reply_id
    ]);
    
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('回复留言错误: ' . $e->getMessage());
    jsonResponse(false, '回复失败，请稍后重试');
}
