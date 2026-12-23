<?php

/**
 * Patient AI session persistence, ownership and context utilities.
 *
 * This file intentionally does not emit HTTP responses. Callers are responsible
 * for selecting JSON or SSE response formats.
 */

function aiEnsureTables(PDO $db) {
    static $ready = false;
    if ($ready) {
        return;
    }

    $db->exec("
        CREATE TABLE IF NOT EXISTS ai_sessions (
            id CHAR(36) NOT NULL,
            owner_user_id VARCHAR(100) NOT NULL,
            owner_login_type VARCHAR(20) NOT NULL,
            title VARCHAR(100) NOT NULL DEFAULT '新对话',
            summary MEDIUMTEXT NULL,
            summary_through_message_id BIGINT UNSIGNED NULL,
            status ENUM('active','deleted') NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            deleted_at DATETIME NULL,
            PRIMARY KEY (id),
            KEY idx_ai_sessions_owner_updated (owner_user_id, owner_login_type, status, updated_at),
            KEY idx_ai_sessions_deleted_at (deleted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS ai_messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            session_id CHAR(36) NOT NULL,
            role ENUM('user','assistant','tool') NOT NULL,
            content LONGTEXT NULL,
            status ENUM('generating','completed','failed') NOT NULL DEFAULT 'completed',
            attachments_json JSON NULL,
            tool_metadata_json JSON NULL,
            route_source VARCHAR(20) NULL,
            route_groups_json JSON NULL,
            knowledge_hashes_json JSON NULL,
            model_usage_json JSON NULL,
            error_message VARCHAR(500) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_ai_messages_session_id (session_id, id),
            KEY idx_ai_messages_session_status (session_id, status, id),
            CONSTRAINT fk_ai_messages_session
                FOREIGN KEY (session_id) REFERENCES ai_sessions (id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $ready = true;
}

function aiUuidV4() {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function aiJsonEncode($value) {
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $json === false ? null : $json;
}

function aiRequirePatientOwner(PDO $db) {
    $auth = function_exists('getCurrentAuthContext') ? getCurrentAuthContext() : null;
    if (!$auth || ($auth['login_type'] ?? '') !== 'patient') {
        throw new RuntimeException('PATIENT_AUTH_REQUIRED', 403);
    }

    $ownerId = trim((string)($auth['user_id'] ?? ''));
    if ($ownerId === '') {
        throw new RuntimeException('PATIENT_AUTH_REQUIRED', 403);
    }

    $stmt = $db->prepare('SELECT * FROM patients WHERE id = ? OR phone = ? LIMIT 1');
    $stmt->execute([$ownerId, $ownerId]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$patient) {
        throw new RuntimeException('PATIENT_NOT_FOUND', 404);
    }

    return [
        'user_id' => $ownerId,
        'login_type' => 'patient',
        'patient' => $patient,
    ];
}

function aiSessionTitleFromMessage($message) {
    $title = trim(preg_replace('/\[(?:用户上传的图片|用户上传了一张图片)[^\]]*\]/u', '', (string)$message));
    $title = preg_replace('/\s+/u', ' ', $title);
    if ($title === '') {
        return '图片咨询';
    }
    if (function_exists('mb_substr')) {
        $short = mb_substr($title, 0, 28, 'UTF-8');
        return mb_strlen($title, 'UTF-8') > 28 ? $short . '…' : $short;
    }
    return strlen($title) > 72 ? substr($title, 0, 72) . '…' : $title;
}

function aiCreateSession(PDO $db, array $owner, $title = '新对话') {
    aiEnsureTables($db);
    $id = aiUuidV4();
    $cleanTitle = trim((string)$title);
    if ($cleanTitle === '') {
        $cleanTitle = '新对话';
    }
    if (function_exists('mb_substr')) {
        $cleanTitle = mb_substr($cleanTitle, 0, 100, 'UTF-8');
    } else {
        $cleanTitle = substr($cleanTitle, 0, 100);
    }

    $stmt = $db->prepare("
        INSERT INTO ai_sessions
            (id, owner_user_id, owner_login_type, title, status, created_at, updated_at)
        VALUES (?, ?, ?, ?, 'active', NOW(), NOW())
    ");
    $stmt->execute([$id, $owner['user_id'], $owner['login_type'], $cleanTitle]);
    return aiGetOwnedSession($db, $owner, $id);
}

function aiGetOwnedSession(PDO $db, array $owner, $sessionId, $includeDeleted = false) {
    aiEnsureTables($db);
    $sql = "
        SELECT id, title, summary, summary_through_message_id, status,
               created_at, updated_at, deleted_at
        FROM ai_sessions
        WHERE id = ? AND owner_user_id = ? AND owner_login_type = ?
    ";
    if (!$includeDeleted) {
        $sql .= " AND status = 'active' AND deleted_at IS NULL";
    }
    $sql .= ' LIMIT 1';

    $stmt = $db->prepare($sql);
    $stmt->execute([(string)$sessionId, $owner['user_id'], $owner['login_type']]);
    $session = $stmt->fetch(PDO::FETCH_ASSOC);
    return $session ?: null;
}

function aiRequireOwnedSession(PDO $db, array $owner, $sessionId) {
    $session = aiGetOwnedSession($db, $owner, $sessionId);
    if (!$session) {
        throw new RuntimeException('AI_SESSION_NOT_FOUND', 404);
    }
    return $session;
}

function aiEncodeSessionCursor(array $session) {
    $payload = aiJsonEncode([
        'updated_at' => (string)$session['updated_at'],
        'id' => (string)$session['id'],
    ]);
    return rtrim(strtr(base64_encode((string)$payload), '+/', '-_'), '=');
}

function aiDecodeSessionCursor($cursor) {
    $cursor = trim((string)$cursor);
    if ($cursor === '') {
        return null;
    }
    $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data) || empty($data['updated_at']) || empty($data['id'])) {
        return null;
    }
    return $data;
}

function aiListSessions(PDO $db, array $owner, $cursor = '', $limit = 20) {
    aiEnsureTables($db);
    $limit = max(1, min(50, (int)$limit));
    $decoded = aiDecodeSessionCursor($cursor);

    $params = [$owner['user_id'], $owner['login_type']];
    $whereCursor = '';
    if ($decoded) {
        $whereCursor = ' AND (s.updated_at < ? OR (s.updated_at = ? AND s.id < ?))';
        $params[] = $decoded['updated_at'];
        $params[] = $decoded['updated_at'];
        $params[] = $decoded['id'];
    }

    $sql = "
        SELECT s.id, s.title, s.created_at, s.updated_at,
               (
                   SELECT LEFT(m.content, 160)
                   FROM ai_messages m
                   WHERE m.session_id = s.id AND m.status = 'completed'
                   ORDER BY m.id DESC LIMIT 1
               ) AS preview,
               (
                   SELECT COUNT(*)
                   FROM ai_messages mc
                   WHERE mc.session_id = s.id AND mc.status = 'completed'
               ) AS message_count
        FROM ai_sessions s
        WHERE s.owner_user_id = ?
          AND s.owner_login_type = ?
          AND s.status = 'active'
          AND s.deleted_at IS NULL
          {$whereCursor}
        ORDER BY s.updated_at DESC, s.id DESC
        LIMIT " . ($limit + 1);

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $hasMore = count($rows) > $limit;
    if ($hasMore) {
        $rows = array_slice($rows, 0, $limit);
    }
    foreach ($rows as &$row) {
        $row['message_count'] = (int)$row['message_count'];
    }
    unset($row);

    return [
        'items' => $rows,
        'next_cursor' => $hasMore && !empty($rows) ? aiEncodeSessionCursor(end($rows)) : null,
    ];
}

function aiRenameSession(PDO $db, array $owner, $sessionId, $title) {
    aiRequireOwnedSession($db, $owner, $sessionId);
    $title = trim((string)$title);
    if ($title === '') {
        throw new InvalidArgumentException('会话标题不能为空');
    }
    if (function_exists('mb_substr')) {
        $title = mb_substr($title, 0, 100, 'UTF-8');
    } else {
        $title = substr($title, 0, 100);
    }
    $stmt = $db->prepare("
        UPDATE ai_sessions
        SET title = ?, updated_at = NOW()
        WHERE id = ? AND owner_user_id = ? AND owner_login_type = ?
          AND status = 'active' AND deleted_at IS NULL
    ");
    $stmt->execute([$title, $sessionId, $owner['user_id'], $owner['login_type']]);
    return aiGetOwnedSession($db, $owner, $sessionId);
}

function aiSoftDeleteSession(PDO $db, array $owner, $sessionId) {
    aiRequireOwnedSession($db, $owner, $sessionId);
    $stmt = $db->prepare("
        UPDATE ai_sessions
        SET status = 'deleted', deleted_at = NOW(), updated_at = NOW()
        WHERE id = ? AND owner_user_id = ? AND owner_login_type = ?
          AND status = 'active' AND deleted_at IS NULL
    ");
    $stmt->execute([$sessionId, $owner['user_id'], $owner['login_type']]);
    return $stmt->rowCount() > 0;
}

function aiPurgeDeletedSessions(PDO $db) {
    aiEnsureTables($db);
    $stmt = $db->prepare("
        DELETE FROM ai_sessions
        WHERE status = 'deleted'
          AND deleted_at IS NOT NULL
          AND deleted_at < DATE_SUB(NOW(), INTERVAL 30 DAY)
        LIMIT 500
    ");
    $stmt->execute();
    return $stmt->rowCount();
}

function aiListMessages(PDO $db, array $owner, $sessionId, $beforeId = null, $limit = 50) {
    $session = aiRequireOwnedSession($db, $owner, $sessionId);
    $limit = max(1, min(100, (int)$limit));
    $params = [$sessionId];
    $beforeSql = '';
    if ($beforeId !== null && (int)$beforeId > 0) {
        $beforeSql = ' AND id < ?';
        $params[] = (int)$beforeId;
    }

    $stmt = $db->prepare("
        SELECT id, role, content, status, attachments_json, tool_metadata_json,
               route_source, route_groups_json, created_at
        FROM ai_messages
        WHERE session_id = ?
          AND status = 'completed'
          {$beforeSql}
        ORDER BY id DESC
        LIMIT " . ($limit + 1));
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $hasMore = count($rows) > $limit;
    if ($hasMore) {
        $rows = array_slice($rows, 0, $limit);
    }
    $rows = array_reverse($rows);
    foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['attachments'] = $row['attachments_json']
            ? (json_decode($row['attachments_json'], true) ?: [])
            : [];
        $row['tool_metadata'] = $row['tool_metadata_json']
            ? (json_decode($row['tool_metadata_json'], true) ?: [])
            : [];
        $row['route_groups'] = $row['route_groups_json']
            ? (json_decode($row['route_groups_json'], true) ?: [])
            : [];
        unset($row['attachments_json'], $row['tool_metadata_json'], $row['route_groups_json']);
    }
    unset($row);

    return [
        'session' => $session,
        'items' => $rows,
        'next_before_id' => $hasMore && !empty($rows) ? (int)$rows[0]['id'] : null,
    ];
}

function aiAcquireSessionLock(PDO $db, $sessionId, $timeoutSeconds = 1) {
    $name = 'ai_sess_' . substr(hash('sha256', (string)$sessionId), 0, 48);
    $stmt = $db->prepare('SELECT GET_LOCK(?, ?)');
    $stmt->execute([$name, max(0, (int)$timeoutSeconds)]);
    return (int)$stmt->fetchColumn() === 1;
}

function aiReleaseSessionLock(PDO $db, $sessionId) {
    try {
        $name = 'ai_sess_' . substr(hash('sha256', (string)$sessionId), 0, 48);
        $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([$name]);
    } catch (Throwable $e) {
        error_log('AI session lock release failed: ' . $e->getMessage());
    }
}

function aiInsertUserMessage(PDO $db, $sessionId, $content, array $attachments = []) {
    $stmt = $db->prepare("
        INSERT INTO ai_messages
            (session_id, role, content, status, attachments_json, created_at, updated_at)
        VALUES (?, 'user', ?, 'completed', ?, NOW(), NOW())
    ");
    $stmt->execute([$sessionId, (string)$content, aiJsonEncode(array_values($attachments))]);
    $messageId = (int)$db->lastInsertId();
    $db->prepare('UPDATE ai_sessions SET updated_at = NOW() WHERE id = ?')->execute([$sessionId]);
    return $messageId;
}

function aiInsertAssistantPlaceholder(PDO $db, $sessionId, array $route) {
    $stmt = $db->prepare("
        INSERT INTO ai_messages
            (session_id, role, content, status, route_source, route_groups_json,
             knowledge_hashes_json, created_at, updated_at)
        VALUES (?, 'assistant', '', 'generating', ?, ?, ?, NOW(), NOW())
    ");
    $stmt->execute([
        $sessionId,
        $route['source'] ?? 'fallback',
        aiJsonEncode($route['groups'] ?? []),
        aiJsonEncode($route['hashes'] ?? []),
    ]);
    return (int)$db->lastInsertId();
}

function aiCompleteAssistantMessage(
    PDO $db,
    $assistantMessageId,
    $content,
    array $toolMetadata = [],
    array $usage = []
) {
    $stmt = $db->prepare("
        UPDATE ai_messages
        SET content = ?, status = 'completed', tool_metadata_json = ?,
            model_usage_json = ?, error_message = NULL, updated_at = NOW()
        WHERE id = ? AND status = 'generating'
    ");
    $stmt->execute([
        (string)$content,
        aiJsonEncode($toolMetadata),
        aiJsonEncode($usage),
        (int)$assistantMessageId,
    ]);
}

function aiFailAssistantMessage(PDO $db, $assistantMessageId, $partialContent, $errorMessage, array $usage = []) {
    $stmt = $db->prepare("
        UPDATE ai_messages
        SET content = ?, status = 'failed', model_usage_json = ?,
            error_message = ?, updated_at = NOW()
        WHERE id = ? AND status = 'generating'
    ");
    $stmt->execute([
        (string)$partialContent,
        aiJsonEncode($usage),
        substr((string)$errorMessage, 0, 500),
        (int)$assistantMessageId,
    ]);
}

function aiAutotitleSession(PDO $db, array $owner, $sessionId, $userMessage) {
    $stmt = $db->prepare("
        SELECT title,
               (SELECT COUNT(*) FROM ai_messages WHERE session_id = ai_sessions.id AND role = 'user') AS user_count
        FROM ai_sessions
        WHERE id = ? AND owner_user_id = ? AND owner_login_type = ?
        LIMIT 1
    ");
    $stmt->execute([$sessionId, $owner['user_id'], $owner['login_type']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)$row['user_count'] !== 1 || $row['title'] !== '新对话') {
        return $row['title'] ?? '新对话';
    }
    $title = aiSessionTitleFromMessage($userMessage);
    $db->prepare('UPDATE ai_sessions SET title = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$title, $sessionId]);
    return $title;
}

function aiExtractModelText($content) {
    if (is_string($content)) {
        return trim($content);
    }
    if (!is_array($content)) {
        return '';
    }
    $out = '';
    foreach ($content as $part) {
        if (is_array($part) && ($part['type'] ?? '') === 'text') {
            $out .= (string)($part['text'] ?? '');
        }
    }
    return trim($out);
}

function aiCallTextModel(array $messages, array $options = []) {
    $apiKey = function_exists('getDeepSeekApiKey') ? getDeepSeekApiKey() : (getenv('DEEPSEEK_API_KEY') ?: '');
    if (trim((string)$apiKey) === '') {
        return ['success' => false, 'message' => 'API key not configured'];
    }
    $apiBase = function_exists('getDeepSeekApiBase')
        ? rtrim(getDeepSeekApiBase(), '/')
        : 'https://api.deepseek.com';
    $model = $options['model']
        ?? (defined('AI_ROUTER_MODEL') ? AI_ROUTER_MODEL : (function_exists('getDeepSeekModel') ? getDeepSeekModel() : 'deepseek-chat'));
    $timeout = max(3, (int)($options['timeout'] ?? 10));
    $body = [
        'model' => $model,
        'messages' => $messages,
        'temperature' => (float)($options['temperature'] ?? 0.1),
        'max_tokens' => max(64, (int)($options['max_tokens'] ?? 600)),
        'stream' => false,
    ];

    $ch = curl_init($apiBase . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if (function_exists('applyCurlCaInfo')) {
        applyCurlCaInfo($ch);
    }
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($error !== '' || $httpCode !== 200) {
        return ['success' => false, 'message' => $error !== '' ? $error : ('HTTP ' . $httpCode)];
    }
    $decoded = json_decode((string)$raw, true);
    $content = $decoded['choices'][0]['message']['content'] ?? '';
    $text = aiExtractModelText($content);
    if ($text === '') {
        return ['success' => false, 'message' => 'empty model response'];
    }
    return [
        'success' => true,
        'text' => $text,
        'usage' => is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [],
    ];
}

function aiTextLength($text) {
    return function_exists('mb_strlen')
        ? mb_strlen((string)$text, 'UTF-8')
        : strlen((string)$text);
}

function aiLimitText($text, $maxChars) {
    $text = trim((string)$text);
    if (aiTextLength($text) <= $maxChars) {
        return $text;
    }
    return function_exists('mb_substr')
        ? mb_substr($text, 0, $maxChars, 'UTF-8')
        : substr($text, 0, $maxChars);
}

function aiGenerateRollingSummary($previousSummary, array $messages) {
    $transcript = '';
    foreach ($messages as $message) {
        $label = ($message['role'] ?? '') === 'assistant' ? '助手' : '用户';
        $content = aiLimitText($message['content'] ?? '', 1800);
        $transcript .= $label . '：' . $content . "\n";
        if (strlen($transcript) > 60000) {
            break;
        }
    }

    $maxChars = defined('AI_SUMMARY_MAX_CHARS') ? AI_SUMMARY_MAX_CHARS : 1200;
    $prompt = "请把以下患者 AI 会话压缩成连续记忆。必须保留：用户目标、已经确认的医学事实、"
        . "工具执行结果、未解决问题和安全风险。不得补充不存在的信息，不得输出患者姓名、电话等身份信息。"
        . "仅输出中文摘要，最多 {$maxChars} 个中文字符。\n\n"
        . "已有摘要：\n" . ($previousSummary !== '' ? $previousSummary : '无') . "\n\n"
        . "新增对话：\n" . $transcript;
    $result = aiCallTextModel([
        ['role' => 'system', 'content' => '你是医疗对话上下文压缩器，只做事实性摘要。'],
        ['role' => 'user', 'content' => $prompt],
    ], [
        'temperature' => 0.0,
        'max_tokens' => 1200,
        'timeout' => 20,
    ]);

    if (!empty($result['success'])) {
        return [
            'summary' => aiLimitText($result['text'], $maxChars),
            'usage' => $result['usage'] ?? [],
            'source' => 'model',
        ];
    }

    $fallback = trim($previousSummary . "\n" . $transcript);
    return [
        'summary' => aiLimitText($fallback, $maxChars),
        'usage' => [],
        'source' => 'fallback',
    ];
}

function aiPrepareSessionContext(PDO $db, array $session, $currentUserMessageId) {
    $sessionId = $session['id'];
    $limit = defined('AI_HISTORY_MESSAGE_LIMIT') ? AI_HISTORY_MESSAGE_LIMIT : 20;
    $charBudget = defined('AI_CONTEXT_CHAR_BUDGET') ? AI_CONTEXT_CHAR_BUDGET : 18000;
    $summaryThrough = (int)($session['summary_through_message_id'] ?? 0);

    $stmt = $db->prepare("
        SELECT id, role, content
        FROM ai_messages
        WHERE session_id = ?
          AND id < ?
          AND status = 'completed'
          AND role IN ('user','assistant')
        ORDER BY id DESC
        LIMIT 200
    ");
    $stmt->execute([$sessionId, (int)$currentUserMessageId]);
    $newestFirst = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $recent = [];
    $recentChars = 0;
    foreach ($newestFirst as $row) {
        $rowChars = aiTextLength($row['content'] ?? '');
        if (!empty($recent) && (count($recent) >= $limit || ($recentChars + $rowChars) > $charBudget)) {
            continue;
        }
        $recent[] = $row;
        $recentChars += $rowChars;
    }
    $recent = array_reverse($recent);
    $oldestRecentId = !empty($recent) ? (int)$recent[0]['id'] : (int)$currentUserMessageId;

    $olderStmt = $db->prepare("
        SELECT id, role, content
        FROM ai_messages
        WHERE session_id = ?
          AND id > ?
          AND id < ?
          AND status = 'completed'
          AND role IN ('user','assistant')
        ORDER BY id ASC
        LIMIT 200
    ");
    $olderStmt->execute([$sessionId, $summaryThrough, $oldestRecentId]);
    $older = $olderStmt->fetchAll(PDO::FETCH_ASSOC);
    $summaryUsage = [];
    if (!empty($older)) {
        $summaryResult = aiGenerateRollingSummary((string)($session['summary'] ?? ''), $older);
        $lastSummarizedId = (int)end($older)['id'];
        $db->prepare("
            UPDATE ai_sessions
            SET summary = ?, summary_through_message_id = ?, updated_at = NOW()
            WHERE id = ?
        ")->execute([$summaryResult['summary'], $lastSummarizedId, $sessionId]);
        $session['summary'] = $summaryResult['summary'];
        $session['summary_through_message_id'] = $lastSummarizedId;
        $summaryUsage = $summaryResult['usage'] ?? [];
    }

    $history = [];
    foreach ($recent as $row) {
        $history[] = [
            'role' => $row['role'],
            'content' => (string)$row['content'],
        ];
    }

    return [
        'summary' => trim((string)($session['summary'] ?? '')),
        'history' => $history,
        'summary_usage' => $summaryUsage,
    ];
}

function aiMergeUsage(array $base, array $incoming) {
    foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $key) {
        if (isset($incoming[$key]) && is_numeric($incoming[$key])) {
            $base[$key] = (int)($base[$key] ?? 0) + (int)$incoming[$key];
        }
    }
    return $base;
}
