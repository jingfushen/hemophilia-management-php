<?php
/**
 * 获取患者信息 API
 * GET /api/get_patient_info.php?patient_id=1
 *
 * 请求参数:
 * - patient_id: 患者ID (必需，通过 query string 传递)
 *
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "获取成功",
 *   "data": {
 *     "id": 1,
 *     "phone": "13800138001",
 *     "name": "患者姓名",
 *     "gender": "男",
 *     "age": 28,
 *     "hemophilia_type": "A",
 *     "province": "广东省",
 *     "city": "广州市",
 *     "half_life": 12.5,
 *     "recovery_rate": 65.2,
 *     "inhibitor": 0,
 *     "baseline_activity": 2.5,
 *     "weight": 68.5
 *   }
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

// 获取请求参数（GET 只读操作）
$patientId = $_GET['patient_id'] ?? '';

// 参数验证
if (empty($patientId)) {
    jsonResponse(false, '患者ID不能为空');
}

// 生成缓存键
$cacheKey = generateApiCacheKey('patient_info_' . $patientId);

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patientId);

    // 使用缓存包装器获取数据
    $patientData = CacheWrapper::wrap(function() use ($patientId) {
        $db = getDBConnection();
        
        // 查询患者信息（只获取必要字段）
        $stmt = $db->prepare("
            SELECT id, phone, name, age, hemophilia_type,
                   province, city, half_life, recovery_rate, inhibitor, 
                   baseline_activity, weight
            FROM patients 
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->execute([$patientId]);
        $patient = $stmt->fetch();

        // 兼容前端把 patient_id 传手机号的场景
        if (!$patient) {
            $stmtByPhone = $db->prepare("
                SELECT id, phone, name, age, hemophilia_type,
                       province, city, half_life, recovery_rate, inhibitor, 
                       baseline_activity, weight
                FROM patients 
                WHERE phone = ?
                LIMIT 1
            ");
            $stmtByPhone->execute([$patientId]);
            $patient = $stmtByPhone->fetch();
        }
        
        if (!$patient) {
            return null;
        }
        
        // 返回格式化数据
        return [
            'id' => $patient['id'],
            'phone' => $patient['phone'],
            'name' => $patient['name'],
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
    }, $cacheKey, 300); // 缓存5分钟
    
    if ($patientData) {
        jsonResponse(true, '获取成功', $patientData);
    } else {
        jsonResponse(false, '患者不存在');
    }
    
} catch (PDOException $e) {
    error_log('获取患者信息错误: ' . $e->getMessage());
    jsonResponse(false, '获取信息失败，请稍后重试');
}
