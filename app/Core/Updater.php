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

    public function __construct() {
        $this->root = dirname(__DIR__, 2);
        $root = (defined('CACHE_PATH') && CACHE_PATH !== '') ? CACHE_PATH : $this->root . DIRECTORY_SEPARATOR . 'cache';
        $this->workRoot = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'updater';
        $this->lockFile = $this->workRoot . DIRECTORY_SEPARATOR . 'upgrade.lock';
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
    public function check($force = false) {
        $this->lastError = '';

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

        // 组装请求参数（生产隐私：不发送管理员信息，仅版本与运行环境）
        $query = http_build_query([
            'product' => 'qbcms',
            'version' => defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0',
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
     * @return array ['success'=>bool, 'message'=>string, 'backup_dir'=>string, 'rollback'=>string]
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
            // 1. 锁与前置检查
            $this->acquireLock();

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

            // 5. 数据库备份（升级前必须成功，否则中止）
            $this->backupDatabase();

            // 6. 覆盖文件（先备份旧文件）
            $this->applyManifest($manifest, $extractDir);

            // 7. 执行增量 SQL
            $this->runSqlScripts($manifest, $extractDir);

            // 8. 清缓存
            $cleared = $this->clearCaches();

            // 9. 更新版本号
            $this->writeVersion($manifest['version']);

            // 9.5 补齐目录防护文件（老版本升级后补充 uploads/web.config 等，幂等不覆盖）
            $this->ensureProtectFiles();

            // 10. 完成
            $this->cleanupOldTasks();
            $this->releaseLock();
            $this->log('install', 'success', '升级完成，已清除缓存 ' . $cleared . ' 个文件', $manifest['version']);

            return [
                'success'    => true,
                'message'    => '升级成功：已更新至 v' . $manifest['version'] . '（清缓存 ' . $cleared . ' 个文件）',
                'backup_dir' => $this->backupDir,
                'rollback'   => '',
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
            ];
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
     * 按 manifest 覆盖/删除文件（先备份旧文件到 backupDir/files）
     */
    private function applyManifest(array $manifest, $extractDir) {
        $exclude = $this->defaultExclude;
        if (!empty($manifest['exclude']) && is_array($manifest['exclude'])) {
            $exclude = array_merge($exclude, $manifest['exclude']);
        }
        $filesBackupRoot = $this->backupDir . DIRECTORY_SEPARATOR . 'files';

        // ---- 覆盖 ----
        foreach ($manifest['replace'] as $item) {
            if (!is_array($item) || empty($item['path'])) {
                continue;
            }
            $rel = $this->normalizeRel((string)$item['path']);
            $this->assertSafeRel($rel);
            $this->assertNotExcluded($rel, $exclude);

            $src = $extractDir . DIRECTORY_SEPARATOR . $rel;
            if (!is_file($src)) {
                throw new \RuntimeException('更新包缺少文件：' . $rel);
            }
            if (!empty($item['md5']) && strtolower(md5_file($src)) !== strtolower((string)$item['md5'])) {
                throw new \RuntimeException('更新包文件校验失败：' . $rel);
            }

            $dest = $this->root . DIRECTORY_SEPARATOR . $rel;
            if (is_file($dest)) {
                $this->backupOneFile($dest, $rel, $filesBackupRoot);
            } else {
                $this->addedFiles[] = $rel;
            }
            $this->mkdir(dirname($dest));
            if (!@copy($src, $dest)) {
                throw new \RuntimeException('文件写入失败（请检查目标目录写权限）：' . $rel);
            }
        }
        // 持久化新增文件清单（升级成功后手动回滚同样可清除）
        @file_put_contents(
            $this->backupDir . DIRECTORY_SEPARATOR . 'added_files.json',
            json_encode(array_values(array_unique($this->addedFiles)))
        );

        // ---- 删除 ----
        foreach ($manifest['delete'] as $rel) {
            $rel = $this->normalizeRel((string)$rel);
            if ($rel === '') {
                continue;
            }
            $this->assertSafeRel($rel);
            $this->assertNotExcluded($rel, $exclude);

            $dest = $this->root . DIRECTORY_SEPARATOR . $rel;
            if (is_file($dest)) {
                $this->backupOneFile($dest, $rel, $filesBackupRoot);
                if (!@unlink($dest)) {
                    throw new \RuntimeException('文件删除失败：' . $rel);
                }
            }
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
     */
    private function fileIterator($dir) {
        $result = [];
        if (!is_dir($dir)) {
            return $result;
        }
        $dh = @opendir($dir);
        if (!$dh) {
            return $result;
        }
        $baseLen = strlen(rtrim($dir, '/\\')) + 1;
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($full)) {
                $result = array_merge($result, $this->fileIterator($full));
            } elseif (is_file($full)) {
                $result[$full] = str_replace('\\', '/', substr($full, $baseLen));
            }
        }
        closedir($dh);
        return $result;
    }

    /**
     * 执行增量 SQL 脚本（支持 {prefix} 占位符，兼容硬编码 qbcms_ 前缀的旧脚本）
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
     * 清缓存：模板缓存、cache 根文件、OPcache
     * @return int 清理的文件数
     */
    public function clearCaches() {
        $cleared = 0;
        $cacheBase = (defined('CACHE_PATH') && CACHE_PATH !== '') ? CACHE_PATH : $this->root . '/cache';

        // tpl/ 模板缓存
        if (is_dir($cacheBase . DIRECTORY_SEPARATOR . 'tpl')) {
            foreach (glob($cacheBase . DIRECTORY_SEPARATOR . 'tpl' . DIRECTORY_SEPARATOR . '*.html') ?: [] as $file) {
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

        // 本地测试环境 SSL 证书验证失败时自动降级
        if ($ok === false && $errno > 0) {
            $err = curl_error($ch);
            if ($err !== '' && stripos($err, 'SSL certificate') !== false) {
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                rewind($fp);
                ftruncate($fp, 0);
                $ok = curl_exec($ch);
                $errno = curl_errno($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($ok !== false && $code < 400) {
                    Log::record('update', 'download', 0, '', [], 'warning: SSL证书验证失败，已降级为不验证（本地测试环境）');
                }
            }
        }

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
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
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
            curl_setopt($ch, CURLOPT_USERAGENT, 'QBCMS-Updater/' . (defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'));
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);

            // 本地测试环境 SSL 证书验证失败时自动降级（不重试则生产环境正常验证）
            if ($body === false && $err !== '' && stripos($err, 'SSL certificate') !== false) {
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                $body = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                if ($body !== false && $code < 400) {
                    Log::record('update', 'check', 0, '', [], 'warning: SSL证书验证失败，已降级为不验证（本地测试环境）');
                }
            }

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
     * 获取锁（同目录存在其他任务时拒绝并发）
     */
    private function acquireLock() {
        if (!is_dir($this->workRoot)) {
            $this->mkdir($this->workRoot);
        }
        $locked = $this->isLocked();
        if ($locked !== false) {
            throw new \RuntimeException($locked);
        }
        if (@file_put_contents($this->lockFile, json_encode([
            'time'    => time(),
            'version' => defined('QBCMS_VERSION') ? QBCMS_VERSION : '',
        ])) === false) {
            throw new \RuntimeException('无法创建升级锁文件（cache 目录不可写）');
        }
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
     * 补齐目录防护文件（IIS + Apache 双兼容）
     * 与 install/index.php 的 $protectFiles 保持一致；老版本升级后补齐 uploads/web.config 等，
     * 幂等：已存在则不覆盖。
     */
    private function ensureProtectFiles() {
        $protectFiles = [
            $this->root . '/data/.htaccess' => "# 禁止直接 HTTP 访问 data/ 目录下任何文件\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n",
            $this->root . '/data/web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <security>\n      <requestFiltering>\n        <fileExtensions allowUnlisted=\"true\">\n          <add fileExtension=\".db\" allowed=\"false\" />\n          <add fileExtension=\".sql\" allowed=\"false\" />\n          <add fileExtension=\".zip\" allowed=\"false\" />\n          <add fileExtension=\".db-journal\" allowed=\"false\" />\n          <add fileExtension=\".sqlite\" allowed=\"false\" />\n          <add fileExtension=\".sqlite3\" allowed=\"false\" />\n        </fileExtensions>\n        <hiddenSegments>\n          <add segment=\"logs\" />\n          <add segment=\"backup\" />\n        </hiddenSegments>\n      </requestFiltering>\n    </security>\n  </system.webServer>\n</configuration>\n",
            $this->root . '/uploads/.htaccess' => "# 禁止在 uploads 目录执行 PHP 等脚本\n<IfModule mod_php.c>\n    php_flag engine off\n</IfModule>\n<FilesMatch \"\\.(php|php[3457]|phtml|phar|pht|pl|py|jsp|sh|bat|cmd|cgi|asp|aspx)$\">\n    <IfModule mod_authz_core.c>\n        Require all denied\n    </IfModule>\n    <IfModule !mod_authz_core.c>\n        Order deny,allow\n        Deny from all\n    </IfModule>\n</FilesMatch>\n",
            $this->root . '/uploads/web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- uploads 安全加固：Rewrite 拦截脚本请求，静态资源正常访问 -->\n<configuration>\n  <system.webServer>\n    <!-- 1. 禁止目录浏览，防止 ?dir=2026 式遍历 -->\n    <directoryBrowse enabled=\"false\" />\n\n    <!-- 2. URL Rewrite 拦截上传目录内的脚本请求 -->\n    <rewrite>\n      <rules>\n        <rule name=\"BlockScriptsInUploads\" stopProcessing=\"true\">\n          <match url=\".*\" />\n          <conditions>\n            <add input=\"{REQUEST_FILENAME}\" pattern=\"\\.(php|php[3457]|phtml|phar|pht|asp|aspx|jsp|sh|bat|cmd|pl|py|cgi)\$\" />\n          </conditions>\n          <action type=\"CustomResponse\" statusCode=\"404\" statusReason=\"Not Found\" statusDescription=\"Not Found\" />\n        </rule>\n      </rules>\n    </rewrite>\n\n    <!-- 3. 安全响应头（与根目录保持一致） -->\n    <httpProtocol>\n      <customHeaders>\n        <add name=\"X-Content-Type-Options\" value=\"nosniff\" />\n      </customHeaders>\n    </httpProtocol>\n  </system.webServer>\n</configuration>\n",
        ];
        foreach ($protectFiles as $path => $content) {
            if (!file_exists($path)) {
                @file_put_contents($path, $content);
            }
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