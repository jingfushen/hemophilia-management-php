<?php
/**
 * API 缓存包装器
 * 为现有 API 提供智能缓存功能，减少数据库查询
 * 
 * 使用方法:
 * 1. 在 API 文件顶部引入: require_once 'includes/cache-wrapper.php'
 * 2. 使用 CacheWrapper::wrap() 包装原有的数据处理逻辑
 */

class CacheWrapper {
    
    private static $cacheEnabled = true;
    private static $defaultTimeout = 300; // 默认5分钟
    
    /**
     * 智能缓存包装器
     * 
     * @param callable $dataCallback 获取数据的回调函数
     * @param string $cacheKey 缓存键
     * @param int $timeout 缓存超时时间（秒）
     * @param callable|null $condition 缓存条件回调
     * @return array 处理后的数据
     */
    public static function wrap($dataCallback, $cacheKey, $timeout = null, $condition = null) {
        $timeout = $timeout ?? self::$defaultTimeout;
        
        // 检查是否应该跳过缓存
        if ($condition && !call_user_func($condition)) {
            return call_user_func($dataCallback);
        }
        
        // 尝试从缓存获取
        if (self::$cacheEnabled) {
            $cachedData = self::getFromCache($cacheKey);
            if ($cachedData !== null) {
                // 添加缓存命中标记
                $cachedData['_cached'] = true;
                $cachedData['_cache_time'] = date('Y-m-d H:i:s');
                return $cachedData;
            }
        }
        
        // 执行原始逻辑获取数据
        $startTime = microtime(true);
        $data = call_user_func($dataCallback);
        $executionTime = (microtime(true) - $startTime) * 1000;
        
        // 记录执行时间
        self::logQueryTime($cacheKey, $executionTime);
        
        // 存入缓存
        if (self::$cacheEnabled && $data !== null) {
            self::saveToCache($cacheKey, $data, $timeout);
        }
        
        return $data;
    }
    
    /**
     * 从缓存获取数据
     * 
     * @param string $cacheKey 缓存键
     * @return mixed|null 缓存数据或null
     */
    private static function getFromCache($cacheKey) {
        if (!self::isCacheAvailable()) {
            return null;
        }
        
        $cacheFile = self::getCachePath($cacheKey);
        
        if (file_exists($cacheFile)) {
            $data = file_get_contents($cacheFile);
            $cached = unserialize($data);

            if ($cached === false && $data !== serialize(false)) {
                error_log('Cache corrupted: ' . $cacheKey);
                unlink($cacheFile);
                return null;
            }

            if (time() - $cached['timestamp'] < $cached['timeout']) {
                return $cached['data'];
            } else {
                // 删除过期缓存
                unlink($cacheFile);
            }
        }
        
        return null;
    }
    
    /**
     * 保存数据到缓存
     * 
     * @param string $cacheKey 缓存键
     * @param mixed $data 数据
     * @param int $timeout 超时时间
     * @return bool 是否成功
     */
    private static function saveToCache($cacheKey, $data, $timeout) {
        if (!self::isCacheAvailable()) {
            return false;
        }
        
        $cacheFile = self::getCachePath($cacheKey);
        
        $cacheData = [
            'timestamp' => time(),
            'timeout' => $timeout,
            'data' => $data
        ];
        
        try {
            file_put_contents($cacheFile, serialize($cacheData), LOCK_EX);
            return true;
        } catch (Exception $e) {
            error_log("缓存写入失败: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * 获取缓存文件路径
     * 
     * @param string $cacheKey 缓存键
     * @return string 缓存文件路径
     */
    private static function getCachePath($cacheKey) {
        $cacheDir = __DIR__ . '/../../cache/api/';
        
        if (!file_exists($cacheDir)) {
            mkdir($cacheDir, 0777, true);
        }
        
        return $cacheDir . md5($cacheKey) . '.cache';
    }
    
    /**
     * 检查缓存是否可用
     * 
     * @return bool
     */
    private static function isCacheAvailable() {
        $cacheDir = __DIR__ . '/../../cache/';
        return is_writable($cacheDir);
    }
    
    /**
     * 清除缓存
     * 
     * @param string|null $cacheKey 缓存键，null则清除所有
     * @return bool
     */
    public static function clearCache($cacheKey = null) {
        $cacheDir = __DIR__ . '/../../cache/api/';
        
        if ($cacheKey) {
            $cacheFile = self::getCachePath($cacheKey);
            if (file_exists($cacheFile)) {
                return unlink($cacheFile);
            }
        } else {
            // 清除所有缓存
            $files = glob($cacheDir . '*.cache');
            $success = true;
            foreach ($files as $file) {
                if (file_exists($file) && !unlink($file)) {
                    $success = false;
                }
            }
            return $success;
        }
        
        return false;
    }
    
    /**
     * 记录查询时间
     * 
     * @param string $key 查询标识
     * @param float $time 执行时间（毫秒）
     */
    private static function logQueryTime($key, $time) {
        if ($time > 1000) { // 慢查询（超过1秒）
            error_log(sprintf(
                "[慢查询警告] %s - %.2fms",
                $key,
                $time
            ));
        }
    }
    
    /**
     * 生成缓存键
     * 
     * @param string $prefix 前缀
     * @param array $params 参数数组
     * @return string
     */
    public static function generateKey($prefix, $params = []) {
        $params['user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $params['ip'] = $_SERVER['REMOTE_ADDR'] ?? '';
        
        return $prefix . '_' . md5(serialize($params));
    }
    
    /**
     * 禁用缓存
     */
    public static function disableCache() {
        self::$cacheEnabled = false;
    }
    
    /**
     * 启用缓存
     */
    public static function enableCache() {
        self::$cacheEnabled = true;
    }
}

/**
 * 缓存辅助函数
 */

/**
 * 快速缓存包装函数
 * 
 * @param callable $callback 回调函数
 * @param string $key 缓存键
 * @param int $timeout 超时时间
 * @return mixed
 */
function cache($callback, $key, $timeout = 300) {
    return CacheWrapper::wrap($callback, $key, $timeout);
}

/**
 * 清除缓存
 * 
 * @param string|null $key 缓存键
 * @return bool
 */
function clearCache($key = null) {
    return CacheWrapper::clearCache($key);
}

/**
 * 生成API缓存键
 * 
 * @param string $apiName API名称
 * @return string
 */
function generateApiCacheKey($apiName) {
    $params = $_GET + $_POST;
    return CacheWrapper::generateKey($apiName, $params);
}
