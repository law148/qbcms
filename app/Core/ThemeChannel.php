<?php
/**
 * ThemeChannel - QBCMS 主题在线通道（应用中心 · 主题市场）
 *
 * 职责：
 *   1. 接口地址：读取/保存主题清单接口（settings.theme_server_url；留空即关闭在线通道）
 *   2. 检查：按节流间隔请求远端主题清单，缓存清单与检查时间
 *   3. 合并：远端清单 + 本地已装主题 → 标注可安装 / 可升级 / 已最新
 *   4. 下载：仅 https（本机调试放行 localhost），按清单声明的 size/sha256 校验
 *   5. 安装/升级：下载校验通过后交 ThemeManager（保留签名/白名单/结构校验，不降低强度）
 *
 * 不新建数据表，只读写 settings 键值；下载产物落 cache/theme_channel/，属可清除缓存。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\ThemeManager;

class ThemeChannel
{
    /** 默认主题清单接口地址（留空时不使用；界面以占位提示给出） */
    const DEFAULT_SOURCE_URL = 'https://update.qbcms.com/api/theme_list.php';

    const SETTING_SOURCE         = 'theme_server_url';
    const SETTING_CHECK_TIME     = 'theme_check_time';
    const SETTING_CHECK_INTERVAL = 'theme_check_interval';
    const SETTING_LATEST_INFO    = 'theme_latest_info';

    /** @var string 站点根 */
    private $root;

    /** @var string 下载工作目录 */
    private $workDir;

    /** @var string 最近一次错误 */
    private $lastError = '';

    public function __construct()
    {
        $this->root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 2);
        $cache = (defined('CACHE_PATH') && CACHE_PATH !== '') ? CACHE_PATH : $this->root . DIRECTORY_SEPARATOR . 'cache';
        $this->workDir = rtrim($cache, '/\\') . DIRECTORY_SEPARATOR . 'theme_channel';
    }

    public function getLastError()
    {
        return $this->lastError;
    }

    /* ================================================================
     * 一、接口地址
     * ================================================================ */

    /**
     * 接口地址：从未配置时返回官方默认地址；显式保存为空串表示关闭在线通道
     * @return string
     */
    public function getSourceUrl()
    {
        $raw = $this->readSetting(self::SETTING_SOURCE, null);
        if ($raw === null) {
            return self::DEFAULT_SOURCE_URL;
        }
        return trim((string)$raw);
    }

    /**
     * 保存接口地址（仅接受 http/https；空串表示关闭在线通道）
     * @param string $url
     * @return array ['success'=>bool,'message'=>string]
     */
    public function setSourceUrl($url)
    {
        $url = trim((string)$url);
        if ($url !== '') {
            $err = $this->urlError($url);
            if ($err !== '') {
                return ['success' => false, 'message' => $err];
            }
        }
        $this->writeSetting(self::SETTING_SOURCE, $url);
        return ['success' => true, 'message' => $url === '' ? '已关闭主题在线通道' : '已保存主题接口地址'];
    }

    public function isConfigured()
    {
        return $this->getSourceUrl() !== '';
    }

    /* ================================================================
     * 二、检查远端清单
     * ================================================================ */

    /**
     * 检查远端主题清单（节流 + 缓存）
     *
     * @param bool $force 强制刷新
     * @return array ['success'=>bool,'cached'=>bool,'message'=>string,'data'=>array]
     */
    public function check($force = false)
    {
        $this->lastError = '';

        $interval = (int)$this->readSetting(self::SETTING_CHECK_INTERVAL, 86400);
        if ($interval <= 0) {
            $interval = 86400;
        }
        $last = (int)$this->readSetting(self::SETTING_CHECK_TIME, 0);
        if (!$force && $last > 0 && (time() - $last) < $interval) {
            return ['success' => true, 'cached' => true, 'message' => '检查过于频繁，已返回上次结果', 'data' => $this->getCachedInfo()];
        }

        $url = $this->getSourceUrl();
        if ($url === '') {
            return ['success' => false, 'message' => '主题在线通道已关闭（接口地址为空）'];
        }
        $err = $this->urlError($url);
        if ($err !== '') {
            return ['success' => false, 'message' => $err];
        }

        $query = http_build_query([
            'product' => 'qbcms',
            'type'    => 'theme',
            'version' => defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0',
            'php'     => PHP_VERSION,
            'db'      => defined('DB_TYPE') ? DB_TYPE : 'sqlite',
            'domain'  => isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '',
        ]);
        $sep = (strpos($url, '?') === false) ? '?' : '&';
        $body = $this->httpGet($url . $sep . $query, 15);
        if ($body === false) {
            return ['success' => false, 'message' => '无法连接主题接口：' . $this->lastError];
        }

        $info = json_decode($body, true);
        if (!is_array($info) || !isset($info['themes']) || !is_array($info['themes'])) {
            return ['success' => false, 'message' => '主题接口返回数据格式异常'];
        }

        $this->writeSetting(self::SETTING_CHECK_TIME, (string)time());
        $this->writeSetting(self::SETTING_LATEST_INFO, json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return ['success' => true, 'cached' => false, 'message' => '检查完成，远端共 ' . count($info['themes']) . ' 个主题', 'data' => $info];
    }

    public function getCachedCheckTime()
    {
        return (int)$this->readSetting(self::SETTING_CHECK_TIME, 0);
    }

    public function getCachedInfo()
    {
        $json = $this->readSetting(self::SETTING_LATEST_INFO, '');
        if ($json !== '' && $json !== null) {
            $info = json_decode((string)$json, true);
            if (is_array($info)) {
                if (!isset($info['themes']) || !is_array($info['themes'])) {
                    $info['themes'] = [];
                }
                return $info;
            }
        }
        return ['ok' => false, 'checked' => false, 'themes' => []];
    }

    /* ================================================================
     * 三、规范化与合并
     * ================================================================ */

    /**
     * 规范化远端主题清单：返回 [name => entry]
     *
     * entry: name/title/description/author/official/parent/latest_version/versions/latest
     * 版本号非法、缺下载地址或缺 sha256 的条目会被剔除。
     *
     * @param array $info check()/getCachedInfo() 返回的数据
     * @return array
     */
    public static function normalizeRemote($info)
    {
        $out = [];
        if (!is_array($info) || empty($info['themes']) || !is_array($info['themes'])) {
            return $out;
        }
        foreach ($info['themes'] as $t) {
            if (!is_array($t) || empty($t['name'])) {
                continue;
            }
            $name = (string)$t['name'];
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name)) {
                continue;
            }
            $versions = [];
            $raw = isset($t['versions']) && is_array($t['versions']) ? $t['versions'] : [];
            foreach ($raw as $v) {
                if (!is_array($v) || empty($v['version'])) {
                    continue;
                }
                $ver = trim((string)$v['version']);
                $url = isset($v['download_url']) ? trim((string)$v['download_url']) : '';
                $sha = isset($v['sha256']) ? strtolower(trim((string)$v['sha256'])) : '';
                if (!preg_match('/^\d+\.\d+\.\d+$/', $ver) || $url === '' || $sha === '') {
                    continue;
                }
                $versions[$ver] = [
                    'version'      => $ver,
                    'download_url' => $url,
                    'sha256'       => $sha,
                    'size'         => isset($v['size']) ? (int)$v['size'] : 0,
                    'changelog'    => isset($v['changelog']) ? (string)$v['changelog'] : '',
                ];
            }
            if ($versions === []) {
                continue;
            }
            uksort($versions, 'version_compare');
            $latestVer = array_key_last($versions);
            $out[$name] = [
                'name'           => $name,
                'title'          => isset($t['title']) ? (string)$t['title'] : $name,
                'description'    => isset($t['description']) ? (string)$t['description'] : '',
                'author'         => isset($t['author']) ? (string)$t['author'] : '',
                'official'       => !empty($t['official']),
                'parent'         => isset($t['parent']) ? (string)$t['parent'] : '',
                'latest_version' => $latestVer,
                'versions'       => array_values($versions),
                'latest'         => $versions[$latestVer],
            ];
        }
        return $out;
    }

    /**
     * 读取远端主题（读缓存，不联网）
     * @return array
     */
    public function getRemoteThemes()
    {
        return self::normalizeRemote($this->getCachedInfo());
    }

    /**
     * 本地主题 + 远端清单合并
     *
     * @param array $remote normalizeRemote 的结果
     * @param array $local  ThemeManager::getThemes() 的结果
     * @return array 主题行数组（本地优先，追加仅在远端出现的主题）
     */
    public static function mergeStatus($remote, $local)
    {
        $rows = [];
        $localMap = [];
        foreach ((array)$local as $theme) {
            $localMap[(string)$theme['name']] = $theme;
        }

        foreach ($localMap as $name => $theme) {
            $row = $theme;
            $row['installed']     = true;
            $row['remote_status'] = 'none';
            $row['remote_version'] = '';

            // v1.11.1：来源与作者（与插件列表口径一致）
            //   内置主题 → builtin；远端清单同名且 official → official；其余带清单的本地主题 → contribution
            $remoteEntry = isset($remote[$name]) ? $remote[$name] : null;
            $author = isset($theme['author']) ? (string)$theme['author'] : '';
            if ($author === '' && $remoteEntry !== null && isset($remoteEntry['author'])) {
                $author = (string)$remoteEntry['author'];
            }
            $row['author'] = $author;
            if (!empty($theme['builtin'])) {
                $row['source']   = 'builtin';
                $row['official'] = true;
            } elseif ($remoteEntry !== null) {
                $row['official'] = !empty($remoteEntry['official']);
                $row['source']   = $row['official'] ? 'official' : 'contribution';
            } else {
                $row['official'] = false;
                $row['source']   = !empty($theme['has_manifest']) ? 'contribution' : '';
            }

            if (isset($remote[$name])) {
                $latest = (string)$remote[$name]['latest_version'];
                $row['remote_version'] = $latest;
                if (version_compare($latest, (string)$theme['version'] !== '' ? (string)$theme['version'] : '0.0.0', '>')) {
                    $row['remote_status'] = 'upgradable';
                } elseif (version_compare($latest, (string)$theme['version'] !== '' ? (string)$theme['version'] : '0.0.0', '==')) {
                    $row['remote_status'] = 'latest';
                } else {
                    $row['remote_status'] = 'newer_local';
                }
            }
            $rows[] = $row;
        }

        foreach ($remote as $name => $entry) {
            if (isset($localMap[$name])) {
                continue;
            }
            $rows[] = [
                'name'          => $name,
                'title'         => $entry['title'],
                'version'       => '',
                'parent'        => $entry['parent'],
                'has_manifest'  => false,
                'installed'     => false,
                'current'       => false,
                'builtin'       => false,
                'screenshot'    => '',
                'supports'      => [],
                'author'        => isset($entry['author']) ? (string)$entry['author'] : '',
                'official'      => !empty($entry['official']),
                'source'        => !empty($entry['official']) ? 'official' : 'contribution',
                'remote_status' => 'installable',
                'remote_version' => $entry['latest_version'],
            ];
        }

        usort($rows, function ($a, $b) {
            $ia = !empty($a['installed']) ? 0 : 1;
            $ib = !empty($b['installed']) ? 0 : 1;
            if ($ia !== $ib) {
                return $ia - $ib;
            }
            return strcmp((string)$a['name'], (string)$b['name']);
        });
        return $rows;
    }

    /* ================================================================
     * 四、下载
     * ================================================================ */

    /**
     * 下载主题包并按清单校验完整性
     *
     * @param string $name
     * @param string $version 空则取最新
     * @return array ['success'=>bool,'message'=>string,'path'=>string,'entry'=>array|null]
     */
    public function download($name, $version = '')
    {
        $this->lastError = '';
        $remote = $this->getRemoteThemes();
        if (!isset($remote[$name])) {
            return ['success' => false, 'message' => "远端清单中没有主题 {$name}", 'path' => ''];
        }
        $entry = null;
        foreach ($remote[$name]['versions'] as $v) {
            if ($version === '' || $v['version'] === $version) {
                $entry = $v;
            }
            if ($version !== '' && $v['version'] === $version) {
                break;
            }
        }
        if ($entry === null) {
            return ['success' => false, 'message' => "远端没有 {$name} v{$version}", 'path' => ''];
        }

        $err = $this->urlError((string)$entry['download_url']);
        if ($err !== '') {
            return ['success' => false, 'message' => $err, 'path' => ''];
        }
        if (!is_dir($this->workDir) && !@mkdir($this->workDir, 0755, true)) {
            return ['success' => false, 'message' => '无法创建下载临时目录', 'path' => ''];
        }

        $target = $this->workDir . DIRECTORY_SEPARATOR . $name . '-' . $entry['version'] . '.zip';
        if (is_file($target)) {
            @unlink($target);
        }
        if (!$this->httpDownload((string)$entry['download_url'], $target)) {
            return ['success' => false, 'message' => '主题包下载失败：' . $this->lastError, 'path' => ''];
        }

        $size = (int)$entry['size'];
        if ($size > 0 && (int)filesize($target) !== $size) {
            @unlink($target);
            return ['success' => false, 'message' => '主题包大小与清单不符，已丢弃', 'path' => ''];
        }
        $sha = hash_file('sha256', $target);
        if (strtolower((string)$sha) !== strtolower((string)$entry['sha256'])) {
            @unlink($target);
            return ['success' => false, 'message' => '主题包 sha256 校验失败，可能不完整或被篡改，已丢弃', 'path' => ''];
        }

        return ['success' => true, 'message' => '下载完成', 'path' => $target, 'entry' => $entry];
    }

    /* ================================================================
     * 五、在线安装 / 在线升级
     * ================================================================ */

    /**
     * 在线安装主题：下载校验 → 登记白名单 themes 段 → 走 ThemeManager ZIP 安装（不自动启用）
     */
    public function installOnline($name, $version = '')
    {
        $dl = $this->download($name, $version);
        if (empty($dl['success'])) {
            return ['success' => false, 'message' => $dl['message']];
        }
        $zipPath = $dl['path'];

        $reg = ThemeManager::addToWhitelist($name, $zipPath);
        if (empty($reg['success'])) {
            return ['success' => false, 'message' => '信任登记失败：' . $reg['message']];
        }

        $mgr = new ThemeManager();
        $result = $mgr->installFromZip($zipPath);
        @unlink($zipPath);
        return $result;
    }

    /**
     * 在线升级主题：下载校验 → 登记白名单 → ThemeManager 备份后覆盖，失败自动回滚
     */
    public function upgradeOnline($name, $version = '')
    {
        $dl = $this->download($name, $version);
        if (empty($dl['success'])) {
            return ['success' => false, 'message' => $dl['message']];
        }
        $zipPath = $dl['path'];

        $reg = ThemeManager::addToWhitelist($name, $zipPath);
        if (empty($reg['success'])) {
            return ['success' => false, 'message' => '信任登记失败：' . $reg['message']];
        }

        $mgr = new ThemeManager();
        $result = $mgr->upgradeFromZip($zipPath);
        @unlink($zipPath);
        return $result;
    }

    /* ================================================================
     * 六、内部工具
     * ================================================================ */

    private function readSetting($name, $default = '')
    {
        $file = (defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 2)) . '/data/qbcms.db';
        try {
            if (function_exists('site_config')) {
                $val = site_config($name, null);
                return $val === null ? $default : $val;
            }
        } catch (\Throwable $e) {
        }
        return $default;
    }

    private function writeSetting($name, $value)
    {
        try {
            $settings = new \model\SettingsModel();
            $settings->set($name, (string)$value);
        } catch (\Throwable $e) {
            // 设置写入失败不阻断主流程
        }
    }

    private function urlError($url)
    {
        $url = trim((string)$url);
        if ($url === '') {
            return '接口地址为空';
        }
        if (!preg_match('#^https?://#i', $url)) {
            return '接口地址必须是 http/https';
        }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if (stripos($url, 'https://') !== 0 && !$isLocal) {
            return '接口地址必须使用 HTTPS（本机调试可用 localhost）';
        }
        return '';
    }

    private function httpGet($url, $timeout = 15)
    {
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            CaStore::applyCurl($ch);
            curl_setopt($ch, CURLOPT_USERAGENT, 'QBCMS-ThemeChannel/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'));
            $body = curl_exec($ch);
            $err = (string)curl_error($ch);
            if ($body === false) {
                $this->lastError = $err;
                curl_close($ch);
                return false;
            }
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code >= 400) {
                $this->lastError = 'HTTP ' . $code;
                return false;
            }
            return (string)$body;
        }

        $ctx = stream_context_create(['http' => ['timeout' => $timeout], 'ssl' => CaStore::streamOptions()]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            $this->lastError = '请求失败';
            return false;
        }
        return (string)$body;
    }

    private function httpDownload($url, $target)
    {
        if (function_exists('curl_init')) {
            $fp = @fopen($target, 'wb');
            if ($fp === false) {
                $this->lastError = '无法写入临时文件';
                return false;
            }
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_FILE, $fp);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
            curl_setopt($ch, CURLOPT_TIMEOUT, 300);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            CaStore::applyCurl($ch);
            curl_setopt($ch, CURLOPT_USERAGENT, 'QBCMS-ThemeChannel/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'));
            $ok = curl_exec($ch);
            $err = (string)curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($ok === false) {
                $this->lastError = $err;
            }
            curl_close($ch);
            fclose($fp);
            if ($ok === false || $code >= 400) {
                return false;
            }
            return true;
        }

        $ctx = stream_context_create(['http' => ['timeout' => 300], 'ssl' => CaStore::streamOptions()]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            $this->lastError = '下载失败';
            return false;
        }
        return @file_put_contents($target, $body) !== false;
    }
}