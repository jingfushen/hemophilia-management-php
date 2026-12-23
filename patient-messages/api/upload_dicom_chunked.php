<?php
/**
 * DICOM 分片上传 API
 * 用于内网穿透环境下大文件可靠上传
 * 
 * 请求方式: multipart/form-data
 * 参数:
 * - action: 'chunk' | 'complete'
 * - upload_id: 上传会话ID（前端生成）
 * - chunk_index: 当前分片索引（0开始）
 * - total_chunks: 总分片数
 * - file_data: 分片二进制数据（仅chunk action）
 * - patient_id: 患者ID
 * - batch_id: 批次ID
 * - file_name: 原始文件名
 * - notes: 备注
 * - relative_path: 相对路径
 * - folder_name: 文件夹名
 */

require_once __DIR__ . '/../../api/includes/config.php';  // config.php 已包含错误报告、CORS、认证中间件

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

ini_set('memory_limit', '1024M');
ini_set('max_execution_time', 600);

$action = isset($_POST['action']) ? $_POST['action'] : 'chunk';
$upload_id = isset($_POST['upload_id']) ? trim($_POST['upload_id']) : '';
$chunk_index = isset($_POST['chunk_index']) ? (int)$_POST['chunk_index'] : 0;
$total_chunks = isset($_POST['total_chunks']) ? (int)$_POST['total_chunks'] : 0;
$patient_input = isset($_POST['patient_id']) ? trim($_POST['patient_id']) : '';
$batch_id = isset($_POST['batch_id']) ? trim($_POST['batch_id']) : '';
$file_name = isset($_POST['file_name']) ? trim($_POST['file_name']) : '';
$notes = isset($_POST['notes']) ? trim($_POST['notes']) : '';
$relative_path = isset($_POST['relative_path']) ? trim($_POST['relative_path']) : '';
$folder_name = isset($_POST['folder_name']) ? trim($_POST['folder_name']) : '';
$compression = isset($_POST['compression']) ? trim($_POST['compression']) : '';

if (empty($upload_id) || empty($patient_input) || empty($file_name)) {
    jsonResponse(false, '缺少必要参数');
}

// 防路径穿越：upload_id 只允许安全字符
if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $upload_id)) {
    jsonResponse(false, 'upload_id 格式无效');
}

if ($batch_id !== '' && !isSafePathSegment($batch_id)) {
    jsonResponse(false, 'batch_id 格式无效');
}
if ($batch_id === '') {
    $batch_id = date('ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
}
$relative_path = sanitizeRelativePath($relative_path);

// total_chunks 上限防止 DoS
$total_chunks = min($total_chunks, 10000);
if ($total_chunks < 1 || $chunk_index < 0 || $chunk_index >= $total_chunks) {
    jsonResponse(false, '分片参数无效');
}

// 分片临时存储目录
$chunks_dir = __DIR__ . '/../../uploads/dicom_chunks/' . $upload_id;

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patient_input);
    $patient_id = resolvePatientIdForDicom($db, $patient_input);
    if (!$patient_id) {
        jsonResponse(false, '患者ID无效');
    }
    ensurePatientDicomImagesTable($db);

    if ($action === 'chunk') {
        if (!isset($_FILES['file_data']) || $_FILES['file_data']['error'] !== UPLOAD_ERR_OK) {
            jsonResponse(false, '分片数据缺失');
        }

        if (!is_dir($chunks_dir)) {
            mkdir($chunks_dir, 0755, true);
        }

        $chunk_path = $chunks_dir . '/chunk_' . str_pad($chunk_index, 6, '0', STR_PAD_LEFT);
        if (!move_uploaded_file($_FILES['file_data']['tmp_name'], $chunk_path)) {
            jsonResponse(false, '分片保存失败');
        }

        jsonResponse(true, '分片上传成功', [
            'upload_id' => $upload_id,
            'chunk_index' => $chunk_index,
            'total_chunks' => $total_chunks,
            'received' => count(glob($chunks_dir . '/chunk_*'))
        ]);

    } elseif ($action === 'complete') {
        if (!is_dir($chunks_dir)) {
            jsonResponse(false, '上传会话不存在');
        }

        // 验证所有分片已上传
        $received = 0;
        for ($i = 0; $i < $total_chunks; $i++) {
            if (file_exists($chunks_dir . '/chunk_' . str_pad($i, 6, '0', STR_PAD_LEFT))) {
                $received++;
            }
        }

        if ($received < $total_chunks) {
            jsonResponse(false, "分片不完整: 已收到 {$received}/{$total_chunks}");
        }

        // 定义上传目录
        $base_upload_dir = __DIR__ . '/../../uploads/dicom';
        $patient_path_segment = isSafePathSegment($patient_id) ? $patient_id : sha1($patient_id);
        $patient_dir = $base_upload_dir . '/patient_' . $patient_path_segment;
        $batch_dir = $patient_dir . '/' . $batch_id;

        if (!is_dir($batch_dir)) {
            mkdir($batch_dir, 0755, true);
        }

        // 重装文件
        $ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
        $allowed_extensions = ['dcm', 'dicom', 'dic', 'jpg', 'jpeg', 'png', 'bmp', 'tiff', 'tif', 'zip', 'nii', 'gz'];
        if ($ext !== '' && !in_array($ext, $allowed_extensions, true)) {
            jsonResponse(false, '文件格式不支持');
        }
        $save_filename = date('His') . '_0' . ($ext ? '.' . $ext : '.dcm');

        if ($relative_path) {
            $sub_dir = dirname($relative_path);
            if ($sub_dir && $sub_dir !== '.') {
                $series_name = 'series_1';
                $target_dir = $batch_dir . '/' . $series_name;
                if (!is_dir($target_dir)) mkdir($target_dir, 0755, true);
                $save_path = $target_dir . '/' . $save_filename;
            } else {
                $save_path = $batch_dir . '/' . $save_filename;
            }
        } else {
            $save_path = $batch_dir . '/' . $save_filename;
        }

        $fp_out = fopen($save_path, 'wb');
        if (!$fp_out) {
            jsonResponse(false, '无法创建最终文件');
        }

        for ($i = 0; $i < $total_chunks; $i++) {
            $chunk_path = $chunks_dir . '/chunk_' . str_pad($i, 6, '0', STR_PAD_LEFT);
            $fp_in = fopen($chunk_path, 'rb');
            if ($fp_in) {
                stream_copy_to_stream($fp_in, $fp_out);
                fclose($fp_in);
            }
            unlink($chunk_path);
        }
        fclose($fp_out);

        // 清理临时目录
        rmdir($chunks_dir);

        // 如果前端 gzip 压缩了（非ZIP），解压
        if ($compression === 'gzip' && $ext !== 'zip') {
            $compressed_data = file_get_contents($save_path);
            $decompressed = @gzdecode($compressed_data);
            if ($decompressed !== false) {
                file_put_contents($save_path, $decompressed);
                error_log('upload_dicom_chunked.php - gzip 解压完成');
            } else {
                error_log('upload_dicom_chunked.php - gzip 解压失败');
            }
        }

        $file_size = filesize($save_path);
        $relative_file_path = str_replace(__DIR__ . '/../../', '', $save_path);

        // DICOM检测
        $is_dicom = false;
        if ($fp = fopen($save_path, 'rb')) {
            fseek($fp, 128);
            $is_dicom = (fread($fp, 4) === 'DICM');
            fclose($fp);
        }

        $detected_type = $is_dicom ? 'dicom' : ($ext ?: 'unknown');

        // 解析DICOM元数据
        $dicom_info = [
            'study_instance_uid' => null, 'series_instance_uid' => null,
            'sop_instance_uid' => null, 'modality' => null,
            'patient_name' => null, 'study_date' => null,
            'study_description' => null, 'series_description' => null,
            'institution_name' => null
        ];
        if ($is_dicom) {
            $dicom_info = parseDicomBasicInfo($save_path);
        }

        $stmt = $db->prepare("
            INSERT INTO patient_dicom_images 
            (patient_id, study_instance_uid, series_instance_uid, sop_instance_uid,
             folder_name, file_name, file_path, file_size, file_type, modality,
             patient_name_dicom, study_date, study_description, series_description,
             institution_name, upload_batch_id, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $patient_id,
            $dicom_info['study_instance_uid'],
            $dicom_info['series_instance_uid'],
            $dicom_info['sop_instance_uid'],
            $folder_name ?: ($relative_path ? dirname($relative_path) : null),
            $file_name,
            $relative_file_path,
            $file_size,
            $detected_type,
            $dicom_info['modality'],
            $dicom_info['patient_name'],
            $dicom_info['study_date'],
            $dicom_info['study_description'],
            $dicom_info['series_description'],
            $dicom_info['institution_name'],
            $batch_id,
            $notes
        ]);

        jsonResponse(true, '上传成功', [
            'batch_id' => $batch_id,
            'file_id' => $db->lastInsertId(),
            'file_name' => $file_name,
            'file_size' => $file_size,
            'file_url' => '/' . $relative_file_path
        ]);
    } else {
        jsonResponse(false, '未知 action');
    }

} catch (PDOException $e) {
    error_log('分片上传PDO错误: ' . $e->getMessage());
    jsonResponse(false, '数据库错误');
} catch (Exception $e) {
    error_log('分片上传错误: ' . $e->getMessage());
    jsonResponse(false, '上传失败: ' . $e->getMessage());
}

// ====== 工具函数 ======

function isSafePathSegment($value) {
    $value = trim((string)$value);
    return $value !== ''
        && $value !== '.'
        && $value !== '..'
        && preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,63}$/', $value) === 1
        && strpos($value, '..') === false;
}

function sanitizeRelativePath($path) {
    $path = str_replace(['\\', "\0"], ['/', ''], trim((string)$path));
    $parts = [];
    foreach (explode('/', $path) as $part) {
        $part = trim($part);
        if ($part === '' || $part === '.' || $part === '..') continue;
        $parts[] = preg_replace('/[^A-Za-z0-9_.\-\x{4e00}-\x{9fa5}]/u', '_', $part);
    }
    return implode('/', $parts);
}

function ensurePatientDicomImagesTable($db) {
    $db->exec("
        CREATE TABLE IF NOT EXISTS `patient_dicom_images` (
          `id` int NOT NULL AUTO_INCREMENT,
          `patient_id` varchar(100) NOT NULL,
          `study_instance_uid` varchar(128) DEFAULT NULL,
          `series_instance_uid` varchar(128) DEFAULT NULL,
          `sop_instance_uid` varchar(128) DEFAULT NULL,
          `folder_name` varchar(255) DEFAULT NULL,
          `file_name` varchar(255) NOT NULL,
          `file_path` varchar(500) NOT NULL,
          `file_size` bigint DEFAULT 0,
          `file_type` varchar(50) DEFAULT 'dicom',
          `modality` varchar(16) DEFAULT NULL,
          `patient_name_dicom` varchar(100) DEFAULT NULL,
          `study_date` date DEFAULT NULL,
          `study_description` varchar(255) DEFAULT NULL,
          `series_description` varchar(255) DEFAULT NULL,
          `institution_name` varchar(100) DEFAULT NULL,
          `upload_batch_id` varchar(64) NOT NULL,
          `status` enum('active','deleted') DEFAULT 'active',
          `notes` text DEFAULT NULL,
          `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_patient_id` (`patient_id`),
          KEY `idx_upload_batch_id` (`upload_batch_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    try {
        $col = $db->query("SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patient_dicom_images' AND COLUMN_NAME = 'patient_id'")->fetch(PDO::FETCH_ASSOC);
        if ($col && (strtolower($col['DATA_TYPE']) !== 'varchar' || intval($col['CHARACTER_MAXIMUM_LENGTH'] ?? 0) < 100)) {
            $db->exec("ALTER TABLE `patient_dicom_images` MODIFY COLUMN `patient_id` varchar(100) NOT NULL");
        }
    } catch (Exception $e) {
        error_log('patient_dicom_images patient_id migration failed: ' . $e->getMessage());
    }
}

function parseDicomBasicInfo($file_path) {
    $info = [
        'study_instance_uid' => null, 'series_instance_uid' => null,
        'sop_instance_uid' => null, 'modality' => null,
        'patient_name' => null, 'study_date' => null,
        'study_description' => null, 'series_description' => null,
        'institution_name' => null
    ];
    $tags = [
        '00080060' => 'modality', '00080020' => 'study_date',
        '00080080' => 'institution_name', '00081030' => 'study_description',
        '0008103E' => 'series_description', '00100010' => 'patient_name',
        '0020000D' => 'study_instance_uid', '0020000E' => 'series_instance_uid',
        '00080018' => 'sop_instance_uid'
    ];
    try {
        $fp = fopen($file_path, 'rb');
        if (!$fp) return $info;
        fseek($fp, 132);
        $data = fread($fp, 65536);
        fclose($fp);
        foreach ($tags as $tag => $field) {
            $group = substr($tag, 0, 4);
            $element = substr($tag, 4, 4);
            $search = pack('v', hexdec($group)) . pack('v', hexdec($element));
            $pos = strpos($data, $search);
            if ($pos !== false) {
                $value_pos = $pos + 4;
                $vr = substr($data, $value_pos, 2);
                $short_vrs = ['AE','AS','AT','CS','DA','DS','DT','FL','FD',
                              'IS','LO','LT','PN','SH','SL','SS','ST','TM','UI','UL','US'];
                if (in_array($vr, $short_vrs)) {
                    $length = unpack('v', substr($data, $value_pos + 2, 2))[1];
                    $value_start = $value_pos + 4;
                } else {
                    $length = unpack('V', substr($data, $value_pos + 4, 4))[1];
                    $value_start = $value_pos + 8;
                }
                if ($length > 0 && $length < 1000) {
                    $value = trim(substr($data, $value_start, $length));
                    $value = str_replace("\0", '', $value);
                    if ($field === 'study_date' && strlen($value) === 8) {
                        $value = substr($value, 0, 4) . '-' . substr($value, 4, 2) . '-' . substr($value, 6, 2);
                    }
                    $info[$field] = $value;
                }
            }
        }
    } catch (Exception $e) {}
    return $info;
}

function resolvePatientIdForDicom($db, $input) {
    $raw = trim((string)$input);
    if ($raw === '') return null;
    $stmt = $db->prepare("SELECT id FROM patients WHERE id = ? LIMIT 1");
    $stmt->execute([$raw]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty($row['id'])) return strval($row['id']);
    $stmt2 = $db->prepare("SELECT id FROM patients WHERE phone = ? LIMIT 1");
    $stmt2->execute([$raw]);
    $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
    if ($row2 && !empty($row2['id'])) return strval($row2['id']);
    return null;
}
