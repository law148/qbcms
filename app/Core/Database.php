<?php
namespace qbcms\Core;

use PDO;
use PDOException;

/**
 * 数据库抽象层
 * 基于 PDO，支持 MySQL 和 SQLite
 * 
 * 使用方式：
 * $db = Database::getInstance();
 * $rows = $db->fetchAll("SELECT * FROM table WHERE id = ?", [$id]);
 */
class Database
{
    private static $instance = null;
    private $pdo;
    private $prefix;

    /**
     * 单例获取
     */
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * 构造函数，根据配置连接数据库
     */
    private function __construct() {
        $this->prefix = DB_PREFIX;

        try {
            if (DB_TYPE === 'sqlite') {
                $path = DB_SQLITE_PATH;
                $dir = dirname($path);
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
$this->pdo = new PDO('sqlite:' . $path);
                $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                // SQLite 并发优化：默认关闭，由站点设置 sqlite_wal 开启。
                // 这里直接查 settings 表（不经 site_config），避免构造器与配置读取互相递归；
                // 旧库/只读介质或不支持 WAL 的版本一律静默跳过，不影响主流程。
                try {
                    $wal     = $this->pdo->query("SELECT value FROM " . $this->prefix . "settings WHERE name = 'sqlite_wal'")->fetchColumn();
                    $journal = strtolower((string)$this->pdo->query('PRAGMA journal_mode')->fetchColumn());
                    // 默认开启：未写入 sqlite_wal 的旧库按开启处理（并发写入减少 database is locked），显式写 '0' 才关闭
                    $walOn = ($wal === false || $wal === null || (string)$wal === '1');
                    if ($walOn) {
                        // 已是 WAL 时不重复切换（切换需独占锁，成本高）
                        if ($journal !== 'wal') {
                            $this->pdo->query('PRAGMA journal_mode = WAL');
                        }
                        $this->pdo->query('PRAGMA busy_timeout = 5000');
                        $this->pdo->query('PRAGMA synchronous = NORMAL');
                    } elseif ($journal === 'wal') {
                        // 开关关闭后回退默认日志模式，避免继续残留 -wal/-shm
                        $this->pdo->exec('PRAGMA journal_mode = DELETE');
                    }
                } catch (\Throwable $e) {
                    // 表不存在或介质只读：保持默认日志模式
                }
            } else {
                $dsn = sprintf(
                    'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                    DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
                );
$this->pdo = new PDO($dsn, DB_USER, DB_PASS);
                $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
                // L1 修复：显式关闭模拟预处理，让参数化查询真正下推到 MySQL 服务端
                $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
            }
        } catch (PDOException $e) {
            if (DEBUG_MODE) {
                die('数据库连接失败: ' . $e->getMessage());
            }
            die('数据库连接失败，请检查 config.php 配置');
        }
    }

    /**
     * 获取表名（含前缀）
     */
    public function table($name) {
        return $this->prefix . $name;
    }

    /**
     * 执行查询，返回 PDOStatement
     */
    public function query($sql, $params = []) {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

/**
     * 执行写操作 SQL（INSERT/UPDATE/DELETE/DDL），返回影响行数或执行结果
     */
    public function exec($sql, $params = []) {
        return $this->query($sql, $params)->rowCount();
    }

    /**
     * 查询单行
     */
    public function fetch($sql, $params = []) {
        return $this->query($sql, $params)->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * 查询多行
     */
    public function fetchAll($sql, $params = []) {
        return $this->query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 查询单个值
     */
    public function fetchColumn($sql, $params = []) {
        return $this->query($sql, $params)->fetchColumn();
    }

    /**
     * 插入数据
     * @param string $table 表名（不含前缀）
     * @param array $data 键值对
     * @return int 最后插入的 ID
     */
public function insert($table, $data) {
        $table = $this->table($table);
        // L7 修复：字段名白名单校验，防止键名注入（框架级约束）
        foreach (array_keys($data) as $field) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string)$field)) {
                throw new \InvalidArgumentException('非法字段名: ' . $field);
            }
        }
        $fields = array_keys($data);
        $placeholders = array_fill(0, count($fields), '?');
        $sql = "INSERT INTO {$table} (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
        $this->query($sql, array_values($data));
        return $this->pdo->lastInsertId();
    }

    /**
     * 更新数据
     * @param string $table 表名（不含前缀）
     * @param array $data 键值对
     * @param string $where 条件
     * @param array $whereParams 条件参数
     * @return int 影响行数
     */
public function update($table, $data, $where, $whereParams = []) {
        $table = $this->table($table);
        // L7 修复：字段名白名单校验，防止键名注入（框架级约束）
        foreach (array_keys($data) as $field) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string)$field)) {
                throw new \InvalidArgumentException('非法字段名: ' . $field);
            }
        }
        $setParts = [];
        foreach (array_keys($data) as $field) {
            $setParts[] = "{$field} = ?";
        }
        $sql = "UPDATE {$table} SET " . implode(', ', $setParts) . " WHERE {$where}";
        $params = array_merge(array_values($data), $whereParams);
        return $this->query($sql, $params)->rowCount();
    }

    /**
     * 删除数据
     */
    public function delete($table, $where, $whereParams = []) {
        $table = $this->table($table);
        $sql = "DELETE FROM {$table} WHERE {$where}";
        return $this->query($sql, $whereParams)->rowCount();
    }

    /**
     * 统计行数
     */
    public function count($table, $where = '1=1', $whereParams = []) {
        $table = $this->table($table);
        $sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
        return (int)$this->fetchColumn($sql, $whereParams);
    }

    /**
     * 获取原始 PDO 对象
     */
    public function getPdo() {
        return $this->pdo;
    }

    /**
     * 获取表前缀
     */
    public function getPrefix() {
        return $this->prefix;
    }
}
