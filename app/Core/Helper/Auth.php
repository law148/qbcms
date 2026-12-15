<?php
/**
 * Auth.php
 * 会员认证、权限检查、Session管理、登录防爆破
 */

// ===== 会员认证辅助函数 =====

/**
 * 判断会员是否已登录
 * @return bool
 */
function member_is_logged_in() {
    ensure_session();
    if (empty($_SESSION['member_id'])) {
        return false;
    }

    // v1.11.0：请求内静态缓存。本函数在模板渲染、缓存后缀、多个列表标签中被反复调用，
    // 每次回查会员状态会把查询数成倍放大；按会员 ID 缓存一次即可，登录/登出切换 ID 时自动失效。
    static $statusCache = [];
    $memberId = (int)$_SESSION['member_id'];
    if (isset($statusCache[$memberId])) {
        return $statusCache[$memberId];
    }

    // B4：回查数据库 status，账号被禁用/删除后旧登录态立即失效
    $db = \qbcms\Core\Database::getInstance();
    $memberTable = $db->table('members');
    $status = $db->fetchColumn(
        "SELECT status FROM {$memberTable} WHERE id = ?",
        [(int)$_SESSION['member_id']]
    );
    if ($status === false || $status === null || (int)$status !== 1) {
        foreach ($_SESSION as $key => $value) {
            if (strpos($key, 'member_') === 0) {
                unset($_SESSION[$key]);
            }
        }
        $statusCache[$memberId] = false;
        return false;
    }

    $statusCache[$memberId] = true;
    return true;
}

/**
 * 获取当前登录会员信息（从 Session）
 * @return array|null
 */
function member_current() {
    // B4 联动：禁用/删除的会员立即失效，返回 null
    if (!member_is_logged_in()) {
        return null;
    }

    // 兼容旧 session：权限未加载或为空时从数据库补全
    $permsEmpty = !isset($_SESSION['member_permissions']) || (is_array($_SESSION['member_permissions']) && empty($_SESSION['member_permissions']));
    if ($permsEmpty) {
        $db = \qbcms\Core\Database::getInstance();
        $roleId = (int)($_SESSION['member_role_id'] ?? 0);
        // 旧 session 可能没有 role_id，从会员表补查
        if ($roleId <= 0) {
            $memberRow = $db->fetch(
                'SELECT role_id FROM ' . $db->table('members') . ' WHERE id = ?',
                [(int)$_SESSION['member_id']]
            );
            if ($memberRow && !empty($memberRow['role_id'])) {
                $roleId = (int)$memberRow['role_id'];
                $_SESSION['member_role_id'] = $roleId;
            }
        }
        if ($roleId > 0) {
            $role = $db->fetch(
                'SELECT name, permissions FROM ' . $db->table('member_roles') . ' WHERE id = ?',
                [$roleId]
            );
            if ($role) {
                $_SESSION['member_permissions'] = \model\MemberRoleModel::parsePermissions($role['permissions'] ?? '');
                $_SESSION['member_role_name'] = $role['name'] ?? '';
            }
        }
    }

    return [
        'id'           => $_SESSION['member_id'],
        'username'     => $_SESSION['member_username'] ?? '',
        'display_name' => $_SESSION['member_display_name'] ?? '',
        'email'        => $_SESSION['member_email'] ?? '',
        'avatar'       => $_SESSION['member_avatar'] ?? '',
        'gender'       => $_SESSION['member_gender'] ?? 0,
        'address'      => $_SESSION['member_address'] ?? '',
        'role_id'      => $_SESSION['member_role_id'] ?? 0,
        'role_name'    => $_SESSION['member_role_name'] ?? '',
    ];
}

/**
 * 检查当前会员是否拥有指定前台权限
 * @param string $permKey 权限键名（如 'comment', 'contribution'）
 * @return bool
 */
function member_has_permission($permKey) {
    ensure_session();

    // 兼容旧 session：权限未加载或为空时从数据库补全
    $permsEmpty = !isset($_SESSION['member_permissions']) || (is_array($_SESSION['member_permissions']) && empty($_SESSION['member_permissions']));
    if ($permsEmpty && !empty($_SESSION['member_id'])) {
        $db = \qbcms\Core\Database::getInstance();
        $roleId = (int)($_SESSION['member_role_id'] ?? 0);
        if ($roleId <= 0) {
            $memberRow = $db->fetch(
                'SELECT role_id FROM ' . $db->table('members') . ' WHERE id = ?',
                [(int)$_SESSION['member_id']]
            );
            if ($memberRow && !empty($memberRow['role_id'])) {
                $roleId = (int)$memberRow['role_id'];
                $_SESSION['member_role_id'] = $roleId;
            }
        }
        if ($roleId > 0) {
            $role = $db->fetch(
                'SELECT name, permissions FROM ' . $db->table('member_roles') . ' WHERE id = ?',
                [$roleId]
            );
            if ($role) {
                $_SESSION['member_permissions'] = \model\MemberRoleModel::parsePermissions($role['permissions'] ?? '');
                $_SESSION['member_role_name'] = $role['name'] ?? '';
            }
        }
    }

    $perms = $_SESSION['member_permissions'] ?? [];
    return in_array('*', $perms) || in_array($permKey, $perms);
}

/**
 * 设置会员登录 Session（含角色权限）
 * @param array $member 会员数据（含 id, username, display_name, email, role_id, role_name, role_permissions）
 */
function member_set_session($member) {
    ensure_session();
    $_SESSION['member_id']           = $member['id'];
    $_SESSION['member_username']     = $member['username'];
    $_SESSION['member_display_name'] = $member['display_name'] ?? $member['username'];
    $_SESSION['member_email']        = $member['email'] ?? '';
    $_SESSION['member_avatar']       = $member['avatar'] ?? '';
    $_SESSION['member_gender']       = $member['gender'] ?? 0;
    $_SESSION['member_address']      = $member['address'] ?? '';
    // 角色权限
    $_SESSION['member_role_id']      = $member['role_id'] ?? 0;
    $_SESSION['member_role_name']    = $member['role_name'] ?? '';
    $rolePerms = $member['role_permissions'] ?? '';
    $_SESSION['member_permissions'] = \model\MemberRoleModel::parsePermissions($rolePerms);
}

/**
 * 清除会员登录 Session
 */
function member_clear_session() {
    ensure_session();
    unset($_SESSION['member_id']);
    unset($_SESSION['member_username']);
    unset($_SESSION['member_display_name']);
    unset($_SESSION['member_email']);
    unset($_SESSION['member_avatar']);
    unset($_SESSION['member_gender']);
    unset($_SESSION['member_address']);
    unset($_SESSION['member_role_id']);
    unset($_SESSION['member_role_name']);
    unset($_SESSION['member_permissions']);
    unset($_SESSION['member_avatar']);
    unset($_SESSION['member_gender']);
    unset($_SESSION['member_address']);
    unset($_SESSION['member_role_id']);
    unset($_SESSION['member_role_name']);
    unset($_SESSION['member_permissions']);
}

/**
 * 清除后台管理员登录态（只清 admin_* 键，不销毁整个会话）
 *
 * 前台会员与后台管理员可能共用同一个 PHP 会话（同一 PHPSESSID、同一会话目录、同一文件），
 * 直接 session_destroy() 会把会员的 member_* 一并删除，表现为「后台退出登录或空闲超时后，
 * 前台会员同时掉线」。这里只移除后台身份键，共用会话中的会员身份保持不动。
 */
function admin_clear_session() {
    ensure_session();
    foreach (array_keys($_SESSION) as $key) {
        if (strpos((string)$key, 'admin_') === 0) {
            unset($_SESSION[$key]);
        }
    }
}

// ===== 登录防爆破辅助函数 =====

/**
 * 登录失败记录表自动建表（运行库无此表时兜底，与 install SQL 结构一致）
 * @return void
 */
function ensure_login_attempts_table() {
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;
    $db = \qbcms\Core\Database::getInstance();
    $table = $db->table('login_attempts');

    if (defined('DB_TYPE') && DB_TYPE === 'mysql') {
        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `scene` VARCHAR(20) NOT NULL,
            `identity` VARCHAR(100) NOT NULL,
            `ip` VARCHAR(45),
            `attempts` INT UNSIGNED DEFAULT 0,
            `first_fail_time` INT UNSIGNED DEFAULT 0,
            `locked_until` INT UNSIGNED DEFAULT 0,
            `update_time` INT UNSIGNED DEFAULT 0,
            UNIQUE KEY `ukey_scene_identity` (`scene`, `identity`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    } else {
        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            scene TEXT NOT NULL,
            identity TEXT NOT NULL,
            ip TEXT,
            attempts INTEGER DEFAULT 0,
            first_fail_time INTEGER DEFAULT 0,
            locked_until INTEGER DEFAULT 0,
            update_time INTEGER DEFAULT 0
        )";
    }

    try {
        $db->exec($sql);
        if (!defined('DB_TYPE') || DB_TYPE !== 'mysql') {
            $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS {$table}_ukey ON {$table}(scene, identity)");
        }
    } catch (\Throwable $e) {
        // 忽略：可能为 MySQL 环境表已存在，或索引已存在
    }
}

/**
 * 检查登录是否被锁定
 * @param string $scene    场景标识（admin / member）
 * @param string $identity 身份标识（用户名小写或邮箱）
 * @return int 剩余锁定秒数（0 表示未锁定）
 */
function login_attempt_lock_remaining($scene, $identity) {
    ensure_login_attempts_table();
    $db = \qbcms\Core\Database::getInstance();
    $now = time();
    $row = $db->fetch(
        "SELECT attempts, first_fail_time, locked_until FROM " . $db->table('login_attempts') . " WHERE scene = ? AND identity = ?",
        [$scene, $identity]
    );
    if (!$row) return 0;
    if ((int)$row['locked_until'] > $now) {
        return (int)$row['locked_until'] - $now;
    }
    // 15 分钟窗口内失败达 5 次则锁定 30 分钟
    if ((int)$row['attempts'] >= 5 && (int)$row['first_fail_time'] > 0 && ($now - (int)$row['first_fail_time']) <= 900) {
        $lockUntil = $now + 1800;
        $db->exec(
            "UPDATE " . $db->table('login_attempts') . " SET locked_until = ?, update_time = ? WHERE scene = ? AND identity = ?",
            [$lockUntil, $now, $scene, $identity]
        );
        return 1800;
    }
    return 0;
}

/**
 * 记录一次登录失败（窗口 15 分钟内失败 5 次触发锁定 30 分钟）
 * @param string $scene    场景标识（admin / member）
 * @param string $identity 身份标识（用户名小写或邮箱）
 * @param string $ip       客户端 IP
 * @return void
 */
function login_attempt_fail($scene, $identity, $ip = '') {
    ensure_login_attempts_table();
    $db = \qbcms\Core\Database::getInstance();
    $table = $db->table('login_attempts');
    $now = time();
    $row = $db->fetch("SELECT id, attempts, first_fail_time FROM {$table} WHERE scene = ? AND identity = ?", [$scene, $identity]);
    if ($row) {
        $attempts = (int)$row['attempts'] + 1;
        $firstFail = (int)$row['first_fail_time'];
        // 超过窗口则重新计数
        if ($firstFail === 0 || ($now - $firstFail) > 900) {
            $attempts = 1;
            $firstFail = $now;
        }
        $db->exec(
            "UPDATE {$table} SET attempts = ?, first_fail_time = ?, ip = ?, update_time = ? WHERE id = ?",
            [$attempts, $firstFail, $ip, $now, (int)$row['id']]
        );
    } else {
        $db->exec(
            "INSERT INTO {$table} (scene, identity, ip, attempts, first_fail_time, locked_until, update_time) VALUES (?, ?, ?, 1, ?, 0, ?)",
            [$scene, $identity, $ip, $now, $now]
        );
    }
}

/**
 * 登录成功清除失败记录
 * @param string $scene    场景标识
 * @param string $identity 身份标识
 * @return void
 */
function login_attempt_clear($scene, $identity) {
    ensure_login_attempts_table();
    $db = \qbcms\Core\Database::getInstance();
    $db->exec(
        "DELETE FROM " . $db->table('login_attempts') . " WHERE scene = ? AND identity = ?",
        [$scene, $identity]
    );
}
