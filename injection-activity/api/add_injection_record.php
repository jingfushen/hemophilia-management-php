<?php
/**
 * 添加注射记录 API
 * POST /api/add_injection_record.php
 * 
 * 请求参数:
 * - patient_id: 患者ID（必填）
 * - injection_time: 注射时间（必填，格式：Y-m-d H:i:s）
 * - injection_dosage: 注射剂量（必填，单位：IU）
 * - factor_type: 因子类型（必填，VIII/VIII_RECOMB/IX/IX_RECOMB/VWF）
 * - post_injection_activity: 注射后活性（必填）
 * - injection_site: 注射部位/原因（必填）
 * - notes: 备注（可选）
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "记录添加成功",
 *   "data": {
 *     "id": 1
 *   }
 * }
 */

// 动态确定 config.php 路径
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
    require_once __DIR__ . '/../../api/includes/cache-wrapper.php';
    require_once __DIR__ . '/../../api/includes/bleeding-risk-state.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
    require_once __DIR__ . '/../../../api/includes/cache-wrapper.php';
    require_once __DIR__ . '/../../../api/includes/bleeding-risk-state.php';
}

// 只允许 POST 请求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

// 获取请求参数
$body = getRequestBody();

// 必填字段验证（factor_type 和 post_injection_activity 可由后端自动推断/计算，不在此校验）
$required_fields = ['patient_id', 'injection_time', 'injection_dosage', 'injection_site'];
foreach ($required_fields as $field) {
    $value = $body[$field] ?? null;
    if (empty($value) && $value !== '0' && $value !== 0) {
        jsonResponse(false, "{$field} 不能为空");
    }
}

// 提取参数
foreach (['patient_id', 'injection_time', 'injection_dosage', 'injection_site'] as $field) {
    if (!is_scalar($body[$field])) {
        jsonResponse(false, "{$field} 格式不正确");
    }
}
if (!is_numeric($body['injection_dosage'])) {
    jsonResponse(false, '注射剂量格式不正确');
}
if (array_key_exists('factor_type', $body) && !is_scalar($body['factor_type'])) {
    jsonResponse(false, '因子类型格式不正确');
}
if (array_key_exists('post_injection_activity', $body)
    && $body['post_injection_activity'] !== null
    && $body['post_injection_activity'] !== ''
    && (!is_scalar($body['post_injection_activity']) || !is_numeric($body['post_injection_activity']))) {
    jsonResponse(false, '注射后活性格式不正确');
}
foreach (['bleeding_site', 'bleeding_side', 'notes'] as $field) {
    if (array_key_exists($field, $body) && $body[$field] !== null && !is_scalar($body[$field])) {
        jsonResponse(false, "{$field} 格式不正确");
    }
}

$patient_id = trim((string)$body['patient_id']);
$injection_time = trim((string)$body['injection_time']);
$injection_dosage = floatval($body['injection_dosage']);
$factor_type = trim((string)($body['factor_type'] ?? ''));
$post_injection_activity = isset($body['post_injection_activity']) ? floatval($body['post_injection_activity']) : 0;
$injection_site = trim((string)$body['injection_site']);
$notes = !empty($body['notes']) ? trim((string)$body['notes']) : null;

// 验证患者ID
if (empty($patient_id)) {
    jsonResponse(false, '患者ID无效');
}
if ($injection_dosage <= 0 || $injection_dosage > 100000) {
    jsonResponse(false, '注射剂量必须在 0-100000 IU 之间');
}
$injectionDate = DateTime::createFromFormat('Y-m-d H:i:s', $injection_time)
    ?: DateTime::createFromFormat('Y-m-d H:i', $injection_time);
if (!$injectionDate || $injectionDate->format(strlen($injection_time) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s') !== $injection_time) {
    jsonResponse(false, '注射时间格式不正确');
}
if ($injectionDate->getTimestamp() > time() + 300) {
    jsonResponse(false, '注射时间不能晚于当前时间5分钟');
}
$injection_time = $injectionDate->format('Y-m-d H:i:s');
if ($post_injection_activity > 250) {
    jsonResponse(false, '注射后活性必须在 0-250% 之间');
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patient_id);

    // 查询患者信息（用于自动推断 factor_type 和计算活性）
    $patientStmt = $db->prepare("SELECT * FROM patients WHERE id = ? OR phone = ? LIMIT 1");
    $patientStmt->execute([$patient_id, $patient_id]);
    $patient = $patientStmt->fetch(PDO::FETCH_ASSOC);

    // 检查患者是否存在
    if (!$patient) {
        jsonResponse(false, '患者不存在');
    }

    $record_patient_id = strval($patient['id']);
    $candidate_patient_ids = array_values(array_unique(array_filter([
        strval($patient_id),
        $record_patient_id,
        isset($patient['phone']) ? strval($patient['phone']) : ''
    ], function($value) {
        return $value !== '';
    })));
    $historyPlaceholders = implode(',', array_fill(0, count($candidate_patient_ids), '?'));

    // factor_type 为空时，根据患者血友病类型自动推断
    $valid_types = ['VIII', 'VIII_RECOMB', 'IX', 'IX_RECOMB', 'VWF'];
    if (empty($factor_type) || !in_array($factor_type, $valid_types)) {
        $ht = strtoupper((string)($patient['hemophilia_type'] ?? 'A'));
        $factor_type = ($ht === 'B') ? 'IX_RECOMB' : 'VIII_RECOMB';
    }

    // 如果 post_injection_activity <= 0，自动计算活性（与表单页 calculateActivity 逻辑一致）
    if ($post_injection_activity <= 0) {
        $weight = max(1.0, floatval($patient['weight'] ?? 60));
        $recoveryRate = floatval($patient['recovery_rate'] ?? 2.0);
        if ($recoveryRate > 10) $recoveryRate = $recoveryRate / 100.0;
        if ($recoveryRate <= 0) {
            $ht = strtoupper((string)($patient['hemophilia_type'] ?? 'A'));
            $recoveryRate = ($ht === 'B') ? 1.0 : 2.0;
        }
        $baseline = floatval($patient['baseline_activity'] ?? 0);
        $halfLife = floatval($patient['half_life'] ?? 0);

        $residualActivity = $baseline;
        if ($halfLife > 0) {
            try {
                $prevStmt = $db->prepare(
                    "SELECT injection_time, post_injection_activity
                     FROM injection_records
                     WHERE patient_id IN ({$historyPlaceholders}) AND injection_time < ?
                     ORDER BY injection_time DESC
                     LIMIT 1"
                );
                $prevParams = $candidate_patient_ids;
                $prevParams[] = $injection_time;
                $prevStmt->execute($prevParams);
                $prev = $prevStmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($prev) && !empty($prev['injection_time']) && isset($prev['post_injection_activity'])) {
                    $lastAct = floatval($prev['post_injection_activity']);
                    $lastTs = strtotime((string)$prev['injection_time']);
                    $curTs = strtotime((string)$injection_time);
                    if ($lastTs && $curTs) {
                        $hoursDiff = max(0.0, ($curTs - $lastTs) / 3600);
                        $decayFactor = pow(2, $hoursDiff / $halfLife);
                        $residualActivity = $baseline + max(0.0, $lastAct - $baseline) / $decayFactor;
                    }
                }
            } catch (Throwable $e) {
                $residualActivity = $baseline;
            }
        }

        // 判断是否有历史记录（决定是否叠加基础活性）
        $hasRecords = false;
        try {
            $cntStmt = $db->prepare("SELECT COUNT(*) AS c FROM injection_records WHERE patient_id IN ({$historyPlaceholders})");
            $cntStmt->execute($candidate_patient_ids);
            $hasRecords = (int)($cntStmt->fetch(PDO::FETCH_ASSOC)['c'] ?? 0) > 0;
        } catch (Throwable $e) {}

        $incremental = ($injection_dosage / $weight) * $recoveryRate;
        if (!$hasRecords) {
            // 首次注射：新剂量产生的活性 + 基础活性
            $post_injection_activity = $baseline + $incremental;
        } else {
            // 后续注射：新剂量产生的活性 + 上次剩余活性（已含基线）
            $post_injection_activity = $incremental + $residualActivity;
        }
        $post_injection_activity = min(250, max(0, round($post_injection_activity, 2)));
    }

    // 验证因子类型
    if (!in_array($factor_type, $valid_types)) {
        jsonResponse(false, '因子类型不正确');
    }

    // 验证注射部位
    $valid_sites = ['规律性替代治疗', '出血后治疗', '围手术期治疗'];
    if (!in_array($injection_site, $valid_sites)) {
        jsonResponse(false, '注射部位不正确');
    }

    // 出血部位和出血侧（仅"出血后治疗"时需要）
$bleeding_site = !empty($body['bleeding_site']) ? trim((string)$body['bleeding_site']) : null;
$bleeding_side = !empty($body['bleeding_side']) ? trim((string)$body['bleeding_side']) : null;

    // 出血部位归一化：兼容 AI 可能输出的各种写法
    // 例如 AI 可能输出"膝关节"、"左膝"等，归一化为"膝"并自动提取左右
    $siteNormalize = [
        '膝关节' => '膝', '左膝' => '膝', '右膝' => '膝',
        '踝关节' => '踝', '左踝' => '踝', '右踝' => '踝',
        '肘关节' => '肘', '左肘' => '肘', '右肘' => '肘',
        '肩关节' => '肩', '左肩' => '肩', '右肩' => '肩',
        '腕关节' => '腕', '左腕' => '腕', '右腕' => '腕',
        '髋关节' => '髋', '左髋' => '髋', '右髋' => '髋',
        '左髂腰肌' => '髂腰肌', '右髂腰肌' => '髂腰肌',
    ];
    if ($bleeding_site && isset($siteNormalize[$bleeding_site])) {
        // 从复合部位名中提取左右侧信息
        if (empty($bleeding_side)) {
            if (mb_strpos($bleeding_site, '左') === 0) $bleeding_side = '左';
            elseif (mb_strpos($bleeding_site, '右') === 0) $bleeding_side = '右';
        }
        $bleeding_site = $siteNormalize[$bleeding_site];
    }

    // 如果是出血后治疗，验证出血部位和出血侧
    if ($injection_site === '出血后治疗') {
        $valid_bleeding_sites = ['肩', '肘', '腕', '髋', '膝', '踝', '髂腰肌', '其他肌肉'];
        if (!$bleeding_site || !in_array($bleeding_site, $valid_bleeding_sites, true)) {
            jsonResponse(false, '出血后治疗必须选择有效的出血部位');
        }
        $valid_bleeding_sides = ['左', '右'];
        if (!$bleeding_side || !in_array($bleeding_side, $valid_bleeding_sides, true)) {
            jsonResponse(false, '出血后治疗必须选择出血侧');
        }
    }

    // 插入注射记录
    $insertStmt = $db->prepare("INSERT INTO injection_records 
        (patient_id, injection_time, injection_dosage, factor_type, post_injection_activity, injection_site, bleeding_site, bleeding_side, notes, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
    
    $insertStmt->execute([
        $record_patient_id,
        $injection_time,
        $injection_dosage,
        $factor_type,
        $post_injection_activity,
        $injection_site,
        $bleeding_site,
        $bleeding_side,
        $notes
    ]);
    
    $record_id = $db->lastInsertId();

    // 清除该患者的注射记录缓存（确保前端刷新后能看到新数据）
    foreach ($candidate_patient_ids as $cachePatientId) {
        CacheWrapper::clearCache('injection_records_' . $cachePatientId);
        CacheWrapper::clearCache('injection_records_v2_' . $cachePatientId);
    }

    // ========== 出血后治疗：立即创建风险预警（不依赖异步curl成败）==========
    if ($injection_site === '出血后治疗' || !empty($bleeding_site)) {
        try {
            // 1. 先直接创建 risk_alert（确保预警不会因异步请求失败而丢失）
            $alertDb = $db;
            $alertDb->exec("CREATE TABLE IF NOT EXISTS risk_alerts (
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
            try {
                $col = $alertDb->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='risk_alerts' AND COLUMN_NAME='patient_id'")->fetchColumn();
                if ($col && strtolower($col) !== 'varchar') {
                    $alertDb->exec("ALTER TABLE risk_alerts MODIFY COLUMN patient_id VARCHAR(11) NOT NULL");
                }
            } catch (Exception $_) {}

            $siteDisplay = ($bleeding_side ? $bleeding_side : '') . ($bleeding_site ?: '未记录部位');
            $alertTitle = ($injection_site === '出血后治疗')
                ? '出血后治疗记录 - ' . $siteDisplay
                : '出血相关记录 - ' . $siteDisplay;
            $alertContent = '患者' . $siteDisplay . '出血后治疗，注射剂量：' . $injection_dosage . ' IU，注射后活性：' . $post_injection_activity . '%。';
            if ($notes) $alertContent .= ' 备注：' . $notes;

            $alertDb->prepare("INSERT INTO risk_alerts (patient_id, risk_type, risk_level, title, content, status, source, source_record_id) VALUES (?, ?, ?, ?, ?, 'open', 'auto_bleeding', ?)")
                ->execute([
                    $record_patient_id,
                    ($injection_site === '出血后治疗') ? 'bleeding_treatment' : 'bleeding_event',
                    'medium',   // 出血事件至少中等风险
                    $alertTitle,
                    $alertContent,
                    $record_id
                ]);
            $alertId = $alertDb->lastInsertId();

            // 2. 异步生成出血报告；风险状态由本请求末尾的统一重算逻辑维护。
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

            $urls = [];
            if ($injection_site === '出血后治疗') {
                $urls['report'] = $scheme . '://' . $host . '/doctor-management/api/bleeding_report.php?action=generate';
            }

            $mh = curl_multi_init();
            $handles = [];
            $payload = json_encode([
                'patient_id' => $record_patient_id,
                'injection_record_id' => $record_id
            ], JSON_UNESCAPED_UNICODE);
            $authToken = $GLOBALS['CURRENT_AUTH']['token'] ?? '';
            $forwardHeaders = ['Content-Type: application/json'];
            if ($authToken !== '') {
                $forwardHeaders[] = 'Authorization: Bearer ' . $authToken;
            }

            foreach ($urls as $key => $url) {
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL => $url,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $payload,
                    CURLOPT_HTTPHEADER => $forwardHeaders,
                    CURLOPT_TIMEOUT => 3,
                    CURLOPT_CONNECTTIMEOUT => 1,
                    CURLOPT_RETURNTRANSFER => true
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[$key] = $ch;
            }

            // 修复：正确的 curl_multi 等待循环
            $active = null;
            do {
                $mrc = curl_multi_exec($mh, $active);
            } while ($mrc == CURLM_CALL_MULTI_PERFORM);

            while ($active > 0 && $mrc == CURLM_OK) {
                if (curl_multi_select($mh) != -1) {
                    do {
                        $mrc = curl_multi_exec($mh, $active);
                    } while ($mrc == CURLM_CALL_MULTI_PERFORM);
                }
            }

            // 处理报告结果：如果成功，更新风险预警的 html_link
            if (isset($handles['report'])) {
                $reportResult = curl_multi_getcontent($handles['report']);
                if ($reportResult) {
                    $reportData = json_decode($reportResult, true);
                    if ($reportData && isset($reportData['data']['report_link'])) {
                        try {
                            $alertDb->prepare("UPDATE risk_alerts SET html_link = ?, updated_at = NOW() WHERE id = ?")
                                ->execute([$reportData['data']['report_link'], $alertId]);
                        } catch (Exception $_) {}
                    }
                }
            }

            // 清理
            foreach ($handles as $ch) {
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
        } catch (Exception $e) {
            error_log('bleeding alert/async tasks failed: ' . $e->getMessage());
        }
    }

    // 统一以当前注射记录重建派生风险，避免编辑、删除和不同入口写入后状态漂移。
    syncBleedingSourceAlert($db, $record_patient_id, $record_id);
    rebuildBleedingDerivedState($db, $record_patient_id);
    
    jsonResponse(true, '记录添加成功', [
        'id' => $record_id,
        'patient_id' => $record_patient_id,
        'post_injection_activity' => $post_injection_activity,
        'injection_time' => $injection_time
    ]);
    
} catch (PDOException $e) {
    error_log('添加注射记录错误: ' . $e->getMessage());
    jsonResponse(false, '添加失败，请稍后重试');
}
