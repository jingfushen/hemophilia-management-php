<?php
/**
 * 初始化DICOM功能 - 添加字段和修复数据
 * 访问: http://localhost/api/init_dicom.php
 */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';

$auth = authenticateRequest();
if (!$auth || ($auth['login_type'] ?? '') !== 'admin') {
    http_response_code(403);
    jsonResponse(false, '仅管理员可初始化 DICOM 功能');
}

try {
    $db = getDBConnection();
    $results = [];
    
    // 1. 检查并添加 dicom_batch_id 字段
    $checkColumn = $db->query("SHOW COLUMNS FROM patient_messages LIKE 'dicom_batch_id'");
    if ($checkColumn->rowCount() == 0) {
        $db->exec("ALTER TABLE patient_messages ADD COLUMN dicom_batch_id VARCHAR(64) DEFAULT NULL COMMENT 'DICOM影像批次ID' AFTER images");
        $results[] = "✓ 已添加 dicom_batch_id 字段";
    } else {
        $results[] = "○ dicom_batch_id 字段已存在";
    }
    
    // 2. 查找真实存在的 DICOM 批次ID
    $realBatchId = null;
    $dicomTableExists = $db->query("SHOW TABLES LIKE 'patient_dicom_images'")->rowCount() > 0;
    
    if ($dicomTableExists) {
        $batchStmt = $db->query("SELECT upload_batch_id FROM patient_dicom_images WHERE status = 'active' ORDER BY created_at DESC LIMIT 1");
        $batchRow = $batchStmt->fetch();
        if ($batchRow) {
            $realBatchId = $batchRow['upload_batch_id'];
            $results[] = "○ 找到真实DICOM批次: {$realBatchId}";
        }
    }
    
    // 3. 修复: 将假的 test_batch_001 替换为真实存在的批次ID
    if ($realBatchId) {
        $stmt = $db->prepare("UPDATE patient_messages SET dicom_batch_id = ? WHERE dicom_batch_id = 'test_batch_001'");
        $stmt->execute([$realBatchId]);
        $affected = $stmt->rowCount();
        if ($affected > 0) {
            $results[] = "✓ 已将 {$affected} 条留言的测试批次ID更新为真实批次";
        }
    }
    
    // 4. 检查医生数据
    $checkDoctors = $db->query("SELECT COUNT(*) as count FROM doctors");
    $doctorCount = $checkDoctors->fetch()['count'];

    if ($doctorCount == 0) {
        $results[] = "○ 未检测到医生账号；请在管理员后台手动创建医生账号";
    } else {
        $results[] = "○ 医生数据已存在 ({$doctorCount}条)";
    }
    
    // 5. 显示当前数据统计
    $stats = [];
    $stats['messages'] = $db->query("SELECT COUNT(*) as c FROM patient_messages")->fetch()['c'];
    $stats['messages_with_dicom'] = $db->query("SELECT COUNT(*) as c FROM patient_messages WHERE dicom_batch_id IS NOT NULL")->fetch()['c'];
    $stats['doctors'] = $db->query("SELECT COUNT(*) as c FROM doctors")->fetch()['c'];
    $stats['patients'] = $db->query("SELECT COUNT(*) as c FROM patients")->fetch()['c'];
    
    if ($dicomTableExists) {
        $stats['dicom_files'] = $db->query("SELECT COUNT(*) as c FROM patient_dicom_images WHERE status = 'active'")->fetch()['c'];
        $stats['dicom_batches'] = $db->query("SELECT COUNT(DISTINCT upload_batch_id) as c FROM patient_dicom_images WHERE status = 'active'")->fetch()['c'];
    }
    
    // 6. 列出留言与DICOM批次的对应关系
    $msgDicom = $db->query("SELECT id, patient_name, dicom_batch_id FROM patient_messages WHERE dicom_batch_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    
    jsonResponse(true, 'DICOM功能初始化完成', [
        'results' => $results,
        'statistics' => $stats,
        'messages_with_dicom' => $msgDicom
    ]);
    
} catch (PDOException $e) {
    jsonResponse(false, '初始化失败: ' . $e->getMessage());
}
