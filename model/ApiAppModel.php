<?php
namespace model;

use qbcms\Core\Model;
use qbcms\Core\Database;

/**
 * 对外接口应用模型
 *
 * 承载「对外统一鉴权与接口限流」的两张自有表：
 *   - {PREFIX}api_apps        : 接口应用登记（app_key / app_secret / scope / rate_limit / status）
 *   - {PREFIX}api_rate_limits : 限流计数（app_key + ip + 分钟桶 唯一）
 *
 * 设计约束（沿用框架既有约定）：
 *   1. 只增表、不改既有表结构，不引入按版本号执行的迁移脚本；
 *   2. 建表 DDL 内联双语法（SQLite / MySQL），由 ensureTable() 幂等执行，
 *      与 Helper/Security.php 的 ensure_sensitive_word_hits_table() 同构；
 *   3. 表名 / 列名一律走框架白名单校验（Database::insert/update 已内置）。
 */
class ApiAppModel extends Model
{
    /** @var string 不含前缀的表名 */
    protected $table = 'api_apps';

    /** @var bool 建表只在本进程内做一次 */
    private static $tableEnsured = false;

    // ================================================================
    // 建表（幂等）
    // ================================================================

    /**
     * 确保 interface 相关表存在（双语法内联 DDL，失败不抛出以免阻断站点）
     */
    public function ensureTable()
    {
        if (self::$tableEnsured) {
            return;
        }
        self::$tableEnsured = true;

        $isMysql = defined('DB_TYPE') && strtolower(DB_TYPE) === 'mysql';

        try {
            $apps = $this->db->table('api_apps');
            if ($isMysql) {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$apps} (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `name` VARCHAR(100) NOT NULL DEFAULT '',
                    `app_key` VARCHAR(64) NOT NULL DEFAULT '',
                    `app_secret` VARCHAR(128) NOT NULL DEFAULT '',
                    `scope` TEXT,
                    `rate_limit` INT NOT NULL DEFAULT 60,
                    `status` TINYINT NOT NULL DEFAULT 1,
                    `remark` VARCHAR(255) NOT NULL DEFAULT '',
                    `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    `last_used_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    UNIQUE KEY `uk_api_apps_key` (`app_key`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$apps} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL DEFAULT '',
                    app_key TEXT NOT NULL DEFAULT '',
                    app_secret TEXT NOT NULL DEFAULT '',
                    scope TEXT,
                    rate_limit INTEGER NOT NULL DEFAULT 60,
                    status INTEGER NOT NULL DEFAULT 1,
                    remark TEXT NOT NULL DEFAULT '',
                    created_at INTEGER NOT NULL DEFAULT 0,
                    updated_at INTEGER NOT NULL DEFAULT 0,
                    last_used_at INTEGER NOT NULL DEFAULT 0
                )");
                try {
                    $this->db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uk_api_apps_key ON {$apps} (app_key)");
                } catch (\Throwable $e) { /* 索引已存在可忽略 */ }
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] ensure api_apps failed: ' . $e->getMessage());
        }

        try {
            $limits = $this->db->table('api_rate_limits');
            if ($isMysql) {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$limits} (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `app_key` VARCHAR(64) NOT NULL DEFAULT '',
                    `ip` VARCHAR(45) NOT NULL DEFAULT '',
                    `window_start` INT UNSIGNED NOT NULL DEFAULT 0,
                    `hits` INT UNSIGNED NOT NULL DEFAULT 0,
                    `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
                    UNIQUE KEY `uk_api_rate_bucket` (`app_key`, `ip`, `window_start`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } else {
                $this->db->exec("CREATE TABLE IF NOT EXISTS {$limits} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    app_key TEXT NOT NULL DEFAULT '',
                    ip TEXT NOT NULL DEFAULT '',
                    window_start INTEGER NOT NULL DEFAULT 0,
                    hits INTEGER NOT NULL DEFAULT 0,
                    updated_at INTEGER NOT NULL DEFAULT 0
                )");
                try {
                    $this->db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uk_api_rate_bucket ON {$limits} (app_key, ip, window_start)");
                } catch (\Throwable $e) { /* 索引已存在可忽略 */ }
            }
        } catch (\Throwable $e) {
            error_log('[QBCMS ApiApp] ensure api_rate_limits failed: ' . $e->getMessage());
        }
    }

    // ================================================================
    // 应用登记 CRUD
    // ================================================================

    /**
     * 全部应用（按 id 倒序）
     * @return array
     */
    public function getAll()
    {
        $this->ensureTable();
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->getTable() . ' ORDER BY id DESC'
        );
    }

    /**
     * 按主键查询（签名与基类 Model::findById($id, $fields = '*') 保持兼容）
     * @param int    $id
     * @param string $fields
     * @return array|null
     */
    public function findById($id, $fields = '*')
    {
        $this->ensureTable();
        $row = $this->find('id = ?', [(int)$id], $fields);
        return $row ?: null;
    }

    /**
     * 按 app_key 查询（鉴权用）
     * @param string $appKey
     * @return array|null
     */
    public function findByKey($appKey)
    {
        $this->ensureTable();
        $row = $this->db->fetch(
            'SELECT * FROM ' . $this->getTable() . ' WHERE app_key = ? LIMIT 1',
            [(string)$appKey]
        );
        return $row ?: null;
    }

    /**
     * 新增应用
     * @param array $data
     * @return int 新记录 id
     */
    public function createApp(array $data)
    {
        $this->ensureTable();
        return (int)$this->db->insert('api_apps', $data);
    }

    /**
     * 更新应用
     * @param int $id
     * @param array $data
     * @return int 影响行数
     */
    public function updateApp($id, array $data)
    {
        $this->ensureTable();
        return (int)$this->db->update('api_apps', $data, 'id = ?', [(int)$id]);
    }

    /**
     * 删除应用
     * @param int $id
     * @return int 影响行数
     */
    public function deleteApp($id)
    {
        $this->ensureTable();
        return (int)$this->db->delete('api_apps', 'id = ?', [(int)$id]);
    }

    /**
     * 记录最近调用时间
     * @param string $appKey
     */
    public function touchLastUsed($appKey)
    {
        try {
            $this->db->update('api_apps', ['last_used_at' => time()], 'app_key = ?', [(string)$appKey]);
        } catch (\Throwable $e) {
            // 统计信息失败不影响主流程
        }
    }

    /**
     * 生成随机 app_key / app_secret 对
     * @return array ['app_key' => string, 'app_secret' => string]
     */
    public static function generateCredentials()
    {
        return [
            'app_key'    => 'qb' . bin2hex(random_bytes(8)),
            'app_secret' => bin2hex(random_bytes(24)),
        ];
    }

    // ================================================================
    // 限流（分钟桶计数）
    // ================================================================

    /**
     * 命中一次限流桶并返回判定结果
     *
     * 并发策略：先 UPDATE 自增，影响行数为 0 说明桶不存在，则 INSERT；
     * INSERT 撞唯一索引（并发）时退化为再次 UPDATE，保证计数不丢。
     *
     * @param string $appKey 应用 key
     * @param string $ip     客户端 IP
     * @param int    $limit  每窗口允许次数
     * @param int    $window 窗口长度（秒），默认 60
     * @return array ['allowed' => bool, 'hits' => int, 'limit' => int, 'remaining' => int, 'retry_after' => int]
     */
    public function hitRate($appKey, $ip, $limit, $window = 60)
    {
        $this->ensureTable();
        $table  = $this->db->table('api_rate_limits');
        $now    = time();
        $window = max(1, (int)$window);
        $limit  = max(0, (int)$limit);
        $bucket = intdiv($now, $window) * $window;

        $affected = (int)$this->db->exec(
            "UPDATE {$table} SET hits = hits + 1, updated_at = ? WHERE app_key = ? AND ip = ? AND window_start = ?",
            [$now, (string)$appKey, (string)$ip, $bucket]
        );
        if ($affected === 0) {
            try {
                $this->db->exec(
                    "INSERT INTO {$table} (app_key, ip, window_start, hits, updated_at) VALUES (?, ?, ?, 1, ?)",
                    [(string)$appKey, (string)$ip, $bucket, $now]
                );
            } catch (\Throwable $e) {
                // 并发下唯一约束冲突：退化为自增
                $this->db->exec(
                    "UPDATE {$table} SET hits = hits + 1, updated_at = ? WHERE app_key = ? AND ip = ? AND window_start = ?",
                    [$now, (string)$appKey, (string)$ip, $bucket]
                );
            }
        }

        $row   = $this->db->fetch(
            "SELECT hits FROM {$table} WHERE app_key = ? AND ip = ? AND window_start = ? LIMIT 1",
            [(string)$appKey, (string)$ip, $bucket]
        );
        $hits  = $row ? (int)$row['hits'] : 1;
        $retry = max(0, ($bucket + $window) - $now);

        // 概率性清理过期桶（1/50 请求触发一次），避免表无限增长
        if (random_int(1, 50) === 1) {
            try {
                $this->db->exec("DELETE FROM {$table} WHERE window_start < ?", [$now - ($window * 10)]);
            } catch (\Throwable $e) { /* 清理失败可忽略 */ }
        }

        return [
            'allowed'     => $hits <= $limit,
            'hits'        => $hits,
            'limit'       => $limit,
            'remaining'   => max(0, $limit - $hits),
            'retry_after' => $retry,
        ];
    }
}