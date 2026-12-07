<?php
namespace qbcms\Core;

/**
 * CaStore - CA 根证书解析（三条 HTTPS 通道共用）
 *
 * 取用优先级：站点设置 market_feed_cainfo > php.ini 的 curl.cainfo > 随包 app/Core/Keys/cacert.pem
 *
 * 背景：Windows 下 PHP 默认不带根证书，curl / stream 走 HTTPS 会校验失败。此前 MarketFeed 单独做了
 * 选证书，PluginChannel 与 Updater 则在失败后「降级为不验证」，等于放弃证书校验；本类把同一套
 * 优先级抽出来，三处共用，不再各自降级。
 */
class CaStore
{
    /**
     * 当前可用的 CA 文件绝对路径；三者都不可用时返回空串（调用方按系统默认行为校验）
     *
     * @return string
     */
    public static function file()
    {
        if (function_exists('site_config')) {
            try {
                $custom = trim((string)site_config('market_feed_cainfo', ''));
                if ($custom !== '' && is_file($custom)) {
                    return $custom;
                }
            } catch (\Throwable $e) {
                // 站点设置不可读（如数据库未就绪）时跳过，回落 php.ini 与随包证书
            }
        }

        $ini = trim((string)ini_get('curl.cainfo'));
        if ($ini !== '' && is_file($ini)) {
            return $ini;
        }

        $bundled = __DIR__ . '/Keys/cacert.pem';
        return is_file($bundled) ? $bundled : '';
    }

    /**
     * 给 cURL 句柄挂上 CA（cURL 通道统一入口）
     *
     * @param resource|\CurlHandle $ch
     * @return void
     */
    public static function applyCurl($ch)
    {
        $ca = self::file();
        if ($ca !== '') {
            curl_setopt($ch, CURLOPT_CAINFO, $ca);
        }
    }

    /**
     * stream 上下文的 ssl 选项（fopen / file_get_contents 通道统一入口）
     *
     * @return array
     */
    public static function streamOptions()
    {
        $opts = ['verify_peer' => true, 'verify_peer_name' => true];
        $ca = self::file();
        if ($ca !== '') {
            $opts['cafile'] = $ca;
        }
        return $opts;
    }
}