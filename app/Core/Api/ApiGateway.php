<?php
/**
 * ApiGateway - 对外接口统一鉴权与限流网关
 *
 * 定位：站点对外 API 的唯一入口底座。所有对外开放接口都在动作方法里调用
 * `guard($scope)`，由网关集中完成「应用识别 → 状态校验 → 时间戳窗口防重放 →
 * 签名校验 → scope 授权 → 限流」六件事，任一不通过即输出标准错误 JSON 并终止。
 *
 * 约定（客户端签名算法）：
 *   stringToSign = app_key + "\n" + timestamp + "\n" + METHOD + "\n" + path + "\n" + canonicalQuery
 *   X-Sign       = hash_hmac('sha256', stringToSign, app_secret)   小写十六进制（64 字符）
 *
 *   - timestamp     : Unix 秒级时间戳，允许偏差 ±TIMESTAMP_WINDOW 秒（防重放）
 *   - path          : 请求 URL 的路径部分（如 /index.php）
 *   - canonicalQuery: 业务查询参数按 key 升序排列，逐项拼成 "k=v"，以 "&" 连接；
 *                     c / a / _token 等框架路由参数与以下划线开头的参数不参与签名。
 *
 * 所需请求头：X-App-Key / X-Timestamp / X-Sign
 *
 * 错误码约定（HTTP 状态码即 body.code）：
 *   400 参数错误 | 401 凭证缺失/无效/时间戳超期/签名不符 | 403 应用停用或 scope 不足 | 429 超出频率限制
 *
 * 来源可追溯：本类只读取数据库 api_apps / api_rate_limits，不改变任何既有控制器行为。
 *
 * @package qbcms\Core\Api
 */
namespace qbcms\Core\Api;

use qbcms\Core\Database;
use model\ApiAppModel;

class ApiGateway
{
    /** 时间戳允许偏差（秒），同时充当防重放窗口 */
    const TIMESTAMP_WINDOW = 300;

    /** 限流窗口长度（秒） */
    const RATE_WINDOW = 60;

    /** 不参与签名的保留查询参数 */
    const SIGN_EXCLUDED_QUERY_KEYS = ['c', 'a', '_token'];

    /** @var ApiAppModel */
    private $model;

    /** @var array|null 当前请求已认证的应用记录 */
    private $app = null;

    /** @var string 客户端 IP */
    private $clientIp = '';

    /** @var string 请求方法（大写） */
    private $method = 'GET';

    /** @var string 请求路径 */
    private $path = '/';

    public function __construct()
    {
        $this->model = new ApiAppModel();
    }

    // ================================================================
    // 主入口
    // ================================================================

    /**
     * 统一守卫：鉴权 + 限流 + scope 校验
     *
     * @param string $scope 需要的权限范围，空字符串表示仅要求通过鉴权
     * @return array 已认证的应用记录（含 app_id/app_key/scope 等）
     */
    public function guard($scope = '')
    {
        $this->clientIp = function_exists('get_client_ip') ? get_client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $this->method   = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $this->path     = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        // 1) 读取凭证
        $appKey    = trim((string)($this->header('X-App-Key') ?? ''));
        $timestamp = trim((string)($this->header('X-Timestamp') ?? ''));
        $sign      = strtolower(trim((string)($this->header('X-Sign') ?? '')));

        if ($appKey === '' || $timestamp === '' || $sign === '') {
            $this->fail(401, '缺少接口凭证：需同时提供 X-App-Key、X-Timestamp、X-Sign', 'missing_credential');
        }

        // 2) 应用识别
        $app = $this->model->findByKey($appKey);
        if (!$app) {
            $this->fail(401, '无效的接口凭证', 'invalid_app');
        }
        if ((int)($app['status'] ?? 0) !== 1) {
            $this->fail(403, '接口应用已停用', 'app_disabled');
        }

        // 3) 时间戳窗口（防重放）
        if (!ctype_digit($timestamp)) {
            $this->fail(400, '时间戳格式错误：应为 Unix 秒级整数', 'bad_timestamp');
        }
        $ts = (int)$timestamp;
        if (abs(time() - $ts) > self::TIMESTAMP_WINDOW) {
            $this->fail(401, '请求时间戳超出允许范围（±' . self::TIMESTAMP_WINDOW . ' 秒）', 'expired_timestamp');
        }

        // 4) 签名校验
        $expected = hash_hmac('sha256', $this->stringToSign($appKey, $timestamp), (string)$app['app_secret']);
        if ($sign === '' || !hash_equals($expected, $sign)) {
            $this->fail(401, '签名校验失败', 'bad_signature');
        }

        $this->app = $app;

        // 5) scope 授权
        if ($scope !== '' && !$this->hasScope($app, $scope)) {
            $this->fail(403, '应用无权访问该接口：缺少 scope ' . $scope, 'scope_denied');
        }

        // 6) 限流（app_key + IP 双维度、分钟桶）
        $limit = (int)($app['rate_limit'] ?? 0);
        if ($limit > 0) {
            $rate = $this->model->hitRate($appKey, $this->clientIp, $limit, self::RATE_WINDOW);
            header('X-RateLimit-Limit: ' . $limit);
            header('X-RateLimit-Remaining: ' . (int)$rate['remaining']);
            if (!$rate['allowed']) {
                header('Retry-After: ' . (int)$rate['retry_after']);
                $this->fail(429, '请求过于频繁，请稍后重试', 'rate_limited', [
                    'limit'       => $limit,
                    'retry_after' => (int)$rate['retry_after'],
                ]);
            }
        }

        $this->model->touchLastUsed($appKey);
        return $app;
    }

    /**
     * 计算待签名字符串（供网关内部与联调工具复现，暴露为公开方法便于自测）
     * @param string $appKey
     * @param string $timestamp
     * @return string
     */
    public function stringToSign($appKey, $timestamp)
    {
        return implode("\n", [
            (string)$appKey,
            (string)$timestamp,
            $this->method,
            $this->path,
            $this->canonicalQuery(),
        ]);
    }

    /**
     * 业务查询参数的规范化字符串（key 升序、值已由 PHP 解码、以 & 连接）
     * @return string
     */
    public function canonicalQuery()
    {
        $params = [];
        foreach ($_GET as $k => $v) {
            if (!is_string($k)) {
                continue;
            }
            if (in_array($k, self::SIGN_EXCLUDED_QUERY_KEYS, true)) {
                continue;
            }
            if ($k !== '' && $k[0] === '_') {
                continue;
            }
            if (is_array($v)) {
                // 数组参数统一按 "k[]" 逐元素拼接，元素顺序即原顺序
                foreach ($v as $item) {
                    $params[] = $k . '[]=' . (string)$item;
                }
                continue;
            }
            $params[] = $k . '=' . (string)$v;
        }
        usort($params, function ($a, $b) {
            $ka = substr($a, 0, strpos($a, '='));
            $kb = substr($b, 0, strpos($b, '='));
            if ($ka === $kb) {
                return strcmp($a, $b);
            }
            return strcmp($ka, $kb);
        });
        return implode('&', $params);
    }

    /**
     * 当前已认证应用（未认证时返回 null）
     * @return array|null
     */
    public function currentApp()
    {
        return $this->app;
    }

    /**
     * 成功响应（业务侧统一出口）
     * @param mixed $data
     * @param array $meta
     */
    public function ok($data, array $meta = [])
    {
        $this->json(200, [
            'code'    => 0,
            'success' => true,
            'data'    => $data,
            'meta'    => array_merge([
                'time'  => time(),
                'app'   => $this->app['app_key'] ?? '',
            ], $meta),
        ]);
    }

    /**
     * 失败响应（业务侧参数错误等可主动调用）
     * @param int    $httpCode
     * @param string $message
     * @param string $error 机器可读错误标识
     * @param array  $extra
     */
    public function fail($httpCode, $message, $error = '', array $extra = [])
    {
        $body = [
            'code'    => (int)$httpCode,
            'success' => false,
            'message' => (string)$message,
        ];
        if ($error !== '') {
            $body['error'] = $error;
        }
        if (!empty($extra)) {
            $body['details'] = $extra;
        }
        $this->json((int)$httpCode, $body);
    }

    // ================================================================
    // 内部工具
    // ================================================================

    /**
     * 读取请求头（兼容不同 SAPI 的 HTTP_ 前缀与大小写）
     * @param string $name 形如 X-App-Key
     * @return string|null
     */
    private function header($name)
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$key])) {
            return (string)$_SERVER[$key];
        }
        // 部分 SAPI 不填充 HTTP_*，仅提供 REDIRECT_HTTP_*
        $redirect = 'REDIRECT_' . $key;
        if (isset($_SERVER[$redirect])) {
            return (string)$_SERVER[$redirect];
        }
        return null;
    }

    /**
     * scope 判定：应用 scope 为空视为 *（全权）；
     * 精确匹配，或使用前缀通配（如 'content.*' 覆盖 'content.read'）。
     * @param array  $app
     * @param string $scope
     * @return bool
     */
    private function hasScope(array $app, $scope)
    {
        $raw = isset($app['scope']) ? (string)$app['scope'] : '';
        $scopes = [];
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $scopes = array_values(array_filter(array_map('strval', $decoded), 'strlen'));
            } else {
                $scopes = array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
            }
        }
        if (empty($scopes)) {
            $scopes = ['*'];
        }
        foreach ($scopes as $granted) {
            if ($granted === '*' || $granted === $scope) {
                return true;
            }
            if (substr($granted, -1) === '*') {
                $prefix = substr($granted, 0, -1);
                if ($prefix !== '' && strpos((string)$scope, $prefix) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 输出 JSON 并终止
     * @param int   $httpCode
     * @param array $body
     */
    private function json($httpCode, array $body)
    {
        if (function_exists('json_output')) {
            json_output($body, (int)$httpCode);
            return;
        }
        // 极端情况下 Helper 未加载时的兜底
        http_response_code((int)$httpCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * 数据库实例（供业务控制器复用，避免重复取单例）
     * @return Database
     */
    public function db()
    {
        return Database::getInstance();
    }
}