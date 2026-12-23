<?php
/**
 * 获取患者DICOM影像列表API
 * GET /api/get_patient_dicom.php
 * 
 * 查询参数:
 * - patient_id: 患者ID（必填）
 * - batch_id: 上传批次ID（可选，获取特定批次的文件）
 * - page: 页码（可选，默认1）
 * - limit: 每页数量（可选，默认20）
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "data": {
 *     "batches": [...],  // 按批次分组的上传记录
 *     "total": 100,
 *     "page": 1,
 *     "limit": 20
 *   }
 * }
 */

// CORS 由 config.php 处理
header('Content-Type: application/json; charset=utf-8');

// 处理OPTIONS预检请求
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// 动态确定 config.php 路径
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}

// 只允许 GET 请求
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(false, '请求方法不允许');
}

// 获取参数
$patient_input = isset($_GET['patient_id']) ? trim($_GET['patient_id']) : '';
$batch_id = isset($_GET['batch_id']) ? trim($_GET['batch_id']) : null;
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 20;
$offset = ($page - 1) * $limit;

if (empty($patient_input)) {
    jsonResponse(false, '患者ID不能为空');
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patient_input);

    $patient_id = resolvePatientIdForDicom($db, $patient_input);
    if (!$patient_id) {
        jsonResponse(false, '患者ID无效，请重新登录后重试');
    }
    
    // 检查表是否存在
    $tableExists = $db->query("SHOW TABLES LIKE 'patient_dicom_images'")->rowCount() > 0;
    
    if (!$tableExists) {
        jsonResponse(true, '获取成功', [
            'batches' => [],
            'total' => 0,
            'page' => $page,
            'limit' => $limit
        ]);
    }
    
    if ($batch_id) {
        // 获取特定批次的所有文件
        $sql = "
            SELECT 
                id, file_name, file_path, file_size, file_type, modality,
                patient_name_dicom, study_date, study_description, 
                series_description, institution_name, folder_name,
                created_at
            FROM patient_dicom_images
            WHERE patient_id = ? AND upload_batch_id = ? AND status = 'active'
            ORDER BY file_name ASC
        ";
        
        $stmt = $db->prepare($sql);
        $stmt->execute([$patient_id, $batch_id]);
        $files = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // 格式化文件大小和构建URL
        foreach ($files as &$file) {
            $file['file_size_formatted'] = formatFileSize($file['file_size']);
            // 不暴露 uploads 真实路径，统一通过鉴权下载接口读取文件
            $file['file_url'] = buildDicomDownloadUrl($file['id'], $batch_id);
            $file['download_url'] = $file['file_url'];
            unset($file['file_path']);
        }
        
        jsonResponse(true, '获取成功', [
            'batch_id' => $batch_id,
            'files' => $files,
            'total' => count($files)
        ]);
        
    } else {
        // 获取批次列表（按上传批次分组）
        
        // 首先获取总数
        $countSql = "
            SELECT COUNT(DISTINCT upload_batch_id) as total
            FROM patient_dicom_images
            WHERE patient_id = ? AND status = 'active'
        ";
        $countStmt = $db->prepare($countSql);
        $countStmt->execute([$patient_id]);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['total'];
        
        // 获取批次列表
        $sql = "
            SELECT 
                upload_batch_id,
                folder_name,
                COUNT(*) as file_count,
                SUM(file_size) as total_size,
                MIN(modality) as modality,
                MIN(study_date) as study_date,
                MIN(study_description) as study_description,
                MIN(institution_name) as institution_name,
                MIN(created_at) as upload_time,
                MAX(created_at) as last_upload_time,
                MIN(notes) as notes
            FROM patient_dicom_images
            WHERE patient_id = ? AND status = 'active'
            GROUP BY upload_batch_id, folder_name
            ORDER BY upload_time DESC
            LIMIT ? OFFSET ?
        ";
        
        $stmt = $db->prepare($sql);
        $stmt->execute([$patient_id, $limit, $offset]);
        $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // 格式化数据
        foreach ($batches as &$batch) {
            $batch['total_size_formatted'] = formatFileSize($batch['total_size']);
            $batch['upload_time_formatted'] = date('Y-m-d H:i', strtotime($batch['upload_time']));
            
            // 获取该批次的部分文件预览（最多5个）
            $previewSql = "
                SELECT file_name, file_type, file_size
                FROM patient_dicom_images
                WHERE patient_id = ? AND upload_batch_id = ? AND status = 'active'
                ORDER BY file_name ASC
                LIMIT 5
            ";
            $previewStmt = $db->prepare($previewSql);
            $previewStmt->execute([$patient_id, $batch['upload_batch_id']]);
            $batch['preview_files'] = $previewStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        
        jsonResponse(true, '获取成功', [
            'batches' => $batches,
            'total' => (int)($total ?? 0),
            'page' => $page,
            'limit' => $limit,
            'total_pages' => ceil($total / $limit)
        ]);
    }
    
} catch (PDOException $e) {
    error_log('获取DICOM列表错误: ' . $e->getMessage());
    jsonResponse(false, '获取失败，请稍后重试');
}

/**
 * 格式化文件大小
 */
function formatFileSize($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } else {
        return $bytes . ' B';
    }
}

function buildDicomDownloadUrl($fileId, $batchId) {
    return '/api/dicom_download.php?id=' . rawurlencode((string)$fileId)
        . '&batch=' . rawurlencode((string)$batchId);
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
