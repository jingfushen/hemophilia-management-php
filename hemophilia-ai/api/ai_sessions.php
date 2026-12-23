<?php

if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}
require_once __DIR__ . '/ai_session_service.php';

header('Cache-Control: no-store, no-cache, must-revalidate');

try {
    $db = getDBConnection();
    aiEnsureTables($db);
    $owner = aiRequirePatientOwner($db);
    aiPurgeDeletedSessions($db);

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $queryAction = trim((string)($_GET['action'] ?? ''));
    $body = in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true) ? getRequestBody() : [];
    $action = trim((string)($body['action'] ?? $queryAction));

    if ($method === 'GET' && ($action === '' || $action === 'list')) {
        $result = aiListSessions(
            $db,
            $owner,
            $_GET['cursor'] ?? '',
            $_GET['limit'] ?? 20
        );
        jsonResponse(true, '会话列表加载成功', $result);
    }

    if ($method === 'GET' && $action === 'get') {
        $session = aiRequireOwnedSession($db, $owner, $_GET['session_id'] ?? '');
        jsonResponse(true, '会话加载成功', ['session' => $session]);
    }

    if ($method === 'GET' && $action === 'messages') {
        $beforeId = isset($_GET['before_id']) && $_GET['before_id'] !== ''
            ? (int)$_GET['before_id']
            : null;
        $result = aiListMessages(
            $db,
            $owner,
            $_GET['session_id'] ?? '',
            $beforeId,
            $_GET['limit'] ?? 50
        );
        jsonResponse(true, '消息加载成功', $result);
    }

    if ($method === 'POST' && ($action === '' || $action === 'create')) {
        $session = aiCreateSession($db, $owner, $body['title'] ?? '新对话');
        http_response_code(201);
        jsonResponse(true, '会话创建成功', ['session' => $session]);
    }

    if (in_array($method, ['PATCH', 'PUT'], true) && $action === 'rename') {
        $session = aiRenameSession(
            $db,
            $owner,
            $body['session_id'] ?? '',
            $body['title'] ?? ''
        );
        jsonResponse(true, '会话标题已更新', ['session' => $session]);
    }

    if ($method === 'DELETE' && ($action === '' || $action === 'delete')) {
        aiSoftDeleteSession($db, $owner, $body['session_id'] ?? '');
        jsonResponse(true, '会话已删除', ['deleted' => true]);
    }

    http_response_code(405);
    jsonResponse(false, '不支持的会话操作');
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    jsonResponse(false, $e->getMessage());
} catch (RuntimeException $e) {
    $code = (int)$e->getCode();
    if (!in_array($code, [403, 404, 409], true)) {
        $code = 400;
    }
    http_response_code($code);
    $messages = [
        'PATIENT_AUTH_REQUIRED' => '仅患者账号可以访问 AI 会话',
        'PATIENT_NOT_FOUND' => '患者账号不存在',
        'AI_SESSION_NOT_FOUND' => '会话不存在或无权访问',
    ];
    jsonResponse(false, $messages[$e->getMessage()] ?? '会话操作失败');
} catch (Throwable $e) {
    error_log('AI sessions API failed: ' . $e->getMessage());
    http_response_code(500);
    jsonResponse(false, '会话服务暂时不可用');
}

