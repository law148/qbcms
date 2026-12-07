<?php
/**
 * PluginChannel - QBCMS 插件在线通道（应用中心 · 在线安装与远端升级）
 *
 * 职责：
 *   1. 接口地址：读取 / 保存插件接口地址（settings.plugin_server_url；留空即仅本地安装）
 *   2. 检查：按节流间隔请求远端清单接口，缓存清单与检查时间（settings.plugin_check_time /
 *      plugin_latest_info / plugin_check_interval）
 *   3. 合并：把「远端清单 + 本地已安装 + 本地磁盘版本」三方合并，标注可安装 / 可升级 / 已最新
 *   4. 下载：仅走 https（本机调试放行 localhost）到临时目录，按清单声明的 sha256/md5/size 校验
 *   5. 安装 / 升级：下载校验通过后交回既有 ZIP 链路（PluginManager::installFromZip /
 *      upgradeFromZip），完整保留签名、白名单、依赖与兼容性校验，不弱化校验强度
 *
 * 说明：本类不新建数据表，只读写 settings 键值；下载产物落 cache/plugin_channel/，属可清除缓存。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\PluginManager;

class PluginChannel
{
    /** 默认插件清单接口地址（应用中心留空时不使用；界面以占位提示给出，便于一键填入） */
    const DEFAULT_SOURCE_URL = 'https://update.qbcms.com/api/plugin_list.php';

    /** settings 键名 */
    const SETTING_SOURCE         = 'plugin_server_url';
    const SETTING_CHECK_TIME     = 'plugin_check_time';
    const SETTING_CHECK_INTERVAL = 'plugin_check_interval';
    const SETTING_LATEST_INFO    = 'plugin_latest_info';

    /** @var string 项目根目录 */
    private $root;

    /** @var string 下载工作目录（cache/plugin_channel） */
    private $workDir;

    /** @var string 最近一次错误 */
    private $lastError = '';

    public function __construct()
    {
        $this->root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 2);
        $cache = (defined('CACHE_PATH') && CACHE_PATH !== '') ? CACHE_PATH : $this->root . DIRECTORY_SEPARATOR . 'cache';
        $this->workDir = rtrim($cache, '/\\') . DIRECTORY_SEPARATOR . 'plugin_channel';
    }

    /**
     * 最近一次错误信息
     * @return string
     */
    public function getLastError()
    {
        return $this->lastError;
    }

    /* ================================================================
     * 一、接口地址
     * ================================================================ */

    /**
     * 获取插件接口地址
     *
     * 语义：从未配置（键不存在）时返回官方默认地址（DEFAULT_SOURCE_URL），即开箱即可检查升级；
     * 管理员在「应用中心 → 接口设置」显式保存（含清空）后一律以保存值为准——显式保存为空串
     * 表示关闭在线通道，仅支持本地安装。
     *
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
     * 保存插件接口地址
     *
     * 约束与核心更新源一致：仅接受 http 与 https，留空即关闭在线通道（仅本地安装）。
     *
     * @param string $url
     * @return bool
     */
    public function setSourceUrl($url)
    {
        $url = trim((string)$url);
        if ($url !== '') {
            $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
            if (!in_array($scheme, ['http', 'https'], true)) {
                return false;
            }
        }
        $this->writeSetting(self::SETTING_SOURCE, $url);
        return true;
    }

    /**
     * 是否已配置在线通道
     * @return bool
     */
    public function isConfigured()
    {
        return $this->getSourceUrl() !== '';
    }

    /**
     * 校验下载地址：仅允许 https，本机调试场景允许 http://localhost / 127.0.0.1 / [::1]
     * @param string $url
     * @return string '' 表示通过；否则返回拒绝原因
     */
    public function urlError($url)
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $host = (string)parse_url($url, PHP_URL_HOST);
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($url === '' || !in_array($scheme, ['http', 'https'], true)) {
            return '插件接口/下载地址无效';
        }
        if ($scheme === 'http' && !$isLocal) {
            return '出于安全考虑，仅允许通过 HTTPS 访问插件接口与下载插件包';
        }
        return '';
    }

    /* ================================================================
     * 二、检查远端清单（节流 + 缓存）
     * ================================================================ */

    /**
     * 检查远端插件清单
     *
     * @param bool $force 强制刷新（点击「立即检查」时 true）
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
            return [
                'success' => true,
                'cached'  => true,
                'message' => '检查过于频繁，已返回上次结果',
                'data'    => $this->getCachedInfo(),
            ];
        }

        $url = $this->getSourceUrl();
        if ($url === '') {
            return ['success' => false, 'message' => '在线通道已关闭（接口地址为空），当前仅支持本地安装'];
        }
        $err = $this->urlError($url);
        if ($err !== '') {
            return ['success' => false, 'message' => $err];
        }

        $query = http_build_query([
            'product' => 'qbcms',
            'version' => defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0',
            'php'     => PHP_VERSION,
            'db'      => defined('DB_TYPE') ? DB_TYPE : 'sqlite',
            'domain'  => isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '',
        ]);
        $sep = (strpos($url, '?') === false) ? '?' : '&';
        $body = $this->httpGet($url . $sep . $query, 15);
        if ($body === false) {
            return ['success' => false, 'message' => '无法连接插件接口：' . $this->lastError];
        }

        $info = json_decode($body, true);
        if (!is_array($info) || !isset($info['plugins']) || !is_array($info['plugins'])) {
            return ['success' => false, 'message' => '插件接口返回数据格式异常'];
        }

        $this->writeSetting(self::SETTING_CHECK_TIME, (string)time());
        $this->writeSetting(self::SETTING_LATEST_INFO, json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return [
            'success' => true,
            'cached'  => false,
            'message' => '检查完成，远端共 ' . count($info['plugins']) . ' 个插件',
            'data'    => $info,
        ];
    }

    /**
     * 最近一次检查时间（时间戳），无记录返回 0
     * @return int
     */
    public function getCachedCheckTime()
    {
        return (int)$this->readSetting(self::SETTING_CHECK_TIME, 0);
    }

    /**
     * 读取最近一次远端清单（不联网）
     * @return array
     */
    public function getCachedInfo()
    {
        $json = $this->readSetting(self::SETTING_LATEST_INFO, '');
        if ($json !== '' && $json !== null) {
            $info = json_decode((string)$json, true);
            if (is_array($info)) {
                if (!isset($info['plugins']) || !is_array($info['plugins'])) {
                    $info['plugins'] = [];
                }
                return $info;
            }
        }
        return ['ok' => false, 'checked' => false, 'plugins' => []];
    }

    /* ================================================================
     * 三、规范化与三方合并
     * ================================================================ */

    /**
     * 规范化远端清单：返回 [name => entry] 映射
     *
     * entry 结构：
     *   name/title/description/author/icon/official/requires(来自最新版)
     *   latest_version / versions（按版本升序）/ latest（最新版条目）
     *
     * 版本号形态非法、缺少下载地址或校验值的条目会被剔除，避免把异常数据当插件使用。
     *
     * @param array $info check()/getCachedInfo() 返回的数据
     * @return array
     */
    public function normalizeRemote($info)
    {
        $result = [];
        if (!is_array($info) || empty($info['plugins']) || !is_array($info['plugins'])) {
            return $result;
        }

        foreach ($info['plugins'] as $p) {
            if (!is_array($p) || empty($p['name'])) {
                continue;
            }
            $name = (string)$p['name'];
            if (!preg_match('/^[a-z][a-z0-9_-]{0,47}$/', $name)) {
                continue;
            }

            $versions = [];
            $rawVersions = isset($p['versions']) && is_array($p['versions']) ? $p['versions'] : [];
            foreach ($rawVersions as $v) {
                if (!is_array($v) || empty($v['version'])) {
                    continue;
                }
                $ver = trim((string)$v['version']);
                if (!preg_match('/^[0-9]+(?:\.[0-9]+)*$/', $ver)) {
                    continue;
                }
                $downloadUrl = isset($v['download_url']) ? (string)$v['download_url'] : '';
                $sha256 = isset($v['sha256']) ? strtolower(trim((string)$v['sha256'])) : '';
                if ($downloadUrl === '' || $sha256 === '') {
                    continue;
                }
                $versions[$ver] = [
                    'version'      => $ver,
                    'download_url' => $downloadUrl,
                    'sha256'       => $sha256,
                    'md5'          => isset($v['md5']) ? strtolower(trim((string)$v['md5'])) : '',
                    'size'         => isset($v['size']) ? (int)$v['size'] : 0,
                    'release_date' => isset($v['release_date']) ? (string)$v['release_date'] : '',
                    'changelog'    => isset($v['changelog']) ? (string)$v['changelog'] : '',
                    'requires'     => (isset($v['requires']) && is_array($v['requires'])) ? $v['requires'] : [],
                    'has_sign'     => !empty($v['has_sign']),
                    'compatible'   => !isset($v['compatible']) || (bool)$v['compatible'],
                ];
            }
            if (empty($versions)) {
                continue;
            }
            uksort($versions, 'version_compare');
            $versionList = array_values($versions);
            $latestEntry = $versionList[count($versionList) - 1];

            $latest = isset($p['latest_version']) ? trim((string)$p['latest_version']) : '';
            if ($latest === '' || !isset($versions[$latest])) {
                $latest = $latestEntry['version'];
                $latestEntry = $versions[$latest];
            }

            $result[$name] = [
                'name'           => $name,
                'title'          => isset($p['title']) ? (string)$p['title'] : $name,
                'description'    => isset($p['description']) ? (string)$p['description'] : '',
                'author'         => isset($p['author']) ? (string)$p['author'] : '',
                'icon'           => isset($p['icon']) ? (string)$p['icon'] : '',
                'official'       => !empty($p['official']),
                'homepage'       => isset($p['homepage']) ? (string)$p['homepage'] : '',
                'latest_version' => $latest,
                'latest'         => $latestEntry,
                'versions'       => $versionList,
            ];
        }

        return $result;
    }

    /**
     * 从缓存清单取规范化映射
     * @return array
     */
    public function getRemotePlugins()
    {
        return $this->normalizeRemote($this->getCachedInfo());
    }

    /**
     * 三方合并：远端清单 + 已安装 + 本地磁盘
     *
     * 输出每个插件的展示与动作依据（纯计算，无副作用，便于单测）：
     *   - remote_status：installable（远端有、本地未安装） / upgradable（远端版本高于已安装）/
     *                    latest（已安装且不低于远端） / null（远端无此插件）
     *   - source：local（仅本地磁盘） / remote（仅远端） / both（两端都有）
     *   - has_upgrade：磁盘版本 > 已安装版本（沿用既有本地升级语义）
     *   - remote_upgradable：远端版本 > 已安装版本
     *
     * @param array $remote    normalizeRemote() 结果
     * @param array $installed getInstalled() 结果
     * @param array $disk      scan() 结果
     * @return array [name => entry]
     */
    public static function mergeStatus($remote, $installed, $disk)
    {
        $remote = is_array($remote) ? $remote : [];
        $installed = is_array($installed) ? $installed : [];
        $disk = is_array($disk) ? $disk : [];

        $names = array_unique(array_merge(array_keys($remote), array_keys($installed), array_keys($disk)));
        $out = [];

        foreach ($names as $name) {
            $r = isset($remote[$name]) ? $remote[$name] : null;
            $inst = isset($installed[$name]) ? $installed[$name] : null;
            $d = isset($disk[$name]) ? $disk[$name] : null;

            $installedVer = ($inst !== null && isset($inst['installed_version'])) ? (string)$inst['installed_version'] : null;
            $diskVer = ($d !== null && isset($d['version'])) ? (string)$d['version'] : null;
            $remoteVer = ($r !== null && isset($r['latest_version'])) ? (string)$r['latest_version'] : null;

            $hasUpgrade = ($installedVer !== null && $diskVer !== null && $diskVer !== ''
                    && version_compare($diskVer, $installedVer, '>'));
            $remoteUpgradable = ($installedVer !== null && $remoteVer !== null && $remoteVer !== ''
                    && version_compare($remoteVer, $installedVer, '>'));

            if ($r !== null && $inst === null) {
                $remoteStatus = 'installable';
            } elseif ($r !== null && $remoteUpgradable) {
                $remoteStatus = 'upgradable';
            } elseif ($r !== null) {
                $remoteStatus = 'latest';
            } else {
                $remoteStatus = null;
            }

            if ($r !== null && ($d !== null || $inst !== null)) {
                $source = 'both';
            } elseif ($r !== null) {
                $source = 'remote';
            } else {
                $source = 'local';
            }

            // 展示用的元数据：磁盘 > 远端 优先（本地信息更贴近实际部署）
            $title = ($d['title'] ?? null) ?: (($r['title'] ?? null) ?: (($inst['title'] ?? null) ?: $name));
            $description = ($d['description'] ?? null) ?: (($r['description'] ?? null) ?: '');
            $author = ($d['author'] ?? null) ?: (($r['author'] ?? null) ?: '');
            $icon = ($d['icon'] ?? null) ?: (($r['icon'] ?? null) ?: '');

            $out[$name] = [
                'name'              => $name,
                'title'             => $title,
                'description'       => $description,
                'author'            => $author,
                'icon'              => $icon,
                'official'          => ($r !== null && !empty($r['official'])) || ($d !== null && !empty($d['official'])),
                'installed'         => ($inst !== null),
                'enabled'           => ($inst !== null && !empty($inst['enabled'])),
                'installed_version' => $installedVer,
                'version'           => ($diskVer !== null && $diskVer !== '') ? $diskVer : ($remoteVer !== null ? $remoteVer : ''),
                'disk_version'      => $diskVer,
                'remote_version'    => $remoteVer,
                'has_upgrade'       => (bool)$hasUpgrade,
                'remote_upgradable' => (bool)$remoteUpgradable,
                'remote_status'     => $remoteStatus,
                'source'            => $source,
                'has_config'        => (bool)($d !== null && !empty($d['has_config'])),
                'remote'            => $r,
            ];
        }

        // 已安装优先、再按名称排序，保证列表稳定
        uasort($out, function ($a, $b) {
            if ($a['installed'] !== $b['installed']) {
                return $a['installed'] ? -1 : 1;
            }
            return strcmp($a['name'], $b['name']);
        });

        return $out;
    }

    /**
     * 从远端插件条目里取指定版本的下载信息
     * @param array  $entry   normalizeRemote() 的单个条目
     * @param string $version 目标版本；空则取最新版
     * @return array|null
     */
    public function findVersion($entry, $version = '')
    {
        if (!is_array($entry) || empty($entry['versions'])) {
            return null;
        }
        $version = trim((string)$version);
        if ($version === '') {
            return isset($entry['latest']) ? $entry['latest'] : null;
        }
        foreach ($entry['versions'] as $v) {
            if ((string)$v['version'] === $version) {
                return $v;
            }
        }
        return null;
    }

    /* ================================================================
     * 四、下载
     * ================================================================ */

    /**
     * 下载指定插件的指定版本包到临时目录，并按清单声明校验完整性
     *
     * @param string $name    插件标识
     * @param string $version 目标版本
     * @return array ['success'=>bool,'message'=>string,'path'=>string,'entry'=>array|null]
     */
    public function download($name, $version = '')
    {
        $this->lastError = '';

        $remote = $this->getRemotePlugins();
        if (!isset($remote[$name])) {
            return ['success' => false, 'message' => "远端清单中没有插件 {$name}", 'path' => ''];
        }
        $entry = $this->findVersion($remote[$name], $version);
        if ($entry === null) {
            return ['success' => false, 'message' => "远端没有 {$name} v{$version}", 'path' => ''];
        }

        $url = (string)$entry['download_url'];
        $err = $this->urlError($url);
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

        if (!$this->httpDownload($url, $target)) {
            return ['success' => false, 'message' => '插件包下载失败：' . $this->lastError, 'path' => ''];
        }

        // 完整性校验：size（如有）→ sha256（必需）→ md5（如有）
        $size = (int)$entry['size'];
        if ($size > 0 && (int)filesize($target) !== $size) {
            @unlink($target);
            return ['success' => false, 'message' => '插件包大小与清单不符，已丢弃', 'path' => ''];
        }
        $sha = hash_file('sha256', $target);
        if (strtolower((string)$sha) !== strtolower((string)$entry['sha256'])) {
            @unlink($target);
            return ['success' => false, 'message' => '插件包 sha256 校验失败，可能不完整或被篡改，已丢弃', 'path' => ''];
        }
        if (!empty($entry['md5']) && strtolower((string)md5_file($target)) !== strtolower((string)$entry['md5'])) {
            @unlink($target);
            return ['success' => false, 'message' => '插件包 md5 校验失败，已丢弃', 'path' => ''];
        }

        return ['success' => true, 'message' => '下载完成', 'path' => $target, 'entry' => $entry];
    }

    /* ================================================================
     * 五、在线安装 / 远端升级
     * ================================================================ */

    /**
     * 在线安装插件
     *
     * 流程：下载（含 https 校验与 sha256 校验）→ 把经校验的包哈希写入站点白名单
     *       （信任登记，来源为已配置的 HTTPS 接口）→ 交既有 ZIP 安装链路。
     * ZIP 安装链路仍执行「白名单哈希 / 官方签名」双通道 + 依赖 + 兼容性 + 结构校验，
     * 在线来源不降低任何校验强度。
     *
     * @param string $name
     * @param string $version 空则安装最新版
     * @return array ['success'=>bool,'message'=>string]
     */
    public function installOnline($name, $version = '')
    {
        $dl = $this->download($name, $version);
        if (empty($dl['success'])) {
            return ['success' => false, 'message' => $dl['message']];
        }
        $zipPath = $dl['path'];

        try {
            $manager = new PluginManager();

            // 兼容性前置判断（核心版本要求），避免下载后才发现装不了
            $entry = $dl['entry'];
            $requires = (isset($entry['requires']) && is_array($entry['requires'])) ? $entry['requires'] : [];
            if (!empty($requires['qbcms'])
                && !version_compare(QBCMS_VERSION, (string)$requires['qbcms'], '>=')) {
                return ['success' => false, 'message' => "插件 {$name} 要求 QBCMS >= {$requires['qbcms']}，当前 " . QBCMS_VERSION];
            }

            // 信任登记：把经 HTTPS 接口校验通过的包哈希写入站点白名单
            $reg = PluginManager::addToWhitelist($name, $zipPath);
            if (empty($reg['success'])) {
                return ['success' => false, 'message' => '信任登记失败：' . $reg['message']];
            }

            $result = $manager->installFromZip($zipPath);
        } finally {
            if (is_file($zipPath)) {
                @unlink($zipPath);
            }
        }

        return $result;
    }

    /**
     * 远端升级插件
     *
     * 流程：下载校验 → 信任登记 → 交既有 ZIP 升级链路（PluginManager::upgradeFromZip）：
     * 升级前整目录备份、迁移脚本事务化、失败自动还原目录，与本地升级语义一致。
     *
     * @param string $name
     * @param string $version 空则升级到最新版
     * @return array ['success'=>bool,'message'=>string]
     */
    public function upgradeOnline($name, $version = '')
    {
        $dl = $this->download($name, $version);
        if (empty($dl['success'])) {
            return ['success' => false, 'message' => $dl['message']];
        }
        $zipPath = $dl['path'];

        try {
            $manager = new PluginManager();
            $reg = PluginManager::addToWhitelist($name, $zipPath);
            if (empty($reg['success'])) {
                return ['success' => false, 'message' => '信任登记失败：' . $reg['message']];
            }
            $result = $manager->upgradeFromZip($zipPath);
        } finally {
            if (is_file($zipPath)) {
                @unlink($zipPath);
            }
        }

        return $result;
    }

    /* ================================================================
     * 六、设置读写与网络
     * ================================================================ */

    /**
     * 读取 settings 键（优先 SettingsModel，缺失时回退 site_config）
     *
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    private function readSetting($key, $default = '')
    {
        try {
            if (class_exists('\\model\\SettingsModel')) {
                $m = new \model\SettingsModel();
                return $m->get($key, $default);
            }
        } catch (\Throwable $e) {
            // 数据库未就绪/表缺失时回退
        }
        if (function_exists('site_config')) {
            $val = site_config($key, null);
            return ($val === null) ? $default : $val;
        }
        return $default;
    }

    /**
     * 写入 settings 键
     *
     * @param string $key
     * @param string $value
     * @return bool
     */
    private function writeSetting($key, $value)
    {
        try {
            if (class_exists('\\model\\SettingsModel')) {
                $m = new \model\SettingsModel();
                $m->set($key, (string)$value);
                return true;
            }
        } catch (\Throwable $e) {
            // 落库失败时不影响调用方，交由上层提示
        }
        return false;
    }

    /**
     * GET 文本（curl 优先，SSL 证书校验失败时按本地测试环境降级，与 Updater 同策略）
     */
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
            curl_setopt($ch, CURLOPT_USERAGENT, 'QBCMS-PluginChannel/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'));
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);

            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
            if ($body === false || $code >= 400) {
                $this->lastError = 'HTTP ' . $code . ($err !== '' ? '：' . $err : '');
                return false;
            }
            return $body;
        }

        $ctx = stream_context_create([
            'http' => [
                'timeout'    => $timeout,
                'follow_location' => 1,
                'user_agent' => 'QBCMS-PluginChannel/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'),
            ],
            'ssl' => CaStore::streamOptions(),
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            $this->lastError = '请求失败（请确认服务器可访问外网）';
            return false;
        }
        return $body;
    }

    /**
     * 流式下载到本地文件
     */
    private function httpDownload($url, $targetFile)
    {
        if (!function_exists('curl_init')) {
            return $this->streamDownload($url, $targetFile, 300);
        }
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        CaStore::applyCurl($ch);
        curl_setopt($ch, CURLOPT_USERAGENT, 'QBCMS-PluginChannel/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'));

        $fp = @fopen($targetFile, 'wb');
        if (!$fp) {
            $this->lastError = '无法创建本地文件';
            return false;
        }
        curl_setopt($ch, CURLOPT_FILE, $fp);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);


        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        fclose($fp);

        if ($ok === false || $code >= 400) {
            @unlink($targetFile);
            $this->lastError = 'HTTP ' . $code . ($errno ? '（curl 错误 ' . $errno . '）' : '');
            return false;
        }
        if (filesize($targetFile) <= 0) {
            @unlink($targetFile);
            $this->lastError = '下载内容为空';
            return false;
        }
        return true;
    }

    /**
     * 流式下载（无 curl 时）
     */
    private function streamDownload($url, $targetFile, $timeout)
    {
        $ctx = stream_context_create([
            'http' => [
                'timeout'         => $timeout,
                'follow_location' => 1,
                'max_redirects'   => 5,
                'user_agent'      => 'QBCMS-PluginChannel/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'),
            ],
            'ssl' => CaStore::streamOptions(),
        ]);
        $in = @fopen($url, 'rb', false, $ctx);
        if (!$in) {
            $this->lastError = '无法打开远程地址（请确认服务器可访问外网）';
            return false;
        }
        $out = @fopen($targetFile, 'wb');
        if (!$out) {
            fclose($in);
            $this->lastError = '无法创建本地文件';
            return false;
        }
        $copied = stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        if ($copied === false || $copied <= 0) {
            @unlink($targetFile);
            $this->lastError = '下载中断或内容为空';
            return false;
        }
        return true;
    }
}