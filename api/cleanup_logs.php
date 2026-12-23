<?php
/**
 * 清理日志 API
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';

$auth = authenticateRequest();
if (!$auth || ($auth['login_type'] ?? '') !== 'admin') {
    http_response_code(403);
    jsonResponse(false, '仅管理员可清理日志');
}

require_once __DIR__ . '/includes/performance-monitor.php';

try {
    $days = isset($_POST['days']) ? (int)$_POST['days'] : 7;
    PerformanceMonitor::cleanupOldLogs($days);

    echo json_encode(['success' => true, 'message' => "已清理 {$days} 天前的旧日志"]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
