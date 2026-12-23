<?php
/**
 * Doctor AI Streaming Endpoint with Tool Calling
 * POST /doctor-management/api/doctor_ai_stream.php
 *
 * Architecture:
 *   1. Load core prompt + route intent → inject knowledge modules
 *   2. Inject de-identified patient context
 *   3. Round 1: non-streaming call to detect tool calls
 *   4. If tool calls → execute → inject result → Round 2 streaming
 *   5. If no tool calls → stream text to client
 */

while (ob_get_level()) { ob_end_clean(); }
ini_set('output_buffering', 'off');
ini_set('zlib.output_compression', '0');
ini_set('implicit_flush', '1');

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit(); }

require_once __DIR__ . '/config.php';
header('Content-Type: text/event-stream; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendError('Invalid request method');
    exit();
}

// ── Parse request ──
$body = getRequestBody();
$auth = getCurrentAuthContext();
$loginType = $auth['login_type'] ?? '';
$bodyDoctorId = trim((string)($body['doctor_id'] ?? ''));
$doctorId = $loginType === 'doctor' ? trim((string)($auth['user_id'] ?? '')) : $bodyDoctorId;
$userMessage = trim((string)($body['message'] ?? ''));
$patientId = trim((string)($body['patient_id'] ?? ''));
$conversationHistory = $body['conversation_history'] ?? [];

// Validate doctor session
if ($loginType === 'doctor' && $bodyDoctorId !== '' && $bodyDoctorId !== $doctorId) {
    sendError('Cannot act as another doctor');
    exit();
}
if ($doctorId === '') {
    sendError('Authentication required');
    exit();
}
if ($userMessage === '') {
    sendError('message is required');
    exit();
}

try {
    $db = getDBConnection();

    // ── Build system prompt ──
    $corePrompt = loadCorePrompt();
    $intent = routeDoctorIntent($userMessage);
    $knowledgeModules = loadKnowledgeModules($intent['modules']);
    $contextInfo = buildDoctorContext($db, $patientId, $doctorId);
    $tools = buildDoctorTools();

    $systemPrompt = trim($corePrompt . "\n\n" . implode("\n\n", $knowledgeModules) . "\n\n" . $contextInfo);

    $messages = [['role' => 'system', 'content' => $systemPrompt]];
    foreach (normalizeHistory($conversationHistory) as $msg) {
        $messages[] = $msg;
    }
    $messages[] = ['role' => 'user', 'content' => $userMessage];

    // ── Round 1: Non-streaming for tool call detection ──
    $round1 = callGLM($messages, $tools, ['temperature' => 0.3, 'max_tokens' => 4096]);
    if (!$round1['success']) {
        sendError($round1['message'] ?: 'AI request failed');
        exit();
    }

    $assistantMessage = $round1['assistant_message'];
    $assistantText = extractTextContent($assistantMessage['content'] ?? '');
    $toolCalls = $assistantMessage['tool_calls'] ?? [];

    if (!empty($round1['reasoning_content'])) {
        sendSSE(['type' => 'reasoning', 'content' => $round1['reasoning_content']]);
    }

    // ── No tool calls → stream text ──
    if (empty($toolCalls)) {
        if ($assistantText !== '') {
            streamText($assistantText);
        } else {
            // Fallback: streaming call
            callGLMStream($messages, [], [], [
                'reasoning' => function($t) { sendSSE(['type' => 'reasoning_delta', 'content' => $t]); },
                'content'   => function($t) { sendSSE(['type' => 'token', 'content' => $t]); },
            ]);
        }
        sendDone();
        exit();
    }

    // ── Execute tool calls ──
    error_log('Doctor AI tool_calls: ' . json_encode($toolCalls, JSON_UNESCAPED_UNICODE));

    $toolResults = [];
    foreach ($toolCalls as $call) {
        $fnName = $call['function']['name'] ?? '';
        $fnArgs = json_decode($call['function']['arguments'] ?? '{}', true) ?: [];
        $result = executeDoctorTool($db, $fnName, $fnArgs, $patientId);
        $toolResults[] = [
            'role' => 'tool',
            'tool_call_id' => $call['id'] ?? '',
            'content' => json_encode($result, JSON_UNESCAPED_UNICODE)
        ];
    }

    // ── Round 2: Stream with tool results ──
    $round2Messages = array_merge($messages, [
        ['role' => 'assistant', 'content' => $assistantText, 'tool_calls' => $toolCalls],
        ...$toolResults
    ]);

    callGLMStream($round2Messages, [], [], [
        'reasoning' => function($t) { sendSSE(['type' => 'reasoning_delta', 'content' => $t]); },
        'content'   => function($t) { sendSSE(['type' => 'token', 'content' => $t]); },
    ]);

    sendDone();
    exit();

} catch (Exception $e) {
    error_log('doctor_ai_stream error: ' . $e->getMessage());
    sendError('Internal error');
    exit();
}

// ═══════════════════════════════════════════════════
// SSE Helpers
// ═══════════════════════════════════════════════════

function sendSSE($data) {
    echo "data: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
    if (ob_get_level()) { ob_flush(); }
    flush();
}

function sendDone() {
    sendSSE(['type' => 'done']);
}

function sendError($msg) {
    http_response_code(400);
    sendSSE(['type' => 'error', 'message' => $msg]);
}

function streamText($text) {
    sendSSE(['type' => 'text', 'content' => $text]);
}

function getRequestBody() {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function normalizeHistory($history) {
    if (!is_array($history)) return [];
    $out = [];
    foreach ($history as $msg) {
        if (!is_array($msg)) continue;
        $role = $msg['role'] ?? '';
        if (!in_array($role, ['user', 'assistant', 'system'], true)) continue;
        $content = $msg['content'] ?? '';
        if (is_array($content)) {
            $content = $content[0]['text'] ?? '';
        }
        $entry = ['role' => $role, 'content' => (string)$content];
        if (!empty($msg['tool_calls'])) $entry['tool_calls'] = $msg['tool_calls'];
        if ($role === 'tool' && isset($msg['tool_call_id'])) $entry['tool_call_id'] = $msg['tool_call_id'];
        $out[] = $entry;
    }
    return $out;
}

function extractTextContent($content) {
    if (is_string($content)) return $content;
    if (is_array($content)) {
        $parts = [];
        foreach ($content as $part) {
            if (is_array($part) && ($part['type'] ?? '') === 'text') {
                $parts[] = $part['text'] ?? '';
            }
        }
        return implode('', $parts);
    }
    return '';
}

// ═══════════════════════════════════════════════════
// Prompt Loading & Intent Routing
// ═══════════════════════════════════════════════════

function getPromptsDir() {
    return __DIR__ . '/../prompts';
}

function loadCorePrompt() {
    $path = getPromptsDir() . '/doctor-ai-core.md';
    return file_exists($path) ? file_get_contents($path) : '';
}

function loadKnowledgeModules($moduleNames) {
    $dir = getPromptsDir();
    $map = [
        'treatment' => 'treatment-guide.md',
        'risk'      => 'risk-analysis.md',
        'report'    => 'report-reading.md',
        'alert'     => 'alert-management.md',
    ];
    $loaded = [];
    foreach ($moduleNames as $name) {
        if (isset($map[$name])) {
            $path = $dir . '/' . $map[$name];
            if (file_exists($path)) {
                $loaded[] = file_get_contents($path);
            }
        }
    }
    return $loaded;
}

function routeDoctorIntent($message) {
    $text = mb_strtolower(trim($message));
    $modules = [];

    $rules = [
        'treatment' => ['方案', '剂量', '预防', '用药', '因子', '注射', 'IU', 'iu', '预防方案', '治疗建议'],
        'risk'      => ['出血', '风险', '抑制物', '靶关节', '模式', '依从', '筛查', '筛选', '队列'],
        'report'    => ['报告', 'PK', 'pk', '超声', '检测', '解读', '半衰期', 'HEAD-US', 'Bethesda', '抑制物检测'],
        'alert'     => ['预警', '处理', '批量', '审查', 'alert', '待处理'],
    ];

    foreach ($rules as $module => $keywords) {
        foreach ($keywords as $kw) {
            if (mb_strpos($text, $kw) !== false) {
                $modules[] = $module;
                break;
            }
        }
    }

    return ['modules' => $modules ?: []];
}

// ═══════════════════════════════════════════════════
// Context Builder
// ═══════════════════════════════════════════════════

function buildDoctorContext($db, $patientId, $doctorId) {
    $lines = [];

    // Department overview
    $totalPatients = intval($db->query("SELECT COUNT(*) FROM patients")->fetchColumn());
    $openAlerts = intval($db->query("SELECT COUNT(*) FROM risk_alerts WHERE status='open'")->fetchColumn());
    $highBleeders = intval($db->query("
        SELECT COUNT(DISTINCT patient_id) FROM (
            SELECT patient_id FROM injection_records
            WHERE injection_site='bleeding_treatment'
              AND injection_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            GROUP BY patient_id HAVING COUNT(*) > 4
        ) t
    ")->fetchColumn());

    $lines[] = "## 科室概览";
    $lines[] = "- 总患者数：{$totalPatients}";
    $lines[] = "- 待处理预警：{$openAlerts}";
    $lines[] = "- 近30天高频出血患者(>4次)：{$highBleeders}";

    // Selected patient data (de-identified)
    if (!empty($patientId)) {
        $stmt = $db->prepare("
            SELECT id, weight, hemophilia_type, half_life, baseline_activity,
                   recovery_rate, inhibitor
            FROM patients WHERE id = ?
        ");
        $stmt->execute([$patientId]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($p) {
            $rawRecovery = $p['recovery_rate'] ? floatval($p['recovery_rate']) : null;
            $recoveryRate = ($rawRecovery !== null && $rawRecovery > 10) ? round($rawRecovery / 100, 2) : $rawRecovery;

            // Latest injection
            $stmt2 = $db->prepare("
                SELECT injection_time, injection_dosage, factor_type, post_injection_activity,
                       injection_site, bleeding_site, bleeding_side
                FROM injection_records WHERE patient_id = ? ORDER BY injection_time DESC LIMIT 1
            ");
            $stmt2->execute([$patientId]);
            $last = $stmt2->fetch(PDO::FETCH_ASSOC);

            // Bleeding counts
            $stmt30 = $db->prepare("SELECT COUNT(*) FROM injection_records WHERE patient_id=? AND injection_site='bleeding_treatment' AND injection_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
            $stmt30->execute([$patientId]);
            $bleed30d = intval($stmt30->fetchColumn());

            $stmt180 = $db->prepare("SELECT COUNT(*) FROM injection_records WHERE patient_id=? AND injection_site='bleeding_treatment' AND injection_time >= DATE_SUB(NOW(), INTERVAL 180 DAY)");
            $stmt180->execute([$patientId]);
            $bleed180d = intval($stmt180->fetchColumn());

            $lines[] = "";
            $lines[] = "## 当前患者数据（脱敏）";
            $lines[] = "- 患者ID：{$p['id']}";
            $lines[] = "- 血友病类型：" . ($p['hemophilia_type'] ?: '未知');
            $lines[] = "- 体重：" . ($p['weight'] ? $p['weight'].'kg' : '未知');
            $lines[] = "- 回收率：" . ($recoveryRate ?: '未知（标准值）');
            $lines[] = "- 半衰期：" . ($p['half_life'] ? $p['half_life'].'h' : '未知');
            $lines[] = "- 基线活性：" . ($p['baseline_activity'] ?: '0') . '%';
            $lines[] = "- 抑制物：" . ($p['inhibitor'] ? '阳性' : '阴性');
            if ($last) {
                $lines[] = "- 最近注射：{$last['injection_time']}，{$last['injection_dosage']}IU，原因：" . ($last['injection_site'] ?: '未知');
            }
            $lines[] = "- 近30天出血：{$bleed30d}次";
            $lines[] = "- 近180天出血：{$bleed180d}次";
        }
    } else {
        $lines[] = "";
        $lines[] = "## 当前患者数据";
        $lines[] = "未选择患者。如医生需要分析特定患者，请提示医生先选择患者。";
    }

    return implode("\n", $lines);
}

// ═══════════════════════════════════════════════════
// Doctor Tool Definitions
// ═══════════════════════════════════════════════════

function buildDoctorTools() {
    return [
        [
            'type' => 'function',
            'function' => [
                'name' => 'query_patient_data',
                'description' => '查询单个患者的完整脱敏临床数据，含体重/类型/回收率/半衰期/近期注射/出血统计/靶关节',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'patient_id' => ['type' => 'string', 'description' => '患者ID']
                    ],
                    'required' => ['patient_id']
                ]
            ]
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'analyze_bleeding_pattern',
                'description' => '分析指定患者近N个月的出血模式：月度趋势、部位分布、治疗关联',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'patient_id' => ['type' => 'string', 'description' => '患者ID'],
                        'months' => ['type' => 'integer', 'description' => '分析月数，默认6']
                    ],
                    'required' => ['patient_id']
                ]
            ]
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'recommend_prophylaxis',
                'description' => '基于患者体重/类型/回收率/PK数据，生成大中小剂量预防方案对比',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'patient_id' => ['type' => 'string', 'description' => '患者ID'],
                        'target_level' => ['type' => 'number', 'description' => '目标谷水平(%)，默认3-5']
                    ],
                    'required' => ['patient_id']
                ]
            ]
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'screen_risk_cohort',
                'description' => '跨患者筛选风险队列：高频出血/低依从性/靶关节/失访',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'risk_type' => ['type' => 'string', 'description' => '风险类型：high_bleeder（高频出血）, low_compliance（低依从）, target_joint（靶关节）, lost_followup（失访）'],
                        'threshold' => ['type' => 'integer', 'description' => '筛选阈值，如出血次数阈值']
                    ],
                    'required' => ['risk_type']
                ]
            ]
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'review_alerts',
                'description' => '获取待处理预警列表或特定患者预警，按优先级排序',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'patient_id' => ['type' => 'string', 'description' => '患者ID（可选，不传则返回全部待处理）'],
                        'status' => ['type' => 'string', 'description' => '预警状态：open（默认）/closed/all']
                    ],
                    'required' => []
                ]
            ]
        ],
    ];
}

// ═══════════════════════════════════════════════════
// Tool Executor
// ═══════════════════════════════════════════════════

function executeDoctorTool($db, $toolName, $args, $currentPatientId) {
    switch ($toolName) {
        case 'query_patient_data':
            return executeQueryPatientData($db, $args['patient_id'] ?? $currentPatientId);

        case 'analyze_bleeding_pattern':
            return executeAnalyzeBleeding($db, $args['patient_id'] ?? $currentPatientId, intval($args['months'] ?? 6));

        case 'recommend_prophylaxis':
            return executeRecommendProphylaxis($db, $args['patient_id'] ?? $currentPatientId);

        case 'screen_risk_cohort':
            return executeScreenCohort($db, $args['risk_type'] ?? '', intval($args['threshold'] ?? 0));

        case 'review_alerts':
            return executeReviewAlerts($db, $args['patient_id'] ?? null, $args['status'] ?? 'open');

        default:
            return ['error' => 'Unknown tool: ' . $toolName];
    }
}

function executeQueryPatientData($db, $patientId) {
    if (empty($patientId)) return ['error' => 'patient_id required'];

    $stmt = $db->prepare("SELECT id, weight, hemophilia_type, half_life, baseline_activity, recovery_rate, inhibitor FROM patients WHERE id=?");
    $stmt->execute([$patientId]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$p) return ['error' => 'Patient not found'];

    $rawR = $p['recovery_rate'] ? floatval($p['recovery_rate']) : null;
    $rec = ($rawR !== null && $rawR > 10) ? round($rawR / 100, 2) : $rawR;

    $stmt2 = $db->prepare("SELECT COUNT(*) FROM injection_records WHERE patient_id=? AND injection_site IN ('出血后治疗', 'bleeding_treatment') AND injection_time >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND injection_time <= NOW()");
    $stmt2->execute([$patientId]);
    $bleed30 = intval($stmt2->fetchColumn());

    $stmt3 = $db->prepare("SELECT COUNT(*) FROM injection_records WHERE patient_id=? AND injection_site IN ('出血后治疗', 'bleeding_treatment') AND injection_time >= DATE_SUB(NOW(), INTERVAL 180 DAY) AND injection_time <= NOW()");
    $stmt3->execute([$patientId]);
    $bleed180 = intval($stmt3->fetchColumn());

    $stmt4 = $db->prepare("SELECT site_name, bleeding_count_6m, is_pseudotumor FROM target_joint_records WHERE patient_id=? AND (bleeding_count_6m >= 3 OR is_pseudotumor = 1)");
    $stmt4->execute([$patientId]);
    $joints = $stmt4->fetchAll(PDO::FETCH_ASSOC);

    return [
        'patient_id' => $p['id'],
        'weight' => $p['weight'] ? floatval($p['weight']) : null,
        'hemophilia_type' => $p['hemophilia_type'],
        'half_life' => $p['half_life'] ? floatval($p['half_life']) : null,
        'baseline_activity' => $p['baseline_activity'] ? floatval($p['baseline_activity']) : 0,
        'recovery_rate' => $rec,
        'inhibitor' => intval($p['inhibitor']),
        'bleeding_30d' => $bleed30,
        'bleeding_180d' => $bleed180,
        'target_joints' => $joints,
    ];
}

function executeAnalyzeBleeding($db, $patientId, $months) {
    if (empty($patientId)) return ['error' => 'patient_id required'];

    $stmt = $db->prepare("
        SELECT DATE_FORMAT(injection_time, '%Y-%m') as month, COUNT(*) as count
        FROM injection_records
        WHERE patient_id=? AND injection_site='bleeding_treatment'
          AND injection_time >= DATE_SUB(NOW(), INTERVAL ? MONTH)
        GROUP BY DATE_FORMAT(injection_time, '%Y-%m') ORDER BY month
    ");
    $stmt->execute([$patientId, $months]);
    $monthly = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt2 = $db->prepare("
        SELECT COALESCE(NULLIF(bleeding_site,''), 'unknown') as site,
               COALESCE(NULLIF(bleeding_side,''), '') as side,
               COUNT(*) as count
        FROM injection_records
        WHERE patient_id=? AND injection_site='bleeding_treatment'
          AND injection_time >= DATE_SUB(NOW(), INTERVAL ? MONTH)
        GROUP BY bleeding_site, bleeding_side ORDER BY count DESC
    ");
    $stmt2->execute([$patientId, $months]);
    $bySite = $stmt2->fetchAll(PDO::FETCH_ASSOC);

    return [
        'period_months' => $months,
        'monthly_counts' => $monthly,
        'by_site' => $bySite,
        'total_bleeds' => array_sum(array_column($monthly, 'count')),
    ];
}

function executeRecommendProphylaxis($db, $patientId) {
    $data = executeQueryPatientData($db, $patientId);
    if (isset($data['error'])) return $data;

    $weight = $data['weight'] ?? 70;
    $type = $data['hemophilia_type'] ?? 'A';
    $rec = $data['recovery_rate'] ?? ($type === 'B' ? 1.0 : 2.0);

    $isB = ($type === 'B');

    if ($isB) {
        $regimens = [
            ['name' => '大剂量', 'dose_per_kg' => 50, 'frequency' => '每周2次', 'weekly_freq' => 2],
            ['name' => '中剂量', 'dose_per_kg' => 30, 'frequency' => '每周2次', 'weekly_freq' => 2],
            ['name' => '小剂量', 'dose_per_kg' => 12, 'frequency' => '每周2次', 'weekly_freq' => 2],
        ];
    } else {
        $regimens = [
            ['name' => '大剂量', 'dose_per_kg' => 32, 'frequency' => '每2日1次', 'weekly_freq' => 3.5],
            ['name' => '中剂量', 'dose_per_kg' => 20, 'frequency' => '每周3次', 'weekly_freq' => 3],
            ['name' => '小剂量', 'dose_per_kg' => 12, 'frequency' => '每2-3日1次', 'weekly_freq' => 2.5],
        ];
    }

    $result = [];
    foreach ($regimens as $r) {
        $singleDose = round($r['dose_per_kg'] * $weight);
        $monthlyDose = $singleDose * $r['weekly_freq'] * 4;
        $peakActivity = round($r['dose_per_kg'] * $rec);
        $result[] = [
            'name' => $r['name'],
            'single_dose_iu' => $singleDose,
            'dose_per_kg' => $r['dose_per_kg'],
            'frequency' => $r['frequency'],
            'monthly_total_iu' => $monthlyDose,
            'estimated_peak_activity' => $peakActivity . '%',
        ];
    }

    return [
        'patient_id' => $patientId,
        'weight' => $weight,
        'hemophilia_type' => $type,
        'recovery_rate' => $rec,
        'regimens' => $result,
    ];
}

function executeScreenCohort($db, $riskType, $threshold) {
    $results = [];

    switch ($riskType) {
        case 'high_bleeder':
            $th = $threshold > 0 ? $threshold : 4;
            $stmt = $db->prepare("
                SELECT p.id, p.hemophilia_type,
                       COUNT(ir.id) as bleed_count
                FROM patients p
                JOIN injection_records ir ON ir.patient_id = p.id
                WHERE ir.injection_site = 'bleeding_treatment'
                  AND ir.injection_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                GROUP BY p.id, p.hemophilia_type
                HAVING bleed_count > ?
                ORDER BY bleed_count DESC
            ");
            $stmt->execute([$th]);
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'low_compliance':
            $stmt = $db->query("
                SELECT p.id, p.hemophilia_type
                FROM patients p
                WHERE p.id NOT IN (
                    SELECT DISTINCT patient_id FROM injection_records
                    WHERE injection_time >= DATE_SUB(NOW(), INTERVAL 14 DAY)
                )
                ORDER BY p.id
                LIMIT 50
            ");
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'target_joint':
            $stmt = $db->query("
                SELECT p.id, p.hemophilia_type, tjr.site_name, tjr.bleeding_count_6m, tjr.is_pseudotumor, tjr.created_at
                FROM patients p
                JOIN target_joint_records tjr ON tjr.patient_id = p.id
                WHERE tjr.bleeding_count_6m >= 3 OR tjr.is_pseudotumor = 1
                ORDER BY tjr.created_at DESC
            ");
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'lost_followup':
            $stmt = $db->query("
                SELECT id, hemophilia_type
                FROM patients
                WHERE id NOT IN (
                    SELECT DISTINCT patient_id FROM injection_records
                    WHERE injection_time >= DATE_SUB(NOW(), INTERVAL 90 DAY)
                )
                ORDER BY id
            ");
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        default:
            return ['error' => 'Unknown risk_type: ' . $riskType . '. Use: high_bleeder, low_compliance, target_joint, lost_followup'];
    }

    return [
        'risk_type' => $riskType,
        'patient_count' => count($results),
        // De-identified: only id + clinical fields (no name/phone)
        'patients' => $results,
    ];
}

function executeReviewAlerts($db, $patientId, $status) {
    $status = in_array($status, ['open', 'closed', 'all']) ? $status : 'open';

    $sql = "
        SELECT ra.id, ra.patient_id, ra.risk_type, ra.risk_level, ra.title, ra.content,
               ra.status, ra.created_at, ra.source
        FROM risk_alerts ra
        WHERE 1=1
    ";
    $params = [];

    if ($status !== 'all') {
        $sql .= " AND ra.status = ?";
        $params[] = $status;
    }
    if (!empty($patientId)) {
        $sql .= " AND ra.patient_id = ?";
        $params[] = $patientId;
    }

    $sql .= " ORDER BY FIELD(ra.risk_level, 'critical', 'high', 'medium', 'low'), ra.created_at DESC LIMIT 50";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $alerts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'filter_status' => $status,
        'filter_patient_id' => $patientId ?: 'all',
        'count' => count($alerts),
        'alerts' => $alerts,
    ];
}

// ═══════════════════════════════════════════════════
// LLM API Calling (DeepSeek)
// ═══════════════════════════════════════════════════

function getDeepSeekConfig() {
    $apiBase = function_exists('getDeepSeekApiBase')
        ? rtrim(getDeepSeekApiBase(), '/')
        : 'https://api.deepseek.com/v1';
    $apiKey = function_exists('getDeepSeekApiKey')
        ? getDeepSeekApiKey()
        : (getenv('DEEPSEEK_API_KEY') ?: '');
    $model = function_exists('getDeepSeekModel')
        ? getDeepSeekModel()
        : 'deepseek-chat';
    return [$apiBase, $apiKey, $model];
}

function callGLM($messages, $tools = [], $options = []) {
    list($apiBase, $apiKey, $model) = getDeepSeekConfig();
    if (trim($apiKey) === '') {
        return ['success' => false, 'message' => 'DeepSeek API Key 未配置，请在 .env 中设置 DEEPSEEK_API_KEY'];
    }
    $apiUrl = $apiBase . '/chat/completions';
    $temperature = floatval($options['temperature'] ?? 0.3);
    $maxTokens = intval($options['max_tokens'] ?? 4096);
    if ($maxTokens <= 0) $maxTokens = 4096;

    $body = [
        'model' => $model,
        'messages' => $messages,
        'temperature' => $temperature,
        'max_tokens' => $maxTokens,
        'stream' => false,
    ];
    if (function_exists('withDeepSeekReasoningOptions')) {
        $body = withDeepSeekReasoningOptions($body, $options);
    }
    if (!empty($tools)) {
        $body['tools'] = $tools;
        $body['tool_choice'] = $options['tool_choice'] ?? 'auto';
    }

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if (function_exists('applyCurlCaInfo')) {
        applyCurlCaInfo($ch);
    }

    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        error_log('DeepSeek error: ' . $err);
        return ['success' => false, 'message' => 'AI upstream connection failed'];
    }
    if ($httpCode !== 200) {
        error_log('DeepSeek HTTP ' . $httpCode . ': ' . substr($raw, 0, 500));
        return ['success' => false, 'message' => 'AI upstream HTTP ' . $httpCode];
    }

    $resp = json_decode($raw, true);
    if (!is_array($resp)) {
        return ['success' => false, 'message' => 'Invalid AI response'];
    }

    $choice = $resp['choices'][0] ?? [];
    $msg = $choice['message'] ?? [];
    $reasoning = $msg['reasoning_content'] ?? $choice['reasoning_content'] ?? '';

    return [
        'success' => true,
        'assistant_message' => $msg,
        'reasoning_content' => $reasoning,
    ];
}

function callGLMStream($messages, $tools = [], $options = [], $callbacks = []) {
    list($apiBase, $apiKey, $model) = getDeepSeekConfig();
    if (trim($apiKey) === '') {
        return ['success' => false, 'message' => 'DeepSeek API Key 未配置，请在 .env 中设置 DEEPSEEK_API_KEY'];
    }
    $apiUrl = $apiBase . '/chat/completions';
    $temperature = floatval($options['temperature'] ?? 0.3);
    $maxTokens = intval($options['max_tokens'] ?? 4096);
    if ($maxTokens <= 0) $maxTokens = 4096;

    $accContent = '';
    $accReasoning = '';

    $body = [
        'model' => $model,
        'messages' => $messages,
        'temperature' => $temperature,
        'max_tokens' => $maxTokens,
        'stream' => true,
    ];
    if (function_exists('withDeepSeekReasoningOptions')) {
        $body = withDeepSeekReasoningOptions($body, $options);
    }
    if (!empty($tools)) {
        $body['tools'] = $tools;
        $body['tool_choice'] = $options['tool_choice'] ?? 'auto';
    }

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if (function_exists('applyCurlCaInfo')) {
        applyCurlCaInfo($ch);
    }

    curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $data) use (&$accContent, &$accReasoning, $callbacks) {
        $lines = explode("\n", $data);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line === 'data: [DONE]') continue;
            if (strpos($line, 'data: ') !== 0) continue;

            $json = substr($line, 6);
            $delta = json_decode($json, true);
            if (!is_array($delta)) continue;

            $choices = $delta['choices'] ?? [];
            foreach ($choices as $choice) {
                $d = $choice['delta'] ?? [];
                if (!is_array($d)) continue;

                // Reasoning
                if (isset($d['reasoning_content']) && is_string($d['reasoning_content']) && $d['reasoning_content'] !== '') {
                    $accReasoning .= $d['reasoning_content'];
                    if (isset($callbacks['reasoning'])) $callbacks['reasoning']($d['reasoning_content']);
                }
                // Content
                if (isset($d['content']) && is_string($d['content']) && $d['content'] !== '') {
                    $accContent .= $d['content'];
                    if (isset($callbacks['content'])) $callbacks['content']($d['content']);
                }
                // Content as array (thinking mode)
                if (isset($d['content']) && is_array($d['content'])) {
                    foreach ($d['content'] as $part) {
                        if (!is_array($part)) continue;
                        $pType = $part['type'] ?? '';
                        $t = $part['text'] ?? $part['reasoning_content'] ?? $part['thinking'] ?? '';
                        if ($t === '') continue;
                        if ($pType === 'reasoning' || $pType === 'thinking') {
                            $accReasoning .= $t;
                            if (isset($callbacks['reasoning'])) $callbacks['reasoning']($t);
                        } elseif ($pType === 'text') {
                            $accContent .= $t;
                            if (isset($callbacks['content'])) $callbacks['content']($t);
                        }
                    }
                }
            }
        }
        return strlen($data);
    });

    curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        error_log('DeepSeek stream error: ' . $err);
        return ['success' => false, 'message' => 'AI upstream connection failed'];
    }
    if ($httpCode !== 200) {
        error_log('DeepSeek stream HTTP ' . $httpCode);
        return ['success' => false, 'message' => 'AI upstream HTTP ' . $httpCode];
    }

    return ['success' => true, 'assistant_text' => $accContent, 'reasoning' => $accReasoning];
}
