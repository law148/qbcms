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
