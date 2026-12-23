<?php
/**
 * Authenticated HTML report viewer.
 * Keeps generated medical reports out of direct /uploads exposure.
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';

$token = trim((string)($_GET['token'] ?? ''));
if ($token !== '') {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
}

$auth = requireAuth();
$GLOBALS['CURRENT_AUTH'] = $auth;

$file = trim((string)($_GET['file'] ?? ''));
$path = trim((string)($_GET['path'] ?? ''));

if ($file === '' && $path !== '') {
    $parts = parse_url($path);
    $file = basename($parts['path'] ?? $path);
}

if ($file === '' || basename($file) !== $file || !preg_match('/^[A-Za-z0-9_.-]+\.html$/', $file)) {
    http_response_code(400);
    jsonResponse(false, '报告文件参数无效');
}

$reportsDir = realpath(__DIR__ . '/../uploads/reports');
$fullPath = $reportsDir ? realpath($reportsDir . DIRECTORY_SEPARATOR . $file) : false;

if (!$reportsDir || !$fullPath || strpos($fullPath, $reportsDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($fullPath)) {
    http_response_code(404);
    jsonResponse(false, '报告不存在');
}

$db = getDBConnection();
$reportLike = '%' . $file . '%';
$patientIds = [];

try {
    $queries = [
        "SELECT patient_id FROM risk_alerts WHERE html_link LIKE ?",
        "SELECT patient_id FROM surgery_monitoring WHERE surgery_history_html_link LIKE ?",
        "SELECT patient_id FROM bleeding_event_reports WHERE report_link LIKE ?",
    ];

    foreach ($queries as $sql) {
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute([$reportLike]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                if ($pid !== null && $pid !== '') {
                    $patientIds[] = (string)$pid;
                }
            }
        } catch (Throwable $e) {
            // Some deployments may not have every optional report table.
        }
    }
} catch (Throwable $e) {
    error_log('report_view lookup failed: ' . $e->getMessage());
}

$patientIds = array_values(array_unique($patientIds));
if (($auth['login_type'] ?? '') === 'patient') {
    if (empty($patientIds)) {
        http_response_code(403);
        jsonResponse(false, '无权查看该报告');
    }

    $allowed = false;
    foreach ($patientIds as $patientId) {
        $candidates = getPatientAuthCandidates($db, $auth);
        if (in_array((string)$patientId, $candidates, true)) {
            $allowed = true;
            break;
        }
    }

    if (!$allowed) {
        http_response_code(403);
        jsonResponse(false, '无权查看其他患者的报告');
    }
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($fullPath);
exit();
