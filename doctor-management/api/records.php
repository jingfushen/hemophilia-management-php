<?php
// 注射记录相关 API 接口

require_once 'config.php';
require_once __DIR__ . '/../../api/includes/bleeding-risk-state.php';

function validateDoctorInjectionData($data, $requireAll = false) {
    if (!is_array($data)) {
        jsonResponse(false, null, '请求数据格式不正确');
    }

    $required = ['patient_id', 'injection_time', 'injection_dosage'];
    if ($requireAll) {
        foreach ($required as $field) {
            if (!array_key_exists($field, $data) || !is_scalar($data[$field]) || $data[$field] === '' || $data[$field] === null) {
                jsonResponse(false, null, $field . '不能为空');
            }
        }
    }

    foreach (['patient_id', 'injection_time', 'factor_type', 'injection_site', 'bleeding_site', 'bleeding_side', 'notes', 'recorded_by'] as $field) {
        if (array_key_exists($field, $data) && $data[$field] !== null && !is_scalar($data[$field])) {
            jsonResponse(false, null, $field . '格式不正确');
        }
    }

    if (array_key_exists('injection_time', $data)) {
        $time = trim((string)$data['injection_time']);
        $date = DateTime::createFromFormat('Y-m-d H:i:s', $time)
            ?: DateTime::createFromFormat('Y-m-d H:i', $time);
        if (!$date || $date->format(strlen($time) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s') !== $time
            || $date->getTimestamp() > time() + 300) {
            jsonResponse(false, null, '注射时间格式不正确或晚于当前时间5分钟');
        }
        $data['injection_time'] = $date->format('Y-m-d H:i:s');
    }

    if (array_key_exists('injection_dosage', $data)) {
        if (!is_scalar($data['injection_dosage']) || !is_numeric($data['injection_dosage'])) {
            jsonResponse(false, null, '注射剂量格式不正确');
        }
        $dose = floatval($data['injection_dosage']);
        if ($dose <= 0 || $dose > 100000) {
            jsonResponse(false, null, '注射剂量必须在0-100000 IU之间');
        }
        $data['injection_dosage'] = $dose;
    }

    if (array_key_exists('post_injection_activity', $data) && $data['post_injection_activity'] !== null && $data['post_injection_activity'] !== '') {
        if (!is_scalar($data['post_injection_activity']) || !is_numeric($data['post_injection_activity'])
            || floatval($data['post_injection_activity']) < 0 || floatval($data['post_injection_activity']) > 250) {
            jsonResponse(false, null, '注射后活性必须在0-250%之间');
        }
        $data['post_injection_activity'] = floatval($data['post_injection_activity']);
    }

    if (array_key_exists('factor_type', $data) && !in_array($data['factor_type'], ['VIII', 'VIII_RECOMB', 'IX', 'IX_RECOMB', 'VWF'], true)) {
        jsonResponse(false, null, '因子类型不正确');
    }
    if (array_key_exists('injection_site', $data) && !in_array($data['injection_site'], ['规律性替代治疗', '出血后治疗', '围手术期治疗'], true)) {
        jsonResponse(false, null, '注射部位不正确');
    }
    if (array_key_exists('bleeding_site', $data) && $data['bleeding_site'] !== null && $data['bleeding_site'] !== ''
        && !in_array($data['bleeding_site'], ['肩', '肘', '腕', '髋', '膝', '踝', '髂腰肌', '其他肌肉'], true)) {
        jsonResponse(false, null, '出血部位不正确');
    }
    if (array_key_exists('bleeding_side', $data) && $data['bleeding_side'] !== null && $data['bleeding_side'] !== ''
        && !in_array($data['bleeding_side'], ['左', '右'], true)) {
        jsonResponse(false, null, '出血侧别不正确');
    }

    return $data;
}

// 确保CORS头部已设置（在config.php中已处理）

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($method) {
    case 'GET':
        switch ($action) {
            case 'list':
                // 获取注射记录列表
                getRecordList();
                break;

            case 'patient':
                // 获取指定患者的注射记录
                $patientId = trim($_GET['patientId'] ?? '');
                getPatientRecords($patientId);
                break;

            case 'detail':
                // 获取记录详情
                $recordId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
                getRecordDetail($recordId);
                break;

            case 'stats':
                // 获取注射统计
                getRecordStats();
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);

        switch ($action) {
            case 'create':
                // 创建注射记录
                createRecord($data);
                break;

            case 'update':
                // 更新注射记录
                $recordId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
                updateRecord($recordId, $data);
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'DELETE':
        // 删除注射记录
        $recordId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        deleteRecord($recordId);
        break;

    default:
        jsonResponse(false, null, '不支持的请求方法');
}

// 获取注射记录列表
function getRecordList() {
    $pdo = getDBConnection();

    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $pageSize = isset($_GET['pageSize']) ? (int)$_GET['pageSize'] : 20;
    if ($pageSize < 1 || $pageSize > 1000) {
        $pageSize = 20;
    }
    $allRows = in_array(strtolower((string)($_GET['all'] ?? '')), ['1', 'true', 'yes'], true);
    $offset = ($page - 1) * $pageSize;

    $patientName = isset($_GET['patientName']) ? $_GET['patientName'] : '';
    $factorType = isset($_GET['factorType']) ? $_GET['factorType'] : '';
    $dateFrom = isset($_GET['dateFrom']) ? $_GET['dateFrom'] : '';
    $dateTo = isset($_GET['dateTo']) ? $_GET['dateTo'] : '';

    try {
        $whereClause = "WHERE 1=1";
        $params = [];

        if ($patientName) {
            $whereClause .= " AND p.name LIKE ?";
            $params[] = "%$patientName%";
        }

        if ($factorType) {
            $whereClause .= " AND ir.factor_type = ?";
            $params[] = $factorType;
        }

        if ($dateFrom) {
            $whereClause .= " AND ir.injection_time >= ?";
            $params[] = $dateFrom . ' 00:00:00';
        }

        if ($dateTo) {
            $whereClause .= " AND ir.injection_time <= ?";
            $params[] = $dateTo . ' 23:59:59';
        }

        // 获取总数
        $countSql = "SELECT COUNT(*) as total FROM injection_records ir JOIN patients p ON ir.patient_id = p.id $whereClause";
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($params);
        $total = $countStmt->fetch()['total'];

        // 默认分页；医生工作台可通过 all=1 明确获取全量数据
        $dataSql = "SELECT ir.id, ir.patient_id, p.name as patient_name, ir.injection_time, ir.injection_dosage, ir.factor_type, ir.post_injection_activity, ir.injection_site, ir.bleeding_site, ir.bleeding_side, ir.notes, ir.recorded_by, ir.created_at FROM injection_records ir JOIN patients p ON ir.patient_id = p.id $whereClause ORDER BY ir.injection_time DESC";
        if (!$allRows) {
            $dataSql .= " LIMIT ? OFFSET ?";
        }

        $stmt = $pdo->prepare($dataSql);
        $bindIndex = 1;
        foreach ($params as $param) {
            $stmt->bindValue($bindIndex++, $param);
        }
        if (!$allRows) {
            $stmt->bindValue($bindIndex++, $pageSize, PDO::PARAM_INT);
            $stmt->bindValue($bindIndex++, $offset, PDO::PARAM_INT);
        }
        $stmt->execute();
        $records = $stmt->fetchAll();

        jsonResponse(true, [
            'list' => $records,
            'total' => $total,
            'page' => $page,
            'pageSize' => $allRows ? (int)$total : $pageSize,
            'all' => $allRows
        ]);
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取注射记录失败: ' . $e->getMessage());
    }
}

// 获取指定患者的注射记录
function getPatientRecords($patientId) {
    if (!$patientId) {
        jsonResponse(false, null, '患者ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $stmt = $pdo->prepare("SELECT ir.*, p.name as patient_name FROM injection_records ir JOIN patients p ON ir.patient_id = p.id WHERE ir.patient_id = ? ORDER BY ir.injection_time DESC");
        $stmt->execute([$patientId]);
        $records = $stmt->fetchAll();

        jsonResponse(true, $records);
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取患者注射记录失败: ' . $e->getMessage());
    }
}

// 获取记录详情
function getRecordDetail($recordId) {
    if (!$recordId) {
        jsonResponse(false, null, '记录ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $stmt = $pdo->prepare("SELECT ir.*, p.name as patient_name FROM injection_records ir JOIN patients p ON ir.patient_id = p.id WHERE ir.id = ?");
        $stmt->execute([$recordId]);
        $record = $stmt->fetch();

        if ($record) {
            jsonResponse(true, $record);
        } else {
            jsonResponse(false, null, '记录不存在');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取记录详情失败: ' . $e->getMessage());
    }
}

// 获取注射统计
function getRecordStats() {
    $pdo = getDBConnection();

    try {
        // 总注射记录数
        $totalStmt = $pdo->query("SELECT COUNT(*) as count FROM injection_records");
        $totalRecords = $totalStmt->fetch()['count'];

        // 今日注射数
        $today = date('Y-m-d');
        $todayStmt = $pdo->prepare("SELECT COUNT(*) as count FROM injection_records WHERE DATE(injection_time) = ?");
        $todayStmt->execute([$today]);
        $todayRecords = $todayStmt->fetch()['count'];

        // 各因子类型统计
        $typeStmt = $pdo->query("SELECT factor_type, COUNT(*) as count FROM injection_records GROUP BY factor_type");
        $typeStats = $typeStmt->fetchAll();

        // 最近7天注射数
        $weekStmt = $pdo->query("SELECT DATE(injection_time) as date, COUNT(*) as count FROM injection_records WHERE injection_time >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY DATE(injection_time) ORDER BY date DESC");
        $weekStats = $weekStmt->fetchAll();

        jsonResponse(true, [
            'totalRecords' => $totalRecords,
            'todayRecords' => $todayRecords,
            'typeStats' => $typeStats,
            'weekStats' => $weekStats
        ]);
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取统计数据失败: ' . $e->getMessage());
    }
}

// 创建注射记录
function createRecord($data) {
    $data = validateDoctorInjectionData($data, true);

    $pdo = getDBConnection();

    try {
        $patientStmt = $pdo->prepare('SELECT id FROM patients WHERE id = ? LIMIT 1');
        $patientStmt->execute([$data['patient_id']]);
        if (!$patientStmt->fetchColumn()) {
            jsonResponse(false, null, '患者不存在');
        }
        $bleedingSite = !empty($data['bleeding_site']) ? $data['bleeding_site'] : null;
        $bleedingSide = !empty($data['bleeding_side']) ? $data['bleeding_side'] : null;
        $injectionSite = $data['injection_site'] ?? '规律性替代治疗';
        $postActivity = $data['post_injection_activity'] ?? null;
        $dosage = floatval($data['injection_dosage'] ?? 0);

        $stmt = $pdo->prepare("INSERT INTO injection_records (patient_id, injection_time, injection_dosage, factor_type, post_injection_activity, injection_site, bleeding_site, bleeding_side, notes, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        $result = $stmt->execute([
            $data['patient_id'],
            $data['injection_time'],
            $dosage,
            $data['factor_type'] ?? 'VIII',
            $postActivity,
            $injectionSite,
            $bleedingSite,
            $bleedingSide,
            $data['notes'] ?? '',
            $data['recorded_by'] ?? null
        ]);

        if ($result) {
            $recordId = $pdo->lastInsertId();

            // 如果是出血后治疗，创建风险预警
            if ($injectionSite === '出血后治疗' || !empty($bleedingSite)) {
                try {
                    createBleedingRiskAlert($pdo, $data['patient_id'], $recordId, $injectionSite, $bleedingSide, $bleedingSite, $dosage, $postActivity, $data['notes'] ?? null);
                } catch (Exception $e) {
                    error_log('records.php createBleedingRiskAlert failed: ' . $e->getMessage());
                }
            }

            syncBleedingSourceAlert($pdo, $data['patient_id'], $recordId);
            rebuildBleedingDerivedState($pdo, $data['patient_id']);

            jsonResponse(true, ['id' => $recordId], '注射记录创建成功');
        } else {
            jsonResponse(false, null, '注射记录创建失败');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '创建注射记录失败: ' . $e->getMessage());
    }
}

/**
 * 创建出血治疗风险预警（供 createRecord 和 updateRecord 复用）
 */
function createBleedingRiskAlert($db, $patientId, $recordId, $injectionSite, $bleedingSide, $bleedingSite, $dosage, $postActivity, $notes) {
    // 确保表存在
    $db->exec("CREATE TABLE IF NOT EXISTS risk_alerts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id VARCHAR(11) NOT NULL,
        doctor_id VARCHAR(11) DEFAULT NULL,
        risk_type VARCHAR(64) NOT NULL,
        risk_level VARCHAR(16) NOT NULL DEFAULT 'medium',
        title VARCHAR(255) NOT NULL,
        content TEXT NOT NULL,
        html_link VARCHAR(500) DEFAULT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'open',
        source VARCHAR(32) NOT NULL DEFAULT 'manual',
        source_record_id INT DEFAULT NULL,
        closed_at TIMESTAMP NULL DEFAULT NULL,
        closed_by VARCHAR(11) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_patient (patient_id),
        KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $siteDisplay = ($bleedingSide ? $bleedingSide : '') . ($bleedingSite ?: '未记录部位');
    $alertTitle = ($injectionSite === '出血后治疗')
        ? '出血后治疗记录 - ' . $siteDisplay
        : '出血相关记录 - ' . $siteDisplay;
    $alertContent = '患者' . $siteDisplay . '出血后治疗，注射剂量：' . $dosage . ' IU';
    if ($postActivity !== null) $alertContent .= '，注射后活性：' . $postActivity . '%';
    $alertContent .= '。';
    if ($notes) $alertContent .= ' 备注：' . $notes;

    $db->prepare("INSERT INTO risk_alerts (patient_id, risk_type, risk_level, title, content, status, source, source_record_id) VALUES (?, ?, 'medium', ?, ?, 'open', 'auto_bleeding', ?)")
        ->execute([
            $patientId,
            ($injectionSite === '出血后治疗') ? 'bleeding_treatment' : 'bleeding_event',
            $alertTitle,
            $alertContent,
            $recordId
        ]);
}

// 更新注射记录
function updateRecord($recordId, $data) {
    if (!$recordId) {
        jsonResponse(false, null, '记录ID不能为空');
    }

    $data = validateDoctorInjectionData($data, false);
    $pdo = getDBConnection();

    try {
        // 先获取原记录，检查是否存在并获取原始 injection_site
        $checkStmt = $pdo->prepare("SELECT injection_site, patient_id FROM injection_records WHERE id = ?");
        $checkStmt->execute([$recordId]);
        $existing = $checkStmt->fetch();
        if (!$existing) {
            jsonResponse(false, null, '记录不存在');
        }

        $fields = [];
        $params = [];

        $allowedFields = ['injection_time', 'injection_dosage', 'factor_type', 'post_injection_activity', 'injection_site', 'bleeding_site', 'bleeding_side', 'notes', 'recorded_by'];

        foreach ($allowedFields as $field) {
            if (isset($data[$field])) {
                $fields[] = "$field = ?";
                $params[] = $data[$field];
            }
        }

        if (empty($fields)) {
            jsonResponse(false, null, '没有要更新的字段');
        }

        $params[] = $recordId;
        $sql = "UPDATE injection_records SET " . implode(', ', $fields) . " WHERE id = ?";

        $stmt = $pdo->prepare($sql);
        $result = $stmt->execute($params);

        if ($result) {
            // 如果从非出血改为出血后治疗，创建风险预警
            $newInjectionSite = $data['injection_site'] ?? null;
            $wasBleeding = ($existing['injection_site'] === '出血后治疗');
            $isBleeding = ($newInjectionSite === '出血后治疗');
            $hasBleedingSite = !empty($data['bleeding_site']);

            if (!$wasBleeding && ($isBleeding || $hasBleedingSite)) {
                try {
                    createBleedingRiskAlert(
                        $pdo,
                        $data['patient_id'] ?? '',
                        $recordId,
                        $newInjectionSite ?? $existing['injection_site'],
                        $data['bleeding_side'] ?? null,
                        $data['bleeding_site'] ?? null,
                        floatval($data['injection_dosage'] ?? 0),
                        $data['post_injection_activity'] ?? null,
                        $data['notes'] ?? null
                    );
                } catch (Exception $e) {
                    error_log('records.php updateRecord createBleedingRiskAlert failed: ' . $e->getMessage());
                }
            }
            // 如果从出血后治疗改为非出血，删除关联预警
            if ($wasBleeding && !$isBleeding && !$hasBleedingSite) {
                try {
                    $pdo->prepare("DELETE FROM risk_alerts WHERE source_record_id = ? AND source IN ('auto_bleeding', 'bleeding_auto_analysis')")
                        ->execute([$recordId]);
                } catch (Exception $e) {
                    error_log('级联删除 risk_alerts 失败: ' . $e->getMessage());
                }
            }

            syncBleedingSourceAlert($pdo, $existing['patient_id'], $recordId);
            rebuildBleedingDerivedState($pdo, $existing['patient_id']);

            jsonResponse(true, null, '注射记录更新成功');
        } else {
            jsonResponse(false, null, '注射记录更新失败');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '更新注射记录失败: ' . $e->getMessage());
    }
}

// 删除注射记录
function deleteRecord($recordId) {
    if (!$recordId) {
        jsonResponse(false, null, '记录ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $ownerStmt = $pdo->prepare("SELECT patient_id FROM injection_records WHERE id = ? LIMIT 1");
        $ownerStmt->execute([$recordId]);
        $ownerPatientId = $ownerStmt->fetchColumn();
        if ($ownerPatientId === false) {
            jsonResponse(false, null, '记录不存在');
        }

        try {
            $pdo->prepare("DELETE FROM risk_alerts WHERE source_record_id = ? AND source IN ('auto_bleeding', 'bleeding_auto_analysis')")
                ->execute([$recordId]);
        } catch (Exception $e) {
            error_log('records.php delete risk alert cleanup failed: ' . $e->getMessage());
        }
        try {
            $pdo->prepare("DELETE FROM bleeding_event_reports WHERE injection_record_id = ?")
                ->execute([$recordId]);
        } catch (Exception $e) {
            error_log('records.php delete bleeding report cleanup failed: ' . $e->getMessage());
        }

        $stmt = $pdo->prepare("DELETE FROM injection_records WHERE id = ?");
        $result = $stmt->execute([$recordId]);

        if ($result && $stmt->rowCount() > 0) {
            rebuildBleedingDerivedState($pdo, $ownerPatientId);
            jsonResponse(true, null, '注射记录删除成功');
        } else {
            jsonResponse(false, null, '注射记录删除失败');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '删除注射记录失败: ' . $e->getMessage());
    }
}
