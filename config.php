<?php
/**
 * qbcms 主配置文件
 * 由安装程序生成，可手动修改
 */

// ===== 数据库配置 =====
define('DB_TYPE', 'sqlite');

// MySQL 配置
define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'qbcms');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// SQLite 配置
define('DB_SQLITE_PATH', __DIR__ . '/data/qbcms.db');

// 表前缀
define('DB_PREFIX', 'qbcms_');

// ===== 后台目录配置 =====
// 后台目录名，可自由修改（如改为 manage、houtai 等）
define('ADMIN_DIR', 'admin');

// ===== 模板配置 =====
define('TEMPLATE_PATH', __DIR__ . '/template');
define('DEFAULT_TEMPLATE', 'default');

// 会员中心公共模板目录（与主题解耦，主题可自定义 member/ 子目录覆盖）
define('MEMBER_TEMPLATE_PATH', __DIR__ . '/static/member');

// ===== 路径配置 =====
define('APP_PATH', __DIR__ . '/app');
define('CACHE_PATH', __DIR__ . '/cache');
define('UPLOAD_PATH', __DIR__ . '/uploads');
define('INSTALL_PATH', __DIR__ . '/install');

// ===== 系统配置 =====
// 调试模式：开启后显示详细错误信息（安装、升级或排查问题时建议打开）
define('DEBUG_MODE', false);
define('SITE_URL', '');

// 当前版本号（语义化版本：主版本.次版本.修订号）
define('QBCMS_VERSION', '1.10.1');

// ===== URL 伪静态配置 =====
// 开启后，url() 等函数生成伪静态格式（需在 IIS/Apache/Nginx 配置对应 Rewrite 规则）
define('URL_REWRITE', true);

// ===== 自动加载 =====
define('CORE_PATH', APP_PATH . '/Core');

// ===== 根目录（上传文件等需要绝对路径时使用） =====
define('ROOT_PATH', __DIR__);

// ===== 静态 HTML 目录 =====
define('STATIC_PATH', __DIR__ . '/static');
