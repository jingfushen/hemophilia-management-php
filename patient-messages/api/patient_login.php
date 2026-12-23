<?php
/**
 * 患者登录 API
 * POST /api/patient_login.php
 * 
 * 请求参数:
 * - phone: 手机号（必填）
 * - password: 密码（必填）
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "登录成功",
 *   "data": {
 *     "id": 1,
 *     "phone": "13800138000",
 *     "name": "患者姓名",
 *     "age": 28,
 *     "province": "广东省",
 *     "city": "广州市",
 *     "baseline_activity": 2.5,
 *     "weight": 68.5,
 *     "half_life": 12.0,
 *     "recovery_rate": 200.0,
 *     "inhibitor": 0
 *   }
 * }
 */

// CORS 由 config.php 处理
header('Content-Type: application/json; charset=utf-8');

// 处理OPTIONS预检请求
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// 动态确定 config.php 路径
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}
require_once __DIR__ . '/../../api/includes/security.php';

// 只允许 POST 请求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

// 获取请求参数
$body = getRequestBody();

// 必填字段验证
if (empty($body['phone'])) {
    jsonResponse(false, '手机号不能为空');
}

if (empty($body['password'])) {
    jsonResponse(false, '密码不能为空');
}

// 验证手机号格式
if (!preg_match('/^1[3-9]\d{9}$/', $body['phone'])) {
    jsonResponse(false, '手机号格式不正确');
}

try {
    $db = getDBConnection();
    
    // 查询患者信息
    $stmt = $db->prepare("
        SELECT 
            id, phone, name, age,
            province, city,
            baseline_activity, weight,
            half_life, recovery_rate,
            inhibitor,
            password
        FROM patients
        WHERE phone = ?
    ");
    
    $stmt->execute([$body['phone']]);
    $patient = $stmt->fetch();
    
    if (!$patient) {
        jsonResponse(false, '手机号不存在');
    }
    
    // 验证密码
    if (!verifyPassword($body['password'], $patient['password'])) {
        jsonResponse(false, '密码错误');
    }
    
    // 登录成功，返回患者信息（不包含密码）
    $patientInfo = [
        'id' => strval($patient['id'] ?? ''),
        'phone' => $patient['phone'] ?? '',
        'name' => $patient['name'] ?? '',
        'age' => (int)($patient['age'] ?? 0),
        'province' => $patient['province'] ?? '',
        'city' => $patient['city'] ?? '',
        'baseline_activity' => is_scalar($patient['baseline_activity'] ?? null) ? floatval($patient['baseline_activity']) : null,
        'weight' => is_scalar($patient['weight'] ?? null) ? floatval($patient['weight']) : null,
        'half_life' => is_scalar($patient['half_life'] ?? null) ? floatval($patient['half_life']) : null,
        'recovery_rate' => is_scalar($patient['recovery_rate'] ?? null) ? floatval($patient['recovery_rate']) : null,
        'inhibitor' => is_scalar($patient['inhibitor'] ?? null) ? intval($patient['inhibitor']) : null
    ];

    // 创建会话 token
    $token = createSessionToken(strval($patient['id'] ?? ''), 'patient');
    $patientInfo['token'] = $token;

    jsonResponse(true, '登录成功', $patientInfo);

} catch (PDOException $e) {
    error_log('患者登录错误: ' . $e->getMessage());
    jsonResponse(false, '登录失败，请稍后重试');
}
