<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once __DIR__ . '/../api/includes/config.php';
require_once __DIR__ . '/../hemophilia-ai/api/ai_session_service.php';

try {
    $db = getDBConnection();
    $deleted = aiPurgeDeletedSessions($db);
    fwrite(STDOUT, sprintf("[%s] purged_ai_sessions=%d\n", date('c'), $deleted));
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, sprintf("[%s] ai_session_purge_failed=%s\n", date('c'), $e->getMessage()));
    exit(1);
}

