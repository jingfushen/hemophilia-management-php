<?php
// 初始化管理员账号 - 独立版本
// 仅允许本地访问

if (getenv('ALLOW_ADMIN_INIT') !== 'true') {
    http_response_code(403);
    echo "<h2>初始化已禁用</h2>";
    echo "<p>如确需初始化管理员，请临时设置环境变量 ALLOW_ADMIN_INIT=true，并在完成后关闭。</p>";
    exit();
}

// IP 白名单检查
$allowedIPs = ['127.0.0.1', '::1', 'localhost'];
$clientIP = $_SERVER['REMOTE_ADDR'] ?? '';
$clientIPResolved = gethostbyaddr($clientIP);
if (!in_array($clientIP, $allowedIPs) && !in_array($clientIPResolved, $allowedIPs)) {
    http_response_code(403);
    echo "<h2>禁止访问</h2>";
    echo "<p>此初始化页面仅允许本地访问。</p>";
    echo "<p>你的IP: " . htmlspecialchars($clientIP) . "</p>";
    exit();
}

echo "<h2>初始化管理员账号</h2>";
echo "<pre>";

// 数据库配置（使用环境变量或默认仅本地）
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_PORT', (int) (getenv('DB_PORT') ?: 3306));
define('DB_NAME', getenv('DB_NAME') ?: 'hemophilia_db');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('DB_CHARSET', getenv('DB_CHARSET') ?: 'utf8mb4');

// 创建数据库连接函数
function getDBConnection() {
    try {
        $pdo = new PDO(
            "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET,
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false
            ]
        );
        return $pdo;
    } catch (PDOException $e) {
        throw new Exception('数据库连接失败: ' . $e->getMessage());
    }
}

try {
    $pdo = getDBConnection();
    echo "✓ 数据库连接成功!\n\n";
    
    // 检查是否已有admin-panel
    $stmt = $pdo->query("SELECT COUNT(*) FROM admins");
    $count = $stmt->fetchColumn();
    
    if ($count > 0) {
        echo "管理员账号已存在，无需初始化。\n";
        echo "当前管理员数量: $count\n";
    } else {
        echo "正在创建默认管理员账号...\n\n";
        
        // 创建初始管理员，密码来自环境变量；未配置时生成一次性随机密码
        $superPassword = getenv('INIT_ADMIN_PASSWORD') ?: bin2hex(random_bytes(12));
        $doctorPassword = getenv('INIT_DOCTOR_ADMIN_PASSWORD') ?: bin2hex(random_bytes(12));
        $admins = [
            [
                'username' => 'admin',
                'password' => password_hash($superPassword, PASSWORD_DEFAULT),
                'name' => '系统管理员',
                'role' => 'super_admin'
            ],
            [
                'username' => 'doctor',
                'password' => password_hash($doctorPassword, PASSWORD_DEFAULT),
                'name' => '医生管理员',
                'role' => 'doctor'
            ]
        ];
        
        $sql = "INSERT INTO admins (username, password, name, role) VALUES (?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        
        foreach ($admins as $admin) {
            $stmt->execute([
                $admin['username'],
                $admin['password'],
                $admin['name'],
                $admin['role']
            ]);
            echo "✓ 创建管理员: {$admin['name']} (账号: {$admin['username']})\n";
        }
        
        echo "\n✓ 管理员账号初始化完成!\n\n";
        echo "默认登录信息:\n";
        echo "  超级管理员 - 账号: admin, 密码: {$superPassword}\n";
        echo "  医生管理员 - 账号: doctor, 密码: {$doctorPassword}\n";
        echo "\n请立即保存密码，并关闭 ALLOW_ADMIN_INIT。\n";
    }
    
} catch (Exception $e) {
    echo "✗ 错误: " . $e->getMessage() . "\n";
}

echo "</pre>";
