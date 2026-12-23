<?php
/**
 * AI娑堟伅鍙戦€佷唬鐞?API
 * POST /hemophilia-ai/api/send_ai_message.php
 * 
 * 璇锋眰鍙傛暟:
 * - patient_id: 鎮ｈ€匢D
 * - message: 鎮ｈ€呭彂閫佺殑娑堟伅
 * - conversation_history: 瀵硅瘽鍘嗗彶 [{role, content}, ...]
 * - patient_data: 鎮ｈ€呮暟鎹笂涓嬫枃 (鍙€夛紝濡傛灉鍓嶇宸蹭紶鍒欎娇鐢?
 */

// 寮曞叆鏁版嵁搴撻厤缃?
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
    require_once __DIR__ . '/../../api/includes/privacy.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
    require_once __DIR__ . '/../../../api/includes/privacy.php';
}
require_once __DIR__ . '/ai_session_service.php';

// 鍙厑璁?POST 璇锋眰
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '璇锋眰鏂规硶涓嶅厑璁');
}

$body = getRequestBody();
$patientId = '';
$message = $body['message'] ?? '';
$conversationHistory = [];
$patientData = null;

if (empty($message)) {
    jsonResponse(false, '消息内容不能为空');
}

try {
    $db = getDBConnection();
    $owner = aiRequirePatientOwner($db);
    $patientId = (string)($owner['patient']['id'] ?? $owner['user_id']);

    // 璇诲彇绯荤粺鎻愮ず璇嶏紙鍐呯鎸囧崡锛?
    $promptPath = __DIR__ . '/../internal-medicine-guide.md';
    $systemPrompt = '';
    if (file_exists($promptPath)) {
        $systemPrompt = file_get_contents($promptPath);
    }

    // 濡傛灉鍓嶇娌℃湁浼犳偅鑰呮暟鎹紝浠庢暟鎹簱鑾峰彇
    if (!$patientData) {
        $db = getDBConnection();
        assertPatientResourceAccess($db, $patientId);

        // 鑾峰彇鎮ｈ€呭熀纭€淇℃伅
                // 兼容 patient_id 传主键ID或手机号
        $stmt = $db->prepare("\n            SELECT id, phone, name, weight, hemophilia_type, half_life, baseline_activity, recovery_rate, inhibitor\n            FROM patients WHERE id = ? LIMIT 1\n        ");
        $stmt->execute([$patientId]);
        $patient = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$patient) {
            $stmtPhone = $db->prepare("\n                SELECT id, phone, name, weight, hemophilia_type, half_life, baseline_activity, recovery_rate, inhibitor\n                FROM patients WHERE phone = ? LIMIT 1\n            ");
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

        // 获取最新注射记录
        $stmt2 = $db->prepare("\n            SELECT injection_time, post_injection_activity, injection_dosage, factor_type,\n                   injection_site, notes, bleeding_site, bleeding_side\n            FROM injection_records WHERE patient_id IN ({$placeholders})\n            ORDER BY injection_time DESC LIMIT 1\n        ");
        $stmt2->execute($candidatePatientIds);
        $latestRecord = $stmt2->fetch();

        $halfLife = $patient['half_life'] ? floatval($patient['half_life']) : null;
        $baseline = $patient['baseline_activity'] ? floatval($patient['baseline_activity']) : 0;
        $currentActivity = $baseline;

        if ($halfLife && $latestRecord && $latestRecord['post_injection_activity']) {
            $lastActivity = floatval($latestRecord['post_injection_activity']);
            $lastTime = new DateTime($latestRecord['injection_time']);
            $now = new DateTime();
            $hoursDiff = ($now->getTimestamp() - $lastTime->getTimestamp()) / 3600;
            $decayFactor = pow(2, $hoursDiff / $halfLife);
            // 姝ｇ'鍏紡锛氬熀纭€娲绘€ф亽瀹氫笉鍙橈紝鍙"鍑忚秴鍑哄熀纭€娲绘€х殑閮ㄥ垎
            $currentActivity = round($baseline + max(0, $lastActivity - $baseline) / $decayFactor, 2);
        }

        // 鍥炴敹鐜囧吋瀹癸細>10 瑙嗕负鐧惧垎姣旓紝缁熶竴杞负灏忔暟
        $rawRecoveryMsg = $patient['recovery_rate'] ? floatval($patient['recovery_rate']) : null;
        $recoveryRateMsg = ($rawRecoveryMsg !== null && $rawRecoveryMsg > 10) ? round($rawRecoveryMsg / 100, 2) : $rawRecoveryMsg;

        $patientData = [
            'patient_name'     => $patient['name'],
            'weight'           => $patient['weight'] ? floatval($patient['weight']) : null,
            'hemophilia_type'  => $patient['hemophilia_type'],
            'half_life'        => $halfLife,
            'baseline_activity' => $baseline,
            'current_activity'  => $currentActivity,
            'recovery_rate'    => $recoveryRateMsg,
            'inhibitor'        => intval($patient['inhibitor']),
        ];

        // 闄勫姞鏈€鏂版敞灏勮褰曞埌鎮ｈ€呮暟鎹?
        if ($latestRecord) {
            $patientData['latest_injection'] = [
                'injection_time' => $latestRecord['injection_time'],
                'dosage'         => floatval($latestRecord['injection_dosage']),
                'factor_type'    => $latestRecord['factor_type'],
                'post_activity'  => floatval($latestRecord['post_injection_activity']),
                'injection_site' => $latestRecord['injection_site'] ?: null,
                'medicine_name'  => $latestRecord['notes'] ?: null,
                'notes'          => $latestRecord['notes'] ?: null,
                'bleeding_site'  => $latestRecord['bleeding_site'] ?: null,
                'bleeding_side'  => $latestRecord['bleeding_side'] ?: null,
            ];
        }
    }

    // ============================================
    // 鏋勫缓鍙戦€佺粰AI鐨勫畬鏁存秷鎭?
    // ============================================

    // 灏嗘偅鑰呮暟鎹敞鍏ョ郴缁熸彁绀鸿瘝
    $contextInfo = "【患者数据】\n";
    $contextInfo .= "- 患者标识: " . pseudonymizePatientId($patientId) . " (隐私脱敏)\n";
    $contextInfo .= "- 体重: " . ($patientData['weight'] ?? '未知') . " kg\n";
    $contextInfo .= "- 血友病类型: " . ($patientData['hemophilia_type'] ? '血友病' . $patientData['hemophilia_type'] : '未知') . "\n";
    $contextInfo .= "- 半衰期: " . ($patientData['half_life'] ?? '未知') . " 小时\n";
    $contextInfo .= "- 基线活性: " . ($patientData['baseline_activity'] ?? 0) . "%\n";
    $contextInfo .= "- 当前活性: " . ($patientData['current_activity'] ?? 0) . "%\n";
    $recoveryDisplayMsg = $patientData['recovery_rate'] ?? null;
    $recoveryDisplayStrMsg = ($recoveryDisplayMsg !== null) ? ($recoveryDisplayMsg * 100) . '%' : '未知';
    $contextInfo .= "- 回收率: " . $recoveryDisplayStrMsg . "\n";
    $contextInfo .= "- 抗体: " . (($patientData['inhibitor'] ?? 0) ? '有' : '无') . "\n";
    // 闄勫姞鏈€杩戜竴娆℃敞灏勮褰?
    $latestInj = $patientData['latest_injection'] ?? null;
    if ($latestInj) {
        $contextInfo .= "\n銆愭渶杩戜竴娆℃敞灏勮褰曘€慭n";
        $contextInfo .= "- 娉ㄥ皠鏃堕棿: " . $latestInj['injection_time'] . "\n";
        $contextInfo .= "- 娉ㄥ皠鍘熷洜: " . ($latestInj['injection_site'] ?? '鏈煡') . "\n";
        $contextInfo .= "- 鍥犲瓙绫诲瀷: F" . $latestInj['factor_type'] . "\n";
        $contextInfo .= "- 娉ㄥ皠鍓傞噺: " . $latestInj['dosage'] . " IU\n";
        $contextInfo .= "- 注射后活性: " . $latestInj['post_activity'] . "%\n";
        if (!empty($latestInj['bleeding_site'])) {
            $side = $latestInj['bleeding_side'] ?? '';
            $contextInfo .= "- 鍑鸿閮ㄤ綅: " . $latestInj['bleeding_site'] . ($side ? "（" . $side . "侧）" : "") . "\n";
        }
        $medicineName = $latestInj['medicine_name'] ?? ($latestInj['notes'] ?? null);
        if (!empty($medicineName)) {
            $contextInfo .= "- 药品名称: " . $medicineName . "\n";
        }
    }

    // 缁勫悎鏈€缁堢郴缁熸彁绀鸿瘝
    $finalSystemPrompt = '';
    if (!empty($systemPrompt)) {
        $finalSystemPrompt .= $systemPrompt . "\n\n";
    }
    $finalSystemPrompt .= $contextInfo;

    // 鏋勫缓娑堟伅鏁扮粍
    $messages = [
        ['role' => 'system', 'content' => $finalSystemPrompt]
    ];

    // 杩藉姞鍘嗗彶瀵硅瘽
    if (!empty($conversationHistory) && is_array($conversationHistory)) {
        foreach ($conversationHistory as $msg) {
            if (isset($msg['role']) && isset($msg['content'])) {
                $messages[] = [
                    'role' => $msg['role'],
                    'content' => $msg['content']
                ];
            }
        }
    }

    // Filter PII and add user message
    $message = maskPII($message);
    $messages[] = ['role' => 'user', 'content' => $message];

    // ============================================
    // 调用 DeepSeek Chat API
    // ============================================
    $apiKey = function_exists('getDeepSeekApiKey')
        ? getDeepSeekApiKey()
        : (getenv('DEEPSEEK_API_KEY') ?: '');
    if (trim($apiKey) === '') {
        jsonResponse(false, 'DeepSeek API Key 未配置，请在 .env 中设置 DEEPSEEK_API_KEY');
    }
    $apiBase = function_exists('getDeepSeekApiBase')
        ? rtrim(getDeepSeekApiBase(), '/')
        : 'https://api.deepseek.com/v1';
    $model = function_exists('getDeepSeekModel')
        ? getDeepSeekModel()
        : 'deepseek-chat';
    $apiUrl = $apiBase . '/chat/completions';

    $body = [
        'model'       => $model,
        'messages'    => $messages,
        'temperature' => 0.7,
        'max_tokens'  => 2048,
    ];
    if (function_exists('withDeepSeekReasoningOptions')) {
        $body = withDeepSeekReasoningOptions($body);
    }
    $payload = json_encode($body, JSON_UNESCAPED_UNICODE);

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if (function_exists('applyCurlCaInfo')) {
        applyCurlCaInfo($ch);
    }

    $curlResult = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError) {
        error_log('DeepSeek API cURL错误: ' . $curlError);
        jsonResponse(false, 'AI服务连接失败: ' . $curlError);
    }

    $responseData = json_decode($curlResult, true);

    if (!$responseData || $httpCode !== 200) {
        $errMsg = $responseData['error']['message'] ?? ('HTTP ' . $httpCode);
        error_log('DeepSeek API错误: ' . $errMsg);
        jsonResponse(false, 'AI服务返回错误: ' . $errMsg);
    }

    $rawContent = $responseData['choices'][0]['message']['content'] ?? '';
    if (is_string($rawContent)) {
        $aiReply = $rawContent;
    } elseif (is_array($rawContent)) {
        $parts = [];
        foreach ($rawContent as $item) {
            if (is_array($item) && ($item['type'] ?? '') === 'text' && isset($item['text'])) {
                $parts[] = (string)$item['text'];
            }
        }
        $aiReply = implode('', $parts);
    } else {
        $aiReply = '';
    }
    if ($aiReply === '') {
        $aiReply = 'AI no response';
    }

    jsonResponse(true, 'AI鍝嶅簲鎴愬姛', [
        'reply' => $aiReply,
    ]);

} catch (Exception $e) {
    error_log('AI message error: ' . $e->getMessage());
    jsonResponse(false, 'AI鏈嶅姟鏆傛椂涓嶅彲鐢紝璇风◢鍚庨噸璇');
}
