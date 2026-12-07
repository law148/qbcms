<?php
namespace qbcms\Core;

use qbcms\Core\Database;

/**
 * 系统更新核心类
 *
 * 职责：
 * 1. 更新检测：远程检查是否有新版本，支持降频缓存（settings 表 update_check_time / update_latest_info）
 * 2. 在线升级：前置检查 → 数据库+文件备份 → 下载并校验 MD5 → 解压校验 manifest.json
 *    → 文件覆盖（exclude 保护 config.php/uploads/data/static/cache/install）→ 执行增量 SQL
 *    → 清缓存 → 更新 config.php 中 QBCMS_VERSION → 失败自动回滚
 * 3. 升级日志：写入 qbcms_updates 表
 *
 * 兼容 PHP 7.0+，不依赖命令行工具；解压依赖 ZipArchive 扩展（缺失时自动升级禁用并提示）。
 */
class Updater
{
    /** 默认更新检查接口地址 */
    const DEFAULT_CHECK_URL = 'https://update.qbcms.com/api/check';

    /** 项目根目录 */
    private $root;
    /** 更新工作根目录 cache/updater */
    private $workRoot;
    /** 当前任务目录（下载/解压） */
    private $taskDir = '';
    /** 本次升级备份目录 data/backup/upgrade_<时间戳> */
    private $backupDir = '';
    /** 升级锁文件 */
    private $lockFile;
    /** 最近一次错误信息 */
    private $lastError = '';
/** 本次升级新增的文件（原目标不存在，回滚时需移除） */
    private $addedFiles = [];

    /** 站点实际后台目录名（取自 config.php 的 ADMIN_DIR；空串表示无法确定） */
    private $adminDir = 'admin';

    /** 本次升级的非致命提示（随升级结果返回给界面） */
    private $warnings = [];

/** 默认禁止覆盖的路径（相对项目根，目录带尾斜杠） */
    private $defaultExclude = [
        'config.php',
        'uploads/',
        'data/',
        'cache/',
        'static/',
        'install/',
        'composer.phar',
        '.git/',
    ];

    /**
     * 受保护清单中的例外（相对项目根，目录带尾斜杠）
     *
     * 这些路径虽位于受保护前缀之下，但属引擎自带、随发布包分发、必须允许升级覆盖/删除的资源，
     * 与发布构建规则（release.py 的 unprotected_prefix）保持一致。
     * static/member/ 为会员中心模板（MEMBER_TEMPLATE_PATH），由引擎维护，不属于主题或静态化产物。
     * static/detail/ 为详情页公共资源（默认主题的文章 / 模型详情页引用），同为引擎自带资源。
     */
    private $defaultUnprotect = [
        'static/member/',
        'static/detail/',
    ];

    public function __construct() {
        $this->root = dirname(__DIR__, 2);
        $root = (defined('CACHE_PATH') && CACHE_PATH !== '') ? CACHE_PATH : $this->root . DIRECTORY_SEPARATOR . 'cache';
        $this->workRoot = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'updater';
        $this->lockFile = $this->workRoot . DIRECTORY_SEPARATOR . 'upgrade.lock';
        $this->adminDir = $this->resolveAdminDir();
    }

    /**
     * 解析站点实际后台目录名
     *
     * 更新包清单里的后台路径固定写作 admin/...，而站点后台目录可由 config.php 的 ADMIN_DIR
     * 改名（如 rdgl、manage）。若不做映射，升级会把新文件写进一个凭空新建的 admin/ 目录，
     * 而站点实际后台仍是旧代码。这里给出权威目录名，供 mapRel() 映射使用。
     *
     * @return string 规范化后的单层目录名；无法确定时返回空串（映射阶段将显式中止升级）
     */
    private function resolveAdminDir() {
        $dir = '';
        if (defined('ADMIN_DIR') && ADMIN_DIR !== null && ADMIN_DIR !== '') {
            $dir = (string)ADMIN_DIR;
        } elseif (is_dir($this->root . DIRECTORY_SEPARATOR . 'admin')) {
            $dir = 'admin';
        }
        $dir = trim(str_replace('\\', '/', $dir), "/ \t\n\r\0\x0B");
        // 只接受单层目录名：不含路径分隔符、不含 .. 逃逸、不是盘符
        if ($dir === '' || strpos($dir, '..') !== false || strpos($dir, '/') !== false || preg_match('/^[A-Za-z]:$/', $dir)) {
            return '';
        }
        return $dir;
    }

    /**
     * 站点实际后台目录名（空串表示无法确定）
     */
    public function getAdminDir() {
        return $this->adminDir;
    }

    /**
     * 把更新包内的相对路径映射为站点实际目标路径
     *
     * 更新包清单里的后台路径固定写作 admin/...，而站点后台目录可由 config.php 的 ADMIN_DIR
     * 改名（rdgl、manage 等）。映射只替换首层目录名，其余保持不变：
     * 包内路径（pkgRel）始终用于读取解压产物，目标路径（destRel）用于备份与写入。
     *
     * 无法确定后台目录名、或 ADMIN_DIR 指向的目录实际不存在时，一旦清单涉及 admin/ 下的
     * 文件就显式中止，绝不静默写出一个凭空新建的 admin/ 目录。
     *
     * @param string $pkgRel 包内相对路径（已规范化）
     * @return string 站点内目标相对路径
     */
    private function mapRel($pkgRel) {
        if (strpos($pkgRel, 'admin/') !== 0) {
            return $pkgRel;
        }
        if ($this->adminDir === '') {
            throw new \RuntimeException(
                '无法确定站点后台目录名（config.php 中 ADMIN_DIR 缺失或非法），'
                . '更新包需要修改 admin/ 下的文件，已中止升级；请先修正 config.php 的 ADMIN_DIR 后重试'
            );
        }
        if ($this->adminDir !== 'admin' && !is_dir($this->root . DIRECTORY_SEPARATOR . $this->adminDir)) {
            throw new \RuntimeException(
                '站点后台目录 ' . $this->adminDir . '/ 不存在（config.php 的 ADMIN_DIR 与实际目录不符），已中止升级'
            );
        }
        if ($this->adminDir !== 'admin') {
            $note = '站点后台目录已改名为 ' . $this->adminDir . '/，更新包中的 admin/ 路径已自动映射';
            if (!in_array($note, $this->warnings, true)) {
                $this->warnings[] = $note;
            }
        }
        return $this->adminDir . substr($pkgRel, strlen('admin'));
    }

    /**
     * 本次升级的非致命提示
     * @return array
     */
    public function getWarnings() {
        return $this->warnings;
    }

    /**
     * 追加一条非致命提示（自动去重）
     *
     * B1/B3 在升级收尾阶段产生的提示统一经此入口写入，避免同一句重复出现。
     *
     * @param string $message 提示文本
     */
    private function noteWarning($message) {
        $message = (string)$message;
        if ($message === '' || in_array($message, $this->warnings, true)) {
            return;
        }
        $this->warnings[] = $message;
    }

    /**
     * 规范化相对路径是否落在插件目录 app/plugins/ 之下（B3）
     *
     * 插件目录属站点自管：核心升级包不得借 delete 清单删除插件内容，
     * 其生命周期（安装/升级/停用/卸载）由 PluginManager 负责。
     */
    private function isPluginPath($rel) {
        return strpos((string)$rel, 'app/plugins/') === 0;
    }

    /**
     * 清单条目是否指向一个目录（B3）
     *
     * 核心升级只应处理清单里的单个文件：若目标相对路径在站点内已是一个存在的目录，
     * 则视为目录级条目，跳过而非尝试覆盖/删除（覆盖会失败，删除会留下幽灵目录）。
     */
    private function isDirectoryEntry($destRel) {
        if ($destRel === '') {
            return false;
        }
        return is_dir($this->root . DIRECTORY_SEPARATOR . $destRel);
    }

    /**
     * 获取最近一次错误信息
     */
    public function getLastError() {
        return $this->lastError;
    }

    /**
     * 是否正处于升级锁定状态
     * @return bool|string 锁定中返回提示文本，否则 false
     */
    public function isLocked() {
        if (!file_exists($this->lockFile)) {
            return false;
        }
        // 超过 30 分钟视为残留锁，允许清除重试
        if ((time() - (int)@filemtime($this->lockFile)) > 1800) {
            @unlink($this->lockFile);
            return false;
        }
        return '已有升级任务正在进行，请等待完成或 30 分钟后重试';
    }

    /* ================================================================
     * 一、更新检测
     * ================================================================ */

    /**
     * 获取更新检查接口地址（settings.update_server_url 可自定义）
     */
    public function getCheckUrl() {
        $url = (string)site_config('update_server_url', '');
        return ($url === '') ? self::DEFAULT_CHECK_URL : $url;
    }

    /**
     * 设置更新检查接口地址
     */
    public function setCheckUrl($url) {
        $url = trim((string)$url);
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if ($url !== '' && !in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        $this->saveSetting('update_server_url', $url);
        return true;
    }

    /**
     * 检查更新
     * @param bool $force 强制刷新（手工点击“立即检查”时 true）
     * @return array ['success'=>bool, 'cached'=>bool, 'message'=>string, 'data'=>array]
     */
public function check($force = false, $versionOverride = null) {
        $this->lastError = '';

        // 显式指定版本号（升级后校准）时跳过节流，直接联网核对
        if ($versionOverride !== null && $versionOverride !== '') {
            $force = true;
        }

        // 降频控制：默认 24 小时一次，可配置 update_check_interval
        $interval = (int)site_config('update_check_interval', '86400');
        if ($interval <= 0) {
            $interval = 86400;
        }
        $last = (int)$this->getSetting('update_check_time', 0);
        if (!$force && $last > 0 && (time() - $last) < $interval) {
            return [
                'success' => true,
                'cached'  => true,
                'message' => '检测过于频繁，已返回上次结果',
                'data'    => $this->getCachedInfo(),
            ];
        }

        $url = $this->getCheckUrl();
        if ($url === '') {
            return ['success' => false, 'message' => '未配置更新服务器地址'];
        }

        // 版本号以显式覆盖值为准：升级刚写完 config.php 时进程内 QBCMS_VERSION 仍是旧值，
        // 若直接用常量核对会得到基于旧版本的结论，导致页面/侧栏残留过期的“可升级”提示
        $clientVersion = ($versionOverride !== null && $versionOverride !== '')
            ? (string)$versionOverride
            : (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0');

        // 组装请求参数（生产隐私：不发送管理员信息，仅版本与运行环境）
        $query = http_build_query([
            'product' => 'qbcms',
            'version' => $clientVersion,
            'php'     => PHP_VERSION,
            'db'      => defined('DB_TYPE') ? DB_TYPE : 'sqlite',
            'domain'  => isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '',
        ]);
        $sep = (strpos($url, '?') === false) ? '?' : '&';
        $data = $this->httpGet($url . $sep . $query, 15);

        if ($data === false) {
            return ['success' => false, 'message' => '无法连接更新服务器：' . $this->lastError];
        }

        $info = json_decode($data, true);
        if (!is_array($info) || !isset($info['has_update'])) {
            return ['success' => false, 'message' => '更新服务器返回数据格式异常'];
        }

        // 落缓存（即使失败也记录检测时间，避免每次登录都拉外网）
        $this->saveSetting('update_check_time', (string)time());
        $this->saveSetting('update_latest_info', json_encode($info, JSON_UNESCAPED_UNICODE));
        $this->saveSetting('update_last_check_result', isset($info['has_update']) ? (string)(int)$info['has_update'] : '0');

        return [
            'success' => true,
            'cached'  => false,
            'message' => '检查完成',
            'data'    => $info,
        ];
    }

    /**
     * 最近一次检查时间（时间戳），无记录返回 0
     */
    public function getCachedCheckTime() {
        return (int)$this->getSetting('update_check_time', 0);
    }

    /**
     * 读取最近一次检测结果（不联网）
     * @return array
     */
    public function getCachedInfo() {
        $json = $this->getSetting('update_latest_info', '');
        if ($json !== '') {
            $info = json_decode($json, true);
            if (is_array($info)) {
                return $info;
            }
        }
return [
            'has_update' => false,
            'checked'    => false,
            'latest_version' => '0.0.0',
            'changelog'  => '',
        ];
    }

    /**
     * 升级成功后即时校准“可用升级”状态
     *
     * 升级完成时可能存在两类过期状态，导致更新页的升级卡片与侧栏“新版本可用”角标
     * 在升级成功后依然显示，必须再点一次“立即检查更新”才消失：
     *   1) 检测缓存仍是升级前的结论（has_update=1、latest_version=旧版本）；
     *   2) 进程内 QBCMS_VERSION 常量仍是升级前的旧值。
     *
     * 因此这里先按刚写入的新版本号在本地落地一份结论（即使无法联网也能立即正确），
     * 再按该版本号强制联网复核一次（成功则覆盖为服务端真实结论，失败则保留本地校准）。
     *
     * @param string $newVersion 升级完成后的目标版本号
     * @return array ['calibrated'=>bool, 'has_update'=>bool, 'latest_version'=>string, 'online'=>bool]
     */
    public function refreshAfterUpgrade($newVersion) {
        $newVersion = trim((string)$newVersion);
        if ($newVersion === '') {
            return ['calibrated' => false, 'has_update' => false, 'latest_version' => '', 'online' => false];
        }

        // 1) 本地校准：最新版本至少是当前版本，并据此重算“是否仍有更新”
        $prev = $this->getCachedInfo();
        $prevLatest = isset($prev['latest_version']) ? (string)$prev['latest_version'] : '';
        $latest = ($prevLatest !== '' && version_compare($prevLatest, $newVersion, '>='))
            ? $prevLatest
            : $newVersion;
        $hasUpdate = version_compare($latest, $newVersion, '>') === true;
        $info = [
            'has_update'     => (bool)$hasUpdate,
            'checked'        => true,
            'latest_version' => $latest,
            'changelog'      => $hasUpdate && isset($prev['changelog']) ? $prev['changelog'] : '',
            'download_url'   => $hasUpdate && isset($prev['download_url']) ? $prev['download_url'] : '',
            'package_md5'    => $hasUpdate && isset($prev['package_md5']) ? $prev['package_md5'] : '',
        ];
        $this->saveSetting('update_latest_info', json_encode($info, JSON_UNESCAPED_UNICODE));
        $this->saveSetting('update_last_check_result', $hasUpdate ? '1' : '0');

        // 2) 联网复核：以新版本号为核对基准（进程内 QBCMS_VERSION 仍是旧值），
        //    成功则覆盖为服务端真实结论；失败保留上面的本地校准结果
        $result = $this->check(true, $newVersion);
        $online = !empty($result['success']) && empty($result['cached']);
        if ($online && isset($result['data']) && is_array($result['data'])) {
            $info = array_merge($info, $result['data']);
        }

        return [
            'calibrated'     => true,
            'has_update'     => !empty($info['has_update']),
            'latest_version' => isset($info['latest_version']) ? (string)$info['latest_version'] : $newVersion,
            'online'         => $online,
        ];
    }

    /* ================================================================
     * 一（附）、版本序列与升级路径（逐级升级 / 直接升最新版 双入口）
     * ================================================================ */

    /**
     * 从检测结果中取出服务端版本序列（不联网）
     *
     * 服务端 config.json 的 versions 数组每项形如：
     *   {version, package_file, package_md5, release_date, min_version, db}
     * check.php 会在响应里为每项补上 download_url（与单版本响应同源构造）。
     * 老旧服务端 / 旧缓存没有该字段时返回空数组，调用方回退到单版本行为。
     *
     * @param array|null $info 检测结果；为 null 时读本地缓存
     * @return array 规范化后的序列（按版本号升序；字段不完整或版本号形态非法的项被忽略）
     */
    public function getVersionSequence($info = null) {
        if ($info === null) {
            $info = $this->getCachedInfo();
        }
        if (!is_array($info) || empty($info['versions']) || !is_array($info['versions'])) {
            return [];
        }
        $list = [];
        foreach ($info['versions'] as $item) {
            if (!is_array($item) || empty($item['version'])) {
                continue;
            }
            $ver = trim((string)$item['version']);
            // 版本号形态强校验：只接受数字与点，避免把服务端的异常串当版本号使用
            if ($ver === '' || !preg_match('/^[0-9]+(?:\.[0-9]+)*$/', $ver)) {
                continue;
            }
            $list[$ver] = [
                'version'      => $ver,
                'package_file' => isset($item['package_file']) ? (string)$item['package_file'] : '',
                'package_md5'  => isset($item['package_md5']) ? strtolower(trim((string)$item['package_md5'])) : '',
                'download_url' => isset($item['download_url']) ? (string)$item['download_url'] : '',
                'release_date' => isset($item['release_date']) ? (string)$item['release_date'] : '',
                'min_version'  => isset($item['min_version']) ? trim((string)$item['min_version']) : '',
                'db'           => array_key_exists('db', $item) ? $item['db'] : null,
            ];
        }
        if (empty($list)) {
            return [];
        }
        uksort($list, 'version_compare');
        return array_values($list);
    }

    /**
     * 计算从 $from 升到 $to 的逐步升级路径
     *
     * 规则（全部取自服务端序列，不虚构任何版本号）：
     *   - 只取序列中 version > $from 且 <= $to 的项，按版本升序；
     *   - 链路必须连续：每一步的 min_version 必须 <= 上一步版本（首步则 <= $from），
     *     不满足即视为该步不可达，路径在此截断（宁可少给，不给不可达的步骤）；
     *   - 每一项必须同时具备可下载地址与 md5，否则视为不可用并截断。
     *
     * @param string|null $from 起始版本；空则取当前 QBCMS_VERSION
     * @param string|null $to   目标版本；空则取序列最大版本
     * @return array 逐步路径；无需升级或不可达时返回空数组
     */
    public function computeUpgradePath($from = null, $to = null) {
        $from = ($from === null || $from === '')
            ? (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0')
            : (string)$from;
        $all = $this->getVersionSequence();
        if (empty($all)) {
            return [];
        }
        if ($to === null || $to === '') {
            $last = end($all);
            $to = $last['version'];
        }
        $to = (string)$to;

        $path = [];
        $prev = $from;
        foreach ($all as $step) {
            if (version_compare($step['version'], $from, '<=')) {
                continue;
            }
            if (version_compare($step['version'], $to, '>')) {
                break;
            }
            if ($step['min_version'] !== '' && version_compare($step['min_version'], $prev, '>')) {
                break; // 链路断裂：该步无法从上一版直接到达
            }
            if ($step['download_url'] === '' || $step['package_md5'] === '') {
                break; // 缺少可下载地址或校验值，整条路径到此为止
            }
            $path[] = $step;
            $prev = $step['version'];
        }
        return $path;
    }

    /**
     * 直接升级到最新版是否可行
     *
     * 直升 = 一次性应用最新的累积升级包，故只要求该包的最小前置版本 <= 当前版本；
     * 当前版本低于该下限时（例如跨越了非累积区间），只能走逐级升级。
     *
     * @param string|null $from 当前版本；空则取 QBCMS_VERSION
     * @return bool
     */
    public function canUpgradeDirect($from = null) {
        $from = ($from === null || $from === '')
            ? (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0')
            : (string)$from;
        $all = $this->getVersionSequence();
        if (empty($all)) {
            return false;
        }
        $last = end($all);
        if ($last['download_url'] === '' || $last['package_md5'] === '') {
            return false;
        }
        if ($last['min_version'] !== '' && version_compare($last['min_version'], $from, '>')) {
            return false;
        }
        return version_compare($last['version'], $from, '>');
    }

    /**
     * 按版本号从序列中取单步（供服务端侧核对客户端提交的目标版本）
     * @param string $version
     * @return array|null
     */
    public function getVersionStep($version) {
        $version = trim((string)$version);
        if ($version === '') {
            return null;
        }
        foreach ($this->getVersionSequence() as $step) {
            if ($step['version'] === $version) {
                return $step;
            }
        }
        return null;
    }

    /* ================================================================
     * 二、在线升级
     * ================================================================ */

    /**
     * 执行在线升级（安装前自动备份，失败自动回滚）
     *
* @param array $opts 升级选项：
     *   - version      目标版本号（必须与包内 manifest.version 一致）
     *   - download_url 更新包下载地址
     *   - package_md5  更新包 MD5
     * @return array ['success'=>bool, 'message'=>string, 'backup_dir'=>string,
     *                'rollback'=>string, 'warnings'=>array]
     */
    public function install(array $opts) {
        $this->lastError = '';
        $targetVersion = isset($opts['version']) ? (string)$opts['version'] : '';
        $downloadUrl   = isset($opts['download_url']) ? (string)$opts['download_url'] : '';
        $packageMd5    = isset($opts['package_md5']) ? strtolower(trim((string)$opts['package_md5'])) : '';

        // 长时间任务放宽执行时限
        if (function_exists('set_time_limit')) {
            @set_time_limit(600);
        }

        $this->log('install', 'running', '开始升级，目标版本 ' . $targetVersion, $targetVersion);

try {
            // 1. 锁与前置检查（原子锁：重复点击/并发升级时只有一个请求能进入）
            $this->acquireLock();
            // 进程异常终止（fatal）时兜底释放锁，避免升级锁残留导致后续升级被误判为“进行中”
            register_shutdown_function(function () {
                $this->releaseLock();
            });

            // 2. 创建任务与备份目录
            $ts = date('Ymd_His');
            $this->taskDir   = $this->workRoot . DIRECTORY_SEPARATOR . $ts;
            $this->backupDir = $this->root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'backup'
                             . DIRECTORY_SEPARATOR . 'upgrade_' . $ts;
            $this->mkdir($this->taskDir);
            $this->mkdir($this->backupDir);

            // 3. 更新包下载
            $zipFile = $this->taskDir . DIRECTORY_SEPARATOR . 'package.zip';
            $this->precheck($downloadUrl, $targetVersion, $packageMd5);
            if (!$this->httpDownload($downloadUrl, $zipFile)) {
                throw new \RuntimeException('更新包下载失败：' . $this->lastError);
            }
            if ($packageMd5 !== '' && strtolower(md5_file($zipFile)) !== $packageMd5) {
                throw new \RuntimeException('更新包 MD5 校验失败，包可能不完整或被篡改');
            }

            // 4. 解压并校验 manifest
            $extractDir = $this->taskDir . DIRECTORY_SEPARATOR . 'extract';
            $this->mkdir($extractDir);
            $this->unzip($zipFile, $extractDir);
$manifest = $this->parseManifest($extractDir);
            $this->validateManifest($manifest, $targetVersion);
            // 4.1 预校验清单路径：后台目录改名/失配在此显式中止，早于数据库备份
            $this->precheckManifestPaths($manifest);

            // 5. 数据库备份（升级前必须成功，否则中止）
            $this->backupDatabase();

            // 6. 覆盖文件（先备份旧文件）
            $this->applyManifest($manifest, $extractDir);

// 7. 执行增量 SQL
            $this->runSqlScripts($manifest, $extractDir);

            // 7.1 数据迁移（幂等）：业务权限键补齐 + 旧插件登记清理（v1.6.0 起）
            $this->runDataMigrations($manifest['version']);

            // 8. 清缓存
            $cleared = $this->clearCaches();

// 9. 更新版本号
            $this->writeVersion($manifest['version']);

            // 9.2 归档本次升级的 SQL 脚本：成功后移入 data/backup/，失败则保留在原任务目录
            $this->archiveSqlScripts($manifest, $extractDir);

            // 9.1 对齐插件（B1）：核心升级覆盖了插件资源后重扫并对齐权限，提示待升级插件
            $pluginSync = $this->syncPluginsAfterUpgrade($manifest['version']);
            $this->appendPluginSyncWarnings($pluginSync);

            // 10. 完成
            $this->cleanupOldTasks();
            $this->releaseLock();
            $this->log('install', 'success', '升级完成，已清除缓存 ' . $cleared . ' 个文件', $manifest['version']);

return [
                'success'    => true,
                'message'    => '升级成功：已更新至 v' . $manifest['version'] . '（清缓存 ' . $cleared . ' 个文件）',
                'backup_dir' => $this->backupDir,
                'rollback'   => '',
                'warnings'   => $this->warnings,
                'plugin_sync' => $pluginSync,
            ];
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->log('install', 'failed', '升级失败：' . $e->getMessage(), $targetVersion);
            $rollbackMsg = $this->rollback();
            $this->releaseLock();
            return [
                'success'    => false,
                'message'    => '升级失败：' . $e->getMessage(),
                'backup_dir' => $this->backupDir,
                'rollback'   => $rollbackMsg,
                'warnings'   => $this->warnings,
            ];
        }
    }

/**
     * 核心升级完成后对齐插件（B1）
     *
     * 升级包会整树覆盖 app/plugins/ 下的内置插件资源（文件级 replace，见 B3 规则），
     * 但插件表里记录的 installed_version 与 RBAC 权限节点不会自动随之更新。这里在升级
     * 收尾阶段交由 PluginManager::syncAfterCoreUpgrade() 重扫并对齐，并把「磁盘版本高于
     * 已装版本」的插件提示给界面，由用户在插件管理页逐一手动确认升级（含数据迁移）。
     *
     * 全程容错：插件管理组件缺失、实例化或同步异常都只记入 warnings，绝不影响升级结果。
     *
     * @param string $newVersion 升级后的核心版本号（用于日志与提示）
     * @return array|null 同步摘要；无法执行或异常时返回 null
     */
    public function syncPluginsAfterUpgrade($newVersion = '') {
        $managerFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Core' . DIRECTORY_SEPARATOR . 'PluginManager.php';

        // 类不存在时尝试按文件路径兜底加载（运行环境未注册自动加载器时）
        if (!class_exists('\\qbcms\\Core\\PluginManager') && is_file($managerFile)) {
            require_once $managerFile;
        }
        if (!class_exists('\\qbcms\\Core\\PluginManager')
            || !method_exists('\\qbcms\\Core\\PluginManager', 'syncAfterCoreUpgrade')) {
            return null;
        }

        try {
            $manager = new \qbcms\Core\PluginManager();
            $summary = $manager->syncAfterCoreUpgrade();
            $this->log('plugin_sync', 'success', '核心升级至 ' . (string)$newVersion . ' 后已重扫并对齐插件', (string)$newVersion);
            return $summary;
        } catch (\Throwable $e) {
            $this->noteWarning('插件对齐未执行：' . $e->getMessage());
            $this->log('plugin_sync', 'failed', '插件对齐失败：' . $e->getMessage(), (string)$newVersion);
            return null;
        }
    }

    /**
     * 把插件对齐摘要转成界面可读提示（B1）
     *
     * @param array|null $summary syncPluginsAfterUpgrade() 的返回值
     */
    private function appendPluginSyncWarnings($summary) {
        if (!is_array($summary)) {
            return;
        }
        $resynced = isset($summary['resynced']) ? (int)$summary['resynced'] : 0;
        if ($resynced > 0) {
            $this->noteWarning('核心升级后已重扫插件，并同步 ' . $resynced . ' 个已启用插件的权限节点');
        }
        $need = (isset($summary['need_upgrade']) && is_array($summary['need_upgrade'])) ? $summary['need_upgrade'] : [];
        if (!empty($need)) {
            $names = [];
            foreach ($need as $name => $info) {
                $names[] = $name . ' v' . (isset($info['disk_version']) ? $info['disk_version'] : '?');
            }
            $this->noteWarning('以下插件磁盘版本高于已装版本，请到插件管理页确认升级：' . implode('、', $names));
        }
        $errors = (isset($summary['errors']) && is_array($summary['errors'])) ? $summary['errors'] : [];
        foreach ($errors as $err) {
            $this->noteWarning('插件权限同步失败：' . $err);
        }
    }

    /**
     * 回滚：按备份目录恢复文件与数据库
     * @param string $backupDir 备份目录（空则使用本实例最后使用的目录）
     * @return string 回滚结果说明
     */
    public function rollback($backupDir = '') {
        if ($backupDir !== '') {
            $this->backupDir = $backupDir;
        }
        if ($this->backupDir === '' || !is_dir($this->backupDir)) {
            return '无可回滚的备份目录';
        }

        $failures = [];
        try {
            // 1. 恢复镜像文件（files/）
            $filesRoot = $this->backupDir . DIRECTORY_SEPARATOR . 'files';
            if (is_dir($filesRoot)) {
                $this->restoreFileMirror($filesRoot, $failures);
            }

            // 2. 移除本次升级新增的文件
            $addedList = $this->addedFiles;
            // 兼容：升级成功后手动回滚（本实例无内存清单）时读取持久化清单
            $addedPersist = $this->backupDir . DIRECTORY_SEPARATOR . 'added_files.json';
            if (is_file($addedPersist)) {
                $persisted = json_decode((string)@file_get_contents($addedPersist), true);
                if (is_array($persisted)) {
                    $addedList = array_values(array_unique(array_merge($addedList, $persisted)));
                }
            }
            foreach ($addedList as $rel) {
                $p = $this->root . DIRECTORY_SEPARATOR . $rel;
                if (is_file($p) && @unlink($p)) {
                    // 顺带清理可能遗留的空目录（不向上递归，避免误删）
                }
            }
            $this->addedFiles = [];

            // 3. 恢复 config.php
            $configBak = $this->backupDir . DIRECTORY_SEPARATOR . 'config.php.bak';
            if (is_file($configBak)) {
                @copy($configBak, $this->root . DIRECTORY_SEPARATOR . 'config.php');
            }

            // 4. 恢复数据库
            $dbBackup = null;
            $dbType = defined('DB_TYPE') ? DB_TYPE : 'sqlite';
            if ($dbType === 'sqlite') {
                $dbBackup = $this->backupDir . DIRECTORY_SEPARATOR . 'qbcms.db';
                if (is_file($dbBackup)) {
                    @copy($dbBackup, defined('DB_SQLITE_PATH') ? DB_SQLITE_PATH : $this->root . '/data/qbcms.db');
                }
            } else {
                $dbBackup = $this->backupDir . DIRECTORY_SEPARATOR . 'qbcms.sql';
                if (is_file($dbBackup)) {
                    $msg = $this->restoreMySQLDump($dbBackup);
                    if ($msg !== true) {
                        $failures[] = '数据库恢复失败：' . $msg;
                    }
                }
            }
        } catch (\Throwable $e) {
            $failures[] = $e->getMessage();
        }

        // 清缓存（文件与数据库都已恢复）
        $this->clearCaches();

        if (empty($failures)) {
            $this->log('rollback', 'success', '已自动回滚（备份目录：' . $this->backupDir . ')');
            return '已自动回滚。备份目录：' . $this->backupDir;
        }
        $this->log('rollback', 'failed', '自动回滚不完整：' . implode('；', $failures));
        return '自动回滚不完整：' . implode('；', $failures) . '。备份目录：' . $this->backupDir;
    }

    /* ================================================================
     * 三、内部实现
     * ================================================================ */

    /**
     * 前置检查
     */
    private function precheck($downloadUrl, $targetVersion, $packageMd5) {
        if ($downloadUrl === '' || !in_array(strtolower((string)parse_url($downloadUrl, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new \RuntimeException('更新包下载地址无效');
        }
        if ($targetVersion === '') {
            throw new \RuntimeException('目标版本号为空');
        }
        $current = defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0';
        if (version_compare($targetVersion, $current, '<=')) {
            throw new \RuntimeException('目标版本 ' . $targetVersion . ' 不高于当前版本 ' . $current);
        }
        if (!class_exists('\\ZipArchive')) {
            throw new \RuntimeException('服务器未启用 zip 扩展，无法解压更新包；请在 php.ini 启用 extension=zip 后重试');
        }
        if (strtolower((string)ini_get('allow_url_fopen')) === 'off' && !function_exists('curl_init')) {
            throw new \RuntimeException('服务器禁用了远程文件读取（allow_url_fopen=Off）且无 curl，无法下载更新包');
        }
        $root = $this->root;
        if (!is_writable($root)) {
            throw new \RuntimeException('项目根目录不可写，请检查目录权限（IIS 需给站点进程写权限）');
        }
        $diskFree = @disk_free_space($this->workRoot !== '' ? dirname($this->workRoot) : $root);
        if ($diskFree !== false && $diskFree < 10 * 1048576) {
            throw new \RuntimeException('磁盘剩余空间不足 10MB，无法进行升级');
        }
    }

    /**
     * 解析 manifest.json
     */
    private function parseManifest($extractDir) {
        $file = $extractDir . DIRECTORY_SEPARATOR . 'manifest.json';
        if (!is_file($file)) {
            throw new \RuntimeException('更新包缺少 manifest.json');
        }
        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data)) {
            throw new \RuntimeException('manifest.json 解析失败');
        }
        return $data;
    }

    /**
     * 校验 manifest 内容（引用传参：补全可选字段默认值）
     */
    private function validateManifest(array &$manifest, $targetVersion) {
        $version = isset($manifest['version']) ? (string)$manifest['version'] : '';
        if ($version === '' || $targetVersion !== $version) {
            throw new \RuntimeException('更新包版本（' . ($version === '' ? '未知' : $version) . '）与目标版本不一致，已中止');
        }
        if (isset($manifest['required_php']) && $manifest['required_php'] !== ''
            && version_compare(PHP_VERSION, (string)$manifest['required_php'], '<')) {
            throw new \RuntimeException('当前 PHP ' . PHP_VERSION . ' 低于更新包要求（' . $manifest['required_php'] . '），无法升级');
        }
        if (!isset($manifest['replace']) || !is_array($manifest['replace'])) {
            $manifest['replace'] = [];
        }
        if (!isset($manifest['delete']) || !is_array($manifest['delete'])) {
            $manifest['delete'] = [];
        }
        if (!isset($manifest['db']) || !is_array($manifest['db'])) {
            $manifest['db'] = [];
        }
    }

/**
     * 升级前预校验清单路径（后台目录改名映射）
     *
     * 在备份数据库之前执行：后台目录名无法确定或与实际目录不符时，这里就显式中止，
     * 避免为一个路径配置问题付出「整库 dump 后再回滚」的代价。
     */
    private function precheckManifestPaths(array $manifest) {
        foreach ($manifest['replace'] as $item) {
            $rel = (is_array($item) && !empty($item['path'])) ? $this->normalizeRel((string)$item['path']) : '';
            if ($rel !== '') {
                $this->mapRel($rel);
            }
        }
        foreach ($manifest['delete'] as $item) {
            $rel = $this->normalizeRel((string)$item);
            if ($rel !== '') {
                $this->mapRel($rel);
            }
        }
    }

    /**
     * 按 manifest 覆盖/删除文件（先备份旧文件到 backupDir/files）
     */
    private function applyManifest(array $manifest, $extractDir) {
        $exclude = $this->defaultExclude;
        if (!empty($manifest['exclude']) && is_array($manifest['exclude'])) {
            $exclude = array_merge($exclude, $manifest['exclude']);
        }
        $filesBackupRoot = $this->backupDir . DIRECTORY_SEPARATOR . 'files';

// ---- 覆盖 ----
        $pluginReplaceCount = 0;
        $dirReplaceSkipped = 0;
        foreach ($manifest['replace'] as $item) {
            if (!is_array($item) || empty($item['path'])) {
                continue;
            }
            $pkgRel = $this->normalizeRel((string)$item['path']);
            $this->assertSafeRel($pkgRel);
            $this->assertNotExcluded($pkgRel, $exclude);
            // 后台目录可能被 ADMIN_DIR 改名：包内路径取文件，目标路径落到实际目录
            $destRel = $this->mapRel($pkgRel);
            if ($destRel !== $pkgRel) {
                $this->assertSafeRel($destRel);
                $this->assertNotExcluded($destRel, $exclude);
            }

            $src = $extractDir . DIRECTORY_SEPARATOR . $pkgRel;
            if (!is_file($src)) {
                throw new \RuntimeException('更新包缺少文件：' . $pkgRel);
            }
            if (!empty($item['md5']) && strtolower(md5_file($src)) !== strtolower((string)$item['md5'])) {
                throw new \RuntimeException('更新包文件校验失败：' . $pkgRel);
            }

            // B3②：目录级条目一律跳过（核心升级只覆盖清单中的单个文件）
            if ($this->isDirectoryEntry($destRel)) {
                $dirReplaceSkipped++;
                continue;
            }

            // B3③：插件目录内的文件级覆盖允许执行（内置插件资源随核心分发），
            // 升级完成后由 B1 统一重扫对齐，这里仅计数用于收尾提示。
            if ($this->isPluginPath($destRel)) {
                $pluginReplaceCount++;
            }

            $dest = $this->root . DIRECTORY_SEPARATOR . $destRel;
            if (is_file($dest)) {
                $this->backupOneFile($dest, $destRel, $filesBackupRoot);
            } else {
                $this->addedFiles[] = $destRel;
            }
            $this->mkdir(dirname($dest));
            if (!@copy($src, $dest)) {
                throw new \RuntimeException('文件写入失败（请检查目标目录写权限）：' . $destRel);
            }
        }
if ($dirReplaceSkipped > 0) {
            $this->noteWarning('更新包覆盖清单含 ' . $dirReplaceSkipped . ' 个目录级条目，核心升级只覆盖单个文件，已全部跳过');
        }
        if ($pluginReplaceCount > 0) {
            $this->noteWarning('更新包覆盖了 ' . $pluginReplaceCount . ' 个插件目录内的文件，升级完成后将自动重扫并提示需要升级的插件');
        }

        // 持久化新增文件清单（升级成功后手动回滚同样可清除）
        @file_put_contents(
            $this->backupDir . DIRECTORY_SEPARATOR . 'added_files.json',
            json_encode(array_values(array_unique($this->addedFiles)))
        );

// ---- 删除 ----
        $pluginDeleteSkipped = 0;
        $dirDeleteSkipped = 0;
        foreach ($manifest['delete'] as $item) {
            $pkgRel = $this->normalizeRel((string)$item);
            if ($pkgRel === '') {
                continue;
            }
            $this->assertSafeRel($pkgRel);
            $this->assertNotExcluded($pkgRel, $exclude);
            // 同覆盖：后台目录改名后，删除也要落到站点实际目录
            $destRel = $this->mapRel($pkgRel);
            if ($destRel !== $pkgRel) {
                $this->assertSafeRel($destRel);
                $this->assertNotExcluded($destRel, $exclude);
            }

            // B3①：核心升级不删除插件目录内的内容（插件生命周期由 PluginManager 管理）
            if ($this->isPluginPath($pkgRel) || $this->isPluginPath($destRel)) {
                $pluginDeleteSkipped++;
                continue;
            }
            // B3②：目录级删除项一律跳过（核心升级只删除清单中的单个文件）
            if ($this->isDirectoryEntry($destRel)) {
                $dirDeleteSkipped++;
                continue;
            }

            $dest = $this->root . DIRECTORY_SEPARATOR . $destRel;
            if (is_file($dest)) {
                $this->backupOneFile($dest, $destRel, $filesBackupRoot);
                if (!@unlink($dest)) {
                    throw new \RuntimeException('文件删除失败：' . $destRel);
                }
            }
        }

        if ($pluginDeleteSkipped > 0) {
            $this->noteWarning('更新包删除清单含 ' . $pluginDeleteSkipped . ' 个插件目录内的条目，插件目录属站点自管，已全部跳过');
        }
        if ($dirDeleteSkipped > 0) {
            $this->noteWarning('更新包删除清单含 ' . $dirDeleteSkipped . ' 个目录级条目，核心升级只删除单个文件，已全部跳过');
        }
    }

    /**
     * 备份单个将被替换的文件
     */
    private function backupOneFile($srcFile, $rel, $filesBackupRoot) {
        $target = $filesBackupRoot . DIRECTORY_SEPARATOR . $rel;
        $this->mkdir(dirname($target));
        if (!@copy($srcFile, $target)) {
            throw new \RuntimeException('备份旧文件失败（升级已中止，未改动任何文件）：' . $rel);
        }
    }

    /**
     * 从镜像恢复文件
     */
    private function restoreFileMirror($filesRoot, array &$failures) {
        $iterator = $this->fileIterator($filesRoot);
        foreach ($iterator as $abs => $rel) {
            $dest = $this->root . DIRECTORY_SEPARATOR . $rel;
            $this->mkdir(dirname($dest));
            if (!@copy($abs, $dest)) {
                $failures[] = '恢复 ' . $rel . ' 失败';
            }
        }
    }

    /**
     * 递归遍历目录，返回 [绝对路径 => 相对根目录路径]
     *
     * $baseDir 为镜像根目录：首层调用可省略（默认取 $dir），递归时必须原样传递；
     * 否则相对路径会退化为「当前子目录内」的路径（历史上导致回滚文件被写到站点根）。
     */
    private function fileIterator($dir, $baseDir = null) {
        $result = [];
        if (!is_dir($dir)) {
            return $result;
        }
        if ($baseDir === null) {
            $baseDir = $dir;
        }
        $dh = @opendir($dir);
        if (!$dh) {
            return $result;
        }
        $baseLen = strlen(rtrim($baseDir, '/\\')) + 1;
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($full)) {
                $result = array_merge($result, $this->fileIterator($full, $baseDir));
            } elseif (is_file($full)) {
                $result[$full] = str_replace('\\', '/', substr($full, $baseLen));
            }
        }
        closedir($dh);
        return $result;
    }

/**
     * 升级后的幂等数据迁移（不依赖 install/ 脚本，随升级包自动执行）
     *
     * v1.6.0 起：① 为默认会员角色「普通会员」补齐业务权限键（apply / contribution），
     * 避免升级后「我的应聘」「投稿」入口隐形；② 清理已退场「表单」插件（form）的登记记录。
     * 逐项 try/catch：任一失败只记录警告，不中断升级主流程（幂等，可重复执行）。
     *
     * @param string $version 目标版本号
     */
    private function runDataMigrations($version) {
        if (version_compare((string)$version, '1.6.0', '<')) {
            return;
        }

        // ① 会员业务权限键补齐（只增不减；'*' 全权限角色跳过）
        try {
            $db    = Database::getInstance();
            $table = $db->table('member_roles');
            $roles = $db->fetchAll("SELECT * FROM {$table}");
            foreach ($roles as $role) {
                if ((string)$role['name'] !== '普通会员') {
                    continue;
                }
                if ((string)$role['permissions'] === '*') {
                    continue;
                }
                $perms = json_decode((string)$role['permissions'], true);
                if (!is_array($perms)) {
                    $perms = [];
                }
                $before = $perms;
                foreach (['apply', 'contribution'] as $k) {
                    if (!in_array($k, $perms, true)) {
                        $perms[] = $k;
                    }
                }
                if ($before !== $perms) {
                    $db->update(
                        'member_roles',
                        ['permissions' => json_encode(array_values($perms), JSON_UNESCAPED_UNICODE)],
                        'id = ?',
                        [(int)$role['id']]
                    );
                    $this->log('install', 'success', '业务权限键补齐：' . $role['name'], (string)$version);
                }
            }
        } catch (\Throwable $e) {
            $this->warnings[] = '业务权限键补齐未完成：' . $e->getMessage();
        }

        // ② 旧「表单」插件登记清理（缺表或已清理时忽略）
        try {
            $db = Database::getInstance();
            $db->delete('plugins', 'name = ?', ['form']);
        } catch (\Throwable $e) {
            $this->warnings[] = '旧插件登记清理跳过：' . $e->getMessage();
        }
    }

    /**
     * 执行增量 SQL 脚本（支持 {prefix} 占位符，兼容硬编码 qbcms_ 前缀的旧脚本）
     *
     * 支持双库同包：文件名含 .mysql. 的脚本只在 MySQL 站点执行，含 .sqlite. 的只在
     * SQLite 站点执行；不带方言标记的脚本在两种库上都会执行。
     */
    private function runSqlScripts(array $manifest, $extractDir) {
        if (empty($manifest['db'])) {
            return;
        }
        $db = Database::getInstance();
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : 'qbcms_';

        foreach ($manifest['db'] as $rel) {
$rel = $this->normalizeRel((string)$rel);
            $this->assertSafeRel($rel);
            // 双库同包：按文件名方言标记跳过非本站数据库的脚本（.mysql. / .sqlite.）
            $dbType = strtolower(defined('DB_TYPE') ? DB_TYPE : 'sqlite');
            $base   = strtolower(basename($rel));
            if (strpos($base, '.mysql.') !== false && $dbType !== 'mysql') {
                continue;
            }
            if (strpos($base, '.sqlite.') !== false && $dbType === 'mysql') {
                continue;
            }
            $sqlFile = $extractDir . DIRECTORY_SEPARATOR . $rel;
            if (!is_file($sqlFile)) {
                throw new \RuntimeException('更新包缺少 SQL 脚本：' . $rel);
            }
            $sql = (string)file_get_contents($sqlFile);
            // 占位符替换
            $sql = str_replace('{prefix}', $prefix, $sql);
            if ($prefix !== 'qbcms_') {
                $sql = str_replace('qbcms_', $prefix, $sql);
            }

            $statements = preg_split('/;\s*(?:\r?\n|$)/', $sql, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($statements as $stmt) {
                // 逐行剥离独立注释行（-- / # 开头），避免注释与语句同段导致整段被跳过
                $lines = preg_split('/\r?\n/', $stmt);
                $clean = [];
                foreach ($lines as $line) {
                    $t = ltrim($line);
                    if ($t === '' || strpos($t, '--') === 0 || strpos($t, '#') === 0) {
                        continue;
                    }
                    $clean[] = $line;
                }
                $stmt = trim(implode("\n", $clean));
                if ($stmt === '') {
                    continue;
                }
                $db->exec($stmt);
            }
        }
    }

    /**
     * 数据库备份（SQLite 复制文件；MySQL 纯 PDO 全量 dump，兼容禁用 exec 的环境）
     */
    /**
     * 归档本次升级使用的增量 SQL 脚本（仅升级成功后调用）
     *
     * 新包路径为 sql/，旧包兼容 db/；归档到 data/backup/upgrade_sql_<版本>_<任务时间戳>/，
     * 使站点根目录与运行目录不再残留 SQL 目录，同时保留可追溯副本。
     * 归档失败只记 warning，不影响已完成的升级。
     */
    private function archiveSqlScripts(array $manifest, $extractDir) {
        $rels = isset($manifest['db']) && is_array($manifest['db']) ? $manifest['db'] : [];
        if (empty($rels)) {
            return;
        }
        $prefix = '';
        foreach ($rels as $rel) {
            $rel = $this->normalizeRel((string)$rel);
            if (strpos($rel, 'sql/') === 0) {
                $prefix = 'sql';
                break;
            }
            if (strpos($rel, 'db/') === 0) {
                $prefix = 'db';
                break;
            }
        }
        if ($prefix === '') {
            return;
        }
        $src = $extractDir . DIRECTORY_SEPARATOR . $prefix;
        if (!is_dir($src)) {
            return;
        }
        $ts = $this->taskDir !== '' ? basename($this->taskDir) : date('Ymd_His');
        $backupRoot = $this->root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'backup';
        $dst = $backupRoot . DIRECTORY_SEPARATOR . 'upgrade_sql_' . (string)$manifest['version'] . '_' . $ts;
        $suffix = 1;
        while (is_dir($dst)) {
            $dst = $backupRoot . DIRECTORY_SEPARATOR . 'upgrade_sql_' . (string)$manifest['version'] . '_' . $ts . '_' . $suffix;
            $suffix++;
        }
        try {
            $this->mkdir($backupRoot);
            if (@rename($src, $dst)) {
                $this->log('sql_archive', 'success', 'SQL 脚本已归档：' . $dst, (string)$manifest['version']);
                return;
            }
            $this->noteWarning('SQL 脚本归档失败（rename 不可用），已保留原目录：' . $src);
        } catch (\Throwable $e) {
            $this->noteWarning('SQL 脚本归档失败：' . $e->getMessage() . '，已保留原目录：' . $src);
        }
    }

    private function backupDatabase() {
        $dbType = defined('DB_TYPE') ? DB_TYPE : 'sqlite';
        if ($dbType === 'sqlite') {
            $dbPath = defined('DB_SQLITE_PATH') ? DB_SQLITE_PATH : $this->root . '/data/qbcms.db';
            if (!is_file($dbPath)) {
                throw new \RuntimeException('数据库文件不存在，无法备份');
            }
            if (!@copy($dbPath, $this->backupDir . DIRECTORY_SEPARATOR . 'qbcms.db')) {
                throw new \RuntimeException('数据库备份失败（SQLite 文件复制失败）');
            }
            return 'qbcms.db';
        }

        // MySQL：全量 dump
        $dbname = defined('DB_NAME') ? DB_NAME : '';
        if ($dbname === '') {
            throw new \RuntimeException('数据库名称未配置，无法备份');
        }
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            defined('DB_HOST') ? DB_HOST : '127.0.0.1',
            defined('DB_PORT') ? DB_PORT : '3306',
            $dbname,
            defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4'
        );
        try {
            $pdo = new \PDO($dsn, defined('DB_USER') ? DB_USER : '', defined('DB_PASS') ? DB_PASS : '');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        } catch (\Throwable $e) {
            throw new \RuntimeException('连接数据库失败，无法备份：' . $e->getMessage());
        }

        $backupPath = $this->backupDir . DIRECTORY_SEPARATOR . 'qbcms.sql';
        $fp = @fopen($backupPath, 'w');
        if (!$fp) {
            throw new \RuntimeException('无法创建数据库备份文件（备份目录不可写）');
        }
        try {
            fwrite($fp, "-- qbcms MySQL Backup (upgrade)\n");
            fwrite($fp, "SET FOREIGN_KEY_CHECKS=0;\n");
            fwrite($fp, "SET NAMES utf8mb4;\n\n");
            $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_NUM);
            foreach ($tables as $row) {
                $tableName = $row[0];
                $createRow = $pdo->query('SHOW CREATE TABLE `' . $tableName . '`')->fetch(\PDO::FETCH_ASSOC);
                $createSql = isset($createRow['Create Table']) ? $createRow['Create Table'] : '';
                if ($createSql !== '') {
                    fwrite($fp, "DROP TABLE IF EXISTS `{$tableName}`;\n");
                    fwrite($fp, $createSql . ";\n\n");
                }
                $rows = $pdo->query('SELECT * FROM `' . $tableName . '`')->fetchAll(\PDO::FETCH_ASSOC);
                if (!empty($rows)) {
                    $cols = array_keys($rows[0]);
                    $colStr = '`' . implode('`, `', $cols) . '`';
                    $batch = [];
                    foreach ($rows as $r) {
                        $vals = [];
                        foreach ($r as $v) {
                            $vals[] = ($v === null) ? 'NULL' : $pdo->quote($v);
                        }
                        $batch[] = '(' . implode(', ', $vals) . ')';
                        if (count($batch) >= 100) {
                            fwrite($fp, "INSERT INTO `{$tableName}` ({$colStr}) VALUES\n" . implode(",\n", $batch) . ";\n\n");
                            $batch = [];
                        }
                    }
                    if (!empty($batch)) {
                        fwrite($fp, "INSERT INTO `{$tableName}` ({$colStr}) VALUES\n" . implode(",\n", $batch) . ";\n\n");
                    }
                }
            }
            fwrite($fp, "SET FOREIGN_KEY_CHECKS=1;\n");
        } catch (\Throwable $e) {
            fclose($fp);
            @unlink($backupPath);
            throw new \RuntimeException('数据库备份失败：' . $e->getMessage());
        }
        fclose($fp);
        return 'qbcms.sql';
    }

    /**
     * 恢复 MySQL dump（逐条执行）
     * @return bool|string true 或错误信息
     */
    private function restoreMySQLDump($filePath) {
        $dbname = defined('DB_NAME') ? DB_NAME : '';
        if ($dbname === '') {
            return '数据库名称未配置';
        }
        try {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                defined('DB_HOST') ? DB_HOST : '127.0.0.1',
                defined('DB_PORT') ? DB_PORT : '3306',
                $dbname,
                defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4'
            );
            $pdo = new \PDO($dsn, defined('DB_USER') ? DB_USER : '', defined('DB_PASS') ? DB_PASS : '');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

            // 先删除当前数据库中的全部表（升级可能新增/改构了表，备份 dump 是升级前的完整快照），
            // 再逐条执行 dump 恢复原状。否则升级新增的表（含其数据）会残留，回滚不彻底。
            $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_NUM);
            if (!empty($tables)) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                foreach ($tables as $row) {
                    $tname = reset($row);
                    $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $tname) . '`');
                }
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }

            $sql = (string)file_get_contents($filePath);
            $statements = preg_split('/;\s*\n/', $sql, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($statements as $stmt) {
                $stmt = trim($stmt);
                if ($stmt === '' || strpos($stmt, '--') === 0) {
                    continue;
                }
                $pdo->exec($stmt);
            }
            return true;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

/**
     * 清缓存：页面缓存（tpl/ + slider/ + tag/）、cache 根文件、OPcache
     *
     * 注意必须覆盖 cache/slider 与 cache/tag 子目录：轮播数据缓存（TTL 1 小时）里保存着
     * 子项链接与标题，仅清 tpl/ 会导致升级后前台仍命中旧的错误链接缓存。
     *
     * @return int 清理的文件数
     */
    public function clearCaches() {
        $cleared = 0;
        $cacheBase = (defined('CACHE_PATH') && CACHE_PATH !== '') ? CACHE_PATH : $this->root . '/cache';

        // 页面缓存：口径以 Controller::cacheDomains() 为唯一来源（tpl/、slider/、tag/）
        $pageCacheDirs = class_exists('\qbcms\Core\Controller')
            ? Controller::pageCacheDirs()
            : ['tpl' => '*.html', 'slider' => '*.json', 'tag' => '*.html'];
        foreach ($pageCacheDirs as $sub => $pattern) {
            $dir = $cacheBase . DIRECTORY_SEPARATOR . $sub;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . DIRECTORY_SEPARATOR . $pattern) ?: [] as $file) {
                if (is_file($file) && @unlink($file)) {
                    $cleared++;
                }
            }
        }
        // cache 根目录下的缓存文件（跳过 updater 工作目录）
        if (is_dir($cacheBase)) {
            $dh = @opendir($cacheBase);
            if ($dh) {
                while (($entry = readdir($dh)) !== false) {
                    if ($entry === '.' || $entry === '..' || $entry === 'updater') {
                        continue;
                    }
                    $p = $cacheBase . DIRECTORY_SEPARATOR . $entry;
                    if (is_file($p) && @unlink($p)) {
                        $cleared++;
                    }
                }
                closedir($dh);
            }
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        return $cleared;
    }

    /**
     * 更新 config.php 中的 QBCMS_VERSION 常量
     */
    private function writeVersion($newVersion) {
        $configFile = $this->root . DIRECTORY_SEPARATOR . 'config.php';
        if (!is_file($configFile)) {
            throw new \RuntimeException('未找到 config.php');
        }
        // 备份 config.php（用于回滚）
        @copy($configFile, $this->backupDir . DIRECTORY_SEPARATOR . 'config.php.bak');

        $content = (string)file_get_contents($configFile);
        $pattern = "/define\(\s*['\"]QBCMS_VERSION['\"]\s*,\s*['\"][^'\"]*['\"]\s*\)/";
        $replaced = preg_replace($pattern, "define('QBCMS_VERSION', '" . $newVersion . "')", $content, 1);
        if ($replaced === null || $replaced === $content) {
            throw new \RuntimeException('config.php 中未找到 QBCMS_VERSION 常量，跳过版本号更新');
        }
        if (@file_put_contents($configFile, $replaced) === false) {
            throw new \RuntimeException('无法写入 config.php（只读或权限不足）');
        }
    }

    /**
     * 下载文件到本地（流式，防止大包占内存；支持 http/https）
     */
    private function httpDownload($url, $targetFile) {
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
        curl_setopt($ch, CURLOPT_USERAGENT, 'QBCMS-Updater/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'));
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
            curl_close($ch); // PHP 8.0+ 自动释放，显式调用在 8.5 已废弃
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
    private function streamDownload($url, $targetFile, $timeout) {
        $ctx = stream_context_create([
            'http' => [
                'timeout'         => $timeout,
                'follow_location' => 1,
                'max_redirects'   => 5,
                'user_agent'      => 'QBCMS-Updater/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'),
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

    /**
     * 发起 HTTP GET 请求（文本）
     */
    private function httpGet($url, $timeout = 15) {
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            CaStore::applyCurl($ch);
            curl_setopt($ch, CURLOPT_USERAGENT, 'QBCMS-Updater/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'));
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);

            if (PHP_VERSION_ID < 80000) {
                curl_close($ch); // PHP 8.0+ 自动释放，显式调用在 8.5 已废弃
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
                'user_agent' => 'QBCMS-Updater/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'),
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
     * 解压更新包（拒绝路径穿越）
     */
    private function unzip($zipFile, $extractDir) {
        $zip = new \ZipArchive();
        if (is_dir($extractDir)) {
            $this->rmDirRecursive($extractDir);
        }
        $this->mkdir($extractDir);
        if ($zip->open($zipFile) !== true) {
            throw new \RuntimeException('更新包无法打开（可能已损坏）');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            $normalized = str_replace('\\', '/', $name);
            // 安全校验：拒绝绝对路径与路径穿越
            if ($normalized === '' || $normalized[0] === '/'
                || preg_match('/^[A-Za-z]:/', $normalized)
                || strpos($normalized, '../') !== false
                || strpos($normalized, '/../') !== false
                || $normalized === '..'
                || strpos($normalized, '..\\') !== false) {
                $zip->close();
                throw new \RuntimeException('更新包包含非法条目，已拒绝解压：' . $name);
            }
            $target = $extractDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized);
            if (substr($normalized, -1) === '/') {
                $this->mkdir(rtrim($target, '/\\'));
                continue;
            }
            $this->mkdir(dirname($target));
            if (!@copy('zip://' . str_replace('\\', '/', $zipFile) . '#' . $name, $target)) {
                $zip->close();
                throw new \RuntimeException('解压失败：' . $name);
            }
        }
        $zip->close();
    }

/**
     * 获取升级锁（原子创建；已有活跃锁时拒绝并发）
     *
     * 先用 isLocked() 清理超过 30 分钟的残留锁并快速给出友好提示，再用 fopen('x')
     * 原子创建锁文件：文件已存在时创建失败，从而消除 isLocked() + file_put_contents()
     * 之间「先检查后写入」的 TOCTOU 竞态——重复点击或两个请求并发时只有一个能进入。
     */
    private function acquireLock() {
        if (!is_dir($this->workRoot)) {
            $this->mkdir($this->workRoot);
        }
        $locked = $this->isLocked();
        if ($locked !== false) {
            throw new \RuntimeException($locked);
        }
        $fp = @fopen($this->lockFile, 'x');
        if ($fp === false) {
            // 已被并发请求抢先创建 → 与 isLocked() 同口径拒绝；否则判定为目录不可写
            if (file_exists($this->lockFile)) {
                throw new \RuntimeException('已有升级任务正在进行，请等待完成或 30 分钟后重试');
            }
            throw new \RuntimeException('无法创建升级锁文件（cache 目录不可写）');
        }
        @fwrite($fp, json_encode([
            'time'    => time(),
            'version' => defined('QBCMS_VERSION') ? QBCMS_VERSION : '',
            'pid'     => function_exists('getmypid') ? getmypid() : 0,
        ]));
        @fflush($fp);
        @fclose($fp);
    }

    /**
     * 释放锁
     */
    private function releaseLock() {
        if (file_exists($this->lockFile)) {
            @unlink($this->lockFile);
        }
    }

    /**
     * 清理历史任务目录（保留最新 1 个供排查）
     */
    private function cleanupOldTasks() {
        if (!is_dir($this->workRoot)) {
            return;
        }
        $dh = @opendir($this->workRoot);
        if (!$dh) {
            return;
        }
        $dirs = [];
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..' || $entry === 'upgrade.lock') {
                continue;
            }
            $p = $this->workRoot . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($p)) {
                $dirs[$entry] = $p;
            }
        }
        closedir($dh);
        // 保留最后创建的任务目录
        ksort($dirs);
        array_pop($dirs);
        foreach ($dirs as $dir) {
            $this->rmDirRecursive($dir);
        }
    }

    /**
     * 删除目录（递归）
     */
    private function rmDirRecursive($dir) {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /**
     * 规范化相对路径（统一 / 分隔，去除 ./）
     */
    private function normalizeRel($path) {
        $path = str_replace('\\', '/', (string)$path);
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                return ''; // 越界，视为非法
            }
            $parts[] = $seg;
        }
        return implode('/', $parts);
    }

    /**
     * 校验相对路径合法（不含 .. 与绝对路径）
     */
    private function assertSafeRel($rel) {
        if ($rel === '' || strpos($rel, '..') !== false || $rel[0] === '/' || preg_match('/^[A-Za-z]:/', $rel)) {
            throw new \RuntimeException('非法的文件路径：' . $rel);
        }
    }

    /**
     * 校验路径不在排除清单中
*/
    private function assertNotExcluded($rel, array $exclude) {
        // 受保护清单的例外优先放行（引擎自带，允许升级覆盖/删除）
        foreach ($this->defaultUnprotect as $un) {
            $un = str_replace('\\', '/', (string)$un);
            if ($un !== '' && strpos($rel, $un) === 0) {
                return;
            }
        }
        foreach ($exclude as $ex) {
            $ex = str_replace('\\', '/', $ex);
            if ($ex === '' || $ex[0] === '#') {
                continue;
            }
            if (substr($ex, -1) === '/') {
                if (strpos($rel, $ex) === 0) {
                    throw new \RuntimeException('该路径受保护，不允许在更新包中修改：' . $rel);
                }
            } else {
                if ($rel === $ex) {
                    throw new \RuntimeException('该文件受保护，不允许在更新包中修改：' . $rel);
                }
            }
        }
        // config.php 双保险
        if ($rel === 'config.php') {
            throw new \RuntimeException('config.php 受保护，不允许在更新包中修改');
        }
    }

    /**
     * 递归创建目录
     */
    private function mkdir($dir) {
        if ($dir === '' || is_dir($dir)) {
            return;
        }
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('目录创建失败（请检查写权限）：' . $dir);
        }
    }

    /**
     * 读取 settings 值
     */
    private function getSetting($name, $default = '') {
        try {
            $db = Database::getInstance();
            $val = $db->fetchColumn("SELECT value FROM " . $db->table('settings') . " WHERE name = ?", [$name]);
            return ($val === false || $val === null) ? $default : $val;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /**
     * 写入 settings（不存在则插入）
     */
    private function saveSetting($name, $value) {
        try {
            $db = Database::getInstance();
            $exists = $db->fetchColumn("SELECT COUNT(*) FROM " . $db->table('settings') . " WHERE name = ?", [$name]);
            if ((int)$exists > 0) {
                $db->exec("UPDATE " . $db->table('settings') . " SET value = ? WHERE name = ?", [$value, $name]);
            } else {
                $db->insert('settings', ['name' => $name, 'value' => $value, 'description' => '']);
            }
            if (function_exists('clear_site_config')) {
                clear_site_config();
            }
        } catch (\Throwable $e) {
            // 忽略：settings 不可用时仅影响缓存类功能
        }
    }

    /**
     * qbcms_updates 升级日志表（运行时兜底建表，兼容 MySQL/SQLite）
     */
    public static function ensureUpdatesTable() {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $ensured = true;
        try {
            $db = Database::getInstance();
            $table = $db->table('updates');
            if (defined('DB_TYPE') && DB_TYPE === 'mysql') {
                $sql = "CREATE TABLE IF NOT EXISTS {$table} (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `old_version` VARCHAR(20) NOT NULL DEFAULT '',
                    `new_version` VARCHAR(20) NOT NULL DEFAULT '',
                    `action` VARCHAR(20) NOT NULL DEFAULT '',
                    `status` VARCHAR(20) NOT NULL DEFAULT '',
                    `message` TEXT,
                    `backup_dir` VARCHAR(255) NOT NULL DEFAULT '',
                    `ip` VARCHAR(45) NOT NULL DEFAULT '',
                    `admin_id` INT UNSIGNED NOT NULL DEFAULT 0,
                    `admin_name` VARCHAR(50) NOT NULL DEFAULT '',
                    `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    INDEX (`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
            } else {
                $sql = "CREATE TABLE IF NOT EXISTS {$table} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    old_version TEXT NOT NULL DEFAULT '',
                    new_version TEXT NOT NULL DEFAULT '',
                    action TEXT NOT NULL DEFAULT '',
                    status TEXT NOT NULL DEFAULT '',
                    message TEXT,
                    backup_dir TEXT NOT NULL DEFAULT '',
                    ip TEXT NOT NULL DEFAULT '',
                    admin_id INTEGER NOT NULL DEFAULT 0,
                    admin_name TEXT NOT NULL DEFAULT '',
                    created_at INTEGER NOT NULL DEFAULT 0
                )";
            }
            $db->exec($sql);
        } catch (\Throwable $e) {
            // 建表失败不影响主流程，日志尽力而为
        }
    }

    /**
     * 写入升级日志
     */
    private function log($action, $status, $message = '', $newVersion = '') {
        self::ensureUpdatesTable();
        try {
            $db = Database::getInstance();
            $db->insert('updates', [
                'old_version' => defined('QBCMS_VERSION') ? QBCMS_VERSION : '',
                'new_version' => $newVersion,
                'action'      => $action,
                'status'      => $status,
                'message'     => $message,
                'backup_dir'  => $this->backupDir,
                'ip'          => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
                'admin_id'    => (int)(isset($_SESSION['admin_id']) ? $_SESSION['admin_id'] : 0),
                'admin_name'  => (string)(isset($_SESSION['admin_username']) ? $_SESSION['admin_username'] : ''),
                'created_at'  => time(),
            ]);
            // 同步写 Log 主模块日志
            if (class_exists('\\qbcms\\Core\\Log')) {
                \qbcms\Core\Log::record('update', $action, 0, '', null, $status . ': ' . $message);
            }
        } catch (\Throwable $e) {
            // 日志写入失败不阻断主流程
        }
    }

    /**
     * 获取最近升级日志
     * @param int $limit
     * @return array
     */
    public static function getRecentLogs($limit = 20) {
        self::ensureUpdatesTable();
        try {
            $db = Database::getInstance();
            return $db->fetchAll(
                "SELECT * FROM " . $db->table('updates') . " ORDER BY id DESC LIMIT " . (int)$limit
            );
        } catch (\Throwable $e) {
            return [];
        }
    }
}