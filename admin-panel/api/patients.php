<?php
// 患者管理 API 接口

require_once 'config.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($method) {
    case 'GET':
        switch ($action) {
            case 'list':
                getPatientList();
                break;

            case 'detail':
                $patientId = trim($_GET['id'] ?? '');
                getPatientDetail($patientId);
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);

        switch ($action) {
            case 'create':
                createPatient($data);
                break;

            case 'update':
                $patientId = trim($_GET['id'] ?? '');
                updatePatient($patientId, $data);
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'DELETE':
        $patientId = trim($_GET['id'] ?? '');
        deletePatient($patientId);
        break;

    default:
        jsonResponse(false, null, '不支持的请求方法');
}

// 获取患者列表
function getPatientList() {
    $pdo = getDBConnection();

    $search = isset($_GET['search']) ? $_GET['search'] : '';
    $type = isset($_GET['type']) ? $_GET['type'] : '';
    $province = isset($_GET['province']) ? $_GET['province'] : '';

    try {
        $sql = "SELECT id, name, phone, gender, age, hemophilia_type, province, city, weight, baseline_activity, registration_date FROM patients WHERE 1=1";
        $params = [];

        if ($search) {
            $sql .= " AND (name LIKE ? OR phone LIKE ?)";
            $params[] = "%$search%";
            $params[] = "%$search%";
        }

        if ($type) {
            $sql .= " AND hemophilia_type = ?";
            $params[] = $type;
        }

        if ($province) {
            $sql .= " AND province = ?";
            $params[] = $province;
        }

        $sql .= " ORDER BY registration_date DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $patients = $stmt->fetchAll();

        jsonResponse(true, $patients);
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

// 创建患者
function createPatient($data) {
    if (!isset($data['name']) || !isset($data['phone'])) {
        jsonResponse(false, null, '姓名和手机号不能为空');
    }
    $plainPassword = trim((string)($data['password'] ?? ''));
    if (strlen($plainPassword) < 6) {
        jsonResponse(false, null, '密码不能为空且至少6位');
    }

    $pdo = getDBConnection();

    try {
        $hashedPassword = password_hash($plainPassword, PASSWORD_DEFAULT);
        $manualPatientId = resolveManualPatientIdForCreate($pdo, $data['phone']);

        $columns = ['phone', 'password', 'name', 'gender', 'age', 'hemophilia_type', 'province', 'city', 'weight', 'baseline_activity', 'half_life', 'recovery_rate', 'inhibitor'];
        $values = [
            $data['phone'], $hashedPassword, $data['name'], $data['gender'] ?? 'male',
            $data['age'] ?? 0, $data['hemophilia_type'] ?? 'A', $data['province'] ?? '',
            $data['city'] ?? '', $data['weight'] ?? 0, $data['baseline_activity'] ?? 0,
            $data['half_life'] ?? null, $data['recovery_rate'] ?? null, $data['inhibitor'] ?? 0
        ];

        if ($manualPatientId !== null) {
            array_unshift($columns, 'id');
            array_unshift($values, $manualPatientId);
        }

        $quotedColumns = array_map(function($column) { return "`{$column}`"; }, $columns);
        $stmt = $pdo->prepare("INSERT INTO patients (" . implode(', ', $quotedColumns) . ") VALUES (" . implode(', ', array_fill(0, count($values), '?')) . ")");
        $result = $stmt->execute($values);

        if ($result) {
            $newId = $manualPatientId !== null ? $manualPatientId : $pdo->lastInsertId();
            jsonResponse(true, ['id' => $newId], '患者创建成功');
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

        $allowedFields = ['phone', 'name', 'gender', 'age', 'hemophilia_type', 'province', 'city', 'weight', 'baseline_activity', 'half_life', 'recovery_rate', 'inhibitor'];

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
        $patientStmt = $pdo->prepare('SELECT id, phone FROM patients WHERE id = ? LIMIT 1');
        $patientStmt->execute([$patientId]);
        $patient = $patientStmt->fetch(PDO::FETCH_ASSOC);
        if (!$patient) {
            jsonResponse(false, null, '患者不存在');
        }

        $identifiers = array_values(array_unique(array_filter([
            (string)$patient['id'],
            (string)($patient['phone'] ?? ''),
        ])));
        $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
        $filesToDelete = [];
        $messageIds = [];

        if (patientAdminTableExists($pdo, 'patient_messages')) {
            $messageStmt = $pdo->prepare("SELECT id, images FROM patient_messages WHERE patient_id IN ({$placeholders}) OR phone = ?");
            $messageStmt->execute(array_merge($identifiers, [(string)$patient['phone']]));
            foreach ($messageStmt->fetchAll(PDO::FETCH_ASSOC) as $message) {
                $messageIds[] = (int)$message['id'];
                $images = json_decode((string)($message['images'] ?? ''), true);
                if (is_array($images)) {
                    foreach ($images as $image) {
                        if (is_string($image)) $filesToDelete[] = $image;
                    }
                }
            }
        }

        if (patientAdminTableExists($pdo, 'message_image_uploads')) {
            $ownedImageStmt = $pdo->prepare("SELECT path FROM message_image_uploads WHERE uploader_type = 'patient' AND uploader_id IN ({$placeholders})");
            $ownedImageStmt->execute($identifiers);
            $filesToDelete = array_merge($filesToDelete, $ownedImageStmt->fetchAll(PDO::FETCH_COLUMN));
        }

        if (patientAdminTableExists($pdo, 'patient_dicom_images')) {
            $fileStmt = $pdo->prepare("SELECT file_path FROM patient_dicom_images WHERE patient_id IN ({$placeholders})");
            $fileStmt->execute($identifiers);
            $filesToDelete = array_merge($filesToDelete, $fileStmt->fetchAll(PDO::FETCH_COLUMN));
        }

        $reportSources = [
            ['risk_alerts', 'html_link'],
            ['surgery_monitoring', 'surgery_history_html_link'],
            ['bleeding_event_reports', 'report_link'],
        ];
        foreach ($reportSources as [$table, $column]) {
            if (!patientAdminTableExists($pdo, $table)) continue;
            $linkStmt = $pdo->prepare("SELECT `{$column}` FROM `{$table}` WHERE patient_id IN ({$placeholders}) AND `{$column}` IS NOT NULL");
            $linkStmt->execute($identifiers);
            foreach ($linkStmt->fetchAll(PDO::FETCH_COLUMN) as $link) {
                $query = parse_url((string)$link, PHP_URL_QUERY);
                $queryParams = [];
                if ($query) parse_str($query, $queryParams);
                if (!empty($queryParams['file'])) {
                    $filename = basename((string)$queryParams['file']);
                    if (preg_match('/^[A-Za-z0-9_.-]+\.html$/', $filename)) {
                        $filesToDelete[] = '/uploads/reports/' . $filename;
                    }
                    continue;
                }
                $path = parse_url((string)$link, PHP_URL_PATH);
                if ($path) $filesToDelete[] = $path;
            }
        }

        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM sessions WHERE login_type = 'patient' AND user_id IN ({$placeholders})")
            ->execute($identifiers);

        if (patientAdminTableExists($pdo, 'doctor_replies') && patientAdminTableExists($pdo, 'patient_messages')) {
            $replyStmt = $pdo->prepare("DELETE dr FROM doctor_replies dr JOIN patient_messages pm ON pm.id = dr.message_id WHERE pm.patient_id IN ({$placeholders}) OR pm.phone = ?");
            $replyStmt->execute(array_merge($identifiers, [(string)$patient['phone']]));
        }
        if (patientAdminTableExists($pdo, 'message_image_uploads')) {
            if (!empty($messageIds)) {
                $messagePlaceholders = implode(',', array_fill(0, count($messageIds), '?'));
                $pdo->prepare("DELETE FROM message_image_uploads WHERE message_id IN ({$messagePlaceholders})")
                    ->execute($messageIds);
            }
            $pdo->prepare("DELETE FROM message_image_uploads WHERE uploader_type = 'patient' AND uploader_id IN ({$placeholders})")
                ->execute($identifiers);
        }
        if (patientAdminTableExists($pdo, 'patient_messages')) {
            $messageDelete = $pdo->prepare("DELETE FROM patient_messages WHERE patient_id IN ({$placeholders}) OR phone = ?");
            $messageDelete->execute(array_merge($identifiers, [(string)$patient['phone']]));
        }

        $patientTables = [
            'patient_dicom_images', 'bleeding_event_reports', 'bleeding_risk_analyses',
            'bleeding_reports', 'patient_activity', 'injection_records', 'risk_alerts',
            'adverse_event_reports', 'surgery_monitoring', 'target_joint_records',
            'marstacimab_records'
        ];
        foreach ($patientTables as $table) {
            if (!patientAdminTableExists($pdo, $table)) continue;
            $deleteStmt = $pdo->prepare("DELETE FROM `{$table}` WHERE patient_id IN ({$placeholders})");
            $deleteStmt->execute($identifiers);
        }

        if (patientAdminTableExists($pdo, 'login_logs')) {
            $pdo->prepare("DELETE FROM login_logs WHERE user_type = 'patient' AND user_id IN ({$placeholders})")
                ->execute($identifiers);
        }
        if (patientAdminTableExists($pdo, 'login_attempts')) {
            $pdo->prepare("DELETE FROM login_attempts WHERE identifier IN ({$placeholders})")
                ->execute($identifiers);
        }

        $deletePatient = $pdo->prepare('DELETE FROM patients WHERE id = ?');
        $deletePatient->execute([(string)$patient['id']]);
        if ($deletePatient->rowCount() !== 1) {
            throw new RuntimeException('患者主记录删除失败');
        }
        $pdo->commit();

        $deletedFiles = 0;
        foreach (array_unique(array_filter($filesToDelete)) as $file) {
            if (deletePatientOwnedFile($file)) $deletedFiles++;
        }
        foreach ($identifiers as $identifier) {
            deletePatientDicomDirectory($identifier);
        }

        jsonResponse(true, ['deleted_files' => $deletedFiles], '患者及关联医疗数据已删除');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('删除患者失败: ' . $e->getMessage());
        jsonResponse(false, null, '删除患者失败，请稍后重试');
    }
}

function patientAdminTableExists($pdo, $table) {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([(string)$table]);
    return (int)$stmt->fetchColumn() > 0;
}

function deletePatientOwnedFile($path) {
    $path = str_replace('\\', '/', (string)$path);
    $urlPath = parse_url($path, PHP_URL_PATH) ?: $path;
    $relative = ltrim($urlPath, '/');
    if (strpos($relative, 'uploads/messages/') !== 0
        && strpos($relative, 'uploads/dicom/') !== 0
        && strpos($relative, 'uploads/reports/') !== 0) {
        return false;
    }

    $workspace = realpath(__DIR__ . '/../..');
    $target = realpath(__DIR__ . '/../../' . $relative);
    if (!$workspace || !$target || strpos($target, $workspace . DIRECTORY_SEPARATOR) !== 0 || !is_file($target)) {
        return false;
    }
    return @unlink($target);
}

function deletePatientDicomDirectory($patientId) {
    $safeId = preg_match('/^[A-Za-z0-9_.-]+$/', (string)$patientId) ? (string)$patientId : sha1((string)$patientId);
    $base = realpath(__DIR__ . '/../../uploads/dicom');
    $directory = realpath(__DIR__ . '/../../uploads/dicom/patient_' . $safeId);
    if (!$base || !$directory || strpos($directory, $base . DIRECTORY_SEPARATOR) !== 0 || !is_dir($directory)) return;
    deletePatientDirectoryRecursive($directory, $base);
}

function deletePatientDirectoryRecursive($directory, $base) {
    $resolved = realpath($directory);
    if (!$resolved || strpos($resolved, $base . DIRECTORY_SEPARATOR) !== 0) return;
    foreach (new FilesystemIterator($resolved, FilesystemIterator::SKIP_DOTS) as $item) {
        if ($item->isDir() && !$item->isLink()) {
            deletePatientDirectoryRecursive($item->getPathname(), $base);
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($resolved);
}
