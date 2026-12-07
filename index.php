<?php
/**
 * qbcms 前台入口文件
 * 
 * 所有前台请求经过这里，由 Router 分发到对应控制器
 */

// 防止直接访问核心文件
define('QBCMS', true);
define('IN_QBCMS', true);

// ===== 新安装检测 =====
// config.php 尚未生成时，直接跳转到安装向导
if (!file_exists(__DIR__ . '/config.php')) {
    if (is_dir(__DIR__ . '/install')) {
        header('Location: /install/index.php');
        exit;
    }
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    die('<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>系统未安装</title></head>'
      . '<body style="font-family:Microsoft YaHei,sans-serif;background:#f5f6fa;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;">'
      . '<div style="text-align:center;background:#fff;padding:48px 64px;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,.08);">'
      . '<h1 style="color:#e74c3c;margin:0 0 12px;">系统未安装</h1>'
      . '<p style="color:#666;font-size:15px;line-height:1.6;margin:0;">配置文件 config.php 缺失。<br>请运行安装程序：<a href="/install/" style="color:#3498db;">/install/</a></p>'
      . '</div></body></html>');
}

// 加载配置
require __DIR__ . '/config.php';

// ===== 自动加载器 =====
// 插件类解析器（app/plugins 下的类统一由它按命名空间解析，无内置插件特例）
require_once APP_PATH . '/Core/PluginClassLoader.php';

// 根据命名空间自动加载类文件
spl_autoload_register(function ($class) {
    $class = ltrim(str_replace('\\', '/', $class), '/');

    // 命名空间前缀与目录的映射（插件命名空间见下方统一解析）
    $map = [
        'qbcms/Core/'          => APP_PATH . '/Core/',
        'model/'               => __DIR__ . '/model/',
        'controller/'          => __DIR__ . '/controller/',
        'adminc/'              => __DIR__ . '/' . (defined('ADMIN_DIR') ? ADMIN_DIR : 'admin') . '/controllers/',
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

// 错误处理
if (DEBUG_MODE) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
}

// 检查是否已安装：锁文件存在，或 install 目录已被用户删除（安全习惯）
// 锁文件为 .installed（Linux 下默认隐藏）；兼容旧版本生成的 install.lock
$installLock = file_exists(INSTALL_PATH . '/.installed') ? INSTALL_PATH . '/.installed' : INSTALL_PATH . '/install.lock';
$installDir  = INSTALL_PATH;
if (!file_exists($installLock) && is_dir($installDir)) {
    // install 目录仍在但无锁文件，视为未安装，跳转安装程序
    $base = dirname($_SERVER['SCRIPT_NAME']);
    if ($base === '/' || $base === '\\') { $base = ''; }
    redirect(base_url() . $base . '/install/index.php');
}

// 网站开关：关闭时仅允许管理员访问后台
$siteStatus = site_config('site_status', '1');
if ($siteStatus !== '1' && $siteStatus !== 1) {
    $closeReason = site_config('site_close_reason', '网站维护中，请稍后再来访问...');
    http_response_code(503);
    header('Retry-After: 3600');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>网站维护中</title><style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;background:#f5f7fa;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}.box{background:#fff;border-radius:8px;box-shadow:0 4px 12px rgba(0,0,0,.1);padding:48px 56px;text-align:center;max-width:480px}.icon{font-size:56px;margin-bottom:16px}h1{font-size:22px;color:#333;margin:0 0 12px;font-weight:500}p{color:#666;font-size:15px;line-height:1.6;margin:0}</style></head><body><div class="box"><div class="icon">🔧</div><h1>网站维护中</h1><p>' . e($closeReason) . '</p></div></body></html>';
    exit;
}

// ===== 验证码图片请求拦截 =====
// IIS URL Rewrite 会将 captcha.php 重写到 index.php，
// 在路由分发前拦截，直接生成验证码图片
$requestUri = $_SERVER['REQUEST_URI'] ?? '';
if (strpos($requestUri, 'captcha.php') !== false) {
    $name = isset($_GET['name']) ? preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['name']) : 'captcha';
    \qbcms\Core\Captcha::generate($name);
}

// ===== 内置前台标签注册 =====
// {qbcms:version}：输出当前系统版本号（取自 config.php 的 QBCMS_VERSION 常量）
// 用法：模板中写 {qbcms:version}（自闭合）或 {qbcms:version}{/qbcms:version}
\qbcms\Core\View::registerTag('version', function ($content = '', $attrs = [], $data = []) {
    return defined('QBCMS_VERSION') ? QBCMS_VERSION : '';
});

// ===== 动态内容模型 · 通用前台标签 =====
// {qbcms:contentlist name="auto" num="20" page="true" keyword="auto" by="time" order="desc"}
//     <li>[field:all]</li>   或   [field:title] / [field:url] / [field:time] ...
// {/qbcms:contentlist}
//   -> 动态模型列表（循环体支持 [field:xxx] 与 [field:all]）
//
// {qbcms:content name="auto" id="auto"} [field:all] {/qbcms:content}
//   -> 动态模型单条记录
//
// {qbcms:contentlist_pagination name="auto" num="20"}
//   -> 列表分页栏（自闭合，独立于控制器使用）
\qbcms\Core\DynamicContentTag::register();

// ===== 市场标签（官网「市场」栏目）=====
// {qbcms:market type="plugin|theme" num="12"} -> 读取更新服务器清单并输出市场卡片
\qbcms\Core\MarketTag::register();

// ===== 业务化运行期幂等自愈（B0–B2） =====
// 升级现场执行升级任务的是升级前的旧代码，故业务域数据补齐放在请求启动链上：
// 默认业务表单定义、会员业务权限键、旧插件登记清理；带完成标记，之后仅一次极低成本读取。
try {
    \qbcms\Core\BizMigration::ensure();
} catch (\Throwable $e) {
    // 自愈失败不得阻断站点访问
}

// ===== 插件系统启动 =====
// 加载所有已启用插件的钩子/标签/路由（异常不阻断站点访问）
try {
    (new \qbcms\Core\PluginManager())->boot();
} catch (\Throwable $e) {
    error_log('[QBCMS Plugin] boot failed: ' . $e->getMessage());
}

// 路由分发
$router = new \qbcms\Core\Router();
$router->dispatch();
