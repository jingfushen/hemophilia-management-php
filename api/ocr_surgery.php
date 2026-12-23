<?php
/**
 * 手术病历图像识别 API
 * POST /api/ocr_surgery.php
 *
 * 使用智谱 GLM-4V-Flash 视觉语言模型识别手术病历图片。
 * 通过智谱开放平台 chat/completions 接口传递多模态内容（base64 data URI）。
 *
 * 请求方式：multipart/form-data
 * - image: 图片文件（支持 jpg/png/webp，最大 10MB）
 * - patient_id: 患者ID（可选）
 */

require_once __DIR__ . '/includes/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '只支持 POST 请求');
}

// ===== 获取图片 =====
$patientId   = $_POST['patient_id'] ?? '';
$imageBase64 = '';
$detectedMime = 'image/jpeg';

if (!empty($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
    $file = $_FILES['image'];
    if ($file['size'] > 10 * 1024 * 1024) {
        jsonResponse(false, '图片大小不能超过 10MB');
    }
    $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    $detectedMime = $mime;
    if (!in_array($mime, $allowedTypes)) {
        jsonResponse(false, '仅支持 JPG/PNG/GIF/WebP 格式');
    }
    $imageBase64 = base64_encode(file_get_contents($file['tmp_name']));
} elseif (!empty($_POST['image_base64'])) {
    $raw = $_POST['image_base64'];
    if (preg_match('/^data:[^;]+;base64,(.+)$/', $raw, $m)) {
        $imageBase64 = $m[1];
        if (preg_match('/^data:(image\/[^;]+);base64,/', $raw, $mm)) {
            $detectedMime = $mm[1];
        }
    } else {
        $imageBase64 = $raw;
    }
} else {
    jsonResponse(false, '请上传图片');
}

if (empty($imageBase64)) {
    jsonResponse(false, '图片数据为空');
}

// ===== 获取患者上下文 =====
$patientContext = '';
if (!empty($patientId)) {
    try {
        $db = getDBConnection();
        assertPatientResourceAccess($db, $patientId);

        $stmt = $db->prepare("SELECT name, age, hemophilia_type, weight FROM patients WHERE id = ?");
        $stmt->execute([$patientId]);
        $patient = $stmt->fetch();
        if ($patient) {
            $patientContext = "\n已知患者信息（用于交叉核对）：\n"
                . "- 姓名：{$patient['name']}\n- 年龄：{$patient['age']}岁\n"
                . "- 血友病类型：血友病" . ($patient['hemophilia_type'] ?: '?') . "型\n"
                . "- 体重：{$patient['weight']}kg";
        }
    } catch (Exception $e) { /* 不影响主流程 */ }
}

// ===== 调用智谱 GLM-4V 视觉模型（含重试机制）=====
function callGLMVision($zhipuApiKey, $zhipuBaseUrl, $zhipuModel, $payload, $maxRetries = 3) {
    $dbgFile = __DIR__ . '/../uploads/ocr_debug.log';
    
    for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
        @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | GLM-4V attempt=$attempt/$maxRetries model=$zhipuModel\n", FILE_APPEND);

        $ch = curl_init($zhipuBaseUrl . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $zhipuApiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $result     = curl_exec($ch);
        $httpCode   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError  = curl_error($ch);
        curl_close($ch);

        @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | GLM-4V response HTTP=$httpCode err=" . trim($curlError)
            . " body_preview=" . substr(str_replace(["\r","\n"], '', $result ?? ''), 0, 300) . "\n", FILE_APPEND);

        // 网络连接失败 - 可重试
        if ($curlError && $attempt < $maxRetries) {
            $waitSec = $attempt * 3;
            @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | cURL error, retry in {$waitSec}s\n", FILE_APPEND);
            sleep($waitSec);
            continue;
        }
        if ($curlError) {
            return ['ok' => false, 'error' => '图像识别连接失败: ' . $curlError];
        }

        // HTTP 错误处理
        $responseData = json_decode($result, true);
        
        // 429 限流 / 访问量过大 - 自动重试
        if (($httpCode === 429 || $httpCode === 503 || $httpCode === 502) && $attempt < $maxRetries) {
            $errMsg = $responseData['error']['message'] ?? ('HTTP ' . $httpCode);
            $isRateLimit = (strpos($errMsg, '访问量') !== false || strpos($errMsg, '限流') !== false 
                         || strpos($errMsg, 'rate') !== false || strpos($errMsg, 'busy') !== false
                         || $httpCode === 429);
            $waitSec = $isRateLimit ? ($attempt * 8) : ($attempt * 5); // 限流等待更久
            @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | Rate limited/busy, retry in {$waitSec}s msg=$errMsg\n", FILE_APPEND);
            sleep($waitSec);
            continue;
        }

        if (!$responseData || $httpCode !== 200) {
            $errMsg = ($responseData['error']['message'] ?? '')
                   ?: ($responseData['error']['code'] ?? '')
                   ?: ($responseData['message'] ?? '')
                   ?: ('HTTP ' . $httpCode . ': ' . substr($result, 0, 400));
            
            // 判断是否为可重试的服务端错误（不重试了，返回给前端）
            $isRetryable = ($httpCode === 429 || $httpCode === 503 || $httpCode === 502);
            $userMsg = '图像识别失败: ' . $errMsg;
            
            // 给用户更友好的提示
            if (strpos($errMsg, '访问量') !== false || strpos($errMsg, '限流') !== false || $httpCode === 429) {
                $userMsg = '图像识别服务繁忙，请稍后重试（约30秒后再试）';
            } elseif ($httpCode >= 500) {
                $userMsg = '图像识别服务暂时不可用，请稍后重试';
            } elseif (strpos($errMsg, 'quota') !== false || strpos($errMsg, '余额') !== false || $httpCode === 401 || $httpCode === 403) {
                $userMsg = '识别服务配额已用尽或密钥无效，请联系管理员';
            }
            
            return ['ok' => false, 'error' => $userMsg, 'retryable' => $isRetryable];
        }

        // 成功
        return ['ok' => true, 'httpCode' => $httpCode, 'data' => $responseData, 'raw' => $result];
    }
    
    return ['ok' => false, 'error' => '图像识别服务暂时不可用，已重试' . $maxRetries . '次'];
}

try {
    $zhipuApiKey  = function_exists('getGLMApiKey')
        ? getGLMApiKey()
        : (getenv('GLM_API_KEY') ?: '');
    if (trim($zhipuApiKey) === '') {
        jsonResponse(false, 'GLM API Key 未配置，请在 .env 中设置 GLM_API_KEY');
    }
    $zhipuBaseUrl = function_exists('getGLMApiBase')
        ? rtrim(getGLMApiBase(), '/')
        : 'https://open.bigmodel.cn/api/paas/v4'; // 智谱开放平台
    $zhipuModel   = 'glm-5v-turbo';  // GLM-5V-Turbo 多模态模型（2026年最新版，支持图像+视频+文档）

    // 构造 data URL（GLM-4V 支持多模态 data URI）
    $dataUrl = 'data:' . $detectedMime . ';base64,' . $imageBase64;

    $systemPrompt = '你是专业的医疗文书OCR识别与结构化提取助手，专门处理血友病患者的手术病历。只输出纯JSON，禁止输出think标签、markdown代码块或任何非JSON内容。输出必须是合法的 JSON 对象，且必须包含 surgery 字段。';

    $userPrompt = "请识别这张手术病历图片，提取结构化信息。\n\n{$patientContext}\n\n"
        . "提取以下字段（如果图片中没有某项，填 null）：\n"
        . "surgery_date(手术日期 YYYY-MM-DD HH:MM)、surgery_name(手术名称)、hospital_name(医院全称)、surgeon_name(主刀医生)、diagnosis(术前诊断)、anesthesia_method(麻醉方式)、factor_type(凝血因子类型 FVIII/FIX)、factor_dosage(因子剂量如3000IU)、factor_replacement(因子替代治疗方案)、surgery_findings(术中所见)、post_op_plan(术后康复计划)、pain_level(疼痛等级 低/中/高)、post_op_feeling(术后状况描述)、notes(其他备注)。\n\n"
        . "严格以 JSON 格式返回。JSON结构顺序必须是：{\"surgery\":{...所有字段...},\"ocr_raw_text\":\"简短摘要(不超过200字)\",\"confidence\":整数}。\n"
        . "注意：surgery 必须放在最前面，ocr_raw_text 只需简短摘要不要完整原文。不要包含任何非JSON内容。";

    $payload = json_encode([
        'model'       => $zhipuModel,
        'messages'    => [
            ['role' => 'system', 'content' => $systemPrompt],
            [
                'role'    => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $userPrompt],
                    ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]]
                ]
            ]
        ],
        'temperature' => 0.1,
        'max_tokens'  => 16384,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    // 调用带重试的API
    $callResult = callGLMVision($zhipuApiKey, $zhipuBaseUrl, $zhipuModel, $payload);
    
    if (!$callResult['ok']) {
        error_log('[OCR] ' . $callResult['error']);
        $canRetry = !empty($callResult['retryable']);
        jsonResponse(false, $callResult['error'], ['can_retry' => $canRetry]);
    }
    
    $responseData = $callResult['data'];
    $result       = $callResult['raw'];

    $aiReply = trim($responseData['choices'][0]['message']['content'] ?? '');
    if (empty($aiReply)) {
        @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | GLM-4V empty reply! full=" . $result . "\n", FILE_APPEND);
        jsonResponse(false, '图像识别服务未返回有效内容');
    }

    @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | GLM-4V AI OK len=" . strlen($aiReply)
        . " preview=" . substr(str_replace(["\r","\n"], '', $aiReply), 0, 200) . "\n", FILE_APPEND);

    // 清理 think 标签（GLM-4.6V 可能返回思考内容）
    $cleanReply = $aiReply;
    // 移除 <think>...</think> 标签及其内容
    $cleanReply = preg_replace('/<think>[\s\S]*?<\/think>/i', '', $cleanReply);
    // 移除 markdown 代码块标记
    $cleanReply = trim($cleanReply);
    if (strpos($cleanReply, '```') === 0 || strpos($cleanReply, '{"') !== 0) {
        $cleanReply = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $cleanReply);
        $cleanReply = trim($cleanReply);
    }

    @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | Cleaned reply len=" . strlen($cleanReply)
        . " first100=" . substr(str_replace(["\r","\n"], '', $cleanReply), 0, 100) . "\n", FILE_APPEND);

    // 解析返回的 JSON
    $parsed = json_decode($cleanReply, true);
    if (!$parsed) {
        // 尝试提取 JSON 对象
        if (preg_match('/\{[\s\S]*\}/', $cleanReply, $m)) {
            $parsed = json_decode(trim($m[0]), true);
        }
    }

    if (!$parsed || !isset($parsed['surgery'])) {
        @file_put_contents($dbgFile, date('Y-m-d H:i:s') . " | JSON parse FAILED! parsed=" . ($parsed ? 'yes' : 'no')
            . " hasSurgery=" . isset($parsed['surgery']) . "\n", FILE_APPEND);
        jsonResponse(true, '已识别但未能完整提取结构化信息', [
            'ocr_raw_text' => $aiReply,
            'surgery'      => null,
            'confidence'   => 0
        ]);
    }

    // 清理空字段
    $surgery = [];
    foreach (($parsed['surgery'] ?? []) as $key => $value) {
        if ($value !== null && $value !== '') {
            $surgery[$key] = $value;
        }
    }

    jsonResponse(true, '识别成功', [
        'ocr_raw_text' => $parsed['ocr_raw_text'] ?? $aiReply,
        'surgery'      => $surgery,
        'confidence'   => intval($parsed['confidence'] ?? 70)
    ]);

} catch (Exception $e) {
    error_log('[OCR] 异常: ' . $e->getMessage());
    jsonResponse(false, '图像识别服务异常: ' . $e->getMessage());
}
