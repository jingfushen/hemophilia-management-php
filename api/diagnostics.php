<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';

$auth = authenticateRequest();
if (!$auth || ($auth['login_type'] ?? '') !== 'admin') {
    http_response_code(403);
    jsonResponse(false, '仅管理员可查看诊断信息');
}

$diagnostics = [
    'php_version' => PHP_VERSION,
    'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? 'Unknown',
    'os' => PHP_OS,
    'disable_functions' => ini_get('disable_functions'),
    'proc_open_available' => function_exists('proc_open'),
    'shell_exec_available' => function_exists('shell_exec'),
    'exec_available' => function_exists('exec'),
    'current_user' => get_current_user(),
    'working_directory' => getcwd(),
    'permissions' => substr(sprintf('%o', fileperms(__FILE__)), -4)
];

echo json_encode($diagnostics);
