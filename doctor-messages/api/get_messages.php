<?php
/**
 * 获取留言列表 API（医生端）
 * GET /api/get_messages.php
 * 
 * 查询参数:
 * - department: 科室筛选 (all/血液内科/关节与运动医学科/康复科/普通外科/牙科/心理与精神科/神经内科或外科)，默认 all
 * - antibody: 抗体筛选 (all/yes/no)，默认 all
 * - status: 状态筛选 (all/pending/replied)，默认 all
 * - page: 页码，默认 1
 * - limit: 每页数量，默认 20
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "data": {
 *     "messages": [...],
 *     "pagination": {
 *       "page": 1,
 *       "limit": 20,
 *       "total": 100,
 *       "total_pages": 5
 *     },
 *     "statistics": {
 *       "total": 100,
 *       "pending": 30,
 *       "replied": 70,
 *       "today_new": 5
 *     }
 *   }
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

// 获取查询参数
$department = $_GET['department'] ?? 'all';
$antibody = $_GET['antibody'] ?? 'all';
$status = $_GET['status'] ?? 'all';
$page = (int)($_GET['page'] ?? 1);
$limit = (int)($_GET['limit'] ?? 20);

// 验证分页参数
if ($page < 1) $page = 1;
if ($limit < 1 || $limit > 100) $limit = 20;
$offset = ($page - 1) * $limit;

try {
    $db = getDBConnection();
    
    // 检查 dicom_batch_id 字段是否存在
    $hasDicomField = false;
    try {
        $checkColumn = $db->query("SHOW COLUMNS FROM patient_messages LIKE 'dicom_batch_id'");
        $hasDicomField = $checkColumn->rowCount() > 0;
    } catch (PDOException $e) {
        // 字段不存在，忽略
    }
    
    // 构建 WHERE 条件
    $where_conditions = [];
    $params = [];
    
    if ($department !== 'all') {
        $where_conditions[] = 'pm.department = ?';
        $params[] = $department;
    }
    
    if ($antibody !== 'all') {
        $where_conditions[] = 'pm.antibody = ?';
        $params[] = $antibody;
    }
    
    if ($status !== 'all') {
        $where_conditions[] = 'pm.status = ?';
        $params[] = $status;
    }
    
    $where_clause = !empty($where_conditions) ? 'WHERE ' . implode(' AND ', $where_conditions) : '';
    
    // 获取总记录数
    $count_sql = "SELECT COUNT(*) as total FROM patient_messages pm $where_clause";
    $count_stmt = $db->prepare($count_sql);
    $count_stmt->execute($params);
    $total_count = $count_stmt->fetch()['total'];
    
    // 获取统计数据
    $stats_sql = "SELECT 
        COUNT(*) as total,
        SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
        SUM(CASE WHEN status = 'replied' THEN 1 ELSE 0 END) as replied,
        SUM(CASE WHEN DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) as today_new
    FROM patient_messages";
    $stats_stmt = $db->query($stats_sql);
    $statistics = $stats_stmt->fetch();
    
    // 获取留言列表
    $dicom_field = $hasDicomField ? "pm.dicom_batch_id," : "";
    $sql = "
        SELECT 
            pm.id,
            pm.patient_id,
            pm.patient_name,
            pm.phone,
            pm.age,
            pm.province,
            pm.city,
            pm.antibody,
            pm.department,
            pm.content,
            pm.images,
            $dicom_field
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
        $where_clause
        ORDER BY pm.created_at DESC
        LIMIT ? OFFSET ?
    ";
    
    $stmt = $db->prepare($sql);
    // 合并参数
    $query_params = array_merge($params, [$limit, $offset]);
    $stmt->execute($query_params);
    $messages = $stmt->fetchAll();
    
    // 处理数据格式
    $formatted_messages = [];
    foreach ($messages as $msg) {
        // 图片处理：列表中只返回 URL 格式的图片，过滤 base64 数据避免响应过大
        $raw_images = $msg['images'] ? json_decode($msg['images'], true) : [];
        $list_images = [];
        if (is_array($raw_images)) {
            foreach ($raw_images as $img) {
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
            'antibody' => $msg['antibody'],
            'department' => $msg['department'],
            'content' => $msg['content'],
            'images' => $list_images,
            'has_images' => count($raw_images) > 0,
            'dicom_batch_id' => ($hasDicomField && isset($msg['dicom_batch_id'])) ? $msg['dicom_batch_id'] : null,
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
    
    $total_pages = ceil($total_count / $limit);
    
    jsonResponse(true, '获取成功', [
        'messages' => $formatted_messages,
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => (int)($total_count ?? 0),
            'total_pages' => $total_pages
        ],
        'statistics' => [
            'total' => (int)($statistics['total'] ?? 0),
            'pending' => (int)($statistics['pending'] ?? 0),
            'replied' => (int)($statistics['replied'] ?? 0),
            'today_new' => (int)($statistics['today_new'] ?? 0)
        ]
    ]);
    
} catch (PDOException $e) {
    error_log('获取留言列表错误: ' . $e->getMessage());
    jsonResponse(false, '获取失败，请稍后重试');
}
