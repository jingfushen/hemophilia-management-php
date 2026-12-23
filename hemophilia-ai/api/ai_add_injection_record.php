<?php
/**
 * AI Agent 专用 - 添加注射记录
 * 支持两种调用方式：
 * 1. HTTP POST（外部 API 调用）
 * 2. 函数调用 aiDoAddInjectionRecord()（内部 Agent 直接调用，不走 HTTP）
 */

// 引入数据库配置
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
    require_once __DIR__ . '/../../api/includes/cache-wrapper.php';
    require_once __DIR__ . '/../../api/includes/bleeding-risk-state.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
    require_once __DIR__ . '/../../../api/includes/cache-wrapper.php';
    require_once __DIR__ . '/../../../api/includes/bleeding-risk-state.php';
}

/**
 * 核心逻辑：添加注射记录（纯函数，不 exit，返回结果数组）
 * 
 * @param array $params 参数数组，包含：
 *   - patient_id: 患者ID（手机号）
 *   - dosage: 注射剂量(IU)
 *   - injection_site: 注射原因
 *   - brand_name: 药品品牌名（可选）
 *   - factor_type: 因子类型（可选，自动推断）
 *   - post_injection_activity: 注射后活性（可选，自动估算）
 *   - bleeding_site: 出血部位（可选）
 *   - bleeding_side: 出血侧（可选）
 *   - injection_time: 注射时间（可选，默认当前）
 * @return array ['success'=>bool, 'message'=>string, 'data'=>array|null]
 */
function aiDoAddInjectionRecord($params) {
    $patientId = $params['patient_id'] ?? '';
    $dosage = $params['dosage'] ?? 0;
    $injectionSite = $params['injection_site'] ?? '';
    $brandName = $params['brand_name'] ?? '';
    $factorType = $params['factor_type'] ?? '';
    $activity = $params['post_injection_activity'] ?? 0;
    $bleedingSite = $params['bleeding_site'] ?? '';
    $bleedingSide = $params['bleeding_side'] ?? '';
    $injectionTime = $params['injection_time'] ?? '';

    foreach (['patient_id' => $patientId, 'dosage' => $dosage, 'injection_site' => $injectionSite] as $field => $value) {
        if (!is_scalar($value)) {
            return ['success' => false, 'message' => $field . '格式不正确'];
        }
    }
    foreach (['brand_name' => $brandName, 'factor_type' => $factorType, 'post_injection_activity' => $activity,
        'bleeding_site' => $bleedingSite, 'bleeding_side' => $bleedingSide, 'injection_time' => $injectionTime,
        'notes' => ($params['notes'] ?? null)] as $field => $value) {
        if ($value !== null && $value !== '' && !is_scalar($value)) {
            return ['success' => false, 'message' => $field . '格式不正确'];
        }
    }

    $patientId = trim((string)$patientId);
    $injectionSite = trim((string)$injectionSite);
    $brandName = trim((string)$brandName);
    $factorType = trim((string)$factorType);
    $bleedingSite = trim((string)$bleedingSite);
    $bleedingSide = trim((string)$bleedingSide);
    $injectionTime = trim((string)$injectionTime);

    if ($patientId === '') {
        return ['success' => false, 'message' => '患者ID不能为空'];
    }

    if (!is_numeric($dosage) || floatval($dosage) <= 0 || floatval($dosage) > 100000) {
        return ['success' => false, 'message' => '注射剂量必须在0-100000 IU之间'];
    }
    if ($activity !== '' && $activity !== null && (!is_numeric($activity) || floatval($activity) < 0 || floatval($activity) > 250)) {
        return ['success' => false, 'message' => '注射后活性必须在0-250%之间'];
    }

    $validSites = ['规律性替代治疗', '出血后治疗', '围手术期治疗'];
    if (!in_array($injectionSite, $validSites)) {
        return ['success' => false, 'message' => '注射原因不正确'];
    }

    if ($injectionSite === '出血后治疗') {
        $validBleedingSites = ['肩', '肘', '腕', '髋', '膝', '踝', '髂腰肌', '其他肌肉'];
        if (!$bleedingSite || !in_array($bleedingSite, $validBleedingSites, true)) {
            return ['success' => false, 'message' => '出血后治疗必须选择有效的出血部位'];
        }
        $validBleedingSides = ['左', '右'];
        if (!$bleedingSide || !in_array($bleedingSide, $validBleedingSides, true)) {
            return ['success' => false, 'message' => '出血后治疗必须选择出血侧'];
        }
    }

    try {
        $db = getDBConnection();
        if (function_exists('assertPatientResourceAccess')) {
            assertPatientResourceAccess($db, $patientId);
        }

        // 获取患者信息
        $stmt = $db->prepare("
            SELECT id, name, weight, hemophilia_type, half_life, recovery_rate, baseline_activity, inhibitor
            FROM patients WHERE id = ? OR phone = ?
        ");
        $stmt->execute([$patientId, $patientId]);
        $patient = $stmt->fetch();
        if (!$patient) {
            return ['success' => false, 'message' => '患者不存在'];
        }
        $recordPatientId = (string)$patient['id'];

        // 自动推断 factor_type
        if (empty($factorType)) {
            $ht = $patient['hemophilia_type'];
            if ($ht === 'A' || $ht === 'a') {
                $factorType = 'VIII_RECOMB';
            } elseif ($ht === 'B' || $ht === 'b') {
                $factorType = 'IX_RECOMB';
            } else {
                $factorType = 'VIII_RECOMB';
            }
        }

        $validTypes = ['VIII', 'VIII_RECOMB', 'IX', 'IX_RECOMB', 'VWF'];
        if (!in_array($factorType, $validTypes)) {
            return ['success' => false, 'message' => '因子类型不正确'];
        }

        // 自动估算 post_injection_activity
        $postActivity = floatval($activity);
        if ($postActivity <= 0) {
            $weight = floatval($patient['weight'] ?: 60);
            $ht = $patient['hemophilia_type'];
            $defaultRecovery = (strtolower($ht) === 'b') ? 1.0 : 2.0;
            // 回收率兼容：数据库可能存百分比(200)或小数(2.0)，>10 视为百分比需除以100
            $rawRecovery = floatval($patient['recovery_rate'] ?: 0);
            $recovery = ($rawRecovery > 10) ? ($rawRecovery / 100) : ($rawRecovery ?: $defaultRecovery);
            $dosageVal = floatval($dosage);

            // 本次注射提升的活性
            $incremental = round(($dosageVal / $weight) * $recovery, 1);

            // 查询当前体内剩余活性（上次注射活性 × 半衰期衰减，需扣减基础活性）
            $residualActivity = 0;
            $halfLife = floatval($patient['half_life'] ?: 0);
            $baseline = floatval($patient['baseline_activity'] ?: 0);
            $effectiveTime = $injectionTime ?: date('Y-m-d H:i:s');

            if ($halfLife > 0) {
                $stmtLast = $db->prepare("
                    SELECT injection_time, post_injection_activity
                    FROM injection_records
                    WHERE patient_id = ? AND injection_time < ?
                    ORDER BY injection_time DESC LIMIT 1
                ");
                $stmtLast->execute([$recordPatientId, $effectiveTime]);
                $lastRec = $stmtLast->fetch();
                if ($lastRec && $lastRec['post_injection_activity']) {
                    $lastAct = floatval($lastRec['post_injection_activity']);
                    $lastTime = new DateTime($lastRec['injection_time']);
                    $nowTime = new DateTime($effectiveTime);
                    $hoursDiff = ($nowTime->getTimestamp() - $lastTime->getTimestamp()) / 3600;
                    $decayFactor = pow(2, $hoursDiff / $halfLife);
                    // 正确公式：基础活性恒定不变，只衰减超出基础活性的部分
                    $residualActivity = round($baseline + max(0, $lastAct - $baseline) / $decayFactor, 1);
                } else {
                    $residualActivity = $baseline;
                }
            } else {
                $residualActivity = $baseline;
            }

            // 注射后活性 = 剩余活性 + 本次提升
            $postActivity = round($residualActivity + $incremental, 1);
            $postActivity = min($postActivity, 200); // 上限 200%
        }

        if (empty($injectionTime)) {
            $injectionTime = date('Y-m-d H:i:s');
        } else {
            $date = DateTime::createFromFormat('Y-m-d H:i:s', $injectionTime)
                ?: DateTime::createFromFormat('Y-m-d H:i', $injectionTime);
            if (!$date || $date->format(strlen($injectionTime) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s') !== $injectionTime
                || $date->getTimestamp() > time() + 300) {
                return ['success' => false, 'message' => '注射时间格式不正确或晚于当前时间5分钟'];
            }
            $injectionTime = $date->format('Y-m-d H:i:s');
        }

        // notes 优先保留用户传入的备注，brand_name 作为补充
        $notes = $params['notes'] ?? null;
        if (!empty($brandName)) {
            $notes = $notes ? ($notes . ' | ' . $brandName) : $brandName;
        }

        // 插入注射记录
        $insertStmt = $db->prepare("INSERT INTO injection_records 
            (patient_id, injection_time, injection_dosage, factor_type, post_injection_activity, injection_site, bleeding_site, bleeding_side, notes, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
        
        $insertStmt->execute([
            $recordPatientId,
            $injectionTime,
            floatval($dosage),
            $factorType,
            $postActivity,
            $injectionSite,
            $bleedingSite ?: null,
            $bleedingSide ?: null,
            $notes
        ]);
        
        $record_id = $db->lastInsertId();

        // 清除该患者的注射记录缓存（确保前端刷新后能看到新数据）
        CacheWrapper::clearCache('injection_records_' . $patientId);
        CacheWrapper::clearCache('injection_records_' . $recordPatientId);

        // 触发出血报告和风险分析
        if ($injectionSite === '出血后治疗') {
            try {
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
                $reportUrl = $scheme . '://' . $host . '/doctor-management/api/bleeding_report.php?action=generate';
                $authToken = $GLOBALS['CURRENT_AUTH']['token'] ?? '';
                $headers = "Content-Type: application/json\r\n";
                if ($authToken !== '') {
                    $headers .= "Authorization: Bearer {$authToken}\r\n";
                }
                $ctx = stream_context_create([
                    'http' => [
                        'method' => 'POST',
                        'header' => $headers,
                        'content' => json_encode([
                            'patient_id' => $recordPatientId,
                            'injection_record_id' => $record_id
                        ], JSON_UNESCAPED_UNICODE),
                        'timeout' => 5
                    ]
                ]);
                $reportResult = @file_get_contents($reportUrl, false, $ctx);
                if ($reportResult) {
                    $reportData = json_decode($reportResult, true);
                    if ($reportData && isset($reportData['data']['report_link'])) {
                        try {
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
                            try {
                                $col = $db->query("SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='risk_alerts' AND COLUMN_NAME='patient_id'")->fetchColumn();
                                if ($col && strtolower($col) === 'int') {
                                    $db->exec("ALTER TABLE risk_alerts MODIFY COLUMN patient_id VARCHAR(11) NOT NULL");
                                }
                            } catch (Exception $_) {}
                            $db->prepare("INSERT INTO risk_alerts (patient_id, risk_type, risk_level, title, content, html_link, status, source, source_record_id) VALUES (?, 'bleeding_treatment', 'low', ?, ?, ?, 'open', 'auto_bleeding', ?)")
                                ->execute([
                                    $recordPatientId,
                                    '低风险出血事件报告 - ' . ($bleedingSide ?: '') . ($bleedingSite ?: '未记录部位'),
                                    '患者' . ($bleedingSide ?: '') . ($bleedingSite ?: '') . '出血后治疗，已自动生成事件报告。',
                                    $reportData['data']['report_link'],
                                    $record_id
                                ]);
                        } catch (Exception $_) {}
                    }
                }
            } catch (Exception $e) {
                error_log('bleeding report generation failed: ' . $e->getMessage());
            }
        }

        syncBleedingSourceAlert($db, $recordPatientId, $record_id);
        rebuildBleedingDerivedState($db, $recordPatientId);

        return [
            'success' => true,
            'message' => '注射记录已成功添加',
            'data' => [
                'id' => intval($record_id),
                'patient_id' => $recordPatientId,
                'injection_time' => $injectionTime,
                'dosage' => floatval($dosage),
                'factor_type' => $factorType,
                'post_injection_activity' => $postActivity,
                'injection_site' => $injectionSite,
                'bleeding_site' => $bleedingSite ?: null,
                'bleeding_side' => $bleedingSide ?: null,
                'brand_name' => $brandName ?: null
            ]
        ];

    } catch (PDOException $e) {
        error_log('AI Agent 添加注射记录错误: ' . $e->getMessage());
        return ['success' => false, 'message' => '添加失败：' . $e->getMessage()];
    }
}

// ============ HTTP 入口（外部 API 调用时执行） ============
// 判断是否被直接 HTTP 访问（非 require/include）
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(false, '请求方法不允许');
    }

    $body = getRequestBody();
    $result = aiDoAddInjectionRecord($body);

    if ($result['success']) {
        jsonResponse(true, $result['message'], $result['data']);
    } else {
        jsonResponse(false, $result['message']);
    }
}
