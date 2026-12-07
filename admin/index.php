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
// 插件类解析器（app/plugins 下的类统一由它按命名空间解析，无内置插件特例）
require_once APP_PATH . '/Core/PluginClassLoader.php';

spl_autoload_register(function ($class) {
    $class = ltrim(str_replace('\\', '/', $class), '/');

    $map = [
        'qbcms/Core/'          => APP_PATH . '/Core/',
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

    // 插件命名空间（plugin\... 与 qbcms\Plugin\...）统一解析
    $pluginFile = \qbcms\Core\PluginClassLoader::resolve($class);
    if ($pluginFile !== null) {
        require $pluginFile;
    }
});

// 加载辅助函数
require APP_PATH . '/Core/Helper.php';

// ===== 动态内容模型 · 前台标签注册 =====
// 后台进程内也会渲染前台模板（如 StaticHtml 全站静态生成经 controller\ContentController），
// 若此处不注册，View 会把未注册块标签的标签体原样输出（模型栏目静态页只剩一行 [field:all]）。
// register() 幂等，与 index.php 共用同一实现。
\qbcms\Core\DynamicContentTag::register();

// 市场标签：后台静态生成同样会渲染「市场」栏目模板，注册点与前台保持一致（幂等）
// 该标签属官网专有：标签手册只在官网版展示，标准版不出现（按官网统计模块是否存在判定）
\qbcms\Core\View::setOfficialEdition(is_file(__DIR__ . '/controllers/StatsController.php'));
if (class_exists('\\qbcms\\Core\\MarketTag')) {
    \qbcms\Core\MarketTag::register();
}

// ===== 业务化运行期幂等自愈（B0–B2） =====
// 与前台同一入口：默认业务表单定义、会员业务权限键、旧插件登记清理（带完成标记，幂等）
try {
    \qbcms\Core\BizMigration::ensure();
} catch (\Throwable $e) {
    // 自愈失败不得阻断后台访问
}

// ===== 管理员表结构自愈：昵称列（幂等，只加列；失败时显示层自动回退用户名） =====
try {
    \qbcms\Core\Db\AdminSchema::ensure(new \qbcms\Core\Db\DDL());
} catch (\Throwable $e) {
    // 升级失败不阻断后台
}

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
// 控制器名大小写：后台控制器文件为驼峰命名（如 ContentModelController.php），而 Linux 文件系统区分大小写。
// 旧写法 ucfirst(strtolower($c)) 会把 ContentModel 归一成 Contentmodel，拼出的类文件在 Linux 下不存在，
// 类加载失败后回退 LoginController（已登录则跳回控制台），表现为「内容模型」等多单词控制器页面打不开；
// Windows/IIS 文件系统不区分大小写故无感。
$rawController  = (string)input('c', 'Dashboard', 'get');
$actionName     = strtolower(input('a', 'index', 'get'));
$controllerName = 'Dashboard';
if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $rawController)) {
    $controllerName = ucfirst($rawController); // 保留菜单/链接给出的原始大小写
    $controllersDir = __DIR__ . '/controllers';
    if (!is_file($controllersDir . '/' . $controllerName . 'Controller.php')) {
        // 兼容手输全小写等写法：精确文件缺失时才按文件名做大小写不敏感匹配
        foreach ((array)@scandir($controllersDir) as $controllerFile) {
            if (substr($controllerFile, -4) === '.php'
                && strcasecmp($controllerFile, $controllerName . 'Controller.php') === 0) {
                $controllerName = substr($controllerFile, 0, -14); // 去掉 "Controller.php"
                break;
            }
        }
    }
}

// L5 修复：控制器名/方法名白名单校验，防止类名注入
if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $controllerName)
    || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $actionName)) {
    $controllerName = 'Login';
    $actionName = 'index';
}

// 解析后的控制器名回写，供基类 checkAdminPermission() 计算权限键（如 content_model）
$_GET['c'] = $controllerName;

$class = '\\adminc\\' . $controllerName . 'Controller';

// 核心后台控制器不存在时，查找已启用插件的后台控制器（\plugin\{name}\controllers\...）
if (!class_exists($class)) {
    try {
        $pluginManager = new \qbcms\Core\PluginManager();
        foreach ($pluginManager->getEnabled() as $pluginName => $pluginMeta) {
            $safeName = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$pluginName));
            if ($safeName === '') {
                continue;
            }
            $candidate = '\\plugin\\' . $safeName . '\\controllers\\' . $controllerName . 'Controller';
            if (class_exists($candidate)) {
                $class = $candidate;
                break;
            }
        }
    } catch (\Throwable $e) {
        // 插件系统异常不阻断后台访问
    }
}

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
