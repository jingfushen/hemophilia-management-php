<?php
/**
 * 获取医生信息 API
 * GET /api/get_doctor_info.php?doctor_id=1
 * 
 * 请求参数:
 * - doctor_id: 医生ID (必需)
 */

// 动态确定 config.php 路径
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}

$doctorId = trim($_GET['doctor_id'] ?? '');

if (empty($doctorId)) {
    jsonResponse(false, '医生ID不能为空');
}

// doctors.id 是 VARCHAR(11)（手机号），不限制为纯数字

try {
    $db = getDBConnection();
    
    $stmt = $db->prepare("
        SELECT id, name, phone, hospital, department, status, created_at 
        FROM doctors 
        WHERE id = ? AND status = 1
    ");
    $stmt->execute([$doctorId]);
    $doctor = $stmt->fetch();
    
    if ($doctor) {
        jsonResponse(true, '获取成功', $doctor);
    } else {
        jsonResponse(false, '医生不存在');
    }
    
} catch (PDOException $e) {
    error_log('获取医生信息错误: ' . $e->getMessage());
    jsonResponse(false, '获取信息失败，请稍后重试');
}
