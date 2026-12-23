<?php
/**
 * 低风险出血事件报告 API
 * 
 * 功能：
 * 1. generate - 生成低风险出血事件HTML报告（出血后治疗时自动调用）
 * 2. list - 获取报告列表
 * 3. view - 查看/重新获取报告内容
 */

require_once 'config.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($method) {
    case 'GET':
        switch ($action) {
            case 'list':
                listReports();
                break;
            case 'view':
                viewReport();
                break;
            default:
                jsonResponse(false, null, '未知操作');
        }
        break;
    case 'POST':
        switch ($action) {
            case 'generate':
                $data = json_decode(file_get_contents('php://input'), true);
                generateReport($data);
                break;
            default:
                jsonResponse(false, null, '未知操作');
        }
        break;
    default:
        jsonResponse(false, null, '不支持的请求方法');
}

// ============================================================
// 数据库表初始化
// ============================================================
function ensureBleedingReportsTable($db) {
    $db->exec("
        CREATE TABLE IF NOT EXISTS bleeding_event_reports (
            id INT AUTO_INCREMENT PRIMARY KEY,
            patient_id VARCHAR(11) NOT NULL,
            injection_record_id INT NOT NULL,
            report_link VARCHAR(500) NOT NULL,
            report_type ENUM('low_risk_bleeding','auto_detected') NOT NULL DEFAULT 'low_risk_bleeding',
            bleeding_site VARCHAR(50) DEFAULT NULL,
            bleeding_side VARCHAR(10) DEFAULT NULL,
            factor_type VARCHAR(20) DEFAULT NULL,
            injection_dosage DECIMAL(10,2) DEFAULT NULL,
            post_injection_activity DECIMAL(5,2) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_patient (patient_id),
            KEY idx_injection (injection_record_id),
            KEY idx_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

// ============================================================
// 生成低风险出血事件报告
// ============================================================
function generateReport($data) {
    $patientId = trim($data['patient_id'] ?? '');
    $recordId = intval($data['injection_record_id'] ?? 0);

    if (empty($patientId) || $recordId <= 0) {
        jsonResponse(false, null, 'patient_id 和 injection_record_id 必填');
    }

    $db = getDBConnection();
    assertPatientResourceAccess($db, $patientId);
    ensureBleedingReportsTable($db);

    try {
        // 获取患者信息
        $stmt = $db->prepare("SELECT id, name, age, gender, hemophilia_type, baseline_activity, weight, half_life, recovery_rate, inhibitor FROM patients WHERE id = ?");
        $stmt->execute([$patientId]);
        $patient = $stmt->fetch();
        if (!$patient) {
            jsonResponse(false, null, '患者不存在');
        }

        // 获取当前出血注射记录
        $stmt = $db->prepare("SELECT * FROM injection_records WHERE id = ? AND patient_id = ?");
        $stmt->execute([$recordId, $patientId]);
        $currentRecord = $stmt->fetch();
        if (!$currentRecord) {
            jsonResponse(false, null, '注射记录不存在');
        }

        // 获取最近10次注射记录（含当前记录）
        $stmt = $db->prepare("SELECT ir.*, p.name as patient_name FROM injection_records ir JOIN patients p ON ir.patient_id = p.id WHERE ir.patient_id = ? ORDER BY ir.injection_time DESC LIMIT 10");
        $stmt->execute([$patientId]);
        $recentRecords = $stmt->fetchAll();

        // 生成HTML报告
        $reportLink = writeLowRiskBleedingReport([
            'patient' => $patient,
            'current_record' => $currentRecord,
            'recent_records' => $recentRecords
        ]);

        // 保存报告记录到数据库
        $stmt = $db->prepare("INSERT INTO bleeding_event_reports (patient_id, injection_record_id, report_link, report_type, bleeding_site, bleeding_side, factor_type, injection_dosage, post_injection_activity) VALUES (?, ?, ?, 'low_risk_bleeding', ?, ?, ?, ?, ?)");
        $stmt->execute([
            $patientId,
            $recordId,
            $reportLink,
            $currentRecord['bleeding_site'] ?? null,
            $currentRecord['bleeding_side'] ?? null,
            $currentRecord['factor_type'] ?? null,
            $currentRecord['injection_dosage'] ?? null,
            $currentRecord['post_injection_activity'] ?? null
        ]);

        jsonResponse(true, [
            'report_id' => $db->lastInsertId(),
            'report_link' => $reportLink
        ], '报告生成成功');

    } catch (PDOException $e) {
        jsonResponse(false, null, '生成报告失败: ' . $e->getMessage());
    }
}

// ============================================================
// 获取报告列表
// ============================================================
function listReports() {
    $db = getDBConnection();
    ensureBleedingReportsTable($db);

    $page = (int)($_GET['page'] ?? 1);
    $pageSize = (int)($_GET['page_size'] ?? 20);
    $offset = ($page - 1) * $pageSize;
    $patientId = trim($_GET['patient_id'] ?? '');
    $reportType = trim($_GET['report_type'] ?? '');
    $keyword = trim($_GET['keyword'] ?? '');

    try {
        $where = "WHERE 1=1";
        $params = [];

        if ($patientId) {
            $where .= " AND r.patient_id = ?";
            $params[] = $patientId;
        }
        if ($reportType) {
            $where .= " AND r.report_type = ?";
            $params[] = $reportType;
        }
        // 支持按姓名或手机号搜索
        if ($keyword) {
            $where .= " AND (p.name LIKE ? OR p.phone LIKE ?)";
            $params[] = '%' . $keyword . '%';
            $params[] = '%' . $keyword . '%';
        }

        // 获取总数
        $countFrom = "bleeding_event_reports r";
        if ($keyword) $countFrom .= " JOIN patients p ON r.patient_id = p.id";
        $countSql = "SELECT COUNT(*) as total FROM $countFrom $where";
        $countStmt = $db->prepare($countSql);
        $countStmt->execute($params);
        $total = $countStmt->fetch()['total'];

        // 获取列表
        $dataSql = "SELECT r.*, p.name as patient_name, p.age, p.hemophilia_type 
                    FROM bleeding_event_reports r 
                    JOIN patients p ON r.patient_id = p.id 
                    $where ORDER BY r.created_at DESC LIMIT $pageSize OFFSET $offset";
        $stmt = $db->prepare($dataSql);
        $stmt->execute($params);
        $reports = $stmt->fetchAll();

        jsonResponse(true, [
            'list' => $reports,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize
        ]);

    } catch (PDOException $e) {
        jsonResponse(false, null, '获取报告列表失败: ' . $e->getMessage());
    }
}

// ============================================================
// 查看报告
// ============================================================
function viewReport() {
    $reportId = (int)($_GET['id'] ?? 0);
    if ($reportId <= 0) {
        jsonResponse(false, null, '报告ID必填');
    }

    $db = getDBConnection();
    $stmt = $db->prepare("SELECT * FROM bleeding_event_reports WHERE id = ?");
    $stmt->execute([$reportId]);
    $report = $stmt->fetch();

    if (!$report) {
        jsonResponse(false, null, '报告不存在');
    }

    jsonResponse(true, $report);
}

// ============================================================
// 生成低风险出血事件HTML报告
// ============================================================
function writeLowRiskBleedingReport($payload) {
    $patient = $payload['patient'];
    $current = $payload['current_record'];
    $records = $payload['recent_records'];
    $now = date('Y-m-d H:i:s');

    $genderText = ($patient['gender'] === 'male') ? '男' : '女';
    $hemoType = $patient['hemophilia_type'] ? '血友病' . htmlspecialchars((string)$patient['hemophilia_type']) . '型' : '--';
    $bleedingSite = htmlspecialchars((string)($current['bleeding_site'] ?? '--'));
    $bleedingSide = htmlspecialchars((string)($current['bleeding_side'] ?? ''));
    $bleedingDisplay = $bleedingSide ? ($bleedingSide . $bleedingSite) : $bleedingSite;
    $currentActivity = $current['post_injection_activity'] !== null ? htmlspecialchars((string)$current['post_injection_activity']) . '%' : '--';
    $currentDosage = htmlspecialchars((string)$current['injection_dosage']);
    $factorType = htmlspecialchars((string)$current['factor_type']);

    // 因子类型中文映射
    $factorLabel = $factorType;
    if ($factorType === 'VIII_RECOMB') $factorLabel = 'VIII因子（重组）';
    elseif ($factorType === 'IX_RECOMB') $factorLabel = 'IX因子（重组）';
    elseif ($factorType === 'VIII') $factorLabel = 'VIII因子';
    elseif ($factorType === 'IX') $factorLabel = 'IX因子';
    elseif ($factorType === 'VWF') $factorLabel = 'VWF';

    // 构建最近10次注射记录表格
    $rows = '';
    foreach ($records as $i => $r) {
        $isCurrent = (intval($r['id']) === intval($current['id']));
        $rowStyle = $isCurrent ? 'style="background:rgba(165,101,36,.12);font-weight:600;"' : '';
        $mark = $isCurrent ? '<span style="background:#f97316;color:#fff;padding:1px 6px;border-radius:3px;font-size:10px;margin-left:4px;">本次</span>' : '';
        $site = htmlspecialchars((string)($r['bleeding_site'] ?? ''));
        $side = htmlspecialchars((string)($r['bleeding_side'] ?? ''));
        $siteD = ($side && $site) ? ($side . $site) : (($r['injection_site'] === '出血后治疗' && !$site) ? '未记录' : ($site ?: '--'));
        $act = $r['post_injection_activity'] !== null ? htmlspecialchars((string)$r['post_injection_activity']) . '%' : '--';
        $fType = htmlspecialchars((string)$r['factor_type']);
        $fLabel = $fType;
        if ($fType === 'VIII_RECOMB') $fLabel = 'VIII(重组)';
        elseif ($fType === 'IX_RECOMB') $fLabel = 'IX(重组)';

        $rows .= '<tr ' . $rowStyle . '>'
            . '<td>' . ($i + 1) . '</td>'
            . '<td>' . htmlspecialchars((string)$r['injection_time']) . $mark . '</td>'
            . '<td>' . $fLabel . '</td>'
            . '<td>' . htmlspecialchars((string)$r['injection_dosage']) . '</td>'
            . '<td>' . $act . '</td>'
            . '<td>' . htmlspecialchars((string)($r['injection_site'] ?? '--')) . '</td>'
            . '<td>' . $siteD . '</td>'
            . '<td>' . htmlspecialchars((string)($r['notes'] ?? '')) . '</td>'
            . '</tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="8">无记录</td></tr>';

    // 计算出血频率统计
    $bleedingCount = 0;
    foreach ($records as $r) {
        if ($r['injection_site'] === '出血后治疗') $bleedingCount++;
    }

    $html = '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">'
        . '<title>低风险出血事件报告 - ' . htmlspecialchars((string)$patient['name']) . '</title>'
        . '<style>'
        . 'body{font-family:"Microsoft YaHei","PingFang SC",sans-serif;padding:20px 24px;color:#1a1a1a;line-height:1.7;max-width:1000px;margin:0 auto;background:#fafafa}'
        . '.report-header{background:linear-gradient(135deg,#1e40af,#3b82f6);color:#fff;padding:20px 24px;border-radius:12px;margin-bottom:20px}'
        . '.report-header h1{margin:0;font-size:20px;font-weight:700}'
        . '.report-header .meta{margin-top:6px;font-size:12px;opacity:0.85}'
        . '.report-header .type-badge{display:inline-block;background:rgba(255,255,255,0.2);padding:3px 10px;border-radius:20px;font-size:12px;margin-top:8px}'
        . '.patient-info{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;background:#fff;padding:16px 20px;border-radius:10px;margin-bottom:20px;box-shadow:0 1px 3px rgba(0,0,0,0.08);border-left:4px solid #3b82f6}'
        . '.info-item{font-size:13px}.info-label{color:#6b7280;font-size:12px}.info-value{font-weight:600;color:#111;margin-top:2px}'
        . '.section{background:#fff;padding:16px 20px;border-radius:10px;margin-bottom:16px;box-shadow:0 1px 3px rgba(0,0,0,0.08)}'
        . '.section-title{font-size:15px;font-weight:700;color:#1e40af;border-left:4px solid #3b82f6;padding-left:10px;margin-bottom:12px}'
        . 'table{width:100%;border-collapse:collapse;font-size:13px}'
        . 'th{background:#f8fafc;padding:10px 12px;text-align:left;font-weight:600;border-bottom:2px solid #e2e8f0;white-space:nowrap}'
        . 'td{padding:8px 12px;border-bottom:1px solid #f1f5f9}'
        . 'tr:hover{background:#f8fafc}'
        . '.bleeding-highlight{background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:14px 18px;margin-bottom:16px}'
        . '.bleeding-highlight .title{font-weight:700;color:#c2410c;font-size:14px;margin-bottom:4px}'
        . '.stat-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:16px}'
        . '.stat-card{background:#f0f9ff;padding:14px;border-radius:8px;text-align:center;border:1px solid #bae6fd}'
        . '.stat-card .num{font-size:22px;font-weight:700;color:#0369a1}.stat-card .lbl{font-size:12px;color:#64748b;margin-top:2px}'
        . '.footer{margin-top:24px;padding-top:12px;border-top:1px solid #e5e7eb;font-size:11px;color:#9ca3af;text-align:center}'
        . '@media print{body{background:#fff;padding:0}.section,.patient-info{box-shadow:none;border:1px solid #e5e7eb}}'
        . '</style></head><body>'

        // 报告头部
        . '<div class="report-header">'
        . '<h1><i class="fas fa-file-medical-alt"></i> 低风险出血事件报告</h1>'
        . '<div class="meta">报告编号：BR-' . date('Ymd') . '-' . str_pad(strval($current['id']), 5, '0', STR_PAD_LEFT) . ' | 生成时间：' . $now . '</div>'
        . '<div class="type-badge"><i class="fas fa-check-circle"></i> 出血后治疗 - 低风险</div>'
        . '</div>'

        // 患者信息
        . '<div class="patient-info">'
        . '<div class="info-item"><div class="info-label">患者姓名</div><div class="info-value">' . htmlspecialchars((string)$patient['name']) . '</div></div>'
        . '<div class="info-item"><div class="info-label">年龄</div><div class="info-value">' . htmlspecialchars((string)$patient['age']) . '岁 (' . $genderText . ')</div></div>'
        . '<div class="info-item"><div class="info-label">血友病类型</div><div class="info-value">' . $hemoType . '</div></div>'
        . '<div class="info-item"><div class="info-label">基础活性</div><div class="info-value">' . htmlspecialchars((string)$patient['baseline_activity']) . '%</div></div>'
        . '<div class="info-item"><div class="info-label">体重</div><div class="info-value">' . htmlspecialchars((string)$patient['weight']) . ' kg</div></div>'
        . '<div class="info-item"><div class="info-label">抑制物</div><div class="info-value">' . ($patient['inhibitor'] ? '<span style="color:#dc2626;">阳性</span>' : '阴性') . '</div></div>'
        . '</div>'

        // 本次出血事件高亮
        . '<div class="bleeding-highlight">'
        . '<div class="title"><i class="fas fa-exclamation-triangle"></i> 本次出血事件</div>'
        . '<div style="font-size:13px;color:#78350f;">'
        . '出血部位：<strong>' . $bleedingDisplay . '</strong> | '
        . '因子类型：<strong>' . $factorLabel . '</strong> | '
        . '注射剂量：<strong>' . $currentDosage . ' IU</strong> | '
        . '注射后活性：<strong>' . $currentActivity . '</strong> | '
        . '注射时间：' . htmlspecialchars((string)$current['injection_time'])
        . '</div></div>'

        // 统计卡片
        . '<div class="stat-grid">'
        . '<div class="stat-card"><div class="num">' . count($records) . '</div><div class="lbl">近10次注射记录</div></div>'
        . '<div class="stat-card"><div class="num">' . $bleedingCount . '</div><div class="lbl">其中出血后治疗次数</div></div>'
        . '<div class="stat-card"><div class="num">' . $currentActivity . '</div><div class="lbl">本次注射后活性</div></div>'
        . '</div>'

        // 最近10次注射记录
        . '<div class="section">'
        . '<div class="section-title"><i class="fas fa-history"></i> 最近10次注射记录</div>'
        . '<table><thead><tr>'
        . '<th>#</th><th>注射时间</th><th>因子类型</th><th>剂量(IU)</th><th>注射后活性</th><th>治疗类型</th><th>出血部位</th><th>备注</th>'
        . '</tr></thead><tbody>' . $rows . '</tbody></table>'
        . '</div>'

        // 页脚
        . '<div class="footer">本报告由血友病管理系统自动生成 | 报告生成时间：' . $now . ' | 仅供医疗参考</div>'
        . '</body></html>';

    return saveReportHtml('low_risk_bleeding', $html);
}

// ============================================================
// 保存HTML报告文件并返回链接（复用 risk_monitoring 中的逻辑）
// ============================================================
function saveReportHtml($prefix, $html) {
    $baseDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'reports';
    if (!is_dir($baseDir)) mkdir($baseDir, 0777, true);
    $filename = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.html';
    file_put_contents($baseDir . DIRECTORY_SEPARATOR . $filename, $html);
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . '/api/report_view.php?file=' . rawurlencode($filename);
}
