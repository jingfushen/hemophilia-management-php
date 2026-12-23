<?php
/**
 * API 统一路由器
 * 替代所有代理文件，将请求分发到模块内的实际实现
 * 所有 api/*.php 代理文件通过此文件转发
 */

// 当前被调用的代理文件名
$script = $_SERVER['SCRIPT_NAME'] ?? '';
$basename = basename($script, '.php');

// 路由表：API 名 → 实际实现绝对路径
$baseDir = dirname(__DIR__); // 项目根目录
$routes = [
    'add_injection_record'     => $baseDir . '/injection-activity/api/add_injection_record.php',
    'delete_injection_record'  => $baseDir . '/injection-activity/api/delete_injection_record.php',
    'get_injection_records'    => $baseDir . '/injection-activity/api/get_injection_records.php',
    'update_injection_record'  => $baseDir . '/injection-activity/api/update_injection_record.php',
    'patient_login'            => $baseDir . '/injection-activity/api/patient_login.php',
    'patient_register'         => $baseDir . '/injection-activity/api/patient_register.php',
    'submit_message'           => $baseDir . '/patient-messages/api/submit_message.php',
    'retract_message'          => $baseDir . '/patient-messages/api/retract_message.php',
    'get_patient_messages'     => $baseDir . '/patient-messages/api/get_patient_messages.php',
    'get_patient_dicom'        => $baseDir . '/patient-messages/api/get_patient_dicom.php',
    'upload_dicom'             => $baseDir . '/patient-messages/api/upload_dicom.php',
    'upload_message_image'     => $baseDir . '/patient-messages/api/upload_message_image.php',
    'delete_dicom'             => $baseDir . '/patient-messages/api/delete_dicom.php',
    'get_patient_info'         => $baseDir . '/patient-profile/api/get_patient_info.php',
    'update_patient_info'      => $baseDir . '/patient-profile/api/update_patient_info.php',
    'doctor_login'             => $baseDir . '/doctor-messages/api/doctor_login.php',
    'get_doctor_info'          => $baseDir . '/doctor-messages/api/get_doctor_info.php',
    'get_messages'             => $baseDir . '/doctor-messages/api/get_messages.php',
    'reply_message'            => $baseDir . '/doctor-messages/api/reply_message.php',
    'send_ai_message_stream'   => $baseDir . '/hemophilia-ai/api/send_ai_message_stream.php',
    'send_ai_message'          => $baseDir . '/hemophilia-ai/api/send_ai_message.php',
    'ai_sessions'              => $baseDir . '/hemophilia-ai/api/ai_sessions.php',
    'get_patient_ai_data'      => $baseDir . '/hemophilia-ai/api/get_patient_ai_data.php',
];

// 统一加载配置（CORS、安全头、认证中间件）
require_once __DIR__ . '/includes/config.php';

if (isset($routes[$basename])) {
    require_once $routes[$basename];
} else {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Unknown API endpoint: ' . $basename]);
    exit();
}
