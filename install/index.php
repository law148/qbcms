<?php
/**
 * qbcms 安装向导
 * 
 * 访问 http://域名/install/ 开始安装
 * 
 * 安装步骤：
 * 0. 安装须知（用户阅读并同意后方可继续）
 * 1. 环境检测
 * 2. 数据库配置 + 管理员设置
 * 3. 执行安装（建表、创建管理员、写入设置、生成配置文件）
 * 4. 安装完成
 */

// 安装目录路径（qbcms 根目录 = install 的上级目录）
define('ROOT_PATH', dirname(__DIR__));

// ===== 安装锁检测 =====
// 注意：安装完成瞬间的跳转携带 done=1，需要放行以渲染"安装完成"页（含进入后台按钮）
// 锁文件为 .installed（Linux 下默认隐藏，降低误删概率）；兼容旧版本生成的 install.lock
$lockFile = file_exists(ROOT_PATH . '/install/.installed') ? ROOT_PATH . '/install/.installed' : ROOT_PATH . '/install/install.lock';
if (file_exists($lockFile) && !isset($_GET['done'])) {
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>qbcms 已安装</title>
<style>
    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; background: #f5f7fa; display: flex; justify-content: center; align-items: center; min-height: 100vh; margin: 0; }
    .box { background: #fff; border-radius: 8px; box-shadow: 0 2px 12px rgba(0,0,0,0.08); padding: 48px; text-align: center; max-width: 480px; }
    .icon { font-size: 64px; margin-bottom: 16px; }
    h2 { color: #333; margin: 0 0 12px; font-size: 22px; }
    p { color: #666; line-height: 1.6; margin: 0 0 20px; font-size: 14px; }
    code { background: #f0f0f0; padding: 2px 8px; border-radius: 3px; font-family: Consolas, monospace; color: #d63384; font-size: 13px; }
    .btn { display: inline-block; padding: 10px 24px; background: #4A6CF7; color: #fff; text-decoration: none; border-radius: 4px; font-size: 14px; }
    .btn:hover { background: #3a5ef0; }
</style>
</head>
<body>
<div class="box">
    <div class="icon">&#9989;</div>
    <h2>qbcms 已安装</h2>
    <p>系统检测到已存在安装锁定文件，无需重复安装。</p>
    <p>若需重新安装，请删除以下文件后刷新本页：<br><code>install/.installed</code></p>
    <a href="../" class="btn">返回首页</a>
</div>
</body>
</html>
    <?php
    exit;
}

// 错误显示
error_reporting(E_ALL);
ini_set('display_errors', 1);

// 会话
session_start();

// 获取当前步骤（0=安装须知, 1=环境检测, 2=配置安装, 3=安装完成）
$step = isset($_GET['step']) ? (int)$_GET['step'] : 0;
$action = isset($_POST['action']) ? $_POST['action'] : '';

// 处理安装须知同意
if (isset($_GET['agree']) && $_GET['agree'] === '1') {
    $_SESSION['install_agreed'] = true;
}

// ===== 安装须知同意校验 =====
// 步骤 > 1（环境检测及之后）必须先同意安装须知
if ($step > 1 && empty($_SESSION['install_agreed'])) {
    $_SESSION['install_notice'] = '请先阅读并同意安装须知';
    redirect('index.php?step=0');
}

// ===== 辅助函数 =====
function e($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function redirect($url) { header("Location: $url"); exit; }

/**
 * 环境检测
 */
function checkEnv() {
    $checks = [];

    // PHP 版本
    $checks['php'] = [
        'name' => 'PHP 版本 >= 7.0',
        'pass' => version_compare(PHP_VERSION, '7.0.0', '>='),
        'current' => '当前: ' . PHP_VERSION,
    ];

    // PDO 扩展
    $checks['pdo'] = [
        'name' => 'PDO 扩展',
        'pass' => extension_loaded('pdo'),
        'current' => extension_loaded('pdo') ? '已安装' : '未安装',
    ];

    // PDO MySQL
    $checks['pdo_mysql'] = [
        'name' => 'PDO MySQL 驱动',
        'pass' => extension_loaded('pdo_mysql'),
        'current' => extension_loaded('pdo_mysql') ? '已安装' : '未安装（可选，SQLite 可用时仍可安装）',
    ];

    // PDO SQLite
    $checks['pdo_sqlite'] = [
        'name' => 'PDO SQLite 驱动',
        'pass' => extension_loaded('pdo_sqlite'),
        'current' => extension_loaded('pdo_sqlite') ? '已安装' : '未安装（可选）',
    ];

    // 至少有一个数据库驱动
    $hasDriver = extension_loaded('pdo_mysql') || extension_loaded('pdo_sqlite');
    $checks['db_driver'] = [
        'name' => '至少一种数据库驱动 (MySQL 或 SQLite)',
        'pass' => $hasDriver,
        'current' => $hasDriver ? '满足' : '无可用数据库驱动',
    ];

    // 目录写权限
    $writePaths = [
        'config' => ROOT_PATH . '/config.php',
        'cache' => ROOT_PATH . '/cache',
        'uploads' => ROOT_PATH . '/uploads',
        'data' => ROOT_PATH . '/data',
    ];
    foreach ($writePaths as $key => $path) {
        if (!file_exists($path)) {
            @mkdir($path, 0755, true);
        }
        $checks['write_' . $key] = [
            'name' => '可写: ' . basename($path),
            'pass' => is_writable($path),
            'current' => is_writable($path) ? '可写' : '不可写',
        ];
    }

    return $checks;
}

/**
 * 生成建表 SQL（兼容 MySQL 和 SQLite）
 */
function getTableSQL($dbType, $prefix) {
    $sqls = [];

    if ($dbType === 'sqlite') {
        $sqls['admins'] = "CREATE TABLE IF NOT EXISTS {$prefix}admins (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            password TEXT NOT NULL,
            role_id INTEGER DEFAULT 0,
            login_time INTEGER DEFAULT 0,
            login_ip TEXT,
            create_time INTEGER DEFAULT 0
        )";

        $sqls['categories'] = "CREATE TABLE IF NOT EXISTS {$prefix}categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            parent_id INTEGER DEFAULT 0,
            name TEXT NOT NULL,
            alias TEXT,
            image TEXT,
            description TEXT,
            template TEXT,
            article_template TEXT,
            sort_order INTEGER DEFAULT 0,
            status INTEGER DEFAULT 1,
            seo_title TEXT,
            keywords TEXT,
            create_time INTEGER DEFAULT 0
        )";

        $sqls['articles'] = "CREATE TABLE IF NOT EXISTS {$prefix}articles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category_id INTEGER DEFAULT 0,
            topic_id INTEGER DEFAULT 0,
            title TEXT NOT NULL,
            subtitle TEXT,
            description TEXT,
            content TEXT,
            thumb TEXT,
            author TEXT,
            source TEXT,
            seo_title TEXT,
            keywords TEXT,
            hits INTEGER DEFAULT 0,
            type INTEGER DEFAULT 0,
            sort_order INTEGER DEFAULT 0,
            status INTEGER DEFAULT 1,
            create_time INTEGER DEFAULT 0,
            update_time INTEGER DEFAULT 0,
            publish_time INTEGER DEFAULT 0,
            member_id INTEGER DEFAULT 0,
            member_only INTEGER DEFAULT 0,
            is_recommend INTEGER DEFAULT 0,
            is_top INTEGER DEFAULT 0
        )";

        $sqls['members'] = "CREATE TABLE IF NOT EXISTS {$prefix}members (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            password TEXT NOT NULL,
            email TEXT,
            phone TEXT,
            display_name TEXT,
            avatar TEXT,
            gender INTEGER DEFAULT 0,
            address TEXT,
            role_id INTEGER DEFAULT 0,
            status INTEGER DEFAULT 1,
            reg_time INTEGER DEFAULT 0,
            login_time INTEGER DEFAULT 0,
            login_ip TEXT,
            qq TEXT DEFAULT NULL,
            wechat TEXT DEFAULT NULL,
            login_count INTEGER DEFAULT 0
        )";

        $sqls['member_categories'] = "CREATE TABLE IF NOT EXISTS {$prefix}member_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id INTEGER DEFAULT 0,
            category_id INTEGER DEFAULT 0
        )";

        $sqls['member_roles'] = "CREATE TABLE IF NOT EXISTS {$prefix}member_roles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT,
            permissions TEXT DEFAULT '',
            status INTEGER DEFAULT 1,
            create_time INTEGER DEFAULT 0
        )";

        $sqls['article_likes'] = "CREATE TABLE IF NOT EXISTS {$prefix}article_likes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            article_id INTEGER DEFAULT 0,
            member_id INTEGER DEFAULT 0,
            is_member INTEGER DEFAULT 0,
            ip TEXT,
            status INTEGER DEFAULT 1,
            create_time INTEGER DEFAULT 0,
            update_time INTEGER DEFAULT 0
        )";

        $sqls['article_favorites'] = "CREATE TABLE IF NOT EXISTS {$prefix}article_favorites (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            article_id INTEGER DEFAULT 0,
            member_id INTEGER DEFAULT 0,
            create_time INTEGER DEFAULT 0
        )";

        $sqls['settings'] = "CREATE TABLE IF NOT EXISTS {$prefix}settings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            value TEXT,
            description TEXT
        )";

        $sqls['guestbook_category'] = "CREATE TABLE IF NOT EXISTS {$prefix}guestbook_category (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            seo_title TEXT,
            keywords TEXT,
            description TEXT,
            image TEXT,
            template TEXT,
            sort_order INTEGER DEFAULT 0,
            status INTEGER DEFAULT 1
        )";

        $sqls['comments'] = "CREATE TABLE IF NOT EXISTS {$prefix}comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            article_id INTEGER DEFAULT 0,
            author TEXT NOT NULL,
            email TEXT,
            content TEXT NOT NULL,
            ip TEXT,
            status INTEGER DEFAULT 1,
            create_time INTEGER DEFAULT 0,
            member_id INTEGER DEFAULT 0
        )";

        $sqls['guestbook'] = "CREATE TABLE IF NOT EXISTS {$prefix}guestbook (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            author TEXT NOT NULL,
            email TEXT,
            phone TEXT,
            content TEXT NOT NULL,
            ip TEXT,
            status INTEGER DEFAULT 1,
            create_time INTEGER DEFAULT 0,
            member_id INTEGER DEFAULT 0,
            category_id INTEGER DEFAULT 0,
            is_private INTEGER DEFAULT 0,
            reply TEXT,
            reply_time INTEGER DEFAULT 0,
            reply_admin TEXT
        )";

        $sqls['admin_roles'] = "CREATE TABLE IF NOT EXISTS {$prefix}admin_roles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT,
            permissions TEXT DEFAULT '',
            status INTEGER DEFAULT 1,
            create_time INTEGER DEFAULT 0
        )";

        $sqls['topics'] = "CREATE TABLE IF NOT EXISTS {$prefix}topics (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            alias TEXT,
            seo_title TEXT,
            keywords TEXT,
            description TEXT,
            image TEXT,
            template TEXT,
            sort INTEGER DEFAULT 0,
            status INTEGER DEFAULT 1,
            create_time INTEGER DEFAULT 0,
            update_time INTEGER DEFAULT 0
        )";
        $sqls['topics_idx_alias'] = "CREATE INDEX IF NOT EXISTS {$prefix}topics_idx_alias ON {$prefix}topics(alias)";

        $sqls['pages'] = "CREATE TABLE IF NOT EXISTS {$prefix}pages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            alias TEXT NOT NULL UNIQUE,
            seo_title TEXT,
            keywords TEXT,
            description TEXT,
            content TEXT,
            image TEXT,
            template TEXT DEFAULT 'about.html',
            status INTEGER DEFAULT 1,
            create_time INTEGER DEFAULT 0,
            update_time INTEGER DEFAULT 0
        )";

        $sqls['tags'] = "CREATE TABLE IF NOT EXISTS {$prefix}tags (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            count INTEGER DEFAULT 0,
            template TEXT,
            create_time INTEGER DEFAULT 0,
            update_time INTEGER DEFAULT 0
        )";
        $sqls['tags_idx'] = "CREATE INDEX IF NOT EXISTS {$prefix}tags_idx_count ON {$prefix}tags(count DESC)";

        $sqls['article_tags'] = "CREATE TABLE IF NOT EXISTS {$prefix}article_tags (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            article_id INTEGER NOT NULL,
            tag_id INTEGER NOT NULL,
            UNIQUE(article_id, tag_id)
        )";
        $sqls['article_tags_idx'] = "CREATE INDEX IF NOT EXISTS {$prefix}article_tags_idx_tag ON {$prefix}article_tags(tag_id)";
        $sqls['article_tags_idx2'] = "CREATE INDEX IF NOT EXISTS {$prefix}article_tags_idx_article ON {$prefix}article_tags(article_id)";

        $sqls['logs'] = "CREATE TABLE IF NOT EXISTS {$prefix}logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            admin_id INTEGER DEFAULT 0,
            admin_username TEXT,
            module TEXT NOT NULL,
            action TEXT NOT NULL,
            object_id INTEGER DEFAULT 0,
            object_name TEXT,
            object_data TEXT,
            ip TEXT,
            result TEXT,
            create_time INTEGER DEFAULT 0,
            is_deleted INTEGER DEFAULT 0
        )";
        $sqls['logs_idx'] = "CREATE INDEX IF NOT EXISTS {$prefix}logs_idx ON {$prefix}logs(module, action, create_time)";
        $sqls['logs_idx_admin'] = "CREATE INDEX IF NOT EXISTS {$prefix}logs_idx_admin ON {$prefix}logs(admin_id, create_time)";

        $sqls['log_config'] = "CREATE TABLE IF NOT EXISTS {$prefix}log_config (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            module TEXT NOT NULL UNIQUE,
            enabled INTEGER DEFAULT 1,
            record_data INTEGER DEFAULT 0,
            create_time INTEGER DEFAULT 0
        )";

        $sqls['recycle_bin'] = "CREATE TABLE IF NOT EXISTS {$prefix}recycle_bin (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            type TEXT NOT NULL,
            original_id INTEGER DEFAULT 0,
            title TEXT,
            data TEXT,
            admin_id INTEGER DEFAULT 0,
            admin_name TEXT,
            delete_time INTEGER DEFAULT 0
        )";
        $sqls['recycle_bin_idx_type'] = "CREATE INDEX IF NOT EXISTS {$prefix}recycle_bin_idx_type ON {$prefix}recycle_bin(type)";
        $sqls['recycle_bin_idx_oid'] = "CREATE INDEX IF NOT EXISTS {$prefix}recycle_bin_idx_oid ON {$prefix}recycle_bin(original_id)";

        $sqls['link_groups'] = "CREATE TABLE IF NOT EXISTS {$prefix}link_groups (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            sort_order INTEGER DEFAULT 0,
            status INTEGER DEFAULT 1,
            create_time INTEGER DEFAULT 0
        )";

        $sqls['links'] = "CREATE TABLE IF NOT EXISTS {$prefix}links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            group_id INTEGER DEFAULT 0,
            name TEXT NOT NULL,
            url TEXT NOT NULL,
            logo TEXT,
            description TEXT,
            email TEXT,
            type INTEGER DEFAULT 0,
            sort_order INTEGER DEFAULT 0,
            status INTEGER DEFAULT 0,
            ip TEXT,
            create_time INTEGER DEFAULT 0
        )";
        $sqls['links_idx_group'] = "CREATE INDEX IF NOT EXISTS {$prefix}links_idx_group ON {$prefix}links(group_id)";
        $sqls['links_idx_status'] = "CREATE INDEX IF NOT EXISTS {$prefix}links_idx_status ON {$prefix}links(status)";

        $sqls['sliders'] = "CREATE TABLE IF NOT EXISTS {$prefix}sliders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            type TEXT DEFAULT 'custom',
            width INTEGER DEFAULT 0,
            height INTEGER DEFAULT 400,
            num INTEGER DEFAULT 5,
            effect TEXT DEFAULT 'slide',
            autoplay INTEGER DEFAULT 1,
            status INTEGER DEFAULT 1,
            config TEXT,
            create_time INTEGER DEFAULT 0,
            update_time INTEGER DEFAULT 0
        )";

        $sqls['slider_items'] = "CREATE TABLE IF NOT EXISTS {$prefix}slider_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            slider_id INTEGER NOT NULL DEFAULT 0,
            title TEXT,
            image TEXT NOT NULL,
            link TEXT,
            sort_order INTEGER DEFAULT 0,
            status INTEGER DEFAULT 1,
            create_time INTEGER DEFAULT 0
        )";
        $sqls['slider_items_idx'] = "CREATE INDEX IF NOT EXISTS {$prefix}slider_items_idx ON {$prefix}slider_items(slider_id, status)";

        $sqls['email_templates'] = "CREATE TABLE IF NOT EXISTS {$prefix}email_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            subject TEXT NOT NULL,
            body TEXT NOT NULL,
            is_html INTEGER DEFAULT 1,
            created_at INTEGER DEFAULT (strftime('%s', 'now')),
            updated_at INTEGER DEFAULT (strftime('%s', 'now'))
        )";

        $sqls['password_resets'] = "CREATE TABLE IF NOT EXISTS {$prefix}password_resets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL,
            token TEXT NOT NULL,
            expires_at INTEGER NOT NULL,
            created_at INTEGER DEFAULT (strftime('%s', 'now')),
            used INTEGER DEFAULT 0,
            fail_count INTEGER DEFAULT 0
        )";

        $sqls['login_attempts'] = "CREATE TABLE IF NOT EXISTS {$prefix}login_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            scene TEXT NOT NULL,
            identity TEXT NOT NULL,
            ip TEXT,
            attempts INTEGER DEFAULT 0,
            first_fail_time INTEGER DEFAULT 0,
            locked_until INTEGER DEFAULT 0,
            update_time INTEGER DEFAULT 0
        )";
        $sqls['login_attempts_idx'] = "CREATE UNIQUE INDEX IF NOT EXISTS {$prefix}login_attempts_ukey ON {$prefix}login_attempts(scene, identity)";

        $sqls['custom_tags'] = "CREATE TABLE IF NOT EXISTS {$prefix}custom_tags (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tag_name TEXT NOT NULL UNIQUE,
            tag_desc TEXT NOT NULL DEFAULT '',
            data_source TEXT NOT NULL DEFAULT 'article',
            conditions_json TEXT NOT NULL DEFAULT '',
            order_by TEXT NOT NULL DEFAULT '',
            limit_num INTEGER NOT NULL DEFAULT 10,
            tpl_content TEXT NOT NULL DEFAULT '',
            cache_time INTEGER NOT NULL DEFAULT 0,
            status INTEGER NOT NULL DEFAULT 1,
            create_time INTEGER NOT NULL DEFAULT 0,
            update_time INTEGER NOT NULL DEFAULT 0
        )";
        $sqls['custom_tags_idx'] = "CREATE INDEX IF NOT EXISTS {$prefix}custom_tags_status_idx ON {$prefix}custom_tags(status, tag_name)";

        $sqls['updates'] = "CREATE TABLE IF NOT EXISTS {$prefix}updates (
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
    } else {
        // MySQL
        $engine = 'InnoDB';
        $charset = 'utf8mb4';

        $sqls['admins'] = "CREATE TABLE IF NOT EXISTS `{$prefix}admins` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(50) NOT NULL UNIQUE,
            `password` VARCHAR(255) NOT NULL,
            `role_id` INT UNSIGNED DEFAULT 0,
            `login_time` INT UNSIGNED DEFAULT 0,
            `login_ip` VARCHAR(45),
            `create_time` INT UNSIGNED DEFAULT 0
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['categories'] = "CREATE TABLE IF NOT EXISTS `{$prefix}categories` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `parent_id` INT UNSIGNED DEFAULT 0,
            `name` VARCHAR(100) NOT NULL,
            `alias` VARCHAR(100),
            `image` VARCHAR(255),
            `description` TEXT,
            `template` VARCHAR(50),
            `article_template` VARCHAR(50),
            `sort_order` INT DEFAULT 0,
            `status` TINYINT DEFAULT 1,
            `seo_title` VARCHAR(200),
            `keywords` VARCHAR(200),
            `create_time` INT UNSIGNED DEFAULT 0,
            INDEX (`parent_id`),
            INDEX (`status`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['articles'] = "CREATE TABLE IF NOT EXISTS `{$prefix}articles` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `category_id` INT UNSIGNED DEFAULT 0,
            `topic_id` INT UNSIGNED DEFAULT 0,
            `title` VARCHAR(200) NOT NULL,
            `subtitle` VARCHAR(200),
            `description` TEXT,
            `content` LONGTEXT,
            `thumb` VARCHAR(255),
            `author` VARCHAR(50),
            `source` VARCHAR(100),
            `seo_title` VARCHAR(200),
            `keywords` VARCHAR(200),
            `hits` INT UNSIGNED DEFAULT 0,
            `type` TINYINT DEFAULT 0,
            `sort_order` INT DEFAULT 0,
            `status` TINYINT DEFAULT 1,
            `create_time` INT UNSIGNED DEFAULT 0,
            `update_time` INT UNSIGNED DEFAULT 0,
            `publish_time` INT UNSIGNED DEFAULT 0,
            `member_id` INT UNSIGNED DEFAULT 0,
            `member_only` TINYINT DEFAULT 0,
            `is_recommend` TINYINT DEFAULT 0,
            `is_top` TINYINT DEFAULT 0,
            INDEX (`category_id`),
            INDEX (`topic_id`),
            INDEX (`status`),
            INDEX (`create_time`),
            INDEX (`publish_time`),
            INDEX (`member_id`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['members'] = "CREATE TABLE IF NOT EXISTS `{$prefix}members` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(50) NOT NULL UNIQUE,
            `password` VARCHAR(255) NOT NULL,
            `email` VARCHAR(100),
            `phone` VARCHAR(20),
            `display_name` VARCHAR(50),
            `avatar` VARCHAR(255),
            `gender` TINYINT DEFAULT 0,
            `address` VARCHAR(255),
            `role_id` INT UNSIGNED DEFAULT 0,
            `status` TINYINT DEFAULT 1,
            `reg_time` INT UNSIGNED DEFAULT 0,
            `login_time` INT UNSIGNED DEFAULT 0,
            `login_ip` VARCHAR(45),
            `qq` VARCHAR(50) DEFAULT NULL,
            `wechat` VARCHAR(50) DEFAULT NULL,
            `login_count` INT UNSIGNED DEFAULT 0,
            INDEX (`username`),
            INDEX (`status`),
            INDEX (`role_id`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['member_categories'] = "CREATE TABLE IF NOT EXISTS `{$prefix}member_categories` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `member_id` INT UNSIGNED DEFAULT 0,
            `category_id` INT UNSIGNED DEFAULT 0,
            INDEX (`member_id`),
            INDEX (`category_id`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['member_roles'] = "CREATE TABLE IF NOT EXISTS `{$prefix}member_roles` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(50) NOT NULL,
            `description` VARCHAR(200),
            `permissions` TEXT,
            `status` TINYINT DEFAULT 1,
            `create_time` INT UNSIGNED DEFAULT 0
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['guestbook_category'] = "CREATE TABLE IF NOT EXISTS `{$prefix}guestbook_category` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(50) NOT NULL,
            `sort_order` INT DEFAULT 0,
            `status` TINYINT DEFAULT 1,
            INDEX (`status`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['settings'] = "CREATE TABLE IF NOT EXISTS `{$prefix}settings` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(50) NOT NULL UNIQUE,
            `value` TEXT,
            `description` VARCHAR(200)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['comments'] = "CREATE TABLE IF NOT EXISTS `{$prefix}comments` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `article_id` INT UNSIGNED DEFAULT 0,
            `author` VARCHAR(50) NOT NULL,
            `email` VARCHAR(100),
            `content` TEXT NOT NULL,
            `ip` VARCHAR(45),
            `status` TINYINT DEFAULT 1,
            `create_time` INT UNSIGNED DEFAULT 0,
            `member_id` INT UNSIGNED DEFAULT 0,
            INDEX (`article_id`),
            INDEX (`status`),
            INDEX (`member_id`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['guestbook'] = "CREATE TABLE IF NOT EXISTS `{$prefix}guestbook` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `author` VARCHAR(50) NOT NULL,
            `email` VARCHAR(100),
            `phone` VARCHAR(20),
            `content` TEXT NOT NULL,
            `ip` VARCHAR(45),
            `status` TINYINT DEFAULT 1,
            `create_time` INT UNSIGNED DEFAULT 0,
            `member_id` INT UNSIGNED DEFAULT 0,
            `category_id` INT UNSIGNED DEFAULT 0,
            `is_private` TINYINT DEFAULT 0,
            `reply` TEXT,
            `reply_time` INT UNSIGNED DEFAULT 0,
            `reply_admin` TEXT,
            INDEX (`status`),
            INDEX (`member_id`),
            INDEX (`category_id`),
            INDEX (`is_private`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['article_likes'] = "CREATE TABLE IF NOT EXISTS `{$prefix}article_likes` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `article_id` INT UNSIGNED DEFAULT 0,
            `member_id` INT UNSIGNED DEFAULT 0,
            `is_member` TINYINT DEFAULT 0,
            `ip` VARCHAR(45),
            `status` TINYINT DEFAULT 1,
            `create_time` INT UNSIGNED DEFAULT 0,
            `update_time` INT UNSIGNED DEFAULT 0,
            INDEX (`article_id`),
            INDEX (`member_id`),
            INDEX (`ip`, `article_id`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['article_favorites'] = "CREATE TABLE IF NOT EXISTS `{$prefix}article_favorites` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `article_id` INT UNSIGNED DEFAULT 0,
            `member_id` INT UNSIGNED DEFAULT 0,
            `create_time` INT UNSIGNED DEFAULT 0,
            INDEX (`article_id`),
            INDEX (`member_id`),
            UNIQUE KEY `fav_unique` (`member_id`, `article_id`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['admin_roles'] = "CREATE TABLE IF NOT EXISTS `{$prefix}admin_roles` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(50) NOT NULL,
            `description` VARCHAR(200),
            `permissions` TEXT,
            `status` TINYINT DEFAULT 1,
            `create_time` INT UNSIGNED DEFAULT 0
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['recycle_bin'] = "CREATE TABLE IF NOT EXISTS `{$prefix}recycle_bin` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `type` VARCHAR(20) NOT NULL,
            `original_id` INT UNSIGNED DEFAULT 0,
            `title` VARCHAR(255),
            `data` TEXT,
            `admin_id` INT UNSIGNED DEFAULT 0,
            `admin_name` VARCHAR(50),
            `delete_time` INT UNSIGNED DEFAULT 0,
            INDEX (`type`),
            INDEX (`original_id`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['link_groups'] = "CREATE TABLE IF NOT EXISTS `{$prefix}link_groups` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL,
            `sort_order` INT DEFAULT 0,
            `status` TINYINT DEFAULT 1,
            `create_time` INT UNSIGNED DEFAULT 0,
            INDEX (`status`),
            INDEX (`sort_order`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['links'] = "CREATE TABLE IF NOT EXISTS `{$prefix}links` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `group_id` INT UNSIGNED DEFAULT 0,
            `name` VARCHAR(100) NOT NULL,
            `url` VARCHAR(500) NOT NULL,
            `logo` VARCHAR(255),
            `description` VARCHAR(255),
            `email` VARCHAR(100),
            `type` TINYINT DEFAULT 0,
            `sort_order` INT DEFAULT 0,
            `status` TINYINT DEFAULT 0,
            `ip` VARCHAR(45),
            `create_time` INT UNSIGNED DEFAULT 0,
            INDEX (`group_id`),
            INDEX (`status`),
            INDEX (`sort_order`),
            INDEX (`ip`, `create_time`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['topics'] = "CREATE TABLE IF NOT EXISTS `{$prefix}topics` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `title` VARCHAR(200) NOT NULL,
            `alias` VARCHAR(100),
            `seo_title` VARCHAR(200),
            `keywords` VARCHAR(200),
            `description` TEXT,
            `image` VARCHAR(255),
            `template` VARCHAR(50),
            `sort` INT DEFAULT 0,
            `status` TINYINT DEFAULT 1,
            `create_time` INT UNSIGNED DEFAULT 0,
            `update_time` INT UNSIGNED DEFAULT 0,
            INDEX (`status`),
            INDEX (`alias`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['pages'] = "CREATE TABLE IF NOT EXISTS `{$prefix}pages` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL,
            `alias` VARCHAR(100) NOT NULL UNIQUE,
            `seo_title` VARCHAR(200),
            `keywords` VARCHAR(200),
            `description` TEXT,
            `content` LONGTEXT,
            `image` VARCHAR(255),
            `template` VARCHAR(50) DEFAULT 'about.html',
            `status` TINYINT DEFAULT 1,
            `create_time` INT UNSIGNED DEFAULT 0,
            `update_time` INT UNSIGNED DEFAULT 0,
            INDEX (`alias`),
            INDEX (`status`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['tags'] = "CREATE TABLE IF NOT EXISTS `{$prefix}tags` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(50) NOT NULL UNIQUE,
            `count` INT UNSIGNED DEFAULT 0,
            `template` VARCHAR(50),
            `create_time` INT UNSIGNED DEFAULT 0,
            `update_time` INT UNSIGNED DEFAULT 0,
            INDEX (`count`),
            INDEX (`name`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['article_tags'] = "CREATE TABLE IF NOT EXISTS `{$prefix}article_tags` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `article_id` INT UNSIGNED NOT NULL,
            `tag_id` INT UNSIGNED NOT NULL,
            UNIQUE KEY (`article_id`, `tag_id`),
            INDEX (`tag_id`),
            INDEX (`article_id`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['logs'] = "CREATE TABLE IF NOT EXISTS `{$prefix}logs` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `admin_id` INT UNSIGNED DEFAULT 0,
            `admin_username` VARCHAR(50),
            `module` VARCHAR(50) NOT NULL,
            `action` VARCHAR(50) NOT NULL,
            `object_id` INT UNSIGNED DEFAULT 0,
            `object_name` VARCHAR(255),
            `object_data` TEXT,
            `ip` VARCHAR(45),
            `result` VARCHAR(255),
            `create_time` INT UNSIGNED DEFAULT 0,
            `is_deleted` TINYINT DEFAULT 0,
            INDEX (`module`),
            INDEX (`action`),
            INDEX (`admin_id`),
            INDEX (`create_time`),
            INDEX (`is_deleted`),
            INDEX (`module`, `action`, `create_time`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['log_config'] = "CREATE TABLE IF NOT EXISTS `{$prefix}log_config` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `module` VARCHAR(50) NOT NULL UNIQUE,
            `enabled` TINYINT DEFAULT 1,
            `record_data` TINYINT DEFAULT 0,
            `create_time` INT UNSIGNED DEFAULT 0
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['email_templates'] = "CREATE TABLE IF NOT EXISTS `{$prefix}email_templates` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `code` VARCHAR(50) NOT NULL UNIQUE,
            `name` VARCHAR(100) NOT NULL,
            `subject` VARCHAR(255) NOT NULL,
            `body` TEXT NOT NULL,
            `is_html` TINYINT DEFAULT 1,
            `created_at` INT UNSIGNED DEFAULT 0,
            `updated_at` INT UNSIGNED DEFAULT 0
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['password_resets'] = "CREATE TABLE IF NOT EXISTS `{$prefix}password_resets` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `email` VARCHAR(100) NOT NULL,
            `token` VARCHAR(64) NOT NULL,
            `expires_at` INT UNSIGNED NOT NULL,
            `created_at` INT UNSIGNED DEFAULT 0,
            `used` TINYINT DEFAULT 0,
            `fail_count` INT UNSIGNED DEFAULT 0,
            INDEX (`email`),
            INDEX (`token`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['login_attempts'] = "CREATE TABLE IF NOT EXISTS `{$prefix}login_attempts` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `scene` VARCHAR(20) NOT NULL,
            `identity` VARCHAR(100) NOT NULL,
            `ip` VARCHAR(45),
            `attempts` INT UNSIGNED DEFAULT 0,
            `first_fail_time` INT UNSIGNED DEFAULT 0,
            `locked_until` INT UNSIGNED DEFAULT 0,
            `update_time` INT UNSIGNED DEFAULT 0,
            UNIQUE KEY `ukey_scene_identity` (`scene`, `identity`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['sliders'] = "CREATE TABLE IF NOT EXISTS `{$prefix}sliders` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL UNIQUE,
            `type` VARCHAR(20) DEFAULT 'custom',
            `width` INT DEFAULT 0,
            `height` INT DEFAULT 400,
            `num` INT DEFAULT 5,
            `effect` VARCHAR(20) DEFAULT 'slide',
            `autoplay` TINYINT DEFAULT 1,
            `status` TINYINT DEFAULT 1,
            `config` TEXT,
            `create_time` INT UNSIGNED DEFAULT 0,
            `update_time` INT UNSIGNED DEFAULT 0
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['slider_items'] = "CREATE TABLE IF NOT EXISTS `{$prefix}slider_items` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `slider_id` INT UNSIGNED DEFAULT 0,
            `title` VARCHAR(200),
            `image` VARCHAR(255) NOT NULL,
            `link` VARCHAR(500),
            `sort_order` INT DEFAULT 0,
            `status` TINYINT DEFAULT 1,
            `create_time` INT UNSIGNED DEFAULT 0,
            INDEX (`slider_id`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['custom_tags'] = "CREATE TABLE IF NOT EXISTS `{$prefix}custom_tags` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `tag_name` VARCHAR(100) NOT NULL UNIQUE,
            `tag_desc` VARCHAR(255) NOT NULL DEFAULT '',
            `data_source` VARCHAR(20) NOT NULL DEFAULT 'article',
            `conditions_json` TEXT NOT NULL,
            `order_by` VARCHAR(100) NOT NULL DEFAULT '',
            `limit_num` INT UNSIGNED NOT NULL DEFAULT 10,
            `tpl_content` TEXT NOT NULL,
            `cache_time` INT UNSIGNED NOT NULL DEFAULT 0,
            `status` TINYINT NOT NULL DEFAULT 1,
            `create_time` INT UNSIGNED NOT NULL DEFAULT 0,
            `update_time` INT UNSIGNED NOT NULL DEFAULT 0,
            INDEX (`status`, `tag_name`)
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";

        $sqls['updates'] = "CREATE TABLE IF NOT EXISTS `{$prefix}updates` (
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
        ) ENGINE={$engine} DEFAULT CHARSET={$charset}";
    }

    return $sqls;
}

/**
 * 写入配置文件
 */
function writeConfig($data) {
    $configContent = '<?php
/**
 * qbcms 主配置文件
 * 由安装程序生成，可手动修改
 */

// ===== 数据库配置 =====
define(\'DB_TYPE\', \'' . $data['db_type'] . '\');

// MySQL 配置
define(\'DB_HOST\', \'' . addslashes($data['db_host']) . '\');
define(\'DB_PORT\', \'' . addslashes($data['db_port']) . '\');
define(\'DB_NAME\', \'' . addslashes($data['db_name']) . '\');
define(\'DB_USER\', \'' . addslashes($data['db_user']) . '\');
define(\'DB_PASS\', \'' . addslashes($data['db_pass']) . '\');
define(\'DB_CHARSET\', \'utf8mb4\');

// SQLite 配置
define(\'DB_SQLITE_PATH\', __DIR__ . \'/data/' . addslashes($data['db_name']) . '.db\');

// 表前缀
define(\'DB_PREFIX\', \'' . addslashes($data['db_prefix']) . '\');

// ===== 后台目录配置 =====
// 后台目录名，可自由修改（如改为 manage、houtai 等）
define(\'ADMIN_DIR\', \'' . addslashes($data['admin_dir']) . '\');

// ===== 模板配置 =====
define(\'TEMPLATE_PATH\', __DIR__ . \'/template\');
define(\'DEFAULT_TEMPLATE\', \'default\');
// 会员中心公共模板目录（与主题解耦，主题可自定义 member/ 子目录覆盖）
define(\'MEMBER_TEMPLATE_PATH\', __DIR__ . \'/static/member\');

// ===== 路径配置 =====
define(\'ROOT_PATH\', __DIR__);
define(\'APP_PATH\', __DIR__ . \'/app\');
define(\'CACHE_PATH\', __DIR__ . \'/cache\');
define(\'UPLOAD_PATH\', __DIR__ . \'/uploads\');
define(\'INSTALL_PATH\', __DIR__ . \'/install\');

// ===== 系统配置 =====
define(\'DEBUG_MODE\', false);
define(\'SITE_URL\', \'\');

// ===== 自动加载 =====
define(\'CORE_PATH\', APP_PATH . \'/Core\');

// 当前版本号（语义化版本：主版本.次版本.修订号）
define(\'QBCMS_VERSION\', \'1.2.0\');

// ===== URL 伪静态配置 =====
// 开启后，url() 等函数生成伪静态格式（需在 IIS/Apache/Nginx 配置对应 Rewrite 规则）
define(\'URL_REWRITE\', true);
';

    return file_put_contents(ROOT_PATH . '/config.php', $configContent) !== false;
}

// ===== 处理安装提交 =====
if ($action === 'install') {
    // H1 修复：安装锁复查，防止已上线站点被重新初始化
    if (file_exists(ROOT_PATH . '/install/.installed') || file_exists(ROOT_PATH . '/install/install.lock')) {
        http_response_code(403);
        exit('系统已安装，如需重装请先删除 install/.installed');
    }
    $dbType = $_POST['db_type'];
    $dbHost = $_POST['db_host'] ?? '127.0.0.1';
    $dbPort = $_POST['db_port'] ?? '3306';
    $dbName = $_POST['db_name'] ?? 'qbcms';
    $dbUser = $_POST['db_user'] ?? 'root';
    $dbPass = $_POST['db_pass'] ?? '';
    $dbPrefix = $_POST['db_prefix'] ?? 'qbcms_';
    $dbSuffix = isset($_POST['db_suffix']) ? preg_replace('/[^a-zA-Z0-9]/', '', $_POST['db_suffix']) : '';
    $adminDir = $_POST['admin_dir'] ?? 'admin';
    $adminUser = $_POST['admin_user'] ?? 'admin';
    $adminPass = $_POST['admin_pass'] ?? '';
    $adminPass2 = $_POST['admin_pass2'] ?? '';
    $siteName = $_POST['site_name'] ?? '我的网站';

    // SQLite: 后缀校验与自动生成
    if ($dbType === 'sqlite') {
        if (empty($dbSuffix)) {
            $dbSuffix = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz0123456789'), 0, 4);
        }
        if (strlen($dbSuffix) !== 4 || !preg_match('/^[a-zA-Z0-9]{4}$/', $dbSuffix)) {
            $errors[] = 'SQLite 数据库后缀必须为 4 位数字或英文字母组合';
        }
    }

    if ($dbType === 'mysql') {
        if (empty($dbHost)) $errors[] = '数据库地址不能为空';
        if (empty($dbName)) $errors[] = '数据库名不能为空';
    }

    if (!empty($errors)) {
        $_SESSION['install_errors'] = $errors;
        redirect('index.php?step=2');
    }

    // 连接数据库
    try {
        if ($dbType === 'sqlite') {
            $dbName = empty($dbSuffix) ? 'qbcms' : 'qbcms_' . $dbSuffix;
            $sqlitePath = ROOT_PATH . '/data/' . $dbName . '.db';
            if (!is_dir(dirname($sqlitePath))) {
                mkdir(dirname($sqlitePath), 0755, true);
            }
            $pdo = new PDO('sqlite:' . $sqlitePath);
        } else {
            // MySQL: 先尝试连接，如果数据库不存在则尝试创建
            $dsn = "mysql:host={$dbHost};port={$dbPort};charset=utf8mb4";
            $pdo = new PDO($dsn, $dbUser, $dbPass);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            // 尝试创建数据库
            $dbNameEsc = preg_replace('/[^a-zA-Z0-9_]/', '', $dbName);
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbNameEsc}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
            $pdo->exec("USE `{$dbNameEsc}`");
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        $code = $e->getCode();
        if ($code === 1045 || stripos($msg, 'Access denied') !== false) {
            $friendly = '数据库用户名或密码错误，请确认 MySQL 账号和密码正确。若忘记密码，可通过数据库管理工具（如 phpMyAdmin）重置。';
        } elseif ($code === 2002 || $code === 2003 || stripos($msg, 'Connection refused') !== false || stripos($msg, 'getaddrinfo') !== false) {
            $friendly = '无法连接数据库服务器，请检查数据库主机地址和端口是否正确，并确认 MySQL 服务已启动。';
        } elseif ($code === 1049 || stripos($msg, 'Unknown database') !== false) {
            $friendly = '指定的数据库不存在，请确认数据库名称正确，或赋予账号 CREATE DATABASE 权限以便自动创建。';
        } else {
            $friendly = '数据库连接失败: ' . $msg;
        }
        $_SESSION['install_errors'] = [$friendly];
        redirect('index.php?step=2');
    }

    // 建表
    $sqls = getTableSQL($dbType, $dbPrefix);
    try {
        foreach ($sqls as $name => $sql) {
            $pdo->exec($sql);
        }
    } catch (PDOException $e) {
        $_SESSION['install_errors'] = ['创建数据表失败: ' . $e->getMessage()];
        redirect('index.php?step=2');
    }

// 检测数据库是否已存在安装数据（重复安装/覆盖升级场景：保留原有数据并跳过初始数据写入，
    // 避免 admins.username、settings.name、log_config.module、email_templates.code 等唯一键冲突导致 1062）
    $hasExistingData = false;
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM " . $dbPrefix . "admins");
        $hasExistingData = (int)$stmt->fetchColumn() > 0;
    } catch (PDOException $e) {
        $hasExistingData = false; // 表不存在或未初始化，视为全新安装
    }

    if (!$hasExistingData) {
    // 创建管理员
    $hashedPass = password_hash($adminPass, PASSWORD_DEFAULT);
    $now = time();
    $stmt = $pdo->prepare("INSERT INTO {$dbPrefix}admins (username, password, create_time) VALUES (?, ?, ?)");
    $stmt->execute([$adminUser, $hashedPass, $now]);

    // 写入默认设置
    $defaults = [
        'site_name' => $siteName,
        'site_email' => '',
        'site_qq' => '',
        'site_wechat' => '',
        'contact_phone' => '',
        'contact_address' => '',
        'contact_wechat_qrcode' => '',
        'site_icp' => '',
        'site_beian' => '',
        'site_url' => '',
        'site_keywords' => '',
        'site_description' => '',
        'site_copyright' => '',
        'site_status' => '1',
        'site_close_reason' => '网站正在维护中，请稍后再来访问...',
        'site_stats_code' => '',
        'captcha_admin_login'   => '1', // 后台登录验证码
        'captcha_member_login'  => '1', // 会员登录验证码
        'captcha_comment'       => '1', // 评论验证码
        'captcha_guestbook'     => '1', // 留言验证码
        'captcha_contribution'  => '0', // 投稿验证码（预留）
        'captcha_link'          => '1', // 友情链接申请验证码
        'member_register'   => '1', // 会员注册：1=开放 0=关闭
        'log_retention_days' => '90', // 日志保留天数：0=永久保留
        'update_check_interval' => '86400', // 自动检查更新间隔（秒），默认 24 小时
        'update_server_url' => '', // 更新服务器地址，留空使用官方地址
        // 上传文件类型：默认开启 image + doc + video（安全与常见需求）
        'upload_allowed_types' => json_encode(array(
            'image'   => array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'),
            'doc'     => array('doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pdf', 'txt'),
            'video'   => array('mp4', 'webm'),
        ), JSON_UNESCAPED_UNICODE),
    ];
    $stmt = $pdo->prepare("INSERT INTO {$dbPrefix}settings (name, value) VALUES (?, ?)");
    foreach ($defaults as $name => $value) {
        $stmt->execute([$name, $value]);
    }

    // 写入默认管理员角色
    $stmt = $pdo->prepare("INSERT INTO {$dbPrefix}admin_roles (name, description, permissions, status, create_time) VALUES (?, ?, ?, 1, ?)");
    $stmt->execute(['超级管理员', '拥有全部后台权限', '*', $now]);
    $superRoleId = $pdo->lastInsertId();
    $stmt->execute(['内容管理员', '日常内容管理', json_encode(['dashboard','category','article','topic','comment','guestbook','guestbook_category','contribution','recycle','log_view','page','link','link_group','slider','database_backup','cache','template_edit','tag_guide','tag_generator','custom_tag']), $now]);
    // 将管理员关联到超级管理员角色（必须取第一条插入的 id）
    $pdo->exec("UPDATE {$dbPrefix}admins SET role_id = {$superRoleId} WHERE username = " . $pdo->quote($adminUser));

    // 写入默认会员角色
    $stmt = $pdo->prepare("INSERT INTO {$dbPrefix}member_roles (name, description, permissions, status, create_time) VALUES (?, ?, ?, 1, ?)");
    $stmt->execute(['普通会员', '默认角色，拥有全部前台权限', '*', $now]);
    $stmt->execute(['受限会员', '仅可浏览，禁止投稿/评论/留言', '[]', $now]);

    // 写入默认日志配置（全部模块默认开启记录）
    $logModules = ['category', 'article', 'comment', 'guestbook', 'topic', 'member', 'member_role', 'setting', 'admin', 'role', 'recycle', 'login', 'page', 'tag', 'update'];
    $logStmt = $pdo->prepare("INSERT INTO {$dbPrefix}log_config (module, enabled, record_data, create_time) VALUES (?, 1, 0, ?)");
    foreach ($logModules as $mod) {
        $logStmt->execute([$mod, $now]);
    }

    // 写入默认邮件模板
    $emailTpls = [
        ['password_reset', '找回密码验证码', '{site_name} 找回密码验证码',
            '<div style="max-width:600px;margin:0 auto;font-family:Arial,微软雅黑,sans-serif;color:#333;line-height:1.7">' . "\n" . '<h2 style="color:#1a73e8">找回密码</h2>' . "\n" . '<p>您好，{display_name}：</p>' . "\n" . '<p>您正在申请重置 <b>{site_name}</b> 的会员密码，本次验证码为：</p>' . "\n" . '<p style="font-size:28px;font-weight:bold;color:#e64340;letter-spacing:4px;background:#f5f5f5;padding:12px 20px;text-align:center">{code}</p>' . "\n" . '<p>验证码 <b>15 分钟内有效</b>，请勿泄露给他人。如非本人操作，请忽略本邮件。</p>' . "\n" . '<hr style="border:none;border-top:1px solid #eee">' . "\n" . '<p style="color:#999;font-size:12px">此邮件由 {site_name} 系统自动发送，请勿直接回复。</p>' . "\n" . '</div>',
            1],
        ['register_welcome', '注册成功欢迎邮件', '{site_name} 欢迎您注册成功',
            '<div style="max-width:600px;margin:0 auto;font-family:Arial,微软雅黑,sans-serif;color:#333;line-height:1.7"><h2 style="color:#1a73e8">欢迎加入 {site_name}</h2><p>您好，{display_name}：</p><p>恭喜您！您的会员账号已注册成功。</p><ul><li>用户名：<b>{username}</b></li><li>昵称：{display_name}</li><li>邮箱：{email}</li></ul><p>您现在可以使用账号登录，享受会员服务。</p><hr style="border:none;border-top:1px solid #eee"><p style="color:#999;font-size:12px">此邮件由 {site_name} 系统自动发送，请勿直接回复。</p></div>',
            1],
        ['new_guestbook', '新留言通知管理员', '{site_name} 收到新的留言',
            '<div style="max-width:600px;margin:0 auto;font-family:Arial,微软雅黑,sans-serif;color:#333;line-height:1.7"><h2 style="color:#1a73e8">收到新的留言</h2><p>您好，管理员：网站 <b>{site_name}</b> 收到一条新的留言，请及时查看处理：</p><table style="border-collapse:collapse;width:100%;font-size:14px"><tr><td style="padding:6px 10px;background:#f5f5f5;width:90px">留言人</td><td style="padding:6px 10px">{author}</td></tr><tr><td style="padding:6px 10px;background:#f5f5f5">邮箱</td><td style="padding:6px 10px">{email}</td></tr><tr><td style="padding:6px 10px;background:#f5f5f5">电话</td><td style="padding:6px 10px">{phone}</td></tr><tr><td style="padding:6px 10px;background:#f5f5f5">时间</td><td style="padding:6px 10px">{time}</td></tr><tr><td style="padding:6px 10px;background:#f5f5f5">内容</td><td style="padding:6px 10px">{content}</td></tr></table><p><a href="{manage_url}" style="color:#1a73e8">前往后台查看处理 &raquo;</a></p><hr style="border:none;border-top:1px solid #eee"><p style="color:#999;font-size:12px">此邮件由 {site_name} 系统自动发送。</p></div>',
            1],
        ['new_comment', '新评论通知管理员', '{site_name} 收到新的评论',
            '<div style="max-width:600px;margin:0 auto;font-family:Arial,微软雅黑,sans-serif;color:#333;line-height:1.7"><h2 style="color:#1a73e8">收到新的评论</h2><p>您好，管理员：文章《<b>{article_title}</b>》收到一条新的评论：</p><table style="border-collapse:collapse;width:100%;font-size:14px"><tr><td style="padding:6px 10px;background:#f5f5f5;width:90px">评论人</td><td style="padding:6px 10px">{author}</td></tr><tr><td style="padding:6px 10px;background:#f5f5f5">时间</td><td style="padding:6px 10px">{time}</td></tr><tr><td style="padding:6px 10px;background:#f5f5f5">内容</td><td style="padding:6px 10px">{content}</td></tr></table><p><a href="{manage_url}" style="color:#1a73e8">前往后台查看处理 &raquo;</a></p><hr style="border:none;border-top:1px solid #eee"><p style="color:#999;font-size:12px">此邮件由 {site_name} 系统自动发送。</p></div>',
            1],
    ];
    $tplStmt = $pdo->prepare("INSERT INTO {$dbPrefix}email_templates (code, name, subject, body, is_html) VALUES (?, ?, ?, ?, ?)");
    foreach ($emailTpls as $tpl) {
        $tplStmt->execute($tpl);
    }
    } // end if (!$hasExistingData) 初始数据段（管理员/设置/角色/日志配置/邮件模板）

    // 写入配置文件
    $configData = [
        'db_type' => $dbType,
        'db_host' => $dbHost,
        'db_port' => $dbPort,
        'db_name' => $dbType === 'sqlite' ? $dbName : $dbNameEsc,
        'db_user' => $dbUser,
        'db_pass' => $dbPass,
        'db_prefix' => $dbPrefix,
        'admin_dir' => $adminDir,
    ];
    writeConfig($configData);

    // 重命名后台物理目录（如果用户修改了后台目录名）
    $oldAdminPath = ROOT_PATH . '/admin';
    $newAdminPath = ROOT_PATH . '/' . $adminDir;
    if ($adminDir !== 'admin' && is_dir($oldAdminPath) && $oldAdminPath !== $newAdminPath) {
        if (!is_dir($newAdminPath)) {
            if (!rename($oldAdminPath, $newAdminPath)) {
                $_SESSION['install_warning'] = '后台目录重命名失败，请手动将 admin 目录重命名为「' . $adminDir . '」';
            }
        } else {
            $_SESSION['install_warning'] = '目标目录「' . $adminDir . '」已存在，后台目录未自动重命名，请手动处理';
        }
    }

    // 创建安装锁文件（.installed 在 Linux 下默认隐藏；同时清理旧版本遗留的 install.lock）
    @unlink(ROOT_PATH . '/install/install.lock');
    file_put_contents(ROOT_PATH . '/install/.installed', date('Y-m-d H:i:s'));

    // N1 修复：安装完成后自动生成目录防护文件（IIS + Apache 双兼容）
    $protectFiles = [
        ROOT_PATH . '/data/.htaccess' => "# 禁止直接 HTTP 访问 data/ 目录下任何文件\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n",
        ROOT_PATH . '/data/web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <security>\n      <requestFiltering>\n        <fileExtensions allowUnlisted=\"true\">\n          <add fileExtension=\".db\" allowed=\"false\" />\n          <add fileExtension=\".sql\" allowed=\"false\" />\n          <add fileExtension=\".zip\" allowed=\"false\" />\n          <add fileExtension=\".db-journal\" allowed=\"false\" />\n          <add fileExtension=\".sqlite\" allowed=\"false\" />\n          <add fileExtension=\".sqlite3\" allowed=\"false\" />\n        </fileExtensions>\n        <hiddenSegments>\n          <add segment=\"logs\" />\n          <add segment=\"backup\" />\n        </hiddenSegments>\n      </requestFiltering>\n    </security>\n  </system.webServer>\n</configuration>\n",
        ROOT_PATH . '/uploads/.htaccess' => "# 禁止在 uploads 目录执行 PHP 等脚本\n<IfModule mod_php.c>\n    php_flag engine off\n</IfModule>\n<FilesMatch \"\\.(php|php[3457]|phtml|phar|pht|pl|py|jsp|sh|bat|cmd|cgi|asp|aspx)$\">\n    <IfModule mod_authz_core.c>\n        Require all denied\n    </IfModule>\n    <IfModule !mod_authz_core.c>\n        Order deny,allow\n        Deny from all\n    </IfModule>\n</FilesMatch>\n",
        ROOT_PATH . '/uploads/web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- uploads 安全加固：Rewrite 拦截脚本请求，静态资源正常访问 -->\n<configuration>\n  <system.webServer>\n    <!-- 1. 禁止目录浏览，防止 ?dir=2026 式遍历 -->\n    <directoryBrowse enabled=\"false\" />\n\n    <!-- 2. URL Rewrite 拦截上传目录内的脚本请求 -->\n    <rewrite>\n      <rules>\n        <rule name=\"BlockScriptsInUploads\" stopProcessing=\"true\">\n          <match url=\".*\" />\n          <conditions>\n            <add input=\"{REQUEST_FILENAME}\" pattern=\"\\.(php|php[3457]|phtml|phar|pht|asp|aspx|jsp|sh|bat|cmd|pl|py|cgi)\$\" />\n          </conditions>\n          <action type=\"CustomResponse\" statusCode=\"404\" statusReason=\"Not Found\" statusDescription=\"Not Found\" />\n        </rule>\n      </rules>\n    </rewrite>\n\n    <!-- 3. 安全响应头（与根目录保持一致） -->\n    <httpProtocol>\n      <customHeaders>\n        <add name=\"X-Content-Type-Options\" value=\"nosniff\" />\n      </customHeaders>\n    </httpProtocol>\n  </system.webServer>\n</configuration>\n",

    ];
    foreach ($protectFiles as $path => $content) {
        if (!file_exists($path)) {
            file_put_contents($path, $content);
        }
    }

    // 安装成功，进入完成页（携带 done=1 绕过安装锁检测）
    // 注：install 目录的自动清理在完成页（step=3）渲染后由 shutdown 回调执行，
    //     避免先重命名导致完成页 404。
    redirect('index.php?step=3&done=1&admin_dir=' . urlencode($adminDir));
}

// ===== 页面渲染 =====
$checks = checkEnv();
$allPass = true;
foreach ($checks as $check) {
    if (!$check['pass']) {
        $allPass = false;
        break;
    }
}

// 从 session 获取错误信息
$installErrors = $_SESSION['install_errors'] ?? [];
unset($_SESSION['install_errors']);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>qbcms 安装向导</title>
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
body { font-family: -apple-system, "Segoe UI", "Microsoft YaHei", sans-serif; background: #f5f6fa; color: #333; }
.wrap { max-width: 680px; margin: 40px auto; padding: 0 20px; }
.card { background: #fff; border-radius: 8px; padding: 30px; margin-bottom: 20px; }
.card h1 { font-size: 24px; margin-bottom: 4px; }
.card .subtitle { color: #888; font-size: 13px; margin-bottom: 24px; }
.steps { display: flex; margin-bottom: 24px; }
.step-item { flex: 1; text-align: center; padding: 8px; font-size: 13px; color: #999; border-bottom: 2px solid #e0e0e0; }
.step-item.active { color: #4A6CF7; border-bottom-color: #4A6CF7; font-weight: 500; }
.step-item.done { color: #52c41a; border-bottom-color: #52c41a; }
table { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
table th, table td { padding: 10px 12px; text-align: left; border-bottom: 1px solid #eee; font-size: 14px; }
table th { background: #f9f9f9; font-weight: 500; color: #666; }
.form-group { margin-bottom: 16px; }
.form-group label { display: block; margin-bottom: 6px; font-size: 14px; color: #555; }
.form-group input, .form-group select { width: 100%; padding: 8px 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; }
.form-group input:focus { border-color: #4A6CF7; outline: none; }
.form-group .hint { font-size: 12px; color: #999; margin-top: 4px; }
.form-row { display: flex; gap: 12px; }
.form-row .form-group { flex: 1; }
.btn { display: inline-block; padding: 10px 28px; background: #4A6CF7; color: #fff; border: none; border-radius: 4px; font-size: 14px; cursor: pointer; }
.btn:hover { background: #3a5ef0; }
.btn:disabled { background: #ccc; cursor: not-allowed; }
.radio-group { display: flex; gap: 20px; margin-bottom: 8px; }
.radio-group label { display: flex; align-items: center; gap: 6px; cursor: pointer; font-size: 14px; }
.radio-group input { width: auto; }
.success-icon { font-size: 48px; color: #52c41a; text-align: center; margin-bottom: 12px; }
.success-msg { text-align: center; margin-bottom: 24px; }
.success-msg h2 { font-size: 20px; margin-bottom: 8px; }
.success-msg p { color: #888; font-size: 14px; }
.info-box { background: #f0f7ff; border: 1px solid #d0e3ff; padding: 16px; border-radius: 4px; margin-bottom: 16px; font-size: 13px; color: #555; }
.warn-box { background: #fff1f0; border: 2px solid #ff4d4f; border-radius: 6px; padding: 16px 18px; margin-bottom: 16px; color: #a8071a; font-size: 14px; line-height: 1.8; }
.warn-box strong { font-size: 15px; }
.warn-box code { background: #ffe7e6; padding: 2px 8px; border-radius: 3px; color: #a8071a; font-family: Consolas, monospace; font-size: 13px; }
.error-list { background: #fff2f0; border: 1px solid #ffccc7; padding: 12px 16px; border-radius: 4px; margin-bottom: 16px; }
.error-list li { color: #ff4d4f; font-size: 13px; margin-bottom: 4px; }
.pass { color: #52c41a; }
.fail { color: #ff4d4f; }
.notice-scroll { max-height: 360px; overflow-y: auto; padding-right: 8px; border: 1px solid #e0e0e0; border-radius: 6px; padding: 16px; margin-bottom: 16px; background: #fafafa; }
.notice-scroll h3 { font-size: 15px; margin: 0 0 10px; color: #333; }
.notice-scroll h3:first-child { margin-top: 0; }
.notice-scroll p, .notice-scroll li { font-size: 13px; color: #555; line-height: 1.7; margin-bottom: 8px; }
.notice-scroll ul { margin: 0 0 12px 20px; padding: 0; }
.notice-scroll .warn-item { color: #a8071a; font-weight: 500; }
.notice-scroll .warn-item li { color: #a8071a; }
.notice-bar { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; padding-top: 12px; border-top: 1px solid #eee; }
.notice-bar label { display: flex; align-items: center; gap: 6px; font-size: 14px; color: #555; cursor: pointer; }
.notice-bar input { width: auto; margin: 0; }
</style>
</head>
<body>
<div class="wrap">
<div class="card">
<h1>qbcms 安装向导</h1>
<p class="subtitle">PHP + MySQL/SQLite 内容管理系统</p>

<div class="steps">
<div class="step-item <?php echo $step >= 0 ? 'active' : ''; ?> <?php echo $step > 0 ? 'done' : ''; ?>">1. 安装须知</div>
<div class="step-item <?php echo $step >= 1 ? 'active' : ''; ?> <?php echo $step > 1 ? 'done' : ''; ?>">2. 环境检测</div>
<div class="step-item <?php echo $step >= 2 ? 'active' : ''; ?> <?php echo $step > 2 ? 'done' : ''; ?>">3. 配置安装</div>
<div class="step-item <?php echo $step >= 3 ? 'active' : ''; ?>">4. 安装完成</div>
</div>

<?php if ($step === 0): ?>
<!-- ===== 步骤0: 安装须知 ===== -->
<?php
$noticeMsg = $_SESSION['install_notice'] ?? '';
unset($_SESSION['install_notice']);
if ($noticeMsg):
?>
<div class="error-list" style="margin-bottom:16px;"><li><?php echo e($noticeMsg); ?></li></div>
<?php endif; ?>

<div class="notice-scroll">
<h3>1. 系统概述</h3>
<p>"启步内容管理系统"（QBCMS）是一款基于 PHP + MySQL/SQLite 的内容管理系统，支持文章、栏目、专题、留言、会员、友情链接等核心功能，内置 RBAC 权限体系与操作日志，适用于企业官网、政务站点等内容型网站。</p>

<h3>2. 环境要求</h3>
<ul>
<li>PHP 版本 7.0 及以上</li>
<li>必需扩展：PDO（至少安装 MySQL 或 SQLite 驱动之一）</li>
<li>可选扩展：ZipArchive（在线升级功能需要）</li>
<li>目录权限：<code>install/</code>、<code>cache/</code>、<code>uploads/</code>、<code>data/</code> 需具备写入权限</li>
</ul>

<h3>3. 安装前准备</h3>
<ul>
<li><strong>数据库选择</strong>：默认推荐 SQLite，免配置、自动生成 <code>.db</code> 文件；如需高性能或已有 MySQL 环境，可切换为 MySQL</li>
<li><strong>表前缀</strong>：默认 <code>qbcms_</code>，多站点共用同一数据库时可修改前缀区分</li>
<li><strong>后台目录</strong>：默认 <code>admin</code>，建议安装时修改为自定义名称（如 <code>manage</code>、<code>houtai</code>）以降低被扫描风险</li>
<li><strong>管理员密码</strong>：至少 5 位，安装完成后请妥善保管</li>
</ul>

<h3>4. 安装过程说明</h3>
<ul>
<li>本安装向导共 4 步：安装须知 → 环境检测 → 配置安装 → 完成</li>
<li>若检测到已存在 <code>.installed</code> 锁文件，安装向导将自动阻止重复安装</li>
<li>安装成功后会自动生成 <code>config.php</code>（含数据库密码等敏感信息），请确保该文件不被外部访问</li>
<li>同时自动生成 <code>data/.htaccess</code>、<code>data/web.config</code>、<code>uploads/.htaccess</code>、<code>uploads/web.config</code> 四个防护文件，阻止数据库文件和上传脚本被直接访问</li>
</ul>

<h3>5. 安全与风险提示（含免责声明）</h3>
<ul>
<li>安装完成后，为了安全，系统将<strong>删除 <code>install</code> 文件夹</strong>。如自动清理失败，请手动删除该目录，防止他人重新进入安装向导</li>
<li><code>config.php</code> 包含数据库连接密码，请勿将其提交到公开代码仓库或暴露给第三方</li>
<li>建议定期修改管理员密码，后台登录已默认开启验证码防护</li>
<li>在线升级功能需配置可信的更新服务器地址，升级前系统会自动备份数据库与文件</li>
<li class="warn-item"><strong>免责声明</strong>：本软件按"原样"提供，不提供任何明示或默示的担保。使用者应自行承担因使用本软件产生的全部风险与后果，包括但不限于数据丢失、服务中断、安全漏洞等。作者及相关方不对因使用或无法使用本软件导致的任何直接或间接损失承担责任。使用者应确保其使用行为符合所在地法律法规，禁止利用本系统从事违法违规活动。</li>
</ul>

<h3>6. 知识产权与使用声明</h3>
<p>本软件仅供合法用途使用。用户应遵守相关法律法规，不得利用本系统从事违法违规活动。安装即视为同意上述条款。</p>
</div>

<div class="notice-bar">
<label>
<input type="checkbox" id="agree-check" onchange="document.getElementById('btn-agree').disabled = !this.checked;">
<span>我已阅读并同意以上条款</span>
</label>
<a class="btn" id="btn-agree" href="index.php?step=1&agree=1" style="text-decoration:none;" disabled>同意并继续 →</a>
</div>

<?php elseif ($step === 1): ?>
<!-- ===== 步骤1: 环境检测 ===== -->
<table>
<thead><tr><th>检测项</th><th>状态</th><th>说明</th></tr></thead>
<tbody>
<?php foreach ($checks as $check): ?>
<tr>
<td><?php echo e($check['name']); ?></td>
<td class="<?php echo $check['pass'] ? 'pass' : 'fail'; ?>"><?php echo $check['pass'] ? '✓ 通过' : '✗ 未通过'; ?></td>
<td><?php echo e($check['current']); ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>

<?php if (!$allPass): ?>
<div class="info-box">
<strong>提示：</strong>部分检测项未通过，请先解决后刷新本页。SQLite 用户可忽略 PDO MySQL 未通过。
</div>
<?php endif; ?>

<div style="text-align: right;">
<a class="btn" href="index.php?step=2">下一步 →</a>
</div>

<?php elseif ($step === 2): ?>
<!-- ===== 步骤2: 配置安装 ===== -->
<?php if (!empty($installErrors)): ?>
<ul class="error-list">
<?php foreach ($installErrors as $err): ?>
<li><?php echo e($err); ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>

<form method="post" action="index.php?step=2">
<input type="hidden" name="action" value="install">

<h3 style="margin-bottom: 12px;">数据库配置</h3>

<div class="form-group">
<label>数据库类型</label>
<div class="radio-group">
<label><input type="radio" name="db_type" value="sqlite" checked> SQLite（免配置，推荐）</label>
<label><input type="radio" name="db_type" value="mysql"> MySQL</label>
</div>
</div>

<div id="mysql-config" style="display:none;">
<div class="form-row">
<div class="form-group">
<label>数据库地址</label>
<input type="text" name="db_host" value="127.0.0.1">
</div>
<div class="form-group">
<label>端口</label>
<input type="text" name="db_port" value="3306">
</div>
</div>
<div class="form-group">
<label>数据库名</label>
<input type="text" name="db_name" value="qbcms">
<div class="hint">不存在会自动创建</div>
</div>
<div class="form-row">
<div class="form-group">
<label>数据库用户名</label>
<input type="text" name="db_user" value="root">
</div>
<div class="form-group">
<label>数据库密码</label>
<input type="password" name="db_pass" value="">
</div>
</div>
</div>

<div id="sqlite-config">
<div class="form-group">
<label>SQLite 数据库后缀 <span style="color:#999;font-size:12px;">（4位数字或英文字母）</span></label>
<input type="text" name="db_suffix" value="" placeholder="如 ab12、2024，不填则自动生成">
<div class="hint">仅支持 4 位数字或英文字母组合，用于区分不同站点数据库文件</div>
</div>
</div>

<div class="form-group">
<label>表前缀</label>
<input type="text" name="db_prefix" value="qbcms_" class="hint">
<div class="hint">多站点共用同一数据库时可修改前缀区分</div>
</div>

<hr style="border: none; border-top: 1px solid #eee; margin: 20px 0;">

<h3 style="margin-bottom: 12px;">管理员设置</h3>
<div class="form-row">
<div class="form-group">
<label>管理员用户名</label>
<input type="text" name="admin_user" value="admin" required>
</div>
<div class="form-group">
<label>网站名称</label>
<input type="text" name="site_name" value="我的网站" required>
</div>
</div>
<div class="form-row">
<div class="form-group">
<label>管理员密码</label>
<input type="password" name="admin_pass" required>
<div class="hint">至少 5 位</div>
</div>
<div class="form-group">
<label>确认密码</label>
<input type="password" name="admin_pass2" required>
</div>
</div>

<div class="form-group">
<label>后台目录名</label>
<input type="text" name="admin_dir" value="admin">
<div class="hint">可自由修改，如改为 manage、houtai 等，修改后后台地址变为 /修改后的目录名/</div>
</div>

<div style="text-align: right;">
<a class="btn" href="index.php?step=1" style="background: #e0e0e0; color: #666; text-decoration: none;">← 上一步</a>
&nbsp;
<button type="submit" class="btn">开始安装</button>
</div>
</form>

<script>
// 数据库类型切换
document.querySelectorAll('input[name="db_type"]').forEach(function(radio) {
    radio.addEventListener('change', function() {
        var mysqlConfig = document.getElementById('mysql-config');
        var sqliteConfig = document.getElementById('sqlite-config');
        if (mysqlConfig) mysqlConfig.style.display = this.value === 'mysql' ? '' : 'none';
        if (sqliteConfig) sqliteConfig.style.display = this.value === 'sqlite' ? '' : 'none';
    });
});
</script>

<?php elseif ($step === 3): ?>
<?php
// 完成页渲染结束后自动清理 install 目录：防止重复安装与信息探测。
// 注册 shutdown 回调，待完成页 HTML 全部输出后再执行清理；
// Windows 下目录被进程锁定导致操作失败时，回退为写入强安装锁并删除入口文件。
register_shutdown_function(function () {
    $installDir = ROOT_PATH . '/install';
    if (!is_dir($installDir)) {
        return;
    }

    // 策略1：尝试直接删除 install 目录及全部内容（最彻底）
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($installDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        $path = $file->getRealPath();
        if ($file->isDir()) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
    if (@rmdir($installDir)) {
        return; // 删除成功
    }

    // 策略2：删除失败则重命名目录（避免直接删除时进程锁定导致失败）
    $installBak = ROOT_PATH . '/install.bak.' . date('YmdHis');
    if (@rename($installDir, $installBak)) {
        return; // 重命名成功
    }

    // 策略3：最终防线——删除入口文件 + 写入强锁，确保无法重新渲染向导
    @unlink($installDir . '/index.php');
    file_put_contents($installDir . '/install.lock', '安装已完成，请勿重复访问。如需重装，请删除本文件并恢复 install 目录。');
});
?>
<!-- ===== 步骤3: 安装完成 ===== -->
<div class="success-icon">✓</div>
<div class="success-msg">
<h2>安装成功！</h2>
<p>网站已初始化完成，可以正常使用了。</p>
</div>

<div class="warn-box">
<strong>✓ 安装已完成</strong>
<p>为了安全，系统已删除 install 文件夹。</p>
<p>如因服务器权限限制未能完全删除，请通过 FTP 或主机面板手动移除 install 目录，以免他人重新进入安装向导。</p>
<p>如需重新安装，请将 install 目录恢复至服务器，并删除 <code>install/.installed</code>锁定文件后刷新本页。</p>
</div>

<?php
// 显示后台目录重命名警告（如果有）
$installWarning = $_SESSION['install_warning'] ?? '';
unset($_SESSION['install_warning']);
if ($installWarning):
?>
<div class="info-box" style="background:#fff3cd;border-left-color:#ffc107;color:#856404;">
<strong>⚠ 注意：</strong><?php echo e($installWarning); ?>
</div>
<?php endif; ?>

<div class="info-box">
<strong>后台访问地址：</strong><?php
$adminDir = isset($_GET['admin_dir']) ? $_GET['admin_dir'] : 'admin';
$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$basePath = dirname(dirname($_SERVER['SCRIPT_NAME']));
$basePath = str_replace('\\', '/', $basePath);
$basePath = $basePath === '/' || $basePath === '' ? '' : rtrim($basePath, '/');
$baseUrl = $protocol . '://' . $host . $basePath;
echo e($baseUrl . '/' . $adminDir . '/');
?>
</div>

<div style="text-align: center;">
<a class="btn" href="../<?php echo e($adminDir); ?>/">进入后台 →</a>
&nbsp;
<a class="btn" href="../" style="background: #e0e0e0; color: #666; text-decoration: none;">访问首页</a>
</div>

<?php endif; ?>
</div>
</div>
</body>
</html>
