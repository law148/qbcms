<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 数据库备份与恢复控制器（支持 SQLite / MySQL）
 *
 * 功能：
 * - index:   备份列表页（显示已有备份，支持下载/删除/恢复）
 * - create:  执行备份（Ajax/POST）
 * - restore: 执行恢复（POST，带二次确认）
 * - delete:  删除指定备份文件（POST）
 * - download:下载备份文件
 */
class DatabaseBackupController extends Controller
{
    /** 数据库源文件路径（SQLite 用） */
    private $dbPath;
    /** 备份文件存放目录 */
    private $backupDir;
    /** 保留最大备份数量 */
    private $maxBackups = 10;
    /** 当前数据库类型 sqlite / mysql */
    private $dbType;

    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
        // 不依赖 ROOT_PATH 常量，避免未定义警告；直接通过 __DIR__ 计算项目根目录
        $root = dirname(__DIR__, 2);
        $this->dbType    = defined('DB_TYPE') ? DB_TYPE : 'sqlite';
        $this->dbPath    = defined('DB_SQLITE_PATH') ? DB_SQLITE_PATH : $this->normalizePath($root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'qbcms.db');
        $this->backupDir = $this->normalizePath($root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'backup');
    }

    /**
     * 备份列表页
     */
    public function index() {
        if (!$this->hasPermission('database_backup')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $backups = $this->getBackupList();
        $dbInfo  = $this->getDbInfo();

        $this->adminDisplay('database_backup_index', [
            'backups'    => $backups,
            'dbInfo'     => $dbInfo,
            'dbType'     => $this->dbType,
            'backupDir'  => $this->displayPath($this->backupDir),
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 执行备份（POST / Ajax）
     */
    public function create() {
        if (!$this->hasPermission('database_backup')) {
            $this->json(['success' => false, 'message' => '无权限执行备份操作']);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '非法请求']);
            return;
        }

        // 确保备份目录存在
        if (!is_dir($this->backupDir)) {
            if (!mkdir($this->backupDir, 0755, true)) {
                $this->json(['success' => false, 'message' => '创建备份目录失败']);
                return;
            }
        }

        if ($this->dbType === 'sqlite') {
            $result = $this->backupSQLite();
        } else {
            $result = $this->backupMySQL();
        }

        if (!empty($result['success'])) {
            $this->cleanupOldBackups();
        }

        $this->json($result);
    }

    /**
     * 执行恢复（POST）
     */
    public function restore() {
        if (!$this->hasPermission('database_backup')) {
            $this->json(['success' => false, 'message' => '无权限执行恢复操作']);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '非法请求']);
            return;
        }

        $filename = input('filename', '', 'post');
        $filePath = $this->resolveBackupPath($filename);

        if ($filePath === false) {
            $this->json(['success' => false, 'message' => '备份文件不存在或路径非法']);
            return;
        }

        if ($this->dbType === 'sqlite') {
            $result = $this->restoreSQLite($filePath);
        } else {
            $result = $this->restoreMySQL($filePath);
        }

        if (!empty($result['success'])) {
            $this->clearTemplateCache();
        }

        $this->json($result);
    }

    /**
     * 删除备份文件（POST）
     */
    public function delete() {
        if (!$this->hasPermission('database_backup')) {
            $this->json(['success' => false, 'message' => '无权限执行删除操作']);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '非法请求']);
            return;
        }

        $filename = input('filename', '', 'post');
        $filePath = $this->resolveBackupPath($filename);

        if ($filePath === false) {
            $this->json(['success' => false, 'message' => '备份文件不存在或路径非法']);
            return;
        }

        if (!unlink($filePath)) {
            $this->json(['success' => false, 'message' => '删除失败']);
            return;
        }

        $this->json(['success' => true, 'message' => '删除成功']);
    }

    /**
     * 下载备份文件
     */
    public function download() {
        if (!$this->hasPermission('database_backup')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $filename = input('filename', '', 'get');
        $filePath = $this->resolveBackupPath($filename);

        if ($filePath === false) {
            http_response_code(404);
            echo '文件不存在';
            return;
        }

        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($filePath));
        header('Cache-Control: no-cache, must-revalidate');

        readfile($filePath);
        exit;
    }

    /* ==================== 私有方法 ==================== */

    /**
     * 统一路径分隔符为当前系统风格，避免 Windows 下混用 `/`
     */
    private function normalizePath($path) {
        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /**
     * 路径转为页面显示格式：截断项目根目录前缀，保留 Windows 反斜杠风格
     * 不在页面暴露服务器完整物理路径
     */
    private function displayPath($path) {
        $root = dirname(__DIR__, 2);
        // 先把混用的正斜杠统一为反斜杠，再截断根目录前缀
        $normalized = str_replace('/', '\\', $path);
        $display = str_replace($root . '\\', '', $normalized);
        return $display;
    }

    /**
     * 获取当前数据库信息（视图展示用）
     */
    private function getDbInfo() {
        if ($this->dbType === 'sqlite') {
            return [
                'type'    => 'SQLite',
                'name'    => $this->displayPath($this->dbPath),
                'size'    => file_exists($this->dbPath) ? $this->formatSize(filesize($this->dbPath)) : '未知',
            ];
        }

        return [
            'type'    => 'MySQL',
            'host'    => defined('DB_HOST') ? DB_HOST : '未配置',
            'port'    => defined('DB_PORT') ? DB_PORT : '3306',
            'dbname'  => defined('DB_NAME') ? DB_NAME : '未配置',
            'user'    => defined('DB_USER') ? DB_USER : '未配置',
            'charset' => defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4',
        ];
    }

    /**
     * SQLite 备份：复制 .db 文件
     */
    private function backupSQLite() {
        // 验证源文件存在
        if (!file_exists($this->dbPath)) {
            return ['success' => false, 'message' => '数据库文件不存在'];
        }

        $filename   = 'qbcms_' . date('Ymd_His') . '_' . substr(md5(uniqid()), 0, 6) . '.db';
        $backupPath = $this->backupDir . DIRECTORY_SEPARATOR . $filename;

        if (!copy($this->dbPath, $backupPath)) {
            return ['success' => false, 'message' => '备份文件复制失败'];
        }

        return [
            'success'  => true,
            'message'  => '备份成功',
            'filename' => $filename,
            'size'     => $this->formatSize(filesize($backupPath)),
            'time'     => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * MySQL 备份：纯 PHP 实现（兼容 disable_functions 禁用 exec/shell_exec 的环境）
     */
    private function backupMySQL() {
        $dbname = defined('DB_NAME') ? DB_NAME : '';
        if (empty($dbname)) {
            return ['success' => false, 'message' => '数据库名称未配置'];
        }

        $filename   = 'qbcms_' . date('Ymd_His') . '_' . substr(md5(uniqid()), 0, 6) . '.sql';
        $backupPath = $this->backupDir . DIRECTORY_SEPARATOR . $filename;

        try {
            // 获取独立 PDO 实例用于 quote()
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                defined('DB_HOST') ? DB_HOST : '127.0.0.1',
                defined('DB_PORT') ? DB_PORT : '3306',
                $dbname,
                defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4'
            );
            $pdo = new \PDO($dsn, defined('DB_USER') ? DB_USER : '', defined('DB_PASS') ? DB_PASS : '');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

            $fp = fopen($backupPath, 'w');
            if (!$fp) {
                return ['success' => false, 'message' => '无法创建备份文件（目录不可写）'];
            }

            // 文件头
            fwrite($fp, "-- qbcms MySQL Backup\n");
            fwrite($fp, "-- Generated: " . date('Y-m-d H:i:s') . "\n");
            fwrite($fp, "-- Database: {$dbname}\n\n");
            fwrite($fp, "SET FOREIGN_KEY_CHECKS=0;\n");
            fwrite($fp, "SET NAMES utf8mb4;\n\n");

            // 获取所有表
            $tablesStmt = $pdo->query("SHOW TABLES");
            $tables = $tablesStmt->fetchAll(\PDO::FETCH_NUM);
            $keyIdx = 0; // SHOW TABLES 只返回一列

            foreach ($tables as $tableRow) {
                $tableName = $tableRow[$keyIdx];

                // CREATE TABLE
                $createStmt = $pdo->query("SHOW CREATE TABLE `{$tableName}`");
                $createRow  = $createStmt->fetch(\PDO::FETCH_ASSOC);
                $createSql  = $createRow['Create Table'] ?? '';

                if ($createSql) {
                    fwrite($fp, "DROP TABLE IF EXISTS `{$tableName}`;\n");
                    fwrite($fp, $createSql . ";\n\n");
                }

                // 表数据
                $dataStmt = $pdo->query("SELECT * FROM `{$tableName}`");
                $rows     = $dataStmt->fetchAll(\PDO::FETCH_ASSOC);

                if (!empty($rows)) {
                    $columns = array_keys($rows[0]);
                    $colStr  = '`' . implode('`, `', $columns) . '`';
                    $batchSize = 100;
                    $totalRows = count($rows);

                    for ($i = 0; $i < $totalRows; $i += $batchSize) {
                        $batch = array_slice($rows, $i, $batchSize);
                        $values = [];
                        foreach ($batch as $row) {
                            $rowVals = [];
                            foreach ($row as $val) {
                                if ($val === null) {
                                    $rowVals[] = 'NULL';
                                } else {
                                    $rowVals[] = $pdo->quote($val);
                                }
                            }
                            $values[] = '(' . implode(', ', $rowVals) . ')';
                        }
                        if (!empty($values)) {
                            fwrite($fp, "INSERT INTO `{$tableName}` ({$colStr}) VALUES\n");
                            fwrite($fp, implode(",\n", $values) . ";\n\n");
                        }
                    }
                }
            }

            fwrite($fp, "SET FOREIGN_KEY_CHECKS=1;\n");
            fclose($fp);

            return [
                'success'  => true,
                'message'  => '备份成功',
                'filename' => $filename,
                'size'     => $this->formatSize(filesize($backupPath)),
                'time'     => date('Y-m-d H:i:s'),
            ];
        } catch (\Exception $e) {
            @unlink($backupPath);
            return ['success' => false, 'message' => '备份失败: ' . $e->getMessage()];
        }
    }

    /**
     * SQLite 恢复：文件替换
     */
    private function restoreSQLite($filePath) {
        $tmpBackup = $this->dbPath . '.restore_' . time() . '.bak';
        if (!copy($this->dbPath, $tmpBackup)) {
            return ['success' => false, 'message' => '创建临时备份失败，恢复已取消'];
        }

        if (!copy($filePath, $this->dbPath)) {
            @copy($tmpBackup, $this->dbPath);
            @unlink($tmpBackup);
            return ['success' => false, 'message' => '恢复失败，已尝试回退到原数据库'];
        }

        @unlink($tmpBackup);
        return ['success' => true, 'message' => '数据库恢复成功，模板缓存已清除'];
    }

    /**
     * MySQL 恢复：纯 PHP 逐行执行 SQL（兼容 disable_functions 禁用 exec 的环境）
     */
    private function restoreMySQL($filePath) {
        $dbname = defined('DB_NAME') ? DB_NAME : '';
        if (empty($dbname)) {
            return ['success' => false, 'message' => '数据库名称未配置'];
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

            $sql = file_get_contents($filePath);
            if ($sql === false) {
                return ['success' => false, 'message' => '无法读取备份文件'];
            }

            // M-03：复用插件安装器的 SQL 切分器（识别引号、注释与 MySQL 条件注释，
            // 避免字符串/注释里的分号把一条语句截断导致恢复中断）
            $lines = \qbcms\Core\PluginManager::splitSqlStatements($sql);
            foreach ($lines as $stmt) {
                $stmt = trim($stmt);
                if ($stmt === '') {
                    continue;
                }
                $pdo->exec($stmt);
            }

            return ['success' => true, 'message' => '数据库恢复成功，模板缓存已清除'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => '恢复失败: ' . $e->getMessage()];
        }
    }

    /**
     * 获取备份文件列表（按时间倒序）
     */
    private function getBackupList() {
        if (!is_dir($this->backupDir)) {
            return [];
        }

        $ext = ($this->dbType === 'sqlite') ? '.db' : '.sql';
        $files = [];
        $dh = opendir($this->backupDir);
        if (!$dh) return [];

        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..' || substr($entry, -strlen($ext)) !== $ext) {
                continue;
            }
            $path = $this->backupDir . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($path)) continue;

            $files[] = [
                'filename' => $entry,
                'size'     => $this->formatSize(filesize($path)),
                'bytes'    => filesize($path),
                'mtime'    => filemtime($path),
                'time'     => date('Y-m-d H:i:s', filemtime($path)),
            ];
        }
        closedir($dh);

        usort($files, function($a, $b) {
            return $b['mtime'] - $a['mtime'];
        });

        return $files;
    }

    /**
     * 清理超期备份，保留最近 N 个
     */
    private function cleanupOldBackups() {
        $backups = $this->getBackupList();
        if (count($backups) <= $this->maxBackups) {
            return;
        }

        $toDelete = array_slice($backups, $this->maxBackups);
        foreach ($toDelete as $item) {
            @unlink($this->backupDir . DIRECTORY_SEPARATOR . $item['filename']);
        }
    }

    /**
     * 验证并解析备份文件路径（防目录遍历）
     */
    private function resolveBackupPath($filename) {
        if (empty($filename)) {
            return false;
        }

        $ext = ($this->dbType === 'sqlite') ? '.db' : '.sql';
        $pattern = '/^qbcms_\d{8}_\d{6}_[a-f0-9]{6}' . preg_quote($ext, '/') . '$/';
        if (!preg_match($pattern, $filename)) {
            return false;
        }

        $path = realpath($this->backupDir . DIRECTORY_SEPARATOR . $filename);
        if ($path === false) {
            return false;
        }
        $realBackupDir = realpath($this->backupDir);
        // L5 修复：严格前缀匹配（含分隔符），防止目录穿越
        if ($realBackupDir === false || ($path !== $realBackupDir && strpos($path, $realBackupDir . DIRECTORY_SEPARATOR) !== 0)) {
            return false;
        }
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }
        return $path;
    }

    /**
     * 格式化文件大小
     */
    private function formatSize($bytes) {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 2) . ' KB';
        }
        return $bytes . ' B';
    }

    /**
     * 清除模板缓存
     */
    private function clearTemplateCache() {
        $cacheDir = defined('CACHE_PATH') ? CACHE_PATH : (dirname(__DIR__, 2) . '/cache');
        if (!is_dir($cacheDir)) return;

        $dh = opendir($cacheDir);
        if (!$dh) return;

        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $cacheDir . '/' . $entry;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        closedir($dh);
    }
}
