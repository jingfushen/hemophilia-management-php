<?php
/**
 * 性能监控和日志系统
 * 实时监控系统性能，记录关键指标
 */

class PerformanceMonitor {

    private static $metrics = [];
    private static $startTime = null;
    private static $enabled = true;
    private static $logFile = null;
    private static $alertThresholds = [
        'response_time' => 2000, // 2秒
        'memory_usage' => 128 * 1024 * 1024, // 128MB
        'query_time' => 1000, // 1秒
    ];

    /**
     * 初始化
     */
    public static function init() {
        self::$startTime = microtime(true);
        self::$logFile = __DIR__ . '/../../logs/performance.log';

        self::registerShutdownHandler();
        self::logRequestStart();
    }

    /**
     * 记录请求开始
     */
    private static function logRequestStart() {
        self::$metrics['request'] = [
            'time' => self::$startTime,
            'method' => $_SERVER['REQUEST_METHOD'],
            'uri' => $_SERVER['REQUEST_URI'],
            'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
            'memory_start' => memory_get_usage(true)
        ];
    }

    /**
     * 注册关闭处理程序
     */
    private static function registerShutdownHandler() {
        register_shutdown_function(function() {
            self::logRequestEnd();
        });
    }

    /**
     * 记录请求结束
     */
    private static function logRequestEnd() {
        if (!self::$enabled) {
            return;
        }

        $endTime = microtime(true);
        $duration = ($endTime - self::$startTime) * 1000; // 毫秒
        $memoryUsage = memory_get_peak_usage(true);

        $metrics = self::$metrics;
        $metrics['duration'] = $duration;
        $metrics['memory_peak'] = $memoryUsage;
        $metrics['memory_used'] = $memoryUsage - $metrics['request']['memory_start'];
        $metrics['status_code'] = http_response_code();

        // 检查是否超过阈值
        $isSlow = $duration > self::$alertThresholds['response_time'];
        $isHighMemory = $memoryUsage > self::$alertThresholds['memory_usage'];

        if ($isSlow || $isHighMemory) {
            self::logAlert($metrics);
        }

        // 记录到日志
        self::logMetrics($metrics);

        // 记录到数据库（如果需要长期存储）
        self::saveToDatabase($metrics);
    }

    /**
     * 记录指标
     */
    public static function logMetrics($metrics) {
        $logEntry = sprintf(
            "[%s] %s %s | %dms | %.2fMB | Status: %d\n",
            date('Y-m-d H:i:s'),
            $metrics['request']['method'],
            $metrics['request']['uri'],
            $metrics['duration'],
            $metrics['memory_peak'] / (1024 * 1024),
            $metrics['status_code']
        );

        file_put_contents(self::$logFile, $logEntry, FILE_APPEND | LOCK_EX);
    }

    /**
     * 记录警告
     */
    private static function logAlert($metrics) {
        $alerts = [];

        if ($metrics['duration'] > self::$alertThresholds['response_time']) {
            $alerts[] = sprintf("响应时间过长: %.2fms", $metrics['duration']);
        }

        if ($metrics['memory_peak'] > self::$alertThresholds['memory_usage']) {
            $alerts[] = sprintf("内存使用过高: %.2fMB", $metrics['memory_peak'] / (1024 * 1024));
        }

        $alertLog = sprintf(
            "[PERFORMANCE ALERT] [%s] %s %s\n" .
            "  警告: %s\n" .
            "  响应时间: %.2fms\n" .
            "  内存使用: %.2fMB\n" .
            "  用户IP: %s\n",
            date('Y-m-d H:i:s'),
            $metrics['request']['method'],
            $metrics['request']['uri'],
            implode(', ', $alerts),
            $metrics['duration'],
            $metrics['memory_peak'] / (1024 * 1024),
            $metrics['request']['ip']
        );

        file_put_contents(self::$logFile, $alertLog, FILE_APPEND | LOCK_EX);

        // 发送邮件通知（如果配置了）
        // self::sendAlertEmail($metrics);
    }

    /**
     * 保存到数据库
     */
    private static function saveToDatabase($metrics) {
        // 可以选择将性能数据保存到数据库进行长期分析
        // 这里只记录到日志文件以减少数据库负载
    }

    /**
     * 记录自定义指标
     */
    public static function recordMetric($name, $value, $unit = 'ms') {
        $logEntry = sprintf(
            "[%s] METRIC: %s = %s %s\n",
            date('Y-m-d H:i:s'),
            $name,
            $value,
            $unit
        );

        file_put_contents(self::$logFile, $logEntry, FILE_APPEND | LOCK_EX);
    }

    /**
     * 记录查询时间
     */
    public static function recordQuery($sql, $duration) {
        $metrics = self::$metrics;
        if (!isset($metrics['queries'])) {
            $metrics['queries'] = [];
        }

        $metrics['queries'][] = [
            'sql' => substr($sql, 0, 200),
            'duration' => $duration,
            'is_slow' => $duration > self::$alertThresholds['query_time']
        ];

        if ($metrics['queries'][count($metrics['queries']) - 1]['is_slow']) {
            self::recordMetric('slow_query', $duration);
        }
    }

    /**
     * 获取性能摘要
     */
    public static function getSummary($hours = 24) {
        $logFile = self::$logFile;
        if (!file_exists($logFile)) {
            return null;
        }

        $lines = file($logFile);
        $summary = [
            'total_requests' => 0,
            'avg_response_time' => 0,
            'max_response_time' => 0,
            'avg_memory_usage' => 0,
            'max_memory_usage' => 0,
            'slow_requests' => 0,
            'error_requests' => 0
        ];

        $totalResponseTime = 0;
        $totalMemoryUsage = 0;
        $cutoffTime = time() - ($hours * 3600);

        foreach ($lines as $line) {
            if (strpos($line, 'PERFORMANCE ALERT') !== false) {
                $summary['slow_requests']++;
                continue;
            }

            if (!preg_match('/\| (\d+)ms \| ([\d.]+)MB \| Status: (\d+)/', $line, $matches)) {
                continue;
            }

            $responseTime = (float)$matches[1];
            $memoryUsage = (float)$matches[2] * 1024 * 1024;
            $statusCode = (int)$matches[3];

            $summary['total_requests']++;
            $totalResponseTime += $responseTime;
            $totalMemoryUsage += $memoryUsage;

            if ($responseTime > $summary['max_response_time']) {
                $summary['max_response_time'] = $responseTime;
            }

            if ($memoryUsage > $summary['max_memory_usage']) {
                $summary['max_memory_usage'] = $memoryUsage;
            }

            if ($statusCode >= 400) {
                $summary['error_requests']++;
            }
        }

        if ($summary['total_requests'] > 0) {
            $summary['avg_response_time'] = $totalResponseTime / $summary['total_requests'];
            $summary['avg_memory_usage'] = $totalMemoryUsage / $summary['total_requests'];
        }

        return $summary;
    }

    /**
     * 清理旧日志
     */
    public static function cleanupOldLogs($days = 7) {
        $logDir = dirname(self::$logFile);
        $cutoffTime = time() - ($days * 86400);

        $files = glob($logDir . '/*.log');
        foreach ($files as $file) {
            if (filemtime($file) < $cutoffTime) {
                unlink($file);
            }
        }
    }

    /**
     * 启用监控
     */
    public static function enable() {
        self::$enabled = true;
    }

    /**
     * 禁用监控
     */
    public static function disable() {
        self::$enabled = false;
    }

    /**
     * 设置告警阈值
     */
    public static function setAlertThreshold($key, $value) {
        if (array_key_exists($key, self::$alertThresholds)) {
            self::$alertThresholds[$key] = $value;
        }
    }

    /**
     * 获取实时统计
     */
    public static function getRealTimeStats() {
        $memoryUsage = memory_get_usage(true);
        $memoryPeak = memory_get_peak_usage(true);
        $executionTime = (microtime(true) - self::$startTime) * 1000;

        return [
            'memory_usage' => [
                'current' => $memoryUsage,
                'peak' => $memoryPeak,
                'current_mb' => round($memoryUsage / (1024 * 1024), 2),
                'peak_mb' => round($memoryPeak / (1024 * 1024), 2)
            ],
            'execution_time' => [
                'ms' => round($executionTime, 2),
                'seconds' => round($executionTime / 1000, 2)
            ],
            'request' => self::$metrics['request'] ?? []
        ];
    }
}

// 自动初始化
PerformanceMonitor::init();
