<?php
// admin-panel相关 API 接口

require_once 'config.php';
require_once __DIR__ . '/../../api/includes/security.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($method) {
    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);

        switch ($action) {
            case 'login':
                // admin-panel登录
                handleLogin($data);
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'GET':
        switch ($action) {
            case 'stats':
                // 获取统计数据
                getStats();
                break;

            case 'recent-activity':
                // 获取最近活动
                getRecentActivity();
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    default:
        jsonResponse(false, null, '不支持的请求方法');
}

// 处理登录
function handleLogin($data) {
    if (!isset($data['username']) || !isset($data['password'])) {
        jsonResponse(false, null, '账号和密码不能为空');
    }

    $username = $data['username'];
    $password = $data['password'];

    $pdo = getDBConnection();

    try {
        // 检查登录频率限制
        $rateLimit = checkLoginRateLimit('admin_' . $username);
        if ($rateLimit['locked']) {
            jsonResponse(false, null, $rateLimit['message']);
        }

        // 查询admin-panel表
        $stmt = $pdo->prepare("SELECT id, username, name, role, password FROM admins WHERE username = ?");
        $stmt->execute([$username]);
        $admin = $stmt->fetch();

        if ($admin && password_verify($password, $admin['password'])) {
            // 移除密码字段后返回
            unset($admin['password']);

            // 登录成功 - 清除失败记录
            clearLoginFailures('admin_' . $username);

            // 创建会话 token
            $token = createSessionToken(strval($admin['id']), 'admin');
            $admin['token'] = $token;

            // 记录登录日志
            $logStmt = $pdo->prepare("INSERT INTO login_logs (user_type, user_id, ip_address, user_agent, status) VALUES (?, ?, ?, ?, ?)");
            $logStmt->execute([
                'admin',
                $admin['id'],
                $_SERVER['REMOTE_ADDR'] ?? null,
                substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255), // 确保不超过字段长度限制
                'success'
            ]);

            jsonResponse(true, $admin, '登录成功');
        } else {
            // 记录失败次数
            recordLoginFailure('admin_' . $username);
            jsonResponse(false, null, '账号或密码错误');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '登录失败: ' . $e->getMessage());
    }
}

// 获取统计数据
function getStats() {
    $pdo = getDBConnection();

    try {
        // 总患者数
        $patientStmt = $pdo->query("SELECT COUNT(*) as count FROM patients");
        $totalPatients = $patientStmt->fetch()['count'];

        // 总医生数
        $doctorStmt = $pdo->query("SELECT COUNT(*) as count FROM doctors WHERE status = 1");
        $totalDoctors = $doctorStmt->fetch()['count'];

        // 待回复留言数
        $messageStmt = $pdo->query("SELECT COUNT(*) as count FROM patient_messages WHERE status = 'pending'");
        $pendingMessages = $messageStmt->fetch()['count'];

        // 今日登录数
        $today = date('Y-m-d');
        $loginStmt = $pdo->prepare("SELECT COUNT(*) as count FROM login_logs WHERE DATE(login_time) = ?");
        $loginStmt->execute([$today]);
        $todayLogins = $loginStmt->fetch()['count'];

        jsonResponse(true, [
            'totalPatients' => $totalPatients,
            'totalDoctors' => $totalDoctors,
            'pendingMessages' => $pendingMessages,
            'todayLogins' => $todayLogins
        ]);
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取统计数据失败: ' . $e->getMessage());
    }
}

// 获取最近活动
function getRecentActivity() {
    $pdo = getDBConnection();

    try {
        $stmt = $pdo->query("SELECT ll.login_time as time, 
            CASE 
                WHEN ll.user_type = 'patient' THEN (SELECT name FROM patients WHERE id = ll.user_id)
                ELSE (SELECT name FROM admins WHERE id = ll.user_id)
            END as user,
            CASE 
                WHEN ll.user_type = 'patient' THEN '患者登录'
                WHEN ll.user_type = 'admin' THEN '管理员登录'
                ELSE '系统操作'
            END as action,
            ll.status
            FROM login_logs ll
            ORDER BY ll.login_time DESC
            LIMIT 10");

        $activities = $stmt->fetchAll();

        jsonResponse(true, $activities);
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取最近活动失败: ' . $e->getMessage());
    }
}
