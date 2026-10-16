<?php

/**
 * qbcms 后台入口文件
 * 
 * 后台目录名可在 config.php 中通过 ADMIN_DIR 常量修改
 * 修改后此文件路径自动适配
 */

define('QBCMS', true);
// 标记为框架内合法入口（config.php 双保险验证）
define('IN_QBCMS', true);

// 加载配置（config.php 在上级目录）
require dirname(__DIR__) . '/config.php';

// ===== 自动加载器（与前台共用同一套核心类） =====
spl_autoload_register(function ($class) {
    $class = ltrim(str_replace('\\', '/', $class), '/');

    $map = [
        'qbcms/Core/'          => APP_PATH . '/Core/',
        'plugin/album/model/'  => APP_PATH . '/plugins/album/models/',
        'plugin/album/'        => APP_PATH . '/plugins/album/',
        'plugin/'              => APP_PATH . '/plugins/',
        'model/'               => dirname(__DIR__) . '/model/',
        'controller/'          => dirname(__DIR__) . '/controller/',
        'adminc/'              => dirname(__DIR__) . '/' . (defined('ADMIN_DIR') ? ADMIN_DIR : 'admin') . '/controllers/',
    ];

    foreach ($map as $prefix => $dir) {
        if (strpos($class, $prefix) === 0) {
            $file = $dir . substr($class, strlen($prefix)) . '.php';
            if (file_exists($file)) {
                require $file;
                return;
            }
        }
    }
});

// 加载辅助函数
require APP_PATH . '/Core/Helper.php';

// 错误处理（L6 修复：与前台一致，非 DEBUG 时压制错误输出，防止路径等信息泄露）
if (DEBUG_MODE) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
}

// 会话启动（统一安全参数 + CSRF token）
ensure_session();

// 检查是否已安装：锁文件存在，或 install 目录已被用户删除（安全习惯）
// 锁文件为 .installed（Linux 下默认隐藏）；兼容旧版本生成的 install.lock
$installLock = file_exists(INSTALL_PATH . '/.installed') ? INSTALL_PATH . '/.installed' : INSTALL_PATH . '/install.lock';
$installDir  = INSTALL_PATH;
if (!file_exists($installLock) && is_dir($installDir)) {
    // install 目录仍在但无锁文件，视为未安装，跳转安装程序
    $base = dirname(dirname($_SERVER['SCRIPT_NAME']));
    if ($base === '/' || $base === '\\') { $base = ''; }
    redirect(base_url() . $base . '/install/index.php');
}

// ===== IP 访问控制（黑白名单） =====
if (!ip_access_gate()) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>403 访问受限</title></head>'
       . '<body style="font-family:Microsoft YaHei,sans-serif;background:#f5f6fa;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;">'
       . '<div style="text-align:center;background:#fff;padding:48px 64px;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,.08);">'
       . '<h1 style="font-size:48px;color:#e74c3c;margin:0 0 12px;">403</h1>'
       . '<p style="font-size:16px;color:#555;margin:0 0 8px;">您的 IP 不在后台允许访问范围内</p>'
       . '<p style="font-size:13px;color:#999;margin:0;">' . e(get_client_ip()) . '</p>'
       . '</div></body></html>';
    exit;
}

// ===== 插件系统启动 =====
// 后台同样加载已启用插件（异常不阻断后台访问）
try {
    (new \qbcms\Core\PluginManager())->boot();
} catch (\Throwable $e) {
    error_log('[QBCMS Plugin] boot failed: ' . $e->getMessage());
}

// ===== 后台路由分发 =====
$controllerName = ucfirst(strtolower(input('c', 'Dashboard', 'get')));
$actionName = strtolower(input('a', 'index', 'get'));

// L5 修复：控制器名/方法名白名单校验，防止类名注入
if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $controllerName)
    || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $actionName)) {
    $controllerName = 'Login';
    $actionName = 'index';
}

$class = '\\adminc\\' . $controllerName . 'Controller';

// 控制器不存在时回退到登录页
if (!class_exists($class)) {
    $controllerName = 'Login';
    $actionName = 'index';
    $class = '\\adminc\\LoginController';
}

$controller = new $class();

// 方法不存在时回退到 index
if (!method_exists($controller, $actionName)) {
    $actionName = 'index';
}

$controller->$actionName();
