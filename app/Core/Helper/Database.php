<?php
/**
 * Database.php
 * 站点配置缓存读写
 */

/**
 * 获取站点设置（从数据库或缓存）
 */
function site_config($key = null, $default = '') {
    static $configs = null;

    // 支持强制重载：SettingsModel::set() 调用 clear_site_config() 后，本请求内重新读取数据库
    if (!empty($_SERVER['QBCMS_CONFIG_RELOAD'])) {
        $configs = null;
        unset($_SERVER['QBCMS_CONFIG_RELOAD']);
    }

    if ($configs === null) {
        $configs = [];
        try {
            $db = \qbcms\Core\Database::getInstance();
            $rows = $db->fetchAll("SELECT * FROM " . DB_PREFIX . "settings");
            foreach ($rows as $row) {
                $configs[$row['name']] = $row['value'];
            }
        } catch (\Exception $e) {
            // 安装前数据库可能不存在
        }
    }
    if ($key === null) {
        return $configs;
    }
    return $configs[$key] ?? $default;
}
/**
 * 清除站点配置缓存
 * 在修改 settings 后调用，确保下一次 site_config() 从数据库重新加载
 */
function clear_site_config() {
    // site_config() 使用 static $configs，只能在定义作用域内重置
    // 这里用 $_GET 标记通知 site_config() 重新加载（特殊标记）
    $_SERVER['QBCMS_CONFIG_RELOAD'] = 1;
}