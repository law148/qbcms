<?php
/**
 * Helper.php — 兼容转发层（v1.2.0+）
 * 所有函数已按领域拆分到 Helper/ 目录，本文件保留以确保历史代码零修改运行。
 * 建议新代码按需 use 对应子命名空间。
 */

require_once __DIR__ . '/Helper/Security.php';
require_once __DIR__ . '/Helper/String.php';
require_once __DIR__ . '/Helper/View.php';
require_once __DIR__ . '/Helper/Database.php';
require_once __DIR__ . '/Helper/Auth.php';
require_once __DIR__ . '/Helper/Admin.php';
require_once __DIR__ . '/Helper/Upload.php';
require_once __DIR__ . '/Helper/Download.php';

/**
 * 轻量级自动加载器（供独立脚本使用，避免 \qbcms\Core\Database 等类找不到）
 */
if (!function_exists('qbcms_autoload')) {
    function qbcms_autoload($class) {
        $class = ltrim(str_replace('\\', '/', $class), '/');
        if (strpos($class, 'qbcms/Core/') === 0) {
            $file = (defined('APP_PATH') ? APP_PATH : dirname(__DIR__)) . '/Core/' . substr($class, strlen('qbcms/Core/')) . '.php';
            if (file_exists($file)) {
                require $file;
                return;
            }
        }
    }
    spl_autoload_register('qbcms_autoload');
}
