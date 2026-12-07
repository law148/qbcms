<?php
/**
 * PaymentClient - 真实支付渠道客户端（下单 / 退款 / 查询 / 关单）
 *
 * 设计要点：
 *   1. 不依赖任何第三方 SDK，只用 PHP 自带的 curl / openssl / json 扩展；
 *   2. 凭据全部来自「网站设置 → 支付设置」（site_config()），不硬编码、不落日志；
 *   3. 三个渠道返回统一的处理结果，调用方（支付页、后台订单页）不关心渠道细节：
 *        ['ok'=>bool, 'code'=>string, 'message'=>string, 'pay_url'=>string,
 *         'prepay_id'=>string, 'trade_no'=>string, 'status'=>string, 'data'=>array, 'raw'=>string]
 *   4. 所有请求都做应答校验：微信验 Wechatpay-Signature（配置了平台证书时），
 *      支付宝验响应节点签名（配置了支付宝公钥时），聚合验响应 sign（含 sign 时）；
 *   5. 时间与金额口径：金额一律用「分」进出，转渠道时按渠道要求换算（支付宝用元）。
 *
 * 渠道协议：
 *   微信 APIv3   https://pay.weixin.qq.com/wiki/doc/apiv3/
 *   支付宝开放平台 https://opendocs.alipay.com/open/
 *   聚合支付     通用 HMAC-SHA256 协议（见 aggregateConfig 注释），服务商规则不同需改本类
 *
 * @package qbcms\Core
 */

namespace qbcms\Core;

class PaymentClient
{
    /** 支付宝正式网关 */
    const ALIPAY_DEFAULT_GATEWAY = 'https://openapi.alipay.com/gateway.do';

    /** HTTP 超时（秒） */
    const TIMEOUT = 20;

    // ================================================================
    // 凭据读取
    // ================================================================

    public static function wechatConfig()
    {
        return [
            'appid'        => trim((string)site_config('pay_wechat_appid', '')),
            'mchid'        => trim((string)site_config('pay_wechat_mchid', '')),
            'serial_no'    => trim((string)site_config('pay_wechat_serial_no', '')),
            // SEC-04：私钥/密钥以 SecretBox 密文入库，读取时兼容历史明文
            'private_key'  => (string)SecretBox::decrypt((string)site_config('pay_wechat_private_key', '')),
            'apiv3_key'    => trim(SecretBox::decrypt((string)site_config('pay_wechat_apiv3_key', ''))),
            'platform_key' => (string)site_config('pay_wechat_platform_cert', ''),
            'pay_mode'     => trim((string)site_config('pay_wechat_pay_mode', 'native')),
            'notify'       => trim((string)site_config('pay_wechat_notify', '')),
            'refund_notify' => trim((string)site_config('pay_wechat_refund_notify', '')),
        ];
    }

    public static function alipayConfig()
    {
        $gw = trim((string)site_config('pay_alipay_gateway', ''));
        return [
            'appid'       => trim((string)site_config('pay_alipay_appid', '')),
            'private_key' => (string)SecretBox::decrypt((string)site_config('pay_alipay_private_key', '')),
            'public_key'  => (string)site_config('pay_alipay_public_key', ''),
            'gateway'     => $gw !== '' ? $gw : self::ALIPAY_DEFAULT_GATEWAY,
            'pay_mode'    => trim((string)site_config('pay_alipay_pay_mode', 'qr')),
            'notify'      => trim((string)site_config('pay_alipay_notify', '')),
        ];
    }

    public static function aggregateConfig()
    {
        $base = rtrim(trim((string)site_config('pay_aggregate_url', '')), '/');
        $path = function ($key, $def) {
            $p = trim((string)site_config($key, $def));
            if ($p === '') {
                $p = $def;
            }
            return strpos($p, '/') === 0 ? $p : '/' . $p;
        };
        return [
            'base'        => $base,
            'mchid'       => trim((string)site_config('pay_aggregate_mchid', '')),
            'key'         => (string)SecretBox::decrypt((string)site_config('pay_aggregate_key', '')),
            'pay_path'    => $path('pay_aggregate_pay_path', '/pay'),
            'refund_path' => $path('pay_aggregate_refund_path', '/refund'),
            'query_path'  => $path('pay_aggregate_query_path', '/query'),
            'notify'      => trim((string)site_config('pay_aggregate_notify', '')),
        ];
    }

    /** 是否处于模拟支付模式（仅测试环境） */
    public static function sandbox()
    {
        return (string)site_config('pay_sandbox', '0') === '1';
    }

    // ================================================================
    // 统一下单
    // ================================================================

    /**
     * 发起渠道下单
     *
     * @param string $method wechat / alipay / aggregate
     * @param array  $order  ['order_no','amount'(分),'subject','client_ip','openid'(可选),'return_url'(可选)]
     * @return array
     */
    public static function create($method, array $order)
    {
        $method = (string)$method;
        if ($method === 'wechat') {
            return self::wechatCreate($order);
        }
        if ($method === 'alipay') {
            return self::alipayCreate($order);
        }
        if ($method === 'aggregate') {
            return self::aggregateCreate($order);
        }
        return self::fail('unsupported_method', '不支持的支付方式');
    }

    // ================================================================
    // 微信支付 APIv3
    // ================================================================

    /**
     * 微信下单：按 pay_wechat_pay_mode 选择 Native / JSAPI / H5
     */
    private static function wechatCreate(array $order)
    {
        $cfg = self::wechatConfig();
        $miss = self::wechatMissing($cfg, $order);
        if ($miss !== '') {
            return self::fail('wechat_config_incomplete', '微信支付配置不完整：' . $miss);
        }

        $body = [
            'appid'       => $cfg['appid'],
            'mchid'       => $cfg['mchid'],
            'description' => mb_substr((string)$order['subject'], 0, 120),
            'out_trade_no' => (string)$order['order_no'],
            'notify_url'  => $cfg['notify'],
            'amount'      => ['total' => (int)$order['amount'], 'currency' => 'CNY'],
        ];
        $mode = $cfg['pay_mode'];
        if ($mode === 'jsapi') {
            $openid = isset($order['openid']) ? trim((string)$order['openid']) : '';
            if ($openid === '') {
                return self::fail('wechat_openid_missing', 'JSAPI 支付需要会员微信 openid；未接入微信登录时请改用 Native 或 H5');
            }
            $body['payer'] = ['openid' => $openid];
            $path = '/v3/pay/transactions/jsapi';
        } elseif ($mode === 'h5') {
            $ip = isset($order['client_ip']) ? (string)$order['client_ip'] : '';
            if ($ip === '') {
                return self::fail('wechat_client_ip_missing', 'H5 支付需要客户端 IP');
            }
            $body['scene_info'] = [
                'payer_client_ip' => $ip,
                'h5_info'         => ['type' => 'Wap'],
            ];
            $path = '/v3/pay/transactions/h5';
        } else {
            $mode = 'native';
            $path = '/v3/pay/transactions/native';
        }

        $res = self::wechatRequest('POST', $path, $body, $cfg);
        if (!$res['ok']) {
            return $res;
        }
        $data = $res['data'];
        if ($mode === 'native') {
            $url = isset($data['code_url']) ? (string)$data['code_url'] : '';
            if ($url === '') {
                return self::fail('wechat_no_code_url', '微信未返回二维码链接');
            }
            return self::ok(['pay_url' => $url, 'status' => 'WAIT', 'data' => $data, 'raw' => $res['raw']]);
        }
        if ($mode === 'h5') {
            $url = isset($data['h5_url']) ? (string)$data['h5_url'] : '';
            if ($url === '') {
                return self::fail('wechat_no_h5_url', '微信未返回 H5 支付链接');
            }
            return self::ok(['pay_url' => $url, 'status' => 'WAIT', 'data' => $data, 'raw' => $res['raw']]);
        }
        $prepay = isset($data['prepay_id']) ? (string)$data['prepay_id'] : '';
        if ($prepay === '') {
            return self::fail('wechat_no_prepay_id', '微信未返回 prepay_id');
        }
        $params = self::wechatJsapiParams($prepay, $cfg);
        if (empty($params['ok'])) {
            return $params;
        }
        return self::ok([
            'prepay_id' => $prepay,
            'pay_url'   => (string)json_encode($params['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status'    => 'WAIT',
            'data'      => $data,
            'raw'       => $res['raw'],
        ]);
    }

    /**
     * 校验微信必填凭据
     */
    private static function wechatMissing(array $cfg, array $order)
    {
        $miss = [];
        if ($cfg['appid'] === '') {
            $miss[] = 'AppID';
        }
        if ($cfg['mchid'] === '') {
            $miss[] = '商户号';
        }
        if ($cfg['serial_no'] === '') {
            $miss[] = '商户证书序列号';
        }
        if (trim($cfg['private_key']) === '') {
            $miss[] = '商户 API 私钥';
        }
        if ($cfg['notify'] === '') {
            $miss[] = '支付回调地址';
        }
        if ((string)$order['order_no'] === '' || (int)$order['amount'] <= 0) {
            $miss[] = '订单号/金额';
        }
        return implode('、', $miss);
    }

    /**
     * 生成 JSAPI 调起支付参数
     */
    public static function wechatJsapiParams($prepayId, ?array $cfg = null)
    {
        $cfg = $cfg ?: self::wechatConfig();
        $ts    = (string)time();
        $nonce = self::nonce();
        $pkg   = 'prepay_id=' . (string)$prepayId;
        $msg   = $cfg['appid'] . "\n" . $ts . "\n" . $nonce . "\n" . $pkg . "\n";
        $sig   = self::rsaSign($msg, self::normalizePem($cfg['private_key'], 'PRIVATE KEY'));
        if ($sig === null) {
            return self::fail('wechat_sign_failed', '商户私钥无效，无法生成支付签名');
        }
        return self::ok(['data' => [
            'appId'     => $cfg['appid'],
            'timeStamp' => $ts,
            'nonceStr'  => $nonce,
            'package'   => $pkg,
            'signType'  => 'RSA',
            'paySign'   => $sig,
        ]]);
    }

    /**
     * 微信 APIv3 请求（含商户签名与应答验签）
     *
     * @param string $method GET / POST
     * @param string $path   含 query 的路径，如 /v3/pay/transactions/native
     * @param array|null $body
     * @param array $cfg
     * @return array
     */
    private static function wechatRequest($method, $path, $body, array $cfg)
    {
        // P0：微信 APIv3 应答验签必须可用，缺少平台证书直接拒绝
        if (trim((string)($cfg['platform_key'] ?? '')) === '') {
            return self::fail('wechat_platform_key_missing', '未配置微信支付平台证书，无法校验应答签名');
        }
        $payload = $body === null ? '' : (string)json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts      = (string)time();
        $nonce   = self::nonce();
        $message = strtoupper($method) . "\n" . $path . "\n" . $ts . "\n" . $nonce . "\n" . $payload . "\n";
        $sign    = self::rsaSign($message, self::normalizePem($cfg['private_key'], 'PRIVATE KEY'));
        if ($sign === null) {
            return self::fail('wechat_private_key_invalid', '商户 API 私钥无效（需 PEM 格式）');
        }
        $auth = 'WECHATPAY2-SHA256-RSA2048 mchid="' . $cfg['mchid'] . '",nonce_str="' . $nonce
            . '",signature="' . $sign . '",timestamp="' . $ts . '",serial_no="' . $cfg['serial_no'] . '"';
        $headers = [
            'Authorization: ' . $auth,
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: qbcms-payment/1.0',
        ];

        $res = self::http(strtoupper($method), 'https://api.mch.weixin.qq.com' . $path, $headers, $payload);
        if ($res['error'] !== '') {
            return self::fail('wechat_network_error', '请求微信支付失败：' . $res['error']);
        }
        $raw     = (string)$res['body'];
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            $code = isset($decoded['code']) ? (string)$decoded['code'] : ('http_' . $res['status']);
            $msg  = isset($decoded['message']) ? (string)$decoded['message'] : ('微信返回 HTTP ' . $res['status']);
            return self::fail('wechat_' . $code, $msg, $decoded, $raw);
        }
        // 应答验签：配置了平台证书才校验（上线必须配置）
        if (trim($cfg['platform_key']) !== '') {
            $ver = self::verifyWechatResponse($res['headers'], $raw, $cfg['platform_key']);
            if (!$ver['ok']) {
                return self::fail($ver['reason'], '微信应答签名校验失败，已拒绝该结果', $decoded, $raw);
            }
        }
        return self::ok(['data' => $decoded, 'raw' => $raw, 'status' => 'OK']);
    }

    /**
     * 校验微信接口应答签名
     */
    public static function verifyWechatResponse(array $headers, $rawBody, $platformKey)
    {
        $signature = PaymentGateway::header($headers, 'wechatpay-signature');
        $timestamp = PaymentGateway::header($headers, 'wechatpay-timestamp');
        $nonce     = PaymentGateway::header($headers, 'wechatpay-nonce');
        if ($signature === '' || $timestamp === '' || $nonce === '') {
            return ['ok' => false, 'reason' => 'wechat_response_signature_missing'];
        }
        if (!ctype_digit($timestamp) || abs(time() - (int)$timestamp) > PaymentGateway::WECHAT_TS_SKEW) {
            return ['ok' => false, 'reason' => 'wechat_response_timestamp_invalid'];
        }
        $message = $timestamp . "\n" . $nonce . "\n" . $rawBody . "\n";
        $key = @openssl_pkey_get_public(self::normalizePem($platformKey, 'PUBLIC KEY'));
        if ($key === false) {
            return ['ok' => false, 'reason' => 'wechat_platform_key_invalid'];
        }
        $ok = openssl_verify($message, (string)base64_decode($signature, true), $key, OPENSSL_ALGO_SHA256);
        return $ok === 1 ? ['ok' => true, 'reason' => ''] : ['ok' => false, 'reason' => 'wechat_response_signature_invalid'];
    }

    // ================================================================
    // 支付宝
    // ================================================================

    /**
     * 支付宝下单：qr = 当面付预下单（二维码），page = 电脑网站支付（跳转）
     */
    private static function alipayCreate(array $order)
    {
        $cfg = self::alipayConfig();
        if ($cfg['appid'] === '' || trim($cfg['private_key']) === '') {
            return self::fail('alipay_config_incomplete', '支付宝配置不完整：AppID 与应用私钥必填');
        }
        if ($cfg['notify'] === '') {
            return self::fail('alipay_notify_missing', '支付宝回调地址未配置');
        }
        $biz = [
            'out_trade_no' => (string)$order['order_no'],
            'total_amount' => PaymentModelYuan((int)$order['amount']),
            'subject'      => mb_substr((string)$order['subject'], 0, 200),
        ];
        $mode = $cfg['pay_mode'] === 'page' ? 'page' : 'qr';
        if ($mode === 'page') {
            $biz['product_code'] = 'FAST_INSTANT_TRADE_PAY';
            $biz['timeout_express'] = (string)max(5, (int)site_config('pay_expire_minutes', 30)) . 'm';
            $params = self::alipayParams('alipay.trade.page.pay', $biz, $cfg);
            if (!empty($params['error'])) {
                return self::fail('alipay_sign_failed', $params['error']);
            }
            $url = $cfg['gateway'] . '?' . http_build_query($params['params']);
            return self::ok(['pay_url' => $url, 'status' => 'WAIT', 'data' => $params['params']]);
        }

        $biz['timeout_express'] = (string)max(5, (int)site_config('pay_expire_minutes', 30)) . 'm';
        $res = self::alipayCall('alipay.trade.precreate', $biz, $cfg);
        if (!$res['ok']) {
            return $res;
        }
        $data = $res['data'];
        $qr = isset($data['qr_code']) ? (string)$data['qr_code'] : '';
        if ($qr === '') {
            return self::fail('alipay_no_qr_code', isset($data['sub_msg']) ? (string)$data['sub_msg'] : '支付宝未返回二维码链接');
        }
        return self::ok(['pay_url' => $qr, 'status' => 'WAIT', 'data' => $data, 'raw' => $res['raw']]);
    }

    /**
     * 构造并签名支付宝公共参数
     */
    private static function alipayParams($apiMethod, array $biz, array $cfg)
    {
        $params = [
            'app_id'      => $cfg['appid'],
            'method'      => (string)$apiMethod,
            'format'      => 'JSON',
            'charset'     => 'utf-8',
            'sign_type'   => 'RSA2',
            'timestamp'   => date('Y-m-d H:i:s'),
            'version'     => '1.0',
            'notify_url'  => $cfg['notify'],
            'biz_content' => (string)json_encode($biz, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        $canonical = PaymentGateway::canonical($params, ['sign']);
        $sign = self::rsaSign($canonical, self::normalizePem($cfg['private_key'], 'PRIVATE KEY'));
        if ($sign === null) {
            return ['error' => '应用私钥无效（需 PEM 格式）'];
        }
        $params['sign'] = $sign;
        return ['params' => $params];
    }

    /**
     * 调支付宝网关并校验响应签名
     */
    private static function alipayCall($apiMethod, array $biz, array $cfg)
    {
        // P0：支付宝应答验签必须可用，缺少公钥直接拒绝，不再静默跳过
        if (trim((string)($cfg['public_key'] ?? '')) === '') {
            return self::fail('alipay_public_key_missing', '未配置支付宝公钥，无法校验应答签名');
        }
        $built = self::alipayParams($apiMethod, $biz, $cfg);
        if (!empty($built['error'])) {
            return self::fail('alipay_sign_failed', $built['error']);
        }
        $payload = http_build_query($built['params']);
        $res = self::http('POST', $cfg['gateway'], [
            'Content-Type: application/x-www-form-urlencoded; charset=utf-8',
            'Accept: application/json',
        ], $payload);
        if ($res['error'] !== '') {
            return self::fail('alipay_network_error', '请求支付宝失败：' . $res['error']);
        }
        $raw  = (string)$res['body'];
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return self::fail('alipay_body_invalid', '支付宝返回内容无法解析', [], $raw);
        }
        $nodeKey = str_replace('.', '_', (string)$apiMethod) . '_response';
        $node = isset($json[$nodeKey]) && is_array($json[$nodeKey]) ? $json[$nodeKey] : [];
        $code = isset($node['code']) ? (string)$node['code'] : '';
        if ($code !== '10000') {
            $msg = isset($node['sub_msg']) ? (string)$node['sub_msg'] : (isset($node['msg']) ? (string)$node['msg'] : '支付宝调用失败');
            return self::fail('alipay_' . ($code !== '' ? $code : 'unknown'), $msg, $node, $raw);
        }
        // 响应验签：支付宝要求用支付宝公钥验响应节点原文；缺 sign 视为不可信
        if (!isset($json['sign']) || trim((string)$json['sign']) === '') {
            return self::fail('alipay_response_signature_missing', '支付宝应答缺少签名，已拒绝该结果', $node, $raw);
        }
        $original = self::alipayNodeRaw($raw, $nodeKey);
        $ver = self::rsaVerify($original, (string)$json['sign'], self::normalizePem($cfg['public_key'], 'PUBLIC KEY'));
        if (!$ver) {
            return self::fail('alipay_response_signature_invalid', '支付宝应答签名校验失败，已拒绝该结果', $node, $raw);
        }
        return self::ok(['data' => $node, 'raw' => $raw, 'status' => 'OK']);
    }

    /**
     * 从原始 JSON 中提取指定节点原文（用于验签，保留字段顺序与转义）
     */
    public static function alipayNodeRaw($raw, $nodeKey)
    {
        $needle = '"' . $nodeKey . '":';
        $pos = strpos($raw, $needle);
        if ($pos === false) {
            return '';
        }
        $i = $pos + strlen($needle);
        $len = strlen($raw);
        while ($i < $len && ($raw[$i] === ' ' || $raw[$i] === "\n" || $raw[$i] === "\r" || $raw[$i] === "\t")) {
            $i++;
        }
        if ($i >= $len || $raw[$i] !== '{') {
            return '';
        }
        $depth = 0;
        $inStr = false;
        $escape = false;
        $start = $i;
        for (; $i < $len; $i++) {
            $ch = $raw[$i];
            if ($inStr) {
                if ($escape) {
                    $escape = false;
                } elseif ($ch === '\\') {
                    $escape = true;
                } elseif ($ch === '"') {
                    $inStr = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inStr = true;
            } elseif ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($raw, $start, $i - $start + 1);
                }
            }
        }
        return '';
    }

    // ================================================================
    // 聚合支付（通用 HMAC-SHA256 协议）
    // ================================================================

    private static function aggregateCreate(array $order)
    {
        $cfg = self::aggregateConfig();
        if ($cfg['base'] === '' || $cfg['mchid'] === '' || trim($cfg['key']) === '') {
            return self::fail('aggregate_config_incomplete', '聚合支付配置不完整：网关地址、商户号、签名密钥必填');
        }
        $params = [
            'mchid'       => $cfg['mchid'],
            'out_trade_no' => (string)$order['order_no'],
            'amount'      => (int)$order['amount'],
            'subject'     => mb_substr((string)$order['subject'], 0, 128),
            'notify_url'  => $cfg['notify'],
            'pay_type'    => 'native',
            'client_ip'   => isset($order['client_ip']) ? (string)$order['client_ip'] : '',
        ];
        $params['sign'] = self::aggregateSign($params, $cfg['key']);
        $res = self::aggregatePost($cfg['base'] . $cfg['pay_path'], $params);
        if (!$res['ok']) {
            return $res;
        }
        $data = $res['data'];
        $url = '';
        foreach (['pay_url', 'qr_code', 'code_url'] as $k) {
            if (!empty($data[$k])) {
                $url = (string)$data[$k];
                break;
            }
        }
        if ($url === '') {
            return self::fail('aggregate_no_pay_url', '聚合返回中缺少支付链接');
        }
        return self::ok([
            'pay_url'  => $url,
            'trade_no' => isset($data['trade_no']) ? (string)$data['trade_no'] : '',
            'status'   => 'WAIT',
            'data'     => $data,
            'raw'      => $res['raw'],
        ]);
    }

    /**
     * 聚合签名：除 sign 外按参数名升序拼 k=v&（空值跳过），HMAC-SHA256 hex
     */
    public static function aggregateSign(array $params, $key)
    {
        return hash_hmac('sha256', PaymentGateway::canonical($params, ['sign']), (string)$key);
    }

    private static function aggregatePost($url, array $params)
    {
        $payload = (string)json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $res = self::http('POST', $url, ['Content-Type: application/json; charset=utf-8', 'Accept: application/json'], $payload);
        if ($res['error'] !== '') {
            return self::fail('aggregate_network_error', '请求聚合支付失败：' . $res['error']);
        }
        $raw = (string)$res['body'];
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return self::fail('aggregate_body_invalid', '聚合返回内容无法解析', [], $raw);
        }
        $code = isset($data['code']) ? (string)$data['code'] : '';
        if ($code !== '0' && strtoupper($code) !== 'SUCCESS') {
            $msg = isset($data['msg']) ? (string)$data['msg'] : (isset($data['message']) ? (string)$data['message'] : '聚合支付返回失败');
            return self::fail('aggregate_' . ($code !== '' ? $code : 'unknown'), $msg, $data, $raw);
        }
        // 含 sign 的应答必须验签
        if (isset($data['sign']) && (string)$data['sign'] !== '') {
            $cfg = self::aggregateConfig();
            $calc = self::aggregateSign($data, $cfg['key']);
            if (!hash_equals($calc, strtolower((string)$data['sign']))) {
                return self::fail('aggregate_response_signature_invalid', '聚合应答签名校验失败，已拒绝该结果', $data, $raw);
            }
        }
        return self::ok(['data' => $data, 'raw' => $raw, 'status' => 'OK']);
    }

    // ================================================================
    // 退款
    // ================================================================

    /**
     * 发起全额退款
     *
     * @param string $method   wechat / alipay / aggregate
     * @param array  $order    订单记录（order_no / amount / channel_trade_no）
     * @param string $refundNo 商户退款单号（微信/支付宝 out_request_no/out_refund_no）
     * @param string $reason   退款原因
     * @return array
     */
    public static function refund($method, array $order, $refundNo, $reason = '')
    {
        $orderNo = (string)$order['order_no'];
        $amount  = (int)$order['amount'];
        if ($orderNo === '' || $amount <= 0 || (string)$refundNo === '') {
            return self::fail('bad_refund_args', '退款参数不完整');
        }
        if ($method === 'wechat') {
            $cfg = self::wechatConfig();
            if ($cfg['mchid'] === '' || $cfg['serial_no'] === '' || trim($cfg['private_key']) === '') {
                return self::fail('wechat_config_incomplete', '微信退款需要商户号、证书序列号与商户私钥');
            }
            $body = [
                'out_trade_no'  => $orderNo,
                'out_refund_no' => (string)$refundNo,
                'reason'        => mb_substr((string)$reason, 0, 80),
                'notify_url'    => $cfg['refund_notify'] !== '' ? $cfg['refund_notify'] : $cfg['notify'],
                'amount'        => ['refund' => $amount, 'total' => $amount, 'currency' => 'CNY'],
            ];
            $res = self::wechatRequest('POST', '/v3/refund/domestic/refunds', $body, $cfg);
            if (!$res['ok']) {
                return $res;
            }
            $data = $res['data'];
            $status = isset($data['status']) ? (string)$data['status'] : '';
            return self::ok([
                'refund_id' => isset($data['refund_id']) ? (string)$data['refund_id'] : '',
                'status'    => $status,
                'data'      => $data,
                'raw'       => $res['raw'],
            ]);
        }
        if ($method === 'alipay') {
            $cfg = self::alipayConfig();
            if ($cfg['appid'] === '' || trim($cfg['private_key']) === '') {
                return self::fail('alipay_config_incomplete', '支付宝退款需要 AppID 与应用私钥');
            }
            $biz = [
                'out_trade_no'   => $orderNo,
                'refund_amount'  => PaymentModelYuan($amount),
                'out_request_no' => (string)$refundNo,
                'refund_reason'  => mb_substr((string)$reason, 0, 200),
            ];
            $res = self::alipayCall('alipay.trade.refund', $biz, $cfg);
            if (!$res['ok']) {
                return $res;
            }
            $data = $res['data'];
            $status = isset($data['fund_change']) && (string)$data['fund_change'] === 'Y' ? 'SUCCESS' : 'PROCESSING';
            return self::ok([
                'refund_id' => isset($data['trade_no']) ? (string)$data['trade_no'] : '',
                'status'    => $status,
                'data'      => $data,
                'raw'       => $res['raw'],
            ]);
        }
        if ($method === 'aggregate') {
            $cfg = self::aggregateConfig();
            if ($cfg['base'] === '' || $cfg['mchid'] === '' || trim($cfg['key']) === '') {
                return self::fail('aggregate_config_incomplete', '聚合退款需要网关地址、商户号与签名密钥');
            }
            $params = [
                'mchid'       => $cfg['mchid'],
                'out_trade_no' => $orderNo,
                'out_refund_no' => (string)$refundNo,
                'amount'      => $amount,
                'reason'      => mb_substr((string)$reason, 0, 200),
            ];
            $params['sign'] = self::aggregateSign($params, $cfg['key']);
            $res = self::aggregatePost($cfg['base'] . $cfg['refund_path'], $params);
            if (!$res['ok']) {
                return $res;
            }
            $data = $res['data'];
            return self::ok([
                'refund_id' => isset($data['refund_id']) ? (string)$data['refund_id'] : '',
                'status'    => isset($data['status']) ? (string)$data['status'] : 'PROCESSING',
                'data'      => $data,
                'raw'       => $res['raw'],
            ]);
        }
        return self::fail('unsupported_method', '不支持的支付方式');
    }

    // ================================================================
    // 查询 / 关单
    // ================================================================

    /**
     * 查询订单在渠道的支付状态
     *
     * @return array ['ok','status'(WAIT/SUCCESS/CLOSED/REFUNDED/UNKNOWN),'trade_no','amount','message']
     */
    public static function query($method, array $order)
    {
        $orderNo = (string)$order['order_no'];
        if ($orderNo === '') {
            return self::fail('bad_query_args', '订单号为空');
        }
        if ($method === 'wechat') {
            $cfg = self::wechatConfig();
            if ($cfg['mchid'] === '' || trim($cfg['private_key']) === '') {
                return self::fail('wechat_config_incomplete', '微信查询需要商户号与商户私钥');
            }
            $path = '/v3/pay/transactions/out-trade-no/' . rawurlencode($orderNo) . '?mchid=' . rawurlencode($cfg['mchid']);
            $res = self::wechatRequest('GET', $path, null, $cfg);
            if (!$res['ok']) {
                if (self::channelNotFound($res)) {
                    return self::ok(['status' => 'NOT_FOUND', 'raw_status' => 'NOT_FOUND', 'message' => '渠道无此记录', 'data' => $res['data'], 'raw' => $res['raw']]);
                }
                return $res;
            }
            $d = $res['data'];
            $state = isset($d['trade_state']) ? (string)$d['trade_state'] : '';
            $map = ['SUCCESS' => 'SUCCESS', 'NOTPAY' => 'WAIT', 'USERPAYING' => 'WAIT', 'CLOSED' => 'CLOSED', 'REVOKED' => 'CLOSED', 'REFUND' => 'REFUNDED', 'PAYERROR' => 'FAILED'];
            return self::ok([
                'status'  => isset($map[$state]) ? $map[$state] : 'UNKNOWN',
                'raw_status' => $state,
                'trade_no' => isset($d['transaction_id']) ? (string)$d['transaction_id'] : '',
                'amount'   => isset($d['amount']['total']) ? (int)$d['amount']['total'] : 0,
                'data'     => $d,
                'raw'      => $res['raw'],
            ]);
        }
        if ($method === 'alipay') {
            $cfg = self::alipayConfig();
            if ($cfg['appid'] === '' || trim($cfg['private_key']) === '') {
                return self::fail('alipay_config_incomplete', '支付宝查询需要 AppID 与应用私钥');
            }
            $res = self::alipayCall('alipay.trade.query', ['out_trade_no' => $orderNo], $cfg);
            if (!$res['ok']) {
                if (self::channelNotFound($res)) {
                    return self::ok(['status' => 'NOT_FOUND', 'raw_status' => 'NOT_FOUND', 'message' => '渠道无此记录', 'data' => $res['data'], 'raw' => $res['raw']]);
                }
                return $res;
            }
            $d = $res['data'];
            $state = isset($d['trade_status']) ? (string)$d['trade_status'] : '';
            $map = ['TRADE_SUCCESS' => 'SUCCESS', 'TRADE_FINISHED' => 'SUCCESS', 'WAIT_BUYER_PAY' => 'WAIT', 'TRADE_CLOSED' => 'CLOSED'];
            $amountFen = 0;
            if (isset($d['total_amount']) && is_numeric((string)$d['total_amount'])) {
                $amountFen = (int)round(((float)$d['total_amount']) * 100);
            }
            return self::ok([
                'status'  => isset($map[$state]) ? $map[$state] : 'UNKNOWN',
                'raw_status' => $state,
                'trade_no' => isset($d['trade_no']) ? (string)$d['trade_no'] : '',
                'amount'   => $amountFen,
                'data'     => $d,
                'raw'      => $res['raw'],
            ]);
        }
        if ($method === 'aggregate') {
            $cfg = self::aggregateConfig();
            if ($cfg['base'] === '' || $cfg['mchid'] === '' || trim($cfg['key']) === '') {
                return self::fail('aggregate_config_incomplete', '聚合查询需要网关地址、商户号与签名密钥');
            }
            $params = ['mchid' => $cfg['mchid'], 'out_trade_no' => $orderNo, 'action' => 'order'];
            $params['sign'] = self::aggregateSign($params, $cfg['key']);
            $res = self::aggregatePost($cfg['base'] . $cfg['query_path'], $params);
            if (!$res['ok']) {
                if (self::channelNotFound($res)) {
                    return self::ok(['status' => 'NOT_FOUND', 'raw_status' => 'NOT_FOUND', 'message' => '渠道无此记录', 'data' => $res['data'], 'raw' => $res['raw']]);
                }
                return $res;
            }
            $d = $res['data'];
            $state = isset($d['status']) ? strtoupper((string)$d['status']) : '';
            $map = ['SUCCESS' => 'SUCCESS', 'PAID' => 'SUCCESS', 'WAIT' => 'WAIT', 'PENDING' => 'WAIT', 'CLOSED' => 'CLOSED', 'REFUNDED' => 'REFUNDED', 'FAILED' => 'FAILED'];
            return self::ok([
                'status'  => isset($map[$state]) ? $map[$state] : 'UNKNOWN',
                'raw_status' => $state,
                'trade_no' => isset($d['trade_no']) ? (string)$d['trade_no'] : '',
                'amount'   => isset($d['amount']) ? (int)$d['amount'] : 0,
                'data'     => $d,
                'raw'      => $res['raw'],
            ]);
        }
        return self::fail('unsupported_method', '不支持的支付方式');
    }

    /**
     * 查询退款结果
     *
     * @return array ['ok','status'(SUCCESS/PROCESSING/FAILED/UNKNOWN),'refund_id','message']
     */
    public static function queryRefund($method, array $order)
    {
        $orderNo  = (string)$order['order_no'];
        $refundNo = isset($order['refund_no']) ? (string)$order['refund_no'] : '';
        if ($orderNo === '' || $refundNo === '') {
            return self::fail('bad_query_args', '退款查询缺少订单号或退款单号');
        }
        if ($method === 'wechat') {
            $cfg = self::wechatConfig();
            if ($cfg['mchid'] === '' || trim($cfg['private_key']) === '') {
                return self::fail('wechat_config_incomplete', '微信退款查询需要商户号与商户私钥');
            }
            $path = '/v3/refund/domestic/refunds/' . rawurlencode($refundNo);
            $res = self::wechatRequest('GET', $path, null, $cfg);
            if (!$res['ok']) {
                if (self::channelNotFound($res)) {
                    return self::ok(['status' => 'NOT_FOUND', 'raw_status' => 'NOT_FOUND', 'message' => '渠道无此记录', 'data' => $res['data'], 'raw' => $res['raw']]);
                }
                return $res;
            }
            $d = $res['data'];
            $state = isset($d['status']) ? strtoupper((string)$d['status']) : '';
            $map = ['SUCCESS' => 'SUCCESS', 'PROCESSING' => 'PROCESSING', 'CLOSED' => 'FAILED', 'ABNORMAL' => 'FAILED'];
            return self::ok([
                'status'   => isset($map[$state]) ? $map[$state] : 'UNKNOWN',
                'raw_status' => $state,
                'refund_id' => isset($d['refund_id']) ? (string)$d['refund_id'] : '',
                'data'      => $d,
                'raw'       => $res['raw'],
            ]);
        }
        if ($method === 'alipay') {
            $cfg = self::alipayConfig();
            if ($cfg['appid'] === '' || trim($cfg['private_key']) === '') {
                return self::fail('alipay_config_incomplete', '支付宝退款查询需要 AppID 与应用私钥');
            }
            $res = self::alipayCall('alipay.trade.fastpay.refund.query', [
                'out_trade_no' => $orderNo,
                'out_request_no' => $refundNo,
            ], $cfg);
            if (!$res['ok']) {
                if (self::channelNotFound($res)) {
                    return self::ok(['status' => 'NOT_FOUND', 'raw_status' => 'NOT_FOUND', 'message' => '渠道无此记录', 'data' => $res['data'], 'raw' => $res['raw']]);
                }
                return $res;
            }
            $d = $res['data'];
            $state = isset($d['refund_status']) ? strtoupper((string)$d['refund_status']) : '';
            return self::ok([
                'status'   => $state === 'REFUND_SUCCESS' ? 'SUCCESS' : ($state === '' ? 'UNKNOWN' : 'PROCESSING'),
                'raw_status' => $state,
                'refund_id' => isset($d['trade_no']) ? (string)$d['trade_no'] : '',
                'data'      => $d,
                'raw'       => $res['raw'],
            ]);
        }
        if ($method === 'aggregate') {
            $cfg = self::aggregateConfig();
            $params = ['mchid' => $cfg['mchid'], 'out_trade_no' => $orderNo, 'out_refund_no' => $refundNo, 'action' => 'refund'];
            $params['sign'] = self::aggregateSign($params, $cfg['key']);
            $res = self::aggregatePost($cfg['base'] . $cfg['query_path'], $params);
            if (!$res['ok']) {
                if (self::channelNotFound($res)) {
                    return self::ok(['status' => 'NOT_FOUND', 'raw_status' => 'NOT_FOUND', 'message' => '渠道无此记录', 'data' => $res['data'], 'raw' => $res['raw']]);
                }
                return $res;
            }
            $d = $res['data'];
            $state = isset($d['status']) ? strtoupper((string)$d['status']) : '';
            $map = ['SUCCESS' => 'SUCCESS', 'REFUNDED' => 'SUCCESS', 'PROCESSING' => 'PROCESSING', 'FAILED' => 'FAILED'];
            return self::ok([
                'status'   => isset($map[$state]) ? $map[$state] : 'UNKNOWN',
                'raw_status' => $state,
                'refund_id' => isset($d['refund_id']) ? (string)$d['refund_id'] : '',
                'data'      => $d,
                'raw'       => $res['raw'],
            ]);
        }
        return self::fail('unsupported_method', '不支持的支付方式');
    }

    /**
     * 关闭渠道订单（用于未支付订单超时/后台手动关闭）
     */
    public static function close($method, array $order)
    {
        $orderNo = (string)$order['order_no'];
        if ($method === 'wechat') {
            $cfg = self::wechatConfig();
            if ($cfg['mchid'] === '' || trim($cfg['private_key']) === '') {
                return self::fail('wechat_config_incomplete', '微信关单需要商户号与商户私钥');
            }
            $res = self::wechatRequest('POST', '/v3/pay/transactions/out-trade-no/' . rawurlencode($orderNo) . '/close', ['mchid' => $cfg['mchid']], $cfg);
            return $res['ok'] ? self::ok(['status' => 'CLOSED']) : $res;
        }
        if ($method === 'alipay') {
            $cfg = self::alipayConfig();
            $res = self::alipayCall('alipay.trade.close', ['out_trade_no' => $orderNo], $cfg);
            return $res['ok'] ? self::ok(['status' => 'CLOSED']) : $res;
        }
        return self::ok(['status' => 'UNSUPPORTED']);
    }

    // ================================================================
    // 通用工具
    // ================================================================

    /**
     * 执行 HTTP 请求（curl），返回 status / headers / body / error
     */
    public static function http($method, $url, array $headers = [], $body = null)
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'PHP curl 扩展未启用'];
        }
        $respHeaders = [];
        $ch = curl_init($url);
        // HTTPS 证书链：优先用 PHP 的 curl.cainfo，其次用站点设置里的 CA 文件路径；
        // 都未配置时沿用 curl 默认（Linux 常见可用，Windows 服务器通常需要显式配置）
        $caFile = trim((string)ini_get('curl.cainfo'));
        if ($caFile === '') {
            $caFile = trim((string)site_config('pay_ca_bundle', ''));
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($line, 0, $pos)));
                    $respHeaders[$name] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ];
        if ($caFile !== '' && @is_file($caFile)) {
            $opts[CURLOPT_CAINFO] = $caFile;
        }
        if ($body !== null && $body !== '') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($err !== '' && (stripos($err, 'certificate') !== false || stripos($err, 'SSL') !== false)) {
            $err .= '（HTTPS 证书校验失败：请在「支付设置 → 订单与调试」指定 CA 证书文件，或为 PHP 配置 curl.cainfo）';
        }
        return [
            'status'  => $status,
            'headers' => $respHeaders,
            'body'    => $out === false ? '' : (string)$out,
            'error'   => $err === '' ? '' : (string)$err,
        ];
    }

    /**
     * RSA-SHA256 签名（返回 base64，失败 null）
     */
    public static function rsaSign($message, $privateKeyPem)
    {
        $key = @openssl_pkey_get_private((string)$privateKeyPem);
        if ($key === false) {
            return null;
        }
        $sig = '';
        $ok = @openssl_sign((string)$message, $sig, $key, OPENSSL_ALGO_SHA256);
        return $ok ? base64_encode($sig) : null;
    }

    /**
     * RSA-SHA256 验签
     */
    public static function rsaVerify($message, $signature, $publicKeyPem)
    {
        $key = @openssl_pkey_get_public((string)$publicKeyPem);
        if ($key === false) {
            return false;
        }
        $ok = @openssl_verify((string)$message, (string)base64_decode((string)$signature, true), $key, OPENSSL_ALGO_SHA256);
        return $ok === 1;
    }

    /**
     * 规范化 PEM：允许用户只贴 base64（自动补 BEGIN/END 并按 64 字符换行）
     *
     * @param string $text 原始文本（可能含证书/公钥/私钥）
     * @param string $type PRIVATE KEY / PUBLIC KEY / CERTIFICATE
     */
    public static function normalizePem($text, $type = 'PUBLIC KEY')
    {
        $text = trim((string)$text);
        if ($text === '') {
            return '';
        }
        if (strpos($text, '-----BEGIN') !== false) {
            return $text;
        }
        $body = preg_replace('/\s+/', '', $text);
        if ($body === '') {
            return '';
        }
        $wrapped = chunk_split($body, 64, "\n");
        return "-----BEGIN {$type}-----\n" . $wrapped . "-----END {$type}-----\n";
    }

    /**
     * 随机串（微信 nonce）
     */
    public static function nonce($len = 16)
    {
        $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $out = '';
        $max = strlen($chars) - 1;
        for ($i = 0; $i < $len; $i++) {
            $out .= $chars[random_int(0, $max)];
        }
        return $out;
    }

    /**
     * 判断渠道返回是否属于「记录不存在」（订单/退款单未找到），用于归一为 NOT_FOUND
     *
     * 不同渠道的表达方式不同：微信是 404/ORDER_NOT_EXISTS，支付宝是 40004 且
     * sub_code 为 ACQ.TRADE_NOT_EXIST / ACQ.REFUND_NOT_EXIST，聚合则表现为业务码+文字提示。
     */
    public static function channelNotFound(array $res)
    {
        $code = (string)(isset($res['code']) ? $res['code'] : '');
        $msg  = (string)(isset($res['message']) ? $res['message'] : '');
        if (strpos($code, 'wechat_http_404') === 0 || $code === 'wechat_RESOURCE_NOT_EXISTS' || $code === 'wechat_ORDER_NOT_EXIST') {
            return true;
        }
        $dataJson = '';
        try {
            $dataJson = json_encode(isset($res['data']) ? $res['data'] : [], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            $dataJson = '';
        }
        if (stripos($dataJson, 'TRADE_NOT_EXIST') !== false || stripos($dataJson, 'REFUND_NOT_EXIST') !== false) {
            return true;
        }
        if (stripos($msg, '不存在') !== false || stripos($msg, 'not exist') !== false) {
            return true;
        }
        return false;
    }

    /** 统一成功结构 */
    public static function ok(array $data = [])
    {
        return array_merge([
            'ok'        => true,
            'code'      => '',
            'message'   => '',
            'pay_url'   => '',
            'prepay_id' => '',
            'trade_no'  => '',
            'status'    => '',
            'data'      => [],
            'raw'       => '',
        ], $data);
    }

    /** 统一失败结构 */
    public static function fail($code, $message, array $data = [], $raw = '')
    {
        return [
            'ok'        => false,
            'code'      => (string)$code,
            'message'   => (string)$message,
            'pay_url'   => '',
            'prepay_id' => '',
            'trade_no'  => '',
            'status'    => '',
            'data'      => $data,
            'raw'       => (string)$raw,
        ];
    }
}

/**
 * 分 → 元字符串（支付宝金额口径），命名空间内小工具函数
 */
if (!function_exists('qbcms\\Core\\PaymentModelYuan')) {
    function PaymentModelYuan($fen)
    {
        return number_format(((int)$fen) / 100, 2, '.', '');
    }
}