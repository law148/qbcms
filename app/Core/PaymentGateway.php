<?php
/**
 * PaymentGateway - 支付网关回调验签（微信 / 支付宝 / 聚合）
 *
 * 定位：只做「回调报文 → 可信支付结果」这一段，不发起下单、不调用退款接口，
 *       也不依赖第三方 SDK（仅用 PHP 自带的 openssl / hash 扩展）。
 *
 * 三个渠道的验签口径：
 *   1. 微信支付 APIv3：请求头 Wechatpay-Signature / Timestamp / Nonce 参与验签，
 *      报文 = timestamp + "\n" + nonce + "\n" + body + "\n"，用平台证书公钥做 RSA-SHA256 校验；
 *      业务数据在 resource 里，用 APIv3 密钥做 AES-256-GCM 解密后得到 out_trade_no / trade_state / amount。
 *   2. 支付宝：去掉 sign、sign_type 后按参数名升序拼 k=v&k=v，用支付宝公钥做 RSA2（SHA256）验签。
 *   3. 聚合支付：约定回调带 sign，按同样的升序拼接口径做 HMAC-SHA256 比对。
 *
 * 凭据全部来自「网站设置 → 支付设置」（settings 表，经 site_config() 读取），不硬编码；
 * 缺凭据时一律拒绝，交由调用方记录日志并给出渠道要求的失败应答。
 *
 * @package qbcms\Core
 */

namespace qbcms\Core;

class PaymentGateway
{
    /** 微信回调时间戳允许的偏差（秒） */
    const WECHAT_TS_SKEW = 300;

    /**
     * 微信支付凭据
     * @return array ['platform_key'=>string,'apiv3_key'=>string,'mchid'=>string,'appid'=>string]
     */
    public static function wechatConfig()
    {
        return [
            'platform_key' => trim((string)site_config('pay_wechat_platform_cert', '')),
            'apiv3_key'    => trim(SecretBox::decrypt((string)site_config('pay_wechat_apiv3_key', ''))),
            'mchid'        => trim((string)site_config('pay_wechat_mchid', '')),
            'appid'        => trim((string)site_config('pay_wechat_appid', '')),
        ];
    }

    /**
     * 支付宝凭据
     * @return array ['public_key'=>string,'appid'=>string]
     */
    public static function alipayConfig()
    {
        return [
            'public_key' => trim((string)site_config('pay_alipay_public_key', '')),
            'appid'      => trim((string)site_config('pay_alipay_appid', '')),
        ];
    }

    /**
     * 聚合支付凭据
     * @return array ['key'=>string,'mchid'=>string]
     */
    public static function aggregateConfig()
    {
        return [
            'key'   => (string)SecretBox::decrypt((string)site_config('pay_aggregate_key', '')),
            'mchid' => trim((string)site_config('pay_aggregate_mchid', '')),
        ];
    }

    // ================================================================
    // 微信支付 APIv3
    // ================================================================

    /**
     * 验签微信 APIv3 回调并解密业务数据
     *
     * @param array  $headers 小写键名的请求头（wechatpay-signature / -timestamp / -nonce / -serial）
     * @param string $rawBody 原始报文
     * @return array ['ok'=>bool,'reason'=>string,'data'=>array,'event'=>string]
     */
    public static function verifyWechat(array $headers, $rawBody)
    {
        $cfg = self::wechatConfig();
        if ($cfg['platform_key'] === '') {
            return self::fail('wechat_platform_key_missing');
        }
        $rawBody = (string)$rawBody;
        if (trim($rawBody) === '') {
            return self::fail('empty_body');
        }

        $signature = self::header($headers, 'wechatpay-signature');
        $timestamp = self::header($headers, 'wechatpay-timestamp');
        $nonce     = self::header($headers, 'wechatpay-nonce');
        if ($signature === '' || $timestamp === '' || $nonce === '') {
            return self::fail('wechat_signature_missing');
        }
        if (!ctype_digit($timestamp) || abs(time() - (int)$timestamp) > self::WECHAT_TS_SKEW) {
            return self::fail('wechat_timestamp_invalid');
        }

        $message = $timestamp . "\n" . $nonce . "\n" . $rawBody . "\n";
        $key     = @openssl_pkey_get_public($cfg['platform_key']);
        if ($key === false) {
            return self::fail('wechat_platform_key_invalid');
        }
        $verified = openssl_verify($message, (string)base64_decode($signature, true), $key, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            return self::fail('wechat_signature_invalid');
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return self::fail('wechat_body_invalid');
        }
        $event = isset($payload['event_type']) ? (string)$payload['event_type'] : '';

        $data = $payload;
        if (!empty($payload['resource']['ciphertext'])) {
            $plain = self::wechatDecrypt($payload['resource'], $cfg['apiv3_key']);
            if ($plain === null) {
                return self::fail('wechat_decrypt_failed');
            }
            $decoded = json_decode($plain, true);
            if (!is_array($decoded)) {
                return self::fail('wechat_resource_invalid');
            }
            $data = $decoded;
        }

        return ['ok' => true, 'reason' => '', 'data' => $data, 'event' => $event];
    }

    /**
     * 解密微信 APIv3 回执中的 resource（AES-256-GCM，密文末 16 字节为 tag）
     *
     * @return string|null 失败返回 null
     */
    public static function wechatDecrypt(array $resource, $apiv3Key)
    {
        $key = (string)$apiv3Key;
        if (strlen($key) !== 32) {
            return null;
        }
        $ciphertext = isset($resource['ciphertext']) ? (string)base64_decode((string)$resource['ciphertext'], true) : '';
        $nonce      = isset($resource['nonce']) ? (string)$resource['nonce'] : '';
        $aad        = isset($resource['associated_data']) ? (string)$resource['associated_data'] : '';
        if ($ciphertext === '' || strlen($ciphertext) <= 16) {
            return null;
        }
        $tag  = substr($ciphertext, -16);
        $data = substr($ciphertext, 0, -16);
        $plain = @openssl_decrypt($data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
        return $plain === false ? null : $plain;
    }

    // ================================================================
    // 支付宝
    // ================================================================

    /**
     * 验签支付宝异步通知（RSA2）
     *
     * @param array $params 回调参数（$_POST 或解析后的参数）
     * @return array ['ok'=>bool,'reason'=>string,'data'=>array]
     */
    public static function verifyAlipay(array $params)
    {
        $cfg = self::alipayConfig();
        if ($cfg['public_key'] === '') {
            return self::fail('alipay_public_key_missing');
        }
        $sign = isset($params['sign']) ? (string)$params['sign'] : '';
        if ($sign === '') {
            return self::fail('alipay_sign_missing');
        }

        $signType = isset($params['sign_type']) ? strtoupper((string)$params['sign_type']) : 'RSA2';
        if ($signType !== 'RSA2' && $signType !== 'RSA') {
            return self::fail('alipay_sign_type_unsupported');
        }

        $data = self::canonical($params, ['sign', 'sign_type']);
        $key  = @openssl_pkey_get_public($cfg['public_key']);
        if ($key === false) {
            return self::fail('alipay_public_key_invalid');
        }
        $algorithm = $signType === 'RSA' ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256;
        $verified  = openssl_verify($data, (string)base64_decode($sign, true), $key, $algorithm);
        if ($verified !== 1) {
            return self::fail('alipay_signature_invalid');
        }

        // 应用标识必须与本站配置一致，防止把别家的通知打进来
        if ($cfg['appid'] !== '' && isset($params['app_id']) && (string)$params['app_id'] !== $cfg['appid']) {
            return self::fail('alipay_appid_mismatch');
        }

        return ['ok' => true, 'reason' => '', 'data' => $params];
    }

    // ================================================================
    // 聚合支付（HMAC-SHA256 约定）
    // ================================================================

    /**
     * 验签聚合支付回调（HMAC-SHA256）
     *
     * 约定报文：除 sign 外的参数按名升序拼 k=v&k=v（空值跳过），
     * 以商户密钥做 HMAC-SHA256（hex），与回调 sign 做恒定时间比较。
     *
     * @param array $params
     * @return array ['ok'=>bool,'reason'=>string,'data'=>array]
     */
    public static function verifyAggregate(array $params)
    {
        $cfg = self::aggregateConfig();
        if ($cfg['key'] === '') {
            return self::fail('aggregate_key_missing');
        }
        $sign = isset($params['sign']) ? strtolower((string)$params['sign']) : '';
        if ($sign === '') {
            return self::fail('aggregate_sign_missing');
        }
        $data = self::canonical($params, ['sign']);
        $calc = hash_hmac('sha256', $data, $cfg['key']);
        if (!hash_equals($calc, $sign)) {
            return self::fail('aggregate_signature_invalid');
        }
        if ($cfg['mchid'] !== '' && isset($params['mchid']) && (string)$params['mchid'] !== $cfg['mchid']) {
            return self::fail('aggregate_mchid_mismatch');
        }
        return ['ok' => true, 'reason' => '', 'data' => $params];
    }

    // ================================================================
    // 公共辅助
    // ================================================================

    /**
     * 取请求头（大小写不敏感）
     */
    public static function header(array $headers, $name)
    {
        $name = strtolower((string)$name);
        if (isset($headers[$name])) {
            return trim((string)$headers[$name]);
        }
        $alt = 'http_' . str_replace('-', '_', $name);
        if (isset($headers[$alt])) {
            return trim((string)$headers[$alt]);
        }
        return '';
    }

    /**
     * 从 $_SERVER 提取所有请求头（键名小写）
     *
     * @return array
     */
    public static function requestHeaders()
    {
        $out = [];
        foreach ($_SERVER as $k => $v) {
            if (strpos($k, 'HTTP_') === 0) {
                $name = strtolower(str_replace('_', '-', substr($k, 5)));
                $out[$name] = (string)$v;
            }
        }
        // CONTENT_TYPE / CONTENT_LENGTH 不带 HTTP_ 前缀
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $out['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
        }
        return $out;
    }

    /**
     * 参与验签的规范串：去掉排除项后按参数名升序拼接 k=v，空值跳过
     *
     * @param array $params
     * @param array $exclude 排除的参数名
     * @return string
     */
    public static function canonical(array $params, array $exclude = [])
    {
        $pairs = [];
        foreach ($params as $k => $v) {
            if (in_array((string)$k, $exclude, true) || is_array($v)) {
                continue;
            }
            $v = (string)$v;
            if ($v === '') {
                continue;
            }
            $pairs[(string)$k] = $v;
        }
        ksort($pairs, SORT_STRING);
        $parts = [];
        foreach ($pairs as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        return implode('&', $parts);
    }

    /**
     * 统一失败结构
     */
    private static function fail($reason)
    {
        return ['ok' => false, 'reason' => (string)$reason, 'data' => [], 'event' => ''];
    }
}