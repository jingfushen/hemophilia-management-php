<?php
/**
 * 数据库配置文件
 * 血友病患者管理系统 API
 */

// ==================== 加载 .env ====================
$envFile = __DIR__ . '/../../.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            // 移除可能的引号
            if ((strpos($value, '"') === 0 && strrpos($value, '"') === strlen($value)-1) ||
                (strpos($value, "'") === 0 && strrpos($value, "'") === strlen($value)-1)) {
                $value = substr($value, 1, -1);
            }
            // 系统级环境变量优先，使 Docker 等部署方式可以覆盖 .env 中的本地值。
            if (getenv($key) === false) {
                putenv("$key=$value");
                $_ENV[$key] = $value;
            }
        }
    }
}

// 数据库配置 — 从环境变量读取，无默认回退
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_PORT', (int) (getenv('DB_PORT') ?: 3306));
define('DB_NAME', getenv('DB_NAME') ?: 'hemophilia_db');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');
define('DB_CHARSET', getenv('DB_CHARSET') ?: 'utf8mb4');

// GLM API — 必须通过环境变量或 .env 配置，禁止在代码中硬编码密钥
define('GLM_API_KEY', getenv('GLM_API_KEY') ?: '');
define('GLM_API_BASE', getenv('GLM_API_BASE') ?: 'https://open.bigmodel.cn/api/paas/v4');

// DeepSeek API — 必须通过环境变量或 .env 配置，禁止在代码中硬编码密钥
define('DEEPSEEK_API_KEY', getenv('DEEPSEEK_API_KEY') ?: '');
define('DEEPSEEK_API_BASE', getenv('DEEPSEEK_API_BASE') ?: 'https://api.deepseek.com');
define('DEEPSEEK_MODEL', getenv('DEEPSEEK_MODEL') ?: 'deepseek-v4-pro');
define('DEEPSEEK_THINKING_TYPE', getenv('DEEPSEEK_THINKING_TYPE') ?: 'enabled');
define('DEEPSEEK_REASONING_EFFORT', getenv('DEEPSEEK_REASONING_EFFORT') ?: 'high');
define('AI_ROUTER_MODEL', getenv('AI_ROUTER_MODEL') ?: DEEPSEEK_MODEL);
define('AI_ROUTER_TIMEOUT_SECONDS', max(3, (int)(getenv('AI_ROUTER_TIMEOUT_SECONDS') ?: 8)));
define('AI_CONTEXT_CHAR_BUDGET', max(4000, (int)(getenv('AI_CONTEXT_CHAR_BUDGET') ?: 18000)));
define('AI_HISTORY_MESSAGE_LIMIT', max(6, (int)(getenv('AI_HISTORY_MESSAGE_LIMIT') ?: 20)));
define('AI_SUMMARY_MAX_CHARS', max(400, (int)(getenv('AI_SUMMARY_MAX_CHARS') ?: 1200)));

// 设置时区
date_default_timezone_set('Asia/Shanghai');

// 错误报告 — 生产环境关闭 display_errors
error_reporting(E_ALL);
ini_set('display_errors', getenv('APP_DEBUG') === 'true' ? '1' : '0');
ini_set('error_log', __DIR__ . '/../../logs/php-error.log');

// CORS 配置 — 限制可信来源
$allowedOrigins = [
    'http://localhost',
    'http://127.0.0.1',
    'http://localhost:8080',
    'http://localhost:3000',
];

$extraOrigins = getenv('ALLOWED_ORIGINS') ?: getenv('PUBLIC_ORIGINS') ?: '';
if ($extraOrigins !== '') {
    foreach (explode(',', $extraOrigins) as $extraOrigin) {
        $extraOrigin = trim($extraOrigin);
        if ($extraOrigin !== '') {
            $allowedOrigins[] = $extraOrigin;
        }
    }
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigin = '';
if ($origin !== '') {
    if (in_array($origin, $allowedOrigins, true)) {
        $allowedOrigin = $origin;
    } else {
        $originHost = parse_url($origin, PHP_URL_HOST) ?: '';
        $originPort = parse_url($origin, PHP_URL_PORT);
        $originHostWithPort = strtolower($originHost . ($originPort ? ':' . $originPort : ''));
        $requestHosts = [
            $_SERVER['HTTP_HOST'] ?? '',
            $_SERVER['HTTP_X_FORWARDED_HOST'] ?? '',
        ];

        foreach ($requestHosts as $requestHost) {
            $requestHost = strtolower(trim(explode(',', $requestHost)[0]));
            $requestHostWithoutPort = strtolower(preg_replace('/:\d+$/', '', $requestHost));
            if ($requestHost !== '' && ($originHostWithPort === $requestHost || strtolower($originHost) === $requestHostWithoutPort)) {
                $allowedOrigin = $origin;
                break;
            }
        }
    }
}

if ($allowedOrigin !== '') {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Login-Type, X-User-Id');
header('Access-Control-Allow-Credentials: true');
header('Content-Type: application/json; charset=utf-8');

// 安全响应头
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

// 处理预检请求
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

/**
 * 获取数据库连接
 * @return PDO
 */
function getDBConnection() {
    static $pdo = null;
    
    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => '数据库连接失败: ' . $e->getMessage()]);
            exit();
        }
    }
    
    return $pdo;
}

/**
 * 统一返回 JSON 响应
 * 自动兼容两种调用约定：
 *   (success, message, data) - 主 API 约定
 *   (success, data, message) - admin-panel / doctor-management 约定
 *
 * @param bool   $success
 * @param mixed  $arg2   若为 string 则视为 message；若为 array/object/null 则视为 data
 * @param mixed  $arg3   若 $arg2 被识别为 data，则此参数为 message；否则为 data
 */
function jsonResponse($success, $arg2 = '', $arg3 = []) {
    if (is_array($arg2) || is_object($arg2) || $arg2 === null) {
        // 调用约定: (success, data, message)
        $data    = $arg2 ?: [];
        $message = is_string($arg3) ? $arg3 : '';
    } else {
        // 调用约定: (success, message, data)
        $message = (string) $arg2;
        $data    = is_array($arg3) ? $arg3 : [];
    }

    $response = [
        'success' => $success,
        'message' => $message,
    ];

    if (!empty($data)) {
        $response['data'] = $data;
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE);
    exit();
}

/**
 * 验证密码
 * @param string $password 用户输入的明文密码
 * @param string $hash 数据库存储的哈希密码
 * @return bool
 */
function verifyPassword($password, $hash) {
    return password_verify($password, $hash);
}

// JWT generateToken() 已移除（死代码，无调用者，签名密钥为占位符）
// 实际认证使用 sessions 表 token-base 机制（见 security.php）

/**
 * 获取 POST 请求体（支持 JSON 和表单）
 * @return array
 */
function getRequestBody() {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    
    if (strpos($contentType, 'application/json') !== false) {
        $json = file_get_contents('php://input');
        return json_decode($json, true) ?? [];
    }
    
    return $_POST;
}

/**
 * Get GLM API key (env override supported).
 * @return string
 */
function getGLMApiKey() {
    return GLM_API_KEY;
}

/**
 * Get GLM base URL.
 * @return string
 */
function getGLMApiBase() {
    return GLM_API_BASE;
}

/**
 * Get DeepSeek API key (env override supported).
 * @return string
 */
function getDeepSeekApiKey() {
    return DEEPSEEK_API_KEY;
}

/**
 * Get DeepSeek API base URL.
 * @return string
 */
function getDeepSeekApiBase() {
    return DEEPSEEK_API_BASE;
}

/**
 * Get DeepSeek model name (env override supported).
 * @return string
 */
function getDeepSeekModel() {
    return DEEPSEEK_MODEL;
}

/**
 * Get DeepSeek thinking mode.
 * @return string
 */
function getDeepSeekThinkingType() {
    return DEEPSEEK_THINKING_TYPE;
}

/**
 * Get DeepSeek reasoning effort.
 * @return string
 */
function getDeepSeekReasoningEffort() {
    return DEEPSEEK_REASONING_EFFORT;
}

/**
 * Apply DeepSeek reasoning options to a chat completions payload.
 * @param array $body
 * @param array $options
 * @return array
 */
function withDeepSeekReasoningOptions($body, $options = []) {
    $thinkingType = $options['thinking_type'] ?? getDeepSeekThinkingType();
    $reasoningEffort = $options['reasoning_effort'] ?? getDeepSeekReasoningEffort();

    if (is_string($thinkingType) && trim($thinkingType) !== '') {
        $body['thinking'] = ['type' => trim($thinkingType)];
    }
    if (is_string($reasoningEffort) && trim($reasoningEffort) !== '') {
        $body['reasoning_effort'] = trim($reasoningEffort);
    }

    return $body;
}

/**
 * Locate a CA bundle for PHP cURL on Windows/local deployments.
 * @return string
 */
function getCurlCaInfoPath() {
    static $caPath = null;
    if ($caPath !== null) {
        return $caPath;
    }

    $candidates = [
        getenv('CURL_CA_BUNDLE') ?: '',
        getenv('SSL_CERT_FILE') ?: '',
        ini_get('curl.cainfo') ?: '',
        ini_get('openssl.cafile') ?: '',
        __DIR__ . '/../../cacert.pem',
        'D:/EServer-data/childApp/tool/phpMyAdmin/vendor/composer/ca-bundle/res/cacert.pem',
    ];

    foreach ($candidates as $candidate) {
        if (is_string($candidate) && $candidate !== '' && is_file($candidate)) {
            $caPath = $candidate;
            return $caPath;
        }
    }

    $caPath = '';
    return $caPath;
}

/**
 * Apply CA options to a cURL handle without disabling certificate validation.
 * @param CurlHandle|resource $ch
 * @return void
 */
function applyCurlCaInfo($ch) {
    $caPath = getCurlCaInfoPath();
    if ($caPath !== '') {
        curl_setopt($ch, CURLOPT_CAINFO, $caPath);
    }
}

// ==================== 全局认证中间件 ====================
// 所有 API 请求自动验证会话 token（除公共端点外）
// 注意：在添加新的前端页面后，需确保其包含 auth-interceptor.js
// 公共端点列表 — 登录/注册/文件预览等不需要认证的接口

$publicEndpoints = [
    'patient_login.php',
    'patient_register.php',
    'doctor_login.php',
    'message_image.php',
    'report_view.php',
    'export_pdf.php',
];

$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
$scriptBase = basename($scriptName);
$isPublic = in_array($scriptBase, $publicEndpoints, true);
$normalizedScript = str_replace('\\', '/', $scriptName);

// 医生邀请详情与凭一次性令牌注册必须允许未登录访问；医生列表、创建邀请等操作仍由下方管理员权限保护。
if (strpos($normalizedScript, '/admin-panel/api/doctors.php') !== false) {
    $doctorInviteAction = $_GET['action'] ?? '';
    if (in_array($doctorInviteAction, ['invite_detail', 'register_by_invite'], true)) {
        $isPublic = true;
    }
}

// admin.php 仅 login 动作公开
if ($scriptBase === 'admin.php') {
    $action = $_GET['action'] ?? '';
    $isPublic = ($action === 'login');
}

if (!$isPublic && PHP_SAPI !== 'cli') {
    require_once __DIR__ . '/security.php';
    $authContext = requireAuth();
    $GLOBALS['CURRENT_AUTH'] = $authContext;

    $loginType = $authContext['login_type'] ?? '';
    $adminOnlyEndpoints = [
        'cleanup_logs.php',
        'clear_cache.php',
        'diagnostics.php',
        'export_db_schema.php',
        'init_dicom.php',
        'optimize_database.php',
    ];
    $doctorOnlyEndpoints = [
        'get_doctor_info.php',
        'get_messages.php',
        'reply_message.php',
    ];

    $requiresAdmin = in_array($scriptBase, $adminOnlyEndpoints, true)
        || strpos($normalizedScript, '/admin-panel/api/') !== false;
    $endpointAction = $_GET['action'] ?? '';
    $doctorManagementPatientAllowed = strpos($normalizedScript, '/doctor-management/api/') !== false
        && (
            ($scriptBase === 'bleeding_report.php' && $endpointAction === 'generate')
            || ($scriptBase === 'bleeding_risk_analysis.php' && $endpointAction === 'analyze')
        );
    $requiresDoctor = in_array($scriptBase, $doctorOnlyEndpoints, true)
        || (strpos($normalizedScript, '/doctor-management/api/') !== false && !$doctorManagementPatientAllowed)
        || strpos($normalizedScript, '/doctor-messages/api/') !== false;

    if ($requiresAdmin && $loginType !== 'admin') {
        http_response_code(403);
        jsonResponse(false, '仅管理员可访问该接口');
    }

    if ($requiresDoctor && !in_array($loginType, ['doctor', 'admin'], true)) {
        http_response_code(403);
        jsonResponse(false, '仅医生或管理员可访问该接口');
    }
}
