<?php
/**
 * 安全模块 - 血友病管理系统
 * 提供登录频率限制、请求认证、安全头部等功能
 */

// ==================== 配置 ====================
define('MAX_LOGIN_ATTEMPTS', 5);           // 最大登录尝试次数
define('LOGIN_LOCKOUT_MINUTES', 15);       // 锁定时长（分钟）
define('SESSION_EXPIRE_HOURS', 720);       // 会话过期时间（小时）= 30天
define('RATE_LIMIT_WINDOW', 60);           // API请求频率限制窗口（秒）
define('RATE_LIMIT_MAX_REQUESTS', 120);    // 窗口内最大请求数
// CSRF Token 已移除（未使用），交互安全由 token 认证保证

// ==================== 1. 登录频率限制 ====================

/**
 * 检查登录是否被锁定
 * @param string $identifier 手机号或IP
 * @return array ['locked' => bool, 'remaining' => int, 'unlock_in' => int]
 */
function checkLoginRateLimit($identifier) {
    $db = getDBConnection();
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    // 确保表存在
    ensureLoginAttemptsTable($db);

    // 清理过期的锁定记录
    $db->prepare("DELETE FROM login_attempts WHERE locked_until < NOW()")->execute();

    // 查询最近的失败次数
    $stmt = $db->prepare("
        SELECT COUNT(*) as attempts, 
               MAX(locked_until) as locked_until
        FROM login_attempts 
        WHERE identifier = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)
    ");
    $stmt->execute([$identifier, LOGIN_LOCKOUT_MINUTES]);
    $row = $stmt->fetch();

    $attempts = intval($row['attempts']);
    $lockedUntil = $row['locked_until'];

    // 检查是否被锁定
    if ($lockedUntil && strtotime($lockedUntil) > time()) {
        $unlockIn = ceil((strtotime($lockedUntil) - time()) / 60);
        return [
            'locked' => true,
            'remaining' => 0,
            'unlock_in' => $unlockIn,
            'message' => "登录失败次数过多，请 {$unlockIn} 分钟后再试"
        ];
    }

    return [
        'locked' => false,
        'remaining' => max(0, MAX_LOGIN_ATTEMPTS - $attempts),
        'unlock_in' => 0
    ];
}

/**
 * 记录一次登录失败
 * @param string $identifier
 */
function recordLoginFailure($identifier) {
    $db = getDBConnection();
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    ensureLoginAttemptsTable($db);

    // 查询当前失败次数
    $stmt = $db->prepare("SELECT COUNT(*) as cnt FROM login_attempts WHERE identifier = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)");
    $stmt->execute([$identifier, LOGIN_LOCKOUT_MINUTES]);
    $row = $stmt->fetch();
    $count = intval($row['cnt']);

    $lockedUntil = null;
    if ($count >= MAX_LOGIN_ATTEMPTS - 1) {
        // 达到上限，锁定账户
        $lockedUntil = date('Y-m-d H:i:s', time() + LOGIN_LOCKOUT_MINUTES * 60);
    }

    $insert = $db->prepare("
        INSERT INTO login_attempts (identifier, ip_address, created_at, locked_until)
        VALUES (?, ?, NOW(), ?)
    ");
    $insert->execute([$identifier, $ip, $lockedUntil]);
}

/**
 * 清除登录失败记录（登录成功时调用）
 * @param string $identifier
 */
function clearLoginFailures($identifier) {
    $db = getDBConnection();
    $db->prepare("DELETE FROM login_attempts WHERE identifier = ?")->execute([$identifier]);
}

/**
 * 确保 login_attempts 表存在
 */
function ensureLoginAttemptsTable($db) {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    try {
        $db->query("
            CREATE TABLE IF NOT EXISTS login_attempts (
                id INT AUTO_INCREMENT PRIMARY KEY,
                identifier VARCHAR(100) NOT NULL,
                ip_address VARCHAR(45) NOT NULL,
                created_at DATETIME NOT NULL,
                locked_until DATETIME NULL,
                INDEX idx_identifier (identifier),
                INDEX idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        error_log('创建login_attempts表失败: ' . $e->getMessage());
    }
}

// ==================== 2. 基于 Token 的会话认证 ====================

/**
 * 确保 sessions 表存在
 */
function ensureSessionsTable($db) {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    try {
        $db->query("
            CREATE TABLE IF NOT EXISTS sessions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                token VARCHAR(128) NOT NULL UNIQUE,
                user_id VARCHAR(100) NOT NULL,
                login_type VARCHAR(20) NOT NULL,
                ip_address VARCHAR(45) NOT NULL,
                user_agent VARCHAR(500) DEFAULT '',
                created_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                last_activity DATETIME NOT NULL,
                INDEX idx_token (token),
                INDEX idx_user (user_id, login_type),
                INDEX idx_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        error_log('创建 sessions 表失败: ' . $e->getMessage());
    }
}

/**
 * 创建新的会话 Token（登录成功后调用）
 * @param string $userId 用户 ID（患者=手机号，医生=手机号，admin=ID）
 * @param string $loginType 'patient' | 'doctor' | 'admin'
 * @return string 会话 Token
 */
function createSessionToken($userId, $loginType) {
    $db = getDBConnection();
    ensureSessionsTable($db);

    // 生成 64 字节随机 token
    $token = bin2hex(random_bytes(64));
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500);
    $now = date('Y-m-d H:i:s');
    $expires = date('Y-m-d H:i:s', time() + SESSION_EXPIRE_HOURS * 3600);

    $stmt = $db->prepare("
        INSERT INTO sessions (token, user_id, login_type, ip_address, user_agent, created_at, expires_at, last_activity)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$token, $userId, $loginType, $ip, $ua, $now, $expires, $now]);

    return $token;
}

/**
 * 验证会话 Token 并返回会话信息
 * 从 Authorization: Bearer <token> 头读取
 * @return array|false 成功返回 ['user_id', 'login_type', 'token']，失败返回 false
 */
function authenticateRequest() {
    // 从 Authorization 头提取 Bearer token
    $authHeader = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if (empty($authHeader)) {
        return false;
    }

    // 支持 Bearer scheme
    if (preg_match('/^Bearer\s+(.+)$/i', $authHeader, $matches)) {
        $token = $matches[1];
    } else {
        return false;
    }

    if (strlen($token) < 64) {
        return false;
    }

    $db = getDBConnection();
    ensureSessionsTable($db);

    // 清理过期会话（每 100 次请求清理一次，概率性）
    cleanExpiredSessions($db);

    // 查询 token
    $stmt = $db->prepare("
        SELECT user_id, login_type, expires_at
        FROM sessions
        WHERE token = ? AND expires_at > NOW()
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $session = $stmt->fetch();

    if (!$session) {
        return false;
    }

    // 会话有效不代表账号仍然有效。禁用、删除或密码重置后的账号必须立即失效。
    $accountValid = false;
    $userId = (string)$session['user_id'];
    try {
        if ($session['login_type'] === 'patient') {
            $accountStmt = $db->prepare('SELECT 1 FROM patients WHERE id = ? OR phone = ? LIMIT 1');
            $accountStmt->execute([$userId, $userId]);
            $accountValid = (bool)$accountStmt->fetchColumn();
        } elseif ($session['login_type'] === 'doctor') {
            $accountStmt = $db->prepare('SELECT 1 FROM doctors WHERE (id = ? OR phone = ?) AND status = 1 LIMIT 1');
            $accountStmt->execute([$userId, $userId]);
            $accountValid = (bool)$accountStmt->fetchColumn();
        } elseif ($session['login_type'] === 'admin') {
            $accountStmt = $db->prepare('SELECT 1 FROM admins WHERE id = ? LIMIT 1');
            $accountStmt->execute([$userId]);
            $accountValid = (bool)$accountStmt->fetchColumn();
        }
    } catch (Throwable $e) {
        error_log('会话账号状态复核失败: ' . $e->getMessage());
        return false;
    }

    if (!$accountValid) {
        $db->prepare('DELETE FROM sessions WHERE token = ?')->execute([$token]);
        return false;
    }

    // 更新最后活动时间
    $updateStmt = $db->prepare("UPDATE sessions SET last_activity = NOW() WHERE token = ?");
    $updateStmt->execute([$token]);

    return [
        'user_id' => $session['user_id'],
        'login_type' => $session['login_type'],
        'token' => $token
    ];
}

/**
 * 要求认证，未通过则返回 401
 * @return array 认证信息 ['user_id', 'login_type', 'token']
 */
function requireAuth() {
    $auth = authenticateRequest();
    if (!$auth) {
        http_response_code(401);
        jsonResponse(false, '登录已过期，请重新登录');
        exit();
    }
    return $auth;
}

function getCurrentAuthContext() {
    if (isset($GLOBALS['CURRENT_AUTH']) && is_array($GLOBALS['CURRENT_AUTH'])) {
        return $GLOBALS['CURRENT_AUTH'];
    }
    return authenticateRequest();
}

function getPatientAuthCandidates($db, $auth = null) {
    $auth = $auth ?: getCurrentAuthContext();
    if (!$auth || ($auth['login_type'] ?? '') !== 'patient') {
        return [];
    }

    $userId = trim((string)($auth['user_id'] ?? ''));
    if ($userId === '') {
        return [];
    }

    $candidates = [$userId];
    try {
        $stmt = $db->prepare('SELECT id, phone FROM patients WHERE id = ? OR phone = ? LIMIT 1');
        $stmt->execute([$userId, $userId]);
        $patient = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($patient) {
            if (!empty($patient['id'])) $candidates[] = (string)$patient['id'];
            if (!empty($patient['phone'])) $candidates[] = (string)$patient['phone'];
        }
    } catch (Throwable $e) {
        error_log('getPatientAuthCandidates failed: ' . $e->getMessage());
    }

    return array_values(array_unique(array_filter($candidates, function($value) {
        return $value !== null && $value !== '';
    })));
}

function assertPatientResourceAccess($db, $patientIdentifier) {
    $auth = getCurrentAuthContext();
    if (!$auth) {
        http_response_code(401);
        jsonResponse(false, '登录已过期，请重新登录');
    }

    $loginType = $auth['login_type'] ?? '';
    if ($loginType !== 'patient') {
        return true;
    }

    $requested = trim((string)$patientIdentifier);
    $allowed = getPatientAuthCandidates($db, $auth);
    if ($requested !== '' && in_array($requested, $allowed, true)) {
        return true;
    }

    http_response_code(403);
    jsonResponse(false, '无权访问其他患者的数据');
}

/**
 * 销毁会话（登出时调用）
 * @param string $token
 */
function destroySession($token) {
    $db = getDBConnection();
    ensureSessionsTable($db);
    $stmt = $db->prepare("DELETE FROM sessions WHERE token = ?");
    $stmt->execute([$token]);
}

/**
 * 清理过期会话
 */
function cleanExpiredSessions($db) {
    // 概率性清理：每 100 次请求清理一次，避免每次请求都查
    static $lastClean = null;
    if ($lastClean === null) {
        $lastClean = mt_rand(0, 99);
    }

    if (mt_rand(0, 99) === $lastClean) {
        try {
            $db->exec("DELETE FROM sessions WHERE expires_at < NOW()");
        } catch (PDOException $e) {
            error_log('清理过期会话失败: ' . $e->getMessage());
        }
    }
}

// ==================== 3. 安全头部 ====================

/**
 * 设置安全响应头
 */
function setSecurityHeaders() {
    // 防止MIME类型嗅探
    header('X-Content-Type-Options: nosniff');
    // 防止点击劫持
    header('X-Frame-Options: SAMEORIGIN');
    // XSS防护
    header('X-XSS-Protection: 1; mode=block');
    // 引用策略
    header('Referrer-Policy: strict-origin-when-cross-origin');
    // 权限策略
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

// ==================== 5. 输入清理 ====================

/**
 * 清理字符串输入
 * @param string $input
 * @return string
 */
function sanitizeInput($input) {
    if (is_string($input)) {
        $input = trim($input);
        $input = stripslashes($input);
        $input = htmlspecialchars($input, ENT_QUOTES, 'UTF-8');
    }
    return $input;
}

/**
 * 清理数组输入（递归）
 * @param array $arr
 * @return array
 */
function sanitizeArray($arr) {
    foreach ($arr as $key => $value) {
        if (is_array($value)) {
            $arr[$key] = sanitizeArray($value);
        } elseif (is_string($value)) {
            $arr[$key] = sanitizeInput($value);
        }
    }
    return $arr;
}
