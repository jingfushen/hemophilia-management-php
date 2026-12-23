<?php
/**
 * 风险监测 API（共用版本，供患者端和医生端调用）
 * 使用 api/includes/config.php（jsonResponse 签名为 $success, $message, $data）
 * 通过 _riskResp 适配器统一参数顺序为本文件内的 ($success, $data, $message)
 */
require_once __DIR__ . '/includes/config.php';

// 防止 WebView/代理缓存导致删除或更新后读取到旧手术记录
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

function _riskResp($success, $data = null, $message = '') {
    jsonResponse($success, $message, $data);
}

function validateRiskLevel($level) {
    $level = strtolower(trim($level));
    return in_array($level, ['low','medium','high','critical']) ? $level : 'medium';
}

function validateRiskType($type) {
    $valid = ['bleeding_event','bleeding_treatment','surgery_risk_monitor','adverse_event',
              'emergency_event','target_joint_risk','suspected_inhibitor_risk','frequency_eval','manual'];
    return in_array($type, $valid) ? $type : 'bleeding_event';
}

function riskCurrentLoginType() {
    $auth = getCurrentAuthContext();
    return $auth['login_type'] ?? '';
}

function riskRequireDoctorAccess() {
    if (!in_array(riskCurrentLoginType(), ['doctor', 'admin'], true)) {
        http_response_code(403);
        _riskResp(false, null, '仅医生或管理员可执行该操作');
    }
}

function riskResolveDoctorId($provided = null) {
    $auth = getCurrentAuthContext();
    $loginType = $auth['login_type'] ?? '';
    $sessionId = trim((string)($auth['user_id'] ?? ''));
    $provided = trim((string)($provided ?? ''));
    if ($loginType === 'doctor') {
        if ($provided !== '' && $provided !== $sessionId) {
            http_response_code(403);
            _riskResp(false, null, '无权以其他医生身份执行该操作');
        }
        return $sessionId !== '' ? $sessionId : null;
    }
    return $provided !== '' ? $provided : null;
}

function riskResolveActorId($provided = null) {
    $auth = getCurrentAuthContext();
    $loginType = $auth['login_type'] ?? '';
    $sessionId = trim((string)($auth['user_id'] ?? ''));
    $provided = trim((string)($provided ?? ''));
    if ($loginType === 'doctor') {
        if ($provided !== '' && $provided !== $sessionId) {
            http_response_code(403);
            _riskResp(false, null, '无权以其他医生身份执行该操作');
        }
        return $sessionId !== '' ? $sessionId : null;
    }
    return $provided !== '' ? $provided : ($sessionId !== '' ? $sessionId : null);
}

function riskAssertPatientAccess($db, $patientId) {
    assertPatientResourceAccess($db, $patientId);
}

function riskAppendPatientFilter(&$sql, &$params, $db, $columnExpr, $requestedPatientId) {
    $requestedPatientId = trim((string)$requestedPatientId);
    if (riskCurrentLoginType() === 'patient') {
        if ($requestedPatientId !== '') {
            riskAssertPatientAccess($db, $requestedPatientId);
            $sql .= " AND {$columnExpr} = ?";
            $params[] = $requestedPatientId;
            return;
        }

        $candidates = getPatientAuthCandidates($db);
        if (empty($candidates)) {
            http_response_code(403);
            _riskResp(false, null, '无权访问患者数据');
        }

        $placeholders = implode(',', array_fill(0, count($candidates), '?'));
        $sql .= " AND {$columnExpr} IN ({$placeholders})";
        foreach ($candidates as $candidate) {
            $params[] = $candidate;
        }
        return;
    }

    if ($requestedPatientId !== '') {
        $sql .= " AND {$columnExpr} = ?";
        $params[] = $requestedPatientId;
    }
}

function riskWantsAllRows() {
    return in_array(strtolower((string)($_GET['all'] ?? '')), ['1', 'true', 'yes'], true);
}

function riskNormalizedLimit($default, $max = 1000) {
    $limit = (int)($_GET['limit'] ?? $default);
    if ($limit < 1 || $limit > $max) {
        return $default;
    }
    return $limit;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

$doctorOnlyActions = [
    'run_automation',
    'dashboard_stats',
    'create_alert',
    'generate_bleeding_report',
    'auto_detect_bleeding',
    'evaluate_bleeding_frequency',
    'generate_message_link',
    'close_alert',
    'close_alerts_batch',
    'close_surgery_monitoring',
    'auto_close_expired_surgery',
    'analyze_bleeding_treatment',
];
if (in_array($action, $doctorOnlyActions, true)) {
    riskRequireDoctorAccess();
}

try {
    ensureRiskTables();
} catch (Exception $e) {
    error_log('ensureRiskTables 初始化失败: ' . $e->getMessage());
}

if ($method === 'GET') {
    switch ($action) {
        case 'list_alerts':
            listRiskAlerts();
            break;
        case 'list_surgery':
        case 'get_patient_surgery':
            listSurgeryMonitoring();
            break;
        case 'list_target_joint':
            listTargetJointRecords();
            break;
        case 'run_automation':
            runRiskAutomation([]);
            break;
        case 'dashboard_stats':
            getRiskDashboardStats();
            break;
        default:
            _riskResp(false, null, '未知操作');
    }
} elseif ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    switch ($action) {
        case 'create_alert':
            createRiskAlert($data);
            break;
        case 'generate_bleeding_report':
            generateBleedingReport($data);
            break;
        case 'auto_detect_bleeding':
            autoDetectBleedingEvents($data);
            break;
        case 'create_surgery_case':
            createSurgeryCase($data);
            break;
        case 'report_adverse_event':
            reportAdverseEvent($data);
            break;
        case 'evaluate_bleeding_frequency':
            evaluateBleedingFrequency($data);
            break;
        case 'submit_target_joint':
            submitTargetJoint($data);
            break;
        case 'delete_target_joint':
            deleteTargetJoint($data);
            break;
        case 'generate_message_link':
            generateProactiveMessageLink($data);
            break;
        case 'run_automation':
            runRiskAutomation($data);
            break;
        case 'close_alert':
            closeAlert($data);
            break;
        case 'close_alerts_batch':
            closeAlertsBatch($data);
            break;
        case 'delete_surgery_case':
            deleteSurgeryCase($data);
            break;
        case 'update_surgery_case':
            updateSurgeryCase($data);
            break;
        case 'close_surgery_monitoring':
            closeSurgeryMonitoring($data);
            break;
        case 'auto_close_expired_surgery':
            autoCloseExpiredSurgery($data);
            break;
        case 'analyze_bleeding_treatment':
            analyzeBleedingTreatment($data);
            break;
        default:
            _riskResp(false, null, '未知操作');
    }
} else {
    _riskResp(false, null, '不支持的请求方法');
}

// ============================================================
// 数据库表初始化
// ============================================================
function ensureRiskTables() {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $db = getDBConnection();
    $db->exec("
        CREATE TABLE IF NOT EXISTS risk_alerts (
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
            KEY idx_status (status),
            KEY idx_type (risk_type),
            KEY idx_level (risk_level),
            KEY idx_source (source, source_record_id),
            KEY idx_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 兼容旧表
    try {
        if (!hasColumn($db, 'risk_alerts', 'closed_at')) {
            $db->exec("ALTER TABLE risk_alerts ADD COLUMN closed_at TIMESTAMP NULL DEFAULT NULL AFTER source_record_id");
        }
        if (!hasColumn($db, 'risk_alerts', 'closed_by')) {
            $db->exec("ALTER TABLE risk_alerts ADD COLUMN closed_by VARCHAR(11) DEFAULT NULL AFTER closed_at");
        }
    } catch (Exception $e) {
        error_log("risk_alerts 字段迁移: " . $e->getMessage());
    }

    // patient_id INT → VARCHAR(11) 迁移（手机号作为主键）
    try {
        $col = $db->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='risk_alerts' AND COLUMN_NAME='patient_id'")->fetchColumn();
        if ($col && strtolower($col) !== 'varchar') {
            $db->exec("ALTER TABLE risk_alerts MODIFY COLUMN patient_id VARCHAR(11) NOT NULL");
        }
    } catch (Exception $e) {
        error_log("risk_alerts patient_id 迁移: " . $e->getMessage());
    }

    // doctor_id INT → VARCHAR(11) 迁移
    try {
        $col = $db->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='risk_alerts' AND COLUMN_NAME='doctor_id'")->fetchColumn();
        if ($col && strtolower($col) !== 'varchar') {
            $db->exec("ALTER TABLE risk_alerts MODIFY COLUMN doctor_id VARCHAR(11) DEFAULT NULL");
        }
    } catch (Exception $e) {}

    // closed_by INT → VARCHAR(11) 迁移
    try {
        $col = $db->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='risk_alerts' AND COLUMN_NAME='closed_by'")->fetchColumn();
        if ($col && strtolower($col) !== 'varchar') {
            $db->exec("ALTER TABLE risk_alerts MODIFY COLUMN closed_by VARCHAR(11) DEFAULT NULL");
        }
    } catch (Exception $e) {}

    // collation 兼容修复
    try {
        $coll = $db->query("SELECT TABLE_COLLATION FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='risk_alerts'")->fetchColumn();
        if ($coll && strpos($coll, 'general_ci') !== false) {
            $db->exec("ALTER TABLE risk_alerts CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }
    } catch (Exception $e) {}

    $db->exec("
        CREATE TABLE IF NOT EXISTS surgery_monitoring (
            id INT AUTO_INCREMENT PRIMARY KEY,
            patient_id VARCHAR(11) NOT NULL,
            surgery_date DATETIME DEFAULT NULL,
            hospital_name VARCHAR(255) DEFAULT NULL,
            surgeon_name VARCHAR(100) DEFAULT NULL,
            surgery_name VARCHAR(255) DEFAULT NULL,
            post_op_feeling TEXT DEFAULT NULL,
            pain_level VARCHAR(16) DEFAULT NULL,
            surgery_history_html_link VARCHAR(500) DEFAULT NULL,
            high_risk_until DATETIME DEFAULT NULL,
            is_high_risk TINYINT(1) NOT NULL DEFAULT 1,
            monitor_status VARCHAR(16) NOT NULL DEFAULT 'active',
            source_type VARCHAR(32) NOT NULL DEFAULT 'manual',
            diagnosis TEXT DEFAULT NULL,
            anesthesia_method VARCHAR(100) DEFAULT NULL,
            factor_type VARCHAR(50) DEFAULT NULL,
            factor_dosage VARCHAR(100) DEFAULT NULL,
            factor_replacement TEXT DEFAULT NULL,
            surgery_findings TEXT DEFAULT NULL,
            post_op_plan TEXT DEFAULT NULL,
            ai_confidence INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_patient (patient_id),
            KEY idx_high_risk (is_high_risk, high_risk_until)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    try {
        $newCols = ['diagnosis TEXT DEFAULT NULL','anesthesia_method VARCHAR(100) DEFAULT NULL','factor_type VARCHAR(50) DEFAULT NULL','factor_dosage VARCHAR(100) DEFAULT NULL','factor_replacement TEXT DEFAULT NULL','surgery_findings TEXT DEFAULT NULL','post_op_plan TEXT DEFAULT NULL','ai_confidence INT DEFAULT NULL'];
        foreach ($newCols as $colDef) {
            $colName = explode(' ', $colDef)[0];
            try {
                if (!hasColumn($db, 'surgery_monitoring', $colName)) {
                    $db->exec("ALTER TABLE surgery_monitoring ADD COLUMN $colDef");
                }
            } catch (Exception $e) {}
        }
    } catch (Exception $e) {}

    $db->exec("
        CREATE TABLE IF NOT EXISTS adverse_event_reports (
            id INT AUTO_INCREMENT PRIMARY KEY,
            patient_id VARCHAR(11) NOT NULL,
            surgery_monitoring_id INT DEFAULT NULL,
            content TEXT NOT NULL,
            severity VARCHAR(16) NOT NULL DEFAULT 'medium',
            need_doctor_intervention TINYINT(1) NOT NULL DEFAULT 0,
            source_type VARCHAR(32) NOT NULL DEFAULT 'manual',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_patient (patient_id),
            KEY idx_severity (severity)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS target_joint_records (
            id INT AUTO_INCREMENT PRIMARY KEY,
            patient_id VARCHAR(11) NOT NULL,
            site_name VARCHAR(100) NOT NULL,
            bleeding_count_6m INT NOT NULL DEFAULT 0,
            is_pseudotumor TINYINT(1) NOT NULL DEFAULT 0,
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_patient (patient_id),
            KEY idx_bleeding_count (bleeding_count_6m)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // target_joint_records patient_id INT → VARCHAR(11)
    try {
        $col = $db->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='target_joint_records' AND COLUMN_NAME='patient_id'")->fetchColumn();
        if ($col && strtolower($col) !== 'varchar') {
            $db->exec("ALTER TABLE target_joint_records MODIFY COLUMN patient_id VARCHAR(11) NOT NULL");
        }
    } catch (Exception $e) {}

    // surgery_monitoring patient_id INT → VARCHAR(11)
    try {
        $col = $db->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='surgery_monitoring' AND COLUMN_NAME='patient_id'")->fetchColumn();
        if ($col && strtolower($col) !== 'varchar') {
            $db->exec("ALTER TABLE surgery_monitoring MODIFY COLUMN patient_id VARCHAR(11) NOT NULL");
        }
    } catch (Exception $e) {}

    // adverse_event_reports patient_id INT → VARCHAR(11)
    try {
        $col = $db->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='adverse_event_reports' AND COLUMN_NAME='patient_id'")->fetchColumn();
        if ($col && strtolower($col) !== 'varchar') {
            $db->exec("ALTER TABLE adverse_event_reports MODIFY COLUMN patient_id VARCHAR(11) NOT NULL");
        }
    } catch (Exception $e) {}
}

// ============================================================
// 创建风险预警
// ============================================================
function createRiskAlert($data) {
    $patientId = trim($data['patient_id'] ?? '');
    $doctorId  = riskResolveDoctorId($data['doctor_id'] ?? null);
    $riskType  = validateRiskType(trim($data['risk_type'] ?? ''));
    $riskLevel = validateRiskLevel($data['risk_level'] ?? 'medium');
    $title     = trim($data['title'] ?? '');
    $content   = trim($data['content'] ?? '');
    $htmlLink  = trim($data['html_link'] ?? '');

    if (empty($patientId) || $riskType === '' || $title === '' || $content === '') {
        _riskResp(false, null, '参数不完整');
    }

    $db = getDBConnection();
    riskAssertPatientAccess($db, $patientId);

    $stmt = $db->prepare("
        INSERT INTO risk_alerts
        (patient_id, doctor_id, risk_type, risk_level, title, content, html_link, status, source)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'open', 'manual')
    ");
    $stmt->execute([$patientId, $doctorId, $riskType, $riskLevel, $title, $content, $htmlLink ?: null]);
    _riskResp(true, ['id' => intval($db->lastInsertId())], '创建成功');
}

// ============================================================
// 生成出血事件报告
// ============================================================
function generateBleedingReport($data) {
    $patientId    = trim($data['patient_id'] ?? '');
    $bleedingSite = trim($data['bleeding_site'] ?? '');
    $bleedingTime = trim($data['bleeding_time'] ?? '');
    $doctorId     = riskResolveDoctorId($data['doctor_id'] ?? null);
    $riskType     = validateRiskType(trim($data['risk_type'] ?? 'bleeding_event'));
    $riskLevel    = validateRiskLevel($data['risk_level'] ?? 'high');

    if (empty($patientId) || $bleedingSite === '' || $bleedingTime === '') {
        _riskResp(false, null, 'patient_id、bleeding_site、bleeding_time 必填');
    }

    $db = getDBConnection();
    riskAssertPatientAccess($db, $patientId);

    $patient = getPatientById($db, $patientId);
    if (!$patient) {
        _riskResp(false, null, '患者不存在');
    }

    $records = getThreeDayInjectionRecords($db, $patientId, $bleedingTime);
    $htmlLink = writeBleedingReportHtml([
        'patient' => $patient, 'bleeding_site' => $bleedingSite,
        'bleeding_time' => $bleedingTime, 'records' => $records
    ]);

    $title = '出血事件风险提示';
    $content = "出血部位：{$bleedingSite}；出血时间：{$bleedingTime}。已生成近三日注射记录报告。";
    $db->prepare("
        INSERT INTO risk_alerts
        (patient_id, doctor_id, risk_type, risk_level, title, content, html_link, status, source)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'open', 'report')
    ")->execute([$patientId, $doctorId, $riskType, $riskLevel, $title, $content, $htmlLink]);

    _riskResp(true, [
        'alert_id' => intval($db->lastInsertId()), 'html_link' => $htmlLink,
        'records_count' => count($records)
    ], '报告已生成');
}

// ============================================================
// 自动检测出血事件
// ============================================================
function autoDetectBleedingEvents($data) {
    $doctorId = riskResolveDoctorId($data['doctor_id'] ?? null);
    $days = intval($data['days'] ?? 30);
    if ($days < 1 || $days > 365) $days = 30;
    $db = getDBConnection();
    $result = autoDetectBleedingEventsInternal($db, $doctorId, $days);
    _riskResp(true, $result, '自动检测完成');
}

function autoDetectBleedingEventsInternal($db, $doctorId, $days) {
    $hasBleedingSite = hasColumn($db, 'injection_records', 'bleeding_site');
    $sql = "
        SELECT id, patient_id, injection_time, notes, injection_site, post_injection_activity, injection_dosage, factor_type
        " . ($hasBleedingSite ? ", bleeding_site, bleeding_side " : ", NULL AS bleeding_site, NULL AS bleeding_side ") . "
        FROM injection_records
        WHERE injection_time >= DATE_SUB(NOW(), INTERVAL ? DAY)
          AND (" . ($hasBleedingSite ? "(bleeding_site IS NOT NULL AND bleeding_site <> '') OR " : "") . "notes LIKE '%出血%')
        ORDER BY injection_time DESC LIMIT 200
    ";
    $stmt = $db->prepare($sql);
    $stmt->bindValue(1, $days, PDO::PARAM_INT);
    $stmt->execute();
    $events = $stmt->fetchAll();

    if (empty($events)) return ['detected' => 0, 'created' => 0];

    // 批量查重 + 修正旧版错误分类
    $ids = array_column($events, 'id');
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $exStmt = $db->prepare("SELECT id, source_record_id, risk_type FROM risk_alerts WHERE source='auto_bleeding' AND source_record_id IN ($ph)");
    $exStmt->execute($ids);
    $existingRows = $exStmt->fetchAll(PDO::FETCH_ASSOC);
    $existingSet = [];
    $fixRows = [];
    foreach ($existingRows as $row) {
        $existingSet[intval($row['source_record_id'])] = true;
        $fixRows[] = $row;
    }
    $fixIds = [];
    $treatmentIds = [];
    foreach ($events as $ev) {
        if (($ev['injection_site'] ?? '') === '出血后治疗') $treatmentIds[intval($ev['id'])] = true;
    }
    foreach ($fixRows as $row) {
        $srcId = intval($row['source_record_id']);
        if (isset($treatmentIds[$srcId]) && ($row['risk_type'] ?? '') === 'bleeding_event') {
            $fixIds[] = intval($row['id']);
            unset($existingSet[$srcId]);
        }
    }
    if (!empty($fixIds)) {
        $delPh = implode(',', array_fill(0, count($fixIds), '?'));
        $db->prepare("DELETE FROM risk_alerts WHERE id IN ($delPh)")->execute($fixIds);
    }

    // 批量获取患者
    $pids = array_unique(array_map('strval', array_column($events, 'patient_id')));
    $patientMap = [];
    if (!empty($pids)) {
        $pph = implode(',', array_fill(0, count($pids), '?'));
        $ps = $db->prepare("SELECT id,name,phone,hemophilia_type,inhibitor FROM patients WHERE id IN ($pph)");
        $ps->execute(array_values($pids));
        foreach ($ps->fetchAll() as $p) $patientMap[strval($p['id'])] = $p;
    }

    $created = 0;
    $ins = $db->prepare("
        INSERT INTO risk_alerts
        (patient_id,doctor_id,risk_type,risk_level,title,content,html_link,status,source,source_record_id)
        VALUES (?,?, ?,?, ?,?, ?,'open','auto_bleeding',?)
    ");

    foreach ($events as $ev) {
        if (isset($existingSet[strval($ev['id'])])) continue;

        $isBleedingTreatment = ($ev['injection_site'] === '出血后治疗');
        $site = trim($ev['bleeding_site'] ?? '');
        $side = trim($ev['bleeding_side'] ?? '');
        if ($site === '') $site = '未标注（来源备注识别）';
        $siteDisplay = $side ? ($side . $site) : $site;

        $riskLevel  = $isBleedingTreatment ? 'low' : 'high';
        $riskType   = $isBleedingTreatment ? 'bleeding_treatment' : 'bleeding_event';
        $postActivity = $ev['post_injection_activity'] ?? null;
        $dosage     = $ev['injection_dosage'] ?? null;
        $factorType = $ev['factor_type'] ?? null;

        $patient = $patientMap[strval($ev['patient_id'])] ?? ['id'=>$ev['patient_id'],'name'=>'未知','phone'=>'','hemophilia_type'=>'','inhibitor'=>0];
        $records = getThreeDayInjectionRecords($db, strval($ev['patient_id']), $ev['injection_time']);

        // 靶关节匹配
        $targetJoints = getPatientTargetJoints($db, strval($ev['patient_id']));
        $isTargetJoint = false;
        if ($site) {
            foreach ($targetJoints as $tj) {
                $tjSite = $tj['site_name'];
                if ($siteDisplay === $tjSite || $site === $tjSite || $side . $site === $tjSite) { $isTargetJoint = true; break; }
                if (strpos($tjSite, $site) !== false || strpos($tjSite, $side) !== false) { $isTargetJoint = true; break; }
            }
        }

        $reportLink = writeBleedingTreatmentReportHtml([
            'patient' => $patient, 'bleeding_site' => $siteDisplay, 'bleeding_time' => $ev['injection_time'],
            'records' => $records, 'post_activity' => $postActivity, 'dosage' => $dosage,
            'factor_type' => $factorType, 'is_target_joint' => $isTargetJoint, 'target_joints' => $targetJoints,
            'is_bleeding_treatment' => $isBleedingTreatment, 'record_id' => intval($ev['id']),
            'patient_id' => strval($ev['patient_id'])
        ]);

        if ($isBleedingTreatment) {
            $title = '出血后治疗记录';
            $content = "患者记录出血后治疗（部位：{$siteDisplay}，时间：{$ev['injection_time']}";
            if ($postActivity) $content .= "，注射后活性：{$postActivity}%";
            if ($isTargetJoint) $content .= "，该部位为已登记靶关节";
            $content .= "）。";
        } else {
            $title = '自动检测到出血事件';
            $content = "系统自动检测到疑似出血事件（部位：{$siteDisplay}，时间：{$ev['injection_time']}），请医生评估。";
        }

        $ins->execute([strval($ev['patient_id']), $doctorId, $riskType, $riskLevel, $title, $content, $reportLink, intval($ev['id'])]);
        $created++;
    }
    return ['detected' => count($events), 'created' => $created];
}

// ============================================================
// 创建手术监测病例
// ============================================================
function createSurgeryCase($data) {
    $dbgFile = __DIR__ . '/../uploads/ocr_debug.log';
    
    $patientId = trim($data['patient_id'] ?? '');
    $surgeryDate = trim($data['surgery_date'] ?? date('Y-m-d H:i:s'));
    $hospitalName = trim($data['hospital_name'] ?? '');
    $surgeonName = trim($data['surgeon_name'] ?? '');
    $surgeryName = trim($data['surgery_name'] ?? '');
    $postFeeling = trim($data['post_op_feeling'] ?? '');
    $painLevel = trim($data['pain_level'] ?? '');
    $sourceType = trim($data['source_type'] ?? 'manual');
    $aiConfidence = isset($data['ai_confidence']) ? intval($data['ai_confidence']) : null;
    $diagnosis = trim($data['diagnosis'] ?? '');
    $anesthesiaMethod = trim($data['anesthesia_method'] ?? '');
    $factorType = trim($data['factor_type'] ?? '');
    $factorDosage = trim($data['factor_dosage'] ?? '');
    $factorReplacement = trim($data['factor_replacement'] ?? '');
    $surgeryFindings = trim($data['surgery_findings'] ?? '');
    $postOpPlan = trim($data['post_op_plan'] ?? '');

    @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [SUBMIT] patient=$patientId hospital=$hospitalName surgery=$surgeryName\n", FILE_APPEND);

    if (empty($patientId) || $hospitalName === '' || $surgeryName === '') {
        @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [SUBMIT] FAIL: 参数验证失败\n", FILE_APPEND);
        _riskResp(false, null, 'patient_id、hospital_name、surgery_name 必填');
    }

    $db = getDBConnection();
    riskAssertPatientAccess($db, $patientId);

    // 核心判断：区分近期手术 vs 既往手术史
    $surgeryTs = strtotime($surgeryDate);
    if (!$surgeryTs) {
        _riskResp(false, null, '手术日期格式无效');
    }
    $nowTs = time();
    if ($surgeryTs > $nowTs + 86400) {
        _riskResp(false, null, '手术日期不能晚于当前时间超过1天');
    }
    $daysSinceSurgery = ($nowTs - $surgeryTs) / 86400;
    $isRecentSurgery = ($daysSinceSurgery <= 14 && $daysSinceSurgery >= -1);
    $recordType = $isRecentSurgery ? 'recent' : 'history';
    $highRiskUntil = $isRecentSurgery ? date('Y-m-d H:i:s', $surgeryTs + 14 * 86400) : null;
    $isHighRisk = $isRecentSurgery ? 1 : 0;
    $monitorStatus = $isRecentSurgery ? 'active' : 'inactive';

    $payload = [
        'patient' => getPatientById($db, $patientId),
        'surgery_date' => $surgeryDate, 'hospital_name' => $hospitalName,
        'surgeon_name' => $surgeonName, 'surgery_name' => $surgeryName,
        'post_op_feeling' => $postFeeling, 'pain_level' => $painLevel,
        'high_risk_until' => $highRiskUntil, 'source_type' => $sourceType, 'ai_confidence' => $aiConfidence,
        'is_recent_surgery' => $isRecentSurgery,
        'record_type' => $recordType,
    ];
    $optionalFields = [
        'diagnosis' => $diagnosis,
        'anesthesia_method' => $anesthesiaMethod,
        'factor_type' => $factorType,
        'factor_dosage' => $factorDosage,
        'factor_replacement' => $factorReplacement,
        'surgery_findings' => $surgeryFindings,
        'post_op_plan' => $postOpPlan,
    ];
    foreach ($optionalFields as $k => $v) {
        if ($v !== '') $payload[$k] = $v;
    }

    @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [SUBMIT] 准备生成报告, payload keys=" . implode(',', array_keys($payload)) . "\n", FILE_APPEND);

    $htmlLink = writeSurgerySummaryHtml($payload);
    
    @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [SUBMIT] 报告URL=$htmlLink\n", FILE_APPEND);
    
    // 验证文件是否存在
    $reportPath = parse_url($htmlLink, PHP_URL_PATH);
    $reportFullPath = $_SERVER['DOCUMENT_ROOT'] . $reportPath;
    @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [SUBMIT] 报告文件路径=$reportFullPath exists=" . (file_exists($reportFullPath) ? 'YES' : 'NO') . "\n", FILE_APPEND);
    
    try {
        $db->prepare("
            INSERT INTO surgery_monitoring
            (patient_id,surgery_date,hospital_name,surgeon_name,surgery_name,post_op_feeling,pain_level,
             surgery_history_html_link,high_risk_until,is_high_risk,monitor_status,source_type,
             diagnosis,anesthesia_method,factor_type,factor_dosage,factor_replacement,surgery_findings,post_op_plan,ai_confidence)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ")->execute([$patientId,$surgeryDate,$hospitalName,$surgeonName,$surgeryName,$postFeeling,$painLevel,$htmlLink,$highRiskUntil,$isHighRisk,$monitorStatus,$sourceType,$diagnosis?:null,$anesthesiaMethod?:null,$factorType?:null,$factorDosage?:null,$factorReplacement?:null,$surgeryFindings?:null,$postOpPlan?:null,$aiConfidence]);
        $caseId = intval($db->lastInsertId());
        if (hasColumn($db, 'surgery_monitoring', 'record_type')) {
            $db->prepare("UPDATE surgery_monitoring SET record_type = ? WHERE id = ?")
                ->execute([$recordType, $caseId]);
        }
        
        @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [SUBMIT] SUCCESS: caseId=$caseId\n", FILE_APPEND);
    } catch (Exception $e) {
        @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [SUBMIT] DB ERROR: " . $e->getMessage() . "\n", FILE_APPEND);
        _riskResp(false, null, '数据库写入失败: ' . $e->getMessage());
    }

    // 仅近期手术创建风险预警
    if ($isRecentSurgery) {
        $title = '手术后高风险监测已开启';
        $content = "患者已纳入术后14日高风险监测，截止时间：{$highRiskUntil}。来源：" . ($sourceType==='ocr'?'AI图像识别':'手动录入');
        if ($aiConfidence) $content .= "（置信度：{$aiConfidence}%）";
        try {
            $db->prepare("
                INSERT INTO risk_alerts
                (patient_id,risk_type,risk_level,title,content,html_link,status,source,source_record_id)
                VALUES (?,'surgery_risk_monitor','high',?,?,?,'open','surgery',?)
            ")->execute([$patientId,$title,$content,$htmlLink,$caseId]);
        } catch (Exception $e) {
            @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [SUBMIT] Alert ERROR: " . $e->getMessage() . "\n", FILE_APPEND);
        }
    }

    _riskResp(true, [
        'surgery_case_id' => $caseId,
        'high_risk_until' => $highRiskUntil,
        'html_link' => $htmlLink,
        'source_type' => $sourceType,
        'is_recent_surgery' => $isRecentSurgery,
        'record_type' => $recordType,
        'post_op_feeling' => $postFeeling,
        'pain_level' => $painLevel
    ], $isRecentSurgery ? '手术监测已创建，14日高风险监测已开启' : '既往手术史已记录存档（手术日期距今超过14天，未触发风险监测）');
}

// ============================================================
// 上报不良事件
// ============================================================
function reportAdverseEvent($data) {
    $patientId = trim($data['patient_id'] ?? '');
    $surgeryId = intval($data['surgery_id'] ?? 0);
    $content = trim($data['content'] ?? '');
    $severity = strtolower(trim($data['severity'] ?? 'high'));
    $doctorId = riskResolveDoctorId($data['doctor_id'] ?? null);

    if (empty($patientId) || $content === '') { _riskResp(false, null, 'patient_id、content 必填'); }
    if (!in_array($severity, ['low','medium','high','critical'])) $severity = 'high';

    $db = getDBConnection();
    riskAssertPatientAccess($db, $patientId);

    $case = null;
    if ($surgeryId > 0) {
        $cs = $db->prepare("SELECT id,high_risk_until,is_high_risk FROM surgery_monitoring WHERE id=? AND patient_id=? LIMIT 1");
        $cs->execute([$surgeryId, $patientId]);
        $case = $cs->fetch();
        if (!$case) {
            _riskResp(false, null, '关联手术不存在或无权限');
        }
    } else {
        $cs = $db->prepare("SELECT id,high_risk_until,is_high_risk FROM surgery_monitoring WHERE patient_id=? AND monitor_status='active' ORDER BY id DESC LIMIT 1");
        $cs->execute([$patientId]);
        $case = $cs->fetch();
    }

    $needIntervention = 0; $isEmergency = false;
    if (strpos($content,'出血')!==false || strpos($content,'疼痛加重')!==false || $severity==='high' || $severity==='critical') {
        $needIntervention = 1; $isEmergency = true;
    }

    $db->prepare("INSERT INTO adverse_event_reports (patient_id,surgery_monitoring_id,content,severity,need_doctor_intervention,source_type) VALUES (?,?,?,?,?,'manual')")
        ->execute([$patientId, $case?intval($case['id']):null, $content, $severity, $needIntervention]);
    $eventId = intval($db->lastInsertId());

    $severityMap = ['critical'=>'紧急','high'=>'严重','medium'=>'一般','low'=>'轻微'];
    $severityLabel = $severityMap[$severity] ?? $severity;
    $caseInfo = $case ? "（关联手术监测ID:{$case['id']}）" : '';
    $msgContent = $isEmergency
        ? "【紧急 - 术后不良事件】\n严重程度：{$severityLabel}{$caseInfo}\n请医生尽快联系患者！\n\n{$content}"
        : "【术后不良事件上报】\n严重程度：{$severityLabel}{$caseInfo}\n\n{$content}";
    createProactivePatientMessage($db, $patientId, $doctorId, $msgContent, 'pending');

    if ($needIntervention) {
        $title = $isEmergency ? '紧急事件：不良事件上报' : '不良事件需医生介入';
        $db->prepare("INSERT INTO risk_alerts (patient_id,doctor_id,risk_type,risk_level,title,content,status,source,source_record_id) VALUES (?,?,?,?,?,?, 'open','adverse_event',?)")
            ->execute([$patientId,$doctorId,$isEmergency?'emergency_event':'adverse_event',$isEmergency?'critical':'high',$title,$content,$eventId]);
    }

    _riskResp(true, ['adverse_event_id'=>$eventId,'need_doctor_intervention'=>$needIntervention===1,'is_emergency'=>$isEmergency], '上报成功');
}

// ============================================================
// 评估出血频率
// ============================================================
function evaluateBleedingFrequency($data) {
    $patientId = trim($data['patient_id'] ?? '');
    $doctorId = riskResolveDoctorId($data['doctor_id'] ?? null);
    $threshold30 = intval($data['threshold_30d'] ?? 2);
    $threshold180 = intval($data['threshold_180d'] ?? 6);
    if (empty($patientId)) { _riskResp(false, null, 'patient_id 必填'); }

    $db = getDBConnection();
    riskAssertPatientAccess($db, $patientId);

    $cond = buildBleedingCondition($db);
    $count30 = countBleedingInDays($db, $patientId, 30, $cond);
    $count180 = countBleedingInDays($db, $patientId, 180, $cond);

    if ($count30 > $threshold30 || $count180 > $threshold180) {
        $risk = 'frequency_eval';
        $title = '出血频率异常';
        $content = "近30日出血{$count30}次，近180日出血{$count180}次，超过阈值（{$threshold30}/{$threshold180}）。";
        $db->prepare("INSERT INTO risk_alerts (patient_id,doctor_id,risk_type,risk_level,title,content,status,source) VALUES (?,?,?,'high',?,?,'open','frequency_eval')")
            ->execute([$patientId,$doctorId,$risk,$title,$content]);
        _riskResp(true, ['risk_type'=>$risk,'count_30d'=>$count30,'count_180d'=>$count180], '已识别风险');
    }
    _riskResp(true, ['risk_type'=>null,'count_30d'=>$count30,'count_180d'=>$count180], '未超过风险阈值');
}

// ============================================================
// 自动化风险监测
// ============================================================
function runRiskAutomation($data) {
    $doctorId = riskResolveDoctorId($data['doctor_id'] ?? null);
    $days = intval($data['days'] ?? 30);
    if ($days < 1 || $days > 365) $days = 30;
    $threshold30 = intval($data['threshold_30d'] ?? 2);
    $threshold180 = intval($data['threshold_180d'] ?? 6);
    $db = getDBConnection();

    $autoBleeding = autoDetectBleedingEventsInternal($db, $doctorId, $days);

    $cond = buildBleedingCondition($db);
    $bleedingCounts = $db->query("
        SELECT patient_id,
            SUM(CASE WHEN injection_time >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS count_30d,
            SUM(CASE WHEN injection_time >= DATE_SUB(NOW(), INTERVAL 180 DAY) THEN 1 ELSE 0 END) AS count_180d
        FROM injection_records WHERE injection_time <= NOW() AND ($cond) GROUP BY patient_id
    ")->fetchAll(PDO::FETCH_ASSOC);
    $countMap = [];
    foreach ($bleedingCounts as $r) $countMap[strval($r['patient_id'])] = ['count_30d'=>intval($r['count_30d']),'count_180d'=>intval($r['count_180d'])];

    $patients = $db->query("SELECT id, inhibitor FROM patients")->fetchAll();
    $dupRows = $db->query("SELECT patient_id,risk_type FROM risk_alerts WHERE source='frequency_eval_auto' AND created_at >= DATE_SUB(NOW(),INTERVAL 1 DAY)")->fetchAll(PDO::FETCH_ASSOC);
    $dupSet = [];
    foreach ($dupRows as $d) $dupSet[$d['patient_id'].'_'.$d['risk_type']] = true;

    $frequencyAlerts = 0;
    $ins = $db->prepare("INSERT INTO risk_alerts (patient_id,doctor_id,risk_type,risk_level,title,content,status,source) VALUES (?,?,?,'high',?,?,'open','frequency_eval_auto')");

    foreach ($patients as $patient) {
        $pid = strval($patient['id']);
        $c = $countMap[$pid] ?? ['count_30d'=>0,'count_180d'=>0];
        if (!($c['count_30d'] > $threshold30 || $c['count_180d'] > $threshold180)) continue;
        $riskType = 'frequency_eval';
        if (isset($dupSet[$pid.'_'.$riskType])) continue;
        $title = '出血频率异常';
        $content = "自动评估：近30日出血{$c['count_30d']}次，近180日出血{$c['count_180d']}次，超过阈值（{$threshold30}/{$threshold180}）。";
        $ins->execute([$pid,$doctorId,$riskType,$title,$content]);
        $frequencyAlerts++;
        $dupSet[$pid.'_'.$riskType] = true;
    }

    _riskResp(true, ['auto_bleeding'=>$autoBleeding,'frequency_alerts_created'=>$frequencyAlerts], '自动化风险监测完成');
}

// ============================================================
// 提交靶关节记录
// ============================================================
function submitTargetJoint($data) {
    foreach (['patient_id', 'site_name', 'bleeding_count_6m', 'is_pseudotumor', 'notes'] as $field) {
        if (array_key_exists($field, $data) && $data[$field] !== null && !is_scalar($data[$field])) {
            _riskResp(false, null, $field . '格式不正确');
        }
    }
    $patientId = trim((string)($data['patient_id'] ?? ''));
    $siteName = trim((string)($data['site_name'] ?? ''));
    $rawCount = $data['bleeding_count_6m'] ?? 0;
    if (!is_numeric($rawCount)) _riskResp(false, null, '半年出血次数格式不正确');
    $bleedingCount = intval($rawCount);
    $isPseudotumor = intval($data['is_pseudotumor'] ?? 0)===1 ? 1 : 0;
    $notes = trim((string)($data['notes'] ?? ''));
    if (empty($patientId) || $siteName === '') { _riskResp(false, null, 'patient_id、site_name 必填'); }
    if ($bleedingCount < 0) _riskResp(false, null, '半年出血次数不能小于0');
    $db = getDBConnection();
    riskAssertPatientAccess($db, $patientId);

    $patientStmt = $db->prepare('SELECT id, phone FROM patients WHERE id = ? OR phone = ? LIMIT 1');
    $patientStmt->execute([$patientId, $patientId]);
    $patientRow = $patientStmt->fetch(PDO::FETCH_ASSOC);
    if (!$patientRow) _riskResp(false, null, '患者不存在');
    $resolvedPatientId = (string)$patientRow['id'];

    if (!$isPseudotumor) {
        if (!preg_match('/^(左|右)(肩|肘|腕|髋|膝|踝)$/u', $siteName, $siteMatch)) {
            _riskResp(false, null, '靶关节必须指定明确的左右侧和关节');
        }
        $identifiers = array_values(array_unique(array_filter([
            $resolvedPatientId,
            (string)($patientRow['phone'] ?? ''),
            $patientId,
        ])));
        $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
        $countStmt = $db->prepare(
            "SELECT COUNT(*) FROM injection_records
             WHERE patient_id IN ({$placeholders})
               AND injection_site IN ('出血后治疗', 'bleeding_treatment')
               AND bleeding_side = ? AND bleeding_site = ?
               AND injection_time >= DATE_SUB(NOW(), INTERVAL 180 DAY)
               AND injection_time <= NOW()"
        );
        $countStmt->execute(array_merge($identifiers, [$siteMatch[1], $siteMatch[2]]));
        $bleedingCount = (int)$countStmt->fetchColumn();
        if ($bleedingCount < 3) {
            _riskResp(false, null, '真实注射记录中该关节近180天出血不足3次，请先补录出血后治疗记录');
        }
    }

    $db->prepare("INSERT INTO target_joint_records (patient_id,site_name,bleeding_count_6m,is_pseudotumor,notes) VALUES (?,?,?,?,?)")
        ->execute([(string)$resolvedPatientId,$siteName,$bleedingCount,$isPseudotumor,$notes]);
    _riskResp(true, ['id'=>intval($db->lastInsertId()), 'site_name'=>$siteName, 'bleeding_count_6m'=>$bleedingCount, 'is_pseudotumor'=>(bool)$isPseudotumor], '提交成功');
}

// ============================================================
// 删除靶关节记录
// ============================================================
function deleteTargetJoint($data) {
    $recordId = intval($data['id'] ?? 0);
    if ($recordId <= 0) {
        _riskResp(false, null, '记录ID不能为空');
    }
    $patientId = trim($data['patient_id'] ?? '');
    if ($patientId === '') {
        _riskResp(false, null, 'patient_id 必填');
    }
    $db = getDBConnection();
    riskAssertPatientAccess($db, $patientId);

    // 验证记录存在且归属正确
    $stmt = $db->prepare("SELECT id FROM target_joint_records WHERE id = ? AND patient_id = ?");
    $stmt->execute([$recordId, $patientId]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$record) {
        _riskResp(false, null, '记录不存在或无权删除');
    }

    $db->prepare("DELETE FROM target_joint_records WHERE id = ?")->execute([$recordId]);
    _riskResp(true, ['deleted_id' => $recordId], '靶关节记录已删除');
}

// ============================================================
// 查询风险预警列表
// ============================================================
function listRiskAlerts() {
    $patientId = trim($_GET['patient_id'] ?? '');
    $riskType = trim($_GET['risk_type'] ?? '');
    $riskLevel = trim($_GET['risk_level'] ?? '');
    $status = trim($_GET['status'] ?? '');
    $allRows = riskWantsAllRows();
    $limit = riskNormalizedLimit(100, 1000);

    $db = getDBConnection();
    $sql = "SELECT a.*,p.name AS patient_name FROM risk_alerts a JOIN patients p ON p.id=a.patient_id WHERE 1=1";
    $params = [];
    riskAppendPatientFilter($sql, $params, $db, 'a.patient_id', $patientId);
    if ($riskType!=='') { $sql.=" AND a.risk_type=?"; $params[]=$riskType; }
    if ($riskLevel!=='') { $sql.=" AND a.risk_level=?"; $params[]=$riskLevel; }
    if ($status!=='') { $sql.=" AND a.status=?"; $params[]=$status; }
    $sql.=" ORDER BY a.created_at DESC";
    if (!$allRows) {
        $sql.=" LIMIT ?";
        $params[] = $limit;
    }

    $stmt = $db->prepare($sql);
    foreach ($params as $i=>$v) {
        if (!$allRows && $i===count($params)-1) $stmt->bindValue($i+1,intval($v),PDO::PARAM_INT);
        else $stmt->bindValue($i+1,$v);
    }
    $stmt->execute();
    $alerts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 批量查询 adverse_event 关联的手术信息
    $aeIds = [];
    foreach ($alerts as $a) {
        if (($a['source'] ?? '') === 'adverse_event' && intval($a['source_record_id']) > 0) {
            $aeIds[] = intval($a['source_record_id']);
        }
    }
    $surgeryMap = [];
    if (!empty($aeIds)) {
        $ph = implode(',', array_fill(0, count($aeIds), '?'));
        $sRows = $db->prepare("SELECT ae.id AS ae_id, sm.id AS surgery_id, sm.surgery_name, sm.surgery_date, sm.hospital_name, sm.surgery_history_html_link FROM adverse_event_reports ae LEFT JOIN surgery_monitoring sm ON sm.id = ae.surgery_monitoring_id WHERE ae.id IN ($ph) AND ae.surgery_monitoring_id IS NOT NULL");
        $sRows->execute($aeIds);
        foreach ($sRows->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            $surgeryMap[intval($sr['ae_id'])] = [
                'surgery_id' => intval($sr['surgery_id']),
                'surgery_name' => $sr['surgery_name'],
                'surgery_date' => $sr['surgery_date'],
                'hospital_name' => $sr['hospital_name'],
                'surgery_history_html_link' => $sr['surgery_history_html_link']
            ];
        }
    }
    foreach ($alerts as &$a) {
        $aeId = intval($a['source_record_id'] ?? 0);
        $a['linked_surgery'] = $surgeryMap[$aeId] ?? null;
    }
    unset($a);

    _riskResp(true, $alerts, '获取成功');
}

// ============================================================
// 分析出血后治疗
// ============================================================
function analyzeBleedingTreatment($data) {
    $patientId = trim($data['patient_id'] ?? '');
    if (empty($patientId)) { _riskResp(false, null, 'patient_id 必填'); }

    $subAction = trim($data['action'] ?? '');
    if ($subAction === 'send_message') {
        $message = trim($data['message'] ?? '');
        if ($message === '') { _riskResp(false, null, 'message 不能为空'); }
        $db = getDBConnection();
        createProactivePatientMessage($db, $patientId, null, $message, 'pending');
        _riskResp(true, null, '消息已发送');
    }

    $db = getDBConnection();
    $patient = getPatientById($db, $patientId);
    $days = intval($data['days'] ?? 7);

    $stmt = $db->prepare("
        SELECT id,injection_time,injection_dosage,factor_type,post_injection_activity,injection_site,bleeding_site,bleeding_side,notes
        FROM injection_records WHERE patient_id=? AND injection_time>=DATE_SUB(NOW(),INTERVAL ? DAY)
        AND ((bleeding_site IS NOT NULL AND bleeding_site<>'') OR notes LIKE '%出血%')
        ORDER BY injection_time DESC LIMIT 100
    ");
    $stmt->execute([$patientId, $days]);
    $records = $stmt->fetchAll();

    if (empty($records)) { _riskResp(true, ['records' => [], 'report_link' => null], '近'.$days.'日内无出血记录'); }

    $targetJoints = getPatientTargetJoints($db, $patientId);
    $enriched = [];
    foreach ($records as $r) {
        $site = trim($r['bleeding_site'] ?? '');
        $side = trim($r['bleeding_side'] ?? '');
        $siteDisplay = $side ? ($side . $site) : $site;
        $isTarget = false;
        if ($site) { foreach ($targetJoints as $tj) {
            if ($siteDisplay === $tj['site_name'] || strpos($tj['site_name'],$site)!==false || strpos($tj['site_name'],$side)!==false) { $isTarget = true; break; }
        }}
        $r['site_display'] = $siteDisplay;
        $r['is_target_joint'] = $isTarget;
        $enriched[] = $r;
    }

    $reportLink = writeBleedingTreatmentReportHtml([
        'patient' => $patient, 'records' => $enriched, 'target_joints' => $targetJoints,
        'is_bleeding_treatment' => false, 'record_id' => 0, 'patient_id' => $patientId, 'analysis_days' => $days
    ]);

    _riskResp(true, ['records' => $enriched, 'target_joints' => $targetJoints, 'report_link' => $reportLink], '分析完成');
}

// ============================================================
// 更新手术监测记录
// ============================================================
function updateSurgeryCase($data) {
    $caseId      = intval($data['surgery_case_id'] ?? 0);
    $patientId   = trim($data['patient_id'] ?? '');
    $surgeryDate = trim($data['surgery_date'] ?? '');
    $hospitalName = trim($data['hospital_name'] ?? '');
    $surgeonName = trim($data['surgeon_name'] ?? '');
    $surgeryName = trim($data['surgery_name'] ?? '');
    $postFeeling = trim($data['post_op_feeling'] ?? '');
    $painLevel   = trim($data['pain_level'] ?? '');
    $diagnosis   = trim($data['diagnosis'] ?? '');
    $anesthesiaMethod = trim($data['anesthesia_method'] ?? '');
    $factorType  = trim($data['factor_type'] ?? '');
    $factorDosage = trim($data['factor_dosage'] ?? '');
    $factorReplacement = trim($data['factor_replacement'] ?? '');
    $surgeryFindings = trim($data['surgery_findings'] ?? '');
    $postOpPlan  = trim($data['post_op_plan'] ?? '');

    if ($caseId <= 0) {
        _riskResp(false, null, 'surgery_case_id 不能为空');
    }

    $db = getDBConnection();

    $case = $db->prepare("SELECT * FROM surgery_monitoring WHERE id = ?");
    $case->execute([$caseId]);
    $record = $case->fetch();
    if (!$record) {
        _riskResp(false, null, '手术记录不存在');
    }
    riskAssertPatientAccess($db, $record['patient_id']);

    if ($patientId !== '' && strval($record['patient_id']) !== $patientId) {
        _riskResp(false, null, '无权修改该手术记录');
    }

    $effectiveHospitalName = array_key_exists('hospital_name', $data) ? $hospitalName : trim((string)($record['hospital_name'] ?? ''));
    $effectiveSurgeryName = array_key_exists('surgery_name', $data) ? $surgeryName : trim((string)($record['surgery_name'] ?? ''));
    if ($effectiveHospitalName === '' || $effectiveSurgeryName === '') {
        _riskResp(false, null, 'hospital_name、surgery_name 必填');
    }

    $setClauses = [];
    $params = [];
    $updatableFields = [
        'surgery_date'        => $surgeryDate,
        'hospital_name'       => $hospitalName,
        'surgeon_name'        => $surgeonName,
        'surgery_name'        => $surgeryName,
        'post_op_feeling'     => $postFeeling,
        'pain_level'          => $painLevel,
        'diagnosis'           => $diagnosis,
        'anesthesia_method'   => $anesthesiaMethod,
        'factor_type'         => $factorType,
        'factor_dosage'       => $factorDosage,
        'factor_replacement'  => $factorReplacement,
        'surgery_findings'    => $surgeryFindings,
        'post_op_plan'        => $postOpPlan,
    ];

    foreach ($updatableFields as $col => $val) {
        if (array_key_exists($col, $data)) {
            $setClauses[] = "$col = ?";
            $params[] = $val;
        }
    }

    if (empty($setClauses)) {
        _riskResp(false, null, '没有需要更新的字段');
    }

    // 重新计算监测状态（近期手术开启监测，既往手术仅存档）
    $effectiveSurgeryDate = $surgeryDate !== '' ? $surgeryDate : ($record['surgery_date'] ?? '');
    $surgeryTs = strtotime($effectiveSurgeryDate);
    $newHighRiskUntil = null;
    $isRecentSurgery = null;
    $recordType = null;
    if ($surgeryTs) {
        if ($surgeryTs > time() + 86400) {
            _riskResp(false, null, '手术日期不能晚于当前时间超过1天');
        }
        $daysSinceSurgery = (time() - $surgeryTs) / 86400;
        $isRecentSurgery = ($daysSinceSurgery <= 14 && $daysSinceSurgery >= -1);
        $recordType = $isRecentSurgery ? 'recent' : 'history';
        $newHighRiskUntil = $isRecentSurgery ? date('Y-m-d H:i:s', $surgeryTs + 14 * 86400) : null;
        $setClauses[] = "high_risk_until = ?";
        $params[] = $newHighRiskUntil;
        $setClauses[] = "is_high_risk = ?";
        $params[] = $isRecentSurgery ? 1 : 0;
        $setClauses[] = "monitor_status = ?";
        $params[] = $isRecentSurgery ? 'active' : 'inactive';
    } else {
        _riskResp(false, null, '手术日期格式无效');
    }

    $reportRecord = $record;
    foreach ($updatableFields as $field => $value) {
        if (array_key_exists($field, $data)) $reportRecord[$field] = $value;
    }
    $reportRecord['high_risk_until'] = $newHighRiskUntil;
    $newReportLink = writeSurgerySummaryHtml([
        'patient' => getPatientById($db, $record['patient_id']),
        'surgery_date' => $reportRecord['surgery_date'] ?? '',
        'hospital_name' => $reportRecord['hospital_name'] ?? '',
        'surgeon_name' => $reportRecord['surgeon_name'] ?? '',
        'surgery_name' => $reportRecord['surgery_name'] ?? '',
        'post_op_feeling' => $reportRecord['post_op_feeling'] ?? '',
        'pain_level' => $reportRecord['pain_level'] ?? '',
        'diagnosis' => $reportRecord['diagnosis'] ?? '',
        'anesthesia_method' => $reportRecord['anesthesia_method'] ?? '',
        'factor_type' => $reportRecord['factor_type'] ?? '',
        'factor_dosage' => $reportRecord['factor_dosage'] ?? '',
        'factor_replacement' => $reportRecord['factor_replacement'] ?? '',
        'surgery_findings' => $reportRecord['surgery_findings'] ?? '',
        'post_op_plan' => $reportRecord['post_op_plan'] ?? '',
        'source_type' => $record['source_type'] ?? 'manual',
        'ai_confidence' => $record['ai_confidence'] ?? null,
        'high_risk_until' => $newHighRiskUntil,
        'is_recent_surgery' => $isRecentSurgery,
        'record_type' => $recordType,
    ]);
    $setClauses[] = 'surgery_history_html_link = ?';
    $params[] = $newReportLink;

    $params[] = $caseId;

    $sql = "UPDATE surgery_monitoring SET " . implode(', ', $setClauses) . " WHERE id = ?";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    if ($stmt->rowCount() === 0) {
        // MySQL 在“值相同”时 rowCount 为 0，此场景应视为成功（幂等更新）
        $currentStmt = $db->prepare("SELECT high_risk_until, post_op_feeling, pain_level, surgery_date FROM surgery_monitoring WHERE id = ?");
        $currentStmt->execute([$caseId]);
        $currentRow = $currentStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $currentTs = isset($currentRow['surgery_date']) ? strtotime($currentRow['surgery_date']) : false;
        $currentIsRecent = null;
        $currentRecordType = null;
        if ($currentTs) {
            $daysSinceSurgery = (time() - $currentTs) / 86400;
            $currentIsRecent = ($daysSinceSurgery <= 14 && $daysSinceSurgery >= -1);
            $currentRecordType = $currentIsRecent ? 'recent' : 'history';
        }

        _riskResp(true, [
            'surgery_case_id' => $caseId,
            'high_risk_until' => $currentRow['high_risk_until'] ?? null,
            'record_type' => $currentRecordType ?: ((isset($currentRow['high_risk_until']) && $currentRow['high_risk_until']) ? 'recent' : 'history'),
            'is_recent_surgery' => $currentIsRecent,
            'post_op_feeling' => $currentRow['post_op_feeling'] ?? '',
            'pain_level' => $currentRow['pain_level'] ?? '',
            'unchanged' => true
        ], '未检测到变更，记录保持不变');
    }

    // 同步重建手术风险预警
    $db->prepare("UPDATE risk_alerts SET status='closed', closed_at=NOW() WHERE risk_type='surgery_risk_monitor' AND source_record_id=? AND status='open'")
        ->execute([$caseId]);
    if ($isRecentSurgery) {
        $title = '手术后高风险监测已更新';
        $content = "患者手术信息已更新，重新纳入术后14日高风险监测，截止时间：{$newHighRiskUntil}。";
        $db->prepare("
            INSERT INTO risk_alerts
            (patient_id,risk_type,risk_level,title,content,html_link,status,source,source_record_id)
            VALUES (?,'surgery_risk_monitor','high',?,?,?,'open','surgery',?)
        ")->execute([$record['patient_id'], $title, $content, $newReportLink, $caseId]);
    }
    if (!is_null($recordType) && hasColumn($db, 'surgery_monitoring', 'record_type')) {
        $db->prepare("UPDATE surgery_monitoring SET record_type = ? WHERE id = ?")
            ->execute([$recordType, $caseId]);
    }

    // 重新查询返回最新数据
    $updated = $db->prepare("SELECT high_risk_until, post_op_feeling, pain_level, surgery_date FROM surgery_monitoring WHERE id = ?");
    $updated->execute([$caseId]);
    $row = $updated->fetch(PDO::FETCH_ASSOC);
    if (!empty($record['surgery_history_html_link']) && $record['surgery_history_html_link'] !== $newReportLink) {
        deleteGeneratedReportFile($record['surgery_history_html_link']);
    }

    _riskResp(true, [
        'surgery_case_id' => $caseId,
        'high_risk_until' => $newHighRiskUntil ?: ($row['high_risk_until'] ?? null),
        'record_type' => $recordType ?: ((isset($row['high_risk_until']) && $row['high_risk_until']) ? 'recent' : 'history'),
        'is_recent_surgery' => is_null($isRecentSurgery) ? null : $isRecentSurgery,
        'post_op_feeling' => $postFeeling ?: ($row['post_op_feeling'] ?? ''),
        'pain_level' => $painLevel ?: ($row['pain_level'] ?? '')
    ], '手术记录已更新');
}

// ============================================================
// 删除手术监测记录
// ============================================================
function deleteSurgeryCase($data) {
    $caseId = intval($data['surgery_case_id'] ?? 0);
    if ($caseId <= 0) {
        _riskResp(false, null, 'surgery_case_id 不能为空');
    }

    $db = getDBConnection();

    $case = $db->prepare("SELECT id, patient_id, surgery_history_html_link FROM surgery_monitoring WHERE id = ?");
    $case->execute([$caseId]);
    $record = $case->fetch();
    if (!$record) {
        _riskResp(false, null, '手术记录不存在');
    }
    riskAssertPatientAccess($db, $record['patient_id']);

    $requestPatientId = trim($data['patient_id'] ?? '');
    if ($requestPatientId !== '' && strval($record['patient_id']) !== $requestPatientId) {
        _riskResp(false, null, '无权删除该手术记录');
    }

    $db->prepare("DELETE FROM risk_alerts WHERE risk_type = 'surgery_risk_monitor' AND source_record_id = ?")
        ->execute([$caseId]);

    $db->prepare("DELETE FROM adverse_event_reports WHERE surgery_monitoring_id = ?")
        ->execute([$caseId]);

    $db->prepare("DELETE FROM surgery_monitoring WHERE id = ?")
        ->execute([$caseId]);

    if (!empty($record['surgery_history_html_link'])) {
        deleteGeneratedReportFile($record['surgery_history_html_link']);
    }

    _riskResp(true, ['deleted_id' => $caseId], '手术记录已删除');
}

// ============================================================
// 关闭手术监测（单条或批量）
// ============================================================
function closeSurgeryMonitoring($data) {
    $db = getDBConnection();
    $closedBy = riskResolveActorId($data['closed_by'] ?? null);
    $closedCount = 0;

    // 单条关闭
    $caseId = intval($data['surgery_case_id'] ?? 0);
    if ($caseId > 0) {
        $stmt = $db->prepare("UPDATE surgery_monitoring SET monitor_status='closed', is_high_risk=0 WHERE id=? AND monitor_status='active'");
        $stmt->execute([$caseId]);
        $closedCount = $stmt->rowCount();
        // 同时关闭关联的 risk_alerts
        if ($closedCount > 0) {
            $db->prepare("UPDATE risk_alerts SET status='closed', closed_at=NOW(), closed_by=? WHERE risk_type='surgery_risk_monitor' AND source_record_id=? AND status='open'")
                ->execute([$closedBy, $caseId]);
        }
    } else {
        // 批量关闭
        $caseIds = $data['surgery_case_ids'] ?? [];
        if (!is_array($caseIds) || empty($caseIds)) {
            _riskResp(false, null, 'surgery_case_id 或 surgery_case_ids 必填');
        }
        $validIds = array_filter(array_map('intval', $caseIds), function($id){ return $id > 0; });
        if (empty($validIds)) {
            _riskResp(false, null, '无有效的 surgery_case_id');
        }
        $ph = implode(',', array_fill(0, count($validIds), '?'));
        $stmt = $db->prepare("UPDATE surgery_monitoring SET monitor_status='closed', is_high_risk=0 WHERE id IN ($ph) AND monitor_status='active'");
        $stmt->execute($validIds);
        $closedCount = $stmt->rowCount();
        // 批量关闭关联的 risk_alerts
        if ($closedCount > 0) {
            $alertPh = implode(',', array_fill(0, count($validIds), '?'));
            $db->prepare("UPDATE risk_alerts SET status='closed', closed_at=NOW(), closed_by=? WHERE risk_type='surgery_risk_monitor' AND source_record_id IN ($alertPh) AND status='open'")
                ->execute(array_merge([$closedBy], $validIds));
        }
    }

    _riskResp(true, ['closed_count' => $closedCount], "已关闭 {$closedCount} 条监测");
}

// ============================================================
// 自动关闭已过期的手术监测
// ============================================================
function autoCloseExpiredSurgery($data) {
    $db = getDBConnection();
    $closedBy = riskResolveActorId($data['closed_by'] ?? null);

    // 查找所有 active 且 high_risk_until 已过期的记录
    $stmt = $db->prepare("UPDATE surgery_monitoring SET monitor_status='expired', is_high_risk=0 WHERE monitor_status='active' AND is_high_risk=1 AND high_risk_until < NOW() AND high_risk_until IS NOT NULL");
    $stmt->execute();
    $closedCount = $stmt->rowCount();

    // 批量关闭关联的 risk_alerts（仅 surgery_risk_monitor 且 high_risk_until 已过期的）
    if ($closedCount > 0) {
        $db->prepare("
            UPDATE risk_alerts ra
            INNER JOIN surgery_monitoring sm ON sm.id = ra.source_record_id
            SET ra.status='closed', ra.closed_at=NOW(), ra.closed_by=?
            WHERE ra.risk_type='surgery_risk_monitor' AND ra.status='open'
              AND sm.monitor_status='expired'
        ")->execute([$closedBy]);
    }

    _riskResp(true, ['expired_count' => $closedCount], $closedCount > 0 ? "已自动关闭 {$closedCount} 条过期监测" : '没有需要关闭的过期监测');
}

// ============================================================
// 查询手术监测列表
// ============================================================
function listSurgeryMonitoring() {
    $patientId = trim($_GET['patient_id'] ?? '');
    $showAll = (int)($_GET['show_all'] ?? 0);
    $allRows = riskWantsAllRows();
    $limit = riskNormalizedLimit(200, 1000);
    $db = getDBConnection();
    $sql = "SELECT s.*,p.name AS patient_name,p.phone AS patient_phone FROM surgery_monitoring s JOIN patients p ON p.id=s.patient_id WHERE 1=1";
    $params = [];
    riskAppendPatientFilter($sql, $params, $db, 's.patient_id', $patientId);
    // 当前监测列表：仅展示有效高风险监测，过滤掉历史脏数据（active 但日期已过/既往手术）
    if (!$showAll) $sql.=" AND s.monitor_status='active' AND s.is_high_risk=1 AND s.high_risk_until IS NOT NULL AND s.high_risk_until>NOW()";
    $sql.=" ORDER BY s.created_at DESC";
    if (!$allRows) {
        $sql.=" LIMIT ?";
        $params[] = $limit;
    }
    $stmt = $db->prepare($sql);
    foreach ($params as $i=>$v) {
        if (!$allRows && $i===count($params)-1) $stmt->bindValue($i+1,intval($v),PDO::PARAM_INT);
        else $stmt->bindValue($i+1,$v);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // 始终按手术日期动态计算 record_type，避免历史脏数据/默认值导致错判
    $nowTs = time();
    foreach ($rows as &$r) {
        $st = strtotime($r['surgery_date']);
        $days = $st ? (($nowTs - $st) / 86400) : 9999;
        $r['record_type'] = ($days <= 14 && $days >= -1) ? 'recent' : 'history';
    }
    
    _riskResp(true, $rows, '获取成功');
}

// ============================================================
// 查询靶关节记录列表
// ============================================================
function listTargetJointRecords() {
    $patientId = trim($_GET['patient_id'] ?? '');
    $allRows = riskWantsAllRows();
    $limit = riskNormalizedLimit(200, 1000);
    $db = getDBConnection();
    $sql = "SELECT t.*,p.name AS patient_name FROM target_joint_records t JOIN patients p ON p.id=t.patient_id WHERE (t.bleeding_count_6m >= 3 OR t.is_pseudotumor = 1)";
    $params = [];
    riskAppendPatientFilter($sql, $params, $db, 't.patient_id', $patientId);
    $sql.=" ORDER BY t.created_at DESC";
    if (!$allRows) {
        $sql.=" LIMIT ?";
        $params[] = $limit;
    }
    $stmt = $db->prepare($sql);
    foreach ($params as $i=>$v) {
        if (!$allRows && $i===count($params)-1) $stmt->bindValue($i+1,intval($v),PDO::PARAM_INT);
        else $stmt->bindValue($i+1,$v);
    }
    $stmt->execute();
    _riskResp(true, $stmt->fetchAll(), '获取成功');
}

// ============================================================
// 生成主动消息链接
// ============================================================
function generateProactiveMessageLink($data) {
    $patientId = trim($data['patient_id'] ?? '');
    $content = trim($data['content'] ?? '');
    if (empty($patientId)||$content==='') { _riskResp(false, null, 'patient_id、content 必填'); }
    $base = '../doctor-messages/doctor_dashboard.html';
    $link = $base.'?prefill_patient_id='.urlencode((string)$patientId).'&prefill_content='.urlencode($content);
    _riskResp(true, ['link'=>$link], '生成成功');
}

// ============================================================
// 关闭预警
// ============================================================
function closeAlert($data) {
    $alertId = intval($data['alert_id'] ?? 0);
    $closedBy = riskResolveActorId($data['closed_by'] ?? null);
    if ($alertId<=0) { _riskResp(false, null, 'alert_id 必填'); }
    $db = getDBConnection();
    $stmt = $db->prepare("UPDATE risk_alerts SET status='closed',closed_at=NOW(),closed_by=? WHERE id=? AND status='open'");
    $stmt->execute([$closedBy, $alertId]);
    if ($stmt->rowCount()===0) { _riskResp(false, null, '预警不存在或已关闭'); }
    _riskResp(true, ['alert_id'=>$alertId], '预警已关闭');
}

// ============================================================
// 批量关闭预警
// ============================================================
function closeAlertsBatch($data) {
    $alertIds = $data['alert_ids'] ?? [];
    $closedBy = riskResolveActorId($data['closed_by'] ?? null);
    if (!is_array($alertIds)||empty($alertIds)) { _riskResp(false, null, 'alert_ids 必须是非空数组'); }
    $validIds = array_filter(array_map('intval',$alertIds), function($id){return $id>0;});
    if (empty($validIds)) { _riskResp(false, null, '无有效的 alert_id'); }
    $db = getDBConnection();
    $ph = implode(',',array_fill(0,count($validIds),'?'));
    $stmt = $db->prepare("UPDATE risk_alerts SET status='closed',closed_at=NOW(),closed_by=? WHERE id IN ($ph) AND status='open'");
    $stmt->execute(array_merge([$closedBy],$validIds));
    _riskResp(true, ['closed_count'=>$stmt->rowCount()], '批量关闭完成');
}

// ============================================================
// 风险仪表盘统计
// ============================================================
function getRiskDashboardStats() {
    $db = getDBConnection();
    $openAlerts = $db->query("SELECT risk_level,COUNT(*) AS cnt FROM risk_alerts WHERE status='open' GROUP BY risk_level")->fetchAll(PDO::FETCH_ASSOC);
    $levelMap = ['critical'=>0,'high'=>0,'medium'=>0,'low'=>0];
    foreach ($openAlerts as $r) { $k=strtolower($r['risk_level']); if(isset($levelMap[$k])) $levelMap[$k]=intval($r['cnt']); }
    $recentAlerts = $db->query("SELECT a.id,a.patient_id,a.risk_type,a.risk_level,a.title,a.created_at,p.name AS patient_name FROM risk_alerts a JOIN patients p ON p.id=a.patient_id WHERE a.status='open' ORDER BY a.created_at DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    $activeSurgery = $db->query("SELECT COUNT(*) AS cnt FROM surgery_monitoring WHERE is_high_risk=1 AND high_risk_until>NOW() AND monitor_status='active'")->fetch(PDO::FETCH_ASSOC);
    _riskResp(true, ['open_alerts'=>$levelMap,'total_open'=>array_sum($levelMap),'active_surgery'=>intval($activeSurgery['cnt']??0),'recent_alerts'=>$recentAlerts], '获取成功');
}

// ============================================================
// 工具函数
// ============================================================

function createProactivePatientMessage($db, $patientId, $doctorId, $content, $status='pending') {
    $db->prepare("
        INSERT INTO patient_messages
        (patient_id,patient_name,phone,age,province,city,antibody,department,content,images,status,created_at,updated_at)
        SELECT p.id,p.name,p.phone,p.age,p.province,p.city,
               CASE WHEN p.inhibitor=1 THEN 'yes' ELSE 'no' END,
               IFNULL(d.department,'血液内科'),?,NULL,?,NOW(),NOW()
        FROM patients p LEFT JOIN doctors d ON d.id=? WHERE p.id=? LIMIT 1
    ")->execute([$content,$status,$doctorId,$patientId]);
}

function getPatientById($db, $patientId) {
    $s = $db->prepare("SELECT id,name,phone,hemophilia_type,inhibitor FROM patients WHERE id=? LIMIT 1");
    $s->execute([$patientId]);
    return $s->fetch() ?: ['id'=>$patientId,'name'=>'未知','phone'=>'','hemophilia_type'=>'','inhibitor'=>0];
}

function getThreeDayInjectionRecords($db, $patientId, $bleedingTime) {
    $from = date('Y-m-d H:i:s',strtotime($bleedingTime)-3*86400);
    $to = date('Y-m-d H:i:s',strtotime($bleedingTime));
    $s = $db->prepare("SELECT injection_time,factor_type,injection_dosage,post_injection_activity,injection_site,notes,bleeding_site,bleeding_side FROM injection_records WHERE patient_id=? AND injection_time BETWEEN ? AND ? ORDER BY injection_time DESC");
    $s->execute([$patientId,$from,$to]);
    return $s->fetchAll();
}

function getPatientTargetJoints($db, $patientId) {
    try {
        $s = $db->prepare("SELECT site_name,bleeding_count_6m,is_pseudotumor FROM target_joint_records WHERE patient_id=? AND (bleeding_count_6m >= 3 OR is_pseudotumor = 1) ORDER BY created_at DESC");
        $s->execute([$patientId]);
        return $s->fetchAll();
    } catch (Exception $e) { return []; }
}

function buildBleedingCondition($db) {
    return "injection_site IN ('出血后治疗', 'bleeding_treatment')";
}

function hasColumn($db, $table, $column) {
    try {
        $s = $db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $s->execute([$table, $column]);
        return intval($s->fetchColumn()) > 0;
    }
    catch (Exception $e) { return false; }
}

function countBleedingInDays($db, $patientId, $days, $condition) {
    $s = $db->prepare("SELECT COUNT(*) AS c FROM injection_records WHERE patient_id=? AND injection_time>=DATE_SUB(NOW(),INTERVAL ? DAY) AND injection_time<=NOW() AND ({$condition})");
    $s->bindValue(1,$patientId,PDO::PARAM_STR); $s->bindValue(2,$days,PDO::PARAM_INT); $s->execute();
    $r=$s->fetch(); return intval($r['c']??0);
}

// ============================================================
// HTML 报告生成
// ============================================================

function writeBleedingReportHtml($payload) {
    $patient = $payload['patient']; $records = $payload['records']; $rows = '';
    foreach ($records as $r) {
        $rows .= '<tr><td>'.htmlspecialchars((string)$r['injection_time']).'</td><td>'.htmlspecialchars((string)$r['factor_type']).'</td><td>'.htmlspecialchars((string)$r['injection_dosage']).'</td><td>'.htmlspecialchars((string)($r['post_injection_activity']??'--')).'</td><td>'.htmlspecialchars((string)($r['injection_site']??'--')).'</td><td>'.htmlspecialchars((string)($r['notes']??'')).'</td></tr>';
    }
    if ($rows==='') $rows='<tr><td colspan="6">无记录</td></tr>';
    $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>出血事件报告</title><style>body{font-family:Microsoft YaHei,sans-serif;padding:24px;color:#111}table{border-collapse:collapse;width:100%}th,td{border:1px solid #ddd;padding:8px;font-size:13px}th{background:#f3f4f6}</style></head><body>'
        .'<h2>出血事件报告</h2>'
        .'<p><strong>患者：</strong>'.htmlspecialchars((string)$patient['name']).'（ID: '.htmlspecialchars((string)$patient['id']).'）</p>'
        .'<p><strong>出血部位：</strong>'.htmlspecialchars((string)$payload['bleeding_site']).'</p>'
        .'<p><strong>出血时间：</strong>'.htmlspecialchars((string)$payload['bleeding_time']).'</p>'
        .'<h3>最近三日注射记录</h3><table><thead><tr><th>注射时间</th><th>因子类型</th><th>剂量</th><th>注射后活性</th><th>治疗类型</th><th>备注</th></tr></thead><tbody>'.$rows.'</tbody></table></body></html>';
    return saveReportHtml('bleeding_report',$html);
}

function writeSurgerySummaryHtml($payload) {
    $patient = $payload['patient']; $sourceType = $payload['source_type']??'manual'; $aiConfidence = $payload['ai_confidence']??0; $now = date('Y-m-d H:i:s');
    $extra = '';
    if (!empty($payload['diagnosis'])) $extra.='<div class="sec"><div class="st">三、诊断信息</div><div class="fg"><div class="f full"><div class="lb">术前诊断</div><div class="vl">'.htmlspecialchars((string)$payload['diagnosis']).'</div></div></div></div>';
    if (!empty($payload['anesthesia_method'])) $extra.='<div class="sec"><div class="st">四、麻醉信息</div><div class="fg"><div class="f"><div class="lb">麻醉方式</div><div class="vl">'.htmlspecialchars((string)$payload['anesthesia_method']).'</div></div></div></div>';
    if (!empty($payload['factor_type'])||!empty($payload['factor_replacement'])) $extra.='<div class="sec"><div class="st">五、因子替代治疗</div><div class="fg"><div class="f"><div class="lb">因子类型</div><div class="vl">'.htmlspecialchars((string)($payload['factor_type']??'--')).'</div></div><div class="f"><div class="lb">使用剂量</div><div class="vl">'.htmlspecialchars((string)($payload['factor_dosage']??'--')).'</div></div>'.(!empty($payload['factor_replacement'])?'<div class="f full"><div class="lb">替代方案</div><div class="vl">'.htmlspecialchars((string)$payload['factor_replacement']).'</div></div>':'').'</div></div>';
    if (!empty($payload['surgery_findings'])) $extra.='<div class="sec"><div class="st">六、术中所见</div><div class="fg"><div class="f full"><div class="vl">'.nl2br(htmlspecialchars((string)$payload['surgery_findings'])).'</div></div></div></div>';
    if (!empty($payload['post_op_plan'])) $extra.='<div class="sec"><div class="st">七、术后计划</div><div class="fg"><div class="f full"><div class="vl">'.nl2br(htmlspecialchars((string)$payload['post_op_plan'])).'</div></div></div></div>';
    $badge = $sourceType==='ocr' ? '<span class="badge badge-ai">AI 图像识别整理</span>'.($aiConfidence?' 置信度：'.$aiConfidence.'%':'') : '<span class="badge badge-manual">手动录入</span>';
    $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>手术病历报告</title><style>*{margin:0;padding:0;box-sizing:border-box}body{font-family:Microsoft YaHei,sans-serif;padding:24px;color:#1a1a1a;line-height:1.8}.rh{text-align:center;border-bottom:3px double #333;padding-bottom:16px;margin-bottom:24px}.rh h1{font-size:20px;letter-spacing:6px;margin-bottom:4px}.pi{display:grid;grid-template-columns:1fr 1fr;gap:6px;background:#f8f9fa;padding:12px;border-radius:6px;margin-bottom:20px;border-left:4px solid #1976d2}.pi .item{font-size:13px}.pi .lb{color:#888;font-size:11px}.pi .vl{font-weight:600}.sec{margin-bottom:16px}.st{font-size:15px;font-weight:700;color:#1976d2;border-left:4px solid #1976d2;padding-left:8px;margin-bottom:10px}.fg{display:grid;grid-template-columns:1fr 1fr;gap:8px 20px}.f{font-size:13px}.f .lb{color:#666;font-size:12px}.f .vl{font-weight:500;padding:2px 0;border-bottom:1px dotted #ccc;min-height:20px}.f.full{grid-column:1/-1}.badge{display:inline-block;font-size:11px;padding:2px 8px;border-radius:10px;color:#fff;vertical-align:middle}.badge-ai{background:linear-gradient(135deg,#667eea,#764ba2)}.badge-manual{background:#bbb;color:#555}.ft{margin-top:24px;padding-top:12px;border-top:1px solid #ddd;font-size:11px;color:#999;text-align:center}</style></head><body>'
        .'<div class="rh"><h1>手术病历报告</h1><div>'.$badge.'</div></div>'
        .'<div class="pi"><div class="item"><div class="lb">患者姓名</div><div class="vl">'.htmlspecialchars((string)$patient['name']).'</div></div><div class="item"><div class="lb">患者ID</div><div class="vl">'.htmlspecialchars((string)$patient['id']).'</div></div><div class="item"><div class="lb">血友病类型</div><div class="vl">'.($patient['hemophilia_type']?'血友病'.htmlspecialchars((string)$patient['hemophilia_type']).'型':'--').'</div></div><div class="item"><div class="lb">监测状态</div><div class="vl" style="color:#c62828;font-weight:700;">14日高风险监测中</div></div></div>'
        .'<div class="sec"><div class="st">一、手术基本信息</div><div class="fg"><div class="f"><div class="lb">手术日期</div><div class="vl">'.htmlspecialchars((string)$payload['surgery_date']).'</div></div><div class="f"><div class="lb">手术名称</div><div class="vl">'.htmlspecialchars((string)$payload['surgery_name']).'</div></div><div class="f"><div class="lb">手术医院</div><div class="vl">'.htmlspecialchars((string)$payload['hospital_name']).'</div></div><div class="f"><div class="lb">主刀医生</div><div class="vl">'.htmlspecialchars((string)$payload['surgeon_name']).'</div></div></div></div>'
        .'<div class="sec"><div class="st">二、术后评估</div><div class="fg"><div class="f"><div class="lb">疼痛等级</div><div class="vl">'.htmlspecialchars((string)$payload['pain_level']).'</div></div><div class="f"><div class="lb">监测截止</div><div class="vl">'.htmlspecialchars((string)($payload['high_risk_until']??'--')).'</div></div><div class="f full"><div class="lb">术后感受</div><div class="vl">'.nl2br(htmlspecialchars((string)$payload['post_op_feeling']?:'未记录')).'</div></div></div></div>'
        .$extra
        .'<div class="ft">报告生成时间：'.$now.' | 血友病管理系统 - 手术监测模块</div></body></html>';
    return saveReportHtml('surgery_report',$html);
}

function writeBleedingTreatmentReportHtml($payload) {
    $patient = $payload['patient'];
    $records = $payload['records'] ?? [];
    $targetJoints = $payload['target_joints'] ?? [];
    $isTargetJoint = $payload['is_target_joint'] ?? false;
    $isBleedingTreatment = $payload['is_bleeding_treatment'] ?? false;
    $patientId = trim($payload['patient_id'] ?? '');
    $analysisDays = intval($payload['analysis_days'] ?? 7);
    $now = date('Y-m-d H:i:s');

    $rows = '';
    foreach ($records as $r) {
        $site = htmlspecialchars((string)($r['bleeding_site'] ?? ''));
        $side = htmlspecialchars((string)($r['bleeding_side'] ?? ''));
        $siteDisplay = $side && $site ? ($side . $site) : ($site ?: '--');
        $activity = $r['post_injection_activity'] !== null ? htmlspecialchars((string)$r['post_injection_activity']).'%' : '--';
        $isTj = isset($r['is_target_joint']) && $r['is_target_joint'];
        $tjBadge = $isTj ? '<span style="background:rgba(181,74,64,.12);color:#b54a40;padding:2px 6px;border-radius:4px;font-size:11px;">靶关节</span>' : '';
        $rows .= '<tr><td>'.htmlspecialchars((string)$r['injection_time']).'</td><td>'.htmlspecialchars((string)$r['factor_type']).'</td><td>'.htmlspecialchars((string)$r['injection_dosage']).'</td><td>'.$activity.'</td><td>'.htmlspecialchars((string)($r['injection_site']??'--')).'</td><td>'.$siteDisplay.' '.$tjBadge.'</td><td>'.htmlspecialchars((string)($r['notes']??'')).'</td></tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="7">无记录</td></tr>';

    $tjRows = '';
    if (!empty($targetJoints)) {
        foreach ($targetJoints as $tj) {
            $pseudoBadge = intval($tj['is_pseudotumor'])===1 ? '<span style="background:rgba(122,90,115,.12);color:#7a5a73;padding:2px 6px;border-radius:4px;font-size:11px;">伴假瘤</span>' : '';
            $tjRows .= '<tr><td>'.htmlspecialchars((string)$tj['site_name']).'</td><td>'.intval($tj['bleeding_count_6m']).'次</td><td>'.$pseudoBadge.'</td></tr>';
        }
    } else {
        $tjRows = '<tr><td colspan="3" style="color:#999;">暂无靶关节记录</td></tr>';
    }

    $typeBadge = $isBleedingTreatment
        ? '<span style="background:rgba(61,116,91,.12);color:#3d745b;padding:3px 8px;border-radius:4px;font-size:12px;">出血后治疗 · 低风险</span>'
        : '<span style="background:#fef2f2;color:#991b1b;padding:3px 8px;border-radius:4px;font-size:12px;">自动检测出血 · 高风险</span>';
    $tjBanner = $isTargetJoint ? '<div style="background:#fef2f2;border-left:4px solid #dc2626;padding:10px 14px;border-radius:6px;margin-bottom:14px;color:#991b1b;font-size:13px;"><strong>靶关节预警：</strong>出血部位为已登记的靶关节，建议关注关节健康。</div>' : '';

    $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>出血治疗分析报告</title><style>'
        .'body{font-family:"Microsoft YaHei",sans-serif;padding:24px;color:#1a1a1a;line-height:1.8;max-width:960px;margin:0 auto}'
        .'table{border-collapse:collapse;width:100%;margin-bottom:16px}th,td{border:1px solid #e5e7eb;padding:8px;font-size:13px;text-align:left}th{background:#f9fafb;font-weight:600}'
        .'.section{margin-bottom:20px}.section-title{font-size:15px;font-weight:700;color:#1e40af;border-left:4px solid #3b82f6;padding-left:8px;margin-bottom:8px}'
        .'.patient-card{display:grid;grid-template-columns:1fr 1fr;gap:6px;background:#f0f9ff;padding:12px;border-radius:8px;margin-bottom:16px;border-left:4px solid #0284c7}.patient-card .item{font-size:13px}.patient-card .lb{color:#666}.patient-card .vl{font-weight:600}'
        .'.footer{margin-top:20px;padding-top:12px;border-top:1px solid #e5e7eb;font-size:11px;color:#999;text-align:center}'
        .'</style></head><body>'
        .'<h2>'.($isBleedingTreatment?'出血后治疗分析报告':'出血事件分析报告').'</h2>'
        .'<div style="display:flex;align-items:center;gap:10px;margin-bottom:14px;">'.$typeBadge.'</div>'
        .$tjBanner
        .'<div class="patient-card">'
        .'<div class="item"><div class="lb">患者姓名</div><div class="vl">'.htmlspecialchars((string)$patient['name']).'</div></div>'
        .'<div class="item"><div class="lb">患者ID</div><div class="vl">'.htmlspecialchars((string)$patient['id']).'</div></div>'
        .'<div class="item"><div class="lb">血友病类型</div><div class="vl">'.($patient['hemophilia_type']?'血友病'.htmlspecialchars((string)$patient['hemophilia_type']).'型':'--').'</div></div>'
        .'<div class="item"><div class="lb">分析范围</div><div class="vl">近'.$analysisDays.'日</div></div></div>'
        .'<div class="section"><div class="section-title">出血/注射记录明细</div>'
        .'<table><thead><tr><th>注射时间</th><th>因子类型</th><th>剂量(IU)</th><th>注射后活性</th><th>治疗类型</th><th>出血部位</th><th>备注</th></tr></thead><tbody>'.$rows.'</tbody></table></div>'
        .'<div class="section"><div class="section-title">已登记靶关节</div>'
        .'<table><thead><tr><th>部位</th><th>半年出血次数</th><th>假瘤</th></tr></thead><tbody>'.$tjRows.'</tbody></table></div>'
        .'<div class="footer">报告生成时间：'.$now.' | 血友病管理系统 - 风险监测模块</div>'
        .'</body></html>';

    return saveReportHtml('bleeding_treatment_analysis', $html);
}

function saveReportHtml($prefix, $html) {
    $dbgFile = __DIR__ . '/../uploads/ocr_debug.log';
    
    $baseDir = dirname(__DIR__).DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.'reports';
    
    @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [REPORT] saveReportHtml called prefix=$prefix baseDir=$baseDir htmlLen=" . strlen($html) . "\n", FILE_APPEND);
    
    if (!is_dir($baseDir)) {
        $mkResult = mkdir($baseDir,0777,true);
        @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [REPORT] mkdir result=" . ($mkResult ? 'OK' : 'FAIL') . " exists=" . (is_dir($baseDir) ? 'yes' : 'no') . "\n", FILE_APPEND);
        if (!$mkResult || !is_dir($baseDir)) {
            error_log('[REPORT] 无法创建报告目录: ' . $baseDir);
            // 返回一个占位 URL（即使文件写入失败）
            return 'http://localhost/api/report_view.php?file=placeholder.html';
        }
    }
    
    // 检查目录是否可写
    if (!is_writable($baseDir)) {
        @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [REPORT] ERROR: 目录不可写! $baseDir\n", FILE_APPEND);
        error_log('[REPORT] 报告目录不可写: ' . $baseDir);
        chmod($baseDir, 0777); // 尝试修复权限
    }
    
    $filename = $prefix.'_'.date('Ymd_His').'_'.bin2hex(random_bytes(4)).'.html';
    $fullPath = $baseDir.DIRECTORY_SEPARATOR.$filename;
    
    $writeResult = file_put_contents($fullPath, $html);
    
    @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | [REPORT] file_write result=" . ($writeResult !== false ? $writeResult : 'FALSE') 
        . " file=$filename exists=" . (file_exists($fullPath) ? 'yes' : 'no')
        . " size=" . ($writeResult !== false ? $writeResult : 0) . "\n", FILE_APPEND);
    
    if ($writeResult === false) {
        error_log('[REPORT] 无法写入报告文件: ' . $fullPath);
        // 尝试备用路径
        $altPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($altPath, $html);
    }
    
    $scheme = (!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme.'://'.$host.'/api/report_view.php?file='.rawurlencode($filename);
}

function deleteGeneratedReportFile($link) {
    $path = parse_url((string)$link, PHP_URL_PATH);
    $query = parse_url((string)$link, PHP_URL_QUERY);
    $queryParams = [];
    if ($query) parse_str($query, $queryParams);
    $filename = isset($queryParams['file']) ? basename((string)$queryParams['file']) : basename((string)$path);
    if ($filename === '' || !preg_match('/^[A-Za-z0-9_.-]+\.html$/', $filename)) return false;
    $base = realpath(dirname(__DIR__) . '/uploads/reports');
    $target = $base ? realpath($base . DIRECTORY_SEPARATOR . $filename) : false;
    if (!$base || !$target || strpos($target, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($target)) return false;
    return @unlink($target);
}
