<?php
// 留言管理 API 接口

require_once 'config.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch ($method) {
    case 'GET':
        switch ($action) {
            case 'list':
                getMessageList();
                break;

            case 'detail':
                $messageId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
                getMessageDetail($messageId);
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);

        switch ($action) {
            case 'reply':
                $messageId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
                replyMessage($messageId, $data);
                break;

            default:
                jsonResponse(false, null, '未知操作');
        }
        break;

    case 'DELETE':
        $messageId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        deleteMessage($messageId);
        break;

    default:
        jsonResponse(false, null, '不支持的请求方法');
}

// 获取留言列表
function getMessageList() {
    $pdo = getDBConnection();

    $department = isset($_GET['department']) ? $_GET['department'] : '';
    $status = isset($_GET['status']) ? $_GET['status'] : '';

    try {
        $sql = "SELECT pm.*, d.name as doctor_name, dr.reply_content, dr.created_at as reply_time 
                FROM patient_messages pm 
                LEFT JOIN doctor_replies dr ON pm.id = dr.message_id 
                LEFT JOIN doctors d ON dr.doctor_id = d.id 
                WHERE 1=1";
        $params = [];

        if ($department) {
            $sql .= " AND pm.department = ?";
            $params[] = $department;
        }

        if ($status) {
            $sql .= " AND pm.status = ?";
            $params[] = $status;
        }

        $sql .= " ORDER BY pm.created_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $messages = $stmt->fetchAll();

        // 过滤 images 中的 base64 数据，避免列表响应过大
        foreach ($messages as &$msg) {
            $raw = $msg['images'];
            $imgs = $raw ? (is_array($raw) ? $raw : json_decode($raw, true)) : [];
            $url_imgs = [];
            if (is_array($imgs)) {
                foreach ($imgs as $img) {
                    if (is_string($img) && strpos($img, '/uploads/') === 0) {
                        $url_imgs[] = $img;
                    }
                }
            }
            $msg['images'] = $url_imgs;
            $msg['has_images'] = count($imgs) > 0;
        }
        unset($msg);

        jsonResponse(true, $messages);
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取留言列表失败: ' . $e->getMessage());
    }
}

// 获取留言详情
function getMessageDetail($messageId) {
    if (!$messageId) {
        jsonResponse(false, null, '留言ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $stmt = $pdo->prepare("SELECT pm.*, d.name as doctor_name, dr.reply_content, dr.created_at as reply_time 
                              FROM patient_messages pm 
                              LEFT JOIN doctor_replies dr ON pm.id = dr.message_id 
                              LEFT JOIN doctors d ON dr.doctor_id = d.id 
                              WHERE pm.id = ?");
        $stmt->execute([$messageId]);
        $message = $stmt->fetch();

        if ($message) {
            jsonResponse(true, $message);
        } else {
            jsonResponse(false, null, '留言不存在');
        }
    } catch (PDOException $e) {
        jsonResponse(false, null, '获取留言详情失败: ' . $e->getMessage());
    }
}

// 回复留言
function replyMessage($messageId, $data) {
    if (!$messageId) {
        jsonResponse(false, null, '留言ID不能为空');
    }

    if (!isset($data['doctor_id']) || !isset($data['reply_content'])) {
        jsonResponse(false, null, '医生ID和回复内容不能为空');
    }
    $doctorId = trim((string)$data['doctor_id']);
    $replyContent = trim((string)$data['reply_content']);
    if ($doctorId === '' || $replyContent === '') {
        jsonResponse(false, null, '医生ID和回复内容不能为空');
    }

    $pdo = getDBConnection();

    try {
        // 开始事务
        $pdo->beginTransaction();

        $messageStmt = $pdo->prepare("SELECT id, status FROM patient_messages WHERE id = ? FOR UPDATE");
        $messageStmt->execute([$messageId]);
        $message = $messageStmt->fetch(PDO::FETCH_ASSOC);
        if (!$message) {
            $pdo->rollBack();
            jsonResponse(false, null, '留言不存在');
        }
        if ($message['status'] !== 'pending') {
            $pdo->rollBack();
            jsonResponse(false, null, '该留言已回复或不可回复');
        }

        $doctorStmt = $pdo->prepare('SELECT id FROM doctors WHERE id = ? AND status = 1 LIMIT 1');
        $doctorStmt->execute([$doctorId]);
        if (!$doctorStmt->fetchColumn()) {
            $pdo->rollBack();
            jsonResponse(false, null, '回复医生不存在或已禁用');
        }

        // 插入回复
        $replyStmt = $pdo->prepare("INSERT INTO doctor_replies (message_id, doctor_id, reply_content) VALUES (?, ?, ?)");
        $replyStmt->execute([
            $messageId,
            $doctorId,
            $replyContent
        ]);

        // 更新留言状态
        $updateStmt = $pdo->prepare("UPDATE patient_messages SET status = 'replied' WHERE id = ? AND status = 'pending'");
        $updateStmt->execute([$messageId]);
        if ($updateStmt->rowCount() !== 1) {
            throw new RuntimeException('留言状态更新失败');
        }

        $pdo->commit();

        jsonResponse(true, null, '回复成功');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('管理员回复留言失败: ' . $e->getMessage());
        jsonResponse(false, null, '回复失败，该留言可能已被其他医生处理');
    }
}

// 删除留言（含附带图片和DICOM影像）
function deleteMessage($messageId) {
    if (!$messageId) {
        jsonResponse(false, null, '留言ID不能为空');
    }

    $pdo = getDBConnection();

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT images, dicom_batch_id, patient_id FROM patient_messages WHERE id = ? FOR UPDATE");
        $stmt->execute([$messageId]);
        $message = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$message) {
            $pdo->rollBack();
            jsonResponse(false, null, '留言不存在');
        }

        $filesToDelete = [];
        $images = json_decode((string)($message['images'] ?? ''), true);
        if (is_array($images)) $filesToDelete = $images;
        $dicomPatientIds = [(string)$message['patient_id']];
        $patientStmt = $pdo->prepare('SELECT id, phone FROM patients WHERE id = ? OR phone = ? LIMIT 1');
        $patientStmt->execute([$message['patient_id'], $message['patient_id']]);
        $patient = $patientStmt->fetch(PDO::FETCH_ASSOC);
        if ($patient) {
            $dicomPatientIds[] = (string)$patient['id'];
            $dicomPatientIds[] = (string)($patient['phone'] ?? '');
        }
        $dicomPatientIds = array_values(array_unique(array_filter($dicomPatientIds)));
        $dicomPatientPlaceholders = implode(',', array_fill(0, count($dicomPatientIds), '?'));

        $pdo->prepare("DELETE FROM doctor_replies WHERE message_id = ?")->execute([$messageId]);
        try {
            $pdo->prepare("DELETE FROM message_image_uploads WHERE message_id = ?")->execute([$messageId]);
        } catch (Throwable $e) {}
        $pdo->prepare("DELETE FROM patient_messages WHERE id = ?")->execute([$messageId]);

        $deletedDicom = false;
        $dicomBatchId = trim((string)($message['dicom_batch_id'] ?? ''));
        if ($dicomBatchId !== '') {
            $otherStmt = $pdo->prepare("SELECT COUNT(*) FROM patient_messages WHERE dicom_batch_id = ? AND patient_id IN ({$dicomPatientPlaceholders})");
            $otherStmt->execute(array_merge([$dicomBatchId], $dicomPatientIds));
            if ((int)$otherStmt->fetchColumn() === 0) {
                $dicomStmt = $pdo->prepare("SELECT file_path FROM patient_dicom_images WHERE upload_batch_id = ? AND patient_id IN ({$dicomPatientPlaceholders})");
                $dicomStmt->execute(array_merge([$dicomBatchId], $dicomPatientIds));
                $filesToDelete = array_merge($filesToDelete, $dicomStmt->fetchAll(PDO::FETCH_COLUMN));
                $pdo->prepare("DELETE FROM patient_dicom_images WHERE upload_batch_id = ? AND patient_id IN ({$dicomPatientPlaceholders})")
                    ->execute(array_merge([$dicomBatchId], $dicomPatientIds));
                $deletedDicom = true;
            }
        }

        $pdo->commit();

        $deletedFiles = 0;
        foreach (array_unique(array_filter($filesToDelete)) as $filePath) {
            if (deleteAdminMessageFile($filePath)) $deletedFiles++;
        }

        $detail = [];
        if ($deletedFiles > 0) $detail[] = '文件' . $deletedFiles . '个';
        if ($deletedDicom) $detail[] = 'DICOM影像记录';
        $detailStr = !empty($detail) ? '（已清理' . implode('、', $detail) . '）' : '';
        jsonResponse(true, null, '留言删除成功' . $detailStr);

    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('删除留言失败: ' . $e->getMessage());
        jsonResponse(false, null, '删除留言失败，请稍后重试');
    }
}

function deleteAdminMessageFile($path) {
    $path = str_replace('\\', '/', (string)$path);
    $urlPath = parse_url($path, PHP_URL_PATH) ?: $path;
    $relative = ltrim($urlPath, '/');
    if (strpos($relative, 'uploads/messages/') !== 0 && strpos($relative, 'uploads/dicom/') !== 0) return false;
    $base = realpath(__DIR__ . '/../../uploads');
    $target = realpath(__DIR__ . '/../../' . $relative);
    if (!$base || !$target || strpos($target, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($target)) return false;
    return @unlink($target);
}
