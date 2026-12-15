<?php
namespace qbcms\Core;

/**
 * 市场数据源（前台「市场」栏目使用的远端清单取数层）
 *
 * 职责：
 * 1. 从更新服务器读取插件清单 api/plugin_list.php 与主题清单 api/theme_list.php；
 * 2. 只保留前台展示所需的公开字段（安装校验用的 sha256 / md5 / has_sign 一律不外泄）；
 * 3. 结果落文件缓存（CACHE_PATH/market_feed_{type}.json），默认 1 小时过期，
 *    远程失败时沿用旧缓存，避免官网页面因更新服务器短暂不可用而空白或报错。
 *
 * 设计说明：
 *  - 与后台「应用中心」的 PluginChannel / ThemeChannel 共用同一对接口，保证两处数据同源；
 *    但前台不写 settings 表、不参与安装流程，避免访客请求产生写库行为。
 *  - 下载地址只接受 https 且主机在允许清单内，其余一律丢弃（清单可能被篡改，前台不做二次信任）。
 */
class MarketFeed
{
    /** 插件清单接口 */
    const SOURCE_PLUGIN = 'https://update.qbcms.com/api/plugin_list.php';
    /** 主题清单接口 */
    const SOURCE_THEME  = 'https://update.qbcms.com/api/theme_list.php';

    /** 缓存有效期（秒），可用 site_config('market_feed_ttl') 覆盖 */
    const DEFAULT_TTL = 3600;

    /** 允许的下载/资源主机（前台输出前二次校验） */
    const ALLOWED_HOST = 'update.qbcms.com';

    /** 取数超时（秒） */
    const TIMEOUT = 8;

    /** @var string plugin|theme */
    private $type = 'plugin';

    /** @var string 最近一次错误 */
    private $lastError = '';

    public function __construct($type = 'plugin')
    {
        $type = strtolower(trim((string)$type));
        $this->type = ($type === 'theme') ? 'theme' : 'plugin';
    }

    /**
     * 规范化后的市场条目列表（始终返回数组，失败返回旧缓存或空数组）
     *
     * @param bool $force true=跳过缓存有效期强制刷新
     * @return array
     */
    public function getItems($force = false)
    {
        $cacheFile = $this->cacheFile();
        $cache = $this->readCache($cacheFile);
        $ttl = (int)site_config('market_feed_ttl', self::DEFAULT_TTL);
        if ($ttl <= 0) {
            $ttl = self::DEFAULT_TTL;
        }

        if (!$force && is_array($cache) && isset($cache['fetched_at'])
            && (time() - (int)$cache['fetched_at']) < $ttl) {
            return isset($cache['items']) && is_array($cache['items']) ? $cache['items'] : [];
        }

        $fresh = $this->fetchRemote();
        if ($fresh === null) {
            // 远程不可用：沿用旧数据（可能已过期），无旧数据则返回空列表由模板占位
            return (is_array($cache) && isset($cache['items']) && is_array($cache['items']))
                ? $cache['items'] : [];
        }

        $this->writeCache($cacheFile, [
            'type'       => $this->type,
            'fetched_at' => time(),
            'source'     => $this->sourceUrl(),
            'items'      => $fresh,
        ]);
        return $fresh;
    }

    /** 最近一次错误信息（供后台排障，前台不展示） */
    public function getLastError()
    {
        return $this->lastError;
    }

    /** 对应类型的数据源地址 */
    public function sourceUrl()
    {
        return ($this->type === 'theme') ? self::SOURCE_THEME : self::SOURCE_PLUGIN;
    }

    /** 缓存文件路径 */
    private function cacheFile()
    {
        $dir = rtrim((defined('CACHE_PATH') ? CACHE_PATH : __DIR__ . '/../../cache'), '/\\');
        return $dir . '/market_feed_' . $this->type . '.json';
    }

    /**
     * 拉取并规范化远端清单；失败返回 null
     * @return array|null
     */
    private function fetchRemote()
    {
        $url = $this->sourceUrl();
        $query = http_build_query([
            'product' => 'qbcms',
            'version' => defined('QBCMS_VERSION') ? QBCMS_VERSION : '',
            'php'     => PHP_VERSION,
            'db'      => defined('DB_TYPE') ? DB_TYPE : '',
            'domain'  => isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '',
        ]);
        $body = $this->httpGet($url . '?' . $query);
        if ($body === false) {
            return null;
        }
        $info = json_decode($body, true);
        if (!is_array($info) || empty($info['ok'])) {
            $this->lastError = '清单返回格式异常';
            return null;
        }
        return ($this->type === 'theme') ? $this->normalizeThemes($info) : $this->normalizePlugins($info);
    }

    /**
     * 插件清单规范化（公开字段白名单）
     */
    private function normalizePlugins(array $info)
    {
        $list = [];
        $raw = (isset($info['plugins']) && is_array($info['plugins'])) ? $info['plugins'] : [];
        foreach ($raw as $p) {
            if (!is_array($p) || empty($p['name'])) {
                continue;
            }
            $name = (string)$p['name'];
            if (!preg_match('/^[a-z][a-z0-9_-]{0,47}$/', $name)) {
                continue;
            }
            $latest = $this->pickLatest(isset($p['versions']) ? $p['versions'] : [], $p);
            if ($latest === null) {
                continue;
            }
            $list[] = [
                'type'           => 'plugin',
                'name'           => $name,
                'title'          => $this->text(isset($p['title']) ? $p['title'] : $name),
                'description'    => $this->text(isset($p['description']) ? $p['description'] : ''),
                'author'         => $this->text(isset($p['author']) ? $p['author'] : ''),
                'official'       => !empty($p['official']),
                'icon'           => $this->text(isset($p['icon']) ? $p['icon'] : ''),
                'homepage'       => $this->safeUrl(isset($p['homepage']) ? $p['homepage'] : ''),
                'cover'          => '',
                'latest_version' => $latest['version'],
                'release_date'   => $latest['release_date'],
                'changelog'      => $latest['changelog'],
                'size'           => $latest['size'],
                'requires'       => $latest['requires'],
                'download_url'   => $latest['download_url'],
                'versions'       => $this->versionList(isset($p['versions']) ? $p['versions'] : []),
            ];
        }
        return $this->sortItems($list);
    }

    /**
     * 主题清单规范化（公开字段白名单，含封面与父主题）
     */
    private function normalizeThemes(array $info)
    {
        $list = [];
        $raw = (isset($info['themes']) && is_array($info['themes'])) ? $info['themes'] : [];
        foreach ($raw as $t) {
            if (!is_array($t) || empty($t['name'])) {
                continue;
            }
            $name = (string)$t['name'];
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
                continue;
            }
            $latest = $this->pickLatest(isset($t['versions']) ? $t['versions'] : [], $t);
            if ($latest === null) {
                continue;
            }
            $list[] = [
                'type'           => 'theme',
                'name'           => $name,
                'title'          => $this->text(isset($t['title']) ? $t['title'] : $name),
                'description'    => $this->text(isset($t['description']) ? $t['description'] : ''),
                'author'         => $this->text(isset($t['author']) ? $t['author'] : ''),
                'official'       => !empty($t['official']),
                'icon'           => '',
                'parent'         => $this->text(isset($t['parent']) ? $t['parent'] : ''),
                'homepage'       => $this->safeUrl(isset($t['homepage']) ? $t['homepage'] : ''),
                'cover'          => $this->resolveScreenshot(
                    isset($t['screenshot']) ? (string)$t['screenshot'] : '',
                    $name,
                    $latest['version']
                ),
                'latest_version' => $latest['version'],
                'release_date'   => $latest['release_date'],
                'changelog'      => $latest['changelog'],
                'size'           => $latest['size'],
                'requires'       => $latest['requires'],
                'download_url'   => $latest['download_url'],
                'versions'       => $this->versionList(isset($t['versions']) ? $t['versions'] : []),
            ];
        }
        return $this->sortItems($list);
    }

    /**
     * 详情页版本列表：只暴露公开展示字段
     */
    private function versionList($versions)
    {
        $map = [];
        if (!is_array($versions)) {
            return [];
        }
        foreach ($versions as $v) {
            if (!is_array($v) || empty($v['version'])) {
                continue;
            }
            $ver = trim((string)$v['version']);
            if (!preg_match('/^[0-9]+(?:\.[0-9]+)*$/', $ver)) {
                continue;
            }
            $map[$ver] = [
                'version'      => $ver,
                'release_date' => $this->text(isset($v['release_date']) ? $v['release_date'] : ''),
                'changelog'    => $this->text(isset($v['changelog']) ? $v['changelog'] : ''),
                'size'         => isset($v['size']) ? (int)$v['size'] : 0,
                'requires'     => $this->text(
                    (isset($v['requires']['qbcms']) && $v['requires']['qbcms'] !== '')
                        ? $v['requires']['qbcms'] : ''
                ),
                'has_sign'     => !empty($v['has_sign']),
                'download_url' => $this->safeUrl(isset($v['download_url']) ? $v['download_url'] : ''),
            ];
        }
        uksort($map, 'version_compare');
        return array_values($map);
    }

    /**
     * 取「最新版本」条目：优先 latest_version 指向项，否则取版本号最大者
     * @return array|null
     */
    private function pickLatest($versions, array $owner)
    {
        if (!is_array($versions) || empty($versions)) {
            return null;
        }
        $map = [];
        foreach ($versions as $v) {
            if (!is_array($v) || empty($v['version'])) {
                continue;
            }
            $ver = trim((string)$v['version']);
            if (!preg_match('/^[0-9]+(?:\.[0-9]+)*$/', $ver)) {
                continue;
            }
            $map[$ver] = [
                'version'      => $ver,
                'release_date' => $this->text(isset($v['release_date']) ? $v['release_date'] : ''),
                'changelog'    => $this->text(isset($v['changelog']) ? $v['changelog'] : ''),
                'size'         => isset($v['size']) ? (int)$v['size'] : 0,
                'requires'     => $this->text(
                    (isset($v['requires']['qbcms']) && $v['requires']['qbcms'] !== '')
                        ? $v['requires']['qbcms'] : ''
                ),
                'download_url' => $this->safeUrl(isset($v['download_url']) ? $v['download_url'] : ''),
            ];
        }
        if (empty($map)) {
            return null;
        }
        $latest = isset($owner['latest_version']) ? trim((string)$owner['latest_version']) : '';
        if ($latest !== '' && isset($map[$latest])) {
            return $map[$latest];
        }
        uksort($map, 'version_compare');
        $list = array_values($map);
        return $list[count($list) - 1];
    }

    /**
     * 官方优先 + 更新日期倒序 + 名称升序
     */
    private function sortItems(array $items)
    {
        usort($items, function ($a, $b) {
            if ($a['official'] !== $b['official']) {
                return $a['official'] ? -1 : 1;
            }
            $cmp = strcmp((string)$b['release_date'], (string)$a['release_date']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp((string)$a['name'], (string)$b['name']);
        });
        return $items;
    }

    /**
     * 主题封面：绝对地址直接用；相对文件名按主题包目录推导公网地址；空值返回空串
     */
    private function resolveScreenshot($raw, $name, $version)
    {
        $raw = trim(str_replace('\\', '/', (string)$raw));
        if ($raw === '') {
            return '';
        }
        $absolute = $this->safeUrl($raw);
        if ($absolute !== '') {
            return $absolute;
        }
        $file = basename($raw);
        if ($file === '' || $file === '.' || $file === '..') {
            return '';
        }
        $base = preg_replace('#/api/[^/]*$#', '', self::SOURCE_THEME);
        return $base . '/themes/' . rawurlencode($name) . '/' . rawurlencode($version) . '/'
            . rawurlencode($file);
    }

    /**
     * 文本清洗：去标签、压空白、限长，保留可读中文
     */
    private function text($value, $limit = 0)
    {
        $s = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$value)));
        if ($limit > 0 && mb_strlen($s, 'UTF-8') > $limit) {
            $s = mb_substr($s, 0, $limit, 'UTF-8');
        }
        return $s;
    }

    /**
     * 只接受 https 且主机在允许清单内的地址，其余返回空串
     */
    private function safeUrl($url)
    {
        $url = trim((string)$url);
        if ($url === '' || !preg_match('#^https://#i', $url)) {
            return '';
        }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host !== self::ALLOWED_HOST) {
            return '';
        }
        return $url;
    }

    /**
     * 读取缓存文件（损坏按无缓存处理）
     */
    private function readCache($file)
    {
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /**
     * 写缓存：临时文件 + 原子改名，写失败不影响主流程
     */
    private function writeCache($file, array $payload)
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }
        $tmp = $file . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /**
     * GET 请求：优先 curl，其次 stream context；失败返回 false
     * @return string|false
     */
    private function httpGet($url)
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
                CURLOPT_TIMEOUT        => self::TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT      => 'QBCMS-Market/1.0 (+https://www.qbcms.com)',
            ];
            // Windows 下的 PHP 默认不带 CA 根证书，cURL 校验会直接失败：
            // 优先用站点配置/php.ini 指定的 CA 文件，兜底用随包分发的 cacert.pem
            $ca = $this->caFile();
            if ($ca !== '') {
                $opts[CURLOPT_CAINFO] = $ca;
            }
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            if ($body === false || $code !== 200) {
                $this->lastError = $code !== 200 ? ('HTTP ' . $code) : $err;
                return false;
            }
            return $body;
        }

        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => self::TIMEOUT,
                'user_agent'    => 'QBCMS-Market/1.0 (+https://www.qbcms.com)',
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);
        $ca = $this->caFile();
        if ($ca !== '') {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'GET',
                    'timeout'       => self::TIMEOUT,
                    'user_agent'    => 'QBCMS-Market/1.0 (+https://www.qbcms.com)',
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer'      => true,
                    'verify_peer_name' => true,
                    'cafile'           => $ca,
                ],
            ]);
        }
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            $this->lastError = '网络请求失败';
            return false;
        }
        return $body;
    }

    /**
     * CA 根证书文件：站点设置 market_feed_cainfo > php.ini 的 curl.cainfo > 随包 cacert.pem
     * @return string 空串表示不指定（交由系统默认）
     */
    private function caFile()
    {
        return CaStore::file();
    }
}