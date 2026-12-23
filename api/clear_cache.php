<?php
/**
 * 清除缓存 API
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';

$auth = authenticateRequest();
if (!$auth || ($auth['login_type'] ?? '') !== 'admin') {
    http_response_code(403);
    jsonResponse(false, '仅管理员可清除缓存');
}

require_once __DIR__ . '/includes/cache-wrapper.php';
require_once __DIR__ . '/includes/db-optimizer.php';

try {
    // 清除 API 缓存
    CacheWrapper::clearCache();

    // 清除数据库缓存
    $cacheDir = __DIR__ . '/../cache/db/';
    if (is_dir($cacheDir)) {
        $files = glob($cacheDir . '*.cache');
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    // 清除 FastCGI 缓存（Nginx）
    // 注意：这需要 Nginx 配置支持

    echo json_encode(['success' => true, 'message' => '缓存已清除']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
