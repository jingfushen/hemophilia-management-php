<?php
/**
 * 鑾峰彇AI椤甸潰鎵€闇€鐨勬偅鑰呮暟鎹?
 * GET /hemophilia-ai/api/get_patient_ai_data.php?patient_id=1
 * 
 * 杩斿洖: 浣撻噸銆佽鍙嬬梾绫诲瀷銆佸崐琛版湡銆佸綋鍓嶆椿鎬?瀹炴椂璁＄畻)銆佺郴缁熸彁绀鸿瘝
 */

// 寮曞叆鏁版嵁搴撻厤缃?
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}

header('Content-Type: application/json; charset=utf-8');

$patientId = $_GET['patient_id'] ?? '';

if (empty($patientId)) {
    jsonResponse(false, '鎮ｈ€匢D鍙傛暟鏃犳晥');
}

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patientId);

    // 1. 鏌ヨ鎮ｈ€呭熀纭€淇℃伅
        // 1. 查询患者基础信息（兼容 patient_id 传主键ID或手机号）
    $stmt = $db->prepare("\n        SELECT id, phone, name, weight, hemophilia_type, half_life, baseline_activity, recovery_rate, inhibitor\n        FROM patients\n        WHERE id = ?\n    ");
    $stmt->execute([$patientId]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$patient) {
        $stmtPhone = $db->prepare("\n            SELECT id, phone, name, weight, hemophilia_type, half_life, baseline_activity, recovery_rate, inhibitor\n            FROM patients\n            WHERE phone = ?\n            LIMIT 1\n        ");
        $stmtPhone->execute([$patientId]);
        $patient = $stmtPhone->fetch(PDO::FETCH_ASSOC);
    }

    if (!$patient) {
        jsonResponse(false, '患者不存在');
    }

    $candidatePatientIds = array_values(array_unique(array_filter([
        strval($patientId),
        strval($patient['id']),
        isset($patient['phone']) ? strval($patient['phone']) : ''
    ], function($value) {
        return $value !== '';
    })));
    $placeholders = implode(',', array_fill(0, count($candidatePatientIds), '?'));

    // 2. 获取最新一条注射记录，用于计算当前活性
    $stmt2 = $db->prepare("\n        SELECT injection_time, post_injection_activity, injection_dosage, factor_type,\n               injection_site, notes, bleeding_site, bleeding_side\n        FROM injection_records\n        WHERE patient_id IN ({$placeholders})\n        ORDER BY injection_time DESC\n        LIMIT 1\n    ");
    $stmt2->execute($candidatePatientIds);
    $latestRecord = $stmt2->fetch();

    // 3. 璁＄畻褰撳墠娲绘€у拰鍗婅“鏈熷懆鏈熸暟
    $currentActivity = null;
    $halfLifePeriods = null;  // 鏂板鐨勫崐琛版湡鍛ㄦ湡鏁?
    $hoursSinceLastInjection = null;  // 鏂板鐨勫皬鏃舵暟
    $halfLife = $patient['half_life'] ? floatval($patient['half_life']) : null;
    $baseline = $patient['baseline_activity'] ? floatval($patient['baseline_activity']) : 0;

    if ($halfLife && $latestRecord && $latestRecord['post_injection_activity']) {
        $lastActivity = floatval($latestRecord['post_injection_activity']);
        $lastInjectionTime = new DateTime($latestRecord['injection_time']);
        $now = new DateTime();
        $hoursDiff = ($now->getTimestamp() - $lastInjectionTime->getTimestamp()) / 3600;
        
        // 璁＄畻鍗婅“鏈熷懆鏈熸暟
        $halfLifePeriods = round($hoursDiff / $halfLife, 2);
        $hoursSinceLastInjection = round($hoursDiff, 2);

        // 鍗婅“鏈熻“鍑忓叕寮? 褰撳墠娲绘€?= 鍩虹娲绘€?+ (娉ㄥ皠鍚庢椿鎬?- 鍩虹娲绘€? / 2^(缁忚繃灏忔椂鏁?鍗婅“鏈?
        $decayFactor = pow(2, $hoursDiff / $halfLife);
        $calculated = $baseline + max(0, $lastActivity - $baseline) / $decayFactor;
        $currentActivity = round($calculated, 2);
    } else {
        $currentActivity = $baseline;
        $halfLifePeriods = 0;
        $hoursSinceLastInjection = null;
    }

    // 4. 璇诲彇绯荤粺鎻愮ず璇嶆枃浠讹紙鍐呯鎸囧崡锛?
    $promptPath = __DIR__ . '/../internal-medicine-guide.md';
    $systemPrompt = '';
    if (file_exists($promptPath)) {
        $systemPrompt = file_get_contents($promptPath);
    }

    // 5. 缁勮杩斿洖鏁版嵁
    // 鍥炴敹鐜囧吋瀹癸細>10 瑙嗕负鐧惧垎姣旓紝缁熶竴杞负灏忔暟杩斿洖
    $rawRecovery = $patient['recovery_rate'] ? floatval($patient['recovery_rate']) : null;
    $recoveryRate = ($rawRecovery !== null && $rawRecovery > 10) ? round($rawRecovery / 100, 2) : $rawRecovery;

    $data = [
        'patient_id'    => strval($patient['id']),
        'patient_name'  => $patient['name'],
        'weight'        => $patient['weight'] ? floatval($patient['weight']) : null,
        'hemophilia_type' => $patient['hemophilia_type'] ?: null,
        'half_life'     => $halfLife,
        'baseline_activity' => $baseline,
        'recovery_rate' => $recoveryRate,
        'inhibitor'     => intval($patient['inhibitor']),
        'current_activity'  => $currentActivity,
        'latest_injection'  => $latestRecord ? [
            'injection_time'    => $latestRecord['injection_time'],
            'dosage'            => floatval($latestRecord['injection_dosage']),
            'factor_type'       => $latestRecord['factor_type'],
            'post_activity'     => floatval($latestRecord['post_injection_activity']),
            'injection_site'    => $latestRecord['injection_site'] ?: null,
            'medicine_name'     => $latestRecord['notes'] ?: null,
            'notes'             => $latestRecord['notes'] ?: null,
            'bleeding_site'     => $latestRecord['bleeding_site'] ?: null,
            'bleeding_side'     => $latestRecord['bleeding_side'] ?: null,
            'hours_since_injection' => $hoursSinceLastInjection,  // 鏂板锛氳窛绂讳笂娆℃敞灏勭殑灏忔椂鏁?
            'half_life_periods' => $halfLifePeriods,  // 鏂板锛氱粡杩囩殑鍗婅“鏈熷懆鏈熸暟
        ] : null,
        'system_prompt' => $systemPrompt,
    ];

    jsonResponse(true, '鑾峰彇鎴愬姛', $data);

} catch (PDOException $e) {
    error_log('鑾峰彇AI鎮ｈ€呮暟鎹敊璇? ' . $e->getMessage());
    jsonResponse(false, '鑾峰彇鏁版嵁澶辫触锛岃绋嶅悗閲嶈瘯');
}
