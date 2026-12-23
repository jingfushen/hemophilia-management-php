<?php
/**
 * 医生端搜索患者 API
 * GET /api/search_patients.php?keyword=xxx
 */

if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(false, '请求方法不允许');
}

$keyword = trim($_GET['keyword'] ?? '');
$limit = (int)($_GET['limit'] ?? 10);
if ($limit < 1 || $limit > 50) {
    $limit = 10;
}

if ($keyword === '') {
    jsonResponse(true, '查询成功', [
        'patients' => []
    ]);
}

try {
    $db = getDBConnection();

    $sql = "
        SELECT
            id,
            name,
            phone,
            age,
            province,
            city
        FROM patients
        WHERE name LIKE ? OR phone LIKE ?
        ORDER BY id DESC
        LIMIT ?
    ";

    $keywordLike = '%' . $keyword . '%';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(1, $keywordLike, PDO::PARAM_STR);
    $stmt->bindValue(2, $keywordLike, PDO::PARAM_STR);
    $stmt->bindValue(3, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $patients = [];
    foreach ($rows as $row) {
        $patients[] = [
            'id' => strval($row['id']),
            'name' => $row['name'],
            'phone' => $row['phone'],
            'age' => intval($row['age']),
            'province' => $row['province'],
            'city' => $row['city']
        ];
    }

    jsonResponse(true, '查询成功', [
        'patients' => $patients
    ]);
} catch (PDOException $e) {
    error_log('search_patients.php error: ' . $e->getMessage());
    jsonResponse(false, '查询失败，请稍后重试');
}

