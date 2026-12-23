<?php
/**
 * 更新患者信息 API
 * POST /api/update_patient_info.php
 * 
 * 请求参数:
 * - patient_id: 患者ID (必需)
 * - name: 姓名 (可选)
 * - gender: 性别 (可选, male/female)
 * - age: 年龄 (可选)
 * - province: 省份 (可选)
 * - city: 城市 (可选)
 * - weight: 体重 (可选)
 * - half_life: 半衰期 (可选)
 * - recovery_rate: 回收率 (可选)
 * - baseline_activity: 基础活性 (可选)
 * - inhibitor: 抑制物 (可选, 0/1)
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "更新成功",
 *   "data": { ...更新后的患者信息... }
 * }
 */

// 动态确定 config.php 路径
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
    require_once __DIR__ . '/../../api/includes/cache-wrapper.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
    require_once __DIR__ . '/../../../api/includes/cache-wrapper.php';
}

// 只允许 POST 请求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

// 获取请求参数
$body = getRequestBody();
$patientId = $body['patient_id'] ?? '';

// 参数验证
if (empty($patientId)) {
    jsonResponse(false, '患者ID不能为空');
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patientId);
    
    // 兼容 patient_id 传主键ID或手机号
    $checkStmt = $db->prepare("SELECT id FROM patients WHERE id = ? OR phone = ? LIMIT 1");
    $checkStmt->execute([$patientId, $patientId]);
    $patientRow = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if (!$patientRow) {
        jsonResponse(false, '患者不存在');
    }
    $resolvedPatientId = strval($patientRow['id']);
    
    // 构建更新字段
    $updateFields = [];
    $params = [];
    
    // 允许的更新字段
    $allowedFields = [
        'name', 'gender', 'age', 'province', 'city', 'weight',
        'half_life', 'recovery_rate', 'baseline_activity', 'inhibitor'
    ];

    $rangeRules = [
        'age' => [0, 120, '年龄必须在0-120之间', true],
        'weight' => [1, 300, '体重必须在1-300kg之间', false],
        'half_life' => [0.1, 240, '半衰期必须在0.1-240小时之间', false],
        'recovery_rate' => [0.01, 100, '回收率必须在0.01-100之间', false],
        'baseline_activity' => [0, 100, '基础活性必须在0-100%之间', false],
    ];
    
    foreach ($allowedFields as $field) {
        if (isset($body[$field])) {
            if ($field === 'gender') {
                $gender = trim((string)$body[$field]);
                $genderMap = ['男' => 'male', 'male' => 'male', '女' => 'female', 'female' => 'female'];
                if (!isset($genderMap[$gender])) {
                    jsonResponse(false, '性别仅支持男或女');
                }
                $body[$field] = $genderMap[$gender];
            }
            if (isset($rangeRules[$field])) {
                [$min, $max, $message, $integerOnly] = $rangeRules[$field];
                if (!is_scalar($body[$field]) || !is_numeric($body[$field])) {
                    jsonResponse(false, $message);
                }
                $value = $integerOnly ? intval($body[$field]) : floatval($body[$field]);
                if ($value < $min || $value > $max || ($integerOnly && (string)$value !== trim((string)$body[$field]))) {
                    jsonResponse(false, $message);
                }
                $body[$field] = $value;
            }
            if ($field === 'inhibitor') {
                if (!in_array($body[$field], [0, 1, '0', '1'], true)) {
                    jsonResponse(false, '抑制物仅支持0（阴性）或1（阳性）');
                }
                $body[$field] = intval($body[$field]);
            }
            if (in_array($field, ['name', 'province', 'city'], true)) {
                if (!is_scalar($body[$field]) || mb_strlen(trim((string)$body[$field]), 'UTF-8') > 50) {
                    jsonResponse(false, '文本字段长度不正确');
                }
                $body[$field] = trim((string)$body[$field]);
            }
            $updateFields[] = "$field = ?";
            $params[] = $body[$field];
        }
    }
    
    if (empty($updateFields)) {
        jsonResponse(false, '没有要更新的字段');
    }
    
    // 添加患者ID到参数
    $params[] = $resolvedPatientId;
    
    // 执行更新
    $sql = "UPDATE patients SET " . implode(', ', $updateFields) . " WHERE id = ?";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    CacheWrapper::clearCache(generateApiCacheKey('patient_info_' . $resolvedPatientId));
    if (!empty($patientId) && $patientId !== $resolvedPatientId) {
        CacheWrapper::clearCache(generateApiCacheKey('patient_info_' . $patientId));
    }
    
    // 获取更新后的患者信息
    $selectStmt = $db->prepare("
        SELECT id, phone, name, gender, age, hemophilia_type, 
               province, city, half_life, recovery_rate, inhibitor, 
               baseline_activity, weight
        FROM patients 
        WHERE id = ?
    ");
    $selectStmt->execute([$resolvedPatientId]);
    $patient = $selectStmt->fetch();
    
    // 返回更新后的患者信息
    $patientData = [
        'id' => $patient['id'],
        'phone' => $patient['phone'],
        'name' => $patient['name'],
        'gender' => $patient['gender'] === 'male' ? '男' : '女',
        'age' => $patient['age'],
        'hemophilia_type' => $patient['hemophilia_type'],
        'province' => $patient['province'],
        'city' => $patient['city'],
        'half_life' => $patient['half_life'],
        'recovery_rate' => $patient['recovery_rate'],
        'inhibitor' => $patient['inhibitor'],
        'baseline_activity' => $patient['baseline_activity'],
        'weight' => $patient['weight']
    ];
    
    jsonResponse(true, '更新成功', $patientData);
    
} catch (PDOException $e) {
    error_log('更新患者信息错误: ' . $e->getMessage());
    jsonResponse(false, '更新失败，请稍后重试');
}
