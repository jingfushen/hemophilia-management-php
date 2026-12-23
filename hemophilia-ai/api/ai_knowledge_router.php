<?php

require_once __DIR__ . '/ai_guideline_addresser.php';

function aiKnowledgeDefinitions() {
    return [
        'core' => [
            'file' => 'core.md',
            'keywords' => [],
        ],
        'general-care' => [
            'file' => 'general-care.md',
            'keywords' => ['血友病', '日常', '预防', '治疗', '运动', '康复', '饮食', '口腔', '抑制物', '基因治疗'],
        ],
        'injection-pk' => [
            'file' => 'injection-pk.md',
            'keywords' => ['注射', '剂量', '活性', '半衰期', '凝血因子', '八因子', '九因子', '谷值', 'pk', '用药', '回收率'],
        ],
        'bleeding-joint' => [
            'file' => 'bleeding-joint.md',
            'keywords' => ['出血', '关节', '靶关节', '肿痛', '血肿', '假瘤', '肌肉', '止血'],
        ],
        'surgery-adverse' => [
            'file' => 'surgery-adverse.md',
            'keywords' => ['手术', '术前', '术后', '围手术', '切口', '不良反应', '过敏', '副作用', '康复训练'],
        ],
        'marstacimab' => [
            'file' => 'marstacimab.md',
            'keywords' => ['马塔西单抗', 'marstacimab', 'hympavzi', 'tfpi'],
        ],
        'doctor-messaging' => [
            'file' => 'doctor-messaging.md',
            'keywords' => ['医生', '留言', '咨询医生', '影像', '报告', '病历', '上传图片'],
        ],
        'emergency-safety' => [
            'file' => 'emergency-safety.md',
            'keywords' => [
                '大出血', '止不住', '头部撞击', '头部外伤', '颅内', '剧烈头痛', '意识不清',
                '昏迷', '呼吸困难', '胸痛', '呕血', '黑便', '血尿', '颈部出血', '舌下出血',
            ],
        ],
        'guideline-2025' => [
            'file' => 'guidelines/guideline-2025.md',
            'keywords' => [
                '指南', '中国指南', '2025指南', '最新指南', '血友病指南', '治疗指南',
                '新药', 'emicizumab', '艾美赛珠', '艾美赛珠单抗', 'hemlibra', '双特异性抗体',
                'mim8', 'denecimig', 'fitusiran', 'concizumab',
                '基因治疗', 'aav', 'roctavian', 'hemgenix', 'beqvez', '基因疗法',
                'head-us', '超声评分', '关节评估', 'hjhs', 'hal', 'cho-klat',
                '个体化', '药代动力学指导', 'pk指导', '个体化治疗',
                '抑制物管理', 'iti', '免疫耐受', '免疫耐受诱导', '旁路制剂',
                '预防治疗', '按需治疗', 'on-demand', 'prophylaxis',
                'ddaVP', '去氨加压素', '非因子治疗', '非因子',
                '德尔菲', 'delphi', 'wfh指南',
            ],
        ],
    ];
}

function aiContainsText($haystack, $needle) {
    return $needle !== '' && strpos((string)$haystack, (string)$needle) !== false;
}

function aiRuleRouteKnowledge($message) {
    $definitions = aiKnowledgeDefinitions();
    $normalized = strtolower(trim((string)$message));
    $scores = [];
    foreach ($definitions as $group => $definition) {
        if ($group === 'core') {
            continue;
        }
        $score = 0;
        foreach ($definition['keywords'] as $keyword) {
            if (aiContainsText($normalized, strtolower($keyword))) {
                $score++;
            }
        }
        if ($score > 0) {
            $scores[$group] = $score;
        }
    }
    arsort($scores);

    $emergency = isset($scores['emergency-safety']);
    $groups = array_keys($scores);
    $topScore = empty($scores) ? 0 : (int)reset($scores);
    $topCount = 0;
    foreach ($scores as $score) {
        if ((int)$score === $topScore) {
            $topCount++;
        }
    }
    $referential = preg_match('/(?:这个|那个|上面|刚才|之前|继续|怎么办|还有呢|它)/u', $normalized) === 1;
    $clear = $emergency
        || (!empty($groups) && ($topScore >= 2 || count($groups) === 1) && $topCount === 1 && !$referential);

    return [
        'groups' => array_slice($groups, 0, 3),
        'scores' => $scores,
        'clear' => $clear,
        'emergency' => $emergency,
    ];
}

function aiParseClassifierGroups($text) {
    $text = trim((string)$text);
    if (preg_match('/\{.*\}/s', $text, $match)) {
        $text = $match[0];
    }
    $decoded = json_decode($text, true);
    if (!is_array($decoded) || !is_array($decoded['groups'] ?? null)) {
        return [];
    }
    $allowed = array_keys(aiKnowledgeDefinitions());
    $allowed = array_values(array_diff($allowed, ['core']));
    $groups = [];
    foreach ($decoded['groups'] as $group) {
        $group = (string)$group;
        if (in_array($group, $allowed, true) && !in_array($group, $groups, true)) {
            $groups[] = $group;
        }
        if (count($groups) >= 3) {
            break;
        }
    }
    return $groups;
}

function aiModelRouteKnowledge($message, array $history = []) {
    $allowed = array_values(array_diff(array_keys(aiKnowledgeDefinitions()), ['core']));
    $context = '';
    foreach (array_slice($history, -4) as $item) {
        $role = ($item['role'] ?? '') === 'assistant' ? '助手' : '用户';
        $context .= $role . '：' . aiLimitText($item['content'] ?? '', 700) . "\n";
    }
    $prompt = "请识别患者问题需要哪些知识分组。只能从以下 ID 选择，最多 3 个：\n"
        . implode(', ', $allowed)
        . "\n必须只返回 JSON，例如 {\"groups\":[\"injection-pk\"]}。"
        . "\n不要输出文件路径，不要输出解释。\n\n最近对话：\n"
        . ($context !== '' ? $context : '无')
        . "\n当前问题：\n" . aiLimitText($message, 1800);

    $startedAt = microtime(true);
    $result = aiCallTextModel([
        ['role' => 'system', 'content' => '你是医疗知识路由分类器，不回答患者问题。'],
        ['role' => 'user', 'content' => $prompt],
    ], [
        'model' => defined('AI_ROUTER_MODEL') ? AI_ROUTER_MODEL : null,
        'temperature' => 0.0,
        'max_tokens' => 160,
        'timeout' => defined('AI_ROUTER_TIMEOUT_SECONDS') ? AI_ROUTER_TIMEOUT_SECONDS : 8,
    ]);
    $elapsedMs = (int)round((microtime(true) - $startedAt) * 1000);
    if (empty($result['success'])) {
        return ['groups' => [], 'valid' => false, 'latency_ms' => $elapsedMs, 'usage' => []];
    }
    $groups = aiParseClassifierGroups($result['text'] ?? '');
    return [
        'groups' => $groups,
        'valid' => !empty($groups),
        'latency_ms' => $elapsedMs,
        'usage' => $result['usage'] ?? [],
    ];
}

function aiLoadKnowledgeGroups(array $groups, $includeCore = true) {
    $definitions = aiKnowledgeDefinitions();
    $baseDir = __DIR__ . '/../knowledge';
    $ordered = $includeCore
        ? array_values(array_unique(array_merge(['core'], $groups)))
        : array_values(array_unique(array_diff($groups, ['core'])));
    $content = [];
    $hashes = [];

    foreach ($ordered as $group) {
        if (!isset($definitions[$group])) {
            continue;
        }
        $path = $baseDir . '/' . $definitions[$group]['file'];
        $raw = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($raw) || trim($raw) === '') {
            continue;
        }
        $content[] = "## Knowledge group: {$group}\n" . trim($raw);
        $hashes[$group] = substr(hash('sha256', $raw), 0, 16);
    }

    return [
        'content' => implode("\n\n", $content),
        'hashes' => $hashes,
    ];
}

function aiBuildRoutedKnowledge($message, array $history = []) {
    $rule = aiRuleRouteKnowledge($message);
    $groups = $rule['groups'];
    $source = 'rule';
    $usage = [];
    $latencyMs = 0;

    if (empty($rule['clear'])) {
        $model = aiModelRouteKnowledge($message, $history);
        $latencyMs = $model['latency_ms'];
        $usage = $model['usage'];
        if (!empty($model['valid'])) {
            $groups = $model['groups'];
            $source = 'model';
        } else {
            $source = 'fallback';
            if (empty($groups)) {
                $groups = ['general-care'];
            }
        }
    }

    if (!empty($rule['emergency'])) {
        $groups = array_values(array_diff($groups, ['emergency-safety']));
        array_unshift($groups, 'emergency-safety');
    }
    $groups = array_slice(array_values(array_unique($groups)), 0, 3);
    if (empty($groups)) {
        $groups = ['general-care'];
        $source = 'fallback';
    }

    // ── 指南寻址器：用章节级寻址替代整篇指南加载 ──
    $guidelineChapters = [];
    $guidelineKnowledge = null;
    $guidelineKey = array_search('guideline-2025', $groups, true);
    if ($guidelineKey !== false) {
        // 从 groups 中移除 guideline-2025，后续单独处理
        unset($groups[$guidelineKey]);
        $groups = array_values($groups);

        // 寻址：根据用户消息精确匹配 2-3 个章节
        $guidelineChapters = aiAddressGuidelineChapters($message, 3);
        $guidelineKnowledge = aiLoadGuidelineChapters($guidelineChapters);
    }

    // 加载常规知识分组
    $knowledge = aiLoadKnowledgeGroups($groups);

    // 合并指南章节到知识内容
    if ($guidelineKnowledge !== null && $guidelineKnowledge['content'] !== '') {
        $knowledge['content'] .= "\n\n" . $guidelineKnowledge['content'];
        foreach ($guidelineKnowledge['hashes'] as $chFile => $chHash) {
            $knowledge['hashes']['guideline:' . $chFile] = $chHash;
        }
        // 将指南章节标题回写到 groups 用于日志
        $groups[] = 'guideline-2025';
    } elseif ($guidelineKey !== false) {
        // 寻址器未命中（极端情况），fallback 加载整篇指南
        $groups[] = 'guideline-2025';
        $fallback = aiLoadKnowledgeGroups(['guideline-2025']);
        $knowledge['content'] .= "\n\n" . $fallback['content'];
        $knowledge['hashes'] = array_merge($knowledge['hashes'], $fallback['hashes']);
    }

    $routeInfo = [
        'source' => $source,
        'groups' => $groups,
        'hashes' => $knowledge['hashes'],
        'latency_ms' => $latencyMs,
        'usage' => $usage,
    ];
    if (!empty($guidelineChapters)) {
        $routeInfo['guideline_chapters'] = array_column($guidelineChapters, 'title');
    }

    error_log('AI knowledge route: ' . aiJsonEncode($routeInfo));

    return [
        'source' => $source,
        'groups' => $groups,
        'content' => $knowledge['content'],
        'hashes' => $knowledge['hashes'],
        'latency_ms' => $latencyMs,
        'usage' => $usage,
    ];
}
