<?php
/**
 * Authenticated message image reader.
 *
 * Browser <img> tags cannot attach Authorization headers, so this endpoint
 * accepts the session token either from Authorization or a token query param.
 */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';

$queryToken = isset($_GET['token']) ? trim((string)$_GET['token']) : '';
if ($queryToken !== '' && empty($_SERVER['HTTP_AUTHORIZATION'])) {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $queryToken;
}

$auth = authenticateRequest();
if (!$auth) {
    http_response_code(401);
    exit('Unauthorized');
}

$path = isset($_GET['path']) ? trim((string)$_GET['path']) : '';
$filePath = resolveMessageImagePath($path);
if (!$filePath || !is_file($filePath)) {
    http_response_code(404);
    exit('Not found');
}

$normalizedPath = normalizeMessageImageUrl($path);
if (($auth['login_type'] ?? '') === 'patient') {
    $db = getDBConnection();
    $candidates = getPatientAuthCandidates($db, $auth);
    $allowed = false;
    if (!empty($candidates)) {
        $placeholders = implode(',', array_fill(0, count($candidates), '?'));
        try {
            $ownerStmt = $db->prepare("SELECT 1 FROM message_image_uploads WHERE path = ? AND uploader_type = 'patient' AND uploader_id IN ({$placeholders}) LIMIT 1");
            $ownerStmt->execute(array_merge([$normalizedPath], $candidates));
            $allowed = (bool)$ownerStmt->fetchColumn();
        } catch (Throwable $e) {
            // 兼容迁移前环境，继续按已提交留言校验。
        }

        if (!$allowed) {
            $messageStmt = $db->prepare("SELECT images FROM patient_messages WHERE patient_id IN ({$placeholders})");
            $messageStmt->execute($candidates);
            foreach ($messageStmt->fetchAll(PDO::FETCH_COLUMN) as $imagesJson) {
                $images = json_decode((string)$imagesJson, true);
                if (is_array($images) && in_array($normalizedPath, $images, true)) {
                    $allowed = true;
                    break;
                }
            }
        }
    }
    if (!$allowed) {
        http_response_code(403);
        exit('Forbidden');
    }
}

$mime = 'application/octet-stream';
if (function_exists('finfo_open')) {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo) {
        $detected = finfo_file($finfo, $filePath);
        finfo_close($finfo);
        if (is_string($detected) && strpos($detected, 'image/') === 0) {
            $mime = $detected;
        }
    }
}

if (strpos($mime, 'image/') !== 0) {
    http_response_code(415);
    exit('Unsupported media type');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($filePath));
header('Cache-Control: private, max-age=300');
readfile($filePath);

function resolveMessageImagePath($path) {
    $baseDir = realpath(__DIR__ . '/../uploads/messages');
    if (!$baseDir || $path === '') {
        return null;
    }

    $cleanPath = str_replace(['\\', "\0"], ['/', ''], $path);
    $cleanPath = ltrim($cleanPath, '/');
    if (strpos($cleanPath, 'uploads/messages/') === 0) {
        $cleanPath = substr($cleanPath, strlen('uploads/messages/'));
    }

    $target = realpath($baseDir . DIRECTORY_SEPARATOR . $cleanPath);
    if (!$target) {
        return null;
    }

    $basePrefix = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    return strpos($target, $basePrefix) === 0 ? $target : null;
}

function normalizeMessageImageUrl($path) {
    $cleanPath = str_replace(['\\', "\0"], ['/', ''], trim((string)$path));
    $parts = parse_url($cleanPath);
    $cleanPath = $parts['path'] ?? $cleanPath;
    if (strpos($cleanPath, 'uploads/messages/') === 0) $cleanPath = '/' . $cleanPath;
    return $cleanPath;
}
