<?php
/**
 * API 响应优化器
 * 提供响应压缩、缓存控制、数据过滤等功能
 */

class APIResponseOptimizer {

    private static $compressionEnabled = true;
    private static $minifyJSON = true;
    private static $debugMode = false;
    private static $acceptGzip = false;

    /**
     * 初始化
     */
    public static function init() {
        self::setupHeaders();
        self::setupCompression();
    }

    /**
     * 设置响应头
     */
    private static function setupHeaders() {
        // 禁用不必要的头
        header_remove('X-Powered-By');

        // CORS 配置（由 config.php 统一处理）
        // header('Access-Control-Allow-Origin: *');
        // header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        // header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Login-Type, X-User-Id');
    }

    /**
     * 设置压缩
     */
    private static function setupCompression() {
        if (self::$compressionEnabled) {
            $acceptEncoding = $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '';
            if (strpos($acceptEncoding, 'gzip') !== false) {
                self::$acceptGzip = true;
            }
        }
    }

    /**
     * 优化 JSON 响应
     */
    public static function json($data, $options = null) {
        if ($options === null) {
            $options = JSON_UNESCAPED_UNICODE | JSON_NUMERIC_CHECK;
        }

        if (self::$minifyJSON) {
            $options |= JSON_UNESCAPED_SLASHES;
        }

        return json_encode($data, $options);
    }

    /**
     * 发送成功响应
     */
    public static function success($message = '操作成功', $data = [], $extra = []) {
        $response = array_merge([
            'success' => true,
            'message' => $message,
            'data' => $data
        ], $extra);

        self::sendResponse($response);
    }

    /**
     * 发送错误响应
     */
    public static function error($message = '操作失败', $errorCode = 400, $data = []) {
        http_response_code($errorCode);
        $response = [
            'success' => false,
            'message' => $message,
            'error_code' => $errorCode
        ];

        if (!empty($data)) {
            $response['data'] = $data;
        }

        self::sendResponse($response);
    }

    /**
     * 发送响应
     */
    private static function sendResponse($response) {
        if (self::$debugMode) {
            $response['_debug'] = [
                'memory_usage' => memory_get_usage(true),
                'execution_time' => microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'],
                'queries' => DatabaseOptimizer::getPoolStatus()
            ];
        }

        $response = self::removeEmptyValues($response);

        $json = self::json($response);

        if (self::$acceptGzip && !ini_get('zlib.output_compression')) {
            $json = gzencode($json, 9);
            header('Content-Encoding: gzip');
            header('Vary: Accept-Encoding');
        }

        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . strlen($json));
        echo $json;
        exit;
    }

    /**
     * 移除空值
     */
    private static function removeEmptyValues($data) {
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $data[$key] = self::removeEmptyValues($value);
                } elseif ($value === null || $value === '') {
                    unset($data[$key]);
                }
            }
        }
        return $data;
    }

    /**
     * 设置缓存头
     */
    public static function setCache($seconds = 300) {
        header("Cache-Control: public, max-age={$seconds}");
        header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $seconds) . ' GMT');
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
    }

    /**
     * 设置不缓存
     */
    public static function setNoCache() {
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
    }

    /**
     * 启用压缩
     */
    public static function enableCompression() {
        self::$compressionEnabled = true;
    }

    /**
     * 禁用压缩
     */
    public static function disableCompression() {
        self::$compressionEnabled = false;
    }

    /**
     * 启用调试模式
     */
    public static function enableDebug() {
        self::$debugMode = true;
    }

    /**
     * 禁用调试模式
     */
    public static function disableDebug() {
        self::$debugMode = false;
    }

    /**
     * 流式响应（适用于大数据量）
     */
    public static function streamResponse($callback, $chunkSize = 4096) {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Accel-Buffering: no'); // 禁用 Nginx 缓冲

        echo '{"success":true,"data":[';

        $first = true;
        $callback(function($data) use (&$first) {
            if (!$first) {
                echo ',';
            }
            $first = false;
            echo self::json($data);
            flush();
        });

        echo ']}';
        exit;
    }

    /**
     * 分块响应
     */
    public static function chunkedResponse($data, $chunkSize = 100) {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Accel-Buffering: no');

        $total = count($data);
        $chunks = array_chunk($data, $chunkSize);

        echo '{"success":true,"data":{';
        echo '"total":' . $total . ',';
        echo '"chunkSize":' . $chunkSize . ',';
        echo '"chunks":[';

        for ($i = 0; $i < count($chunks); $i++) {
            if ($i > 0) {
                echo ',';
            }
            echo self::json($chunks[$i]);
            flush();
        }

        echo ']}}';
        exit;
    }
}

// 自动初始化
APIResponseOptimizer::init();
