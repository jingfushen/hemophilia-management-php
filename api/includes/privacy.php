<?php
/**
 * 隐私保护工具函数
 * 在发送数据到外部 AI 服务前进行 PII 脱敏处理
 */

/**
 * 对文本中的 PII（手机号、身份证号）进行脱敏
 *
 * @param string $text 原始文本
 * @return string 脱敏后的文本
 */
function maskPII($text) {
    if (!is_string($text) || $text === '') {
        return $text;
    }

    // 中国大陆手机号：1[3-9]\d{9}，保留前3后4
    $text = preg_replace_callback(
        '/\b(1[3-9]\d)\d{4}(\d{4})\b/',
        function ($m) {
            return $m[1] . '****' . $m[2];
        },
        $text
    );

    // 中国大陆身份证号：18位（17位数字+1位数字/X）或15位
    $text = preg_replace_callback(
        '/\b(\d{6})\d{8,11}(\d{3}[0-9Xx]?)\b/',
        function ($m) {
            return $m[1] . '********' . $m[2];
        },
        $text
    );

    return $text;
}

/**
 * 为患者生成一致的化名标识符
 * 不暴露真实 ID，但保持同一患者多次会话的连续性
 *
 * @param string $patientId 真实患者ID
 * @return string 化名引用，如 "P_a3f2"
 */
function pseudonymizePatientId($patientId) {
    $hash = substr(md5('hemophilia_patient_' . $patientId), 0, 4);
    return 'P_' . $hash;
}
