<?php
/**
 * 指南章节寻址器
 *
 * 对用户消息进行关键词评分，精确匹配 2-3 个相关章节，
 * 加载原文内容注入 AI 上下文，避免加载整篇 57KB 指南。
 *
 * 章节来源于 PDF 原文拆分，保留全部原始文本，未做任何压缩。
 */

define('GUIDELINE_CHAPTERS_DIR', __DIR__ . '/../knowledge/guidelines/chapters');

/**
 * 章节索引：文件名 → { 标题, 关键词 }
 * 按原文 7 大领域 + 细分药物拆分，共 11 个章节文件
 */
function aiGuidelineChapterIndex() {
    return [
        '01-background-principles.md' => [
            'title'    => '指南背景与治疗原则',
            'keywords' => [
                '指南', '血友病', '定义', '概述', '背景', '原则',
                '治疗原则', '分级诊疗', '多学科', 'MDT', '综合关怀',
                '家庭治疗', '自我注射', '并存病', '糖尿病', '高血压',
                '肌肉注射', '阿司匹林', 'COX-2', '对乙酰氨基酚', 'NSAID',
                '女性血友病', '携带者', 'delphi', '推荐强度',
            ],
        ],
        '02-replacement-therapy.md' => [
            'title'    => '替代治疗（临时+规律）',
            'keywords' => [
                '替代治疗', '按需治疗', 'on-demand', 'ondemand', '临时替代',
                '规律替代', '预防治疗', 'prophylaxis', 'prophylactic',
                '凝血因子', 'FVIII', 'FⅧ', 'FIX', 'FⅨ', '八因子', '九因子',
                '半衰期', 'SHL', '标准半衰期', 'EHL', '延长半衰期', '长效',
                'PK', '药代动力学', '药代', '个体化', '谷水平', '谷值', 'trough',
                '回收率', '增量回收率', '曲线下面积',
                'rFⅧFc', 'Fc融合', 'VWF-XTEN', 'BIVV001', 'PEG',
                '大剂量', '中剂量', '小剂量', '低剂量', 'IU/kg',
                '每周', '隔日', '清晨', '输注', '注射频率',
                '初级规律', '次级规律', '三级规律', '靶关节',
                '剂量计算', '活性提高', '目标活性', '关节保护',
                '围手术', '围术期', '康复期', '冷沉淀', '新鲜冰冻血浆', 'PCC',
            ],
        ],
        '03-non-factor-emicizumab.md' => [
            'title'    => '艾美赛珠单抗（Emicizumab）',
            'keywords' => [
                '艾美赛珠', 'emicizumab', 'hemlibra', '艾美赛珠单抗',
                '双特异性抗体', 'bispecific', '双抗', 'FⅧa模拟',
                '桥接', 'FⅨa', 'FⅩ', 'FⅧ模拟', 'FVIII模拟',
                'HAVEN', '皮下注射', '非因子', '非因子类',
                '负荷剂量', '3mg', '3 mg', '1.5mg', '1.5 mg', '6mg', '6 mg',
                '负荷期', '维持期', '每周1次', '每2周', '每4周',
                'APTT', '发色底物', '牛源性', '等效FⅧ',
                '突破性出血', '减量', '真实世界',
            ],
        ],
        '04-non-factor-mim8.md' => [
            'title'    => 'Mim8（Denecimig）',
            'keywords' => [
                'mim8', 'denecimig', 'mim', 'Mim8',
                '新一代', '下一代双抗', 'FRONTIER', 'FRONTIER1',
                'FⅧa模拟物', 'IgG4', '每月给药',
            ],
        ],
        '05-non-factor-fitusiran.md' => [
            'title'    => 'Fitusiran（抗AT制剂）',
            'keywords' => [
                'fitusiran', 'siRNA', 'RNA干扰', 'RNAi', '小干扰RNA',
                '抗凝血酶', 'antithrombin', 'AT活性', 'AT降低', 'AT',
                'ATLAS', 'ATLAS-INH', 'ATLAS-OLE',
                '每2月', '每两个月', '每2个月', '50mg', '50 mg',
                'FDA', '批准',
            ],
        ],
        '06-non-factor-concizumab.md' => [
            'title'    => 'Concizumab（抗TFPI制剂）',
            'keywords' => [
                'concizumab', 'TFPI', '组织因子途径', '组织因子抑制物',
                'Kunitz', 'K1', 'K2', '外源性凝血',
                'IgG4', '每日', '抑制剂',
            ],
        ],
        '07-non-factor-marstacimab.md' => [
            'title'    => '马塔西单抗（Marstacimab）',
            'keywords' => [
                '马塔西单抗', 'marstacimab', 'hympavzi',
                '马塔西', '保护期', '保护状态', '168小时', '7天',
                '300mg', '300 mg', '150mg', '150 mg', '负荷剂量',
                'TGA', '血栓弹力图', 'CWA', '血块波形', '凝血酶生成',
                'anti-TFPI', 'TFPI活性', 'TFPI抗原',
                '易栓症', '血栓',
            ],
        ],
        '08-gene-therapy-other-drugs.md' => [
            'title'    => '基因治疗与其他药物',
            'keywords' => [
                '基因治疗', '基因疗法', 'gene therapy', 'AAV',
                '腺相关病毒', '载体', '肝细胞', '中和抗体',
                'roctavian', 'hemgenix', 'beqvez',
                'valoctocogene', 'etranacogene', 'fidanacogene',
                'DDAVP', '去氨加压素', '弥凝', '氨甲环酸', '抗纤溶',
                '6-氨基己酸', '止血芳酸',
                '插入诱变', '免疫抑制剂', '衣壳', '免疫反应',
            ],
        ],
        '09-complications-management.md' => [
            'title'    => '并发症管理与物理康复',
            'keywords' => [
                '物理治疗', '康复', '康复训练', '制动', '冰敷',
                '抑制物', 'inhibitor', '抗体', 'ITI', '免疫耐受',
                '免疫耐受诱导', 'tolerance', 'bethesda', 'BU',
                'rFⅦa', '诺其', 'aPCC', 'FEIBA', '旁路',
                '关节病', '血友病性关节病', '滑膜炎', '软骨', '骨质破坏', '关节畸形',
                '假瘤', '血友病性假瘤', '囊性包裹', '血肿',
                '血液传播', '病毒感染', 'HIV', '丙肝', '乙肝',
                '口腔', '刷牙', '拔牙', '牙科', '牙龈', '牙周',
                '龋齿', '洗牙', '含氟牙膏', '氯己定', '巴氏刷牙',
                '血栓', '动脉血栓', '静脉血栓', 'VTE',
            ],
        ],
        '10-joint-assessment.md' => [
            'title'    => '关节评估、生活质量与疫苗接种',
            'keywords' => [
                '关节评估', '关节功能', '关节超声', '影像学',
                'HEAD-US', 'headus', 'HEAD-US-C',
                '超声评分', '超声评估', 'Doppler', 'MRI', '磁共振',
                'X线', '含铁血黄素', '滑膜增生', '软骨异常',
                'HJHS', 'HAL', 'CHO-KLAT', 'SF-6D',
                '生活质量', '活动列表', '评估量表',
                '疫苗', '接种', '预防接种', '免疫接种',
                '冰敷', '按压', '针头', '皮下注射',
            ],
        ],
        '99-references.md' => [
            'title'    => '参考文献（1-49）',
            'keywords' => [
                '参考文献', 'reference', '文献', '引用',
                '中华血液学杂志', 'DOI',
            ],
        ],
    ];
}

/**
 * 对用户消息评分，返回匹配的章节列表（按相关度降序）
 *
 * @param string $message 用户消息
 * @param int    $maxChapters 最多返回的章节数
 * @return array [[filename, title, score], ...]
 */
function aiAddressGuidelineChapters($message, $maxChapters = 3) {
    $index = aiGuidelineChapterIndex();
    $normalized = mb_strtolower(trim((string)$message), 'UTF-8');

    // Exclude references from normal routing (only include by explicit request)
    unset($index['99-references.md']);

    $scores = [];
    foreach ($index as $filename => $def) {
        $score = 0;
        foreach ($def['keywords'] as $keyword) {
            $kw = mb_strtolower($keyword, 'UTF-8');
            if ($kw !== '' && mb_strpos($normalized, $kw) !== false) {
                $score++;
            }
        }
        if ($score > 0) {
            $scores[$filename] = [
                'filename' => $filename,
                'title'    => $def['title'],
                'score'    => $score,
            ];
        }
    }

    // 按得分降序
    uasort($scores, function($a, $b) {
        return $b['score'] - $a['score'];
    });

    $picked = array_slice(array_values($scores), 0, $maxChapters);

    // 无命中时的 fallback：替代治疗 + 治疗原则
    if (empty($picked)) {
        $fallback = ['02-replacement-therapy.md', '01-background-principles.md'];
        $result = [];
        foreach ($fallback as $fn) {
            if (isset($index[$fn])) {
                $result[] = [
                    'filename' => $fn,
                    'title'    => $index[$fn]['title'],
                    'score'    => 0,
                ];
            }
        }
        return $result;
    }

    return $picked;
}

/**
 * 加载指定章节文件内容
 *
 * @param array $chapters 由 aiAddressGuidelineChapters 返回
 * @return array ['content' => string, 'hashes' => [], 'titles' => []]
 */
function aiLoadGuidelineChapters(array $chapters) {
    $baseDir = GUIDELINE_CHAPTERS_DIR;
    $blocks = [];
    $hashes = [];
    $titles = [];

    foreach ($chapters as $ch) {
        $filename = $ch['filename'] ?? '';
        if ($filename === '') continue;

        $path = $baseDir . '/' . $filename;
        if (!is_file($path)) continue;

        $raw = file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') continue;

        $title = $ch['title'] ?? $filename;
        $blocks[] = trim($raw);
        $hashes[$filename] = substr(hash('sha256', $raw), 0, 16);
        $titles[] = $title;
    }

    return [
        'content' => implode("\n\n", $blocks),
        'hashes'  => $hashes,
        'titles'  => $titles,
    ];
}
