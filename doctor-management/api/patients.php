<?php
// 患者相关 API 接口

require_once 'config.php';

// 确保CORS头部已设置（在config.php中已处理）

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($method) {
    case 'GET':
        switch ($action) {
            case 'list':
                // 获取患者列表
                getPatientList();
                break;

            case 'detail':
                // 获取患者详情
                $patientId = trim($_GET['id'] ?? '');
                getPatientDetail($patientId);
                break;

            case 'search':
                // 搜索患者
                searchPatients();
                break;

            case 'stats':
                // 获取患者统计数据
                getPatientStats();
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);

        switch ($action) {
            case 'create':
                // 创建患者
                createPatient($data);
                break;

            case 'update':
                // 更新患者
                $patientId = trim($_GET['id'] ?? '');
                updatePatient($patientId, $data);
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'DELETE':
        // 删除患者
        $patientId = trim($_GET['id'] ?? '');
        deletePatient($patientId);
        break;

    default:
        jsonResponse(false, null, '不支持的请求方法');
}

// 获取患者列表
function getPatientList() {
    $pdo = getDBConnection();

    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $pageSize = isset($_GET['pageSize']) ? (int)$_GET['pageSize'] : 20;
    if ($pageSize < 1 || $pageSize > 1000) {
        $pageSize = 20;
    }
    $allRows = in_array(strtolower((string)($_GET['all'] ?? '')), ['1', 'true', 'yes'], true);
    $offset = ($page - 1) * $pageSize;

    try {
        // 获取总数
        $countStmt = $pdo->query("SELECT COUNT(*) as total FROM patients");
        $total = $countStmt->fetch()['total'];

        // 默认分页；医生工作台可通过 all=1 明确获取全量数据
        $sql = "SELECT id, phone, name, gender, age, hemophilia_type, province, city, baseline_activity, half_life, recovery_rate, weight, inhibitor, registration_date FROM patients ORDER BY registration_date DESC";
        if (!$allRows) {
            $sql .= " LIMIT :limit OFFSET :offset";
        }

        $stmt = $pdo->prepare($sql);
        if (!$allRows) {
            $stmt->bindValue(':limit', $pageSize, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        }
        $stmt->execute();
        $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);

        jsonResponse(true, [
            'list' => $patients,
            'total' => $total,
            'page' => $page,
            'pageSize' => $allRows ? (int)$total : $pageSize,
            'all' => $allRows
        ]);
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取患者列表失败: ' . $e->getMessage());
    }
}

// 获取患者详情
function getPatientDetail($patientId) {
    if (!$patientId) {
        jsonResponse(false, null, '患者ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $stmt = $pdo->prepare("SELECT * FROM patients WHERE id = ?");
        $stmt->execute([$patientId]);
        $patient = $stmt->fetch();

        if ($patient) {
            unset($patient['password']);
            jsonResponse(true, $patient);
        } else {
            jsonResponse(false, null, '患者不存在');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取患者详情失败: ' . $e->getMessage());
    }
}

// 搜索患者
function searchPatients() {
    $pdo = getDBConnection();

    $keyword = isset($_GET['keyword']) ? $_GET['keyword'] : '';
    $type = isset($_GET['type']) ? $_GET['type'] : '';

    try {
        $sql = "SELECT id, phone, name, gender, age, hemophilia_type, province, city, baseline_activity, half_life, recovery_rate, weight, inhibitor FROM patients WHERE 1=1";
        $params = [];

        if ($keyword) {
            $sql .= " AND (name LIKE ? OR phone LIKE ?)";
            $params[] = "%$keyword%";
            $params[] = "%$keyword%";
        }

        if ($type) {
            $sql .= " AND hemophilia_type = ?";
            $params[] = $type;
        }

        $sql .= " ORDER BY registration_date DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $patients = $stmt->fetchAll();

        jsonResponse(true, $patients);
    } catch (PDOException $e) {
        jsonResponse(false, null, '搜索患者失败: ' . $e->getMessage());
    }
}

// 获取患者统计数据
function getPatientStats() {
    $pdo = getDBConnection();

    try {
        // 总患者数
        $totalStmt = $pdo->query("SELECT COUNT(*) as count FROM patients");
        $totalPatients = $totalStmt->fetch()['count'];

        // 低活性患者数（活性低于5%）
        $lowActivityStmt = $pdo->query("SELECT COUNT(*) as count FROM patients WHERE baseline_activity < 5");
        $lowActivityPatients = $lowActivityStmt->fetch()['count'];

        // 各类型患者数
        $typeStmt = $pdo->query("SELECT hemophilia_type, COUNT(*) as count FROM patients GROUP BY hemophilia_type");
        $typeStats = $typeStmt->fetchAll();

        jsonResponse(true, [
            'totalPatients' => $totalPatients,
            'lowActivityPatients' => $lowActivityPatients,
            'typeStats' => $typeStats
        ]);
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取统计数据失败: ' . $e->getMessage());
    }
}

// 创建患者
function createPatient($data) {
    if (!isset($data['phone']) || !isset($data['name'])) {
        jsonResponse(false, null, '手机号和姓名不能为空');
    }
    $plainPassword = trim((string)($data['password'] ?? ''));
    if (strlen($plainPassword) < 6) {
        jsonResponse(false, null, '密码不能为空且至少6位');
    }

    $pdo = getDBConnection();

    try {
        $manualPatientId = resolveManualPatientIdForCreate($pdo, $data['phone']);
        $columns = ['phone', 'password', 'name', 'gender', 'age', 'hemophilia_type', 'province', 'city', 'baseline_activity', 'half_life', 'recovery_rate', 'weight', 'inhibitor'];
        $values = [
            $data['phone'],
            password_hash($plainPassword, PASSWORD_DEFAULT),
            $data['name'],
            $data['gender'] ?? 'male',
            $data['age'] ?? 0,
            $data['hemophilia_type'] ?? 'A',
            $data['province'] ?? '',
            $data['city'] ?? '',
            $data['baseline_activity'] ?? 0,
            $data['half_life'] ?? null,
            $data['recovery_rate'] ?? null,
            $data['weight'] ?? 0,
            $data['inhibitor'] ?? 0
        ];
        if ($manualPatientId !== null) {
            array_unshift($columns, 'id');
            array_unshift($values, $manualPatientId);
        }
        $quotedColumns = array_map(function($column) { return "`{$column}`"; }, $columns);
        $stmt = $pdo->prepare("INSERT INTO patients (" . implode(', ', $quotedColumns) . ") VALUES (" . implode(', ', array_fill(0, count($values), '?')) . ")");
        $result = $stmt->execute($values);

        if ($result) {
            jsonResponse(true, ['id' => $manualPatientId !== null ? $manualPatientId : $pdo->lastInsertId()], '患者创建成功');
        } else {
            jsonResponse(false, null, '患者创建失败');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '创建患者失败: ' . $e->getMessage());
    }
}

function resolveManualPatientIdForCreate($pdo, $phone) {
    try {
        $stmt = $pdo->query("
            SELECT DATA_TYPE, EXTRA, CHARACTER_MAXIMUM_LENGTH
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'patients'
              AND COLUMN_NAME = 'id'
            LIMIT 1
        ");
        $meta = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$meta || stripos((string)$meta['EXTRA'], 'auto_increment') !== false) {
            return null;
        }
        $type = strtolower((string)$meta['DATA_TYPE']);
        $maxLength = intval($meta['CHARACTER_MAXIMUM_LENGTH'] ?? 0);
        if (in_array($type, ['char', 'varchar'], true) && ($maxLength === 0 || $maxLength >= strlen((string)$phone))) {
            return (string)$phone;
        }
        $nextStmt = $pdo->query("SELECT COALESCE(MAX(CASE WHEN CAST(id AS CHAR) REGEXP '^[0-9]+$' THEN CAST(id AS UNSIGNED) ELSE 0 END), 0) + 1 FROM patients");
        return strval($nextStmt->fetchColumn());
    } catch (Exception $e) {
        error_log('resolveManualPatientIdForCreate failed: ' . $e->getMessage());
        return null;
    }
}

// 更新患者
function updatePatient($patientId, $data) {
    if (!$patientId) {
        jsonResponse(false, null, '患者ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $fields = [];
        $params = [];

        $allowedFields = ['phone', 'name', 'gender', 'age', 'hemophilia_type', 'province', 'city', 'baseline_activity', 'half_life', 'recovery_rate', 'weight', 'inhibitor'];

        foreach ($allowedFields as $field) {
            if (isset($data[$field])) {
                $fields[] = "$field = ?";
                $params[] = $data[$field];
            }
        }

        if (empty($fields)) {
            jsonResponse(false, null, '没有要更新的字段');
        }

        $params[] = $patientId;
        $sql = "UPDATE patients SET " . implode(', ', $fields) . " WHERE id = ?";

        $stmt = $pdo->prepare($sql);
        $result = $stmt->execute($params);

        if ($result) {
            jsonResponse(true, null, '患者更新成功');
        } else {
            jsonResponse(false, null, '患者更新失败');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '更新患者失败: ' . $e->getMessage());
    }
}

// 删除患者
function deletePatient($patientId) {
    if (!$patientId) {
        jsonResponse(false, null, '患者ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $stmt = $pdo->prepare("DELETE FROM patients WHERE id = ?");
        $result = $stmt->execute([$patientId]);

        if ($result) {
            jsonResponse(true, null, '患者删除成功');
        } else {
            jsonResponse(false, null, '患者删除失败');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '删除患者失败: ' . $e->getMessage());
    }
}
