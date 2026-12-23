<?php
/**
 * 医生登录 API
 * POST /api/doctor_login.php
 * 
 * 请求参数:
 * - phone: 手机号
 * - password: 密码
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "登录成功",
 *   "data": {
 *     "id": 1,
 *     "phone": "13812345678",
 *     "name": "张医生",
 *     "hospital": "北京协和医院",
 *     "department": "血液科"
 *   }
 * }
 * 
 * 失败响应:
 * {
 *   "success": false,
 *   "message": "手机号或密码错误"
 * }
 */

// 动态确定 config.php 路径
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
    require_once __DIR__ . '/../../api/includes/security.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
    require_once __DIR__ . '/../../../api/includes/security.php';
}

setSecurityHeaders();

// 只允许 POST 请求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

// 获取请求参数
$body = getRequestBody();
$phone = $body['phone'] ?? '';
$password = $body['password'] ?? '';

// 参数验证
if (empty($phone) || empty($password)) {
    jsonResponse(false, '手机号和密码不能为空');
}

// 验证手机号格式
if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
    jsonResponse(false, '手机号格式不正确');
}

// ========= 登录频率限制 =========
$rateCheck = checkLoginRateLimit('doctor_' . $phone);
if ($rateCheck['locked']) {
    jsonResponse(false, $rateCheck['message']);
}

try {
    $db = getDBConnection();
    
    // 查询医生信息
    $stmt = $db->prepare("SELECT id, phone, password, name, hospital, department, status FROM doctors WHERE phone = ?");
    $stmt->execute([$phone]);
    $doctor = $stmt->fetch();
    
    // 检查医生是否存在
    if (!$doctor) {
        recordLoginFailure('doctor_' . $phone);
        $remaining = checkLoginRateLimit('doctor_' . $phone);
        $msg = '手机号或密码错误';
        if ($remaining['remaining'] > 0 && $remaining['remaining'] <= 3) {
            $msg .= "（还可尝试 {$remaining['remaining']} 次）";
        }
        jsonResponse(false, $msg);
    }
    
    // 检查账号状态
    if ($doctor['status'] != 1) {
        jsonResponse(false, '账号已被禁用，请联系管理员');
    }
    
    // 验证密码
    if (!verifyPassword($password, $doctor['password'])) {
        recordLoginFailure('doctor_' . $phone);
        $remaining = checkLoginRateLimit('doctor_' . $phone);
        $msg = '手机号或密码错误';
        if ($remaining['remaining'] > 0 && $remaining['remaining'] <= 3) {
            $msg .= "（还可尝试 {$remaining['remaining']} 次）";
        }
        if ($remaining['locked']) {
            $msg = $remaining['message'];
        }
        jsonResponse(false, $msg);
    }

    // 登录成功 - 清除失败记录
    clearLoginFailures('doctor_' . $phone);
    
    // 更新最后登录时间（可选）
    $updateStmt = $db->prepare("UPDATE doctors SET updated_at = NOW() WHERE id = ?");
    $updateStmt->execute([$doctor['id']]);
    
    // 记录登录日志（可选）
    $logStmt = $db->prepare("INSERT INTO login_logs (user_type, user_id, ip_address, user_agent, status) VALUES (?, ?, ?, ?, ?)");
    $logStmt->execute([
        'doctor',
        strval($doctor['id']),
        $_SERVER['REMOTE_ADDR'] ?? '',
        $_SERVER['HTTP_USER_AGENT'] ?? '',
        'success'
    ]);
    
    // 返回医生信息（不包含密码）
    $doctorData = [
        'id' => strval($doctor['id']),
        'phone' => $doctor['phone'],
        'name' => $doctor['name'],
        'hospital' => $doctor['hospital'],
        'department' => $doctor['department']
    ];

    // 创建会话 token
    $token = createSessionToken(strval($doctor['id']), 'doctor');
    $doctorData['token'] = $token;

    jsonResponse(true, '登录成功', $doctorData);

} catch (PDOException $e) {
    // 记录错误日志
    error_log('医生登录错误: ' . $e->getMessage());
    jsonResponse(false, '登录失败，请稍后重试');
}
