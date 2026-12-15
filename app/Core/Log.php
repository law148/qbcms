<?php
namespace qbcms\Core;

use qbcms\Core\Database;

/**
 * 日志记录器
 *
 * 统一管理后台操作日志的记录、查询和清理。
 * 根据后台配置的模块开关决定是否记录对应操作。
 *
 * 用法：
 *   \qbcms\Core\Log::record('article', 'add', $id, $title, $data);
 *   \qbcms\Core\Log::record('article', 'edit', $id, $title, $beforeData);
 *   \qbcms\Core\Log::record('login', 'login');
 */
class Log
{
    /**
     * 记录一条日志
     *
     * @param string $module    功能模块（article/category/comment/guestbook/topic/member/setting/admin/role/recycle/login）
     * @param string $action    操作类型（add/edit/delete/audit/login/logout/clear/restore）
     * @param int    $objectId  操作对象 ID（可选）
     * @param string $objectName 操作对象名称（可选）
     * @param array|string $objectData 操作前数据快照或操作详情（可选）
     * @param string $result    操作结果（可选，如"成功"/"失败：原因"）
     * @return int|false 新插入的日志 ID 或 false
     */
    public static function record($module, $action, $objectId = 0, $objectName = '', $objectData = null, $result = '')
    {
        // 检查该模块是否已启用日志记录
        if (!self::isModuleEnabled($module)) {
            return false;
        }

        $db = Database::getInstance();
        $prefix = DB_PREFIX;
        $table = $prefix . 'logs';

        // 获取当前管理员信息
        $adminId = 0;
        $adminUsername = '';
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!empty($_SESSION['admin_id'])) {
            $adminId = (int)$_SESSION['admin_id'];
            $adminUsername = $_SESSION['admin_username'] ?? '';
        }

        // 获取 IP
        $ip = self::getIp();

        // 数据序列化（如果配置了记录详细数据且不为空）
        $dataStr = null;
        if ($objectData !== null) {
            $recordData = self::shouldRecordData($module);
            if ($recordData) {
                if (is_array($objectData) || is_object($objectData)) {
                    $dataStr = json_encode($objectData, JSON_UNESCAPED_UNICODE);
                } else {
                    $dataStr = (string)$objectData;
                }
            }
        }

        $sql = "INSERT INTO {$table} (
            admin_id, admin_username, module, action,
            object_id, object_name, object_data, ip, result, create_time
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $params = [
            $adminId,
            $adminUsername,
            $module,
            $action,
            (int)$objectId,
            $objectName,
            $dataStr,
            $ip,
            $result,
            time(),
        ];

        try {
            $db->query($sql, $params);
            return (int)$db->getPdo()->lastInsertId();
        } catch (\Exception $e) {
            if (DEBUG_MODE) {
                error_log('Log record failed: ' . $e->getMessage());
            }
            return false;
        }
    }

    /**
     * 检查模块是否启用日志记录
     *
     * @param string $module 模块名
     * @return bool
     */
    public static function isModuleEnabled($module)
    {
        if (self::$moduleCache === null) {
            self::$moduleCache = [];
            try {
                $db = Database::getInstance();
                $rows = $db->fetchAll("SELECT module, enabled FROM " . $db->table('log_config'));
                foreach ($rows as $row) {
                    self::$moduleCache[$row['module']] = (int)$row['enabled'];
                }
            } catch (\Exception $e) {
                // 表不存在或查询失败时默认全部开启
            }
        }
        return (self::$moduleCache[$module] ?? 1) === 1;
    }

    /**
     * 检查模块是否配置记录详细数据
     *
     * @param string $module 模块名
     * @return bool
     */
    public static function shouldRecordData($module)
    {
        if (self::$dataCache === null) {
            self::$dataCache = [];
            try {
                $db = Database::getInstance();
                $rows = $db->fetchAll("SELECT module, record_data FROM " . $db->table('log_config'));
                foreach ($rows as $row) {
                    self::$dataCache[$row['module']] = (int)$row['record_data'];
                }
            } catch (\Exception $e) {
            }
        }
        return (self::$dataCache[$module] ?? 0) === 1;
    }

    /**
     * 获取客户端 IP
     *
     * @return string
     */
    public static function getIp()
    {
        $keys = ['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'];
        foreach ($keys as $key) {
            if (!empty($_SERVER[$key])) {
                $ip = $_SERVER[$key];
                if (strpos($ip, ',') !== false) {
                    $ips = explode(',', $ip);
                    $ip = trim($ips[0]);
                }
                // 简单过滤 IPv4
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $ip;
                }
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    return $ip;
                }
            }
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /**
     * 获取日志列表（支持筛选，默认排除已删除）
     *
     * @param array $filters 筛选条件 [module, action, admin_id, keyword, start_time, end_time]
     * @param int   $page    页码
     * @param int   $pageSize 每页条数
     * @param bool  $includeDeleted 是否包含已标记删除的日志（等保审计查询用，默认 false）
     * @return array [list, total, page, pageSize, totalPages]
     */
    public static function getList($filters = [], $page = 1, $pageSize = 20, $includeDeleted = false)
    {
        $db = Database::getInstance();
        $table = $db->table('logs');

        $where = '1=1';
        $params = [];

        if (!$includeDeleted) {
            $where .= ' AND is_deleted = 0';
        }

        if (!empty($filters['module'])) {
            $where .= ' AND module = ?';
            $params[] = $filters['module'];
        }
        if (!empty($filters['action'])) {
            $where .= ' AND action = ?';
            $params[] = $filters['action'];
        }
        if (!empty($filters['admin_id'])) {
            $where .= ' AND admin_id = ?';
            $params[] = (int)$filters['admin_id'];
        }
        if (!empty($filters['keyword'])) {
            $where .= ' AND (object_name LIKE ? OR admin_username LIKE ?)';
            $like = '%' . $filters['keyword'] . '%';
            $params[] = $like;
            $params[] = $like;
        }
        if (!empty($filters['start_time'])) {
            $where .= ' AND create_time >= ?';
            $params[] = (int)$filters['start_time'];
        }
        if (!empty($filters['end_time'])) {
            $where .= ' AND create_time <= ?';
            $params[] = (int)$filters['end_time'];
        }

        // 统计总数
        $total = (int)$db->fetchColumn("SELECT COUNT(*) FROM {$table} WHERE {$where}", $params);

        $offset = ($page - 1) * $pageSize;
        $sql = "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT {$offset}, {$pageSize}";
        $list = $db->fetchAll($sql, $params);

        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;

        return [
            'list'       => $list,
            'total'      => $total,
            'page'       => $page,
            'pageSize'   => $pageSize,
            'totalPages' => $totalPages,
        ];
    }

    /**
     * 获取单条日志详情
     *
     * @param int $id 日志 ID
     * @return array|null
     */
    public static function getById($id)
    {
        $db = Database::getInstance();
        $table = $db->table('logs');
        return $db->fetch("SELECT * FROM {$table} WHERE id = ? LIMIT 1", [(int)$id]);
    }

    /**
     * 标记删除单条日志（等保合规：审计记录不可物理删除）
     *
     * @param int $id 日志 ID
     * @return bool
     */
    public static function delete($id)
    {
        $db = Database::getInstance();
        $table = $db->table('logs');
        try {
            $db->query("UPDATE {$table} SET is_deleted = 1 WHERE id = ?", [(int)$id]);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 按条件批量标记删除日志（软删除）
     *
     * @param array $filters 同 getList
     * @return int 标记删除条数
     */
    public static function deleteByFilter($filters = [])
    {
        $db = Database::getInstance();
        $table = $db->table('logs');

        $where = 'is_deleted = 0';
        $params = [];

        if (!empty($filters['module'])) {
            $where .= ' AND module = ?';
            $params[] = $filters['module'];
        }
        if (!empty($filters['action'])) {
            $where .= ' AND action = ?';
            $params[] = $filters['action'];
        }
        if (!empty($filters['admin_id'])) {
            $where .= ' AND admin_id = ?';
            $params[] = (int)$filters['admin_id'];
        }
        if (!empty($filters['start_time'])) {
            $where .= ' AND create_time >= ?';
            $params[] = (int)$filters['start_time'];
        }
        if (!empty($filters['end_time'])) {
            $where .= ' AND create_time <= ?';
            $params[] = (int)$filters['end_time'];
        }

        try {
            $stmt = $db->query("UPDATE {$table} SET is_deleted = 1 WHERE {$where}", $params);
            return $stmt->rowCount();
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * 标记清空全部日志（软删除）
     * 等保合规：审计记录不可物理删除，仅做标记删除
     *
     * @return bool
     */
    public static function clearAll()
    {
        $db = Database::getInstance();
        $table = $db->table('logs');
        try {
            $db->query("UPDATE {$table} SET is_deleted = 1");
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 自动标记删除超过保留天数的日志（等保合规：软删除替代物理删除）
     *
     * @return int 标记删除条数
     */
    public static function autoClean()
    {
        $retentionDays = (int)site_config('log_retention_days', '90');
        if ($retentionDays <= 0) {
            return 0; // 0 表示永久保留
        }

        $expireTime = time() - ($retentionDays * 86400);
        return self::deleteByFilter(['end_time' => $expireTime]);
    }

    /**
     * 每日最多执行一次的自动清理（无 Cron 也能生效）
     *
     * 用 cache 目录的时间戳做节流标记：后台控制台首次访问触发，24 小时内不重复执行。
     * 有外部计划任务时可直接调用 autoClean()，二者互不冲突。
     *
     * @return int 本次标记删除条数
     */
    public static function runDailyCleanup()
    {
        $dir = defined('CACHE_PATH') ? CACHE_PATH : sys_get_temp_dir();
        $marker = rtrim($dir, '/\\') . '/log_cleanup.stamp';
        $last = is_file($marker) ? (int)@file_get_contents($marker) : 0;
        if ($last > 0 && (time() - $last) < 86400) {
            return 0;
        }
        @file_put_contents($marker, (string)time());
        $cleaned = self::autoClean();
        // N1：敏感词命中日志同样按保留天数清理（函数在 Helper/Security.php，缺失时跳过）
        if (function_exists('prune_sensitive_word_hits')) {
            prune_sensitive_word_hits(90);
        }
        return $cleaned;
    }

    /**
     * 恢复已标记删除的单条日志（仅超级管理员可执行）
     *
     * @param int $id 日志 ID
     * @return bool
     */
    public static function restore($id)
    {
        $db = Database::getInstance();
        $table = $db->table('logs');
        try {
            $db->query("UPDATE {$table} SET is_deleted = 0 WHERE id = ?", [(int)$id]);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 等保审计：获取包含已删除日志的完整列表（含删除标记）
     *
     * @param array $filters 筛选条件
     * @param int   $page    页码
     * @param int   $pageSize 每页条数
     * @return array
     */
    public static function getAuditList($filters = [], $page = 1, $pageSize = 20)
    {
        return self::getList($filters, $page, $pageSize, true);
    }

    /**
     * 获取所有日志模块配置
     *
     * @return array
     */
    public static function getModuleConfig()
    {
        $db = Database::getInstance();
        try {
            return $db->fetchAll("SELECT * FROM " . $db->table('log_config') . " ORDER BY module");
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * 更新模块日志配置
     *
     * @param string $module 模块名
     * @param int    $enabled 是否启用（1/0）
     * @param int    $recordData 是否记录详细数据（1/0）
     * @return bool
     */
    public static function setModuleConfig($module, $enabled, $recordData = null)
    {
        $db = Database::getInstance();
        $table = $db->table('log_config');
        try {
            $existing = $db->fetch("SELECT id FROM {$table} WHERE module = ? LIMIT 1", [$module]);
            if ($existing) {
                $fields = ['enabled' => (int)$enabled];
                if ($recordData !== null) {
                    $fields['record_data'] = (int)$recordData;
                }
                $setParts = [];
                $params = [];
                foreach ($fields as $k => $v) {
                    $setParts[] = "{$k} = ?";
                    $params[] = $v;
                }
                $params[] = $module;
                $db->query("UPDATE {$table} SET " . implode(', ', $setParts) . " WHERE module = ?", $params);
            } else {
                $db->query("INSERT INTO {$table} (module, enabled, record_data, create_time) VALUES (?, ?, ?, ?)", [
                    $module, (int)$enabled, $recordData !== null ? (int)$recordData : 0, time()
                ]);
            }
            // 清除静态缓存
            self::$moduleCache = null;
            self::$dataCache = null;
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /** @var array 模块启用缓存 */
    private static $moduleCache = null;
    /** @var array 数据记录缓存 */
    private static $dataCache = null;
}
