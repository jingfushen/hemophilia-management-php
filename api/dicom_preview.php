<?php
/**
 * DICOM 预览图生成 API
 * 生成小尺寸预览图，减少带宽消耗
 */

require_once 'includes/config.php';

// 获取文件ID
$fileId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($fileId <= 0) {
    http_response_code(400);
    exit('Invalid file ID');
}

try {
    $db = getDBConnection();
    
    // 查询文件信息
    $stmt = $db->prepare("SELECT patient_id, file_path, file_name, file_type FROM patient_dicom_images WHERE id = ? AND status = 'active'");
    $stmt->execute([$fileId]);
    $file = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$file) {
        http_response_code(404);
        exit('File not found');
    }

    assertPatientResourceAccess($db, $file['patient_id']);
    
    $filePath = resolveStoredFilePath($file['file_path']);

    if (!$filePath || !is_file($filePath)) {
        http_response_code(404);
        exit('File not found on server');
    }
    
    // 对于DICOM文件，返回占位图或缩略图
    // 实际项目中可以使用 gdcm 或 other DICOM toolkit 生成预览图
    
    // 设置响应头
    header('Content-Type: image/gif');
    header('Cache-Control: public, max-age=86400'); // 缓存1天
    header('Content-Disposition: inline; filename="preview_' . $fileId . '.jpg"');
    
    // 返回默认预览图（实际项目中应生成真实预览）
    // 这里使用1x1像素的透明GIF作为占位
    echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    
} catch (PDOException $e) {
    error_log('DICOM预览错误: ' . $e->getMessage());
    http_response_code(500);
    exit('Server error');
}

function resolveStoredFilePath($storedPath) {
    $baseDir = realpath(__DIR__ . '/..');
    if (!$baseDir || !is_string($storedPath) || trim($storedPath) === '') {
        return null;
    }

    $relativePath = str_replace(['\\', "\0"], ['/', ''], trim($storedPath));
    $relativePath = ltrim($relativePath, '/');
    $targetPath = realpath($baseDir . DIRECTORY_SEPARATOR . $relativePath);
    if (!$targetPath) {
        return null;
    }

    $basePrefix = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    return strpos($targetPath, $basePrefix) === 0 ? $targetPath : null;
}
