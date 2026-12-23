<?php
/**
 * 数据库连接池和查询优化器
 * 提高数据库查询效率，减少内网穿透场景下的延迟
 */

class DatabaseOptimizer {

    private static $connections = [];
    private static $connectionPool = [];
    private static $maxPoolSize = 10;
    private static $queryCache = [];
    private static $cacheEnabled = true;
    private static $slowQueryThreshold = 1000; // 慢查询阈值（毫秒）

    /**
     * 获取数据库连接（带连接池）
     */
    public static function getConnection($forceNew = false) {
        $poolKey = self::getPoolKey();

        if (!$forceNew && isset(self::$connectionPool[$poolKey]) && !empty(self::$connectionPool[$poolKey])) {
            $pdo = array_pop(self::$connectionPool[$poolKey]);
            try {
                // 测试连接是否有效
                $pdo->getAttribute(PDO::ATTR_SERVER_INFO);
                return $pdo;
            } catch (PDOException $e) {
                // 连接已失效，重新创建
            }
        }

        return self::createNewConnection();
    }

    /**
     * 创建新的数据库连接
     */
    private static function createNewConnection() {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                // 连接优化
                PDO::ATTR_PERSISTENT => false, // 不使用持久连接，避免连接池问题
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4",
                PDO::ATTR_TIMEOUT => 10,
            ];
            return new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log("数据库连接失败: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * 归还连接到连接池
     */
    public static function releaseConnection($pdo) {
        if (!$pdo) {
            return;
        }

        $poolKey = self::getPoolKey();

        if (!isset(self::$connectionPool[$poolKey])) {
            self::$connectionPool[$poolKey] = [];
        }

        // 限制连接池大小
        if (count(self::$connectionPool[$poolKey]) < self::$maxPoolSize) {
            self::$connectionPool[$poolKey][] = $pdo;
        } else {
            // 超过限制，关闭连接
            $pdo = null;
        }
    }

    /**
     * 获取连接池键
     */
    private static function getPoolKey() {
        return md5(DB_HOST . DB_PORT . DB_NAME . DB_USER);
    }

    /**
     * 执行查询（带缓存和性能监控）
     */
    public static function query($sql, $params = [], $cacheKey = null, $cacheTimeout = 300) {
        $startTime = microtime(true);

        // 检查查询缓存
        if ($cacheKey && self::$cacheEnabled) {
            $cached = self::getQueryCache($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        try {
            $pdo = self::getConnection();
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $result = $stmt->fetchAll();

            // 记录查询时间
            $duration = (microtime(true) - $startTime) * 1000;
            self::logQuery($sql, $duration, $params);

            // 缓存结果
            if ($cacheKey && self::$cacheEnabled) {
                self::setQueryCache($cacheKey, $result, $cacheTimeout);
            }

            return $result;
        } catch (PDOException $e) {
            error_log("查询失败: " . $e->getMessage());
            error_log("SQL: " . $sql);
            error_log("Params: " . json_encode($params));
            throw $e;
        } finally {
            if (isset($pdo)) {
                self::releaseConnection($pdo);
            }
        }
    }

    /**
     * 执行更新操作
     */
    public static function execute($sql, $params = []) {
        $startTime = microtime(true);

        try {
            $pdo = self::getConnection();
            $stmt = $pdo->prepare($sql);
            $result = $stmt->execute($params);

            // 记录执行时间
            $duration = (microtime(true) - $startTime) * 1000;
            self::logQuery($sql, $duration, $params);

            // 清除相关缓存
            self::clearRelatedCache($sql);

            return $result;
        } catch (PDOException $e) {
            error_log("执行失败: " . $e->getMessage());
            error_log("SQL: " . $sql);
            error_log("Params: " . json_encode($params));
            throw $e;
        } finally {
            if (isset($pdo)) {
                self::releaseConnection($pdo);
            }
        }
    }

    /**
     * 获取查询缓存
     */
    private static function getQueryCache($key) {
        $cacheFile = self::getCacheFilePath($key);

        if (file_exists($cacheFile)) {
            $data = file_get_contents($cacheFile);
            $cached = json_decode($data, true);

            // 检查是否过期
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
     * 设置查询缓存
     */
    private static function setQueryCache($key, $data, $timeout) {
        $cacheFile = self::getCacheFilePath($key);
        $cacheDir = dirname($cacheFile);

        if (!file_exists($cacheDir)) {
            mkdir($cacheDir, 0777, true);
        }

        $cacheData = [
            'timestamp' => time(),
            'timeout' => $timeout,
            'data' => $data
        ];

        try {
            file_put_contents($cacheFile, json_encode($cacheData), LOCK_EX);
        } catch (Exception $e) {
            error_log("缓存写入失败: " . $e->getMessage());
        }
    }

    /**
     * 获取缓存文件路径
     */
    private static function getCacheFilePath($key) {
        $cacheDir = __DIR__ . '/../../cache/db/';
        return $cacheDir . md5($key) . '.cache';
    }

    /**
     * 清除相关缓存
     */
    private static function clearRelatedCache($sql) {
        // 根据表名清除缓存
        $tables = ['patients', 'doctors', 'messages', 'injection_records'];
        foreach ($tables as $table) {
            if (stripos($sql, $table) !== false) {
                self::clearTableCache($table);
                break;
            }
        }
    }

    /**
     * 清除表缓存
     */
    public static function clearTableCache($tableName) {
        $cacheDir = __DIR__ . '/../../cache/db/';
        $pattern = $cacheDir . '*';

        $files = glob($pattern);
        if ($files) {
            foreach ($files as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
        }
    }

    /**
     * 记录查询性能
     */
    private static function logQuery($sql, $duration, $params = []) {
        $isSlowQuery = $duration > self::$slowQueryThreshold;

        if ($isSlowQuery) {
            error_log(sprintf(
                "[慢查询警告] 执行时间: %.2fms | SQL: %s | 参数: %s",
                $duration,
                substr($sql, 0, 500),
                json_encode($params)
            ));
        }

        // 记录到性能日志
        $logFile = __DIR__ . '/../../logs/query_performance.log';
        $logDir = dirname($logFile);

        if (!file_exists($logDir)) {
            mkdir($logDir, 0777, true);
        }

        $logEntry = sprintf(
            "[%s] %s | %.2fms | %s\n",
            date('Y-m-d H:i:s'),
            $isSlowQuery ? '[SLOW]' : '[OK]',
            $duration,
            substr($sql, 0, 200)
        );

        file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);
    }

    /**
     * 批量查询优化
     */
    public static function batchQuery($queries) {
        $results = [];

        foreach ($queries as $query) {
            $cacheKey = $query['cache_key'] ?? null;
            $sql = $query['sql'];
            $params = $query['params'] ?? [];
            $cacheTimeout = $query['cache_timeout'] ?? 300;

            try {
                $result = self::query($sql, $params, $cacheKey, $cacheTimeout);
                $results[$query['key']] = [
                    'success' => true,
                    'data' => $result
                ];
            } catch (Exception $e) {
                $results[$query['key']] = [
                    'success' => false,
                    'error' => $e->getMessage()
                ];
            }
        }

        return $results;
    }

    /**
     * 分页查询优化
     */
    public static function paginatedQuery($sql, $params, $page, $pageSize, $cacheKey = null) {
        $offset = ($page - 1) * $pageSize;

        // 获取总数
        $countSql = preg_replace('/SELECT.*?FROM/i', 'SELECT COUNT(*) as total FROM', $sql);
        $countSql = preg_replace('/ORDER BY.*$/i', '', $countSql);
        $countSql = preg_replace('/LIMIT.*$/i', '', $countSql);

        $countResult = self::query($countSql, $params, $cacheKey . '_count', 300);
        $total = $countResult[0]['total'] ?? 0;

        // 获取分页数据
        $paginatedSql = $sql . " LIMIT {$pageSize} OFFSET {$offset}";
        $data = self::query($paginatedSql, $params, $cacheKey . "_page_{$page}", 300);

        return [
            'data' => $data,
            'pagination' => [
                'page' => (int)$page,
                'pageSize' => (int)$pageSize,
                'total' => (int)$total,
                'totalPages' => ceil($total / $pageSize),
                'hasNext' => $page < ceil($total / $pageSize),
                'hasPrev' => $page > 1
            ]
        ];
    }

    /**
     * 启用查询缓存
     */
    public static function enableCache() {
        self::$cacheEnabled = true;
    }

    /**
     * 禁用查询缓存
     */
    public static function disableCache() {
        self::$cacheEnabled = false;
    }

    /**
     * 清理连接池
     */
    public static function cleanupPool() {
        foreach (self::$connectionPool as $poolKey => $connections) {
            foreach ($connections as $pdo) {
                $pdo = null;
            }
        }
        self::$connectionPool = [];
    }

    /**
     * 获取连接池状态
     */
    public static function getPoolStatus() {
        $status = [];

        foreach (self::$connectionPool as $poolKey => $connections) {
            $status[$poolKey] = count($connections);
        }

        return $status;
    }
}

// 自动初始化缓存目录
$cacheDir = __DIR__ . '/../../cache/db/';
if (!file_exists($cacheDir)) {
    mkdir($cacheDir, 0777, true);
}
