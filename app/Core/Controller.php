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

    /**
     * 后台视图基础目录（绝对路径，不含结尾斜杠）
     * 默认 null = {ADMIN_DIR}/views；插件后台控制器可覆盖为插件视图目录
     * @var string|null
     */
    protected $viewBase = null;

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
        // 插件控制器可通过 $this->viewBase 将视图定位到插件 views/admin 目录
        $viewDir = $this->viewBase ?: (dirname(dirname(__DIR__)) . '/' . $adminDir . '/views');
        $contentFile = $viewDir . '/' . $view . '.php';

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
// 只清后台身份键：前后台可能共用同一会话，session_destroy() 会连带清掉会员登录态
            admin_clear_session();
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
        if ($admin) {
            // 昵称随权限一并回填：兼容 RBAC 上线前已登录、session 里还没有昵称的会话
            $_SESSION['admin_nickname'] = isset($admin['nickname']) ? (string)$admin['nickname'] : '';
        }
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

        // 登录控制器、个人信息自助入口与「更多工具」聚合页不需要权限
        // （个人信息仅操作当前登录账号，自改用户名/密码，不涉及角色变更或其他账号，不纳入 RBAC；
        //  「更多工具」只做入口聚合，不展示任何业务数据，页内逐项按各自权限键判定可用性）
        if ($permKey === 'login' || $permKey === 'admin_profile' || $permKey === 'tools') {
            return;
        }

        $perms = $_SESSION['admin_permissions'] ?? [];

        // 超级管理员
        if (in_array('*', $perms)) {
            return;
        }

        // 精确持有该模块权限
        if (in_array($permKey, $perms)) {
            return;
        }
        // 子权限只放行明确的动作，不再用「前缀相同就进整个控制器」的宽口径：
        // content_model_product 只能进内容读写动作，log_view 只能进查看类动作。
        $action = strtolower(trim((string)input('a', 'index', 'get')));
        if ($this->childPermissionAllows($permKey, $action, $perms)) {
            return;
        }
        // 兼容插件声明的三级权限（如 plugin.album.list 对应 album 控制器）
        foreach ($perms as $p) {
            if (strpos($p, 'plugin.' . $permKey . '.') === 0) {
                return;
            }
        }

        // 无权限 — 渲染拒绝页面并终止
        $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
        exit;
    }

    /**
     * 子权限能否进入指定控制器的指定动作
     *
     * @param string $controllerKey 权限键（控制器名转 snake_case）
     * @param string $action        动作名（小写）
     * @param array  $perms         当前管理员权限集合
     * @return bool
     */
    protected function childPermissionAllows($controllerKey, $action, array $perms)
    {
        $controllerKey = strtolower(trim((string)$controllerKey));
        $action = strtolower(trim((string)$action));

        // 内容模型：模型级子权限只放行内容读写，模型结构管理仍要求精确 content_model
        if ($controllerKey === 'content_model') {
            $allowed = ['content', 'contentcreate', 'contentedit', 'contentdelete', 'contentflag'];
            if (!in_array($action, $allowed, true)) {
                return false;
            }
            foreach ($perms as $p) {
                if (strpos((string)$p, 'content_model_') === 0) {
                    return true;
                }
            }
            return false;
        }

        // 日志：查看类动作放行 log_view，配置/删除/清空各按自己的权限键
        if ($controllerKey === 'log') {
            $map = [
                'index'       => 'log_view',
                'detail'      => 'log_view',
                'audit'       => 'log_view',
                'restore'     => 'log_view',
                'config'      => 'log_config',
                'delete'      => 'log_delete',
                'batchdelete' => 'log_delete',
                'clear'       => 'log_clear',
            ];
            $need = isset($map[$action]) ? $map[$action] : '';
            return $need !== '' && in_array($need, $perms, true);
        }

        return false;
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
            'nickname' => $_SESSION['admin_nickname'] ?? '',
            'display_name' => admin_display_name([
                'username' => $_SESSION['admin_username'] ?? '',
                'nickname' => $_SESSION['admin_nickname'] ?? '',
            ]),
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
     * 统一缓存域清单（缓存清理与统计的唯一来源）
     *
     * 每个域描述一处可清理、可统计的缓存位置：
     *  - group  : 分组（page=页面输出类、meta=元数据类、static=静态产物类）
     *  - type   : dir=目录下按通配符收集文件、file=单个文件、tree=整个目录树
     *  - base   : cache=缓存根、static=静态产物根（{STATIC_PATH}/html）
     *  - path   : 相对 base 的子目录或文件名
     *  - pattern: type=dir 时的文件名通配
     *  - label  : 后台展示用的中文名
     *
     * 缓存清理（clearCacheDomains）、后台缓存页（CacheController）、升级清缓存
     * （Updater::clearCaches）、模板缓存统计（getTplCacheStats）均以此为准，
     * 避免多处各自硬编码目录清单导致口径不一致。
     *
     * @return array<string,array>
     */
    public static function cacheDomains() {
        return [
            'tpl'      => ['group' => 'page',   'type' => 'dir',  'base' => 'cache',  'path' => 'tpl',    'pattern' => '*.html', 'label' => '页面输出缓存'],
            'slider'   => ['group' => 'page',   'type' => 'dir',  'base' => 'cache',  'path' => 'slider', 'pattern' => '*.json', 'label' => '轮播数据缓存'],
            'tag'      => ['group' => 'page',   'type' => 'dir',  'base' => 'cache',  'path' => 'tag',    'pattern' => '*.html', 'label' => '标签片段缓存'],
            'registry' => ['group' => 'meta',   'type' => 'file', 'base' => 'cache',  'path' => 'models.registry.json',           'label' => '模型注册表缓存'],
            'static'   => ['group' => 'static', 'type' => 'tree', 'base' => 'static', 'path' => 'html',                          'label' => '静态页面产物'],
        ];
    }

    /**
     * 前台页面缓存目录清单（相对 cache/ 的子目录 => 文件名通配）
     *
     * 兼容视图：等价于 cacheDomains() 中 group === 'page' 的域。
     * tpl/ 页面输出缓存（*.html）、slider/ 轮播数据缓存（*.json，TTL 1 小时）、
     * tag/ 自定义标签片段缓存（*.html）。
     *
     * 说明：轮播缓存里保存着子项链接与标题，若只清 tpl/，改文章或修链接后前台仍会
     * 命中旧轮播缓存（最长 1 小时），表现为「清缓存后错误链接仍在」。故三者必须同清。
     *
     * @return array<string,string>
     */
    public static function pageCacheDirs() {
        $dirs = [];
        foreach (self::cacheDomains() as $def) {
            if ($def['group'] === 'page' && $def['type'] === 'dir') {
                $dirs[$def['path']] = $def['pattern'];
            }
        }
        return $dirs;
    }

    /**
     * 清除模板缓存文件
     *
     * 覆盖 tpl/ 页面输出缓存、slider/ 轮播数据缓存、tag/ 标签片段缓存，
     * 保证「清除缓存」后前台立刻按最新数据重建（含轮播里的文章链接）。
     *
     * 实现委托给 clearCacheDomains()，目录口径以 cacheDomains() 为唯一来源。
     *
     * @return int 清除的文件数
     */
    public function clearTplCache() {
        return self::clearCacheDomains(['page']);
    }

    /**
     * 统计缓存文件数量、总大小与最近文件
     *
     * 统计口径与 clearTplCache() 完全一致（tpl/ + slider/ + tag/），
     * 避免出现「显示 N 个文件、实际清除 2N 个」的不一致。
     *
     * 供后台“清除缓存”前后展示实时状态使用：清除接口回传该统计，
     * 前端可就地刷新状态，无需用户手动刷新页面。
     *
     * @param int $recentLimit 返回的最近文件条数（按修改时间倒序）
     * @return array ['count'=>int, 'size'=>string, 'total'=>int, 'files'=>array]
     */
    public static function getTplCacheStats($recentLimit = 5) {
        $rich = self::getCacheStats(['page'], $recentLimit);

        $files = [];
        foreach ($rich['files'] as $f) {
            $files[] = [
                'name'  => $f['name'],
                'size'  => $f['size'],
                'mtime' => $f['mtime'],
            ];
        }

        return [
            'count' => $rich['count'],
            'size'  => $rich['size'],
            'total' => $rich['total'],
            'files' => $files,
        ];
    }

    /**
     * 清除一组缓存域
     *
     * @param array $groups        分组白名单（默认页面输出类 + 元数据类）
     * @param bool  $includeStatic 是否一并清除静态产物（默认否：
     *                             删除 static/html/ 会让全站退回动态且无重建补偿）
     * @return int 清除的文件数
     */
    public static function clearCacheDomains(array $groups = ['page', 'meta'], $includeStatic = false) {
        $groups = array_map('strval', (array)$groups);
        if ($includeStatic && !in_array('static', $groups, true)) {
            $groups[] = 'static';
        }

        $cleared = 0;
        foreach (self::cacheDomains() as $def) {
            if (!in_array($def['group'], $groups, true)) {
                continue;
            }
            $cleared += self::clearCacheDomain($def);
        }

        return $cleared;
    }

    /**
     * 统计缓存文件数量、总大小与最近文件（按域分组）
     *
     * @param array $groups        分组白名单（默认页面输出类 + 元数据类）
     * @param int   $recentLimit   返回的最近文件条数（按修改时间倒序）
     * @param bool  $includeStatic 是否纳入静态产物域的统计（tree 域仅统计概览，
     *                             不逐文件列出，避免产物量大时列表爆炸）
     * @return array ['count'=>int,'size'=>string,'total'=>int,'files'=>array,'domains'=>array]
     */
    public static function getCacheStats(array $groups = ['page', 'meta'], $recentLimit = 20, $includeStatic = false) {
        $groups = array_map('strval', (array)$groups);
        if ($includeStatic && !in_array('static', $groups, true)) {
            $groups[] = 'static';
        }

        $stats = ['count' => 0, 'size' => '0 B', 'total' => 0, 'files' => [], 'domains' => []];
        $totalSize = 0;
        $totalCount = 0;
        $fileList = [];

        foreach (self::cacheDomains() as $key => $def) {
            if (!in_array($def['group'], $groups, true)) {
                continue;
            }

            // tree 域（静态产物）：仅统计概览，不逐文件列出
            if ($def['type'] === 'tree') {
                $sum = self::summarizeCacheTree(self::cacheDomainBasePath($def['base']) . '/' . $def['path']);
                $stats['domains'][$key] = [
                    'key'   => $key,
                    'label' => $def['label'],
                    'group' => $def['group'],
                    'type'  => $def['type'],
                    'count' => $sum['count'],
                    'size'  => self::formatBytes($sum['total']),
                    'total' => $sum['total'],
                ];
                $totalSize += $sum['total'];
                $totalCount += $sum['count'];
                continue;
            }

            $files = self::collectCacheDomainFiles($def, $key);
            $domainTotal = 0;
            foreach ($files as $f) {
                $totalSize += $f['size'];
                $domainTotal += $f['size'];
                $fileList[] = $f;
            }
            $stats['domains'][$key] = [
                'key'   => $key,
                'label' => $def['label'],
                'group' => $def['group'],
                'type'  => $def['type'],
                'count' => count($files),
                'size'  => self::formatBytes($domainTotal),
                'total' => $domainTotal,
            ];
            $totalCount += count($files);
        }

        usort($fileList, function ($a, $b) {
            return $b['mtime'] - $a['mtime'];
        });

        $stats['count'] = $totalCount;
        $stats['total'] = $totalSize;
        $stats['size']  = self::formatBytes($totalSize);
        $stats['files'] = array_slice($fileList, 0, max(0, (int)$recentLimit));

        return $stats;
    }

    /**
     * 解析缓存域根路径
     *
     * @param string $base 'cache' | 'static'
     * @return string
     */
    private static function cacheDomainBasePath($base) {
        if ($base === 'static') {
            $root = (defined('STATIC_PATH') && STATIC_PATH !== '') ? STATIC_PATH : dirname(__DIR__, 2) . '/static';
            return rtrim($root, '/\\') . '/html';
        }
        return (defined('CACHE_PATH') && CACHE_PATH !== '') ? CACHE_PATH : dirname(__DIR__, 2) . '/cache';
    }

    /**
     * 清除单个缓存域，返回清除的文件数
     *
     * @param array $def 单个域定义（见 cacheDomains()）
     * @return int
     */
    private static function clearCacheDomain(array $def) {
        $target = self::cacheDomainBasePath($def['base']) . '/' . $def['path'];

        if ($def['type'] === 'file') {
            return (is_file($target) && @unlink($target)) ? 1 : 0;
        }
        if ($def['type'] === 'dir') {
            if (!is_dir($target)) {
                return 0;
            }
            $cleared = 0;
            foreach (glob($target . '/' . $def['pattern']) ?: [] as $file) {
                if (is_file($file) && @unlink($file)) {
                    $cleared++;
                }
            }
            return $cleared;
        }
        if ($def['type'] === 'tree') {
            // 清空目录内容但保留目录本身
            return self::clearCacheTree($target);
        }

        return 0;
    }

    /**
     * 递归清空目录内容（保留传入目录本身）
     *
     * @param string $dir
     * @return int 清除的文件数
     */
    private static function clearCacheTree($dir) {
        if (!is_dir($dir)) {
            return 0;
        }
        $entries = @scandir($dir);
        if ($entries === false) {
            return 0;
        }
        $cleared = 0;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $cleared += self::clearCacheTree($path);
                @rmdir($path);
            } elseif (is_file($path) && @unlink($path)) {
                $cleared++;
            }
        }
        return $cleared;
    }

    /**
     * 收集单个缓存域下的文件清单
     *
     * @param array  $def 单个域定义
     * @param string $key 域名键
     * @return array<int,array> 每项 ['name','path','size'=>int,'mtime'=>int,'domain','group']
     */
    private static function collectCacheDomainFiles(array $def, $key) {
        $base = self::cacheDomainBasePath($def['base']);
        $list = [];

        if ($def['type'] === 'file') {
            $path = $base . '/' . $def['path'];
            if (is_file($path)) {
                $list[] = [
                    'name'   => $def['path'],
                    'path'   => $path,
                    'size'   => (int)filesize($path),
                    'mtime'  => (int)filemtime($path),
                    'domain' => $key,
                    'group'  => $def['group'],
                ];
            }
            return $list;
        }

        $dir = $base . '/' . $def['path'];
        if (!is_dir($dir)) {
            return $list;
        }
        foreach (glob($dir . '/' . $def['pattern']) ?: [] as $f) {
            if (!is_file($f)) {
                continue;
            }
            $list[] = [
                'name'   => $def['path'] . '/' . basename($f),
                'path'   => $f,
                'size'   => (int)filesize($f),
                'mtime'  => (int)filemtime($f),
                'domain' => $key,
                'group'  => $def['group'],
            ];
        }
        return $list;
    }

    /**
     * 概览统计一个目录树（文件数与总大小）
     *
     * @param string $dir
     * @return array ['count'=>int,'total'=>int]
     */
    private static function summarizeCacheTree($dir) {
        $summary = ['count' => 0, 'total' => 0];
        if (!is_dir($dir)) {
            return $summary;
        }
        $entries = @scandir($dir);
        if ($entries === false) {
            return $summary;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $sub = self::summarizeCacheTree($path);
                $summary['count'] += $sub['count'];
                $summary['total'] += $sub['total'];
            } elseif (is_file($path)) {
                $summary['count']++;
                $summary['total'] += (int)filesize($path);
            }
        }
        return $summary;
    }

    /**
     * 字节数格式化为人类可读大小
     *
     * @param int $bytes
     * @return string
     */
    public static function formatBytes($bytes) {
        $bytes = (int)$bytes;
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 2) . ' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 2) . ' KB';
        }
        return $bytes . ' B';
    }
}
