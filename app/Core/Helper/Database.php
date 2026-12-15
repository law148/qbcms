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

/**
 * 写入一组站点设置（存在则更新、不存在则插入），并清缓存
 *
 * 用于功能页面设置页（专题列表 / 留言板 / 标签云 / 友情链接）保存页面级键，
 * 与 SettingsModel 的逐项写法保持同一口径，避免各处重复拼 SQL。
 *
 * @param array $kv [键名 => 值]
 * @return void
 */
function save_site_configs(array $kv) {
    if ($kv === []) {
        return;
    }
    $db = \qbcms\Core\Database::getInstance();
    $table = $db->table('settings');
    foreach ($kv as $name => $value) {
        $name = (string)$name;
        if ($name === '') {
            continue;
        }
        $existing = $db->fetch("SELECT name FROM {$table} WHERE name = ?", [$name]);
        if ($existing) {
            $db->update('settings', ['value' => (string)$value], 'name = ?', [$name]);
        } else {
            $db->insert('settings', ['name' => $name, 'value' => (string)$value]);
        }
    }
    clear_site_config();
}