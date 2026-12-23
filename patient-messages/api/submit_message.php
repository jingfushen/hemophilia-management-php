<?php
/**
 * 患者提交留言 API
 * POST /api/submit_message.php
 * 
 * 请求参数:
 * - patient_name: 患者姓名
 * - phone: 联系电话
 * - age: 年龄
 * - province: 省份
 * - city: 城市
 * - department: 咨询科室 (血液内科/关节与运动医学科/康复科/普通外科/牙科/心理与精神科/神经内科或外科)
 * - content: 留言内容
 * - images: 图片URL数组（可选，JSON格式）
 * - patient_id: 患者ID（可选，已登录患者）
 * - dicom_batch_id: DICOM影像批次ID（可选）
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "留言提交成功",
 *   "data": {
 *     "message_id": 1
 *   }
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

$messageAuth = getCurrentAuthContext();
if (($messageAuth['login_type'] ?? '') !== 'patient') {
    http_response_code(403);
    jsonResponse(false, '仅患者可提交留言');
}

// 只允许 POST 请求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

// 动态设置上传大小限制（覆盖php.ini）
ini_set('upload_max_filesize', '1024M');
ini_set('post_max_size', '1024M');
ini_set('max_input_time', 300);

// 获取请求参数
$body = getRequestBody();

// 记录是否显式传了有效手机号（在回退逻辑之前记录）
$hasExplicitPhone = isset($body['phone']) && !empty($body['phone']);

// 字段兼容（兼容 uni-ai-chat 端旧字段）
if (!isset($body['content']) && isset($body['message_content'])) {
    $body['content'] = $body['message_content'];
}
if (empty($body['department'])) {
    $body['department'] = '血液内科';
}

// 必填字段验证
$required_fields = [
    'department' => '咨询科室',
    'content' => '留言内容'
];

foreach ($required_fields as $field => $label) {
    if (empty($body[$field])) {
        jsonResponse(false, $label . '不能为空');
    }
}

// 验证手机号格式（仅当显式传了手机号时才校验格式，patient_id 回退不校验）
if ($hasExplicitPhone && !preg_match('/^1[3-9]\d{9}$/', $body['phone'])) {
    jsonResponse(false, '手机号格式不正确');
}

// 验证年龄
$age = is_scalar($body['age'] ?? null) ? intval($body['age']) : 0;
if ($age < 0 || $age > 120) {
    jsonResponse(false, '年龄必须在0-120之间');
}

// 验证科室
$valid_departments = ['血液内科', '关节与运动医学科', '康复科', '普通外科', '牙科', '心理与精神科', '神经内科或外科'];
if (!in_array($body['department'], $valid_departments)) {
    $body['department'] = '血液内科';
}

// 处理图片数据
$images = null;
if (!empty($body['images']) && is_array($body['images'])) {
    // 只接受留言图片上传接口返回的相对路径，避免把其他私有上传目录伪装成留言图片。
    $valid_images = [];
    foreach ($body['images'] as $img) {
        if (!is_string($img)) continue;
        $img = trim($img);
        if ($img === '' || strpos($img, '..') !== false) continue;
        if (strpos($img, 'uploads/messages/') === 0) $img = '/' . $img;
        if (preg_match('#^/uploads/messages/[0-9]{6}/[0-9]{2}_[0-9]{6}_[a-f0-9]{8}\.(jpg|png|gif|webp|bmp)$#i', $img) === 1) {
            $valid_images[] = $img;
        }
    }
    if (!empty($valid_images)) {
        $images = json_encode(array_slice(array_values(array_unique($valid_images)), 0, 10), JSON_UNESCAPED_UNICODE);
    }
}

// 获取患者ID（如果已登录）
$patient_id = null;
if (!empty($body['patient_id'])) {
    $patient_id = trim($body['patient_id']);
}

// 获取DICOM批次ID（如果有上传影像）
$dicom_batch_id = null;
if (!empty($body['dicom_batch_id'])) {
    $dicom_batch_id = trim($body['dicom_batch_id']);
}
$antibody = strtolower(trim((string)($body['antibody'] ?? 'no')));
if (!in_array($antibody, ['yes', 'no'], true)) {
    $antibody = 'no';
}

try {
    $db = getDBConnection();
    $patientRow = null;

    // 已登录患者提交时，优先从 patients 表补齐基础信息，兼容 patient_id 传主键ID或手机号。
    $patientLookupValue = $patient_id ?: (!empty($body['phone']) ? trim((string)$body['phone']) : '');
    $auth = $messageAuth;
    if (($auth['login_type'] ?? '') === 'patient' && $patientLookupValue === '') {
        $patientLookupValue = (string)($auth['user_id'] ?? '');
        $patient_id = $patientLookupValue;
    }
    if ($patientLookupValue !== '') {
        assertPatientResourceAccess($db, $patientLookupValue);
    }

    if ($patientLookupValue !== '') {
        try {
            $patientStmt = $db->prepare("
                SELECT id, phone, name, age, province, city, inhibitor
                FROM patients
                WHERE id = ? OR phone = ?
                LIMIT 1
            ");
            $patientStmt->execute([$patientLookupValue, $patientLookupValue]);
            $patientRow = $patientStmt->fetch(PDO::FETCH_ASSOC);
            if ($patientRow) {
                $patient_id = strval($patientRow['id']);
                if (empty($body['phone']) && !empty($patientRow['phone'])) $body['phone'] = $patientRow['phone'];
                if (empty($body['patient_name']) && !empty($patientRow['name'])) $body['patient_name'] = $patientRow['name'];
                if (empty($body['age']) && isset($patientRow['age'])) $body['age'] = $patientRow['age'];
                if (empty($body['province']) && !empty($patientRow['province'])) $body['province'] = $patientRow['province'];
                if (empty($body['city']) && !empty($patientRow['city'])) $body['city'] = $patientRow['city'];
                $antibody = intval($patientRow['inhibitor'] ?? 0) === 1 ? 'yes' : 'no';
            }
        } catch (PDOException $lookupErr) {
            error_log('留言提交患者信息补全失败: ' . $lookupErr->getMessage());
        }
    }
    
    $patientIdentifiers = array_values(array_unique(array_filter([
        (string)($patient_id ?? ''),
        (string)($patientRow['phone'] ?? ''),
        (($auth['login_type'] ?? '') === 'patient' ? (string)($auth['user_id'] ?? '') : ''),
    ])));

    if ($dicom_batch_id !== null) {
        if (empty($patientIdentifiers)) {
            jsonResponse(false, 'DICOM影像必须关联有效患者');
        }
        $dicomPlaceholders = implode(',', array_fill(0, count($patientIdentifiers), '?'));
        $dicomStmt = $db->prepare("SELECT 1 FROM patient_dicom_images WHERE upload_batch_id = ? AND patient_id IN ({$dicomPlaceholders}) AND status = 'active' LIMIT 1");
        $dicomStmt->execute(array_merge([$dicom_batch_id], $patientIdentifiers));
        if (!$dicomStmt->fetchColumn()) {
            jsonResponse(false, 'DICOM影像批次不存在或不属于该患者');
        }
    }

    $imageList = $images ? json_decode($images, true) : [];
    $uploaderType = (string)($auth['login_type'] ?? '');
    $uploaderIds = $uploaderType === 'patient'
        ? $patientIdentifiers
        : array_values(array_filter([(string)($auth['user_id'] ?? '')]));
    if (!empty($imageList)) {
        if (empty($uploaderIds)) jsonResponse(false, '图片上传者身份无效');
        $ownerPlaceholders = implode(',', array_fill(0, count($uploaderIds), '?'));
        $ownerStmt = $db->prepare("SELECT 1 FROM message_image_uploads WHERE path = ? AND uploader_type = ? AND uploader_id IN ({$ownerPlaceholders}) AND message_id IS NULL LIMIT 1");
        foreach ($imageList as $imagePath) {
            $ownerStmt->execute(array_merge([$imagePath, $uploaderType], $uploaderIds));
            if (!$ownerStmt->fetchColumn()) {
                jsonResponse(false, '图片不存在、已被使用或不属于当前账号');
            }
        }
    }

    $db->beginTransaction();
    
    // 插入留言数据（医保字段已移除）
    $stmt = $db->prepare("
        INSERT INTO patient_messages 
        (patient_id, patient_name, phone, age, province, city, antibody,
         department, content, images, dicom_batch_id, status, created_at)
        VALUES 
        (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW())
    ");
    
    // 年龄/电话/地区从患者信息自动获取
    $age = !empty($body['age']) ? (is_scalar($body['age']) ? intval($body['age']) : 0) : 0;
    $phone = !empty($body['phone']) ? trim($body['phone']) : '';
    $province = !empty($body['province']) ? htmlspecialchars(trim($body['province'])) : '';
    $city = !empty($body['city']) ? htmlspecialchars(trim($body['city'])) : '';
    
    $patientName = !empty($body['patient_name'])
        ? htmlspecialchars(trim($body['patient_name']))
        : ('患者' . substr($phone, -4));

    $stmt->execute([
        $patient_id,
        $patientName,
        $phone,
        $age,
        $province,
        $city,
        $antibody,
        $body['department'],
        htmlspecialchars(trim($body['content'])),
        $images,
        $dicom_batch_id
    ]);
    
    $message_id = $db->lastInsertId();

    if (!empty($imageList)) {
        $ownerPlaceholders = implode(',', array_fill(0, count($uploaderIds), '?'));
        $linkStmt = $db->prepare("UPDATE message_image_uploads SET message_id = ? WHERE path = ? AND uploader_type = ? AND uploader_id IN ({$ownerPlaceholders}) AND message_id IS NULL");
        foreach ($imageList as $imagePath) {
            $linkStmt->execute(array_merge([$message_id, $imagePath, $uploaderType], $uploaderIds));
            if ($linkStmt->rowCount() !== 1) {
                throw new RuntimeException('图片关联失败');
            }
        }
    }

    $db->commit();
    
    jsonResponse(true, '留言提交成功，医生会尽快回复', [
        'message_id' => $message_id
    ]);
    
} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('提交留言错误: ' . $e->getMessage());
    jsonResponse(false, '提交失败，请稍后重试');
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('提交留言错误: ' . $e->getMessage());
    jsonResponse(false, '提交失败，请稍后重试');
}
