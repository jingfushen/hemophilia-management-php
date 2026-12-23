<?php
// 系统日志 API 接口

require_once 'config.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($method) {
    case 'GET':
        switch ($action) {
            case 'list':
                getLogList();
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    default:
        jsonResponse(false, null, '不支持的请求方法');
}

// 获取日志列表
function getLogList() {
    $pdo = getDBConnection();

    $userType = isset($_GET['userType']) ? $_GET['userType'] : '';
    $dateFrom = isset($_GET['dateFrom']) ? $_GET['dateFrom'] : '';
    $dateTo = isset($_GET['dateTo']) ? $_GET['dateTo'] : '';

    try {
        $sql = "SELECT ll.*, 
                CASE 
                    WHEN ll.user_type = 'patient' THEN (SELECT name FROM patients WHERE id = ll.user_id)
                    ELSE (SELECT name FROM admins WHERE id = ll.user_id)
                END as user_name
                FROM login_logs ll 
                WHERE 1=1";
        $params = [];

        if ($userType) {
            $sql .= " AND ll.user_type = ?";
            $params[] = $userType;
        }

        if ($dateFrom) {
            $sql .= " AND DATE(ll.login_time) >= ?";
            $params[] = $dateFrom;
        }

        if ($dateTo) {
            $sql .= " AND DATE(ll.login_time) <= ?";
            $params[] = $dateTo;
        }

        $sql .= " ORDER BY ll.login_time DESC LIMIT 100";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $logs = $stmt->fetchAll();

        jsonResponse(true, $logs);
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取日志列表失败: ' . $e->getMessage());
    }
}
