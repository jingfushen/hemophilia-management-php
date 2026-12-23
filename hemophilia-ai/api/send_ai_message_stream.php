<?php
/**
 * Stable AI streaming endpoint with tool calling support.
 * POST /hemophilia-ai/api/send_ai_message_stream.php
 */

while (ob_get_level()) {
    ob_end_clean();
}
ini_set('output_buffering', 'off');
ini_set('zlib.output_compression', '0');
ini_set('implicit_flush', '1');

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
    require_once __DIR__ . '/../../api/includes/privacy.php';
    require_once __DIR__ . '/../../api/includes/bleeding-risk-state.php';
    require_once __DIR__ . '/../../api/includes/marstacimab-state.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
    require_once __DIR__ . '/../../../api/includes/privacy.php';
    require_once __DIR__ . '/../../../api/includes/bleeding-risk-state.php';
    require_once __DIR__ . '/../../../api/includes/marstacimab-state.php';
}
require_once __DIR__ . '/ai_session_service.php';
require_once __DIR__ . '/ai_knowledge_router.php';
require_once __DIR__ . '/ai_datetime.php';

// Re-assert SSE header because config may set JSON content type.
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$GLOBALS['AI_TURN_CONTEXT'] = null;
register_shutdown_function(function() {
    $ctx = &$GLOBALS['AI_TURN_CONTEXT'];
    if (!is_array($ctx) || !empty($ctx['finalized'])) {
        return;
    }
    try {
        if (!empty($ctx['assistant_message_id'])) {
            aiFailAssistantMessage(
                $ctx['db'],
                $ctx['assistant_message_id'],
                $ctx['content'] ?? '',
                connection_aborted() ? 'client disconnected' : 'request terminated',
                $ctx['usage'] ?? []
            );
        }
    } catch (Throwable $e) {
        error_log('AI shutdown persistence failed: ' . $e->getMessage());
    }
    if (!empty($ctx['lock_acquired']) && !empty($ctx['session_id'])) {
        aiReleaseSessionLock($ctx['db'], $ctx['session_id']);
    }
    $ctx['finalized'] = true;
});

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    sendError('Invalid request method');
    exit();
}

$body = getRequestBody();
$sessionId = trim((string)($body['session_id'] ?? ''));
$userMessage = trim((string)($body['message'] ?? ''));
$uploadedImages = $body['images'] ?? [];
if (!is_array($uploadedImages)) {
    $uploadedImages = [];
}
// 过滤无效的图片URL
$uploadedImages = array_values(array_filter($uploadedImages, function($url) {
    return is_string($url) && trim($url) !== '';
}));

if ($userMessage === '') {
    http_response_code(422);
    sendError('message is required');
    exit();
}

try {
    $db = getDBConnection();
    aiEnsureTables($db);
    $owner = aiRequirePatientOwner($db);
    $patient = $owner['patient'];

    $session = $sessionId !== ''
        ? aiRequireOwnedSession($db, $owner, $sessionId)
        : aiCreateSession($db, $owner);
    $sessionId = $session['id'];

    if (!aiAcquireSessionLock($db, $sessionId, 1)) {
        http_response_code(409);
        sendError('该会话正在生成回复，请稍后再试');
        exit();
    }

    $GLOBALS['AI_TURN_CONTEXT'] = [
        'db' => $db,
        'session_id' => $sessionId,
        'user_message_id' => null,
        'assistant_message_id' => null,
        'content' => '',
        'tool_metadata' => [],
        'usage' => [],
        'route' => ['source' => 'fallback', 'groups' => [], 'hashes' => []],
        'failed' => false,
        'finalized' => false,
        'lock_acquired' => true,
    ];

    $userMessageId = aiInsertUserMessage($db, $sessionId, $userMessage, $uploadedImages);
    $sessionTitle = aiAutotitleSession($db, $owner, $sessionId, $userMessage);
    $session['title'] = $sessionTitle;
    $GLOBALS['AI_TURN_CONTEXT']['user_message_id'] = $userMessageId;

    $sessionContext = aiPrepareSessionContext($db, $session, $userMessageId);
    $knowledgeRoute = aiBuildRoutedKnowledge($userMessage, $sessionContext['history']);
    $GLOBALS['AI_TURN_CONTEXT']['route'] = $knowledgeRoute;
    $GLOBALS['AI_TURN_CONTEXT']['usage'] = aiMergeUsage(
        $sessionContext['summary_usage'] ?? [],
        $knowledgeRoute['usage'] ?? []
    );
    $assistantMessageId = aiInsertAssistantPlaceholder($db, $sessionId, $knowledgeRoute);
    $GLOBALS['AI_TURN_CONTEXT']['assistant_message_id'] = $assistantMessageId;

    sendSSE([
        'type' => 'session',
        'session' => [
            'id' => $sessionId,
            'title' => $sessionTitle,
            'created_at' => $session['created_at'] ?? null,
            'updated_at' => date('Y-m-d H:i:s'),
        ],
        'user_message_id' => $userMessageId,
    ]);

    $contextInfo = buildContextInfo($db, $patient);
    $systemPrompt = loadSystemPrompt();
    $skillCatalog = buildSkillCatalog();
    $skillsGuide = buildSkillsGuide($skillCatalog);
    $routedKnowledge = aiLoadKnowledgeGroups($knowledgeRoute['groups'], false);
    $summaryBlock = $sessionContext['summary'] !== ''
        ? "Current session rolling summary:\n" . $sessionContext['summary']
        : "Current session rolling summary:\nNone";
    $finalSystemPrompt = trim(
        ($systemPrompt ? ($systemPrompt . "\n\n") : '')
        . $contextInfo . "\n\n"
        . $summaryBlock . "\n\n"
        . ($routedKnowledge['content'] !== '' ? ($routedKnowledge['content'] . "\n\n") : '')
        . $skillsGuide
    );

    $messages = [
        ['role' => 'system', 'content' => $finalSystemPrompt]
    ];

    foreach ($sessionContext['history'] as $msg) {
        $messages[] = $msg;
    }

    $messages[] = ['role' => 'user', 'content' => $userMessage];

    $tools = buildToolsFromSkills($skillCatalog);

    // ============================================
    // Round 1: 使用非流式调用检测工具调用
    // DeepSeek 流式模式下的 Function Calling 不够稳定，
    // 改用非流式调用确保可靠检测 tool_calls
    //
    // 始终传递所有工具，让模型自行判断是否需要调用。
    // filterIncompleteToolCalls 会在后端安全过滤含缺失必填字段的调用。
    // ============================================
    $round1 = callGLM($messages, $tools, [
        'temperature' => 0.3,
        'max_tokens' => 4096
    ]);
    if (!$round1['success']) {
        sendError($round1['message'] ?: 'AI request failed');
        exit();
    }
    captureModelUsage($round1['usage'] ?? []);

    $assistantMessage = $round1['assistant_message'];
    $assistantText = extractTextContent($assistantMessage['content'] ?? '');
    $toolCalls = $assistantMessage['tool_calls'] ?? [];

    // 发送 reasoning 给前端（如果有）
    if (!empty($round1['reasoning_content'])) {
        sendSSE(['type' => 'reasoning', 'content' => $round1['reasoning_content']]);
    }

    // 如果没有检测到工具调用，尝试关键字路由兜底
    if (empty($toolCalls)) {
        $routeDecision = routeToolByIntent($userMessage, $skillCatalog);
        if (!empty($routeDecision['matched'])) {
            error_log('Round1 returned no tool_calls, trying auto-route: ' . json_encode($routeDecision, JSON_UNESCAPED_UNICODE));
            $retry = retryWithForcedToolRoute($messages, $tools, $routeDecision);
            if (!empty($retry['success'])) {
                captureModelUsage($retry['usage'] ?? []);
                $assistantMessage = $retry['assistant_message'];
                $assistantText = extractTextContent($assistantMessage['content'] ?? '');
                $toolCalls = $assistantMessage['tool_calls'] ?? [];
                if (!empty($retry['reasoning_content'])) {
                    sendSSE(['type' => 'reasoning', 'content' => $retry['reasoning_content']]);
                }
            } else {
                error_log('auto route retry failed: ' . ($retry['message'] ?? 'unknown'));
            }
        }
    }

    // 无工具调用：将文本流式推送前端后结束
    if (empty($toolCalls)) {
        if ($assistantText !== '') {
            streamText($assistantText);
        } else {
            // Round1 返回空文本且无 tool_calls，用流式重试获取文本回复
            error_log('Round1 returned empty text and no tool_calls, falling back to streaming');
            $fallbackStream = callGLMStream($messages, [], [], [
                'reasoning' => function($text) { sendSSE(['type' => 'reasoning_delta', 'content' => $text]); },
                'content'   => function($text) { sendSSE(['type' => 'token', 'content' => $text]); },
            ]);
            captureModelUsage($fallbackStream['usage'] ?? []);
            if (empty($fallbackStream['success'])) {
                sendError($fallbackStream['message'] ?? 'AI request failed');
                exit();
            }
        }
        sendDone();
        exit();
    }

    error_log('Round1 tool_calls detected: ' . json_encode($toolCalls, JSON_UNESCAPED_UNICODE));

    // Safety net: filter out tool calls that are missing critical parameters.
    // The AI should have already asked the user, but this prevents invalid writes.
    $toolCalls = filterIncompleteToolCalls($toolCalls, $userMessage);
    if (empty($toolCalls)) {
        // All tool calls were filtered out due to missing required info.
        if ($assistantText !== '') {
            streamText($assistantText);
        } else {
            // 保底：text 为空时（如强制 tool_choice 导致模型只调工具不产出文本），
            // 用流式调用重新获取文本回复（不带工具约束）。
            error_log('Tool calls filtered out and no text, falling back to streaming');
            $filteredFallback = callGLMStream($messages, [], [], [
                'reasoning' => function($text) { sendSSE(['type' => 'reasoning_delta', 'content' => $text]); },
                'content'   => function($text) { sendSSE(['type' => 'token', 'content' => $text]); },
            ]);
            captureModelUsage($filteredFallback['usage'] ?? []);
            if (empty($filteredFallback['success'])) {
                sendError($filteredFallback['message'] ?? 'AI request failed');
                exit();
            }
        }
        sendDone();
        exit();
    }

    // Add assistant call message before tool execution.
    $messages[] = [
        'role' => 'assistant',
        'content' => ($assistantText === '' ? null : $assistantText),
        'tool_calls' => $toolCalls
    ];

    foreach ($toolCalls as $call) {
        $fnName = (string)($call['function']['name'] ?? '');
        $toolCallId = (string)($call['id'] ?? '');
        $argsJson = (string)($call['function']['arguments'] ?? '{}');
        $args = json_decode($argsJson, true);
        if (!is_array($args)) {
            $args = [];
        }

        sendSSE([
            'type' => 'tool_call',
            'name' => $fnName,
            'args' => $args,
            'status' => 'calling'
        ]);

        // 不在后端写库，避免与前端表单提交重复
        // 后端仅预计算活性等数据传给前端，前端表单提交是唯一写入入口
        $toolResult = buildPreviewToolResult($db, $patient, $fnName, $args, $userMessage, $skillCatalog, $uploadedImages);

        sendSSE([
            'type' => 'tool_result',
            'name' => $fnName,
            'success' => (bool)($toolResult['success'] ?? false),
            'data' => $toolResult['data'] ?? null,
            'message' => $toolResult['message'] ?? '',
            'is_preview' => true
        ]);

        $messages[] = [
            'role' => 'tool',
            'tool_call_id' => $toolCallId,
            'content' => json_encode($toolResult, JSON_UNESCAPED_UNICODE)
        ];
    }

    // Round 2: final answer after tools (streaming).
    $round2 = callGLMStream($messages, [], [], [
        'reasoning' => function($text) { sendSSE(['type' => 'reasoning_delta', 'content' => $text]); },
        'content'   => function($text) { sendSSE(['type' => 'token', 'content' => $text]); },
    ]);
    captureModelUsage($round2['usage'] ?? []);
    if (!$round2['success']) {
        $fallback = $assistantText !== '' ? $assistantText : 'Tool executed, but final answer generation failed.';
        streamText($fallback);
        sendDone();
        exit();
    }

    sendDone();
} catch (Throwable $e) {
    error_log('send_ai_message_stream fatal: ' . $e->getMessage() . '; trace=' . $e->getTraceAsString());
    $knownErrors = [
        'PATIENT_AUTH_REQUIRED' => ['status' => 403, 'message' => '仅患者账号可以使用患者 AI 助手'],
        'PATIENT_NOT_FOUND' => ['status' => 404, 'message' => '患者账号不存在'],
        'AI_SESSION_NOT_FOUND' => ['status' => 404, 'message' => '会话不存在或无权访问'],
    ];
    $known = $knownErrors[$e->getMessage()] ?? null;
    if (!headers_sent()) {
        http_response_code($known['status'] ?? 500);
    }
    sendError($known['message'] ?? 'AI service temporarily unavailable');
}

function loadSystemPrompt() {
    $candidates = [
        __DIR__ . '/../knowledge/core.md',
    ];
    foreach ($candidates as $p) {
        if (file_exists($p)) {
            $content = @file_get_contents($p);
            if (is_string($content) && trim($content) !== '') {
                return $content;
            }
        }
    }
    return '';
}

function normalizeHistory($history) {
    if (!is_array($history)) {
        return [];
    }
    $out = [];
    foreach ($history as $msg) {
        if (!is_array($msg)) {
            continue;
        }
        $role = $msg['role'] ?? '';
        $content = $msg['content'] ?? '';
        if (!in_array($role, ['user', 'assistant', 'system'], true)) {
            continue;
        }
        if (!is_string($content) || trim($content) === '') {
            continue;
        }
        $out[] = ['role' => $role, 'content' => $content];
    }
    // Keep history bounded for model latency/cost.
    if (count($out) > 20) {
        $out = array_slice($out, -20);
    }
    return $out;
}

function loadPatient($db, $patientId) {
    $pid = trim((string)$patientId);
    if ($pid === '') {
        return null;
    }

    // 兼容前端传手机号（patientId=phone）与传主键ID两种情况
    $stmt = $db->prepare('SELECT * FROM patients WHERE id = ? LIMIT 1');
    $stmt->execute([$pid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        return $row;
    }

    $stmt2 = $db->prepare('SELECT * FROM patients WHERE phone = ? LIMIT 1');
    $stmt2->execute([$pid]);
    $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
    return is_array($row2) ? $row2 : null;
}

function patientIdentityCandidates($patient, $fallback = '') {
    return array_values(array_unique(array_filter([
        trim((string)$fallback),
        (string)($patient['id'] ?? ''),
        (string)($patient['phone'] ?? '')
    ], function($value) {
        return $value !== '';
    })));
}

function buildContextInfo($db, $patient) {
    $patientId = (string)($patient['id'] ?? '');
    $patientIds = patientIdentityCandidates($patient, $patientId);
    $patientPlaceholders = implode(',', array_fill(0, count($patientIds), '?'));

    $latestInjection = null;
    try {
        $stmt = $db->prepare("SELECT injection_time, injection_dosage, factor_type, post_injection_activity, injection_site, bleeding_site, bleeding_side, notes FROM injection_records WHERE patient_id IN ({$patientPlaceholders}) ORDER BY injection_time DESC LIMIT 1");
        $stmt->execute($patientIds);
        $latestInjection = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('latest injection query failed: ' . $e->getMessage());
    }

    $activeSurgery = null;
    try {
        $stmt = $db->prepare("SELECT id, surgery_name, surgery_date, hospital_name, surgeon_name, high_risk_until, is_high_risk FROM surgery_monitoring WHERE patient_id IN ({$patientPlaceholders}) AND monitor_status = 'active' ORDER BY id DESC LIMIT 1");
        $stmt->execute($patientIds);
        $activeSurgery = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // Optional table, ignore.
    }

    $lines = [];
    $lines[] = 'Patient context:';
    $lines[] = '- patient_ref: ' . pseudonymizePatientId($patientId) . ' (de-identified for privacy)';
    $lines[] = '- hemophilia_type: ' . ($patient['hemophilia_type'] ?? '');
    $lines[] = '- weight_kg: ' . (isset($patient['weight']) ? $patient['weight'] : '');
    $lines[] = '- half_life_hours: ' . (isset($patient['half_life']) ? $patient['half_life'] : '');
    $lines[] = '- baseline_activity_percent: ' . (isset($patient['baseline_activity']) ? $patient['baseline_activity'] : '');
    $lines[] = '- recovery_rate: ' . (isset($patient['recovery_rate']) ? $patient['recovery_rate'] : 'not_measured');
    $lines[] = '- inhibitor: ' . (!empty($patient['inhibitor']) ? 'yes' : 'no');

    if ($latestInjection) {
        $lines[] = '';
        $lines[] = 'Latest injection:';
        $lines[] = '- time: ' . ($latestInjection['injection_time'] ?? '');
        $lines[] = '- dosage: ' . ($latestInjection['injection_dosage'] ?? '');
        $lines[] = '- factor_type: ' . ($latestInjection['factor_type'] ?? '');
        $lines[] = '- post_activity: ' . ($latestInjection['post_injection_activity'] ?? '');
        $lines[] = '- injection_site: ' . ($latestInjection['injection_site'] ?? '');
        $lines[] = '- bleeding_site: ' . ($latestInjection['bleeding_site'] ?? '');
        $lines[] = '- bleeding_side: ' . ($latestInjection['bleeding_side'] ?? '');
        $lines[] = '- notes: ' . ($latestInjection['notes'] ?? '');

        // 计算当前实时活性：基于最近一次注射的 post_activity + PK衰减公式
        $postActivity = floatval($latestInjection['post_injection_activity'] ?? 0);
        $injectionTime = (string)($latestInjection['injection_time'] ?? '');
        $halfLife = floatval($patient['half_life'] ?? 0);
        $baselineActivity = floatval($patient['baseline_activity'] ?? 0);

        if ($postActivity > 0 && $injectionTime !== '' && $halfLife > 0) {
            $injTs = strtotime($injectionTime);
            $nowTs = time();
            if ($injTs !== false && $nowTs > $injTs) {
                $elapsedHours = ($nowTs - $injTs) / 3600;
                $baseline = max(0, $baselineActivity);
                // current = baseline + (post_activity - baseline) × 0.5^(elapsed / half_life)
                $currentActivity = $baseline + ($postActivity - $baseline) * pow(0.5, $elapsedHours / $halfLife);
                // 不低于基线
                $currentActivity = max($currentActivity, $baseline);
                $lines[] = '';
                $lines[] = 'Real-time activity (auto-calculated NOW=' . date('Y-m-d H:i') . '):';
                $lines[] = '- current_estimated_activity: ' . round($currentActivity, 1) . '%';
                $lines[] = '- hours_since_last_injection: ' . round($elapsedHours, 1);
                $lines[] = '- decay_formula: current = baseline + (post_activity - baseline) * 0.5^(elapsed_hours / half_life)';
                $lines[] = '- IMPORTANT: Use current_estimated_activity as the patient\'s current F8/F9 level for any advice.';
            }
        }
    }

    if ($activeSurgery) {
        $lines[] = '';
        $lines[] = 'Active surgery monitoring:';
        $lines[] = '- surgery_name: ' . ($activeSurgery['surgery_name'] ?? '');
        $lines[] = '- surgery_date: ' . ($activeSurgery['surgery_date'] ?? '');
        $lines[] = '- hospital_name: ' . ($activeSurgery['hospital_name'] ?? '');
        $lines[] = '- surgeon_name: ' . ($activeSurgery['surgeon_name'] ?? '');
        $lines[] = '- is_high_risk: ' . (!empty($activeSurgery['is_high_risk']) ? 'yes' : 'no');
        $lines[] = '- high_risk_until: ' . ($activeSurgery['high_risk_until'] ?? '');
    }

    return implode("\n", $lines);
}

function buildSkillCatalog() {
    return [
        [
            'module_key' => 'injection_page',
            'module' => 'Injection Page',
            'logic' => 'Injection page supports add/list/update/delete injection records and then refreshes latest activity.',
            'page_flow' => 'form submit -> add_injection_record; history query -> list_injection_records; edit -> update_injection_record; delete -> delete_injection_record',
            'route_keywords' => ['注射', '输注', '因子', '活性', 'injection', 'factor', 'dose'],
            'default_tool' => 'list_injection_records',
            'tools' => [
                [
                    'name' => 'add_injection_record',
                    'description' => 'Create a new injection record. Only pass post_injection_activity when the user gives an actual measured value; otherwise omit it and let backend auto-calculate with residual activity.',
                    'api' => '/api/add_injection_record.php',
                    'route_verbs' => ['记录', '新增', '添加', '补打', '打针', 'create', 'add', 'record'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'dosage' => ['type' => 'number'],
                            'dose' => ['type' => 'number'],
                            'injection_dosage' => ['type' => 'number'],
                            'injection_site' => ['type' => 'string'],
                            'site' => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                            'injection_time' => ['type' => 'string', 'description' => 'Exact injection datetime collected from the current conversation. Preserve a time given in an earlier turn; omit only when the user never specified one.'],
                            'brand_name' => ['type' => 'string'],
                            'factor_type' => ['type' => 'string'],
                            'post_injection_activity' => ['type' => 'number'],
                            'post_activity' => ['type' => 'number'],
                            'activity' => ['type' => 'number'],
                            'bleeding_site' => ['type' => 'string'],
                            'bleeding_side' => ['type' => 'string'],
                            'notes' => ['type' => 'string']
                        ],
                        'required' => []
                    ],
                    'handler' => 'skillHandleAddInjectionRecord'
                ],
                [
                    'name' => 'record_activity_measurement',
                    'description' => 'Record an injection with activity calculation (same as add_injection_record). When user wants to "记录活性", collect info in this order: 1) ask reason/site (规律性替代治疗/出血后治疗/围手术期治疗, and if bleeding, ask bleeding site and side), 2) ask dosage (IU), 3) ask time (default to now if not specified), then call add_injection_record with all collected parameters.',
                    'api' => '/api/add_injection_record.php',
                    'route_verbs' => ['记录活性', '活性是', '活性为', '测得活性', '测量活性', 'activity', '打因子', '打针记录'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'dosage' => ['type' => 'number'],
                            'dose' => ['type' => 'number'],
                            'injection_dosage' => ['type' => 'number'],
                            'injection_site' => ['type' => 'string'],
                            'site' => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                            'injection_time' => ['type' => 'string', 'description' => 'Exact injection datetime collected from the current conversation. Preserve a time given in an earlier turn; omit only when the user never specified one.'],
                            'brand_name' => ['type' => 'string'],
                            'factor_type' => ['type' => 'string'],
                            'post_injection_activity' => ['type' => 'number'],
                            'post_activity' => ['type' => 'number'],
                            'activity' => ['type' => 'number'],
                            'bleeding_site' => ['type' => 'string'],
                            'bleeding_side' => ['type' => 'string'],
                            'notes' => ['type' => 'string']
                        ],
                        'required' => []
                    ],
                    'handler' => 'skillHandleRecordActivityMeasurement'
                ],
                [
                    'name' => 'list_injection_records',
                    'description' => 'List injection history records.',
                    'api' => '/api/get_injection_records.php',
                    'route_verbs' => ['查询', '查看', '历史', '列表', '最近', 'list', 'show', 'history'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'limit' => ['type' => 'number']
                        ],
                        'required' => []
                    ],
                    'handler' => 'skillHandleListInjectionRecords'
                ],
                [
                    'name' => 'update_injection_record',
                    'description' => 'Update one injection record.',
                    'api' => '/api/update_injection_record.php',
                    'route_verbs' => ['修改', '更新', '更改', '编辑', 'update', 'edit'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'record_id' => ['type' => 'number'],
                            'injection_time' => ['type' => 'string'],
                            'dosage' => ['type' => 'number'],
                            'factor_type' => ['type' => 'string'],
                            'post_injection_activity' => ['type' => 'number'],
                            'injection_site' => ['type' => 'string'],
                            'bleeding_site' => ['type' => 'string'],
                            'bleeding_side' => ['type' => 'string'],
                            'notes' => ['type' => 'string']
                        ],
                        'required' => ['record_id']
                    ],
                    'handler' => 'skillHandleUpdateInjectionRecord'
                ],
                [
                    'name' => 'delete_injection_record',
                    'description' => 'Delete one injection record.',
                    'api' => '/api/delete_injection_record.php',
                    'route_verbs' => ['删除', '删掉', '移除', 'remove', 'delete'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'record_id' => ['type' => 'number']
                        ],
                        'required' => ['record_id']
                    ],
                    'handler' => 'skillHandleDeleteInjectionRecord'
                ]
            ]
        ],
        [
            'module_key' => 'surgery_page',
            'module' => 'Surgery Page',
            'logic' => 'Surgery page covers pre-op planning, intra-op supplements, post-op plan, and history management.',
            'page_flow' => 'save surgery -> create_surgery_record; history list -> list_surgery_records; modify -> edit_surgery_record; delete -> delete_surgery_record; adverse event -> report_adverse_event',
            'route_keywords' => ['手术', '术后', '术前', '住院', '麻醉', '上传手术', '上传记录', '手术记录上传', 'surgery', 'operation'],
            'default_tool' => 'list_surgery_records',
            'tools' => [
                [
                    'name' => 'create_surgery_record',
                    'description' => 'Create a surgery monitoring record.',
                    'api' => '/api/risk_monitoring.php?action=create_surgery_case',
                    'route_verbs' => ['登记', '新增', '记录', '创建', 'create', 'add'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'surgery_date' => ['type' => 'string'],
                            'surgery_name' => ['type' => 'string'],
                            'hospital_name' => ['type' => 'string'],
                            'surgeon_name' => ['type' => 'string'],
                            'diagnosis' => ['type' => 'string'],
                            'factor_replacement' => ['type' => 'string'],
                            'post_op_plan' => ['type' => 'string'],
                            'post_op_feeling' => ['type' => 'string'],
                            'pain_level' => ['type' => 'string'],
                            'bleeding_risk' => ['type' => 'string'],
                            'target_activity' => ['type' => 'number']
                        ],
                        'required' => ['surgery_name']
                    ],
                    'handler' => 'skillHandleCreateSurgeryRecord'
                ],
                [
                    'name' => 'list_surgery_records',
                    'description' => 'List surgery records.',
                    'api' => '/api/risk_monitoring.php?action=list_surgery',
                    'route_verbs' => ['查询', '查看', '列表', '历史', 'list', 'show', 'history'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'show_all' => ['type' => 'boolean']
                        ],
                        'required' => []
                    ],
                    'handler' => 'skillHandleListSurgeryRecords'
                ],
                [
                    'name' => 'edit_surgery_record',
                    'description' => 'Edit an existing surgery record.',
                    'api' => '/api/risk_monitoring.php?action=update_surgery_case',
                    'route_verbs' => ['修改', '更新', '编辑', 'update', 'edit'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'surgery_case_id' => ['type' => 'number'],
                            'surgery_date' => ['type' => 'string'],
                            'hospital_name' => ['type' => 'string'],
                            'surgeon_name' => ['type' => 'string'],
                            'surgery_name' => ['type' => 'string'],
                            'post_op_feeling' => ['type' => 'string'],
                            'pain_level' => ['type' => 'string'],
                            'diagnosis' => ['type' => 'string'],
                            'anesthesia_method' => ['type' => 'string'],
                            'factor_type' => ['type' => 'string'],
                            'factor_dosage' => ['type' => 'string'],
                            'factor_replacement' => ['type' => 'string'],
                            'surgery_findings' => ['type' => 'string'],
                            'post_op_plan' => ['type' => 'string']
                        ],
                        'required' => ['surgery_case_id']
                    ],
                    'handler' => 'skillHandleEditSurgeryRecord'
                ],
                [
                    'name' => 'delete_surgery_record',
                    'description' => 'Delete a surgery record.',
                    'api' => '/api/risk_monitoring.php?action=delete_surgery_case',
                    'route_verbs' => ['删除', '移除', 'delete', 'remove'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'surgery_case_id' => ['type' => 'number']
                        ],
                        'required' => ['surgery_case_id']
                    ],
                    'handler' => 'skillHandleDeleteSurgeryRecord'
                ],
                [
                    'name' => 'report_adverse_event',
                    'description' => 'Report post-op adverse event.',
                    'api' => '/api/risk_monitoring.php?action=report_adverse_event',
                    'route_verbs' => ['上报', '不良', '并发', '感染', '剧痛', '紧急', 'report', 'adverse'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'content' => ['type' => 'string'],
                            'severity' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'critical']]
                        ],
                        'required' => ['content']
                    ],
                    'handler' => 'skillHandleReportAdverseEvent'
                ]
            ]
        ],
        [
            'module_key' => 'message_page',
            'module' => 'Message Page',
            'logic' => 'Message page supports send/list/retract doctor messages, optional images and symptom details.',
            'page_flow' => 'new message -> send_message_to_doctor; list -> list_patient_messages; retract pending -> retract_patient_message',
            'route_keywords' => ['留言', '消息', '给医生', '发消息', '上传图片', '上传照片', '传图片', '传照片', '发图片', '发照片', 'message'],
            'default_tool' => 'list_patient_messages',
            'tools' => [
                [
                    'name' => 'send_message_to_doctor',
                    'description' => 'Send a message to doctor. You MUST auto-select the appropriate department based on the message content: 血液内科=general hemophilia/bleeding/factor questions; 关节与运动医学科=joint pain/swelling/target joint/orthopedic issues; 康复科=rehabilitation/exercise/recovery guidance; 普通外科=surgery-related; 牙科=dental procedures/tooth extraction; 心理与精神科=psychological support/anxiety/mental health; 神经内科或外科=neurological symptoms/nerve compression. Default to 血液内科 if unsure.',
                    'api' => '/api/submit_message.php',
                    'route_verbs' => ['发送', '留言给', '发给医生', '告诉医生', '咨询医生', '给医生留言', 'send', 'submit'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'content' => ['type' => 'string'],
                            'department' => ['type' => 'string'],
                            'symptoms' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'custom_symptom' => ['type' => 'string'],
                            'pain_level' => ['type' => 'number'],
                            'images' => ['type' => 'array', 'items' => ['type' => 'string']]
                        ],
                        'required' => ['content']
                    ],
                    'handler' => 'skillHandleSendMessageToDoctor'
                ],
                [
                    'name' => 'upload_image_to_doctor',
                    'description' => 'User wants to upload an image/file to send to the doctor. This shows an upload card in the chat so the user can select and upload a file directly. Do NOT call send_message_to_doctor for this intent — use this tool instead when the user explicitly wants to upload/send an image or file to their doctor.',
                    'api' => '/api/upload_message_image.php',
                    'route_verbs' => ['上传', '传图', '发图', '传照片', '发照片', '传文件', '发文件', '传个', '发个', 'upload'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'department' => ['type' => 'string'],
                            'content' => ['type' => 'string']
                        ],
                        'required' => []
                    ],
                    'handler' => 'skillHandleUploadImageToDoctor'
                ],
                [
                    'name' => 'list_patient_messages',
                    'description' => 'List patient messages and replies.',
                    'api' => '/api/get_patient_messages.php',
                    'route_verbs' => ['查询', '查看', '列表', '历史', '回复', 'list', 'show', 'history'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'status' => ['type' => 'string', 'enum' => ['all', 'pending', 'replied', 'retracted']]
                        ],
                        'required' => []
                    ],
                    'handler' => 'skillHandleListPatientMessages'
                ],
                [
                    'name' => 'retract_patient_message',
                    'description' => 'Retract pending patient message.',
                    'api' => '/api/retract_message.php',
                    'route_verbs' => ['撤回', '撤销', '取消留言', 'retract', 'cancel'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'message_id' => ['type' => 'number']
                        ],
                        'required' => ['message_id']
                    ],
                    'handler' => 'skillHandleRetractPatientMessage'
                ]
            ]
        ],
        [
            'module_key' => 'target_joint_page',
            'module' => 'Target Joint Page',
            'logic' => 'Target-joint page supports target joint and pseudotumor records plus history management.',
            'page_flow' => 'add target joint -> add_target_joint; add pseudotumor -> add_pseudotumor_record; history -> list_target_joint_records; delete -> delete_target_joint_record',
            'route_keywords' => ['靶关节', '关节管理', '假瘤', '关节', 'targetjoint', 'pseudotumor'],
            'default_tool' => 'list_target_joint_records',
            'tools' => [
                [
                    'name' => 'add_target_joint',
                    'description' => 'Create a target-joint record.',
                    'api' => '/api/risk_monitoring.php?action=submit_target_joint',
                    'route_verbs' => ['记录', '新增', '添加', '登记', 'create', 'add'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'bleeding_side' => ['type' => 'string'],
                            'bleeding_site' => ['type' => 'string'],
                            'site_name' => ['type' => 'string'],
                            'joint_code' => ['type' => 'string'],
                            'pettersson_score' => ['type' => 'number'],
                            'symptoms' => ['type' => 'string'],
                            'is_active' => ['type' => 'boolean'],
                            'detected_date' => ['type' => 'string'],
                            'bleeding_count_6m' => ['type' => 'number'],
                            'is_pseudotumor' => ['type' => 'boolean'],
                            'notes' => ['type' => 'string']
                        ],
                        'required' => []
                    ],
                    'handler' => 'skillHandleAddTargetJoint'
                ],
                [
                    'name' => 'add_pseudotumor_record',
                    'description' => 'Create a pseudotumor record in target-joint module.',
                    'api' => '/api/risk_monitoring.php?action=submit_target_joint',
                    'route_verbs' => ['假瘤', '添加假瘤', '记录假瘤', 'pseudotumor'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'location' => ['type' => 'string'],
                            'size' => ['type' => 'string'],
                            'imaging_result' => ['type' => 'string'],
                            'notes' => ['type' => 'string']
                        ],
                        'required' => ['location']
                    ],
                    'handler' => 'skillHandleAddPseudotumorRecord'
                ],
                [
                    'name' => 'list_target_joint_records',
                    'description' => 'List target-joint and pseudotumor records.',
                    'api' => '/api/risk_monitoring.php?action=list_target_joint',
                    'route_verbs' => ['查询', '查看', '列表', '历史', 'list', 'show', 'history'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [],
                        'required' => []
                    ],
                    'handler' => 'skillHandleListTargetJointRecords'
                ],
                [
                    'name' => 'delete_target_joint_record',
                    'description' => 'Delete target-joint or pseudotumor record.',
                    'api' => '/api/risk_monitoring.php?action=delete_target_joint',
                    'route_verbs' => ['删除', '删掉', '移除', 'delete', 'remove'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'record_id' => ['type' => 'number']
                        ],
                        'required' => ['record_id']
                    ],
                    'handler' => 'skillHandleDeleteTargetJointRecord'
                ]
            ]
        ],
        [
            'module_key' => 'marstacimab_page',
            'module' => 'Marstacimab Page',
            'logic' => 'Marstacimab (马塔西单抗) protection period monitoring: add/list/update/delete injection records, check protection status.',
            'page_flow' => 'add record -> add_marstacimab_record; list -> list_marstacimab_records; update -> update_marstacimab_record; delete -> delete_marstacimab_record; status -> get_marstacimab_status',
            'route_keywords' => ['马塔西单抗', '保护期', 'marstacimab', '保护状态', '马塔西', '非因子'],
            'default_tool' => 'get_marstacimab_status',
            'tools' => [
                [
                    'name' => 'add_marstacimab_record',
                    'description' => 'Record a marstacimab (马塔西单抗) injection. Default dose: 150mg weekly maintenance, 300mg loading dose. Protection period is 168 hours (7 days).',
                    'api' => '/marstacimab-monitor/api/save_marstacimab.php',
                    'route_verbs' => ['记录', '新增', '添加', '注射', '打了', 'create', 'add', 'record'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'drug_spec_mg' => ['type' => 'number', 'description' => 'Dosage in mg: 150 (maintenance) or 300 (loading). Default 150.'],
                            'injection_time' => ['type' => 'string', 'description' => 'Injection datetime, e.g. "2026-04-08 14:30". Defaults to now.'],
                            'notes' => ['type' => 'string']
                        ],
                        'required' => []
                    ],
                    'handler' => 'skillHandleAddMarstacimabRecord'
                ],
                [
                    'name' => 'list_marstacimab_records',
                    'description' => 'List marstacimab injection records with protection status.',
                    'api' => '/marstacimab-monitor/api/get_marstacimab_records.php',
                    'route_verbs' => ['查询', '查看', '列表', '历史', '记录', 'list', 'show', 'history'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'limit' => ['type' => 'number']
                        ],
                        'required' => []
                    ],
                    'handler' => 'skillHandleListMarstacimabRecords'
                ],
                [
                    'name' => 'update_marstacimab_record',
                    'description' => 'Update a marstacimab injection record (e.g. correct time or dosage).',
                    'api' => '/marstacimab-monitor/api/update_marstacimab_record.php',
                    'route_verbs' => ['修改', '更新', '更改', '编辑', 'update', 'edit'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'record_id' => ['type' => 'number'],
                            'drug_spec_mg' => ['type' => 'number'],
                            'injection_time' => ['type' => 'string'],
                            'notes' => ['type' => 'string']
                        ],
                        'required' => ['record_id']
                    ],
                    'handler' => 'skillHandleUpdateMarstacimabRecord'
                ],
                [
                    'name' => 'delete_marstacimab_record',
                    'description' => 'Delete a marstacimab injection record.',
                    'api' => '/marstacimab-monitor/api/delete_marstacimab_record.php',
                    'route_verbs' => ['删除', '删掉', '移除', 'delete', 'remove'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'record_id' => ['type' => 'number']
                        ],
                        'required' => ['record_id']
                    ],
                    'handler' => 'skillHandleDeleteMarstacimabRecord'
                ],
                [
                    'name' => 'get_marstacimab_status',
                    'description' => 'Get current marstacimab protection status: whether protected, remaining time, last injection info.',
                    'api' => '/marstacimab-monitor/api/get_marstacimab_records.php',
                    'route_verbs' => ['状态', '保护', '剩余', '还有多久', '有效期', '是否保护', 'status', 'check'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [],
                        'required' => []
                    ],
                    'handler' => 'skillHandleGetMarstacimabStatus'
                ]
            ]
        ]
    ];
}

function buildToolsFromSkills($skillCatalog) {
    $tools = [];
    foreach ($skillCatalog as $skill) {
        $toolList = $skill['tools'] ?? [];
        foreach ($toolList as $tool) {
            $params = $tool['parameters'] ?? [];
            // Ensure properties is always an object (even when empty) for strict JSON Schema validation.
            // PHP json_encode([]) produces "[]" (array), but DeepSeek requires "{}" (object).
            if (is_array($params) && isset($params['properties']) && is_array($params['properties']) && empty($params['properties'])) {
                $params['properties'] = new stdClass();
            }
            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'parameters' => $params
                ]
            ];
        }
    }
    return $tools;
}

function buildSkillsGuide($skillCatalog) {
    $lines = [];
    $lines[] = 'AUTO TOOL DISPATCH POLICY (HIGHEST PRIORITY):';
    $lines[] = '';
    $lines[] = '## STEP 1: IDENTIFY INTENT — BUT DO NOT ASSUME';
    $lines[] = 'Listen to the user. If the intent is vague (e.g. "我遇到问题了", "不舒服", "我想问一下"),';
    $lines[] = 'DO NOT assume which tool to call. Instead, ASK the user to clarify first.';
    $lines[] = 'Only consider a tool when the user EXPLICITLY describes what they want to do:';
    $lines[] = '- "我刚打了1000单位" → injection (has dosage)';
    $lines[] = '- "我想留言给医生说关于出血的事" → message (explicit action + detail)';
    $lines[] = '- "帮我问问医生" → message (explicit request)';
    $lines[] = '- "我左膝反复出血" → target joint (explicit body part + symptom)';
    $lines[] = '- "我打了马塔西单抗" → marstacimab (explicit drug name)';
    $lines[] = '- "马塔西单抗保护期还剩多久" → marstacimab status (explicit query)';
    $lines[] = 'Vague signals that need CLARIFICATION (NOT tool call):';
    $lines[] = '- "我遇到问题了" → ask "什么问题呢？"';
    $lines[] = '- "不舒服" → ask "哪里不舒服？什么症状？"';
    $lines[] = '- "我想问一下" → ask "想问什么呢？"';
    $lines[] = '';
    $lines[] = '## STEP 2: CONFIRM INTENT AND COLLECT ALL REQUIRED INFO';
    $lines[] = 'CRITICAL RULE: NEVER call a tool when required fields are missing.';
    $lines[] = 'When a tool intent is detected but required info is incomplete:';
    $lines[] = '1. Briefly confirm the intent (e.g. "好的，我帮您记录注射。")';
    $lines[] = '2. Ask ALL missing required fields in ONE natural message (not a list)';
    $lines[] = '3. Wait for user to provide the info before calling the tool';
    $lines[] = '';
    $lines[] = '## STEP 3: CALL TOOL ONLY WHEN ALL REQUIRED INFO IS PRESENT';
    $lines[] = 'Only call the tool after the user has provided all required parameters.';
    $lines[] = 'If the user has already provided all required info in the current or previous messages, proceed to call the tool immediately.';
    $lines[] = '';
    $lines[] = '## REQUIRED FIELDS PER TOOL (check before every tool call):';
    $lines[] = '- add_injection_record: dosage(IU), injection_site(reason); optional: brand_name, bleeding_site/bleeding_side(if bleeding), injection_time';
    $lines[] = '- send_message_to_doctor: content(what to tell doctor); optional: department(auto-detect), symptoms, pain_level';
    $lines[] = '  IMPORTANT: When user wants to send a message, FIRST ask for the content. DO NOT call the tool until user provides the message content.';
    $lines[] = '- report_adverse_event: content(description of event); optional: severity(auto-detect)';
    $lines[] = '- add_target_joint: site_name(joint location); optional: is_pseudotumor, notes';
    $lines[] = '- create_surgery_record: surgery_name; optional: surgery_date, hospital_name, surgeon_name';
    $lines[] = '- add_pseudotumor_record: location; optional: size, imaging_result, notes';
    $lines[] = '- add_marstacimab_record: none required(defaults to 150mg, now); optional: drug_spec_mg(150 or 300), injection_time';
    $lines[] = '- update_marstacimab_record: record_id; optional: drug_spec_mg, injection_time';
    $lines[] = '- delete_marstacimab_record: record_id';
    $lines[] = '- get_marstacimab_status: none required';
    $lines[] = '- retract_patient_message: message_id(which message to retract)';
    $lines[] = '';
    $lines[] = '## IMPORTANT: DO NOT FABRICATE VALUES';
    $lines[] = 'If the user did not mention a value, DO NOT make up one. Ask the user instead.';
    $lines[] = 'Exception: injection_time defaults to current time only if the user never specified a time anywhere in this session.';
    $lines[] = 'If injection_time was provided in an earlier turn, preserve that exact value in the final tool call even when the latest turn only supplies another field or says yes.';
    $lines[] = '';
    $lines[] = '## CONVERSATION FLOW FOR "记录活性/注射":';
    $lines[] = 'a) First ask the reason/site: "请问这次注射是什么原因？（规律性替代治疗 / 出血后治疗 / 围手术期治疗）"';
    $lines[] = 'b) If the reason is "出血后治疗", also ask: "出血部位是哪里？左侧还是右侧？"';
    $lines[] = 'c) Then ask dosage: "请问注射了多少 IU？"';
    $lines[] = 'd) After collecting ALL info, call record_activity_measurement or add_injection_record.';
    $lines[] = '';
    $lines[] = '## CONVERSATION FLOW FOR "留言给医生":';
    $lines[] = 'a) When user expresses intent to leave a message but has NOT provided content, first ask: "好的，请问您想留言什么内容？请详细描述您的情况。" DO NOT call send_message_to_doctor yet.';
    $lines[] = 'b) Wait for user to provide the message content in their next reply.';
    $lines[] = 'c) After user provides the content, call send_message_to_doctor with the content. Auto-detect the appropriate department based on the message content.';
    $lines[] = 'd) After the tool returns, a dialog card will appear for the user to optionally attach images and DICOM/ZIP files before final submission.';
    $lines[] = '';
    $lines[] = '## AFTER TOOL EXECUTION';
    $lines[] = 'Summarize what was recorded and provide any relevant health guidance.';
    $lines[] = '';
    foreach ($skillCatalog as $skill) {
        $lines[] = '[' . ($skill['module'] ?? 'unknown') . ']';
        $lines[] = '- logic: ' . ($skill['logic'] ?? '');
        $lines[] = '- page_flow: ' . ($skill['page_flow'] ?? '');
        foreach (($skill['tools'] ?? []) as $tool) {
            $required = $tool['parameters']['required'] ?? [];
            $requiredText = empty($required) ? 'none' : implode(', ', $required);
            $api = $tool['api'] ?? 'direct_db';
            $lines[] = '- tool: ' . $tool['name'] . ' | api: ' . $api . ' | required: ' . $requiredText . ' | desc: ' . $tool['description'];
        }
        $lines[] = '';
    }
    return implode("\n", $lines);
}

function normalizeIntentText($text) {
    $text = trim((string)$text);
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_strtolower')) {
        $text = mb_strtolower($text, 'UTF-8');
    } else {
        $text = strtolower($text);
    }
    $text = preg_replace('/\s+/u', '', $text);
    return is_string($text) ? $text : '';
}

function strposUtf8($haystack, $needle) {
    if ($haystack === '' || $needle === '') {
        return false;
    }
    if (function_exists('mb_strpos')) {
        return mb_strpos($haystack, $needle, 0, 'UTF-8');
    }
    return strpos($haystack, $needle);
}

function keywordScore($text, $keywords) {
    if (!is_array($keywords) || $text === '') {
        return 0;
    }
    $score = 0;
    foreach ($keywords as $kw) {
        $kwText = normalizeIntentText($kw);
        if ($kwText === '') {
            continue;
        }
        if (strposUtf8($text, $kwText) !== false) {
            $score++;
        }
    }
    return $score;
}

function containsAnyKeyword($text, $keywords) {
    return keywordScore($text, $keywords) > 0;
}

/**
 * Check if the user message contains enough specific information
 * to warrant passing tools to the model in Round 1.
 * Vague expressions should NOT trigger tool calls.
 */
function isIntentClearForToolCall($userMessage, $skillCatalog) {
    $text = normalizeIntentText($userMessage);
    if ($text === '') return false;

    // 消息太短（<6字）且不含数字，很可能是模糊表达
    if (mb_strlen($text) < 6 && !preg_match('/\d/', $text)) {
        return false;
    }

    // 模糊表达黑名单：这些表达虽然可能有意图，但信息不足，不应直接调工具
    $vaguePatterns = [
        '我遇到问题了', '我遇到问题', '我有个问题', '我有个情况',
        '不舒服', '好难受', '好疼', '很痛', '疼死了', '疼死了',
        '我想要', '我想', '我需要', '帮我',
        '出事了', '出血了', '肿了', '肿起来了',
        '不知道怎么办', '怎么办', '怎么办啊',
        '帮我看一下', '帮我看下', '帮我看看',
        '我好害怕', '好紧张', '好担心', '好焦虑',
        '最近', '这几天', '今天感觉',
        // 留言/咨询相关的模糊表达——仅有动作意愿但无具体内容
        '我想留言', '我要留言', '想留言', '要留言',
        '我想咨询', '我要咨询', '想咨询', '要咨询',
        '问医生', '问问医生', '找医生', '联系医生',
        '想问一下', '想咨询一下', '我想问', '我想问问',
        '和医生说', '跟医生说', '跟医生聊聊', '想和医生说',
    ];
    foreach ($vaguePatterns as $vp) {
        if (normalizeIntentText($vp) === $text) {
            return false;
        }
    }

    // 必须同时包含：动作词 + 具体信息
    // 动作词：明确的工具触发词（不含留言类，留言类单独处理）
    $strongActionWords = [
        '打了', '注射了', '输注了', '打了针', '扎了针',
        '记录注射', '记录一下注射', '记录活性', '补录',
        '上传', '传图片', '传照片', '传报告',
        '靶关节', '反复出血', '经常出血',
        '手术', '登记手术', '做了手术', '要做手术',
        '不良反应', '不良事件', '过敏',
        'dicom', 'zip',
        '马塔西单抗', '保护期', 'marstacimab',
    ];
    $hasStrongAction = false;
    foreach ($strongActionWords as $sw) {
        if (strposUtf8($text, normalizeIntentText($sw)) !== false) {
            $hasStrongAction = true;
            break;
        }
    }

    // 留言类动作词：需要更严格的条件才能触发
    // 只有"留言给医生XXX内容"这种包含具体内容指向的才算明确
    $messagingActionWords = [
        '留言给', '发给医生', '告诉医生', '咨询医生',
        '留言说', '发消息说', '给医生留言', '给医生发',
    ];
    $hasMessagingAction = false;
    foreach ($messagingActionWords as $mw) {
        if (strposUtf8($text, normalizeIntentText($mw)) !== false) {
            $hasMessagingAction = true;
            break;
        }
    }

    // 包含具体剂量数字（如"1000单位"、"2000IU"）
    $hasDosage = preg_match('/(\d+)\s*(iu|单位|iu)/u', $text);

    // 包含马塔西单抗规格（如"150mg"、"300mg"）
    $hasMarstacimabSpec = preg_match('/(150|300)\s*mg/u', $text);

    // 包含具体部位（如"左膝"、"右踝"）
    $hasBodyPart = preg_match('/(左|右|双侧)?(膝|踝|肘|肩|腕|髋|髂腰肌|大腿|小腿|头部|颅内)/u', $text);

    // 检查留言内容是否有实质信息（排除纯动作意愿）
    // 例如："我左膝盖经常出血想咨询医生怎么办" 包含具体症状 → 明确
    // 例如："我想咨询一下医生" 只有动作意愿 → 不明确
    $hasSymptomOrDetail = (
        $hasDosage ||
        $hasBodyPart ||
        $hasMarstacimabSpec ||
        preg_match('/(出血|疼痛|肿胀|淤青|关节|部位|情况|症状|治疗|用药|剂量|复查|术后|术前|康复)/u', $text)
    );

    // 同时包含动作词和具体信息 → 意图明确
    if ($hasStrongAction && ($hasDosage || $hasBodyPart || $hasMarstacimabSpec || mb_strlen($text) >= 15)) {
        return true;
    }

    // 只有动作词但消息足够详细（≥20字），也允许
    // （注射类等操作通常在15字内就能表达清楚，但纯文字描述需更长）
    if ($hasStrongAction && mb_strlen($text) >= 20) {
        return true;
    }

    // 留言类：必须同时有动作词 + 具体症状/内容，否则不应触发
    // 这是防止过早触发留言工具的关键逻辑
    if ($hasMessagingAction && $hasSymptomOrDetail && mb_strlen($text) >= 15) {
        return true;
    }

    // 仅提到"留言"/"咨询"等泛化词（不在 $messagingActionWords 中）：
    // 必须同时满足 有具体症状描述 + 消息较长，才视为有明确留言意图
    $genericMsgWords = ['留言', '咨询', '问问', '问一下'];
    $hasGenericMsg = false;
    foreach ($genericMsgWords as $gw) {
        if (strposUtf8($text, normalizeIntentText($gw)) !== false) {
            $hasGenericMsg = true;
            break;
        }
    }
    if ($hasGenericMsg && $hasSymptomOrDetail && mb_strlen($text) >= 20) {
        return true;
    }

    // 包含剂量（说明用户在描述具体注射）
    if ($hasDosage && mb_strlen($text) >= 8) {
        return true;
    }

    // 包含马塔西单抗规格（说明用户在描述具体马塔西单抗注射）
    if ($hasMarstacimabSpec && mb_strlen($text) >= 6) {
        return true;
    }

    return false;
}

function routeToolByIntent($userMessage, $skillCatalog) {
    $text = normalizeIntentText($userMessage);
    if ($text === '') {
        return ['matched' => false];
    }

    $globalActionWords = [
        '记录', '新增', '添加', '创建', '发送', '提交', '上报', '查询', '查看', '列表', '历史',
        '删除', '删掉', '移除', '撤回', '撤销', '修改', '更新', '编辑',
        'list', 'show', 'add', 'create', 'send', 'submit', 'report', 'delete', 'remove', 'update', 'edit', 'retract'
    ];

    // 留言类工具需要更高的分数阈值，因为过早触发代价更大
    $messagingToolNames = ['send_message_to_doctor'];
    $messagingMinScore = 25; // 默认最低分是 11 (moduleScore=1, verbScore=1 → 1*10+1=11)，留言类要求25

    $best = null;
    foreach ($skillCatalog as $skill) {
        $moduleScore = keywordScore($text, $skill['route_keywords'] ?? []);
        if ($moduleScore <= 0) {
            continue;
        }

        foreach (($skill['tools'] ?? []) as $tool) {
            $verbScore = keywordScore($text, $tool['route_verbs'] ?? []);
            if ($verbScore <= 0) {
                continue;
            }

            $score = ($moduleScore * 10) + $verbScore;
            $toolName = $tool['name'] ?? '';

            // 留言类工具：分数不够则跳过，让模型通过对话多轮确认
            if (in_array($toolName, $messagingToolNames) && $score < $messagingMinScore) {
                continue;
            }

            if ($best === null || $score > $best['score']) {
                $best = [
                    'score' => $score,
                    'module_key' => $skill['module_key'] ?? '',
                    'module' => $skill['module'] ?? '',
                    'tool_name' => $toolName,
                    'reason' => 'module_keyword+verb_keyword'
                ];
            }
        }

        if (!empty($skill['default_tool']) && containsAnyKeyword($text, $globalActionWords)) {
            $score = $moduleScore * 10;
            if ($best === null || $score > $best['score']) {
                $best = [
                    'score' => $score,
                    'module_key' => $skill['module_key'] ?? '',
                    'module' => $skill['module'] ?? '',
                    'tool_name' => $skill['default_tool'],
                    'reason' => 'module_keyword+default_tool'
                ];
            }
        }
    }

    if ($best === null || empty($best['tool_name'])) {
        return ['matched' => false];
    }

    $best['matched'] = true;
    return $best;
}

function filterToolsByName($tools, $names) {
    $nameSet = [];
    foreach ((array)$names as $n) {
        if (is_string($n) && $n !== '') {
            $nameSet[$n] = true;
        }
    }
    if (empty($nameSet)) {
        return [];
    }

    $filtered = [];
    foreach ((array)$tools as $tool) {
        $name = (string)($tool['function']['name'] ?? '');
        if (isset($nameSet[$name])) {
            $filtered[] = $tool;
        }
    }
    return $filtered;
}

/**
 * Filter out tool calls that are missing critical parameters.
 * This is a safety net — the AI prompt should already prevent this,
 * but we add a server-side check to avoid invalid database writes.
 */
function filterIncompleteToolCalls($toolCalls, $userMessage) {
    $criticalParams = [
        'add_injection_record' => ['dosage'],
        'record_activity_measurement' => ['dosage'],
        'send_message_to_doctor' => ['content'],
        'report_adverse_event' => ['content'],
        'add_pseudotumor_record' => ['location'],
        'update_marstacimab_record' => ['record_id'],
        'delete_marstacimab_record' => ['record_id'],
    ];
    // For these tools, dosage can be in multiple arg keys
    $dosageKeys = ['dosage', 'dose', 'injection_dosage', 'amount'];

    $filtered = [];
    foreach ($toolCalls as $call) {
        $fnName = (string)($call['function']['name'] ?? '');
        if (!isset($criticalParams[$fnName])) {
            $filtered[] = $call;
            continue;
        }

        $argsJson = (string)($call['function']['arguments'] ?? '{}');
        $args = json_decode($argsJson, true);
        if (!is_array($args)) {
            $args = [];
        }

        $missing = false;
        foreach ($criticalParams[$fnName] as $param) {
            if ($param === 'dosage') {
                $hasDosage = false;
                foreach ($dosageKeys as $dk) {
                    $v = floatval($args[$dk] ?? 0);
                    if ($v > 0) {
                        $hasDosage = true;
                        break;
                    }
                }
                // Also check user message for dosage info
                if (!$hasDosage) {
                    if (preg_match('/(\d+)\s*(IU|iu|单位|iu)/u', $userMessage, $m)) {
                        $hasDosage = floatval($m[1]) > 0;
                    }
                }
                if (!$hasDosage) {
                    $missing = true;
                    error_log("tool_call_filter: $fnName missing dosage, user said: " . maskPII(mb_substr($userMessage, 0, 100)));
                }
            } else {
                $val = trim((string)($args[$param] ?? ''));
                if ($val === '' && !isset($args[$param])) {
                    $missing = true;
                    error_log("tool_call_filter: $fnName missing $param, user said: " . maskPII(mb_substr($userMessage, 0, 100)));
                }
            }
        }

        if (!$missing) {
            $filtered[] = $call;
        }
    }
    return $filtered;
}

function retryWithForcedToolRoute($messages, $allTools, $routeDecision) {
    if (empty($routeDecision['matched'])) {
        return ['success' => false, 'message' => 'route not matched'];
    }

    $toolName = (string)($routeDecision['tool_name'] ?? '');
    if ($toolName === '') {
        return ['success' => false, 'message' => 'empty route tool'];
    }

    $forcedTools = filterToolsByName($allTools, [$toolName]);
    if (empty($forcedTools)) {
        return ['success' => false, 'message' => 'forced tool not found in tool list'];
    }

    $requiredParams = getToolRequiredParams($forcedTools[0]);

    $forcedMessages = $messages;
    $forcedMessages[] = [
        'role' => 'system',
        'content' => 'AUTO_ROUTE detected intent for tool "' . $toolName . '" in module "' . ($routeDecision['module_key'] ?? '') . '".'
            . "\n\n"
            . 'CRITICAL: Before calling this tool, check if ALL required parameters are available from the conversation. Required parameters: ' . ($requiredParams ?: 'none')
            . "\n\n"
            . '- If ALL required parameters are present in the conversation, call the tool now.'
            . "\n"
            . '- If ANY required parameter is missing, DO NOT call the tool. Instead, reply with a friendly message asking the user to provide the missing information. Ask ALL missing items in ONE natural message.'
            . "\n"
            . '- NEVER fabricate or guess values for required parameters. If the user did not mention it, ask them.'
    ];

    // 关键字路由已确定意图。
    // 关键：使用 'auto' 而非强制 tool_choice，让模型自行判断参数是否足够。
    // 强制 tool_choice 会导致模型在参数不足时仍生成残缺的工具调用（filterIncompleteToolCalls 过滤后无输出）。
    // 使用 'auto' + 单工具让模型可选择：参数齐全→调工具 / 参数不足→回复文本询问缺失信息。
    return callGLM($forcedMessages, $forcedTools, [
        'tool_choice' => 'auto',
        'temperature' => 0.2,
        'max_tokens' => 2048
    ]);
}

function getToolRequiredParams($toolDef) {
    if (!is_array($toolDef)) return '';
    $params = $toolDef['function']['parameters'] ?? [];
    $required = $params['required'] ?? [];
    if (empty($required)) return 'none';
    return implode(', ', $required);
}

/**
 * Streaming call to DeepSeek API. Each reasoning/content delta is forwarded
 * to the client in real-time via the provided callbacks.
 */
function callGLMStream($messages, $tools = [], $options = [], $callbacks = []) {
    $apiBase = function_exists('getDeepSeekApiBase')
        ? rtrim(getDeepSeekApiBase(), '/')
        : 'https://api.deepseek.com/v1';
    $apiUrl = $apiBase . '/chat/completions';
    $apiKey = function_exists('getDeepSeekApiKey')
        ? getDeepSeekApiKey()
        : (getenv('DEEPSEEK_API_KEY') ?: '');
    if (trim($apiKey) === '') {
        return ['success' => false, 'message' => 'DeepSeek API Key 未配置，请在 .env 中设置 DEEPSEEK_API_KEY'];
    }
    $model = function_exists('getDeepSeekModel')
        ? getDeepSeekModel()
        : 'deepseek-chat';

    $temperature = isset($options['temperature']) ? floatval($options['temperature']) : 0.3;
    $maxTokens = isset($options['max_tokens']) ? intval($options['max_tokens']) : 4096;
    if ($maxTokens <= 0) $maxTokens = 4096;

    $body = [
        'model' => $model,
        'messages' => $messages,
        'temperature' => $temperature,
        'max_tokens' => $maxTokens,
        'stream' => true,
        'stream_options' => ['include_usage' => true]
    ];
    if (function_exists('withDeepSeekReasoningOptions')) {
        $body = withDeepSeekReasoningOptions($body, $options);
    }

    if (!empty($tools)) {
        $body['tools'] = $tools;
        if (isset($options['tool_choice'])) {
            $body['tool_choice'] = $options['tool_choice'];
        } else {
            $body['tool_choice'] = 'auto';
        }
    }

    $payload = json_encode($body, JSON_UNESCAPED_UNICODE);

    // Accumulators
    $accContent = '';
    $accReasoning = '';
    $accToolCalls = [];
    $usage = [];
    $sseBuffer = '';
    $rawResponse = '';

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
            'Accept: text/event-stream'
        ],
        CURLOPT_TIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HEADER => false,
        CURLOPT_WRITEFUNCTION => function($ch, $chunkData) use (
            &$sseBuffer, &$accContent, &$accReasoning, &$accToolCalls, &$usage, &$rawResponse, $callbacks
        ) {
            $rawResponse .= $chunkData;
            $sseBuffer .= $chunkData;

            while (($nlPos = strpos($sseBuffer, "\n")) !== false) {
                $line = substr($sseBuffer, 0, $nlPos);
                $sseBuffer = substr($sseBuffer, $nlPos + 1);
                $line = rtrim($line, "\r");

                if ($line === '' || $line === 'data: [DONE]') continue;
                if (strpos($line, 'data: ') !== 0) continue;

                $jsonStr = substr($line, 6);
                $parsed = json_decode($jsonStr, true);
                if (!is_array($parsed)) continue;

                if (isset($parsed['usage']) && is_array($parsed['usage'])) {
                    $usage = $parsed['usage'];
                }

                $choice = $parsed['choices'][0] ?? null;
                if (!is_array($choice)) continue;

                $delta = $choice['delta'] ?? null;
                if (is_array($delta)) {
                    // 格式1: delta.reasoning_content（顶层字段）
                    if (isset($delta['reasoning_content']) && is_string($delta['reasoning_content']) && $delta['reasoning_content'] !== '') {
                        $accReasoning .= $delta['reasoning_content'];
                        if (isset($callbacks['reasoning']) && is_callable($callbacks['reasoning'])) {
                            $callbacks['reasoning']($delta['reasoning_content']);
                        }
                    }
                    // 格式2: delta.content 是数组时，按 type 分别提取 reasoning 和 text
                    if (isset($delta['content']) && is_array($delta['content'])) {
                        // 先收集 reasoning 片段和 text 片段，确保 reasoning 全部先于 text 发出
                        $reasoningParts = [];
                        $textParts = [];
                        foreach ($delta['content'] as $part) {
                            if (!is_array($part)) continue;
                            $pType = (string)($part['type'] ?? '');
                            if ($pType === 'reasoning' || $pType === 'thinking') {
                                $t = $part['reasoning_content'] ?? $part['text'] ?? $part['thinking'] ?? '';
                                if ($t !== '') $reasoningParts[] = $t;
                            } elseif ($pType === 'text') {
                                $t = $part['text'] ?? '';
                                if ($t !== '') $textParts[] = $t;
                            }
                        }
                        // 先发出所有 reasoning
                        foreach ($reasoningParts as $rp) {
                            $accReasoning .= $rp;
                            if (isset($callbacks['reasoning']) && is_callable($callbacks['reasoning'])) {
                                $callbacks['reasoning']($rp);
                            }
                        }
                        // 再发出所有 text
                        foreach ($textParts as $tp) {
                            $accContent .= $tp;
                            if (isset($callbacks['content']) && is_callable($callbacks['content'])) {
                                $callbacks['content']($tp);
                            }
                        }
                    }
                    // 格式3: delta.content 是字符串（标准格式）
                    elseif (isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
                        $accContent .= $delta['content'];
                        if (isset($callbacks['content']) && is_callable($callbacks['content'])) {
                            $callbacks['content']($delta['content']);
                        }
                    }
                    if (isset($delta['tool_calls']) && is_array($delta['tool_calls'])) {
                        foreach ($delta['tool_calls'] as $tc) {
                            $idx = intval($tc['index'] ?? 0);
                            if (!isset($accToolCalls[$idx])) {
                                $accToolCalls[$idx] = [
                                    'id' => $tc['id'] ?? '',
                                    'type' => 'function',
                                    'function' => ['name' => $tc['function']['name'] ?? '', 'arguments' => '']
                                ];
                            }
                            if (isset($tc['id'])) $accToolCalls[$idx]['id'] = $tc['id'];
                            if (isset($tc['function']['name'])) $accToolCalls[$idx]['function']['name'] = $tc['function']['name'];
                            if (isset($tc['function']['arguments'])) $accToolCalls[$idx]['function']['arguments'] .= $tc['function']['arguments'];
                        }
                    }
                }
            }
            return strlen($chunkData);
        }
    ]);
    if (function_exists('applyCurlCaInfo')) {
        applyCurlCaInfo($ch);
    }

    curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        error_log('DeepSeek stream error: ' . $err);
        return ['success' => false, 'message' => 'AI upstream connection failed'];
    }
    if ($httpCode !== 200) {
        error_log('DeepSeek stream HTTP ' . $httpCode . '; raw=' . substr($rawResponse, 0, 500));
        return ['success' => false, 'message' => 'AI upstream HTTP ' . $httpCode];
    }

    // Debug: log if tools were sent but no tool_calls received in stream
    if (!empty($tools) && empty($accToolCalls)) {
        error_log('DeepSeek stream: tools sent but no tool_calls in stream response; tools_count=' . count($tools) . '; accContent_len=' . strlen($accContent));
    }

    $toolCalls = array_values($accToolCalls);
    return [
        'success' => true,
        'assistant_message' => [
            'role' => 'assistant',
            'content' => $accContent !== '' ? $accContent : null,
            'tool_calls' => empty($toolCalls) ? [] : $toolCalls
        ],
        'reasoning_content' => $accReasoning,
        'assistant_text' => $accContent,
        'tool_calls' => $toolCalls,
        'usage' => $usage,
    ];
}

function callGLM($messages, $tools = [], $options = []) {
    $apiBase = function_exists('getDeepSeekApiBase')
        ? rtrim(getDeepSeekApiBase(), '/')
        : 'https://api.deepseek.com/v1';
    $apiUrl = $apiBase . '/chat/completions';
    $apiKey = function_exists('getDeepSeekApiKey')
        ? getDeepSeekApiKey()
        : (getenv('DEEPSEEK_API_KEY') ?: '');
    if (trim($apiKey) === '') {
        return ['success' => false, 'message' => 'DeepSeek API Key 未配置，请在 .env 中设置 DEEPSEEK_API_KEY'];
    }
    $model = function_exists('getDeepSeekModel')
        ? getDeepSeekModel()
        : 'deepseek-chat';

    $temperature = isset($options['temperature']) ? floatval($options['temperature']) : 0.3;
    $maxTokens = isset($options['max_tokens']) ? intval($options['max_tokens']) : 4096;
    if ($maxTokens <= 0) {
        $maxTokens = 4096;
    }

    $body = [
        'model' => $model,
        'messages' => $messages,
        'temperature' => $temperature,
        'max_tokens' => $maxTokens,
        'stream' => false
    ];
    if (function_exists('withDeepSeekReasoningOptions')) {
        $body = withDeepSeekReasoningOptions($body, $options);
    }

    if (!empty($tools)) {
        $body['tools'] = $tools;
        if (isset($options['tool_choice'])) {
            $body['tool_choice'] = $options['tool_choice'];
        } else {
            $body['tool_choice'] = 'auto';
        }
    }

    $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        error_log('DeepSeek non-stream json_encode failed: ' . json_last_error_msg());
        return ['success' => false, 'message' => 'AI request encoding failed'];
    }

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    if (function_exists('applyCurlCaInfo')) {
        applyCurlCaInfo($ch);
    }

    $resp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        error_log('DeepSeek non-stream cURL error: ' . $err);
        return ['success' => false, 'message' => 'AI upstream connection failed'];
    }

    $data = json_decode((string)$resp, true);
    if (!is_array($data) || $httpCode !== 200) {
        $msg = is_array($data) ? ($data['error']['message'] ?? ('HTTP ' . $httpCode)) : ('HTTP ' . $httpCode);
        error_log('DeepSeek non-stream API error: ' . $msg . '; raw=' . substr((string)$resp, 0, 500) . '; payload_len=' . strlen($payload));
        return ['success' => false, 'message' => 'AI upstream error: ' . $msg];
    }

    $assistant = $data['choices'][0]['message'] ?? null;
    if (!is_array($assistant)) {
        return ['success' => false, 'message' => 'Invalid AI response shape'];
    }

    // Debug: log tool call info from non-streaming response
    $nonStreamToolCalls = $assistant['tool_calls'] ?? [];
    if (!empty($tools) && empty($nonStreamToolCalls)) {
        error_log('DeepSeek non-stream: tools sent but no tool_calls returned; tools_count=' . count($tools)
            . '; has_content=' . (isset($assistant['content']) ? 'yes' : 'no')
            . '; raw=' . substr((string)$resp, 0, 500));
    }

    // 提取思维链内容（兼容多种返回格式）
    $reasoningContent = '';

    // 格式1: message.reasoning_content（顶层字段）
    if (isset($assistant['reasoning_content']) && is_string($assistant['reasoning_content']) && trim($assistant['reasoning_content']) !== '') {
        $reasoningContent = $assistant['reasoning_content'];
    }

    // 格式2: content 为数组时，提取 type="reasoning" 的片段
    if ($reasoningContent === '' && is_array($assistant['content'])) {
        foreach ($assistant['content'] as $part) {
            if (!is_array($part)) continue;
            $partType = (string)($part['type'] ?? '');
            if ($partType === 'reasoning' || $partType === 'thinking') {
                $reasoningContent .= ($part['reasoning_content'] ?? $part['text'] ?? $part['thinking'] ?? '');
            }
        }
    }

    // 记录原始响应用于调试
    if (empty($reasoningContent)) {
        error_log('DeepSeek reasoning_content not found. content_type=' . gettype($assistant['content'] ?? null)
            . '; message_keys=' . implode(',', array_keys($assistant))
            . '; raw_message=' . substr(json_encode($assistant, JSON_UNESCAPED_UNICODE), 0, 300));
    }

    return [
        'success' => true,
        'assistant_message' => $assistant,
        'reasoning_content' => $reasoningContent,
        'usage' => is_array($data['usage'] ?? null) ? $data['usage'] : [],
    ];
}
function extractTextContent($content) {
    if (is_string($content)) {
        return $content;
    }
    if (!is_array($content)) {
        return '';
    }

    $text = '';
    foreach ($content as $part) {
        if (!is_array($part)) {
            continue;
        }
        if (($part['type'] ?? '') === 'text' && isset($part['text']) && is_string($part['text'])) {
            $text .= $part['text'];
        }
    }
    return $text;
}

function resolveToolHandler($skillCatalog, $toolName) {
    foreach ($skillCatalog as $skill) {
        foreach (($skill['tools'] ?? []) as $tool) {
            if (($tool['name'] ?? '') === $toolName) {
                return $tool['handler'] ?? '';
            }
        }
    }
    return '';
}

function buildPreviewToolResult($db, $patient, $name, $args, $userMessage, $skillCatalog = [], $uploadedImages = []) {
    // 不实际执行写入操作，仅预计算数据返回给 AI 和前端
    switch ($name) {
        case 'add_injection_record':
        case 'record_activity_measurement':
            $patientId = (string)($patient['id'] ?? '');
            $dosage = floatval($args['dosage'] ?? $args['dose'] ?? $args['injection_dosage'] ?? $args['amount'] ?? 0);
            $siteMap = [
                'regular_prophylaxis' => '规律性替代治疗',
                'post_bleeding_treatment' => '出血后治疗',
                'pre_surgery_prophylaxis' => '围手术期治疗'
            ];
            $siteRaw = trim((string)($args['injection_site'] ?? $args['site'] ?? $args['reason'] ?? ''));
            $injectionSite = $siteMap[$siteRaw] ?? ($siteRaw !== '' ? $siteRaw : '规律性替代治疗');
            $factorType = trim((string)($args['factor_type'] ?? ($args['factor'] ?? '')));
            if ($factorType === '') {
                $ht = strtoupper((string)($patient['hemophilia_type'] ?? 'A'));
                $factorType = ($ht === 'B') ? 'IX_RECOMB' : 'VIII_RECOMB';
            }
            $brandName = trim((string)($args['brand_name'] ?? ''));
            $bleedingSite = trim((string)($args['bleeding_site'] ?? ''));
            $bleedingSideRaw = trim((string)($args['bleeding_side'] ?? ''));
            $bleedingSideMap = ['left' => '左', 'right' => '右'];
            $bleedingSide = $bleedingSideMap[$bleedingSideRaw] ?? $bleedingSideRaw;

            // 预计算活性（与 toolAddInjectionRecord 相同逻辑，但不写库）
            $injectionTimeArg = trim((string)($args['injection_time'] ?? ''));
            $injectionTime = resolveInjectionTime($injectionTimeArg, $userMessage);
            if ($injectionTime === null) {
                return ['success' => false, 'message' => '注射时间无法解析，请重新确认具体日期和时间'];
            }
            $postAlias = extractActivityValueFromArgs($args);
            $post = $postAlias !== null ? floatval($postAlias) : null;
            if ($post === null || $post <= 0) {
                $weight = max(1.0, floatval($patient['weight'] ?? 60));
                $recoveryRate = floatval($patient['recovery_rate'] ?? 2.0);
                if ($recoveryRate > 10) $recoveryRate = $recoveryRate / 100.0;
                if ($recoveryRate <= 0) {
                    $ht = strtoupper((string)($patient['hemophilia_type'] ?? 'A'));
                    $recoveryRate = ($ht === 'B') ? 1.0 : 2.0;
                }
                $baseline = floatval($patient['baseline_activity'] ?? 0);
                $residualActivity = $baseline;
                $halfLife = floatval($patient['half_life'] ?? 0);
                if ($halfLife > 0) {
                    try {
                        $prevStmt = $db->prepare(
                            'SELECT injection_time, post_injection_activity FROM injection_records WHERE patient_id = ? AND injection_time < ? ORDER BY injection_time DESC LIMIT 1'
                        );
                        $prevStmt->execute([$patientId, $injectionTime]);
                        $prev = $prevStmt->fetch(PDO::FETCH_ASSOC);
                        if (is_array($prev) && !empty($prev['injection_time']) && isset($prev['post_injection_activity'])) {
                            $lastAct = floatval($prev['post_injection_activity']);
                            $lastTs = strtotime((string)$prev['injection_time']);
                            $curTs = strtotime((string)$injectionTime);
                            if ($lastTs && $curTs) {
                                $hoursDiff = max(0.0, ($curTs - $lastTs) / 3600);
                                $decay = pow(2, $hoursDiff / $halfLife);
                                $residualActivity = $baseline + max(0.0, $lastAct - $baseline) / $decay;
                            }
                        }
                    } catch (Throwable $e) {
                        $residualActivity = $baseline;
                    }
                }
                $incremental = ($dosage / $weight) * $recoveryRate;
                $post = min(200, round($residualActivity + $incremental, 1));
            }

            return [
                'success' => true,
                'message' => '已为您预填注射表单，请确认后提交',
                'data' => [
                    'preview' => true,
                    'dosage' => $dosage,
                    'injection_site' => $injectionSite,
                    'factor_type' => $factorType,
                    'brand_name' => $brandName,
                    'bleeding_site' => $bleedingSite ?: null,
                    'bleeding_side' => $bleedingSide ?: null,
                    'post_injection_activity' => $post,
                    'injection_time' => $injectionTime
                ]
            ];
        case 'send_message_to_doctor':
            $content = trim((string)($args['content'] ?? ''));
            if ($content === '') {
                $content = trim((string)$userMessage);
            }
            $department = trim((string)($args['department'] ?? ''));
            if ($department === '') {
                $department = '血液内科';
            }

            // 如果前端已上传了图片，合并到 args 中直接写库
            if (!empty($uploadedImages)) {
                $existingImages = $args['images'] ?? [];
                if (!is_array($existingImages)) $existingImages = [];
                $args['images'] = array_values(array_unique(array_merge($existingImages, $uploadedImages)));
            }

            // 检测患者是否需要上传更多文件（且前端未提供图片）
            // 只有当用户明确提到需要上传文件/影像但前端没有附带图片时，才跳转到留言页
            if (empty($uploadedImages) && userWantsFileUpload($userMessage)) {
                return [
                    'success' => true,
                    'message' => '请在下方上传图片或文件，医生将一并查看',
                    'data' => [
                        'preview' => true,
                        'needs_file_upload' => true,
                        'upload_type' => 'message_image',
                        'department' => $department,
                        'content' => $content
                    ]
                ];
            }

            // 有图片或纯文本留言：直接调用写库函数
            $result = toolSendMessageToDoctor($db, $patient, $args, $userMessage);
            if (isset($result['data']) && is_array($result['data'])) {
                $result['data']['preview'] = true;
                $result['data']['needs_file_upload'] = false;
                // 将图片信息传递给前端用于展示
                if (!empty($args['images'])) {
                    $result['data']['images'] = $args['images'];
                }
            }
            return $result;
        case 'create_surgery_record':
            // 检测用户是否想上传手术记录图片（通过OCR自动提取信息）
            if (userWantsFileUpload($userMessage)) {
                return [
                    'success' => true,
                    'message' => '请上传手术记录图片，AI将自动识别并填写信息',
                    'data' => [
                        'preview' => true,
                        'needs_file_upload' => true,
                        'upload_type' => 'surgery_record'
                    ]
                ];
            }
            $surgeryName = trim((string)($args['surgery_name'] ?? ''));
            $hospitalName = trim((string)($args['hospital_name'] ?? ''));
            $surgeryDate = trim((string)($args['surgery_date'] ?? ''));
            $surgeonName = trim((string)($args['surgeon_name'] ?? ''));
            return [
                'success' => true,
                'message' => '已为您预填手术登记表单',
                'data' => ['preview' => true, 'surgery_name' => $surgeryName, 'hospital_name' => $hospitalName, 'surgery_date' => $surgeryDate, 'surgeon_name' => $surgeonName]
            ];
        case 'upload_image_to_doctor':
            $department = trim((string)($args['department'] ?? ''));
            if ($department === '') {
                $department = '血液内科';
            }
            $content = trim((string)($args['content'] ?? ''));
            if ($content === '') {
                $content = trim((string)$userMessage);
            }
            return [
                'success' => true,
                'message' => '请在下方上传图片或文件，医生将一并查看',
                'data' => [
                    'preview' => true,
                    'needs_file_upload' => true,
                    'upload_type' => 'message_image',
                    'department' => $department,
                    'content' => $content
                ]
            ];
        case 'add_target_joint':
            $siteName = trim((string)($args['site_name'] ?? ''));
            $isPseudotumor = !empty($args['is_pseudotumor']);
            return [
                'success' => true,
                'message' => '已为您预填靶关节记录表单',
                'data' => ['preview' => true, 'site_name' => $siteName, 'is_pseudotumor' => $isPseudotumor]
            ];
        case 'add_pseudotumor_record':
            $location = trim((string)($args['location'] ?? ($args['site_name'] ?? '')));
            if ($location === '') {
                return ['success' => false, 'message' => 'location is required'];
            }
            return [
                'success' => true,
                'message' => '已为您预填假瘤记录表单，请确认后提交',
                'data' => [
                    'preview' => true,
                    'site_name' => $location,
                    'is_pseudotumor' => true,
                    'notes' => trim((string)($args['notes'] ?? ''))
                ]
            ];
        case 'report_adverse_event':
            $content = trim((string)($args['content'] ?? ''));
            $severity = trim((string)($args['severity'] ?? 'medium'));
            return [
                'success' => true,
                'message' => '已为您预填不良事件报告表单',
                'data' => ['preview' => true, 'content' => $content, 'severity' => $severity]
            ];
        case 'add_marstacimab_record':
            $patientId = (string)($patient['id'] ?? '');
            $specMg = intval($args['drug_spec_mg'] ?? 150);
            if ($specMg !== 150 && $specMg !== 300) $specMg = 150;
            $injTimeArg = trim((string)($args['injection_time'] ?? ''));
            $injectionTime = resolveInjectionTime($injTimeArg, $userMessage);
            if ($injectionTime === null) {
                return ['success' => false, 'message' => '注射时间无法解析，请重新确认具体日期和时间'];
            }
            try {
                $injectionTime = marstacimabNormalizeInjectionTime($injectionTime);
            } catch (InvalidArgumentException $e) {
                return ['success' => false, 'message' => $e->getMessage()];
            }
            // Check if there's an active protection period
            $warningInfo = null;
            try {
                $identifiers = marstacimabPatientIdentifiers($db, $patientId);
                $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
                $stmt = $db->prepare("SELECT id, drug_spec_mg, injection_time FROM marstacimab_records WHERE patient_id IN ({$placeholders}) ORDER BY injection_time DESC LIMIT 1");
                $stmt->execute($identifiers);
                $lastRec = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($lastRec) {
                    $lastTs = strtotime($lastRec['injection_time']);
                    if ($lastTs !== false) {
                        $protection = marstacimabProtectionState($lastRec['injection_time']);
                        $remainH = $protection['remaining_hours'];
                        if ($protection['is_protected']) {
                            $warningInfo = [
                                'has_active_protection' => true,
                                'last_injection_time' => $lastRec['injection_time'],
                                'remaining_hours' => round($remainH, 1),
                                'last_drug_spec_mg' => intval($lastRec['drug_spec_mg'])
                            ];
                        }
                    }
                }
            } catch (Throwable $e) {}
            // 不直接写库，返回预览数据让前端确认后提交（与注射记录流程一致）
            return [
                'success' => true,
                'message' => '已为您预填马塔西单抗注射表单，请确认后提交',
                'data' => [
                    'preview' => true,
                    'drug_spec_mg' => $specMg,
                    'injection_time' => $injectionTime,
                    'protection_period_hours' => 168,
                    'warning' => $warningInfo
                ]
            ];
        case 'list_marstacimab_records':
            $patientId = (string)($patient['id'] ?? '');
            return toolListMarstacimabRecords($db, $patientId, $args);
        case 'update_marstacimab_record':
            $patientId = (string)($patient['id'] ?? '');
            return toolUpdateMarstacimabRecord($db, $patientId, $args);
        case 'delete_marstacimab_record':
            $patientId = (string)($patient['id'] ?? '');
            return toolDeleteMarstacimabRecord($db, $patientId, $args);
        case 'get_marstacimab_status':
            $patientId = (string)($patient['id'] ?? '');
            return toolGetMarstacimabStatus($db, $patientId);
        default:
            return ['success' => true, 'message' => '表单预填就绪', 'data' => ['preview' => true]];
    }
}

function executeTool($db, $patient, $name, $args, $userMessage, $skillCatalog = []) {
    $handler = resolveToolHandler($skillCatalog, $name);
    if ($handler && function_exists($handler)) {
        return call_user_func($handler, $db, $patient, $args, $userMessage);
    }
    return ['success' => false, 'message' => 'Unknown tool: ' . $name];
}

function normalizeLimit($value, $default = 20, $max = 100) {
    $n = intval($value);
    if ($n <= 0) $n = $default;
    if ($n > $max) $n = $max;
    return $n;
}

/**
 * Detect if the user's message indicates they want to attach/upload files (images, ZIP, reports).
 * Used to decide whether to submit message directly or redirect to the form page.
 */
function userWantsFileUpload($userMessage) {
    $text = normalizeIntentText($userMessage);
    if ($text === '') return false;

    $fileKeywords = [
        '图片', '照片', '截图', '拍个照', '拍照片', '发图', '发照片',
        '检查报告', '化验单', '报告单', '检验报告', '影像报告',
        '文件', '附件', '上传', '传个', '传张', '发个',
        'zip', 'rar', 'dcm', 'dicom',
        'ct片', '核磁', 'x光', 'x线', '超声',
        '病历', '处方', '医嘱',
    ];

    foreach ($fileKeywords as $kw) {
        if (strposUtf8($text, normalizeIntentText($kw)) !== false) {
            return true;
        }
    }
    return false;
}

function skillHandleAddInjectionRecord($db, $patient, $args, $userMessage) {
    return toolAddInjectionRecord($db, $patient, $args, $userMessage);
}

function skillHandleRecordActivityMeasurement($db, $patient, $args, $userMessage) {
    // record_activity_measurement is now an alias for add_injection_record preview flow
    return buildPreviewToolResult($db, $patient, 'add_injection_record', $args, $userMessage, []);
}

function skillHandleListInjectionRecords($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolListInjectionRecords($db, $patientId, $args);
}

function skillHandleUpdateInjectionRecord($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolUpdateInjectionRecord($db, $patientId, $args);
}

function skillHandleDeleteInjectionRecord($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolDeleteInjectionRecord($db, $patientId, $args);
}

function skillHandleCreateSurgeryRecord($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolCreateSurgeryRecord($db, $patientId, $args);
}

function skillHandleListSurgeryRecords($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolListSurgeryRecords($db, $patientId, $args);
}

function skillHandleEditSurgeryRecord($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolEditSurgeryRecord($db, $patientId, $args);
}

function skillHandleDeleteSurgeryRecord($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolDeleteSurgeryRecord($db, $patientId, $args);
}

function skillHandleReportAdverseEvent($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolReportAdverseEvent($db, $patientId, $args, $userMessage);
}

function skillHandleSendMessageToDoctor($db, $patient, $args, $userMessage) {
    return toolSendMessageToDoctor($db, $patient, $args, $userMessage);
}

function skillHandleUploadImageToDoctor($db, $patient, $args, $userMessage) {
    // Use buildPreviewToolResult to show upload card in the chat
    return buildPreviewToolResult($db, $patient, 'upload_image_to_doctor', $args, $userMessage, [], []);
}

function skillHandleListPatientMessages($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolListPatientMessages($db, $patientId, $args);
}

function skillHandleRetractPatientMessage($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolRetractPatientMessage($db, $patientId, $args);
}

function skillHandleAddTargetJoint($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolAddTargetJoint($db, $patientId, $args);
}

function skillHandleAddPseudotumorRecord($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolAddPseudotumorRecord($db, $patientId, $args);
}

function skillHandleListTargetJointRecords($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolListTargetJointRecords($db, $patientId, $args);
}

function skillHandleDeleteTargetJointRecord($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolDeleteTargetJointRecord($db, $patientId, $args);
}

function toolListInjectionRecords($db, $patientId, $args) {
    $limit = normalizeLimit($args['limit'] ?? 20, 20, 100);
    $sql = "SELECT id, injection_time, injection_dosage, factor_type, post_injection_activity, injection_site, bleeding_site, bleeding_side, notes, created_at FROM injection_records WHERE patient_id = ? ORDER BY injection_time DESC LIMIT {$limit}";
    $stmt = $db->prepare($sql);
    $stmt->execute([$patientId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return ['success' => true, 'message' => 'Injection records loaded', 'data' => ['items' => $rows, 'count' => count($rows)]];
}

function toolUpdateInjectionRecord($db, $patientId, $args) {
    $recordId = intval($args['record_id'] ?? ($args['id'] ?? 0));
    if ($recordId <= 0) {
        return ['success' => false, 'message' => 'record_id is required'];
    }

    $check = $db->prepare("SELECT id FROM injection_records WHERE id = ? AND patient_id = ? LIMIT 1");
    $check->execute([$recordId, $patientId]);
    if (!$check->fetch(PDO::FETCH_ASSOC)) {
        return ['success' => false, 'message' => 'Injection record not found'];
    }

    $set = [];
    $params = [];

    $fieldMap = [
        'injection_time' => 'injection_time',
        'factor_type' => 'factor_type',
        'post_injection_activity' => 'post_injection_activity',
        'injection_site' => 'injection_site',
        'bleeding_site' => 'bleeding_site',
        'bleeding_side' => 'bleeding_side',
        'notes' => 'notes'
    ];

    if (array_key_exists('dosage', $args)) {
        $set[] = "injection_dosage = ?";
        $params[] = floatval($args['dosage']);
    } elseif (array_key_exists('injection_dosage', $args)) {
        $set[] = "injection_dosage = ?";
        $params[] = floatval($args['injection_dosage']);
    }

    foreach ($fieldMap as $argKey => $col) {
        if (!array_key_exists($argKey, $args)) continue;
        $val = $args[$argKey];
        if (is_string($val)) $val = trim($val);
        if ($val === null) $val = '';
        $set[] = "{$col} = ?";
        $params[] = $val;
    }

    if (array_key_exists('brand_name', $args)) {
        $brand = trim((string)$args['brand_name']);
        if ($brand !== '') {
            $set[] = "notes = ?";
            $params[] = $brand;
        }
    }

    if (empty($set)) {
        return ['success' => true, 'message' => 'No changes', 'data' => ['record_id' => $recordId, 'unchanged' => true]];
    }

    $sql = "UPDATE injection_records SET " . implode(', ', $set) . ", updated_at = NOW() WHERE id = ? AND patient_id = ?";
    $params[] = $recordId;
    $params[] = $patientId;
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    syncBleedingSourceAlert($db, $patientId, $recordId);
    rebuildBleedingDerivedState($db, $patientId);

    $fresh = $db->prepare("SELECT id, injection_time, injection_dosage, factor_type, post_injection_activity, injection_site, bleeding_site, bleeding_side, notes, created_at, updated_at FROM injection_records WHERE id = ? LIMIT 1");
    $fresh->execute([$recordId]);
    $row = $fresh->fetch(PDO::FETCH_ASSOC) ?: [];
    $row['unchanged'] = ($stmt->rowCount() === 0);

    return ['success' => true, 'message' => $row['unchanged'] ? 'No changes, record unchanged' : 'Injection record updated', 'data' => $row];
}

function toolDeleteInjectionRecord($db, $patientId, $args) {
    $recordId = intval($args['record_id'] ?? ($args['id'] ?? 0));
    if ($recordId <= 0) {
        return ['success' => false, 'message' => 'record_id is required'];
    }

    $check = $db->prepare("SELECT id FROM injection_records WHERE id = ? AND patient_id = ? LIMIT 1");
    $check->execute([$recordId, $patientId]);
    if (!$check->fetch(PDO::FETCH_ASSOC)) {
        return ['success' => false, 'message' => 'Injection record not found'];
    }

    try {
        $db->prepare("DELETE FROM risk_alerts WHERE source = 'auto_bleeding' AND source_record_id = ?")
            ->execute([$recordId]);
    } catch (Throwable $e) {
        error_log('AI delete injection risk alert cleanup failed: ' . $e->getMessage());
    }
    try {
        $db->prepare("DELETE FROM bleeding_event_reports WHERE injection_record_id = ?")
            ->execute([$recordId]);
    } catch (Throwable $e) {
        error_log('AI delete injection report cleanup failed: ' . $e->getMessage());
    }

    $stmt = $db->prepare("DELETE FROM injection_records WHERE id = ? AND patient_id = ?");
    $stmt->execute([$recordId, $patientId]);
    rebuildBleedingDerivedState($db, $patientId);
    return ['success' => true, 'message' => 'Injection record deleted', 'data' => ['record_id' => $recordId]];
}

function toolListSurgeryRecords($db, $patientId, $args) {
    $showAll = !isset($args['show_all']) ? true : !!$args['show_all'];
    $sql = "SELECT * FROM surgery_monitoring WHERE patient_id = ?";
    $params = [$patientId];
    if (!$showAll) {
        $sql .= " AND monitor_status='active' AND is_high_risk=1 AND high_risk_until IS NOT NULL AND high_risk_until > NOW()";
    }
    $sql .= " ORDER BY created_at DESC LIMIT 200";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $nowTs = time();
    foreach ($rows as &$r) {
        $st = strtotime($r['surgery_date'] ?? '');
        $days = $st ? (($nowTs - $st) / 86400) : 9999;
        $r['record_type'] = ($days <= 14 && $days >= -1) ? 'recent' : 'history';
    }

    return ['success' => true, 'message' => 'Surgery records loaded', 'data' => ['items' => $rows, 'count' => count($rows)]];
}

function toolEditSurgeryRecord($db, $patientId, $args) {
    $caseId = intval($args['surgery_case_id'] ?? ($args['id'] ?? 0));
    if ($caseId <= 0) {
        return ['success' => false, 'message' => 'surgery_case_id is required'];
    }

    $caseStmt = $db->prepare("SELECT * FROM surgery_monitoring WHERE id = ? AND patient_id = ? LIMIT 1");
    $caseStmt->execute([$caseId, $patientId]);
    $record = $caseStmt->fetch(PDO::FETCH_ASSOC);
    if (!$record) {
        return ['success' => false, 'message' => 'Surgery record not found'];
    }

    $editable = ['surgery_date','hospital_name','surgeon_name','surgery_name','post_op_feeling','pain_level','diagnosis','anesthesia_method','factor_type','factor_dosage','factor_replacement','surgery_findings','post_op_plan'];
    $set = [];
    $params = [];
    $updatedMap = [];
    foreach ($editable as $field) {
        if (!array_key_exists($field, $args)) continue;
        $val = $args[$field];
        if (is_string($val)) $val = trim($val);
        if ($val === null) $val = '';
        $updatedMap[$field] = $val;
        $set[] = "{$field} = ?";
        $params[] = $val;
    }

    if (empty($set)) {
        return ['success' => true, 'message' => 'No changes', 'data' => ['surgery_case_id' => $caseId, 'unchanged' => true]];
    }

    $effectiveDate = array_key_exists('surgery_date', $updatedMap) ? $updatedMap['surgery_date'] : ($record['surgery_date'] ?? '');
    $surgeryTs = strtotime((string)$effectiveDate);
    $newHighRiskUntil = null;
    $isRecentSurgery = null;
    $recordType = null;
    if ($surgeryTs) {
        $daysSince = (time() - $surgeryTs) / 86400;
        $isRecentSurgery = ($daysSince <= 14 && $daysSince >= -1);
        $recordType = $isRecentSurgery ? 'recent' : 'history';
        $newHighRiskUntil = $isRecentSurgery ? date('Y-m-d H:i:s', $surgeryTs + 14 * 86400) : null;
        $set[] = "high_risk_until = ?";
        $params[] = $newHighRiskUntil;
        $set[] = "is_high_risk = ?";
        $params[] = $isRecentSurgery ? 1 : 0;
        $set[] = "monitor_status = ?";
        $params[] = $isRecentSurgery ? 'active' : 'inactive';
    }

    $params[] = $caseId;
    $updateSql = "UPDATE surgery_monitoring SET " . implode(', ', $set) . " WHERE id = ?";
    $stmt = $db->prepare($updateSql);
    $stmt->execute($params);

    if (!is_null($recordType)) {
        try {
            $db->prepare("UPDATE surgery_monitoring SET record_type = ? WHERE id = ?")->execute([$recordType, $caseId]);
        } catch (Throwable $e) {}
    }

    $db->prepare("UPDATE risk_alerts SET status='closed', closed_at=NOW() WHERE risk_type='surgery_risk_monitor' AND source_record_id=? AND status='open'")
        ->execute([$caseId]);
    if ($isRecentSurgery) {
        $title = 'Surgery high-risk monitoring updated';
        $content = "Surgery info was updated and high-risk monitoring restarted until {$newHighRiskUntil}.";
        $db->prepare("INSERT INTO risk_alerts (patient_id,risk_type,risk_level,title,content,status,source,source_record_id) VALUES (?,'surgery_risk_monitor','high',?,?,'open','surgery',?)")
            ->execute([$patientId, $title, $content, $caseId]);
    }

    $freshStmt = $db->prepare("SELECT * FROM surgery_monitoring WHERE id = ? LIMIT 1");
    $freshStmt->execute([$caseId]);
    $fresh = $freshStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $fresh['record_type'] = $recordType ?: ((isset($fresh['high_risk_until']) && $fresh['high_risk_until']) ? 'recent' : 'history');
    $fresh['is_recent_surgery'] = $isRecentSurgery;
    $fresh['unchanged'] = ($stmt->rowCount() === 0);

    return ['success' => true, 'message' => $fresh['unchanged'] ? 'No changes, record unchanged' : 'Surgery record updated', 'data' => $fresh];
}

function toolDeleteSurgeryRecord($db, $patientId, $args) {
    $caseId = intval($args['surgery_case_id'] ?? ($args['id'] ?? 0));
    if ($caseId <= 0) {
        return ['success' => false, 'message' => 'surgery_case_id is required'];
    }

    $check = $db->prepare("SELECT id FROM surgery_monitoring WHERE id = ? AND patient_id = ? LIMIT 1");
    $check->execute([$caseId, $patientId]);
    if (!$check->fetch(PDO::FETCH_ASSOC)) {
        return ['success' => false, 'message' => 'Surgery record not found'];
    }

    $db->prepare("DELETE FROM risk_alerts WHERE risk_type='surgery_risk_monitor' AND source_record_id=?")->execute([$caseId]);
    $db->prepare("DELETE FROM adverse_event_reports WHERE surgery_monitoring_id=?")->execute([$caseId]);
    $db->prepare("DELETE FROM surgery_monitoring WHERE id=?")->execute([$caseId]);

    return ['success' => true, 'message' => 'Surgery record deleted', 'data' => ['surgery_case_id' => $caseId]];
}

function toolListPatientMessages($db, $patientId, $args) {
    ensurePatientMessagesTable($db);
    $status = strtolower(trim((string)($args['status'] ?? 'all')));
    $sql = "SELECT
                pm.id,
                pm.patient_id,
                pm.department,
                pm.content,
                pm.images,
                pm.status,
                pm.created_at,
                pm.updated_at,
                dr.reply_content AS reply_text,
                dr.created_at AS replied_at,
                d.name AS doctor_name
            FROM patient_messages pm
            LEFT JOIN doctor_replies dr ON pm.id = dr.message_id
            LEFT JOIN doctors d ON dr.doctor_id = d.id
            WHERE pm.patient_id = ?";
    $params = [$patientId];
    if ($status === 'replied') {
        $sql .= " AND dr.id IS NOT NULL";
    } elseif (in_array($status, ['pending', 'retracted'], true)) {
        $sql .= " AND pm.status = ?";
        $params[] = $status;
    }
    $sql .= " ORDER BY pm.id DESC LIMIT 50";
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $fallbackSql = "SELECT id, patient_id, department, content, images, status, created_at, updated_at, NULL AS reply_text, NULL AS replied_at, NULL AS doctor_name FROM patient_messages WHERE patient_id = ?";
        $fallbackParams = [$patientId];
        if (in_array($status, ['pending', 'retracted'], true)) {
            $fallbackSql .= " AND status = ?";
            $fallbackParams[] = $status;
        }
        $fallbackSql .= " ORDER BY id DESC LIMIT 50";
        $stmt = $db->prepare($fallbackSql);
        $stmt->execute($fallbackParams);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    foreach ($rows as &$row) {
        $images = [];
        if (!empty($row['images'])) {
            $parsed = json_decode((string)$row['images'], true);
            if (is_array($parsed)) {
                $images = array_values(array_filter($parsed, function($item) {
                    return is_string($item) && $item !== '';
                }));
            }
        }
        $row['images'] = $images;
    }
    return ['success' => true, 'message' => 'Patient messages loaded', 'data' => ['items' => $rows, 'count' => count($rows)]];
}

function toolRetractPatientMessage($db, $patientId, $args) {
    ensurePatientMessagesTable($db);
    $messageId = intval($args['message_id'] ?? ($args['id'] ?? 0));
    if ($messageId <= 0) {
        return ['success' => false, 'message' => 'message_id is required'];
    }

    $stmt = $db->prepare("SELECT id, status FROM patient_messages WHERE id = ? AND patient_id = ? LIMIT 1");
    $stmt->execute([$messageId, $patientId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['success' => false, 'message' => 'Message not found'];
    }
    if (($row['status'] ?? '') !== 'pending') {
        return ['success' => false, 'message' => 'Only pending messages can be retracted'];
    }

    $del = $db->prepare("DELETE FROM patient_messages WHERE id = ? AND patient_id = ?");
    $del->execute([$messageId, $patientId]);
    return ['success' => true, 'message' => 'Message retracted', 'data' => ['message_id' => $messageId]];
}

function toolListTargetJointRecords($db, $patientId, $args) {
    ensureTargetJointRecordsTable($db);
    $stmt = $db->prepare("SELECT id, site_name, bleeding_count_6m, is_pseudotumor, notes, created_at FROM target_joint_records WHERE patient_id = ? AND (bleeding_count_6m >= 3 OR is_pseudotumor = 1) ORDER BY id DESC LIMIT 200");
    $stmt->execute([$patientId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return ['success' => true, 'message' => 'Target joint records loaded', 'data' => ['items' => $rows, 'count' => count($rows)]];
}

function toolDeleteTargetJointRecord($db, $patientId, $args) {
    ensureTargetJointRecordsTable($db);
    $recordId = intval($args['record_id'] ?? ($args['id'] ?? 0));
    if ($recordId <= 0) {
        return ['success' => false, 'message' => 'record_id is required'];
    }
    $stmt = $db->prepare("DELETE FROM target_joint_records WHERE id = ? AND patient_id = ?");
    $stmt->execute([$recordId, $patientId]);
    if ($stmt->rowCount() === 0) {
        return ['success' => false, 'message' => 'Target joint record not found'];
    }
    return ['success' => true, 'message' => 'Target joint record deleted', 'data' => ['record_id' => $recordId]];
}

function extractActivityValueFromArgs($args) {
    $candidates = [
        $args['post_injection_activity'] ?? null,
        $args['post_activity'] ?? null,
        $args['activity'] ?? null,
        $args['current_activity'] ?? null
    ];
    foreach ($candidates as $v) {
        if ($v === null || $v === '') continue;
        $n = floatval($v);
        if ($n > 0) return $n;
    }
    return null;
}

function toolRecordActivityMeasurement($db, $patientId, $args, $userMessage = '') {
    $activity = extractActivityValueFromArgs($args);
    if ($activity === null) {
        return ['success' => false, 'message' => 'activity value is required'];
    }
    if ($activity <= 0 || $activity > 200) {
        return ['success' => false, 'message' => 'activity must be between 0 and 200'];
    }

    $measureArg = trim((string)($args['measurement_time'] ?? ($args['injection_time'] ?? '')));
    $measureTime = resolveInjectionTime($measureArg, $userMessage);
    if ($measureTime === null) {
        return ['success' => false, 'message' => '测量时间无法解析，请重新确认具体日期和时间'];
    }
    $extraNotes = trim((string)($args['notes'] ?? ''));

    $stmt = $db->prepare(
        'SELECT id, notes
         FROM injection_records
         WHERE patient_id = ? AND injection_time <= ?
         ORDER BY injection_time DESC
         LIMIT 1'
    );
    $stmt->execute([$patientId, $measureTime]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['success' => false, 'message' => 'no injection record found before measurement time'];
    }

    $recordId = intval($row['id'] ?? 0);
    if ($recordId <= 0) {
        return ['success' => false, 'message' => 'invalid target record'];
    }

    $oldNotes = trim((string)($row['notes'] ?? ''));
    $parts = [];
    if ($oldNotes !== '') $parts[] = $oldNotes;
    $parts[] = '活性测量=' . $activity . '% @ ' . $measureTime;
    if ($extraNotes !== '') $parts[] = $extraNotes;
    $mergedNotes = implode(' | ', $parts);

    $upd = $db->prepare('UPDATE injection_records SET post_injection_activity = ?, notes = ?, updated_at = NOW() WHERE id = ? AND patient_id = ?');
    $upd->execute([$activity, $mergedNotes, $recordId, $patientId]);

    syncBleedingSourceAlert($db, $patientId, $recordId);
    rebuildBleedingDerivedState($db, $patientId);

    return [
        'success' => true,
        'message' => 'activity measurement recorded',
        'data' => [
            'record_id' => $recordId,
            'post_injection_activity' => $activity,
            'measurement_time' => $measureTime
        ]
    ];
}

function skillHandleAddMarstacimabRecord($db, $patient, $args, $userMessage) {
    return buildPreviewToolResult($db, $patient, 'add_marstacimab_record', $args, $userMessage, []);
}

function skillHandleListMarstacimabRecords($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolListMarstacimabRecords($db, $patientId, $args);
}

function skillHandleUpdateMarstacimabRecord($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolUpdateMarstacimabRecord($db, $patientId, $args);
}

function skillHandleDeleteMarstacimabRecord($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolDeleteMarstacimabRecord($db, $patientId, $args);
}

function skillHandleGetMarstacimabStatus($db, $patient, $args, $userMessage) {
    $patientId = (string)($patient['id'] ?? '');
    return toolGetMarstacimabStatus($db, $patientId);
}

function toolListMarstacimabRecords($db, $patientId, $args) {
    $limit = normalizeLimit($args['limit'] ?? 50, 50, 200);
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS marstacimab_records (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            patient_id VARCHAR(11) NOT NULL COMMENT '患者ID（手机号）',
            drug_spec_mg INT NOT NULL DEFAULT 150 COMMENT '药物规格（150mg/300mg）',
            injection_time DATETIME NOT NULL COMMENT '注射时间',
            is_protected TINYINT DEFAULT 1 COMMENT '是否在保护期内',
            notes TEXT COMMENT '备注',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_patient_time (patient_id, injection_time DESC)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {}
    $identifiers = marstacimabPatientIdentifiers($db, $patientId);
    $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
    $stmt = $db->prepare("SELECT id, patient_id, drug_spec_mg, injection_time, is_protected, created_at FROM marstacimab_records WHERE patient_id IN ({$placeholders}) ORDER BY injection_time DESC LIMIT {$limit}");
    $stmt->execute($identifiers);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $now = time();
    foreach ($records as &$r) {
        $protection = marstacimabProtectionState($r['injection_time'], $now);
        $r['is_protected'] = $protection['is_protected'] ? 1 : 0;
        $r['remaining_hours'] = $protection['remaining_hours'];
    }
    return ['success' => true, 'message' => 'Marstacimab records loaded', 'data' => ['items' => $records, 'count' => count($records)]];
}

function toolAddMarstacimabRecord($db, $patientId, $specMg, $injectionTime) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS marstacimab_records (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            patient_id VARCHAR(11) NOT NULL COMMENT '患者ID（手机号）',
            drug_spec_mg INT NOT NULL DEFAULT 150 COMMENT '药物规格（150mg/300mg）',
            injection_time DATETIME NOT NULL COMMENT '注射时间',
            is_protected TINYINT DEFAULT 1 COMMENT '是否在保护期内',
            notes TEXT COMMENT '备注',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_patient_time (patient_id, injection_time DESC)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {}
    $patientId = marstacimabCanonicalPatientId($db, $patientId);
    $injectionTime = marstacimabNormalizeInjectionTime($injectionTime);
    $stmt = $db->prepare("INSERT INTO marstacimab_records (patient_id, drug_spec_mg, injection_time, is_protected) VALUES (?, ?, ?, 1)");
    $stmt->execute([$patientId, $specMg, $injectionTime]);
    $insertId = $db->lastInsertId();
    $protection = marstacimabProtectionState($injectionTime);
    $isProtected = $protection['is_protected'] ? 1 : 0;
    $remainH = $protection['remaining_hours'];
    return [
        'success' => true,
        'message' => '马塔西单抗注射记录已保存',
        'data' => [
            'id' => intval($insertId),
            'drug_spec_mg' => $specMg,
            'injection_time' => $injectionTime,
            'is_protected' => $isProtected,
            'remaining_hours' => $remainH,
            'protection_period_hours' => 168
        ]
    ];
}

function toolUpdateMarstacimabRecord($db, $patientId, $args) {
    $recordId = intval($args['record_id'] ?? ($args['id'] ?? 0));
    if ($recordId <= 0) {
        return ['success' => false, 'message' => 'record_id is required'];
    }
    $identifiers = marstacimabPatientIdentifiers($db, $patientId);
    $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
    $check = $db->prepare("SELECT id FROM marstacimab_records WHERE id = ? AND patient_id IN ({$placeholders}) LIMIT 1");
    $check->execute(array_merge([$recordId], $identifiers));
    if (!$check->fetch(PDO::FETCH_ASSOC)) {
        return ['success' => false, 'message' => 'Marstacimab record not found'];
    }
    $set = [];
    $params = [];
    if (isset($args['drug_spec_mg'])) {
        $specMg = intval($args['drug_spec_mg']);
        if ($specMg !== 150 && $specMg !== 300) {
            return ['success' => false, 'message' => '药物规格无效，仅支持150mg或300mg'];
        }
        $set[] = "drug_spec_mg = ?";
        $params[] = $specMg;
    }
    if (isset($args['injection_time'])) {
        $norm = normalizeDateTimeString($args['injection_time']);
        if ($norm === null) {
            return ['success' => false, 'message' => 'injection_time 格式无效'];
        }
        try {
            $norm = marstacimabNormalizeInjectionTime($norm);
        } catch (InvalidArgumentException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
        $set[] = "injection_time = ?";
        $params[] = $norm;
    }
    if (empty($set)) {
        return ['success' => false, 'message' => '没有可更新的字段'];
    }
    $params[] = $recordId;
    $params = array_merge($params, $identifiers);
    $sql = "UPDATE marstacimab_records SET " . implode(', ', $set) . " WHERE id = ? AND patient_id IN ({$placeholders})";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return ['success' => true, 'message' => '马塔西单抗记录已更新', 'data' => ['record_id' => $recordId]];
}

function toolDeleteMarstacimabRecord($db, $patientId, $args) {
    $recordId = intval($args['record_id'] ?? ($args['id'] ?? 0));
    if ($recordId <= 0) {
        return ['success' => false, 'message' => 'record_id is required'];
    }
    $identifiers = marstacimabPatientIdentifiers($db, $patientId);
    $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
    $stmt = $db->prepare("DELETE FROM marstacimab_records WHERE id = ? AND patient_id IN ({$placeholders})");
    $stmt->execute(array_merge([$recordId], $identifiers));
    if ($stmt->rowCount() === 0) {
        return ['success' => false, 'message' => 'Marstacimab record not found'];
    }
    return ['success' => true, 'message' => '马塔西单抗记录已删除', 'data' => ['record_id' => $recordId]];
}

function toolGetMarstacimabStatus($db, $patientId) {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS marstacimab_records (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            patient_id VARCHAR(11) NOT NULL COMMENT '患者ID（手机号）',
            drug_spec_mg INT NOT NULL DEFAULT 150 COMMENT '药物规格（150mg/300mg）',
            injection_time DATETIME NOT NULL COMMENT '注射时间',
            is_protected TINYINT DEFAULT 1 COMMENT '是否在保护期内',
            notes TEXT COMMENT '备注',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_patient_time (patient_id, injection_time DESC)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {}
    $identifiers = marstacimabPatientIdentifiers($db, $patientId);
    $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
    $stmt = $db->prepare("SELECT id, drug_spec_mg, injection_time, created_at FROM marstacimab_records WHERE patient_id IN ({$placeholders}) ORDER BY injection_time DESC LIMIT 1");
    $stmt->execute($identifiers);
    $last = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$last) {
        return [
            'success' => true,
            'message' => '暂无马塔西单抗注射记录',
            'data' => ['is_protected' => false, 'remaining_hours' => 0, 'last_injection' => null]
        ];
    }
    $protection = marstacimabProtectionState($last['injection_time']);
    $isProtected = $protection['is_protected'];
    $remainH = $protection['remaining_hours'];
    return [
        'success' => true,
        'message' => $isProtected ? '当前处于保护期内' : '保护期已过',
        'data' => [
            'is_protected' => $isProtected,
            'remaining_hours' => $remainH,
            'protection_period_hours' => 168,
            'last_injection' => [
                'id' => intval($last['id']),
                'drug_spec_mg' => intval($last['drug_spec_mg']),
                'injection_time' => $last['injection_time'],
                'created_at' => $last['created_at']
            ]
        ]
    ];
}


function toolAddInjectionRecord($db, $patient, $args, $userMessage = '') {
    $patientId = (string)($patient['id'] ?? '');
    $dosage = floatval(
        $args['dosage']
        ?? $args['dose']
        ?? $args['injection_dosage']
        ?? $args['amount']
        ?? 0
    );
    if ($dosage <= 0) {
        return ['success' => false, 'message' => 'Invalid dosage'];
    }

    $siteMap = [
        'regular_prophylaxis' => '规律性替代治疗',
        'post_bleeding_treatment' => '出血后治疗',
        'pre_surgery_prophylaxis' => '围手术期治疗'
    ];
    $injectionSiteRaw = trim((string)(
        $args['injection_site']
        ?? $args['site']
        ?? $args['reason']
        ?? ''
    ));
    $injectionSite = $siteMap[$injectionSiteRaw] ?? ($injectionSiteRaw !== '' ? $injectionSiteRaw : '规律性替代治疗');

    $factorType = trim((string)($args['factor_type'] ?? ($args['factor'] ?? '')));
    if ($factorType === '') {
        $ht = strtoupper((string)($patient['hemophilia_type'] ?? 'A'));
        $factorType = ($ht === 'B') ? 'IX_RECOMB' : 'VIII_RECOMB';
    }

    $injectionTimeArg = trim((string)($args['injection_time'] ?? ''));
    $injectionTime = resolveInjectionTime($injectionTimeArg, $userMessage);
    if ($injectionTime === null) {
        return ['success' => false, 'message' => '注射时间无法解析，请重新确认具体日期和时间'];
    }

    $postAlias = extractActivityValueFromArgs($args);
    $post = $postAlias !== null ? floatval($postAlias) : null;
    if ($post === null || $post <= 0) {
        $weight = max(1.0, floatval($patient['weight'] ?? 60));
        $recoveryRate = floatval($patient['recovery_rate'] ?? 2.0);
        if ($recoveryRate > 10) {
            $recoveryRate = $recoveryRate / 100.0;
        }
        if ($recoveryRate <= 0) {
            $ht = strtoupper((string)($patient['hemophilia_type'] ?? 'A'));
            $recoveryRate = ($ht === 'B') ? 1.0 : 2.0;
        }
        $baseline = floatval($patient['baseline_activity'] ?? 0);

        // 关键修复：考虑既往残余活性，再叠加本次注射提升
        $residualActivity = $baseline;
        $halfLife = floatval($patient['half_life'] ?? 0);
        if ($halfLife > 0) {
            try {
                $prevStmt = $db->prepare(
                    'SELECT injection_time, post_injection_activity
                     FROM injection_records
                     WHERE patient_id = ? AND injection_time < ?
                     ORDER BY injection_time DESC
                     LIMIT 1'
                );
                $prevStmt->execute([$patientId, $injectionTime]);
                $prev = $prevStmt->fetch(PDO::FETCH_ASSOC);

                if (is_array($prev) && !empty($prev['injection_time']) && isset($prev['post_injection_activity'])) {
                    $lastActivity = floatval($prev['post_injection_activity']);
                    $lastTs = strtotime((string)$prev['injection_time']);
                    $currentTs = strtotime((string)$injectionTime);
                    if ($lastTs && $currentTs) {
                        $hoursDiff = max(0.0, ($currentTs - $lastTs) / 3600);
                        $decayFactor = pow(2, $hoursDiff / $halfLife);
                        // 基础活性恒定，衰减的是"超出基础活性"的部分
                        $residualActivity = $baseline + max(0.0, $lastActivity - $baseline) / $decayFactor;
                    }
                }
            } catch (Throwable $e) {
                // 查询失败时降级为 baseline，不中断主流程
                $residualActivity = $baseline;
            }
        }

        $incremental = ($dosage / $weight) * $recoveryRate;
        $post = min(200, round($residualActivity + $incremental, 1));
    }

    $bleedingSite = trim((string)($args['bleeding_site'] ?? ''));
    $bleedingSideRaw = trim((string)($args['bleeding_side'] ?? ''));
    $bleedingSideMap = ['left' => '左', 'right' => '右'];
    $bleedingSide = $bleedingSideMap[$bleedingSideRaw] ?? $bleedingSideRaw;

    $brandName = trim((string)($args['brand_name'] ?? ''));
    $notes = trim((string)($args['notes'] ?? ''));
    if ($brandName !== '') {
        $notes = $notes === '' ? $brandName : ($notes . ' | ' . $brandName);
    }

    $stmt = $db->prepare(
        'INSERT INTO injection_records (patient_id, injection_time, injection_dosage, factor_type, post_injection_activity, injection_site, bleeding_site, bleeding_side, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
    );

    $stmt->execute([
        $patientId,
        $injectionTime,
        $dosage,
        $factorType,
        $post,
        $injectionSite,
        ($bleedingSite !== '' ? $bleedingSite : null),
        ($bleedingSide !== '' ? $bleedingSide : null),
        ($notes !== '' ? $notes : null)
    ]);

    $recordId = intval($db->lastInsertId());
    syncBleedingSourceAlert($db, $patientId, $recordId);
    rebuildBleedingDerivedState($db, $patientId);

    return [
        'success' => true,
        'message' => 'Injection record created',
        'data' => [
            'id' => $recordId,
            'patient_id' => $patientId,
            'injection_time' => $injectionTime,
            'server_now' => date('Y-m-d H:i:s'),
            'dosage' => $dosage,
            'factor_type' => $factorType,
            'post_injection_activity' => $post,
            'injection_site' => $injectionSite,
            'bleeding_site' => ($bleedingSite !== '' ? $bleedingSite : null),
            'bleeding_side' => ($bleedingSide !== '' ? $bleedingSide : null)
        ]
    ];
}

function toolSendMessageToDoctor($db, $patient, $args, $fallbackMessage) {
    // 不直接写库，只解析和返回数据。
    // 前端 showMessageUploadDialog 会弹出留言卡片，用户可附加图片/DICOM/ZIP 后提交。
    // 实际写库由前端 _submitMsgFromDialog → /api/submit_message.php 完成。

    $content = trim((string)($args['content'] ?? ''));
    if ($content === '') {
        $content = trim((string)$fallbackMessage);
    }
    if ($content === '') {
        return ['success' => false, 'message' => 'Message content is required'];
    }

    $department = trim((string)($args['department'] ?? ''));
    if ($department === '') {
        $department = '血液内科';
    }

    $extraParts = [];
    $symptoms = $args['symptoms'] ?? null;
    if (is_array($symptoms) && !empty($symptoms)) {
        $symptomList = array_values(array_filter($symptoms, function($item) {
            return is_string($item) && trim($item) !== '';
        }));
        if (!empty($symptomList)) {
            $extraParts[] = '症状: ' . implode('、', $symptomList);
        }
    } elseif (is_string($symptoms) && trim($symptoms) !== '') {
        $extraParts[] = '症状: ' . trim($symptoms);
    }

    $customSymptom = trim((string)($args['custom_symptom'] ?? ''));
    if ($customSymptom !== '') {
        $extraParts[] = '补充症状: ' . $customSymptom;
    }

    if (isset($args['pain_level']) && $args['pain_level'] !== '') {
        $painLevel = floatval($args['pain_level']);
        if ($painLevel >= 0 && $painLevel <= 10) {
            $extraParts[] = '疼痛评分: ' . $painLevel . '/10';
        }
    }

    $finalContent = $content;
    if (!empty($extraParts)) {
        $finalContent .= "\n" . implode("\n", $extraParts);
    }

    // 返回数据给前端弹窗，不直接写入数据库
    return [
        'success' => true,
        'message' => '留言已准备就绪，请在卡片中附加图片或医学影像后提交',
        'data' => [
            'department' => $department,
            'content' => $finalContent,
            'needs_user_upload' => true  // 标记需要前端弹窗让用户上传附件
        ]
    ];
}

function toolReportAdverseEvent($db, $patientId, $args, $fallbackMessage) {
    ensureAdverseEventReportsTable($db);

    $content = trim((string)($args['content'] ?? ''));
    if ($content === '') {
        $content = trim((string)$fallbackMessage);
    }
    if ($content === '') {
        return ['success' => false, 'message' => 'Event content is required'];
    }

    $severity = strtolower(trim((string)($args['severity'] ?? 'medium')));
    if (!in_array($severity, ['low', 'medium', 'high', 'critical'], true)) {
        $severity = 'medium';
    }

    $surgeryId = null;
    try {
        $stmt = $db->prepare("SELECT id FROM surgery_monitoring WHERE patient_id = ? AND monitor_status = 'active' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$patientId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && isset($row['id'])) {
            $surgeryId = intval($row['id']);
        }
    } catch (Throwable $e) {
        // Optional table, continue.
    }

    $needDoctor = in_array($severity, ['high', 'critical'], true) ? 1 : 0;

    $stmt = $db->prepare('INSERT INTO adverse_event_reports (patient_id, surgery_monitoring_id, content, severity, need_doctor_intervention, source_type, created_at, updated_at) VALUES (?, ?, ?, ?, ?, \'ai_agent\', NOW(), NOW())');
    $stmt->execute([$patientId, $surgeryId, $content, $severity, $needDoctor]);

    return [
        'success' => true,
        'message' => 'Adverse event reported',
        'data' => [
            'id' => intval($db->lastInsertId()),
            'severity' => $severity,
            'need_doctor_intervention' => (bool)$needDoctor,
            'surgery_monitoring_id' => $surgeryId
        ]
    ];
}

function toolCreateSurgeryRecord($db, $patientId, $args) {
    ensureSurgeryMonitoringTable($db);

    $surgeryName = trim((string)($args['surgery_name'] ?? ''));
    $hospitalName = trim((string)($args['hospital_name'] ?? ''));

    if ($surgeryName === '') {
        return ['success' => false, 'message' => 'surgery_name is required'];
    }
    if ($hospitalName === '') {
        $hospitalName = '未填写医院';
    }

    $surgeryDate = trim((string)($args['surgery_date'] ?? ''));
    if ($surgeryDate === '') {
        $surgeryDate = date('Y-m-d H:i:s');
    }

    $surgeonName = trim((string)($args['surgeon_name'] ?? ''));
    $diagnosis = trim((string)($args['diagnosis'] ?? ''));
    $factorReplacement = trim((string)($args['factor_replacement'] ?? ''));
    $postOpPlan = trim((string)($args['post_op_plan'] ?? ''));
    $postOpFeeling = trim((string)($args['post_op_feeling'] ?? ''));
    $painLevel = trim((string)($args['pain_level'] ?? 'medium'));
    $bleedingRisk = trim((string)($args['bleeding_risk'] ?? ''));
    $targetActivity = isset($args['target_activity']) ? trim((string)$args['target_activity']) : '';

    $planMeta = [];
    if ($bleedingRisk !== '') {
        $planMeta[] = '出血风险: ' . $bleedingRisk;
    }
    if ($targetActivity !== '') {
        $planMeta[] = '目标活性: ' . $targetActivity . '%';
    }
    if (!empty($planMeta)) {
        $postOpPlan = trim($postOpPlan . "\n" . implode("\n", $planMeta));
    }

    $surgeryTs = strtotime($surgeryDate);
    $nowTs = time();
    if ($surgeryTs === false) {
        return ['success' => false, 'message' => 'Invalid surgery_date'];
    }
    if ($surgeryTs > $nowTs + 86400) {
        return ['success' => false, 'message' => 'surgery_date cannot be more than one day in the future'];
    }
    $daysSince = ($nowTs - $surgeryTs) / 86400;
    $isHighRisk = ($daysSince >= -1 && $daysSince <= 14) ? 1 : 0;
    $highRiskUntil = $isHighRisk ? date('Y-m-d H:i:s', $surgeryTs + 14 * 86400) : null;
    $monitorStatus = $isHighRisk ? 'active' : 'inactive';

    $stmt = $db->prepare('INSERT INTO surgery_monitoring (patient_id, surgery_date, hospital_name, surgeon_name, surgery_name, diagnosis, factor_replacement, post_op_plan, post_op_feeling, pain_level, high_risk_until, is_high_risk, monitor_status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())');
    $stmt->execute([
        $patientId,
        $surgeryDate,
        $hospitalName,
        ($surgeonName !== '' ? $surgeonName : null),
        $surgeryName,
        ($diagnosis !== '' ? $diagnosis : null),
        ($factorReplacement !== '' ? $factorReplacement : null),
        ($postOpPlan !== '' ? $postOpPlan : null),
        ($postOpFeeling !== '' ? $postOpFeeling : null),
        ($painLevel !== '' ? $painLevel : null),
        $highRiskUntil,
        $isHighRisk,
        $monitorStatus
    ]);

    return [
        'success' => true,
        'message' => 'Surgery record created',
        'data' => [
            'id' => intval($db->lastInsertId()),
            'surgery_name' => $surgeryName,
            'surgery_date' => $surgeryDate,
            'is_high_risk' => (bool)$isHighRisk,
            'high_risk_until' => ($isHighRisk ? $highRiskUntil : null)
        ]
    ];
}

function buildJointNameFromCode($jointCode) {
    $map = [
        'l_ankle' => '左踝',
        'r_ankle' => '右踝',
        'l_knee' => '左膝',
        'r_knee' => '右膝',
        'l_elbow' => '左肘',
        'r_elbow' => '右肘',
        'l_shoulder' => '左肩',
        'r_shoulder' => '右肩',
        'hip' => '髋关节',
        'other' => '其他'
    ];
    $key = strtolower(trim((string)$jointCode));
    return $map[$key] ?? '';
}

function toolAddTargetJoint($db, $patientId, $args) {
    ensureTargetJointRecordsTable($db);

    $sideRaw = trim((string)($args['bleeding_side'] ?? ''));
    $site = trim((string)($args['bleeding_site'] ?? ''));
    $siteName = trim((string)($args['site_name'] ?? ''));
    $jointCode = trim((string)($args['joint_code'] ?? ''));

    $sideMap = ['left' => '左', 'right' => '右'];
    $side = $sideMap[strtolower($sideRaw)] ?? $sideRaw;

    if ($siteName === '' && $jointCode !== '') {
        $siteName = buildJointNameFromCode($jointCode);
    }
    if ($siteName === '' && $site !== '') {
        $sideLower = strtolower($sideRaw);
        $isBilateral = in_array($sideLower, ['both', 'bilateral'], true) || in_array($side, ['双', '两侧'], true);
        if ($side !== '' && !$isBilateral) {
            $siteName = $side . $site;
        } else {
            $siteName = $site;
        }
    }
    if ($siteName === '') {
        return ['success' => false, 'message' => 'site_name (or bleeding_side + bleeding_site / joint_code) is required'];
    }

    $isPseudotumor = !empty($args['is_pseudotumor']) ? 1 : 0;
    if (($side === '' || $site === '') && preg_match('/^(左|右)(肩|肘|腕|髋|膝|踝)$/u', $siteName, $siteMatch)) {
        $side = $siteMatch[1];
        $site = $siteMatch[2];
    }

    $count6m = 0;
    if (!$isPseudotumor) {
        if (!in_array($side, ['左', '右'], true) || !in_array($site, ['肩', '肘', '腕', '髋', '膝', '踝'], true)) {
            return ['success' => false, 'message' => 'Target-joint classification requires an explicit left/right joint'];
        }
        try {
            $identifiers = bleedingRiskPatientIdentifiers($db, $patientId);
            $placeholders = implode(',', array_fill(0, count($identifiers), '?'));
            $stmt = $db->prepare("SELECT COUNT(*) AS c FROM injection_records WHERE patient_id IN ({$placeholders}) AND injection_site IN ('出血后治疗', 'bleeding_treatment') AND injection_time >= DATE_SUB(NOW(), INTERVAL 180 DAY) AND injection_time <= NOW() AND bleeding_side = ? AND bleeding_site = ?");
            $stmt->execute(array_merge($identifiers, [$side, $site]));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $count6m = intval($row['c'] ?? 0);
        } catch (Throwable $e) {
            return ['success' => false, 'message' => 'Unable to verify target-joint bleeding history'];
        }
    }

    if (!$isPseudotumor && $count6m < 3) {
        return ['success' => false, 'message' => 'Target-joint classification requires at least 3 bleeding events at the same site in 180 days'];
    }
    $notes = trim((string)($args['notes'] ?? ''));

    $pettersson = isset($args['pettersson_score']) ? trim((string)$args['pettersson_score']) : '';
    $symptoms = trim((string)($args['symptoms'] ?? ''));
    $isActive = array_key_exists('is_active', $args) ? (!!$args['is_active']) : null;
    $detectedDate = trim((string)($args['detected_date'] ?? ''));

    $noteParts = [];
    if ($notes !== '') $noteParts[] = $notes;
    if ($pettersson !== '') $noteParts[] = 'Pettersson=' . $pettersson;
    if ($symptoms !== '') $noteParts[] = '症状=' . $symptoms;
    if (!is_null($isActive)) $noteParts[] = '活动期=' . ($isActive ? '是' : '否');
    if ($detectedDate !== '') $noteParts[] = '发现日期=' . $detectedDate;
    $finalNotes = empty($noteParts) ? null : implode(' | ', $noteParts);

    $isTarget = ($count6m >= 3) ? 1 : 0;
    $stmt = $db->prepare('INSERT INTO target_joint_records (patient_id, site_name, bleeding_count_6m, is_pseudotumor, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())');
    $stmt->execute([$patientId, $siteName, max(0, $count6m), $isPseudotumor, $finalNotes]);

    return [
        'success' => true,
        'message' => 'Target joint record saved',
        'data' => [
            'id' => intval($db->lastInsertId()),
            'site_name' => $siteName,
            'bleeding_count_6m' => max(0, $count6m),
            'is_target_joint' => (bool)$isTarget,
            'is_pseudotumor' => (bool)$isPseudotumor
        ]
    ];
}

function toolAddPseudotumorRecord($db, $patientId, $args) {
    ensureTargetJointRecordsTable($db);

    $location = trim((string)($args['location'] ?? ($args['site_name'] ?? '')));
    if ($location === '') {
        return ['success' => false, 'message' => 'location is required'];
    }

    $size = trim((string)($args['size'] ?? ''));
    $imagingResult = trim((string)($args['imaging_result'] ?? ''));
    $notes = trim((string)($args['notes'] ?? ''));

    $parts = [];
    if ($notes !== '') $parts[] = $notes;
    if ($size !== '') $parts[] = '大小=' . $size;
    if ($imagingResult !== '') $parts[] = '影像=' . $imagingResult;
    $finalNotes = empty($parts) ? null : implode(' | ', $parts);

    $stmt = $db->prepare('INSERT INTO target_joint_records (patient_id, site_name, bleeding_count_6m, is_pseudotumor, notes, created_at, updated_at) VALUES (?, ?, 0, 1, ?, NOW(), NOW())');
    $stmt->execute([$patientId, $location, $finalNotes]);

    return [
        'success' => true,
        'message' => 'Pseudotumor record saved',
        'data' => [
            'id' => intval($db->lastInsertId()),
            'site_name' => $location,
            'is_pseudotumor' => true
        ]
    ];
}

function ensurePatientMessagesTable($db) {
    $db->exec("CREATE TABLE IF NOT EXISTS patient_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id VARCHAR(32) NOT NULL,
        patient_name VARCHAR(64) DEFAULT NULL,
        phone VARCHAR(32) DEFAULT NULL,
        age VARCHAR(16) DEFAULT NULL,
        province VARCHAR(64) DEFAULT NULL,
        city VARCHAR(64) DEFAULT NULL,
        antibody VARCHAR(16) DEFAULT 'no',
        department VARCHAR(100) DEFAULT NULL,
        content TEXT NOT NULL,
        images TEXT DEFAULT NULL,
        status VARCHAR(20) DEFAULT 'pending',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_patient (patient_id),
        KEY idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function ensureAdverseEventReportsTable($db) {
    $db->exec("CREATE TABLE IF NOT EXISTS adverse_event_reports (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id VARCHAR(32) NOT NULL,
        surgery_monitoring_id INT DEFAULT NULL,
        content TEXT NOT NULL,
        severity VARCHAR(16) NOT NULL DEFAULT 'medium',
        need_doctor_intervention TINYINT(1) NOT NULL DEFAULT 0,
        source_type VARCHAR(32) NOT NULL DEFAULT 'ai_agent',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_patient (patient_id),
        KEY idx_surgery (surgery_monitoring_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function ensureSurgeryMonitoringTable($db) {
    $db->exec("CREATE TABLE IF NOT EXISTS surgery_monitoring (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id VARCHAR(32) NOT NULL,
        surgery_date DATETIME DEFAULT NULL,
        hospital_name VARCHAR(255) DEFAULT NULL,
        surgeon_name VARCHAR(255) DEFAULT NULL,
        surgery_name VARCHAR(255) DEFAULT NULL,
        high_risk_until DATETIME DEFAULT NULL,
        is_high_risk TINYINT(1) NOT NULL DEFAULT 0,
        monitor_status VARCHAR(20) NOT NULL DEFAULT 'active',
        post_op_plan TEXT DEFAULT NULL,
        post_op_feeling TEXT DEFAULT NULL,
        pain_level VARCHAR(16) DEFAULT NULL,
        diagnosis TEXT DEFAULT NULL,
        factor_replacement TEXT DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_patient (patient_id),
        KEY idx_status (monitor_status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function ensureTargetJointRecordsTable($db) {
    $db->exec("CREATE TABLE IF NOT EXISTS target_joint_records (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id VARCHAR(32) NOT NULL,
        site_name VARCHAR(100) NOT NULL,
        bleeding_count_6m INT NOT NULL DEFAULT 0,
        is_pseudotumor TINYINT(1) NOT NULL DEFAULT 0,
        notes TEXT DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_patient (patient_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function streamText($text) {
    $text = (string)$text;
    if ($text === '') {
        return;
    }

    if (function_exists('mb_str_split')) {
        $chars = mb_str_split($text, 1, 'UTF-8');
    } else {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    }

    if (!is_array($chars)) {
        sendSSE(['type' => 'token', 'content' => $text]);
        return;
    }

    $batch = '';
    $batchSize = 3;
    foreach ($chars as $char) {
        $batch .= $char;
        $len = function_exists('mb_strlen') ? mb_strlen($batch, 'UTF-8') : strlen($batch);
        if ($len >= $batchSize) {
            sendSSE(['type' => 'token', 'content' => $batch]);
            $batch = '';
            usleep(10000);
        }
    }

    if ($batch !== '') {
        sendSSE(['type' => 'token', 'content' => $batch]);
    }
}

function sendError($message) {
    if (is_array($GLOBALS['AI_TURN_CONTEXT'] ?? null)) {
        $GLOBALS['AI_TURN_CONTEXT']['failed'] = true;
        $GLOBALS['AI_TURN_CONTEXT']['error_message'] = (string)$message;
    }
    sendSSE(['type' => 'error', 'message' => (string)$message]);
    sendDone(['status' => 'failed']);
}

function captureModelUsage($usage) {
    if (!is_array($usage) || !is_array($GLOBALS['AI_TURN_CONTEXT'] ?? null)) {
        return;
    }
    $GLOBALS['AI_TURN_CONTEXT']['usage'] = aiMergeUsage(
        $GLOBALS['AI_TURN_CONTEXT']['usage'] ?? [],
        $usage
    );
}

function sendDone($extra = []) {
    $ctx = &$GLOBALS['AI_TURN_CONTEXT'];
    $payload = ['type' => 'done'];

    if (is_array($ctx)) {
        if (empty($ctx['finalized'])) {
            try {
                if (!empty($ctx['assistant_message_id'])) {
                    if (!empty($ctx['failed'])) {
                        aiFailAssistantMessage(
                            $ctx['db'],
                            $ctx['assistant_message_id'],
                            $ctx['content'] ?? '',
                            $ctx['error_message'] ?? 'AI generation failed',
                            $ctx['usage'] ?? []
                        );
                    } else {
                        aiCompleteAssistantMessage(
                            $ctx['db'],
                            $ctx['assistant_message_id'],
                            $ctx['content'] ?? '',
                            $ctx['tool_metadata'] ?? [],
                            $ctx['usage'] ?? []
                        );
                    }
                }
                if (!empty($ctx['session_id'])) {
                    $ctx['db']->prepare('UPDATE ai_sessions SET updated_at = NOW() WHERE id = ?')
                        ->execute([$ctx['session_id']]);
                }
            } catch (Throwable $e) {
                error_log('AI turn persistence failed: ' . $e->getMessage());
            }

            if (!empty($ctx['lock_acquired']) && !empty($ctx['session_id'])) {
                aiReleaseSessionLock($ctx['db'], $ctx['session_id']);
                $ctx['lock_acquired'] = false;
            }
            $ctx['finalized'] = true;
        }

        $route = is_array($ctx['route'] ?? null) ? $ctx['route'] : [];
        $payload += [
            'status' => !empty($ctx['failed']) ? 'failed' : 'completed',
            'session_id' => $ctx['session_id'] ?? null,
            'user_message_id' => $ctx['user_message_id'] ?? null,
            'assistant_message_id' => $ctx['assistant_message_id'] ?? null,
            'route_source' => $route['source'] ?? 'fallback',
            'route_groups' => $route['groups'] ?? [],
            'usage' => $ctx['usage'] ?? [],
        ];
    }

    foreach ((array)$extra as $key => $value) {
        $payload[$key] = $value;
    }
    sendSSE($payload);
}

function sendSSE($data) {
    $ctx = &$GLOBALS['AI_TURN_CONTEXT'];
    if (is_array($ctx) && is_array($data)) {
        $type = (string)($data['type'] ?? '');
        if ($type === 'token' && isset($data['content'])) {
            $ctx['content'] .= (string)$data['content'];
        } elseif ($type === 'tool_call') {
            $ctx['tool_metadata'][] = [
                'name' => (string)($data['name'] ?? ''),
                'status' => 'calling',
            ];
        } elseif ($type === 'tool_result') {
            $ctx['tool_metadata'][] = [
                'name' => (string)($data['name'] ?? ''),
                'status' => !empty($data['success']) ? 'success' : 'error',
                'message' => substr((string)($data['message'] ?? ''), 0, 300),
            ];
        }
    }

    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
    if (ob_get_level()) {
        @ob_flush();
    }
    @flush();
}
