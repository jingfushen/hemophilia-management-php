<?php
/**
 * 获取患者自己的留言列表 API（患者端）
 * GET /api/get_patient_messages.php
 * 
 * 查询参数:
 * - patient_id: 患者ID（必填）
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "data": [...]
 * }
 * 
 * 失败响应:
 * {
 *   "success": false,
 *   "message": "错误信息"
 * }
 */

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

// 获取患者标识（兼容：patient_id 可能是患者ID或手机号）
$patient_id = isset($_GET['patient_id']) ? trim($_GET['patient_id']) : '';
$patient_phone = isset($_GET['patient_phone']) ? trim($_GET['patient_phone']) : '';

if (empty($patient_id) && empty($patient_phone)) {
    jsonResponse(false, '患者标识不能为空');
}

/**
 * 检查表中是否存在指定列
 */
function _gmHasColumn($db, $table, $column) {
    try {
        $s = $db->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $s->execute([$column]);
        return (bool)$s->fetch();
    } catch (Exception $e) {
        return false;
    }
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patient_id !== '' ? $patient_id : $patient_phone);

    // 兼容历史数据：patient_messages.patient_id 可能存的是患者ID或手机号
    $candidate_ids = [];
    if ($patient_id !== '') $candidate_ids[] = (string)$patient_id;
    if ($patient_phone !== '') $candidate_ids[] = (string)$patient_phone;

    if ($patient_id !== '') {
        // 入参是患者ID时，补充手机号
        $phoneStmt = $db->prepare("SELECT phone FROM patients WHERE id = ? LIMIT 1");
        $phoneStmt->execute([$patient_id]);
        $phone = $phoneStmt->fetchColumn();
        if (!empty($phone)) $candidate_ids[] = (string)$phone;

        // 入参是手机号时，补充对应ID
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
    
    // 动态构建 SELECT 字段（兼容旧数据库无 dicom_batch_id 列）
    $hasDicomBatch = _gmHasColumn($db, 'patient_messages', 'dicom_batch_id');
    $dicomField = $hasDicomBatch ? ', pm.dicom_batch_id' : '';
    
    // 查询该患者的所有留言
    $sql = "
        SELECT 
            pm.id,
            pm.patient_id,
            pm.patient_name,
            pm.phone,
            pm.age,
            pm.province,
            pm.city,
            pm.department,
            pm.content,
            pm.images
            {$dicomField},
            pm.status,
            pm.created_at,
            pm.updated_at,
            dr.id as reply_id,
            dr.reply_content,
            dr.created_at as reply_created_at,
            d.name as doctor_name,
            d.hospital as doctor_hospital
        FROM patient_messages pm
        LEFT JOIN doctor_replies dr ON pm.id = dr.message_id
        LEFT JOIN doctors d ON dr.doctor_id = d.id
        WHERE pm.patient_id IN ($placeholders)
        ORDER BY pm.created_at DESC
    ";
    
    $stmt = $db->prepare($sql);
    $stmt->execute($candidate_ids);
    $messages = $stmt->fetchAll();
    
    // 处理数据格式
    $formatted_messages = [];
    foreach ($messages as $msg) {
        // 图片处理：列表中只返回 URL 格式的图片，过滤 base64 数据避免响应过大
        $raw_images = $msg['images'] ? (is_array($msg['images']) ? $msg['images'] : json_decode($msg['images'], true)) : [];
        $list_images = [];
        if (is_array($raw_images)) {
            foreach ($raw_images as $img) {
                // 只包含 URL 格式的图片，过滤 base64 数据
                if (is_string($img) && strpos($img, '/uploads/') === 0) {
                    $list_images[] = $img;
                }
            }
        }

        $formatted_msg = [
            'id' => (int)($msg['id'] ?? 0),
            'patient_id' => $msg['patient_id'] ? strval($msg['patient_id']) : null,
            'patient_name' => $msg['patient_name'],
            'phone' => $msg['phone'],
            'age' => (int)($msg['age'] ?? 0),
            'province' => $msg['province'],
            'city' => $msg['city'],
            'department' => $msg['department'],
            'content' => $msg['content'],
            'images' => $list_images,
            'has_images' => count($raw_images) > 0,
            'dicom_batch_id' => $hasDicomBatch && isset($msg['dicom_batch_id']) ? $msg['dicom_batch_id'] : null,
            'status' => $msg['status'],
            'created_at' => $msg['created_at'],
            'updated_at' => $msg['updated_at']
        ];
        
        // 如果有回复，添加回复信息
        if ($msg['reply_id']) {
            $formatted_msg['reply'] = [
                'id' => (int)($msg['reply_id'] ?? 0),
                'content' => $msg['reply_content'],
                'doctor_name' => $msg['doctor_name'],
                'doctor_hospital' => $msg['doctor_hospital'],
                'created_at' => $msg['reply_created_at']
            ];
        }
        
        $formatted_messages[] = $formatted_msg;
    }
    
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true, 'message' => '获取成功', 'data' => $formatted_messages], JSON_UNESCAPED_UNICODE);
    exit();
    
} catch (PDOException $e) {
    error_log('获取患者留言列表错误: ' . $e->getMessage());
    jsonResponse(false, '获取失败，请稍后重试');
}
