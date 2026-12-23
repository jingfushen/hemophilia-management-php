<?php
/**
 * 留言图片上传 API
 * POST /api/upload_message_image.php
 *
 * 请求方式: multipart/form-data
 * 请求参数:
 * - file: 图片文件（必填）
 *
 * 成功响应:
 * {
 *   "success": true,
 *   "data": {
 *     "url": "/uploads/messages/260331_abc123.jpg"
 *   }
 * }
 */

// 动态确定 config.php 路径
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}

$uploadAuth = getCurrentAuthContext();
if (($uploadAuth['login_type'] ?? '') !== 'patient') {
    http_response_code(403);
    jsonResponse(false, '仅患者可上传留言图片');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

if (empty($_FILES['file'])) {
    jsonResponse(false, '没有上传文件');
}

$file = $_FILES['file'];

// 检查上传错误
if ($file['error'] !== UPLOAD_ERR_OK) {
    jsonResponse(false, '上传失败，错误码: ' . $file['error']);
}

// 验证文件类型：不能信任浏览器上报的 Content-Type，必须读取真实 MIME。
$allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp'];
$detectedType = '';
if (function_exists('finfo_open')) {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo) {
        $detectedType = finfo_file($finfo, $file['tmp_name']) ?: '';
        finfo_close($finfo);
    }
}
if ($detectedType === '' || !in_array($detectedType, $allowed_types, true) || @getimagesize($file['tmp_name']) === false) {
    jsonResponse(false, '不支持的图片格式，仅支持 JPG/PNG/GIF/WebP/BMP');
}

// 验证文件大小（最大 10MB）
$max_size = 10 * 1024 * 1024;
if ($file['size'] > $max_size) {
    jsonResponse(false, '图片大小不能超过 10MB');
}

// 确定扩展名
$ext_map = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/gif'  => 'gif',
    'image/webp' => 'webp',
    'image/bmp'  => 'bmp',
];
$ext = $ext_map[$detectedType] ?? 'jpg';

// 生成存储路径
$upload_dir = __DIR__ . '/../../uploads/messages';
if (!file_exists($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

// 按日期分子目录
$date_dir = $upload_dir . '/' . date('Ym');
if (!file_exists($date_dir)) {
    mkdir($date_dir, 0755, true);
}

$filename = date('d_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
$save_path = $date_dir . '/' . $filename;

if (!move_uploaded_file($file['tmp_name'], $save_path)) {
    jsonResponse(false, '文件保存失败');
}

// 返回相对 URL（相对于网站根目录）
$url = '/uploads/messages/' . date('Ym') . '/' . $filename;

try {
    $db = getDBConnection();
    $uploaderType = 'patient';
    $uploaderId = (string)($uploadAuth['user_id'] ?? '');
    if ($uploaderType === 'patient') {
        $ownerStmt = $db->prepare('SELECT id FROM patients WHERE id = ? OR phone = ? LIMIT 1');
        $ownerStmt->execute([$uploaderId, $uploaderId]);
        $resolvedOwner = $ownerStmt->fetchColumn();
        if ($resolvedOwner !== false) $uploaderId = (string)$resolvedOwner;
    }
    if ($uploaderId === '' || !in_array($uploaderType, ['patient', 'doctor', 'admin'], true)) {
        throw new RuntimeException('上传者身份无效');
    }
    $trackStmt = $db->prepare('INSERT INTO message_image_uploads (path, uploader_type, uploader_id) VALUES (?, ?, ?)');
    $trackStmt->execute([$url, $uploaderType, $uploaderId]);
} catch (Throwable $e) {
    @unlink($save_path);
    error_log('留言图片归属登记失败: ' . $e->getMessage());
    jsonResponse(false, '图片保存失败，请稍后重试');
}

jsonResponse(true, '上传成功', ['url' => $url]);
