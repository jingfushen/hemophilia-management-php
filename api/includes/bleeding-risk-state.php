<?php
/**
 * 注射记录派生风险状态。
 *
 * 所有注射记录入口在写入、修改或删除后调用本文件，保证出血预警、
 * 抑制物风险和自动靶关节记录都由当前的注射记录重新计算。
 */

function bleedingRiskPatientIdentifiers(PDO $db, $patientId) {
    $patientId = trim((string)$patientId);
    if ($patientId === '') {
        throw new InvalidArgumentException('患者ID不能为空');
    }

    $stmt = $db->prepare('SELECT id, phone FROM patients WHERE id = ? OR phone = ? LIMIT 1');
    $stmt->execute([$patientId, $patientId]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    return array_values(array_unique(array_filter([
        $patientId,
        isset($patient['id']) ? (string)$patient['id'] : '',
        isset($patient['phone']) ? (string)$patient['phone'] : '',
    ], function ($value) {
        return $value !== '';
    })));
}

function bleedingRiskCanonicalPatientId(PDO $db, $patientId) {
    $identifiers = bleedingRiskPatientIdentifiers($db, $patientId);
    $stmt = $db->prepare('SELECT id FROM patients WHERE id = ? OR phone = ? LIMIT 1');
    $stmt->execute([(string)$patientId, (string)$patientId]);
    $resolved = $stmt->fetchColumn();
    return $resolved !== false && $resolved !== null && $resolved !== '' ? (string)$resolved : $identifiers[0];
}

function syncBleedingSourceAlert(PDO $db, $patientId, $recordId) {
    $identifiers = bleedingRiskPatientIdentifiers($db, $patientId);
    $patientId = bleedingRiskCanonicalPatientId($db, $patientId);
    $recordId = (int)$recordId;
    if ($recordId <= 0) return;

    $placeholders = implode(',', array_fill(0, count($identifiers), '?'));

    $recordStmt = $db->prepare(
        "SELECT id, patient_id, injection_time, injection_dosage, post_injection_activity,
                injection_site, bleeding_site, bleeding_side, notes
         FROM injection_records
         WHERE id = ? AND patient_id IN ({$placeholders})
         LIMIT 1"
    );
    $recordStmt->execute(array_merge([$recordId], $identifiers));
    $record = $recordStmt->fetch(PDO::FETCH_ASSOC);

    // 保留已生成报告的链接；更新记录本身不应让报告入口消失。
    $linkStmt = $db->prepare(
        "SELECT html_link FROM risk_alerts
         WHERE source = 'auto_bleeding' AND source_record_id = ?
         ORDER BY id DESC LIMIT 1"
    );
    $linkStmt->execute([$recordId]);
    $htmlLink = $linkStmt->fetchColumn() ?: null;

    $deleteStmt = $db->prepare(
        "DELETE FROM risk_alerts WHERE source = 'auto_bleeding' AND source_record_id = ?"
    );
    $deleteStmt->execute([$recordId]);

    if (!$record) return;

    $isBleedingTreatment = in_array(($record['injection_site'] ?? ''), ['出血后治疗', 'bleeding_treatment'], true);
    $hasBleedingSite = trim((string)($record['bleeding_site'] ?? '')) !== '';
    if (!$isBleedingTreatment && !$hasBleedingSite) return;

    $siteDisplay = trim((string)($record['bleeding_side'] ?? ''))
        . (trim((string)($record['bleeding_site'] ?? '')) ?: '未记录部位');
    $title = $isBleedingTreatment
        ? '出血后治疗记录 - ' . $siteDisplay
        : '出血相关记录 - ' . $siteDisplay;
    $content = '患者' . $siteDisplay . '出血后治疗，注射剂量：'
        . (float)$record['injection_dosage'] . ' IU，注射后活性：'
        . (float)$record['post_injection_activity'] . '%。';
    if (!empty($record['notes'])) $content .= ' 备注：' . $record['notes'];

    $insertStmt = $db->prepare(
        "INSERT INTO risk_alerts
         (patient_id, risk_type, risk_level, title, content, html_link, status, source, source_record_id)
         VALUES (?, ?, 'medium', ?, ?, ?, 'open', 'auto_bleeding', ?)"
    );
    $insertStmt->execute([
        $patientId,
        $isBleedingTreatment ? 'bleeding_treatment' : 'bleeding_event',
        $title,
        $content,
        $htmlLink,
        $recordId,
    ]);
}

function rebuildBleedingDerivedState(PDO $db, $patientId) {
    $identifiers = bleedingRiskPatientIdentifiers($db, $patientId);
    $patientId = bleedingRiskCanonicalPatientId($db, $patientId);
    $placeholders = implode(',', array_fill(0, count($identifiers), '?'));

    // 仅清理由注射记录自动分析生成的数据，绝不删除医生或患者手工记录。
    $db->prepare(
        "DELETE FROM risk_alerts
         WHERE patient_id IN ({$placeholders}) AND source = 'bleeding_auto_analysis'
           AND risk_type IN ('suspected_inhibitor_risk', 'target_joint_risk')"
    )->execute($identifiers);
    $db->prepare(
        "DELETE FROM target_joint_records
         WHERE patient_id IN ({$placeholders}) AND notes LIKE '系统自动标注：%'"
    )->execute($identifiers);

    $countStmt = $db->prepare(
        "SELECT COUNT(*) FROM injection_records
         WHERE patient_id IN ({$placeholders}) AND injection_site IN ('出血后治疗', 'bleeding_treatment')
           AND injection_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)
           AND injection_time <= NOW()"
    );
    $countStmt->execute($identifiers);
    $count30d = (int)$countStmt->fetchColumn();

    if ($count30d > 4) {
        $title = '疑似抑制物风险 - 30天出血' . $count30d . '次';
        $content = "系统自动分析：该患者近30天内共发生{$count30d}次出血事件（阈值：4次），"
            . '频繁出血可能提示抑制物产生风险，建议进行抑制物检测并评估治疗方案。';
        $db->prepare(
            "INSERT INTO risk_alerts
             (patient_id, risk_type, risk_level, title, content, status, source)
             VALUES (?, 'suspected_inhibitor_risk', 'high', ?, ?, 'open', 'bleeding_auto_analysis')"
        )->execute([$patientId, $title, $content]);
    }

    // 靶关节只统计有明确左右侧的六类关节；肌肉/髂腰肌出血不能归类为关节。
    $siteStmt = $db->prepare(
        "SELECT bleeding_side, bleeding_site, COUNT(*) AS cnt
         FROM injection_records
         WHERE patient_id IN ({$placeholders}) AND injection_site IN ('出血后治疗', 'bleeding_treatment')
           AND bleeding_side IN ('左', '右')
           AND bleeding_site IN ('肩', '肘', '腕', '髋', '膝', '踝')
           AND injection_time >= DATE_SUB(NOW(), INTERVAL 180 DAY)
           AND injection_time <= NOW()
         GROUP BY bleeding_side, bleeding_site
         HAVING cnt >= 3"
    );
    $siteStmt->execute($identifiers);
    $sites = $siteStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($sites as $site) {
        $siteDisplay = trim((string)($site['bleeding_side'] ?? ''))
            . trim((string)($site['bleeding_site'] ?? ''));
        $count = (int)$site['cnt'];
        if ($siteDisplay === '' || $count < 3) continue;

        $notes = "系统自动标注：近180天内该部位出血{$count}次（阈值：≥3次），自动识别为靶关节。";
        $db->prepare(
            "INSERT INTO target_joint_records
             (patient_id, site_name, bleeding_count_6m, is_pseudotumor, notes)
             VALUES (?, ?, ?, 0, ?)"
        )->execute([$patientId, $siteDisplay, $count, $notes]);

        $title = '疑似靶关节 - ' . $siteDisplay;
        $content = "系统自动分析：该患者近180天内「{$siteDisplay}」共出血{$count}次（阈值：≥3次）。"
            . '已自动标注为靶关节记录，建议进行影像学评估并制定预防性治疗方案。';
        $db->prepare(
            "INSERT INTO risk_alerts
             (patient_id, risk_type, risk_level, title, content, status, source)
             VALUES (?, 'target_joint_risk', 'medium', ?, ?, 'open', 'bleeding_auto_analysis')"
        )->execute([$patientId, $title, $content]);
    }
}
