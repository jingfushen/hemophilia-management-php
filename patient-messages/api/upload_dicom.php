<?php
/**
 * DICOM影像上传API
 * POST /api/upload_dicom.php
 * 
 * 支持上传单个DICOM文件或整个文件夹
 * 
 * 请求方式: multipart/form-data
 * 请求参数:
 * - patient_id: 患者ID（必填）
 * - files[]: 上传的文件数组
 * - folder_name: 文件夹名称（可选）
 * - notes: 备注说明（可选）
 * - relative_paths[]: 文件在原始文件夹中的相对路径数组（用于保持目录结构）
 * - batch_id: 批次ID（可选，用于队列上传多个文件到同一批次）
 * 
 * 成功响应:
 * {
 *   "success": true,
 *   "message": "上传成功",
 *   "data": {
 *     "batch_id": "xxx",
 *     "uploaded_count": 10,
 *     "total_size": 12345678
 *   }
 * }
 */

// 动态确定 config.php 路径（config.php 已包含错误报告、CORS、认证中间件）
if (file_exists(__DIR__ . '/../../api/includes/config.php')) {
    require_once __DIR__ . '/../../api/includes/config.php';
} else {
    require_once __DIR__ . '/../../../api/includes/config.php';
}

// 设置更大的内存限制和执行时间（DICOM文件通常较大）
ini_set('memory_limit', '1024M');
ini_set('max_execution_time', 600);

// 动态设置上传大小限制（覆盖php.ini）
ini_set('upload_max_filesize', '1024M');
ini_set('post_max_size', '1024M');
ini_set('max_input_time', 300);

// 输出上传配置信息（用于调试）
error_log('upload_dicom.php - PHP配置: upload_max_filesize=' . ini_get('upload_max_filesize') . ', post_max_size=' . ini_get('post_max_size') . ', max_execution_time=' . ini_get('max_execution_time'));

// 只允许 POST 请求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, '请求方法不允许');
}

// 获取患者ID（可传真实ID或手机号）
$patient_input = isset($_POST['patient_id']) ? trim($_POST['patient_id']) : '';
if (empty($patient_input)) {
    jsonResponse(false, '患者ID不能为空');
}

// 检查是否有文件上传
if (empty($_FILES['files'])) {
    error_log('upload_dicom.php - 错误: 没有文件上传');
    error_log('upload_dicom.php - $_FILES内容: ' . json_encode($_FILES));
    jsonResponse(false, '请选择要上传的文件');
}

// 检查上传错误
if (isset($_FILES['files']) && is_array($_FILES['files']['error'])) {
    foreach ($_FILES['files']['error'] as $index => $error) {
        if ($error !== UPLOAD_ERR_OK) {
            error_log('upload_dicom.php - 文件 ' . $index . ' 上传错误码: ' . $error);
        }
    }
}

// 获取其他参数
$folder_name = isset($_POST['folder_name']) ? trim($_POST['folder_name']) : null;
$notes = isset($_POST['notes']) ? trim($_POST['notes']) : null;
$relative_paths = isset($_POST['relative_paths']) ? $_POST['relative_paths'] : [];
$compression = isset($_POST['compression']) ? trim($_POST['compression']) : '';

// 获取或生成批次ID（支持队列上传到同一批次）
$batch_id = isset($_POST['batch_id']) ? trim($_POST['batch_id']) : null;
if (empty($batch_id)) {
    // 生成更短的批次ID以避免路径过长
    $batch_id = date('ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
} elseif (!isSafePathSegment($batch_id)) {
    // 防路径穿越：只允许安全字符
    $batch_id = date('ymd_His') . '_sanitized';
}

// 调试日志
error_log('upload_dicom.php - patient_input: ' . $patient_input);
error_log('upload_dicom.php - batch_id: ' . $batch_id);
error_log('upload_dicom.php - folder_name: ' . $folder_name);
error_log('upload_dicom.php - notes: ' . $notes);
error_log('upload_dicom.php - files: ' . json_encode($_FILES['files']));
error_log('upload_dicom.php - relative_paths: ' . json_encode($relative_paths));

// 定义上传目录（patient_dir/batch_dir 在解析患者ID后再拼接）
$base_upload_dir = __DIR__ . '/../../uploads/dicom';
$patient_dir = '';
$batch_dir = '';

// 允许的文件扩展名（包括DICOM和常见医学图像格式）
$allowed_extensions = ['dcm', 'dicom', 'dic', 'jpg', 'jpeg', 'png', 'bmp', 'tiff', 'tif', 'nii', 'nii.gz'];
// DICOM文件可能没有扩展名，所以也检查MIME类型
$allowed_mime_types = [
    'application/dicom',
    'application/octet-stream', // DICOM文件常见MIME
    'image/jpeg',
    'image/png',
    'image/bmp',
    'image/tiff'
];

// 处理上传的文件
$files = $_FILES['files'];
$uploaded_count = 0;
$total_size = 0;
$uploaded_files = [];
$errors = [];

try {
    $db = getDBConnection();
    assertPatientResourceAccess($db, $patient_input);

    $patient_id = resolvePatientIdForDicom($db, $patient_input);
    if (!$patient_id) {
        jsonResponse(false, '患者ID无效，请重新登录后重试');
    }

    ensurePatientDicomImagesTable($db);

    $patient_path_segment = isSafePathSegment($patient_id) ? $patient_id : sha1($patient_id);
    $patient_dir = $base_upload_dir . '/patient_' . $patient_path_segment;
    $batch_dir = $patient_dir . '/' . $batch_id;
    error_log('upload_dicom.php - resolved patient_id: ' . $patient_id);
    error_log('upload_dicom.php - 尝试创建目录: ' . $batch_dir);
    if (!file_exists($batch_dir)) {
        if (!mkdir($batch_dir, 0755, true)) {
            error_log('upload_dicom.php - 错误: 创建上传目录失败: ' . $batch_dir);
            jsonResponse(false, '创建上传目录失败，请检查目录权限');
        }
    }

    $db->beginTransaction();
    
    // 处理每个文件
    $file_count = is_array($files['name']) ? count($files['name']) : 1;
    
    error_log('upload_dicom.php - 开始处理文件，数量: ' . $file_count);
    
    for ($i = 0; $i < $file_count; $i++) {
        // 获取文件信息
        $file_name = is_array($files['name']) ? $files['name'][$i] : $files['name'];
        $file_tmp = is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'];
        $file_size = is_array($files['size']) ? $files['size'][$i] : $files['size'];
        $file_error = is_array($files['error']) ? $files['error'][$i] : $files['error'];
        $file_type = is_array($files['type']) ? $files['type'][$i] : $files['type'];
        
        error_log('upload_dicom.php - 处理文件 ' . $i . ': ' . $file_name . ', size: ' . $file_size . ', error: ' . $file_error);
        
        // 检查上传错误
        if ($file_error !== UPLOAD_ERR_OK) {
            $errors[] = "文件 {$file_name} 上传失败，错误码: {$file_error}";
            error_log('upload_dicom.php - 错误: 文件 ' . $file_name . ' 上传失败，错误码: ' . $file_error);
            continue;
        }
        
        // 检查文件是否为空
        if ($file_size === 0) {
            $errors[] = "文件 {$file_name} 是空文件";
            error_log('upload_dicom.php - 错误: 文件 ' . $file_name . ' 是空文件');
            continue;
        }
        
        // 获取文件扩展名
        $ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
        
        // ========== ZIP文件：直接存储，不解压 ==========
        if ($ext === 'zip') {
            $save_filename = date('His') . '_' . $i . '.zip';
            $save_path = $batch_dir . '/' . $save_filename;
            
            if (!move_uploaded_file($file_tmp, $save_path)) {
                $errors[] = "ZIP文件 {$file_name} 保存失败";
                continue;
            }
            
            $relative_file_path = str_replace(__DIR__ . '/../../', '', $save_path);
            
            $stmt = $db->prepare("
                INSERT INTO patient_dicom_images 
                (patient_id, folder_name, file_name, file_path, file_size, file_type, upload_batch_id, notes)
                VALUES (?, ?, ?, ?, ?, 'zip', ?, ?)
            ");
            $stmt->execute([
                $patient_id,
                pathinfo($file_name, PATHINFO_FILENAME),
                $file_name,
                $relative_file_path,
                $file_size,
                $batch_id,
                $notes
            ]);
            
            $uploaded_count++;
            $total_size += $file_size;
            $uploaded_files[] = ['name' => $file_name, 'size' => $file_size, 'type' => 'zip'];
            error_log("upload_dicom.php - ZIP文件保存成功: {$save_path}");
            continue;
        }
        
        // ========== 非ZIP文件：原有DICOM/图片处理逻辑 ==========
        
        // 检测是否为DICOM文件（检查文件头）
        $is_dicom = false;
        if ($fp = fopen($file_tmp, 'rb')) {
            fseek($fp, 128);
            $dicm = fread($fp, 4);
            if ($dicm === 'DICM') {
                $is_dicom = true;
            }
            fclose($fp);
        }
        
        // 确定文件类型
        $detected_type = $is_dicom ? 'dicom' : ($ext ?: 'unknown');
        if (!$is_dicom && !in_array($ext, $allowed_extensions, true)) {
            $errors[] = "文件 {$file_name} 格式不支持";
            error_log('upload_dicom.php - 错误: 文件扩展名不允许: ' . $file_name);
            continue;
        }
        
        // 获取相对路径（如果有）
        $relative_path = isset($relative_paths[$i]) ? sanitizeRelativePath((string)$relative_paths[$i]) : '';
        
        // 生成更短的存储路径以避免路径过长
        $save_filename = date('His') . '_' . $i . '.dcm';
        
        // 使用简短的目录名，避免使用长UID
        if ($relative_path) {
            $sub_dir = dirname($relative_path);
            if ($sub_dir && $sub_dir !== '.') {
                // 使用简短的目录名，如 series_1, series_2 等
                $sub_dir_parts = explode('/', $sub_dir);
                $series_name = 'series_' . (count($uploaded_files) + 1);
                $target_dir = $batch_dir . '/' . $series_name;
                if (!file_exists($target_dir)) {
                    mkdir($target_dir, 0755, true);
                }
                $save_path = $target_dir . '/' . $save_filename;
            } else {
                $save_path = $batch_dir . '/' . $save_filename;
            }
        } else {
            $save_path = $batch_dir . '/' . $save_filename;
        }
        
        // 移动文件
        error_log('upload_dicom.php - 尝试移动文件: ' . $file_tmp . ' -> ' . $save_path);
        if (!move_uploaded_file($file_tmp, $save_path)) {
            $errors[] = "文件 {$file_name} 保存失败";
            error_log('upload_dicom.php - 错误: 文件 ' . $file_name . ' 保存失败');
            continue;
        }
        error_log('upload_dicom.php - 文件保存成功: ' . $save_path);

        // 如果前端 gzip 压缩了（非ZIP），解压后覆盖
        if ($compression === 'gzip' && $ext !== 'zip') {
            $compressed_data = file_get_contents($save_path);
            $decompressed = @gzdecode($compressed_data);
            if ($decompressed !== false) {
                file_put_contents($save_path, $decompressed);
                $file_size = strlen($decompressed);
                error_log('upload_dicom.php - gzip 解压完成, 原始大小: ' . $file_size);
            } else {
                error_log('upload_dicom.php - gzip 解压失败, 使用压缩文件');
            }
        }
        
        // 计算相对于网站根目录的路径
        $relative_file_path = str_replace(__DIR__ . '/../../', '', $save_path);
        
        // 尝试解析DICOM元数据（简单解析，不依赖外部库）
        $dicom_info = [
            'study_instance_uid' => null,
            'series_instance_uid' => null,
            'sop_instance_uid' => null,
            'modality' => null,
            'patient_name' => null,
            'study_date' => null,
            'study_description' => null,
            'series_description' => null,
            'institution_name' => null
        ];
        
        if ($is_dicom) {
            $dicom_info = parseDicomBasicInfo($save_path);
        }
        
        // 插入数据库记录
        $stmt = $db->prepare("
            INSERT INTO patient_dicom_images 
            (patient_id, study_instance_uid, series_instance_uid, sop_instance_uid,
             folder_name, file_name, file_path, file_size, file_type, modality,
             patient_name_dicom, study_date, study_description, series_description,
             institution_name, upload_batch_id, notes)
            VALUES 
            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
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
        
        $uploaded_count++;
        $total_size += $file_size;
        $uploaded_files[] = [
            'name' => $file_name,
            'size' => $file_size,
            'type' => $detected_type
        ];
    }
    
    if ($uploaded_count === 0) {
        $db->rollBack();
        error_log('upload_dicom.php - 错误: 没有成功上传任何文件');
        jsonResponse(false, '没有成功上传任何文件', ['errors' => $errors]);
    }
    
    $db->commit();
    
    error_log('upload_dicom.php - 上传完成，成功: ' . $uploaded_count . ' 个文件');
    
    jsonResponse(true, "上传成功，共 {$uploaded_count} 个文件", [
        'batch_id' => $batch_id,
        'uploaded_count' => $uploaded_count,
        'total_size' => $total_size,
        'total_size_formatted' => formatFileSize($total_size),
        'files' => $uploaded_files,
        'errors' => $errors,
        'debug_info' => [
            'patient_id' => $patient_id,
            'batch_dir' => $batch_dir,
            'base_upload_dir' => $base_upload_dir
        ]
    ]);
    
} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('DICOM上传错误: ' . $e->getMessage());
    jsonResponse(false, '上传失败，数据库错误: ' . $e->getMessage());
} catch (Exception $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('DICOM上传异常: ' . $e->getMessage());
    jsonResponse(false, '上传失败: ' . $e->getMessage());
}

/**
 * 安全路径片段：用于 batch_id / patient 子目录，禁止 "."、".." 和路径分隔符。
 */
function isSafePathSegment($value) {
    $value = trim((string)$value);
    return $value !== ''
        && $value !== '.'
        && $value !== '..'
        && preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,63}$/', $value) === 1
        && strpos($value, '..') === false;
}

/**
 * 清洗上传时携带的相对路径，只保留显示/分组需要的安全路径。
 */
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

/**
 * 确保 DICOM 表与患者 ID/手机号兼容，patient_id 必须能存字符串。
 */
function ensurePatientDicomImagesTable($db) {
    $db->exec("
        CREATE TABLE IF NOT EXISTS `patient_dicom_images` (
          `id` int NOT NULL AUTO_INCREMENT COMMENT '记录ID',
          `patient_id` varchar(100) NOT NULL COMMENT '患者ID',
          `study_instance_uid` varchar(128) DEFAULT NULL COMMENT 'DICOM Study Instance UID',
          `series_instance_uid` varchar(128) DEFAULT NULL COMMENT 'DICOM Series Instance UID',
          `sop_instance_uid` varchar(128) DEFAULT NULL COMMENT 'DICOM SOP Instance UID',
          `folder_name` varchar(255) DEFAULT NULL COMMENT '文件夹名称',
          `file_name` varchar(255) NOT NULL COMMENT '原始文件名',
          `file_path` varchar(500) NOT NULL COMMENT '服务器存储路径',
          `file_size` bigint DEFAULT 0 COMMENT '文件大小（字节）',
          `file_type` varchar(50) DEFAULT 'dicom' COMMENT '文件类型',
          `modality` varchar(16) DEFAULT NULL COMMENT '影像模式',
          `patient_name_dicom` varchar(100) DEFAULT NULL COMMENT 'DICOM中的患者姓名',
          `study_date` date DEFAULT NULL COMMENT '检查日期',
          `study_description` varchar(255) DEFAULT NULL COMMENT '检查描述',
          `series_description` varchar(255) DEFAULT NULL COMMENT '序列描述',
          `institution_name` varchar(100) DEFAULT NULL COMMENT '医疗机构名称',
          `upload_batch_id` varchar(64) NOT NULL COMMENT '上传批次ID',
          `status` enum('active','deleted') DEFAULT 'active' COMMENT '文件状态',
          `notes` text DEFAULT NULL COMMENT '备注说明',
          `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '上传时间',
          `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
          PRIMARY KEY (`id`),
          KEY `idx_patient_id` (`patient_id`),
          KEY `idx_study_instance_uid` (`study_instance_uid`),
          KEY `idx_upload_batch_id` (`upload_batch_id`),
          KEY `idx_created_at` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='患者DICOM影像存储表'
    ");

    try {
        $col = $db->query("SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patient_dicom_images' AND COLUMN_NAME = 'patient_id'")->fetch(PDO::FETCH_ASSOC);
        if ($col && (strtolower($col['DATA_TYPE']) !== 'varchar' || intval($col['CHARACTER_MAXIMUM_LENGTH'] ?? 0) < 100)) {
            $db->exec("ALTER TABLE `patient_dicom_images` MODIFY COLUMN `patient_id` varchar(100) NOT NULL COMMENT '患者ID'");
        }
    } catch (Exception $e) {
        error_log('patient_dicom_images patient_id migration failed: ' . $e->getMessage());
    }
}

/**
 * 简单解析DICOM基本信息（不依赖外部库）
 */
function parseDicomBasicInfo($file_path) {
    $info = [
        'study_instance_uid' => null,
        'series_instance_uid' => null,
        'sop_instance_uid' => null,
        'modality' => null,
        'patient_name' => null,
        'study_date' => null,
        'study_description' => null,
        'series_description' => null,
        'institution_name' => null
    ];
    
    // 定义要查找的DICOM标签
    $tags = [
        '00080060' => 'modality',           // Modality
        '00080020' => 'study_date',         // Study Date
        '00080080' => 'institution_name',   // Institution Name
        '00081030' => 'study_description',  // Study Description
        '0008103E' => 'series_description', // Series Description
        '00100010' => 'patient_name',       // Patient's Name
        '0020000D' => 'study_instance_uid', // Study Instance UID
        '0020000E' => 'series_instance_uid',// Series Instance UID
        '00080018' => 'sop_instance_uid'    // SOP Instance UID
    ];
    
    try {
        $fp = fopen($file_path, 'rb');
        if (!$fp) return $info;
        
        // 跳过128字节preamble和4字节DICM
        fseek($fp, 132);
        
        // 读取一定数量的数据（限制读取大小以提高性能）
        $data = fread($fp, 65536); // 读取64KB
        fclose($fp);
        
        // 简单的标签搜索
        foreach ($tags as $tag => $field) {
            $group = substr($tag, 0, 4);
            $element = substr($tag, 4, 4);
            
            // DICOM标签是小端序存储
            $search = pack('v', hexdec($group)) . pack('v', hexdec($element));
            $pos = strpos($data, $search);
            
            if ($pos !== false) {
                // 找到标签，尝试读取值
                $value_pos = $pos + 4;
                
                // 读取VR（Value Representation）
                $vr = substr($data, $value_pos, 2);
                
                // 根据VR类型确定值长度的位置
                $short_vrs = ['AE', 'AS', 'AT', 'CS', 'DA', 'DS', 'DT', 'FL', 'FD', 
                              'IS', 'LO', 'LT', 'PN', 'SH', 'SL', 'SS', 'ST', 'TM', 
                              'UI', 'UL', 'US'];
                
                if (in_array($vr, $short_vrs)) {
                    // 短格式：VR(2) + Length(2) + Value
                    $length = unpack('v', substr($data, $value_pos + 2, 2))[1];
                    $value_start = $value_pos + 4;
                } else {
                    // 长格式：VR(2) + Reserved(2) + Length(4) + Value
                    $length = unpack('V', substr($data, $value_pos + 4, 4))[1];
                    $value_start = $value_pos + 8;
                }
                
                if ($length > 0 && $length < 1000) {
                    $value = trim(substr($data, $value_start, $length));
                    $value = str_replace("\0", '', $value); // 移除null字符
                    
                    // 处理特殊字段
                    if ($field === 'study_date' && strlen($value) === 8) {
                        $value = substr($value, 0, 4) . '-' . substr($value, 4, 2) . '-' . substr($value, 6, 2);
                    }
                    
                    $info[$field] = $value;
                }
            }
        }
        
    } catch (Exception $e) {
        error_log('解析DICOM信息错误: ' . $e->getMessage());
    }
    
    return $info;
}

/**
 * 解析 DICOM 接口传入的患者标识（支持患者ID或手机号）
 */
function resolvePatientIdForDicom($db, $input) {
    $raw = trim((string)$input);
    if ($raw === '') return null;

    $stmt = $db->prepare("SELECT id FROM patients WHERE id = ? LIMIT 1");
    $stmt->execute([$raw]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty($row['id'])) {
        return strval($row['id']);
    }

    $stmt2 = $db->prepare("SELECT id FROM patients WHERE phone = ? LIMIT 1");
    $stmt2->execute([$raw]);
    $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
    if ($row2 && !empty($row2['id'])) {
        return strval($row2['id']);
    }

    return null;
}

/**
 * 格式化文件大小
 */
function formatFileSize($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } else {
        return $bytes . ' B';
    }
}
