<?php
/**
 * 删除DICOM影像 API
 * POST /api/delete_dicom.php
 * 
 * 请求参数:
 * - patient_id: 患者ID（必填）
 * - dicom_batch_id: DICOM批次ID（必填）
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "删除成功"
 * }
 */

// CORS 由 config.php 处理
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

// 调试日志
error_log('delete_dicom.php - 接收到的参数: ' . json_encode(getRequestBody()));

$body = getRequestBody();

$patient_input = isset($body['patient_id']) ? trim($body['patient_id']) : '';
$dicom_batch_id = isset($body['dicom_batch_id']) ? trim($body['dicom_batch_id']) : '';

if (empty($patient_input)) {
    jsonResponse(false, '患者ID不能为空');
}

if (empty($dicom_batch_id)) {
    jsonResponse(false, 'DICOM批次ID不能为空');
}
if (!isSafePathSegment($dicom_batch_id)) {
    jsonResponse(false, 'DICOM批次ID格式无效');
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patient_input);
    $patient_id = resolvePatientIdForDicom($db, $patient_input);
    if (!$patient_id) {
        jsonResponse(false, '患者ID无效，请重新登录后重试');
    }
    
    // 查询该批次的影像记录
    error_log('delete_dicom.php - 查询批次ID: ' . $dicom_batch_id);
    $stmt = $db->prepare("SELECT upload_batch_id, folder_name FROM patient_dicom_images WHERE patient_id = ? AND upload_batch_id = ? LIMIT 1");
    $stmt->execute([$patient_id, $dicom_batch_id]);
    $record = $stmt->fetch();
    
    if (!$record) {
        error_log('delete_dicom.php - 错误: 影像记录不存在');
        jsonResponse(false, '影像记录不存在');
    }

    // 已提交留言引用的影像必须随留言撤回/删除统一清理，避免医生看到失效附件。
    $patientIdentifiers = array_values(array_unique(array_filter([(string)$patient_id, (string)$patient_input])));
    $phoneStmt = $db->prepare('SELECT phone FROM patients WHERE id = ? LIMIT 1');
    $phoneStmt->execute([$patient_id]);
    $resolvedPhone = $phoneStmt->fetchColumn();
    if ($resolvedPhone !== false && $resolvedPhone !== null && $resolvedPhone !== '') {
        $patientIdentifiers[] = (string)$resolvedPhone;
        $patientIdentifiers = array_values(array_unique($patientIdentifiers));
    }
    $messagePatientPlaceholders = implode(',', array_fill(0, count($patientIdentifiers), '?'));
    $messageRefStmt = $db->prepare("SELECT COUNT(*) FROM patient_messages WHERE patient_id IN ({$messagePatientPlaceholders}) AND dicom_batch_id = ?");
    $messageRefStmt->execute(array_merge($patientIdentifiers, [$dicom_batch_id]));
    if ((int)$messageRefStmt->fetchColumn() > 0) {
        jsonResponse(false, '该影像已关联留言，请先撤回对应留言');
    }
    
    // 获取上传目录路径
    $base_upload_dir = __DIR__ . '/../../uploads/dicom';
    $patient_path_segment = isSafePathSegment($patient_id) ? $patient_id : sha1($patient_id);
    $patient_dir = $base_upload_dir . '/patient_' . $patient_path_segment;
    $upload_dir = $patient_dir . '/' . $dicom_batch_id;
    
    error_log('delete_dicom.php - 尝试删除目录: ' . $upload_dir);
    
    // 删除数据库记录
    $stmt = $db->prepare("DELETE FROM patient_dicom_images WHERE patient_id = ? AND upload_batch_id = ?");
    $stmt->execute([$patient_id, $dicom_batch_id]);
    if ($stmt->rowCount() <= 0) {
        jsonResponse(false, '影像记录不存在或已删除');
    }
    
    // 删除物理文件
    $baseReal = realpath($base_upload_dir);
    $targetReal = realpath($upload_dir);
    if ($baseReal && $targetReal && strpos($targetReal, rtrim($baseReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) === 0 && file_exists($targetReal)) {
        deleteDirectory($targetReal);
        error_log('delete_dicom.php - 目录删除成功: ' . $targetReal);
    } else {
        error_log('delete_dicom.php - 目录不存在: ' . $upload_dir);
    }
    
    jsonResponse(true, '删除成功');
    
} catch (PDOException $e) {
    error_log('删除DICOM影像错误: ' . $e->getMessage());
    jsonResponse(false, '删除失败，请稍后重试');
}

function isSafePathSegment($value) {
    $value = trim((string)$value);
    return $value !== ''
        && $value !== '.'
        && $value !== '..'
        && preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,63}$/', $value) === 1
        && strpos($value, '..') === false;
}

function deleteDirectory($dir) {
    if (!file_exists($dir)) {
        return;
    }
    
    $files = array_diff(scandir($dir), ['.', '..']);
    foreach ($files as $file) {
        $path = $dir . '/' . $file;
        if (is_dir($path)) {
            deleteDirectory($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}

/**
 * 解析 DICOM 接口传入的患者标识（支持患者ID或手机号）
 */
function resolvePatientIdForDicom($db, $input) {
    $raw = trim((string)$input);
    if ($raw === '') return null;

    $stmt = $db->prepare("SELECT id FROM patients WHERE id = ? LIMIT 1");
    $stmt->execute([$raw]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty($row['id'])) {
        return strval($row['id']);
    }

    $stmt2 = $db->prepare("SELECT id FROM patients WHERE phone = ? LIMIT 1");
    $stmt2->execute([$raw]);
    $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
    if ($row2 && !empty($row2['id'])) {
        return strval($row2['id']);
    }

    return null;
}
