<?php
/**
 * 注射记录PDF导出页面
 * GET /injection-activity/api/export_pdf.php?patient_id=1
 * 
 * 生成打印优化的HTML页面，浏览器可直接"打印为PDF"
 */

$patientId = isset($_GET['patient_id']) ? trim($_GET['patient_id']) : '';

if (empty($patientId)) {
    die('患者ID无效');
}

// 引入配置
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
    require_once __DIR__ . '/../../api/includes/security.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
    require_once __DIR__ . '/../../../api/includes/security.php';
}

$token = trim((string)($_GET['token'] ?? ''));
if ($token !== '') {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
}
$auth = requireAuth();
$GLOBALS['CURRENT_AUTH'] = $auth;

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patientId);

    // 覆盖 config.php 中的 JSON Content-Type，本页面输出 HTML
    header('Content-Type: text/html; charset=utf-8');

    // 获取患者信息
    $stmt = $db->prepare("
        SELECT id, name, phone, age, gender, weight, hemophilia_type, 
               half_life, baseline_activity, recovery_rate, inhibitor
        FROM patients WHERE id = ?
    ");
    $stmt->execute([$patientId]);
    $patient = $stmt->fetch();

    if (!$patient) {
        die('患者不存在');
    }

    // 获取注射记录
    $stmt2 = $db->prepare("
        SELECT injection_time, injection_dosage, factor_type, 
               post_injection_activity, injection_site, notes
        FROM injection_records
        WHERE patient_id = ?
        ORDER BY injection_time DESC
    ");
    $stmt2->execute([$patientId]);
    $records = $stmt2->fetchAll();

} catch (PDOException $e) {
    die('数据库错误: ' . $e->getMessage());
}

// 患者数据
$pName = htmlspecialchars($patient['name']);
$pAge = is_scalar($patient['age'] ?? null) ? intval($patient['age']) : '-';
$pGender = $patient['gender'] === 'male' ? '男' : ($patient['gender'] === 'female' ? '女' : '-');
$pWeight = $patient['weight'] ? floatval($patient['weight']) : '-';
$pType = $patient['hemophilia_type'] ? '血友病' . $patient['hemophilia_type'] : '-';
$pHalfLife = $patient['half_life'] ? floatval($patient['half_life']) : '-';
$pBaseline = $patient['baseline_activity'] ? floatval($patient['baseline_activity']) : '-';
$pRecovery = $patient['recovery_rate'] ? floatval($patient['recovery_rate']) : '-';
$pInhibitor = $patient['inhibitor'] ? '有' : '无';

// 统计数据
$totalRecords = count($records);
$totalDosage = 0;
foreach ($records as $r) {
    $totalDosage += floatval($r['injection_dosage']);
}
$avgActivity = $totalRecords > 0 
    ? round(array_sum(array_map(function($r) { return floatval($r['post_injection_activity']); }, $records)) / $totalRecords, 1) 
    : 0;

// 生成日期
$exportDate = date('Y年m月d日 H:i');

// 最近一次注射
$lastInjection = $totalRecords > 0 ? $records[0]['injection_time'] : '无记录';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>注射记录报告 - <?= $pName ?></title>
    <style>
        @page {
            size: A4;
            margin: 15mm 10mm;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: 'Microsoft YaHei', 'PingFang SC', 'Noto Sans SC', sans-serif;
            color: #333;
            font-size: 12px;
            line-height: 1.6;
            padding: 20px;
            max-width: 210mm;
            margin: 0 auto;
        }

        /* 报告头部 */
        .report-header {
            text-align: center;
            border-bottom: 2px solid #667eea;
            padding-bottom: 16px;
            margin-bottom: 20px;
        }
        .report-header h1 {
            font-size: 20px;
            color: #667eea;
            margin-bottom: 4px;
        }
        .report-header .subtitle {
            font-size: 11px;
            color: #999;
        }

        /* 患者信息卡片 */
        .patient-card {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 0;
            border: 1px solid #e8ecf1;
            border-radius: 8px;
            overflow: hidden;
            margin-bottom: 20px;
        }
        .patient-card .info-cell {
            padding: 10px 12px;
            border-right: 1px solid #e8ecf1;
            border-bottom: 1px solid #e8ecf1;
        }
        .patient-card .info-cell:nth-child(4n) { border-right: none; }
        .patient-card .info-cell:nth-child(n+5) { border-bottom: none; }
        .info-cell .label {
            font-size: 10px;
            color: #999;
            margin-bottom: 2px;
        }
        .info-cell .value {
            font-size: 13px;
            font-weight: 600;
            color: #2c3e50;
        }

        /* 统计卡片 */
        .stats-row {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
            margin-bottom: 20px;
        }
        .stat-card {
            background: #f8f9fa;
            border-radius: 6px;
            padding: 12px;
            text-align: center;
        }
        .stat-card .stat-value {
            font-size: 18px;
            font-weight: 700;
            color: #667eea;
        }
        .stat-card .stat-label {
            font-size: 10px;
            color: #999;
        }

        /* 记录表格 */
        .records-title {
            font-size: 14px;
            font-weight: 600;
            margin-bottom: 10px;
            color: #333;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
            font-size: 11px;
        }
        thead th {
            background: #667eea;
            color: white;
            padding: 8px 10px;
            text-align: center;
            font-weight: 500;
            font-size: 10px;
        }
        thead th:first-child { border-radius: 6px 0 0 0; }
        thead th:last-child { border-radius: 0 6px 0 0; }

        tbody td {
            padding: 7px 10px;
            border-bottom: 1px solid #f0f0f0;
            text-align: center;
        }
        tbody tr:nth-child(even) { background: #fafbfc; }
        tbody tr:hover { background: #f0f4ff; }

        .notes-cell {
            text-align: left;
            max-width: 180px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        /* 页脚 */
        .report-footer {
            margin-top: 30px;
            padding-top: 12px;
            border-top: 1px solid #e8ecf1;
            display: flex;
            justify-content: space-between;
            font-size: 10px;
            color: #aaa;
        }

        /* 无记录 */
        .no-records {
            text-align: center;
            padding: 40px;
            color: #999;
            font-size: 14px;
        }

        /* 打印按钮 */
        .print-btn {
            position: fixed;
            bottom: 30px;
            right: 30px;
            background: #667eea;
            color: white;
            border: none;
            padding: 12px 24px;
            border-radius: 8px;
            font-size: 14px;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(102,126,234,0.4);
        }
        .print-btn:hover { background: #5a6fd6; }

        @media print {
            .print-btn { display: none !important; }
            body { padding: 0; }
        }
    </style>
</head>
<body>
    <button class="print-btn" onclick="window.print()">
        <i class="fas fa-file-pdf"></i> 打印/保存为PDF
    </button>

    <!-- 报告头部 -->
    <div class="report-header">
        <h1><i class="fas fa-syringe"></i> 注射记录报告</h1>
        <div class="subtitle">血友病管理系统 | 导出时间: <?= $exportDate ?></div>
    </div>

    <!-- 患者信息 -->
    <div class="patient-card">
        <div class="info-cell">
            <div class="label">姓名</div>
            <div class="value"><?= $pName ?></div>
        </div>
        <div class="info-cell">
            <div class="label">性别/年龄</div>
            <div class="value"><?= $pGender ?> / <?= $pAge ?>岁</div>
        </div>
        <div class="info-cell">
            <div class="label">血友病类型</div>
            <div class="value"><?= $pType ?></div>
        </div>
        <div class="info-cell">
            <div class="label">体重</div>
            <div class="value"><?= $pWeight ?> kg</div>
        </div>
        <div class="info-cell">
            <div class="label">半衰期</div>
            <div class="value"><?= $pHalfLife ?> h</div>
        </div>
        <div class="info-cell">
            <div class="label">基础活性</div>
            <div class="value"><?= $pBaseline ?> %</div>
        </div>
        <div class="info-cell">
            <div class="label">回收率</div>
            <div class="value"><?= $pRecovery ?> %</div>
        </div>
        <div class="info-cell">
            <div class="label">抗体</div>
            <div class="value"><?= $pInhibitor ?></div>
        </div>
    </div>

    <!-- 统计 -->
    <div class="stats-row">
        <div class="stat-card">
            <div class="stat-value"><?= $totalRecords ?></div>
            <div class="stat-label">总注射次数</div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?= number_format($totalDosage) ?></div>
            <div class="stat-label">累计用量 (IU)</div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?= $avgActivity ?>%</div>
            <div class="stat-label">平均注射后活性</div>
        </div>
    </div>

    <!-- 注射记录表 -->
    <div class="records-title">
        <i class="fas fa-list-alt"></i> 注射记录明细（共 <?= $totalRecords ?> 条）
        &nbsp;&nbsp;|&nbsp;&nbsp;
        最近注射: <?= htmlspecialchars($lastInjection) ?>
    </div>

    <?php if ($totalRecords > 0): ?>
    <table>
        <thead>
            <tr>
                <th>序号</th>
                <th>注射时间</th>
                <th>剂量 (IU)</th>
                <th>因子类型</th>
                <th>注射后活性 (%)</th>
                <th>注射方式</th>
                <th>备注</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($records as $i => $r): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= htmlspecialchars($r['injection_time']) ?></td>
                <td><?= number_format(floatval($r['injection_dosage'])) ?></td>
                <td><?= htmlspecialchars($r['factor_type']) ?></td>
                <td><?= floatval($r['post_injection_activity']) ?></td>
                <td><?= htmlspecialchars($r['injection_site']) ?></td>
                <td class="notes-cell"><?= htmlspecialchars($r['notes'] ?: '-') ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?>
    <div class="no-records">
        <i class="fas fa-inbox" style="font-size:32px;display:block;margin-bottom:10px;"></i>
        暂无注射记录
    </div>
    <?php endif; ?>

    <!-- 页脚 -->
    <div class="report-footer">
        <span>本报告由血友病管理系统自动生成，仅供参考</span>
        <span>如有疑问请咨询您的主治医生</span>
    </div>
</body>
</html>
