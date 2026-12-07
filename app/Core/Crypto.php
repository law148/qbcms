<?php
/**
 * Crypto - 密钥与签名工具（阶段0 公共能力）
 *
 * 职责：
 *   1. 生成 RSA 密钥对（可选口令加密私钥）；
 *   2. 对数据签名 / 验签；
 *   3. 计算摘要（字符串 / 文件）；
 *   4. 计算公钥指纹（便于密钥清单与轮换比对）。
 *
 * 签名通道约定（与 PluginManager::installFromZip 完全一致，务必保持）：
 *   data      = hash('sha256', $pluginJson . $pluginPhp)   // 十六进制字符串
 *   signature = openssl_sign(data, privateKey, 'SHA256')   // 原始二进制
 *   plugin.sign 文件内容 = base64_encode(signature)
 *   验签      = openssl_verify(data, base64_decode(plugin.sign), publicKeyPem, 'SHA256') === 1
 *
 * 安全边界：
 *   - 本类不把任何私钥写入磁盘、不写入日志；
 *   - 私钥仅在内存中以 PEM 字符串流转，由调用方决定保管方式
 *     （官方私钥必须离线保管，不得进入代码仓库或安装包）；
 *   - 本类只在调用方明确给出路径时才读写文件，且仅用于“写入公钥/签名”等非机密产物。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class Crypto
{
    /** 摘要算法（十六进制摘要用） */
    const HASH_ALGO = 'sha256';

    /** 签名算法（openssl_sign / openssl_verify 使用） */
    const SIGN_ALGO = 'SHA256';

    /** 默认 RSA 位数 */
    const DEFAULT_BITS = 3072;

    /** 允许的 RSA 位数（防止误用弱密钥） */
    const ALLOWED_BITS = [2048 => true, 3072 => true, 4096 => true];

    // ================================================================
    // 一、密钥生成与检测
    // ================================================================

    /**
     * 生成 RSA 密钥对
     *
     * @param int    $bits       RSA 位数，仅允许 2048 / 3072 / 4096
     * @param string $passphrase 私钥口令；为空表示不加密（不推荐用于长期私钥）
     * @return array ['private'=>PEM字符串, 'public'=>PEM字符串]
     */
    public static function generateKeyPair($bits = self::DEFAULT_BITS, $passphrase = '')
    {
        $bits = (int)$bits;
        if (!isset(self::ALLOWED_BITS[$bits])) {
            throw new \InvalidArgumentException('不支持的 RSA 位数: ' . $bits . '（允许 2048/3072/4096）');
        }
        if (!extension_loaded('openssl')) {
            throw new \RuntimeException('未启用 openssl 扩展，无法生成密钥');
        }

        $config = [
            'private_key_bits' => $bits,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        $cfgFile = self::opensslConfigFile();
        if ($cfgFile !== null) {
            $config['config'] = $cfgFile;
        }
        $res = openssl_pkey_new($config);
        if ($res === false) {
            throw new \RuntimeException('密钥生成失败: ' . self::opensslError());
        }

        $exportArgs = $cfgFile !== null ? ['config' => $cfgFile] : [];
        $privatePem = '';
        $exportOk = ($passphrase === '')
            ? openssl_pkey_export($res, $privatePem, null, $exportArgs)
            : openssl_pkey_export($res, $privatePem, $passphrase, $exportArgs);
        if ($exportOk === false || $privatePem === '') {
            throw new \RuntimeException('私钥导出失败: ' . self::opensslError());
        }

        $details = openssl_pkey_get_details($res);
        if ($details === false || empty($details['key'])) {
            throw new \RuntimeException('公钥导出失败: ' . self::opensslError());
        }

        return ['private' => $privatePem, 'public' => $details['key']];
    }

    /**
     * 由私钥推导公钥 PEM
     * @param string $privateKeyPem
     * @param string $passphrase
     * @return string
     */
    public static function publicKeyFromPrivate($privateKeyPem, $passphrase = '')
    {
        $res = self::loadPrivateKey($privateKeyPem, $passphrase);
        $details = openssl_pkey_get_details($res);
        if ($details === false || empty($details['key'])) {
            throw new \RuntimeException('公钥导出失败: ' . self::opensslError());
        }
        return $details['key'];
    }

    /**
     * 校验是否为可用的私钥
     */
    public static function isPrivateKey($pem, $passphrase = '')
    {
        try {
            self::loadPrivateKey($pem, $passphrase);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 校验是否为可用的公钥
     */
    public static function isPublicKey($pem)
    {
        if (!is_string($pem) || $pem === '') {
            return false;
        }
        $res = @openssl_pkey_get_public($pem);
        return $res !== false;
    }

    /**
     * 加载私钥资源（内部使用）
     * @return \OpenSSLAsymmetricKey
     */
    private static function loadPrivateKey($privateKeyPem, $passphrase = '')
    {
        if (!is_string($privateKeyPem) || trim($privateKeyPem) === '') {
            throw new \InvalidArgumentException('私钥为空');
        }
        $res = @openssl_pkey_get_private($privateKeyPem, $passphrase);
        if ($res === false) {
            // 不回显私钥内容，仅给出错误码
            throw new \RuntimeException('私钥不可用（口令错误或格式不正确）: ' . self::opensslError());
        }
        return $res;
    }

    /**
     * 加载公钥资源（内部使用）
     * @return \OpenSSLAsymmetricKey
     */
    private static function loadPublicKey($publicKeyPem)
    {
        if (!is_string($publicKeyPem) || trim($publicKeyPem) === '') {
            throw new \InvalidArgumentException('公钥为空');
        }
        $res = @openssl_pkey_get_public($publicKeyPem);
        if ($res === false) {
            throw new \RuntimeException('公钥不可用（格式不正确）: ' . self::opensslError());
        }
        return $res;
    }

    // ================================================================
    // 二、摘要与指纹
    // ================================================================

    /**
     * 计算字符串的 sha256 十六进制摘要
     */
    public static function digest($data)
    {
        return hash(self::HASH_ALGO, (string)$data);
    }

    /**
     * 计算文件的 sha256 十六进制摘要
     * @param string $path 文件绝对路径
     */
    public static function hashFile($path)
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException('文件不存在: ' . $path);
        }
        $h = hash_file(self::HASH_ALGO, $path);
        if ($h === false) {
            throw new \RuntimeException('文件摘要计算失败: ' . $path);
        }
        return $h;
    }

    /**
     * 公钥指纹（对 DER 编码取 sha256，返回带冒号分隔的大小写无关十六进制）
     * 用途：发布密钥清单、轮换比对，不泄露私钥信息。
     */
    public static function fingerprint($publicKeyPem)
    {
        $res = self::loadPublicKey($publicKeyPem);
        $details = openssl_pkey_get_details($res);
        if ($details === false || !isset($details['rsa']['n'])) {
            throw new \RuntimeException('无法计算公钥指纹: ' . self::opensslError());
        }
        $der = $details['rsa']['n'] . '|' . ($details['rsa']['e'] ?? '');
        $hex = strtoupper(hash(self::HASH_ALGO, $der));
        return implode(':', str_split($hex, 2));
    }

    // ================================================================
    // 三、签名与验签
    // ================================================================

    /**
     * 对数据签名，返回 base64 字符串（便于写入文本文件）
     *
     * @param string $data         被签名数据
     * @param string $privateKeyPem
     * @param string $passphrase
     * @return string base64 编码的签名
     */
    public static function sign($data, $privateKeyPem, $passphrase = '')
    {
        return base64_encode(self::signRaw($data, $privateKeyPem, $passphrase));
    }

    /**
     * 对数据签名，返回原始二进制
     */
    public static function signRaw($data, $privateKeyPem, $passphrase = '')
    {
        $res = self::loadPrivateKey($privateKeyPem, $passphrase);
        $signature = '';
        if (!openssl_sign((string)$data, $signature, $res, self::SIGN_ALGO)) {
            throw new \RuntimeException('签名失败: ' . self::opensslError());
        }
        return $signature;
    }

    /**
     * 验签（签名为 base64 字符串）
     */
    public static function verify($data, $signatureBase64, $publicKeyPem)
    {
        if (!is_string($signatureBase64)) {
            return false;
        }
        $raw = base64_decode($signatureBase64, true);
        if ($raw === false) {
            return false;
        }
        return self::verifyRaw($data, $raw, $publicKeyPem);
    }

    /**
     * 验签（签名为原始二进制）
     */
    public static function verifyRaw($data, $signatureRaw, $publicKeyPem)
    {
        try {
            $res = self::loadPublicKey($publicKeyPem);
        } catch (\Throwable $e) {
            return false;
        }
        return openssl_verify((string)$data, $signatureRaw, $res, self::SIGN_ALGO) === 1;
    }

    // ================================================================
    // 四、插件包签名通道（与 PluginManager 约定一致）
    // ================================================================

    /**
     * 生成插件包签名（plugin.sign 文件内容）
     *
     * @param string $pluginJson  plugin.json 原始内容
     * @param string $pluginPhp   Plugin.php 原始内容
     * @param string $privateKeyPem
     * @param string $passphrase
     * @return string base64 签名
     */
    public static function signPluginPackage($pluginJson, $pluginPhp, $privateKeyPem, $passphrase = '')
    {
        $data = hash(self::HASH_ALGO, $pluginJson . $pluginPhp);
        return self::sign($data, $privateKeyPem, $passphrase);
    }

    /**
     * 校验插件包签名
     *
     * @param string $pluginJson
     * @param string $pluginPhp
     * @param string $signatureBase64 plugin.sign 内容
     * @param string $publicKeyPem
     * @return bool
     */
    public static function verifyPluginPackage($pluginJson, $pluginPhp, $signatureBase64, $publicKeyPem)
    {
        $data = hash(self::HASH_ALGO, $pluginJson . $pluginPhp);
        return self::verify($data, $signatureBase64, $publicKeyPem);
    }

    // ================================================================
    // 四之二、主题包签名通道（与 ThemeManager 约定一致）
    // ================================================================

    /**
     * 主题包签名载荷
     *
     * 覆盖范围 = theme.json 原始内容 + 包内全部文件（相对路径与 sha256，按路径升序）。
     * 载荷 = sha256( themeJson . "\n" . 逐行 "path\tsha256" )，签名文件为包根目录的 theme.sign（base64）。
     *
     * @param string $themeJson  theme.json 原始内容
     * @param array  $fileHashes ['相对路径' => 'sha256']
     * @return string
     */
    public static function themeSignaturePayload($themeJson, array $fileHashes)
    {
        ksort($fileHashes, SORT_STRING);
        $lines = [];
        foreach ($fileHashes as $path => $hash) {
            $lines[] = str_replace('\\', '/', (string)$path) . "\t" . strtolower((string)$hash);
        }
        return hash(self::HASH_ALGO, (string)$themeJson . "\n" . implode("\n", $lines));
    }

    /**
     * 生成主题包签名（theme.sign 文件内容）
     *
     * @param string $themeJson
     * @param array  $fileHashes
     * @param string $privateKeyPem
     * @param string $passphrase
     * @return string base64 签名
     */
    public static function signThemePackage($themeJson, array $fileHashes, $privateKeyPem, $passphrase = '')
    {
        return self::sign(self::themeSignaturePayload($themeJson, $fileHashes), $privateKeyPem, $passphrase);
    }

    /**
     * 校验主题包签名
     *
     * @param string $themeJson
     * @param array  $fileHashes
     * @param string $signatureBase64 theme.sign 内容
     * @param string $publicKeyPem
     * @return bool
     */
    public static function verifyThemePackage($themeJson, array $fileHashes, $signatureBase64, $publicKeyPem)
    {
        return self::verify(self::themeSignaturePayload($themeJson, $fileHashes), $signatureBase64, $publicKeyPem);
    }

    // ================================================================
    // 五、工具
    // ================================================================

    /**
     * 恒定时间字符串比较（用于摘要/令牌比对，避免时序侧信道）
     */
    public static function timingSafeEquals($a, $b)
    {
        return hash_equals((string)$a, (string)$b);
    }

    /**
     * 定位可用的 openssl 配置文件（openssl.cnf）
     *
     * Windows 版 PHP 常因 OPENSSL_CONF 未设置、而 openssl_get_cert_locations()
     * 又不返回 config 项，导致 openssl_pkey_new() 报
     * “configuration file routines::no such file”。此处按以下顺序探测：
     *   1. 环境变量 OPENSSL_CONF
     *   2. openssl_get_cert_locations()['config']
     *   3. 当前 PHP 可执行文件同级的 extras/ssl/openssl.cnf
     *   4. 上一级的 extras/ssl/openssl.cnf
     * 均不可用时返回 null，由 openssl 使用默认行为。
     *
     * @return string|null
     */
    public static function opensslConfigFile()
    {
        $candidates = [];

        $env = getenv('OPENSSL_CONF');
        if (is_string($env) && $env !== '') {
            $candidates[] = $env;
        }

        if (function_exists('openssl_get_cert_locations')) {
            $loc = openssl_get_cert_locations();
            if (is_array($loc) && !empty($loc['config'])) {
                $candidates[] = $loc['config'];
            }
        }

        $bin = defined('PHP_BINARY') ? PHP_BINARY : '';
        if ($bin !== '') {
            $dir = str_replace('\\', '/', dirname($bin));
            $candidates[] = $dir . '/extras/ssl/openssl.cnf';
            $candidates[] = dirname($dir) . '/extras/ssl/openssl.cnf';
        }

        foreach ($candidates as $c) {
            if (is_string($c) && $c !== '' && is_file($c)) {
                return $c;
            }
        }
        return null;
    }

    /**
     * 读取最近的 openssl 错误信息（不含密钥内容，可安全用于日志与提示）
     */
    public static function opensslError()
    {
        $msg = '';
        while (($e = openssl_error_string()) !== false) {
            $msg = $e;
        }
        return $msg === '' ? 'unknown' : $msg;
    }
}