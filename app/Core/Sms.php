<?php
/**
 * Sms - 短信发送（通知 / 验证码）
 *
 * 定位：与 Mailer 平级的「出口通道」，把短信服务商的差异收敛在一个类里，
 * 业务代码只关心「发给谁、用哪个模板、哪些变量」，不关心签名算法与报文格式。
 *
 * 支持的服务商：
 *   - aliyun  阿里云短信（SendSms，RPC 签名 HMAC-SHA1，2017-05-25 版）
 *   - tencent 腾讯云短信（SendSms，TC3-HMAC-SHA256，2021-01-11 版）
 *   - custom  自定义 HTTP 接口（URL + 方法 + 报文体模板 + 成功关键字），
 *             用于对接聚合短信平台、自建网关或企业内网短信服务
 *
 * 设计约定：
 *   1. 配置全部来自 site_config()（后台「网站设置 → 短信通知」），密钥以 SecretBox 加密落库；
 *   2. 任何失败都不抛异常到调用方，只返回 ['ok'=>bool,'message'=>string]，通知失败不影响主流程
 *      （注册、留言、业务流转都不因短信不可用而中断）；
 *   3. 每次真实投递都写 sms_logs，既是发送记录也是「单号每日上限 / 最小间隔」的计数依据；
 *   4. 模板参数统一用「变量名有序列表」表达：阿里云按名成 JSON 对象，腾讯云按序成数组，
 *      两种服务商共用一套后台配置，切换服务商不必重配参数顺序。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class Sms
{
    const PROVIDER_ALIYUN  = 'aliyun';
    const PROVIDER_TENCENT = 'tencent';
    const PROVIDER_CUSTOM  = 'custom';

    /** 场景：验证码（登录 / 找回密码 / 绑定手机） */
    const SCENE_CODE = 'code';

    /** 场景：业务通知（注册欢迎、业务状态、管理员提醒） */
    const SCENE_NOTIFY = 'notify';

    /** 默认参数顺序 */
    const DEFAULT_CODE_PARAMS   = 'code';
    const DEFAULT_NOTIFY_PARAMS = 'content';

    /** 请求超时（秒） */
    const TIMEOUT = 8;

    /** @var string aliyun | tencent | custom */
    private $provider = self::PROVIDER_ALIYUN;
    private $accessKey = '';
    private $accessSecret = '';
    private $appId = '';          // 腾讯云短信应用 SdkAppId
    private $signName = '';
    private $region = '';
    private $endpoint = '';       // 自定义接口地址（也用于覆盖官方域名）

    private $tplCode = '';
    private $tplCodeParams = self::DEFAULT_CODE_PARAMS;
    private $tplNotify = '';
    private $tplNotifyParams = self::DEFAULT_NOTIFY_PARAMS;

    private $customMethod = 'POST';
    private $customBody = '';
    private $customHeaders = '';
    private $customSuccess = '';

    private $dailyLimit = 10;
    private $minInterval = 60;

    // ================================================================
    // 构造与配置
    // ================================================================

    /**
     * 从网站设置构造实例
     *
     * @return self
     */
    public static function fromSettings()
    {
        $s = function_exists('site_config') ? site_config() : [];
        if (!is_array($s)) {
            $s = [];
        }

        $m = new self();
        $m->provider     = self::normalizeProvider($s['sms_provider'] ?? self::PROVIDER_ALIYUN);
        $m->accessKey    = trim((string)($s['sms_access_key'] ?? ''));
        $m->accessSecret = self::resolveSecret((string)($s['sms_access_secret'] ?? ''));
        $m->appId        = trim((string)($s['sms_app_id'] ?? ''));
        $m->signName     = trim((string)($s['sms_sign_name'] ?? ''));
        $m->region       = trim((string)($s['sms_region'] ?? ''));
        $m->endpoint     = trim((string)($s['sms_endpoint'] ?? ''));

        $m->tplCode        = trim((string)($s['sms_tpl_code'] ?? ''));
        $m->tplCodeParams  = self::normalizeParams($s['sms_tpl_code_params'] ?? '', self::DEFAULT_CODE_PARAMS);
        $m->tplNotify      = trim((string)($s['sms_tpl_notify'] ?? ''));
        $m->tplNotifyParams = self::normalizeParams($s['sms_tpl_notify_params'] ?? '', self::DEFAULT_NOTIFY_PARAMS);

        $m->customMethod  = strtoupper(trim((string)($s['sms_custom_method'] ?? 'POST'))) === 'GET' ? 'GET' : 'POST';
        $m->customBody    = (string)($s['sms_custom_body'] ?? '');
        $m->customHeaders = (string)($s['sms_custom_headers'] ?? '');
        $m->customSuccess = trim((string)($s['sms_custom_success'] ?? ''));

        $m->dailyLimit  = max(0, (int)($s['sms_daily_limit'] ?? 10));
        $m->minInterval = max(0, (int)($s['sms_min_interval'] ?? 60));

        return $m;
    }

    /**
     * 解析密钥：库中为密文时解密，历史明文原样使用，密钥损坏返回空串
     *
     * @param string $stored
     * @return string
     */
    private static function resolveSecret($stored)
    {
        $stored = trim((string)$stored);
        if ($stored === '') {
            return '';
        }
        if (!SecretBox::isEncrypted($stored)) {
            return $stored;
        }
        try {
            return SecretBox::decrypt($stored);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 服务商取值收敛，非法值回落阿里云
     */
    private static function normalizeProvider($provider)
    {
        $provider = strtolower(trim((string)$provider));
        $allowed  = [self::PROVIDER_ALIYUN, self::PROVIDER_TENCENT, self::PROVIDER_CUSTOM];
        return in_array($provider, $allowed, true) ? $provider : self::PROVIDER_ALIYUN;
    }

    /**
     * 参数顺序字符串 → 数组（去空、去重、只留合法变量名）
     */
    private static function normalizeParams($raw, $default)
    {
        $raw = trim((string)$raw);
        if ($raw === '') {
            $raw = $default;
        }
        $names = [];
        foreach (preg_split('/[\s,，]+/', $raw) as $name) {
            $name = trim($name);
            if ($name !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        return $names ? implode(',', $names) : $default;
    }

    /**
     * 总开关 + 接入参数是否就绪
     *
     * @return bool
     */
    public static function enabled()
    {
        if (!function_exists('site_config')) {
            return false;
        }
        try {
            return (string)site_config('sms_enabled', '0') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 验证码通道是否可用（总开关 + 接入参数 + 验证码模板）
     *
     * 前台「手机找回密码」等入口用它决定是否展示手机通道，
     * 避免用户选了手机却注定收不到验证码。
     *
     * @return bool
     */
    public static function isCodeReady()
    {
        try {
            if (!self::enabled()) {
                return false;
            }
            $m = self::fromSettings();
            return $m->isConfigured() && $m->tplCode !== '';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 当前配置是否足以发出一条短信（不含总开关）
     *
     * @return bool
     */
    public function isConfigured()
    {
        if ($this->provider === self::PROVIDER_CUSTOM) {
            return $this->customUrl() !== '' && $this->signName !== '';
        }
        if ($this->accessKey === '' || $this->accessSecret === '' || $this->signName === '') {
            return false;
        }
        if ($this->provider === self::PROVIDER_TENCENT && $this->appId === '') {
            return false;
        }
        return true;
    }

    // ================================================================
    // 对外发送入口
    // ================================================================

    /**
     * 发送通知类短信（注册欢迎、业务状态、管理员提醒）
     *
     * @param string $phone   手机号
     * @param string $content 通知正文（自定义接口/单参数模板直接使用；多参数模板可作为 {content} 变量）
     * @param array  $vars    其余模板变量，如 ['name'=>'张三']
     * @return array ['ok'=>bool,'message'=>string]
     */
    public static function notify($phone, $content, array $vars = [])
    {
        try {
            $m = self::fromSettings();
            if (!self::enabled()) {
                return self::result(false, '短信通知未开启');
            }
            if ($m->tplNotify === '') {
                return self::result(false, '未配置通知类短信模板');
            }
            $vars = array_merge(['content' => (string)$content], $vars);
            // 正文支持 {site_name} 占位符，避免每个调用点各拼一遍站名
            $siteName = function_exists('site_config') ? (string)site_config('site_name', '本站') : '本站';
            $vars['content'] = str_replace('{site_name}', $siteName, $vars['content']);
            return $m->send($phone, $m->tplNotify, $vars, $m->tplNotifyParams, self::SCENE_NOTIFY);
        } catch (\Throwable $e) {
            return self::result(false, '短信发送异常：' . $e->getMessage());
        }
    }

    /**
     * 发送验证码短信
     *
     * 验证码的生成、存储与校验由调用方负责（如会员手机验证流程），
     * 本方法只负责把 6 位数字按验证码模板发出去。
     *
     * @param string $phone
     * @param string $code
     * @return array
     */
    public static function sendCode($phone, $code)
    {
        try {
            $m = self::fromSettings();
            if (!self::enabled()) {
                return self::result(false, '短信通知未开启');
            }
            if ($m->tplCode === '') {
                return self::result(false, '未配置验证码短信模板');
            }
            return $m->send($phone, $m->tplCode, ['code' => (string)$code], $m->tplCodeParams, self::SCENE_CODE);
        } catch (\Throwable $e) {
            return self::result(false, '短信发送异常：' . $e->getMessage());
        }
    }

    /**
     * 管理员提醒：发往后台设置的「管理员手机号」
     *
     * @param string $content
     * @param string $settingKey 场景开关键（sms_admin_guestbook / sms_admin_comment / sms_admin_business）
     * @param array  $vars
     * @return array
     */
    public static function notifyAdmin($content, $settingKey = '', array $vars = [])
    {
        try {
            if (!self::enabled()) {
                return self::result(false, '短信通知未开启');
            }
            if ($settingKey !== '' && (string)site_config($settingKey, '0') !== '1') {
                return self::result(false, '该场景的管理员短信提醒未开启');
            }
            $phone = self::normalizePhone((string)site_config('sms_admin_phone', ''));
            if ($phone === '') {
                return self::result(false, '未配置管理员手机号');
            }
            return self::notify($phone, $content, $vars);
        } catch (\Throwable $e) {
            return self::result(false, '短信发送异常：' . $e->getMessage());
        }
    }

    /**
     * 按模板发送（核心流程：频率限制 → 调用服务商 → 写发送记录）
     *
     * @param string $phone        手机号（可带 +86 / 空格 / 短横线）
     * @param string $templateId   服务商模板 ID
     * @param array  $vars         变量表
     * @param string $paramNames   该模板的变量顺序（逗号分隔）
     * @param string $scene        code | notify
     * @return array ['ok'=>bool,'message'=>string,'request_id'=>string]
     */
    public function send($phone, $templateId, array $vars, $paramNames, $scene = self::SCENE_NOTIFY)
    {
        $phone = self::normalizePhone($phone);
        if ($phone === '') {
            return self::result(false, '手机号格式不正确');
        }
        if (!$this->isConfigured()) {
            return self::result(false, '短信服务尚未配置完整（接入密钥 / 签名 / 应用 ID）');
        }
        if ($templateId === '') {
            return self::result(false, '短信模板 ID 为空');
        }

        // 频率限制：最小间隔 + 单号每日上限（只统计已投递成功的记录）
        $throttle = $this->checkThrottle($phone);
        if ($throttle !== '') {
            return self::result(false, $throttle);
        }

        $names = self::normalizeParams($paramNames, self::DEFAULT_NOTIFY_PARAMS);
        $nameList = explode(',', $names);

        try {
            if ($this->provider === self::PROVIDER_ALIYUN) {
                $res = $this->sendAliyun($phone, $templateId, $nameList, $vars);
            } elseif ($this->provider === self::PROVIDER_TENCENT) {
                $res = $this->sendTencent($phone, $templateId, $nameList, $vars);
            } else {
                $res = $this->sendCustom($phone, $templateId, $vars);
            }
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'message' => '请求异常：' . $e->getMessage(), 'http_status' => 0, 'request_id' => '', 'raw' => ''];
        }

        $this->log($phone, $scene, $templateId, $vars, $res);
        return [
            'ok'         => (bool)$res['ok'],
            'message'    => (string)$res['message'],
            'request_id' => (string)($res['request_id'] ?? ''),
        ];
    }

    // ================================================================
    // 服务商实现
    // ================================================================

    /**
     * 阿里云短信（RPC 风格，HMAC-SHA1 签名）
     */
    private function sendAliyun($phone, $templateId, array $nameList, array $vars)
    {
        $endpoint = $this->endpoint !== '' ? $this->endpoint : 'https://dysmsapi.aliyuncs.com/';
        if (!preg_match('#^https?://#i', $endpoint)) {
            $endpoint = 'https://' . $endpoint;
        }

        // 变量按「名字 → 值」组成 JSON：{"code":"123456"}
        $paramObj = [];
        foreach ($nameList as $name) {
            $paramObj[$name] = isset($vars[$name]) ? (string)$vars[$name] : '';
        }

        $params = [
            'AccessKeyId'      => $this->accessKey,
            'Action'           => 'SendSms',
            'Format'           => 'JSON',
            'PhoneNumbers'     => $phone,
            'RegionId'         => $this->region !== '' ? $this->region : 'cn-hangzhou',
            'SignName'         => $this->signName,
            'SignatureMethod'  => 'HMAC-SHA1',
            'SignatureNonce'   => bin2hex(random_bytes(16)),
            'SignatureVersion' => '1.0',
            'TemplateCode'     => $templateId,
            'TemplateParam'    => json_encode($paramObj, JSON_UNESCAPED_UNICODE),
            'Timestamp'        => gmdate('Y-m-d\TH:i:s\Z'),
            'Version'          => '2017-05-25',
        ];
        ksort($params);

        $canonical = [];
        foreach ($params as $k => $v) {
            $canonical[] = self::percentEncode($k) . '=' . self::percentEncode((string)$v);
        }
        $canonicalQuery = implode('&', $canonical);
        $stringToSign   = 'POST&%2F&' . self::percentEncode($canonicalQuery);
        $params['Signature'] = base64_encode(hash_hmac('sha1', $stringToSign, $this->accessSecret . '&', true));

        $res = $this->http('POST', $endpoint, http_build_query($params), [
            'Content-Type: application/x-www-form-urlencoded',
        ]);

        if ($res['error'] !== '') {
            return ['ok' => false, 'message' => '网络错误：' . $res['error'], 'http_status' => $res['status'], 'request_id' => '', 'raw' => $res['body']];
        }

        $json = json_decode($res['body'], true);
        $code = is_array($json) ? (string)($json['Code'] ?? '') : '';
        $msg  = is_array($json) ? (string)($json['Message'] ?? '') : '';
        $rid  = is_array($json) ? (string)($json['RequestId'] ?? '') : '';

        if ($code === 'OK') {
            return ['ok' => true, 'message' => '发送成功', 'http_status' => $res['status'], 'request_id' => $rid, 'raw' => $res['body']];
        }
        return [
            'ok'          => false,
            'message'     => $msg !== '' ? $msg : ('发送失败（' . ($code !== '' ? $code : 'HTTP ' . $res['status']) . '）'),
            'http_status' => $res['status'],
            'request_id'  => $rid,
            'raw'         => $res['body'],
        ];
    }

    /**
     * 腾讯云短信（TC3-HMAC-SHA256 签名）
     */
    private function sendTencent($phone, $templateId, array $nameList, array $vars)
    {
        $host    = 'sms.tencentcloudapi.com';
        $service = 'sms';
        $action  = 'SendSms';
        $version = '2021-01-11';
        $region  = $this->region !== '' ? $this->region : 'ap-guangzhou';

        $values = [];
        foreach ($nameList as $name) {
            $values[] = isset($vars[$name]) ? (string)$vars[$name] : '';
        }

        $payload = json_encode([
            'PhoneNumberSet'   => ['+86' . $phone],
            'SmsSdkAppId'      => $this->appId,
            'SignName'         => $this->signName,
            'TemplateId'       => $templateId,
            'TemplateParamSet' => $values,
        ], JSON_UNESCAPED_UNICODE);

        $timestamp = time();
        $date      = gmdate('Y-m-d', $timestamp);
        $contentType = 'application/json; charset=utf-8';

        $canonicalHeaders = "content-type:{$contentType}\n"
                          . "host:{$host}\n"
                          . 'x-tc-action:' . strtolower($action) . "\n";
        $signedHeaders = 'content-type;host;x-tc-action';
        $canonicalRequest = "POST\n/\n\n{$canonicalHeaders}\n{$signedHeaders}\n" . hash('sha256', $payload);

        $credentialScope = "{$date}/{$service}/tc3_request";
        $stringToSign = "TC3-HMAC-SHA256\n{$timestamp}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

        $secretDate    = hash_hmac('sha256', $date, 'TC3' . $this->accessSecret, true);
        $secretService = hash_hmac('sha256', $service, $secretDate, true);
        $secretSigning = hash_hmac('sha256', 'tc3_request', $secretService, true);
        $signature     = hash_hmac('sha256', $stringToSign, $secretSigning);

        $authorization = "TC3-HMAC-SHA256 Credential={$this->accessKey}/{$credentialScope}, "
                       . "SignedHeaders={$signedHeaders}, Signature={$signature}";

        $url = $this->endpoint !== '' ? $this->endpoint : 'https://' . $host;
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }

        $res = $this->http('POST', $url, $payload, [
            'Authorization: ' . $authorization,
            'Content-Type: ' . $contentType,
            'Host: ' . $host,
            'X-TC-Action: ' . $action,
            'X-TC-Version: ' . $version,
            'X-TC-Timestamp: ' . $timestamp,
            'X-TC-Region: ' . $region,
        ]);

        if ($res['error'] !== '') {
            return ['ok' => false, 'message' => '网络错误：' . $res['error'], 'http_status' => $res['status'], 'request_id' => '', 'raw' => $res['body']];
        }

        $json = json_decode($res['body'], true);
        $resp = is_array($json) ? (array)($json['Response'] ?? []) : [];
        $rid  = (string)($resp['RequestId'] ?? '');

        if (isset($resp['Error'])) {
            return [
                'ok'          => false,
                'message'     => (string)($resp['Error']['Message'] ?? '发送失败'),
                'http_status' => $res['status'],
                'request_id'  => $rid,
                'raw'         => $res['body'],
            ];
        }

        $status = isset($resp['SendStatusSet'][0]) ? (array)$resp['SendStatusSet'][0] : [];
        $code   = (string)($status['Code'] ?? '');
        if ($code === 'Ok') {
            return ['ok' => true, 'message' => '发送成功', 'http_status' => $res['status'], 'request_id' => $rid, 'raw' => $res['body']];
        }
        return [
            'ok'          => false,
            'message'     => (string)($status['Message'] ?? ('发送失败' . ($code !== '' ? '（' . $code . '）' : ''))),
            'http_status' => $res['status'],
            'request_id'  => $rid,
            'raw'         => $res['body'],
        ];
    }

    /**
     * 自定义 HTTP 接口
     *
     * 报文体模板支持占位符：{phone} {template_id} {sign} {content} {params}
     * 成功判定：HTTP 2xx 且（未配置成功关键字，或响应体包含该关键字）。
     */
    private function sendCustom($phone, $templateId, array $vars)
    {
        $content = isset($vars['content']) ? (string)$vars['content'] : '';
        if ($content === '' && $vars) {
            $first = reset($vars);
            $content = is_scalar($first) ? (string)$first : '';
        }

        $body = $this->customBody !== '' ? $this->customBody : 'phone={phone}&content={content}';
        $map = [
            '{phone}'       => $phone,
            '{template_id}' => $templateId,
            '{sign}'        => $this->signName,
            '{content}'     => $content,
            '{params}'      => json_encode($vars, JSON_UNESCAPED_UNICODE),
        ];
        $body = str_replace(array_keys($map), array_values($map), $body);
        // 额外支持按变量名直接占位，如验证码模板可用 {code}：只替换标量，未知占位符原样保留
        foreach ($vars as $k => $v) {
            if (is_scalar($v)) {
                $body = str_replace('{' . $k . '}', (string)$v, $body);
            }
        }

        $headers = ['Content-Type: application/x-www-form-urlencoded'];
        foreach (preg_split('/[\r\n]+/', $this->customHeaders) as $line) {
            $line = trim($line);
            if ($line !== '' && strpos($line, ':') !== false) {
                $headers[] = $line;
            }
        }

        $url = $this->customUrl();
        if ($url === '') {
            return ['ok' => false, 'message' => '未配置自定义短信接口地址', 'http_status' => 0, 'request_id' => '', 'raw' => ''];
        }

        if ($this->customMethod === 'GET') {
            $url .= (strpos($url, '?') === false ? '?' : '&') . $body;
            $res = $this->http('GET', $url, null, $headers);
        } else {
            $res = $this->http('POST', $url, $body, $headers);
        }

        if ($res['error'] !== '') {
            return ['ok' => false, 'message' => '网络错误：' . $res['error'], 'http_status' => $res['status'], 'request_id' => '', 'raw' => $res['body']];
        }

        $ok = $res['status'] >= 200 && $res['status'] < 300;
        if ($ok && $this->customSuccess !== '' && stripos($res['body'], $this->customSuccess) === false) {
            $ok = false;
        }
        return [
            'ok'          => $ok,
            'message'     => $ok ? '发送成功' : ('接口返回异常（HTTP ' . $res['status'] . '）'),
            'http_status' => $res['status'],
            'request_id'  => '',
            'raw'         => $res['body'],
        ];
    }

    /**
     * 自定义接口地址（空时回落 sms_endpoint）
     */
    private function customUrl()
    {
        $url = trim($this->endpoint);
        return $url;
    }

    /**
     * 执行 HTTP 请求，返回 status / body / error
     *
     * @param string      $method
     * @param string      $url
     * @param string|null $body
     * @param array       $headers
     * @return array
     */
    private function http($method, $url, $body, array $headers)
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'PHP curl 扩展未启用'];
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => $headers,
        ];
        // 与支付 / 市场 / 升级通道共用同一套 CA 取用优先级
        if (class_exists('\qbcms\Core\CaStore')) {
            CaStore::applyCurl($ch);
        }
        if ($body !== null && $body !== '' && strtoupper($method) !== 'GET') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $out    = curl_exec($ch);
        $err    = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // PHP 8 起 curl_close() 已是空操作（8.5 标记弃用），仅在旧版本显式释放
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }

        if ($err !== '' && (stripos($err, 'certificate') !== false || stripos($err, 'SSL') !== false)) {
            $err .= '（HTTPS 证书校验失败：请检查 PHP 的 curl.cainfo 或站点设置中的 CA 证书）';
        }
        return ['status' => $status, 'body' => (string)$out, 'error' => (string)$err];
    }

    // ================================================================
    // 频率限制与发送记录
    // ================================================================

    /**
     * 频率限制：最小间隔 + 单号每日上限
     *
     * @param string $phone
     * @return string 空串表示放行，否则为拦截原因
     */
    private function checkThrottle($phone)
    {
        try {
            $this->ensureTable();
            $db    = Database::getInstance();
            $table = $db->table('sms_logs');

            if ($this->minInterval > 0) {
                $last = (int)$db->fetchColumn(
                    "SELECT MAX(created_at) FROM {$table} WHERE phone = ? AND status = 1",
                    [$phone]
                );
                if ($last > 0 && (time() - $last) < $this->minInterval) {
                    return '发送过于频繁，请 ' . ($this->minInterval - (time() - $last)) . ' 秒后再试';
                }
            }

            if ($this->dailyLimit > 0) {
                $startOfDay = strtotime(date('Y-m-d 00:00:00'));
                $count = (int)$db->fetchColumn(
                    "SELECT COUNT(*) FROM {$table} WHERE phone = ? AND status = 1 AND created_at >= ?",
                    [$phone, $startOfDay]
                );
                if ($count >= $this->dailyLimit) {
                    return '该手机号今日发送次数已达上限（' . $this->dailyLimit . ' 条）';
                }
            }
        } catch (\Throwable $e) {
            // 记录表不可用时不做限制，优先保证通知能发出
        }
        return '';
    }

    /**
     * 写入发送记录（失败也不影响发送结果）
     */
    private function log($phone, $scene, $templateId, array $vars, array $res)
    {
        try {
            $this->ensureTable();
            $db = Database::getInstance();
            $db->insert('sms_logs', [
                'phone'       => $phone,
                'scene'       => (string)$scene,
                'provider'    => $this->provider,
                'template'    => mb_substr((string)$templateId, 0, 64),
                // 验证码 / 口令类变量脱敏后再落库，避免发送记录里留存可用验证码
                'params'      => mb_substr(json_encode(self::maskSensitiveVars($vars), JSON_UNESCAPED_UNICODE), 0, 1000),
                'status'      => !empty($res['ok']) ? 1 : 0,
                'http_status' => (int)($res['http_status'] ?? 0),
                'request_id'  => mb_substr((string)($res['request_id'] ?? ''), 0, 64),
                'message'     => mb_substr((string)($res['message'] ?? ''), 0, 250),
                'response'    => mb_substr((string)($res['raw'] ?? ''), 0, 1000),
                'ip'          => function_exists('get_client_ip') ? (string)get_client_ip() : '',
                'created_at'  => time(),
            ]);
        } catch (\Throwable $e) {
            // 记录失败忽略
        }
    }

    /**
     * 日志脱敏：验证码 / 口令 / 令牌类变量只保留掩码
     *
     * 发送记录是运维排查入口，但验证码在有效期内可直接用于登录或找回密码，
     * 不应以明文出现在 sms_logs.params 中。
     *
     * @param array $vars
     * @return array
     */
    private static function maskSensitiveVars(array $vars)
    {
        $masked = [];
        foreach ($vars as $k => $v) {
            $key = strtolower((string)$k);
            if (preg_match('/code|pass|pwd|token|secret/', $key)) {
                $masked[$k] = '******';
            } else {
                $masked[$k] = $v;
            }
        }
        return $masked;
    }

    /**
     * 后台「最近发送记录」
     *
     * @param int $limit
     * @return array
     */
    public static function recent($limit = 10)
    {
        try {
            self::ensureTable();
            $db = Database::getInstance();
            $limit = max(1, min(50, (int)$limit));
            return $db->fetchAll(
                "SELECT * FROM " . $db->table('sms_logs') . " ORDER BY id DESC LIMIT {$limit}"
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 清理过期的发送记录（保留最近 N 天，供定时任务调用）
     *
     * @param int $days
     * @return int 删除条数
     */
    public static function prune($days = 90)
    {
        try {
            self::ensureTable();
            $db = Database::getInstance();
            return (int)$db->exec(
                "DELETE FROM " . $db->table('sms_logs') . " WHERE created_at < ?",
                [time() - max(1, (int)$days) * 86400]
            );
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 发送记录表自动建表（与 login_attempts 同思路：运行库缺表时兜底，双库各一套 DDL）
     *
     * @return void
     */
    private static function ensureTable()
    {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $ensured = true;
        $db = Database::getInstance();
        $table = $db->table('sms_logs');

        if (defined('DB_TYPE') && DB_TYPE === 'mysql') {
            $sql = "CREATE TABLE IF NOT EXISTS {$table} (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `phone` VARCHAR(32) NOT NULL,
                `scene` VARCHAR(32) DEFAULT '',
                `provider` VARCHAR(20) DEFAULT '',
                `template` VARCHAR(64) DEFAULT '',
                `params` TEXT,
                `status` TINYINT DEFAULT 0,
                `http_status` INT DEFAULT 0,
                `request_id` VARCHAR(64) DEFAULT '',
                `message` VARCHAR(255) DEFAULT '',
                `response` TEXT,
                `ip` VARCHAR(45) DEFAULT '',
                `created_at` INT UNSIGNED DEFAULT 0,
                KEY `idx_phone_time` (`phone`, `created_at`),
                KEY `idx_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        } else {
            $sql = "CREATE TABLE IF NOT EXISTS {$table} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                phone TEXT NOT NULL,
                scene TEXT DEFAULT '',
                provider TEXT DEFAULT '',
                template TEXT DEFAULT '',
                params TEXT,
                status INTEGER DEFAULT 0,
                http_status INTEGER DEFAULT 0,
                request_id TEXT DEFAULT '',
                message TEXT DEFAULT '',
                response TEXT,
                ip TEXT DEFAULT '',
                created_at INTEGER DEFAULT 0
            )";
        }

        try {
            $db->exec($sql);
            if (!defined('DB_TYPE') || DB_TYPE !== 'mysql') {
                $db->exec("CREATE INDEX IF NOT EXISTS {$table}_idx_phone_time ON {$table}(phone, created_at)");
                $db->exec("CREATE INDEX IF NOT EXISTS {$table}_idx_created ON {$table}(created_at)");
            }
        } catch (\Throwable $e) {
            // 表已存在或权限不足，交给后续查询兜底
        }
    }

    // ================================================================
    // 工具方法
    // ================================================================

    /**
     * 手机号归一化：去掉空格/短横线/括号与 +86、86 前缀，返回 11 位号码或空串
     *
     * @param string $phone
     * @return string
     */
    public static function normalizePhone($phone)
    {
        $phone = preg_replace('/[\s\-\(\)]/', '', (string)$phone);
        $phone = preg_replace('/^(\+?86)/', '', $phone);
        return preg_match('/^1[3-9]\d{9}$/', $phone) ? $phone : '';
    }

    /**
     * 手机号脱敏：138****8000
     *
     * @param string $phone
     * @return string
     */
    public static function maskPhone($phone)
    {
        $phone = (string)$phone;
        if (strlen($phone) < 7) {
            return $phone === '' ? '' : '***';
        }
        return substr($phone, 0, 3) . '****' . substr($phone, -4);
    }

    /**
     * 阿里云签名用的 percentEncode（RFC 3986）
     */
    private static function percentEncode($value)
    {
        return str_replace(['+', '*', '%7E'], ['%20', '%2A', '~'], rawurlencode((string)$value));
    }

    /**
     * 统一结果结构
     */
    private static function result($ok, $message)
    {
        return ['ok' => (bool)$ok, 'message' => (string)$message, 'request_id' => ''];
    }
}