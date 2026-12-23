<?php
/**
 * 撤回留言 API
 * POST /api/retract_message.php
 * 
 * 请求参数:
 * - message_id: 留言ID（必填）
 * - patient_id: 患者ID（必填）
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "撤回成功"
 * }
 */

// CORS 由 config.php 处理
header('Content-Type: application/json; charset=utf-8');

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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

// 获取请求参数
$body = getRequestBody();

// 调试日志
error_log('retract_message.php - 接收到的参数: ' . json_encode($body));

$message_id = isset($body['message_id']) ? (is_scalar($body['message_id']) ? intval($body['message_id']) : 0) : 0;
$patient_id = isset($body['patient_id']) ? trim($body['patient_id']) : '';
$patient_phone = isset($body['patient_phone']) ? trim($body['patient_phone']) : '';

if ($message_id <= 0) {
    error_log('retract_message.php - message_id 验证失败: ' . json_encode($body));
    jsonResponse(false, '留言ID不能为空');
}

if (empty($patient_id) && empty($patient_phone)) {
    error_log('retract_message.php - patient identity 验证失败: ' . json_encode($body));
    jsonResponse(false, '患者标识不能为空');
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patient_id !== '' ? $patient_id : $patient_phone);

    // 兼容历史数据：patient_messages.patient_id 可能为患者ID或手机号
    $candidate_ids = [];
    if ($patient_id !== '') $candidate_ids[] = (string)$patient_id;
    if ($patient_phone !== '') $candidate_ids[] = (string)$patient_phone;

    if ($patient_id !== '') {
        // 入参为患者ID时，补充手机号
        $phoneStmt = $db->prepare("SELECT phone FROM patients WHERE id = ? LIMIT 1");
        $phoneStmt->execute([$patient_id]);
        $phone = $phoneStmt->fetchColumn();
        if (!empty($phone)) $candidate_ids[] = (string)$phone;

        // 入参为手机号时，补充对应ID
        if (preg_match('/^1[3-9]\d{9}$/', $patient_id)) {
            $idStmt = $db->prepare("SELECT id FROM patients WHERE phone = ? LIMIT 1");
            $idStmt->execute([$patient_id]);
            $idByPhone = $idStmt->fetchColumn();
            if (!empty($idByPhone)) $candidate_ids[] = (string)$idByPhone;
        }
    }

    if ($patient_phone !== '') {
        $idStmt = $db->prepare("SELECT id FROM patients WHERE phone = ? LIMIT 1");
        $idStmt->execute([$patient_phone]);
        $idByPhone = $idStmt->fetchColumn();
        if (!empty($idByPhone)) $candidate_ids[] = (string)$idByPhone;
    }

    $candidate_ids = array_values(array_unique(array_filter($candidate_ids, function($v) {
        return $v !== null && $v !== '';
    })));

    if (empty($candidate_ids)) {
        jsonResponse(false, '患者标识无效');
    }
    $placeholders = implode(',', array_fill(0, count($candidate_ids), '?'));
    $db->beginTransaction();
    
    // 查询留言记录
    $stmt = $db->prepare("SELECT id, patient_id, status, images, dicom_batch_id FROM patient_messages WHERE id = ? AND patient_id IN ($placeholders) FOR UPDATE");
    $stmt->execute(array_merge([$message_id], $candidate_ids));
    $message = $stmt->fetch();
    
    error_log('retract_message.php - 查询结果: ' . json_encode($message));
    
    if (!$message) {
        $db->rollBack();
        jsonResponse(false, '留言记录不存在');
    }
    
    // 只有状态为 pending 的留言可以撤回
    if ($message['status'] !== 'pending') {
        $db->rollBack();
        jsonResponse(false, '只有待回复的留言可以撤回');
    }

    $filesToDelete = [];
    $images = json_decode((string)($message['images'] ?? ''), true);
    if (is_array($images)) $filesToDelete = $images;

    $deleteDicom = false;
    $dicomBatchId = trim((string)($message['dicom_batch_id'] ?? ''));
    if ($dicomBatchId !== '') {
        $otherStmt = $db->prepare("SELECT COUNT(*) FROM patient_messages WHERE dicom_batch_id = ? AND id <> ? AND patient_id IN ($placeholders)");
        $otherStmt->execute(array_merge([$dicomBatchId, $message_id], $candidate_ids));
        $deleteDicom = (int)$otherStmt->fetchColumn() === 0;
        if ($deleteDicom) {
            $dicomStmt = $db->prepare("SELECT file_path FROM patient_dicom_images WHERE upload_batch_id = ? AND patient_id IN ($placeholders)");
            $dicomStmt->execute(array_merge([$dicomBatchId], $candidate_ids));
            $filesToDelete = array_merge($filesToDelete, $dicomStmt->fetchAll(PDO::FETCH_COLUMN));
            $dicomDelete = $db->prepare("DELETE FROM patient_dicom_images WHERE upload_batch_id = ? AND patient_id IN ($placeholders)");
            $dicomDelete->execute(array_merge([$dicomBatchId], $candidate_ids));
        }
    }

    try {
        $db->prepare('DELETE FROM message_image_uploads WHERE message_id = ?')->execute([$message_id]);
    } catch (Throwable $e) {
        // 兼容迁移前环境。
    }

    $stmt = $db->prepare("DELETE FROM patient_messages WHERE id = ? AND patient_id = ?");
    $result = $stmt->execute([$message_id, $message['patient_id']]);
    if (!$result || $stmt->rowCount() !== 1) {
        throw new RuntimeException('留言删除失败');
    }

    $db->commit();
    foreach (array_unique(array_filter($filesToDelete)) as $filePath) {
        retractDeleteOwnedFile($filePath);
    }
    
    error_log('retract_message.php - 删除结果: ' . json_encode(['affected' => $stmt->rowCount(), 'success' => $result]));
    
    jsonResponse(true, '撤回成功');
    
} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('撤回留言错误: ' . $e->getMessage());
    jsonResponse(false, '撤回失败，请稍后重试');
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('撤回留言错误: ' . $e->getMessage());
    jsonResponse(false, '撤回失败，请稍后重试');
}

function retractDeleteOwnedFile($path) {
    $path = str_replace('\\', '/', (string)$path);
    $urlPath = parse_url($path, PHP_URL_PATH) ?: $path;
    $relative = ltrim($urlPath, '/');
    if (strpos($relative, 'uploads/messages/') !== 0 && strpos($relative, 'uploads/dicom/') !== 0) return false;
    $base = realpath(__DIR__ . '/../../uploads');
    $target = realpath(__DIR__ . '/../../' . $relative);
    if (!$base || !$target || strpos($target, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($target)) return false;
    return @unlink($target);
}
