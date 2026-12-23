<?php

/**
 * AI 工具时间解析。
 *
 * 关键约束：只在用户和模型都没有提供时间时使用当前时间；一旦提供了
 * injection_time，就必须保留该时间，解析失败时返回 null，禁止静默改成现在。
 */

function userMessageHasExplicitTime($text) {
    $text = trim((string)$text);
    if ($text === '') return false;

    $patterns = [
        '/\d{4}[-\/年]\d{1,2}[-\/月]\d{1,2}/u',
        '/\d{1,2}[:：]\d{1,2}/u',
        '/\d{1,2}[时点](\d{1,2}[分]?|半|过\d{1,2})?/u',
        '/\d{1,2}月\d{1,2}[日号]/u',
        '/昨天|前天|今天|明天|今晚|明晚|昨晚|前晚|刚刚|刚才|现在|当前时间|此刻/u',
        '/周[一二三四五六日天]|星期[一二三四五六日天]/u',
        '/早上|上午|中午|下午|晚上|凌晨/u',
        '/\d+\s*(小时|分钟|天)[前后]/u',
        '/yesterday|today|tomorrow|ago|last\s+|next\s+/i',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $text)) return true;
    }
    return false;
}

function normalizeDateTimeString($value) {
    $raw = trim((string)$value);
    if ($raw === '') return null;

    $s = str_replace(['T', '：'], [' ', ':'], $raw);
    $s = preg_replace('/\s+/', ' ', $s);
    if (!is_string($s)) return null;
    $s = trim($s);

    // 先处理中文时段，避免后续把“点/时”替换后丢失上午/下午语义。
    $s = preg_replace_callback(
        '/(凌晨|早上|上午|中午|下午|晚上)\s*(\d{1,2})(?:[点时:]\s*(\d{1,2})\s*分?|[点时]\s*(半|过\s*\d{1,2})?)?/u',
        function($match) {
            $period = $match[1];
            $hour = intval($match[2]);
            $minute = 0;
            if (!empty($match[3])) {
                $minute = intval($match[3]);
            } elseif (!empty($match[4])) {
                $tail = preg_replace('/\s+/u', '', $match[4]);
                $minute = $tail === '半' ? 30 : intval(str_replace('过', '', $tail));
            }
            if (in_array($period, ['中午', '下午', '晚上'], true) && $hour < 12) {
                $hour += 12;
            } elseif ($period === '凌晨' && $hour === 12) {
                $hour = 0;
            }
            return sprintf('%02d:%02d', $hour, $minute);
        },
        $s
    );
    if (!is_string($s)) return null;

    $s = preg_replace('/(\d{1,2})[点时]\s*半/u', '$1:30', $s);
    $s = preg_replace('/(\d{1,2})[点时]\s*过\s*(\d{1,2})/u', '$1:$2', $s);
    $s = preg_replace('/(\d{1,2})[点时]\s*(\d{1,2})\s*分?/u', '$1:$2', $s);
    $s = preg_replace('/(\d{1,2})[点时]/u', '$1:00', $s);
    $s = preg_replace('/(\d{4})年(\d{1,2})月(\d{1,2})[日号]?/u', '$1-$2-$3', $s);

    $relativeMap = [
        '前天' => '2 days ago',
        '昨天' => 'yesterday',
        '今天' => 'today',
        '明天' => 'tomorrow',
        '刚刚' => 'now',
        '刚才' => 'now',
        '当前时间' => 'now',
        '现在' => 'now',
        '此刻' => 'now',
    ];
    $s = strtr($s, $relativeMap);
    $s = preg_replace('/\s+/', ' ', $s);
    if (!is_string($s)) return null;
    $s = trim($s);

    if (preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', $s)) {
        $s .= ' 00:00:00';
    } elseif (preg_match('/^\d{4}\/\d{1,2}\/\d{1,2}$/', $s)) {
        $s .= ' 00:00:00';
    }

    $timestamp = strtotime($s);
    if ($timestamp === false) return null;
    return date('Y-m-d H:i:s', $timestamp);
}

function resolveInjectionTime($candidate, $userMessage = '') {
    $rawCandidate = trim((string)$candidate);
    if ($rawCandidate !== '') {
        return normalizeDateTimeString($rawCandidate);
    }

    // 用户明确说了时间但模型没有传出参数时，宁可让本次工具调用失败并重试，
    // 也不能把一条历史注射错误写成当前时间。
    if (userMessageHasExplicitTime($userMessage)) {
        return null;
    }

    return date('Y-m-d H:i:s');
}
