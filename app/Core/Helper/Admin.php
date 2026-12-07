<?php
/**
 * Admin.php — 管理员展示名与账号表结构自愈
 *
 * 后台展示统一口径：管理员设置中文昵称后，顶栏、列表、指派下拉、日志等处
 * 一律用昵称显示；昵称为空时回退登录用户名，保证历史数据与未设置昵称的账号
 * 显示不回退成空白。
 *
 * 需要真实身份的地方（登录、审计日志详情的操作人）继续使用 username，不受昵称影响。
 */

/**
 * 管理员展示名（昵称优先，未设置时回退用户名）
 *
 * @param array|string|null $admin 管理员行（含 nickname / username），也兼容直接传字符串
 * @return string
 */
function admin_display_name($admin, $fallback = '') {
    if (is_array($admin)) {
        $nickname = isset($admin['nickname']) ? trim((string)$admin['nickname']) : '';
        if ($nickname !== '') {
            return $nickname;
        }
        $username = isset($admin['username']) ? trim((string)$admin['username']) : '';
        return $username !== '' ? $username : $fallback;
    }
    $name = trim((string)$admin);
    return $name !== '' ? $name : $fallback;
}

/**
 * 说明：昵称列的幂等补齐由 \qbcms\Core\Db\AdminSchema::ensure() 负责（后台入口调用），
 * 这里不再重复实现 ALTER，避免两套补列逻辑在 MySQL/SQLite 上出现方言分叉。
 */

/**
 * 规范化昵称输入：去空白、限长 60 个字符（按字符数而非字节数）
 *
 * @param mixed $value 原始输入
 * @return string
 */
function normalize_admin_nickname($value) {
    $nickname = trim((string)$value);
    // 去掉可能的控制字符，避免把换行等写入展示名
    $nickname = preg_replace('/[\x00-\x1F\x7F]+/u', '', $nickname);
    if (!is_string($nickname)) {
        $nickname = '';
    }
    $length = function_exists('mb_strlen') ? mb_strlen($nickname, 'UTF-8') : strlen($nickname);
    if ($length > 60) {
        $nickname = function_exists('mb_substr')
            ? mb_substr($nickname, 0, 60, 'UTF-8')
            : substr($nickname, 0, 60);
    }
    return $nickname;
}