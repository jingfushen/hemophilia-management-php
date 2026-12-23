<?php
/**
 * 优化数据库 API
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/performance-monitor.php';

$auth = authenticateRequest();
if (!$auth || ($auth['login_type'] ?? '') !== 'admin') {
    http_response_code(403);
    jsonResponse(false, '仅管理员可优化数据库');
}

try {
    $startTime = microtime(true);

    $pdo = getDBConnection();

    // 获取所有表
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

    $results = [];

    foreach ($tables as $table) {
        // 优化表
        $pdo->query("OPTIMIZE TABLE `{$table}`");
        $results[] = [
            'table' => $table,
            'status' => 'optimized'
        ];
    }

    $duration = (microtime(true) - $startTime) * 1000;

    PerformanceMonitor::recordMetric('database_optimize', $duration, 'ms');

    echo json_encode([
        'success' => true,
        'message' => '数据库已优化',
        'data' => [
            'tables' => count($tables),
            'duration' => round($duration, 2) . 'ms',
            'results' => $results
        ]
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
