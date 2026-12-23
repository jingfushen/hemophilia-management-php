<?php
/**
 * 导出数据库结构脚本
 * 通过 SHOW CREATE TABLE 从实际数据库导出最新表结构
 * 访问方式: http://localhost/api/export_db_schema.php
 */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';

$auth = authenticateRequest();
if (!$auth || ($auth['login_type'] ?? '') !== 'admin') {
    http_response_code(403);
    jsonResponse(false, '仅管理员可导出数据库结构');
}

$db = getDBConnection();

// 获取数据库名
$dbName = DB_NAME;

// 获取所有表
$tables = $db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);

if (empty($tables)) {
    jsonResponse(false, '数据库中没有找到任何表');
}

// 按表名排序
sort($tables);

$export = [];
$export[] = "-- =====================================================";
$export[] = "-- 血友病管理系统 - 数据库结构导出（从实际数据库生成）";
$export[] = "-- 导出时间: " . date('Y-m-d H:i:s');
$export[] = "-- 数据库: {$dbName}";
$export[] = "-- 字符集: utf8mb4";
$export[] = "-- 表数量: " . count($tables);
$export[] = "-- =====================================================";
$export[] = "";
$export[] = "SET NAMES utf8mb4;";
$export[] = "SET FOREIGN_KEY_CHECKS = 0;";
$export[] = "";

foreach ($tables as $table) {
    $export[] = "-- ---------------------------";
    $export[] = "-- 表: {$table}";
    $export[] = "-- ---------------------------";
    $export[] = "";

    // 获取 CREATE TABLE 语句
    $stmt = $db->query("SHOW CREATE TABLE `{$table}`");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $createSql = $row['Create Table'] ?? ($row["Create View"] ?? '');

    $export[] = "DROP TABLE IF EXISTS `{$table}`;";
    $export[] = $createSql . ";";
    $export[] = "";
}

// 获取所有视图
$views = $db->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")->fetchAll(PDO::FETCH_COLUMN);

if (!empty($views)) {
    sort($views);
    $export[] = "-- ---------------------------";
    $export[] = "-- 视图";
    $export[] = "-- ---------------------------";
    $export[] = "";

    foreach ($views as $view) {
        $stmt = $db->query("SHOW CREATE VIEW `{$view}`");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $createViewSql = $row['Create View'] ?? '';

        $export[] = "DROP VIEW IF EXISTS `{$view}`;";
        $export[] = $createViewSql . ";";
        $export[] = "";
    }
}

$export[] = "SET FOREIGN_KEY_CHECKS = 1;";
$export[] = "";
$export[] = "-- =====================================================";
$export[] = "-- 导出完成";
$export[] = "-- =====================================================";

$output = implode("\n", $export);

// 保存到文件
$filePath = __DIR__ . '/../../SQL/hemophilia_db_latest.sql';
$dir = dirname($filePath);
if (!is_dir($dir)) {
    mkdir($dir, 0755, true);
}
file_put_contents($filePath, $output);

// 同时输出 JSON 响应
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'success' => true,
    'message' => '数据库结构导出成功',
    'data' => [
        'database' => $dbName,
        'tables' => $tables,
        'views' => $views,
        'table_count' => count($tables),
        'view_count' => count($views),
        'export_time' => date('Y-m-d H:i:s'),
        'file' => 'SQL/hemophilia_db_latest.sql',
        'file_size' => strlen($output) . ' bytes'
    ]
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
