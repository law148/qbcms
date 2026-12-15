<?php
namespace qbcms\Core;

/**
 * 路由器
 * 解析 URL，分发到对应的控制器和方法
 *
 * 支持两种路由方式：
 * 1. 伪静态（web.config / .htaccess 重写后）：index.php?c=List&a=index&id=1
 * 2. REQUEST_URI 直接解析（不依赖伪静态规则）：
 *    /list-1.html、/list/1、/{栏目别名}/{id}.html
 *
 * 前台一级段匹配优先级（固定，避免命名空间重叠）：
 *   1) 系统保留字与既有系统路由（/page/、/topic/、/tag/、/member/ 等）
 *   2) content/{model}/…（旧路径，301 到模型规范地址）
 *   3) 模型访问路径：/{url_prefix}/、/{url_prefix}/page-N/、/{url_prefix}/{id}(.html)?
 *   4) 通用 /{name}-{id}.html、/{name}/{id}、/{name}.html
 *   5) 栏目别名：/{alias}/、/{alias}/{id}(.html)?、/{alias}/page-N/
 *   6) 均未命中 -> 404
 *
 * 兼容 Apache 和 IIS（HTTP_X_ORIGINAL_URL / UNENCODED_URL）
 */
class Router
{
    private $controller;
    private $action;
    private $params;

    /**
     * 解析请求
     */
    public function dispatch() {
        // 优先使用 GET 参数（.htaccess 重写后会设置）
        $controllerName = input('c', '', 'get');
        $actionName     = input('a', '', 'get');

        // 插件路由命中时携带的插件目录名（空表示核心控制器）
        $parsedPlugin = '';

        // 如果 GET 参数中没有控制器，则从 REQUEST_URI 解析
        // 这使得系统不依赖 .htaccess 也能正常工作
        if (empty($controllerName)) {
            $parsed = $this->parseUri();
            if ($parsed === null) {
                (new \qbcms\Core\View())->show404();
                return;
            }
            // 旧路径兼容：parseUri 判定需要跳转时只返回目标地址，
            // 由这里统一发出 301，保持 parseUri 为无副作用的纯解析
            if (isset($parsed['redirect'])) {
                $this->redirect301($parsed['redirect']);
                return;
            }
            $controllerName = $parsed['controller'];
            $actionName     = $parsed['action'];
            $parsedPlugin   = isset($parsed['plugin']) ? (string)$parsed['plugin'] : '';
        }

        // 默认控制器和方法（保留驼峰大小写，见 realControllerName）
        $controllerName = $this->realControllerName($controllerName);
        $controllerName = $controllerName ?: 'Home';
        $actionName     = strtolower($actionName ?: 'index');

        // L5 修复：控制器名/方法名白名单校验，防止类名注入（框架级约束）
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $controllerName)
            || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $actionName)) {
            (new View())->show404();
        }

        // 构造控制器类名：优先核心目录，未命中时尝试已启用插件的控制器
        $class = '\\controller\\' . $controllerName . 'Controller';
        if (!class_exists($class)) {
            $class = $this->resolvePluginController($controllerName, $parsedPlugin);
        }

        if (!class_exists($class)) {
            // 控制器不存在，渲染 404 页面
            (new View())->show404();
        }

        $controller = new $class();

        if (!method_exists($controller, $actionName)) {
            // 方法不存在，渲染 404 页面
            (new View())->show404();
        }

        // 调用控制器方法
        $controller->$actionName();
    }

    /**
     * 解析真实控制器名（保留驼峰大小写）
     *
     * 控制器文件按驼峰命名（如 ContentModelController.php），而 Linux 文件系统区分大小写。
     * 旧写法 ucfirst(strtolower($name)) 会把 ContentModel 归一成 Contentmodel，拼不到类文件。
     * 这里保留原始大小写，并在精确文件缺失时按文件名做一次大小写不敏感匹配（兼容全小写写法）。
     *
     * @param string $name 控制器名
     * @return string 实际控制器名；未命中时原样返回，交由后续 404 或插件解析处理
     */
    private function realControllerName($name) {
        $name = trim((string)$name);
        if ($name === '') {
            return '';
        }
        $name = ucfirst($name);
        $controllerDir = dirname(dirname(__DIR__)) . '/controller';
        if (is_file($controllerDir . '/' . $name . 'Controller.php')) {
            return $name;
        }
        // 精确文件缺失时才扫描目录（大小写敏感文件系统下的兜底）
        foreach ((array)@scandir($controllerDir) as $file) {
            if (substr($file, -4) === '.php'
                && strcasecmp($file, $name . 'Controller.php') === 0) {
                return substr($file, 0, -14); // 去掉 "Controller.php"
            }
        }
        return $name;
    }

    /**
     * 从 REQUEST_URI 解析路由
     * 支持 /list-1.html、/list/1、/{栏目别名}/{id}.html、/{url_prefix}/ 等格式
     * 支持 /alias/ 栏目别名、/topic/alias/ 专题别名、/content/{model}/ 旧路径
     *
     * @return array|null ['controller' => string, 'action' => string]；
     *                    需做旧路径跳转时返回 ['redirect' => string]；无法识别返回 null
     */
    private function parseUri() {
        // IIS URL Rewrite 重写后 SCRIPT_NAME 会变成 /index.php，
        // 原始 URL 保存在 HTTP_X_ORIGINAL_URL 或 UNENCODED_URL 中
        // Apache 直接用 REQUEST_URI
        $uri = $_SERVER['HTTP_X_ORIGINAL_URL']
            ?? $_SERVER['UNENCODED_URL']
            ?? $_SERVER['REQUEST_URI']
            ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);
        $path = trim($path, '/');

        // 去掉子目录前缀（如果项目不在根目录）
        $scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
        if ($scriptDir !== '' && $scriptDir !== '/' && strpos($path, ltrim($scriptDir, '/')) === 0) {
            $path = substr($path, strlen(ltrim($scriptDir, '/')));
            $path = ltrim($path, '/');
        }

        // 空路径 -> 首页
        if ($path === '' || $path === 'index.php') {
            return ['controller' => 'Home', 'action' => 'index'];
        }

        // /page-2/ -> Home@index, page=2
        if (preg_match('/^page-([0-9]+)\/?$/', $path, $m)) {
            $_GET['page'] = $m[1];
            return ['controller' => 'Home', 'action' => 'index'];
        }

        // /search/ -> Search@index（空关键词搜索页）
        if (preg_match('#^search\/?$#', $path)) {
            return ['controller' => 'Search', 'action' => 'index'];
        }

        // /search/关键词/ 或 /search/关键词/all/ -> Search@index
        if (preg_match('#^search/([^/]+)(?:/([^/]+))?\/?$#', $path, $m)) {
            $_GET['keyword'] = $m[1];
            if (!empty($m[2])) {
                $_GET['scope'] = $m[2];
            }
            return ['controller' => 'Search', 'action' => 'index'];
        }

        // /link/apply/ -> Link@apply
        if (preg_match('#^link/apply\/?$#', $path, $m)) {
            return ['controller' => 'Link', 'action' => 'apply'];
        }

        // /link/list/ -> 301 到友情链接展示页的规范地址
        // 历史/别名入口，避免同一页面两个可访问地址
        if (preg_match('#^link\/list\/?$#i', $path)) {
            $dynamic = function_exists('url_rewrite_enabled') && !url_rewrite_enabled();
            return ['redirect' => $dynamic ? '/index.php?c=Link&a=index' : '/link/'];
        }

        // /link/ -> 友情链接展示页
        // 站点建了 alias=link 的栏目时，不在这里拦截，交给后续栏目匹配
        // （由栏目模板 link/list.html 承载，顺带拿到静态化与栏目管理能力）；
        // 未建栏目时回退到内置展示页，保证升级后 /link/ 立即可用。
        if (preg_match('#^link\/?$#i', $path) && !$this->hasCategoryAlias('link')) {
            return ['controller' => 'Link', 'action' => 'index'];
        }

        // /list-1.html -> List@index, id=1
        if (preg_match('/^list-([0-9]+)\.html$/', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'List', 'action' => 'index'];
        }

        // /list/1 -> List@index, id=1
        if (preg_match('#^list/([0-9]+)$#', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'List', 'action' => 'index'];
        }

        // /article-N.html -> 301 跳转到栏目规范详情地址 /{栏目别名}/{id}.html
        // 栏目无别名时保持原行为，直接由 Article@index 兜底渲染
        if (preg_match('/^article-([0-9]+)[.]html$/', $path, $m)) {
            $alias = function_exists('article_category_alias') ? article_category_alias((int)$m[1]) : '';
            if ($alias !== '') {
                // 完全动态模式：301 目标改为查询串地址，避免跳回伪静态
                if (function_exists('url_rewrite_enabled') && !url_rewrite_enabled()) {
                    return ['redirect' => '/index.php?c=Article&a=index&id=' . (int)$m[1]];
                }
                return ['redirect' => '/' . $alias . '/' . (int)$m[1] . '.html'];
            }
            $_GET['id'] = $m[1];
            return ['controller' => 'Article', 'action' => 'index'];
        }

        // /article/1 -> Article@index, id=1
        if (preg_match('#^article/([0-9]+)$#', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'Article', 'action' => 'index'];
        }

        // /page/{seg}.html、/page/{seg} -> Page@show
        // 纯数字段按 ID 寻址（/page/1.html），其余按别名寻址（/page/about-us.html）
        // 兼容旧地址 /page/{别名}/，不加 301
        if (preg_match('#^page/([a-zA-Z0-9\-]+)(?:\.html)?/?$#', $path, $m)) {
            if (ctype_digit($m[1])) {
                $_GET['id'] = $m[1];
            } else {
                $_GET['alias'] = $m[1];
            }
            return ['controller' => 'Page', 'action' => 'show'];
        }

        // /topic/alias/ -> Topic@show, alias=xxx
        if (preg_match('#^topic/([a-zA-Z0-9\-]+)/?$#', $path, $m)) {
            $_GET['alias'] = $m[1];
            return ['controller' => 'Topic', 'action' => 'show'];
        }

        // /topic -> Topic@index (专题列表页)
        if ($path === 'topic') {
            return ['controller' => 'Topic', 'action' => 'index'];
        }

        // /topic-N.html -> Topic@show, id=N
        if (preg_match('/^topic-([0-9]+)\.html$/', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'Topic', 'action' => 'show'];
        }

        // /topic/N -> Topic@show, id=N
        if (preg_match('#^topic/([0-9]+)$#', $path, $m)) {
            $_GET['id'] = $m[1];
            return ['controller' => 'Topic', 'action' => 'show'];
        }

        // /tag/ -> Tag@cloud (标签云页)
        if ($path === 'tag') {
            return ['controller' => 'Tag', 'action' => 'cloud'];
        }

        // /tag/标签名/ -> Tag@lists, name=xxx (支持中文标签名)
        if (preg_match('#^tag/(.+?)/?$#', $path, $m)) {
            $_GET['name'] = $m[1];
            return ['controller' => 'Tag', 'action' => 'lists'];
        }

        // /member/login -> Member@login (会员中心)
        if (preg_match('#^member/([a-zA-Z]+)$#', $path, $m)) {
            return ['controller' => 'Member', 'action' => $m[1]];
        }

        // /contribution/list -> Contribution@list (投稿中心)
        if (preg_match('#^contribution/([a-zA-Z]+)$#', $path, $m)) {
            return ['controller' => 'Contribution', 'action' => $m[1]];
        }

        // /business -> Business@catalog (业务办理目录：当前可办理的业务与入口)
        if ($path === 'business' || $path === 'business/') {
            return ['controller' => 'Business', 'action' => 'catalog'];
        }

        // /business/form|submit|catalog|receipt|mine -> Business@action (通用业务办理，B1)
        if (preg_match('#^business/([a-zA-Z]+)$#', $path, $m)) {
            return ['controller' => 'Business', 'action' => $m[1]];
        }

        // 插件声明路由优先匹配（消费 Plugin::routes()；命中后由 dispatch 解析插件控制器）
        $pluginHit = $this->matchPluginRoutes($path);
        if ($pluginHit !== null) {
            return $pluginHit;
        }

        // 旧路径兼容：/content/{model}/… 统一 301 到模型规范地址（/{url_prefix}/…）
        // 模型不存在、已停用、系统内置或以栏目别名承载时，规范基址为空 -> 视为 404
        if (preg_match('#^content/([a-z][a-z0-9_]{0,63})(?:/([0-9]+)(?:[.]html)?|/page-([0-9]+))?/?$#', $path, $m)) {
            $base = $this->modelCanonicalBase($m[1]);
            if ($base === '') {
                return null;
            }
            // 完全动态模式：301 目标改为查询串地址
            if (function_exists('url_rewrite_enabled') && !url_rewrite_enabled()) {
                if (!empty($m[2])) {
                    return ['redirect' => '/index.php?c=Content&a=show&name=' . rawurlencode($m[1]) . '&id=' . (int)$m[2]];
                }
                $dynList = '/index.php?c=Content&a=index&name=' . rawurlencode($m[1]);
                if (!empty($m[3])) {
                    $dynList .= '&page=' . (int)$m[3];
                }
                return ['redirect' => $dynList];
            }
            if (!empty($m[2])) {
                return ['redirect' => $base . '/' . $m[2] . '.html'];
            }
            if (!empty($m[3])) {
                return ['redirect' => $base . '/page-' . $m[3] . '/'];
            }
            return ['redirect' => $base . '/'];
        }

        // 旧模型前缀兼容：url_mode=category 的模型不再注册独立前缀，旧地址 301 到栏目别名地址
        $segOld = explode('/', $path)[0];
        if ($segOld !== '' && !$this->hasCategoryAlias($segOld)) {
            try {
                $dbOld = Database::getInstance();
                $mrow  = $dbOld->fetch(
                    'SELECT name, options FROM ' . $dbOld->table('models')
                    . ' WHERE status = 1 AND (name = ? OR table_name = ?) LIMIT 1',
                    [$segOld, $segOld]
                );
                if ($mrow) {
                    $mopts = json_decode((string)$mrow['options'], true);
                    $mmode = (is_array($mopts) && isset($mopts['url_mode'])) ? strtolower(trim((string)$mopts['url_mode'])) : 'prefix';
                    if ($mmode === 'category') {
                        $mrest = trim(substr($path, strlen($segOld)), '/');
                        $mbase = function_exists('model_url_base') ? model_url_base((string)$mrow['name']) : '';
                        if ($mbase !== '' && strpos($mbase, '/content/') !== 0) {
                            if ($mrest === '') {
                                return ['redirect' => $mbase . '/'];
                            }
                            if (preg_match('/^page-([0-9]+)$/', $mrest, $pm2)) {
                                return ['redirect' => $mbase . '/page-' . (int)$pm2[1] . '/'];
                            }
                            if (preg_match('/^([0-9]+)(?:[.]html)?$/', $mrest, $dm2)) {
                                return ['redirect' => $mbase . '/' . (int)$dm2[1] . '.html'];
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                // 兼容跳转失败不影响后续路由
            }
        }

        // 模型访问路径：/{url_prefix}/、/{url_prefix}/page-N/、/{url_prefix}/{id}(.html)?
        $prefixMap = $this->modelPrefixMap();
        if (!empty($prefixMap)) {
            $seg0 = explode('/', $path)[0];
            if (isset($prefixMap[$seg0]) && !$this->hasCategoryAlias($seg0)) {
                $rest = trim(substr($path, strlen($seg0)), '/');
                if ($rest === '') {
                    $_GET['name'] = $prefixMap[$seg0];
                    return ['controller' => 'Content', 'action' => 'index'];
                }
                if (preg_match('/^page-([0-9]+)$/', $rest, $pm)) {
                    $_GET['name'] = $prefixMap[$seg0];
                    $_GET['page'] = $pm[1];
                    return ['controller' => 'Content', 'action' => 'index'];
                }
                if (preg_match('/^([0-9]+)(?:[.]html)?$/', $rest, $dm)) {
                    $_GET['name'] = $prefixMap[$seg0];
                    $_GET['id'] = $dm[1];
                    return ['controller' => 'Content', 'action' => 'show'];
                }
            }
        }

        // 通用格式：/xxx-1.html 或 /xxx/1
        if (preg_match('/^([a-zA-Z]+)-([0-9]+)\.html$/', $path, $m)) {
            $_GET['id'] = $m[2];
            return ['controller' => ucfirst($m[1]), 'action' => 'index'];
        }
        if (preg_match('#^([a-zA-Z]+)/([0-9]+)$#', $path, $m)) {
            $_GET['id'] = $m[2];
            return ['controller' => ucfirst($m[1]), 'action' => 'index'];
        }

        // 单页模式：/guestbook.html -> Guestbook@index
        if (preg_match('/^([a-zA-Z]+)\.html$/', $path, $m)) {
            return ['controller' => ucfirst($m[1]), 'action' => 'index'];
        }

        // 尝试匹配栏目别名：/{alias}/、/{alias}/{id}(.html)?、/{alias}/page-N/
        // 排除已知控制器和保留路径
        $reserved = array_unique(array_merge(
            ['admin', 'install', 'uploads', 'template', 'assets', 'captcha.php', 'favicon.ico', 'topic', 'page', 'list', 'article', 'search', 'member', 'guestbook', 'sitemap', 'tag', 'content', 'business'],
            Manifest::RESERVED_SEGMENTS
        ));
        $firstSeg = explode('/', $path)[0];
        if (!in_array($firstSeg, $reserved) && preg_match('#^([a-zA-Z0-9-]+)(?:/([0-9]+)(?:[.]html)?|/page-([0-9]+))?/?$#', $path, $m)) {
            $alias = $m[1];
            // 查库确认为有效栏目别名，并按栏目绑定的内容模型决定控制器
            try {
                $db = Database::getInstance();
                $cat = $db->fetch(
                    // 显示/隐藏只影响前台导航，栏目页可直链访问；可用性统一由 status 决定
                    "SELECT * FROM " . $db->table('categories') . " WHERE alias = ? AND status = 1 LIMIT 1",
                    [$alias]
                );
                if ($cat) {
                    $catModel = isset($cat['model']) ? strtolower(trim((string)$cat['model'])) : '';
                    if (!empty($m[2])) {
                        $_GET['id'] = $m[2];
                        if ($catModel !== '' && $catModel !== 'article') {
                            $_GET['name'] = $catModel;
                            // 栏目作用域：详情页据此校验内容归属（非本栏目内容返回 404）
                            $_GET['category_id'] = (int)$cat['id'];
                            return ['controller' => 'Content', 'action' => 'show'];
                        }
                        // 文章详情同样携带栏目作用域，用于所属栏目校验
                        $_GET['category_id'] = (int)$cat['id'];
                        return ['controller' => 'Article', 'action' => 'index'];
                    }
                    $_GET['id'] = $cat['id'];
                    if (!empty($m[3])) {
                        $_GET['page'] = $m[3];
                    }
                    return ['controller' => 'List', 'action' => 'index'];
                }
            } catch (\Exception $e) {}
        }

        // 无法识别的路径，返回 null 表示 404
        return null;
    }

    /**
     * 匹配插件声明的前台路由（PluginManager::getRoutes 消费 Plugin::routes()）
     * pattern 约定为正则表达式（可含捕获组，首捕获组注入 $_GET['id']）
     *
     * @param string $path 已去前导斜杠的路径
     * @return array|null ['controller' => string, 'action' => string, 'plugin' => string]；未命中返回 null
     */
    private function matchPluginRoutes($path)
    {
        try {
            $pluginRoutes = (new \qbcms\Core\PluginManager())->getRoutes();
        } catch (\Throwable $e) {
            // 插件系统异常不阻断核心路由
            return null;
        }
        if (empty($pluginRoutes)) {
            return null;
        }

        $uriPath = '/' . $path;
        foreach ($pluginRoutes as $route) {
            $pattern = isset($route['pattern']) ? (string)$route['pattern'] : '';
            if ($pattern === '') {
                continue;
            }
            if (!preg_match('#^' . $pattern . '$#', $uriPath, $m)) {
                continue;
            }
            if (isset($m[1]) && $m[1] !== '') {
                $_GET['id'] = $m[1];
            }
            return [
                'controller' => ucfirst((string)($route['controller'] ?? 'Home')),
                'action'     => strtolower((string)($route['action'] ?? 'index')),
                'plugin'     => strtolower((string)($route['plugin'] ?? '')),
            ];
        }
        return null;
    }

    /**
     * 解析插件前台控制器类名
     * 优先尝试声明路由命中的插件（$preferPlugin），否则遍历所有已启用插件
     *
     * @param string $controllerName 控制器名（CamelCase）
     * @param string $preferPlugin   插件路由命中时携带的插件目录名
     * @return string 完整类名；未找到返回空字符串
     */
    private function resolvePluginController($controllerName, $preferPlugin = '')
    {
        try {
            $pm = new \qbcms\Core\PluginManager();
            $candidates = [];
            if ($preferPlugin !== '') {
                $candidates[] = $preferPlugin;
            }
            foreach ($pm->getEnabled() as $name => $meta) {
                if ($name !== $preferPlugin) {
                    $candidates[] = $name;
                }
            }
            foreach ($candidates as $pluginName) {
                $safeName = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$pluginName));
                if ($safeName === '') {
                    continue;
                }
                $candidate = '\\plugin\\' . $safeName . '\\controller\\' . $controllerName . 'Controller';
                if (class_exists($candidate)) {
                    return $candidate;
                }
            }
        } catch (\Throwable $e) {
            // 插件不可用时回退到核心 404
        }
        return '';
    }

    /**
     * 自定义模型一级段映射（仅 url_mode=prefix 的启用模型）
     * @return array url_prefix => 模型标识
     */
    private function modelPrefixMap()
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $map = [];
        try {
            foreach (ModelRegistry::instance()->all(true) as $def) {
                if (!empty($def['is_system'])) {
                    continue;
                }
                $options = isset($def['options']) && is_array($def['options']) ? $def['options'] : [];
                $mode = isset($options['url_mode']) ? strtolower(trim((string)$options['url_mode'])) : 'prefix';
                if ($mode === 'category') {
                    continue;
                }
                $prefix = isset($options['url_prefix']) ? trim((string)$options['url_prefix']) : '';
                if ($prefix === '') {
                    $prefix = isset($def['name']) ? (string)$def['name'] : '';
                }
                $prefix = preg_replace('/[^A-Za-z0-9-]/', '', $prefix);
                if ($prefix === '') {
                    continue;
                }
                $map[$prefix] = isset($def['name']) ? (string)$def['name'] : $prefix;
            }
        } catch (\Throwable $e) {
            $map = [];
        }
        return $map;
    }

    /**
     * 指定路径段是否存在栏目别名（含停用/隐藏栏目）
     *
     * 模型前缀与栏目别名同名时，交给栏目路由处理；若别名已停用/隐藏，
     * 后续别名分支不会再命中，从而返回 404，而不是退化到模型全量列表。
     *
     * @param string $alias
     * @return bool
     */
    private function hasCategoryAlias($alias)
    {
        static $cache = [];
        $alias = (string)$alias;
        if ($alias === '') {
            return false;
        }
        if (array_key_exists($alias, $cache)) {
            return $cache[$alias];
        }
        try {
            $db = Database::getInstance();
            $n = (int)$db->fetchColumn(
                'SELECT COUNT(*) FROM ' . $db->table('categories') . ' WHERE alias = ? LIMIT 1',
                [$alias]
            );
            $cache[$alias] = $n > 0;
        } catch (\Throwable $e) {
            $cache[$alias] = false;
        }
        return $cache[$alias];
    }

    /**
     * 模型的规范访问基址（旧路径 301 使用）
     * @param string $name 模型标识
     * @return string 以 / 开头；模型不可用或仍以 content 旧址承载时返回空串
     */
    private function modelCanonicalBase($name)
    {
        if (!function_exists('model_url_base')) {
            return '';
        }
        try {
            $base = (string)model_url_base($name);
        } catch (\Throwable $e) {
            return '';
        }
        if ($base === '') {
            return '';
        }
        $base = '/' . ltrim($base, '/');
        if (strpos($base, '/content/') === 0) {
            return '';
        }
        return $base;
    }

    /**
     * 发出 301 永久重定向（仅用于旧路径兼容跳转）
     * @param string $target 目标地址（必须以 / 开头）
     */
    private function redirect301($target)
    {
        if ($target === '' || strpos($target, '/') !== 0) {
            return;
        }
        if (!headers_sent()) {
            header('Location: ' . $target, true, 301);
        }
        exit;
    }

}
