<?php
// 医生管理 API 接口

require_once 'config.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($method) {
    case 'GET':
        switch ($action) {
            case 'list':
                getDoctorList();
                break;

            case 'detail':
                $doctorId = trim($_GET['id'] ?? '');
                getDoctorDetail($doctorId);
                break;

            case 'invite_detail':
                $token = isset($_GET['token']) ? trim($_GET['token']) : '';
                getInviteDetail($token);
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);

        switch ($action) {
            case 'create':
                createDoctor($data);
                break;

            case 'update':
                $doctorId = trim($_GET['id'] ?? '');
                updateDoctor($doctorId, $data);
                break;

            case 'create_invite':
                createDoctorInvite($data);
                break;

            case 'register_by_invite':
                registerDoctorByInvite($data);
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'DELETE':
        $doctorId = trim($_GET['id'] ?? '');
        deleteDoctor($doctorId);
        break;

    default:
        jsonResponse(false, null, '不支持的请求方法');
}

// 获取医生列表
function getDoctorList() {
    $pdo = getDBConnection();

    $search = isset($_GET['search']) ? $_GET['search'] : '';
    $hospital = isset($_GET['hospital']) ? $_GET['hospital'] : '';

    try {
        $sql = "SELECT id, name, phone, hospital, department, status, created_at FROM doctors WHERE 1=1";
        $params = [];

        if ($search) {
            $sql .= " AND (name LIKE ? OR phone LIKE ?)";
            $params[] = "%$search%";
            $params[] = "%$search%";
        }

        if ($hospital) {
            $sql .= " AND hospital = ?";
            $params[] = $hospital;
        }

        $sql .= " ORDER BY created_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $doctors = $stmt->fetchAll();

        jsonResponse(true, $doctors);
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取医生列表失败: ' . $e->getMessage());
    }
}

// 获取医生详情
function getDoctorDetail($doctorId) {
    if (!$doctorId) {
        jsonResponse(false, null, '医生ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $stmt = $pdo->prepare("SELECT id, name, phone, hospital, department, status, created_at FROM doctors WHERE id = ?");
        $stmt->execute([$doctorId]);
        $doctor = $stmt->fetch();

        if ($doctor) {
            jsonResponse(true, $doctor);
        } else {
            jsonResponse(false, null, '医生不存在');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取医生详情失败: ' . $e->getMessage());
    }
}

// 医生主键的标准模型是“手机号字符串”。部分旧环境曾被改成自增整数，
// 创建时临时兼容这两种结构；部署迁移会最终统一为 VARCHAR(11)。
function doctorsIdUsesAutoIncrement($pdo) {
    try {
        $col = $pdo->query("SHOW COLUMNS FROM doctors WHERE Field = 'id'")->fetch();
        return $col
            && stripos((string)($col['Type'] ?? ''), 'int') !== false
            && stripos((string)($col['Extra'] ?? ''), 'auto_increment') !== false;
    } catch (Throwable $e) {
        error_log('doctorsIdUsesAutoIncrement check failed: ' . $e->getMessage());
        return false;
    }
}

function createDoctor($data) {
    if (!isset($data['name']) || !isset($data['phone'])) {
        jsonResponse(false, null, '姓名和手机号不能为空');
    }
    foreach (['name', 'phone', 'password', 'hospital', 'department', 'status'] as $field) {
        if (array_key_exists($field, $data) && $data[$field] !== null && !is_scalar($data[$field])) {
            jsonResponse(false, null, $field . '格式不正确');
        }
    }
    if (!is_scalar($data['name']) || trim((string)$data['name']) === '') {
        jsonResponse(false, null, '姓名不能为空');
    }
    $plainPassword = trim((string)($data['password'] ?? ''));
    if (strlen($plainPassword) < 6) {
        jsonResponse(false, null, '密码不能为空且至少6位');
    }

    $pdo = getDBConnection();

    try {
        // 对密码进行哈希处理
        $hashedPassword = password_hash($plainPassword, PASSWORD_DEFAULT);

        $phone = trim((string)$data['phone']);
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            jsonResponse(false, null, '手机号格式不正确');
        }
        $status = (string)($data['status'] ?? '1');
        if (!in_array($status, ['0', '1'], true)) {
            jsonResponse(false, null, '账号状态不正确');
        }

        $autoIncrementId = doctorsIdUsesAutoIncrement($pdo);
        if ($autoIncrementId) {
            $stmt = $pdo->prepare("INSERT INTO doctors (phone, password, name, hospital, department, status) VALUES (?, ?, ?, ?, ?, ?)");
            $result = $stmt->execute([
                $phone,
                $hashedPassword,
                trim((string)$data['name']),
                $data['hospital'] ?? '',
                $data['department'] ?? '',
                (int)$status
            ]);
            $newDoctorId = (string)$pdo->lastInsertId();
        } else {
            $stmt = $pdo->prepare("INSERT INTO doctors (id, phone, password, name, hospital, department, status) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $result = $stmt->execute([
                $phone,
                $phone,
                $hashedPassword,
                trim((string)$data['name']),
                $data['hospital'] ?? '',
                $data['department'] ?? '',
                (int)$status
            ]);
            $newDoctorId = $phone;
        }

        if ($result) {
            jsonResponse(true, ['id' => $newDoctorId], '医生创建成功');
        } else {
            jsonResponse(false, null, '医生创建失败');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '创建医生失败: ' . $e->getMessage());
    }
}

// 更新医生
function updateDoctor($doctorId, $data) {
    if (!$doctorId) {
        jsonResponse(false, null, '医生ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $fields = [];
        $params = [];

        $allowedFields = ['phone', 'name', 'hospital', 'department', 'status'];

        if (isset($data['status']) && (!is_scalar($data['status']) || !in_array((string)$data['status'], ['0', '1'], true))) {
            jsonResponse(false, null, '账号状态不正确');
        }
        if (isset($data['phone']) && (!is_scalar($data['phone']) || !preg_match('/^1[3-9]\d{9}$/', trim((string)$data['phone'])))) {
            jsonResponse(false, null, '手机号格式不正确');
        }

        foreach ($allowedFields as $field) {
            if (isset($data[$field])) {
                if (!is_scalar($data[$field])) {
                    jsonResponse(false, null, $field . '格式不正确');
                }
                $fields[] = "$field = ?";
                $params[] = $data[$field];
            }
        }

        // 如果提供了密码，进行哈希处理
        if (isset($data['password']) && !empty($data['password'])) {
            if (!is_scalar($data['password']) || strlen((string)$data['password']) < 6) {
                jsonResponse(false, null, '密码长度至少6位');
            }
            $fields[] = "password = ?";
            $params[] = password_hash($data['password'], PASSWORD_DEFAULT);
        }

        if (empty($fields)) {
            jsonResponse(false, null, '没有要更新的字段');
        }

        $params[] = $doctorId;
        $sql = "UPDATE doctors SET " . implode(', ', $fields) . " WHERE id = ?";

        $stmt = $pdo->prepare($sql);
        $result = $stmt->execute($params);

        if ($result) {
            if ((isset($data['status']) && intval($data['status']) === 0) || !empty($data['password'])) {
                $pdo->prepare("DELETE FROM sessions WHERE login_type = 'doctor' AND user_id = ?")
                    ->execute([(string)$doctorId]);
            }
            jsonResponse(true, null, '医生更新成功');
        } else {
            jsonResponse(false, null, '医生更新失败');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '更新医生失败: ' . $e->getMessage());
    }
}

// 删除医生
function deleteDoctor($doctorId) {
    if (!$doctorId) {
        jsonResponse(false, null, '医生ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $pdo->beginTransaction();
        $doctorStmt = $pdo->prepare("SELECT id, phone FROM doctors WHERE id = ? LIMIT 1 FOR UPDATE");
        $doctorStmt->execute([$doctorId]);
        $doctor = $doctorStmt->fetch(PDO::FETCH_ASSOC);
        if (!$doctor) {
            $pdo->rollBack();
            jsonResponse(false, null, '医生不存在');
        }
        $pdo->prepare("DELETE FROM sessions WHERE login_type = 'doctor' AND user_id IN (?, ?)")
            ->execute([(string)$doctor['id'], (string)$doctor['phone']]);
        $stmt = $pdo->prepare("DELETE FROM doctors WHERE id = ?");
        $result = $stmt->execute([$doctorId]);
        $pdo->commit();

        if ($result) {
            jsonResponse(true, null, '医生删除成功');
        } else {
            jsonResponse(false, null, '医生删除失败');
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonResponse(false, null, '删除医生失败: ' . $e->getMessage());
    }
}

function ensureDoctorInviteTable() {
    $pdo = getDBConnection();
    $sql = "CREATE TABLE IF NOT EXISTS doctor_invites (
        id INT AUTO_INCREMENT PRIMARY KEY,
        token VARCHAR(64) NOT NULL UNIQUE,
        hospital VARCHAR(255) DEFAULT NULL,
        department VARCHAR(255) DEFAULT NULL,
        expires_at DATETIME NOT NULL,
        used_at DATETIME DEFAULT NULL,
        used_doctor_id VARCHAR(11) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_token (token),
        INDEX idx_expires_at (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $pdo->exec($sql);
    // 自动修复：若表已存在但 used_doctor_id 列为 int 类型，改为 varchar 以兼容手机号主键
    try {
        $col = $pdo->query("SHOW COLUMNS FROM doctor_invites WHERE Field = 'used_doctor_id'")->fetch();
        if ($col && stripos($col['Type'], 'varchar') === false) {
            $pdo->exec("ALTER TABLE doctor_invites MODIFY COLUMN used_doctor_id VARCHAR(11) DEFAULT NULL");
        }
    } catch (Throwable $e) {
        // 忽略修复失败，不影响主流程
    }
}

function createDoctorInvite($data) {
    ensureDoctorInviteTable();
    $pdo = getDBConnection();

    $hospital = isset($data['hospital']) ? trim($data['hospital']) : '';
    $department = isset($data['department']) ? trim($data['department']) : '';
    $expiresHours = isset($data['expires_hours']) ? intval($data['expires_hours']) : 24;
    if ($expiresHours <= 0) {
        $expiresHours = 24;
    }
    if ($expiresHours > 168) {
        $expiresHours = 168;
    }

    try {
        $token = bin2hex(random_bytes(24));
        $expiresAt = date('Y-m-d H:i:s', time() + $expiresHours * 3600);

        $stmt = $pdo->prepare("INSERT INTO doctor_invites (token, hospital, department, expires_at) VALUES (?, ?, ?, ?)");
        $stmt->execute([
            $token,
            $hospital ?: null,
            $department ?: null,
            $expiresAt
        ]);

        jsonResponse(true, [
            'token' => $token,
            'expires_at' => $expiresAt,
            'invite_url' => 'http://hemopal.xq0.cn:44231/admin-panel/doctor_invite_register.html?token=' . urlencode($token)
        ], '邀请链接生成成功');
    } catch (Throwable $e) {
        jsonResponse(false, null, '生成邀请链接失败: ' . $e->getMessage());
    }
}

function getInviteDetail($token) {
    if (empty($token)) {
        jsonResponse(false, null, '邀请令牌不能为空');
    }
    ensureDoctorInviteTable();
    $pdo = getDBConnection();

    try {
        $stmt = $pdo->prepare("SELECT id, token, hospital, department, expires_at, used_at FROM doctor_invites WHERE token = ? LIMIT 1");
        $stmt->execute([$token]);
        $invite = $stmt->fetch();
        if (!$invite) {
            jsonResponse(false, null, '邀请链接不存在');
        }

        if (!empty($invite['used_at'])) {
            jsonResponse(false, null, '邀请链接已被使用');
        }

        if (strtotime($invite['expires_at']) < time()) {
            jsonResponse(false, null, '邀请链接已过期');
        }

        jsonResponse(true, [
            'hospital' => $invite['hospital'],
            'department' => $invite['department'],
            'expires_at' => $invite['expires_at']
        ], '邀请有效');
    } catch (Throwable $e) {
        jsonResponse(false, null, '读取邀请链接失败: ' . $e->getMessage());
    }
}

function registerDoctorByInvite($data) {
    if (!isset($data['token']) || !isset($data['name']) || !isset($data['phone']) || !isset($data['password'])) {
        jsonResponse(false, null, 'token、姓名、手机号、密码不能为空');
    }
    foreach (['token', 'name', 'phone', 'password'] as $field) {
        if (!is_scalar($data[$field])) {
            jsonResponse(false, null, $field . '格式不正确');
        }
    }

    $token = trim($data['token']);
    $name = trim($data['name']);
    $phone = trim($data['phone']);
    $password = $data['password'];

    if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
        jsonResponse(false, null, '手机号格式不正确');
    }
    if ($name === '') {
        jsonResponse(false, null, '姓名不能为空');
    }
    if (strlen($password) < 6) {
        jsonResponse(false, null, '密码长度至少6位');
    }

    ensureDoctorInviteTable();
    $pdo = getDBConnection();

    try {
        $pdo->beginTransaction();

        $inviteStmt = $pdo->prepare("SELECT id, hospital, department, expires_at, used_at FROM doctor_invites WHERE token = ? FOR UPDATE");
        $inviteStmt->execute([$token]);
        $invite = $inviteStmt->fetch();
        if (!$invite) {
            $pdo->rollBack();
            jsonResponse(false, null, '邀请链接不存在');
        }
        if (!empty($invite['used_at'])) {
            $pdo->rollBack();
            jsonResponse(false, null, '邀请链接已被使用');
        }
        if (strtotime($invite['expires_at']) < time()) {
            $pdo->rollBack();
            jsonResponse(false, null, '邀请链接已过期');
        }

        $existStmt = $pdo->prepare("SELECT id FROM doctors WHERE phone = ? LIMIT 1");
        $existStmt->execute([$phone]);
        if ($existStmt->fetch()) {
            $pdo->rollBack();
            jsonResponse(false, null, '该手机号已注册医生账号');
        }

        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        if (doctorsIdUsesAutoIncrement($pdo)) {
            $insertStmt = $pdo->prepare("INSERT INTO doctors (phone, password, name, hospital, department, status) VALUES (?, ?, ?, ?, ?, 1)");
            $insertStmt->execute([
                $phone,
                $hashedPassword,
                $name,
                $invite['hospital'] ?: '',
                $invite['department'] ?: ''
            ]);
            $doctorId = (string)$pdo->lastInsertId();
        } else {
            $insertStmt = $pdo->prepare("INSERT INTO doctors (id, phone, password, name, hospital, department, status) VALUES (?, ?, ?, ?, ?, ?, 1)");
            $insertStmt->execute([
                $phone,
                $phone,
                $hashedPassword,
                $name,
                $invite['hospital'] ?: '',
                $invite['department'] ?: ''
            ]);
            $doctorId = $phone;
        }

        $useStmt = $pdo->prepare("UPDATE doctor_invites SET used_at = NOW(), used_doctor_id = ? WHERE id = ?");
        $useStmt->execute([$doctorId, $invite['id']]);

        $pdo->commit();
        jsonResponse(true, ['doctor_id' => $doctorId], '医生注册成功，邀请链接已失效');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        jsonResponse(false, null, '邀请注册失败: ' . $e->getMessage());
    }
}
