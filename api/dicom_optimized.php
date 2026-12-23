<?php
/**
 * DICOM 影像加载优化 API
 * 针对内网穿透场景的文件分块传输和智能加载
 */

require_once 'includes/config.php';
require_once 'includes/cache-wrapper.php';

// 设置响应头
header('Content-Type: application/json; charset=utf-8');

// 获取参数
$patient_id = isset($_GET['patient_id']) ? trim($_GET['patient_id']) : '';
$batch_id = isset($_GET['batch_id']) ? trim($_GET['batch_id']) : null;
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = isset($_GET['limit']) ? min(50, max(1, (int)$_GET['limit'])) : 20;
$preview = isset($_GET['preview']) ? (int)$_GET['preview'] : 0; // 是否只获取预览图

if (empty($patient_id)) {
    jsonResponse(false, '患者ID不能为空');
}

// 生成缓存键
$cacheKey = generateApiCacheKey('dicom_optimized_' . $patient_id . '_' . ($batch_id ?? 'all') . '_' . $page . '_' . $limit);

try {
    $result = CacheWrapper::wrap(function() use ($patient_id, $batch_id, $page, $limit, $preview) {
        $db = getDBConnection();
        assertPatientResourceAccess($db, $patient_id);
        $offset = ($page - 1) * $limit;
        
        // 检查表是否存在
        $tableExists = $db->query("SHOW TABLES LIKE 'patient_dicom_images'")->rowCount() > 0;
        
        if (!$tableExists) {
            return [
                'batches' => [],
                'total' => 0,
                'page' => $page,
                'limit' => $limit,
                'total_pages' => 0
            ];
        }
        
        // 获取批次列表（按上传批次分组）
        $countSql = "
            SELECT COUNT(DISTINCT upload_batch_id) as total
            FROM patient_dicom_images
            WHERE patient_id = ? AND status = 'active'
        ";
        
        $countStmt = $db->prepare($countSql);
        $countStmt->execute([$patient_id]);
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['total'];
        
        // 获取批次列表（优化：只返回必要字段）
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
        
        // 处理批次数据（添加预览和优化信息）
        foreach ($batches as &$batch) {
            // 格式化文件大小
            $batch['total_size_formatted'] = formatFileSize($batch['total_size']);
            $batch['upload_time_formatted'] = date('Y-m-d H:i', strtotime($batch['upload_time']));
            $batch['file_count'] = intval($batch['file_count']);
            
            // 获取该批次的部分文件预览（最多3个，减少数据传输）
            $previewLimit = $preview ? 1 : 3; // 预览模式只获取1个
            
            $previewSql = "
                SELECT id, file_name, file_type, file_size, modality,
                       study_date, series_description
                FROM patient_dicom_images
                WHERE patient_id = ? AND upload_batch_id = ? AND status = 'active'
                ORDER BY file_name ASC
                LIMIT ?
            ";
            $previewStmt = $db->prepare($previewSql);
            $previewStmt->execute([$patient_id, $batch['upload_batch_id'], $previewLimit]);
            $previewFiles = $previewStmt->fetchAll(PDO::FETCH_ASSOC);
            
            // 处理预览文件
            foreach ($previewFiles as &$file) {
                $file['file_size_formatted'] = formatFileSize($file['file_size']);
                $file['preview_url'] = $preview ? generatePreviewUrl($file['id']) : null;
                $file['download_url'] = generateDownloadUrl($file['id'], $batch['upload_batch_id']);
            }
            
            $batch['preview_files'] = $previewFiles;
            
            // 添加加载策略建议
            $batch['load_strategy'] = generateLoadStrategy($batch['total_size'], $batch['file_count']);
        }
        
        return [
            'batches' => $batches,
            'total' => intval($total),
            'page' => $page,
            'limit' => $limit,
            'total_pages' => ceil($total / $limit)
        ];
    }, $cacheKey, 120); // 缓存2分钟
    
    jsonResponse(true, '获取成功', $result);
    
} catch (PDOException $e) {
    error_log('DICOM优化查询错误: ' . $e->getMessage());
    jsonResponse(false, '获取失败，请稍后重试');
}

/**
 * 生成文件加载策略
 * 
 * @param int $totalSize 总大小
 * @param int $fileCount 文件数量
 * @return array 加载策略
 */
function generateLoadStrategy($totalSize, $fileCount) {
    $avgFileSize = $fileCount > 0 ? $totalSize / $fileCount : 0;
    
    // 根据文件大小和数量生成策略
    if ($totalSize > 100 * 1024 * 1024) { // > 100MB
        return [
            'strategy' => 'chunked',
            'description' => '文件较大，建议分块加载',
            'recommend_preview' => true,
            'batch_size' => 5 // 每次加载5个
        ];
    } elseif ($fileCount > 50) { // 文件数量多
        return [
            'strategy' => 'lazy',
            'description' => '文件数量多，建议懒加载',
            'recommend_preview' => true,
            'batch_size' => 10
        ];
    } else {
        return [
            'strategy' => 'direct',
            'description' => '文件较小，可直接加载',
            'recommend_preview' => false,
            'batch_size' => $fileCount
        ];
    }
}

/**
 * 生成预览图URL
 * 
 * @param int $fileId 文件ID
 * @return string 预览URL
 */
function generatePreviewUrl($fileId) {
    return "/api/dicom_preview.php?id={$fileId}";
}

/**
 * 生成下载URL
 * 
 * @param int $fileId 文件ID
 * @param string $batchId 批次ID
 * @return string 下载URL
 */
function generateDownloadUrl($fileId, $batchId) {
    return "/api/dicom_download.php?id={$fileId}&batch={$batchId}";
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
