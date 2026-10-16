<?php
namespace qbcms\Core;

use qbcms\Core\Database;

/**
 * 控制器基类
 * 提供视图渲染、模型加载、会话管理等通用功能
 */
class Controller
{
    protected $view;
    protected $db;

    public function __construct() {
        $this->db = Database::getInstance();
        $this->view = new View();
        // 统一会话启动（Cookie 安全属性 + CSRF token 初始化）
        ensure_session();
        // CSRF 防护中间件：非 GET/HEAD 请求校验 token
        csrf_guard();
        // 安全响应头（点击劫持防护、MIME 嗅探防护、Referrer 控制）
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }

    /**
     * 加载模型
     * @param string $name 模型名（不含 Model 后缀和命名空间）
     * @return Model
     */
    protected function model($name) {
        $class = '\\model\\' . $name . 'Model';
        return new $class();
    }

    /**
     * 渲染模板并输出
     * @param string $template 模板文件名（不含路径和后缀，如 index、list、article）
     * @param array $data 传递给模板的变量
     */
    protected function display($template, $data = []) {
        $this->view->setTemplate(site_config('template', 'default'));
        $html = $this->view->render($template, $data);
        echo inject_csrf_js($html);
    }

    /**
     * 渲染后台视图
     * @param string $view 视图文件名
     * @param array $data 传递给视图的变量
     */
    protected function adminDisplay($view, $data = []) {
        // 预初始化 CSRF token，确保视图在 include 前就能读到
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        extract($data, EXTR_SKIP); // L3 修复：防视图变量意外覆盖框架局部变量
        $adminDir = defined('ADMIN_DIR') ? ADMIN_DIR : 'admin';
        $layoutFile = dirname(dirname(__DIR__)) . '/' . $adminDir . '/views/layout.php';
        $contentFile = dirname(dirname(__DIR__)) . '/' . $adminDir . '/views/' . $view . '.php';

        ob_start();
        include $contentFile;
        $content = ob_get_clean();

        // 站点设置供布局使用
        $site = site_config();
        ob_start();
        include $layoutFile;
        echo inject_csrf_js(ob_get_clean());
    }

    /**
     * 后台直接渲染视图（不含布局，如登录页）
     */
    protected function adminRender($view, $data = []) {
        // 预初始化 CSRF token，确保视图在 include 前就能读到
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        extract($data, EXTR_SKIP); // L3 修复：防视图变量意外覆盖框架局部变量
        $adminDir = defined('ADMIN_DIR') ? ADMIN_DIR : 'admin';
        ob_start();
        include dirname(dirname(__DIR__)) . '/' . $adminDir . '/views/' . $view . '.php';
        echo inject_csrf_js(ob_get_clean());
    }

    /**
     * JSON 响应
     */
    protected function json($data, $code = 200) {
        json_output($data, $code);
    }

    /**
     * 重定向
     */
    protected function redirect($url) {
        redirect($url);
    }

    /**
     * 检查后台登录状态 + 权限校验
     * 含会话空闲超时（默认 30 分钟，后台可在设置里调整）
     */
    protected function checkAdminLogin() {
        ensure_session();
        if (empty($_SESSION['admin_id'])) {
            redirect(admin_url('Login', 'index'));
        }
        // 空闲超时：单位分钟，来自后台设置（admin_session_timeout，默认 30；0 = 永不超时）
        $timeoutMinutes = (int)site_config('admin_session_timeout', '30');
        $timeout = ($timeoutMinutes > 0) ? $timeoutMinutes * 60 : 0;
        $lastActive = (int)($_SESSION['admin_last_active'] ?? 0);
        if ($timeout > 0 && $lastActive > 0 && (time() - $lastActive) > $timeout) {
            // 记录登出日志后销毁会话
            if (!empty($_SESSION['admin_id'])) {
                \qbcms\Core\Log::record('login', 'timeout', $_SESSION['admin_id'], $_SESSION['admin_username'] ?? '');
            }
            session_destroy();
            redirect(admin_url('Login', 'index'));
        }
        // 刷新活跃时间
        $_SESSION['admin_last_active'] = time();
        // 确保权限已加载到 session（兼容 RBAC 上线前已登录的会话）
        if (!isset($_SESSION['admin_permissions'])) {
            $this->loadAdminPermissions();
        }
        // 权限拦截
        $this->checkAdminPermission();
    }

    /**
     * 从数据库加载管理员角色权限到 session
     */
    protected function loadAdminPermissions() {
        $adminModel = $this->model('Admin');
        $admin = $adminModel->getById($_SESSION['admin_id']);
        if ($admin && $admin['role_id']) {
            $_SESSION['admin_role_id'] = $admin['role_id'];
            $_SESSION['admin_permissions'] = \model\AdminRoleModel::parsePermissions($admin['role_permissions'] ?? '');
        } else {
            // 无角色管理员：仅保留控制台权限，防止锁死
            $_SESSION['admin_role_id'] = 0;
            $_SESSION['admin_permissions'] = ['dashboard'];
        }
    }

    /**
     * 权限校验：检查当前控制器是否在管理员权限范围内
     */
    protected function checkAdminPermission() {
        $controller = input('c', 'Dashboard', 'get');
        $permKey = $this->controllerToPermKey($controller);

        // 登录控制器不需要权限
        if ($permKey === 'login') {
            return;
        }

        $perms = $_SESSION['admin_permissions'] ?? [];

        // 超级管理员
        if (in_array('*', $perms)) {
            return;
        }

        // 拥有该模块权限或其子权限（如 log_view 匹配 log）
        if (in_array($permKey, $perms)) {
            return;
        }
        foreach ($perms as $p) {
            if (strpos($p, $permKey . '_') === 0) {
                return;
            }
            // 兼容插件声明的三级权限（如 plugin.album.list 对应 album 控制器）
            if (strpos($p, 'plugin.' . $permKey . '.') === 0) {
                return;
            }
        }

        // 无权限 — 渲染拒绝页面并终止
        $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
        exit;
    }

    /**
     * 检查当前管理员是否拥有指定权限
     * @param string $permKey 权限键名（如 'article'）
     * @return bool
     */
    protected function hasPermission($permKey) {
        $perms = $_SESSION['admin_permissions'] ?? [];
        return in_array('*', $perms) || in_array($permKey, $perms);
    }

    /**
     * 将控制器名（CamelCase）转为权限键（snake_case）
     * Dashboard -> dashboard, GuestbookCategory -> guestbook_category
     */
    protected function controllerToPermKey($controller) {
        return strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', $controller));
    }

    /**
     * 获取当前登录管理员信息
     */
    protected function getAdmin() {
        ensure_session();
        if (empty($_SESSION['admin_id'])) {
            return null;
        }
        return [
            'id' => $_SESSION['admin_id'],
            'username' => $_SESSION['admin_username'] ?? '',
            'gid' => $_SESSION['admin_gid'] ?? 1,
            'role_id' => $_SESSION['admin_role_id'] ?? 0,
            'permissions' => $_SESSION['admin_permissions'] ?? ['*'],
        ];
    }

    /**
     * 渲染 404 页面（前台统一入口）
     */
    protected function show404() {
        http_response_code(404);
        echo $this->view->render('404', []);
        exit;
    }

    /**
     * 清除模板缓存文件
     * @return int 清除的文件数
     */
    public function clearTplCache() {
        $cacheDir = CACHE_PATH . '/tpl';
        $cleared = 0;

        if (is_dir($cacheDir)) {
            $files = glob($cacheDir . '/*.html');
            if ($files) {
                foreach ($files as $file) {
                    if (is_file($file) && @unlink($file)) {
                        $cleared++;
                    }
                }
            }
        }

        return $cleared;
    }
}
