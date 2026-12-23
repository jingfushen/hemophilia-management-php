<?php
/**
 * 性能优化工具类
 * 提供缓存、数据压缩、请求优化等功能
 */

class PerformanceOptimizer {
    
    private static $cacheDir = null;
    private static $cacheEnabled = true;
    private static $cacheTimeout = 300; // 默认缓存5分钟
    
    /**
     * 初始化性能优化器
     */
    public static function init() {
        self::$cacheDir = __DIR__ . '/../../cache/api/';
        
        // 创建缓存目录
        if (!file_exists(self::$cacheDir)) {
            mkdir(self::$cacheDir, 0777, true);
        }
        
        // 启用输出缓冲
        ob_start();
    }
    
    /**
     * 获取缓存数据
     * 
     * @param string $key 缓存键
     * @param int $timeout 超时时间（秒）
     * @return mixed|null 缓存数据或null
     */
    public static function getCache($key, $timeout = null) {
        if (!self::$cacheEnabled) {
            return null;
        }
        
        $timeout = $timeout ?? self::$cacheTimeout;
        $cacheFile = self::$cacheDir . md5($key) . '.cache';
        
        if (file_exists($cacheFile)) {
            $fileTime = filemtime($cacheFile);
            if (time() - $fileTime < $timeout) {
                $data = file_get_contents($cacheFile);
                return json_decode($data, true);
            } else {
                // 删除过期缓存
                unlink($cacheFile);
            }
        }
        
        return null;
    }
    
    /**
     * 设置缓存数据
     * 
     * @param string $key 缓存键
     * @param mixed $data 缓存数据
     * @return bool 是否成功
     */
    public static function setCache($key, $data) {
        if (!self::$cacheEnabled) {
            return false;
        }
        
        $cacheFile = self::$cacheDir . md5($key) . '.cache';
        
        try {
            file_put_contents($cacheFile, json_encode($data), LOCK_EX);
            return true;
        } catch (Exception $e) {
            error_log("缓存写入失败: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * 清除缓存
     * 
     * @param string $key 缓存键，如果为空则清除所有缓存
     */
    public static function clearCache($key = null) {
        if ($key) {
            $cacheFile = self::$cacheDir . md5($key) . '.cache';
            if (file_exists($cacheFile)) {
                unlink($cacheFile);
            }
        } else {
            // 清除所有缓存
            $files = glob(self::$cacheDir . '*.cache');
            foreach ($files as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
        }
    }
    
    /**
     * 启用Gzip压缩输出
     */
    public static function enableCompression() {
        if (!ob_get_level()) {
            ob_start();
        }

        if (!ini_get('zlib.output_compression')) {
            ini_set('zlib.output_compression', 'On');
        }
    }
    
    /**
     * 优化JSON响应
     * 
     * @param array $data 响应数据
     * @param bool $removeNulls 是否移除null值
     * @return string 优化后的JSON字符串
     */
    public static function optimizeJson($data, $removeNulls = true) {
        if ($removeNulls) {
            $data = self::removeNullValues($data);
        }
        
        // 使用最小化JSON输出
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_NUMERIC_CHECK);
    }
    
    /**
     * 递归移除数组中的null值
     * 
     * @param array $array 输入数组
     * @return array 清理后的数组
     */
    private static function removeNullValues($array) {
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $array[$key] = self::removeNullValues($value);
            } elseif ($value === null) {
                unset($array[$key]);
            }
        }
        return $array;
    }
    
    /**
     * 设置缓存头
     * 
     * @param int $seconds 缓存时间（秒）
     */
    public static function setCacheHeaders($seconds = 300) {
        header("Cache-Control: public, max-age={$seconds}");
        header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $seconds) . ' GMT');
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
    }
    
    /**
     * 设置不缓存头
     */
    public static function setNoCacheHeaders() {
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
    
    /**
     * 分页优化
     * 
     * @param int $page 当前页码
     * @param int $pageSize 每页数量
     * @param int $total 总数
     * @return array 分页信息
     */
    public static function optimizePagination($page, $pageSize, $total) {
        $totalPages = ceil($total / $pageSize);
        
        return [
            'page' => (int)$page,
            'pageSize' => (int)$pageSize,
            'total' => (int)$total,
            'totalPages' => (int)$totalPages,
            'hasNext' => $page < $totalPages,
            'hasPrev' => $page > 1
        ];
    }
    
    /**
     * 记录API响应时间
     * 
     * @param string $apiName API名称
     * @param float $startTime 开始时间
     */
    public static function logResponseTime($apiName, $startTime) {
        $endTime = microtime(true);
        $duration = round(($endTime - $startTime) * 1000, 2);
        
        // 记录到日志文件
        $logFile = __DIR__ . '/../../logs/performance.log';
        $logDir = dirname($logFile);
        
        if (!file_exists($logDir)) {
            mkdir($logDir, 0777, true);
        }
        
        $logEntry = sprintf(
            "[%s] %s - %sms\n",
            date('Y-m-d H:i:s'),
            $apiName,
            $duration
        );
        
        file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);
        
        // 如果响应时间过长，记录警告
        if ($duration > 1000) {
            error_log("慢查询警告: {$apiName} 响应时间 {$duration}ms");
        }
    }
}

// 自动初始化
PerformanceOptimizer::init();
