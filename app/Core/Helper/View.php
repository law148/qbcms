<?php
/**
 * View.php
 * URL生成、视图辅助、模板Hook、面包屑、输入过滤、会员中心链接与侧边栏
 */

/**
 * 触发 Hook 动作（Action）
 * 全局快捷函数，便于在业务代码中直接调用
 *
 * @param string $event 事件标识
 * @param mixed  ...$args 传递给监听器的参数
 * @return void
 */
function hook($event, ...$args)
{
    \qbcms\Core\Hook::getInstance()->trigger($event, ...$args);
}
/**
 * 触发 Hook 过滤（Filter）
 * 全局快捷函数，便于在业务代码中直接过滤数据
 *
 * @param string $event 事件标识
 * @param mixed  $value 初始值
 * @param mixed  ...$args 额外参数
 * @return mixed 经过监听器修改后的值
 */
function apply_filter($event, $value, ...$args)
{
    return \qbcms\Core\Hook::getInstance()->filter($event, $value, ...$args);
}
/**
 * 伪静态地址开关
 *
 * 取值优先级：站点设置 `url_rewrite`（'1' 开 / '0' 关）→ 常量 URL_REWRITE → 默认开启。
 * 老站点没有该设置项时回退常量，行为与升级前完全一致。
 * 单请求内静态缓存，保存设置后由 clear_site_config() 的重载机制刷新。
 *
 * @return bool
 */
function url_rewrite_enabled() {
    static $enabled = null;
    if ($enabled !== null) {
        return $enabled;
    }
    $setting = '';
    if (function_exists('site_config')) {
        $setting = (string)site_config('url_rewrite', '');
    }
    if ($setting === '1') {
        $enabled = true;
    } elseif ($setting === '0') {
        $enabled = false;
    } else {
        $enabled = defined('URL_REWRITE') ? (bool)URL_REWRITE : true;
    }
    return $enabled;
}

/**
 * 静态 HTML 是否可用于当前请求
 *
 * 方案 A：完全动态模式下静态化一律视为关闭（不改站点已存的开关值，只在判断处联动），
 * 避免产出无人访问的产物、也避免"链接是动态、打开却是旧静态"的错位。
 *
 * @return bool
 */
function html_static_enabled() {
    return url_rewrite_enabled() && function_exists('site_config')
        && site_config('html_static_enable', '0') === '1';
}

/**
 * 静态 HTML 自动更新是否启用（需同时满足静态生成开关与自动开关）
 * @return bool
 */
function html_static_auto_enabled() {
    return html_static_enabled() && site_config('html_static_auto', '0') === '1';
}

/**
 * URL 生成
 * 根据参数生成友好的 URL
 * @param string $controller 控制器名
 * @param string $action 方法名
 * @param array $params 额外参数
 * @return string
 */
function url($controller = 'Index', $action = 'index', $params = []) {
    $base = SITE_URL ?: '';

    // 伪静态模式：URL_REWRITE=true 时生成简洁 URL
    if (url_rewrite_enabled()) {
        // 首页 / 首页分页
        if ($controller === 'Home' || $controller === 'Index') {
            if (empty($params)) {
                return $base . '/';
            }
            if (isset($params['page'])) {
                return $base . '/page-' . (int)$params['page'] . '/';
            }
        }
        // 搜索
        if ($controller === 'Search') {
            $kw = isset($params['keyword']) ? urlencode($params['keyword']) : '';
            $scope = isset($params['scope']) ? urlencode($params['scope']) : '';
            if (empty($kw)) {
                return $base . '/search/';
            }
            if ($scope && $scope !== 'all') {
                return $base . '/search/' . $kw . '/' . $scope . '/';
            }
            return $base . '/search/' . $kw . '/';
        }
        // 友情链接申请
        if ($controller === 'Link' && $action === 'apply') {
            return $base . '/link/apply/';
        }
        // 留言板分页
        if ($controller === 'Guestbook' && $action === 'index') {
            $page = isset($params['page']) ? (int)$params['page'] : 1;
            $cat = isset($params['cat_id']) ? (int)$params['cat_id'] : 0;
            if ($page === 1 && $cat === 0) {
                return $base . '/guestbook/';
            }
            if ($cat > 0) {
                return $base . '/guestbook/cat-' . $cat . '/page-' . $page . '/';
            }
            return $base . '/guestbook/page-' . $page . '/';
        }
    }

    // 默认模式：index.php?c=xxx&a=xxx
    $url = $base . '/index.php?c=' . $controller . '&a=' . $action;
    if (!empty($params)) {
        foreach ($params as $k => $v) {
            $url .= '&' . $k . '=' . urlencode($v);
        }
    }
    return $url;
}
/**
 * 生成栏目链接
 * 如果栏目有 alias 则生成语义化 URL /alias/，否则回退到 /list-N.html
 * @param int|array $id 栏目 ID 或栏目数组（含 id 和 alias）
 * @return string
 */
function list_url($id) {
    $base  = SITE_URL ?: '';
    $alias = '';

    // 如果传入数组，先取其中的 alias（模式判断优先于别名，完全动态时一律走查询串）
    if (is_array($id)) {
        $alias = trim((string)($id['alias'] ?? ''));
        $id = (int)($id['id'] ?? 0);
    } else {
        $id = (int)$id;
    }

    // 完全动态模式：统一回退到查询串地址
    if (!url_rewrite_enabled()) {
        return $base . '/index.php?c=List&a=index&id=' . $id;
    }

    // 尝试从缓存中查找别名
    if ($alias === '') {
        $alias = get_category_alias($id);
    }
    if ($alias !== '') {
        return $base . '/' . $alias . '/';
    }

    return $base . '/list-' . $id . '.html';
}
/**
 * 生成栏目的前台链接（按栏目绑定的内容模型分派）
 *
 * 规则（模型缺失、停用或非自定义模型时一律回退栏目别名，保证不破坏现状）：
 *   空 / article（内置）            -> /{栏目别名}/
 *   内置 page                       -> /{栏目别名}/（未绑定）或 /page/{单页别名}.html（已绑定单页）
 *   内置 topic                      -> /topic/{专题别名}/（已关联专题）或 /topic/（未关联）
 *   内置 guestbook（留言）          -> /guestbook.html（留言本地址）
 *   自定义模型 url_mode=category    -> /{栏目别名}/
 *   自定义模型 url_mode=prefix      -> content_list_url(模型标识)（默认）
 *
 * @param array|int $cat 栏目数组（含 id/alias/model）或栏目 ID
 * @return string
 */
/**
 * 解析栏目通用转向目标地址
 * 支持 link_type：category（站内栏目）/ content（站内内容）/ external（外部链接）/ file（文件）/ mail（邮件）
 * 地址无效或类型未知返回空串，由调用方回退默认行为
 *
 * @param array $cat 栏目数组（含 link_type 与 link_url）
 * @return string 可直接使用的前台地址，空串表示无转向
 */
function category_link_target($cat) {
    if (!is_array($cat)) {
        return '';
    }
    $type = isset($cat['link_type']) ? strtolower(trim((string)$cat['link_type'])) : 'default';
    $url  = isset($cat['link_url']) ? trim((string)$cat['link_url']) : '';
    if ($type === 'default' || $type === '' || $url === '') {
        return '';
    }
    if ($type === 'category') {
        return ctype_digit($url) ? list_url((int)$url) : '';
    }
    if ($type === 'content') {
        return ctype_digit($url) ? page_url((int)$url) : '';
    }
    if ($type === 'external' || $type === 'file') {
        return $url;
    }
    if ($type === 'mail') {
        return 'mailto:' . $url;
    }
    return '';
}

function category_url($cat) {
    if (!is_array($cat)) {
        return list_url($cat);
    }

    // 通用转向优先：命中有效目标时直接返回，不再按模型分派
    $linkTarget = category_link_target($cat);
    if ($linkTarget !== '') {
        return $linkTarget;
    }

    $model = isset($cat['model']) ? strtolower(trim((string)$cat['model'])) : '';
    if ($model === '' || $model === 'article') {
        return list_url($cat);
    }

    // 内置 page：绑定已有单页时指向该单页地址，否则由栏目别名承载
    if ($model === 'page') {
        $pageId = isset($cat['page_id']) ? (int)$cat['page_id'] : 0;
        if ($pageId > 0 && function_exists('page_url')) {
            return page_url($pageId);
        }
        return list_url($cat);
    }

    // 留言：栏目只作入口，链接落到留言本地址
    if ($model === 'guestbook') {
        return function_exists('guestbook_url') ? guestbook_url() : list_url($cat);
    }

    // 内置 topic：栏目是专题入口，链接落到专题地址（未关联则落到专题列表）
    if ($model === 'topic') {
        $topicId = isset($cat['topic_id']) ? (int)$cat['topic_id'] : 0;
        if ($topicId > 0 && function_exists('topic_url')) {
            return topic_url($topicId);
        }
        return function_exists('topic_list_url') ? topic_list_url() : list_url($cat);
    }

    try {
        $registry = \qbcms\Core\ModelRegistry::instance();
        if (!$registry->has($model) || $registry->isSystem($model)) {
            return list_url($cat);
        }
        $def = $registry->get($model);
        if (!is_array($def) || (int)$def['status'] !== 1) {
            return list_url($cat);
        }
        $opts = isset($def['options']) && is_array($def['options']) ? $def['options'] : [];
        $mode = isset($opts['url_mode']) ? strtolower(trim((string)$opts['url_mode'])) : 'prefix';
        if ($mode === 'category') {
            return list_url($cat);
        }
        return content_list_url($model);
    } catch (\Throwable $e) {
        return list_url($cat);
    }
}
/**
 * 生成文章链接
 * 有栏目别名时输出 /{栏目别名}/{id}.html（与 Router 栏目详情分支口径一致）
 * @param int    $id    文章 ID
 * @param string $alias 栏目别名（留空则按文章所属栏目自动查询）
 * @return string
 */
function article_url($id, $alias = '') {
    $base = SITE_URL ?: '';
    $id = (int)$id;

    // 完全动态模式：统一回退到查询串地址（不再依赖栏目别名）
    if (!url_rewrite_enabled()) {
        return $base . '/index.php?c=Article&a=index&id=' . $id;
    }

    if ($alias === '') {
        $alias = article_category_alias($id);
    }
    if ($alias !== '') {
        return $base . '/' . $alias . '/' . $id . '.html';
    }
    return $base . '/article-' . $id . '.html';
}
/**
 * 生成单页链接
 * 如果单页有 alias 则生成语义化 URL /page/alias.html，否则回退到 /index.php?c=Page&a=show&id=N
 * @param int|array $id 单页 ID 或单页数组（含 id 和 alias）
 * @return string
 */
function page_url($id) {
    $base = SITE_URL ?: '';
    $alias = '';

    // 如果传入数组，直接使用其中的 alias
    if (is_array($id)) {
        $alias = trim((string)($id['alias'] ?? ''));
        $id = (int)($id['id'] ?? 0);
    } else {
        $id = (int)$id;
    }

    // 完全动态模式：统一回退到查询串地址
    if (!url_rewrite_enabled()) {
        return $base . '/index.php?c=Page&a=show&id=' . $id;
    }

    // 尝试从缓存中查找别名
    if ($alias === '') {
        $alias = get_page_alias($id);
    }
    if ($alias !== '') {
        return $base . '/page/' . $alias . '.html';
    }

    return $base . '/index.php?c=Page&a=show&id=' . $id;
}
/**
 * 从数据库缓存中获取单页别名
 * @param int $id 单页 ID
 * @return string 别名（无则空字符串）
 */
function get_page_alias($id) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            $db = \qbcms\Core\Database::getInstance();
            $rows = $db->fetchAll("SELECT id, alias FROM " . $db->table('pages') . " WHERE alias IS NOT NULL AND alias != ''");
            foreach ($rows as $row) {
                $cache[(int)$row['id']] = $row['alias'];
            }
        } catch (\Exception $e) {}
    }
    return $cache[(int)$id] ?? '';
}
/**
 * 生成专题链接
 * 如果专题有 alias 则生成语义化 URL /topic/alias/，否则回退到 /index.php?c=Topic&a=show&id=N
 * @param int|array $id 专题 ID 或专题数组（含 id 和 alias）
 * @return string
 */
function topic_url($id) {
    $base = SITE_URL ?: '';
    $alias = '';

    // 如果传入数组，直接使用其中的 alias
    if (is_array($id)) {
        $alias = trim((string)($id['alias'] ?? ''));
        $id = (int)($id['id'] ?? 0);
    } else {
        $id = (int)$id;
    }

    // 完全动态模式：统一回退到查询串地址
    if (!url_rewrite_enabled()) {
        return $base . '/index.php?c=Topic&a=show&id=' . $id;
    }

    // 尝试从缓存中查找别名
    if ($alias === '') {
        $alias = get_topic_alias($id);
    }
    if ($alias !== '') {
        return $base . '/topic/' . $alias . '/';
    }

    return $base . '/index.php?c=Topic&a=show&id=' . $id;
}
/**
 * 生成专题列表页链接
 */
function topic_list_url() {
    $base = SITE_URL ?: '';
    if (!url_rewrite_enabled()) {
        return $base . '/index.php?c=Topic&a=index';
    }
    return $base . '/topic/';
}
/**
 * 生成标签文章列表页链接
 * 标签名可能包含中文，需 URL 编码
 * @param string $name 标签名称
 * @return string
 */
function tag_url($name) {
    $base = SITE_URL ?: '';
    if (!url_rewrite_enabled()) {
        return $base . '/index.php?c=Tag&a=lists&name=' . rawurlencode($name);
    }
    return $base . '/tag/' . rawurlencode($name) . '/';
}
/**
 * 生成标签云页面链接
 */
function tag_cloud_url() {
    $base = SITE_URL ?: '';
    if (!url_rewrite_enabled()) {
        return $base . '/index.php?c=Tag&a=cloud';
    }
    return $base . '/tag/';
}
/**
 * 取模型在栏目承载模式下绑定的第一个栏目别名
 * @param string $name 模型标识
 * @return string 栏目别名（无则空字符串）
 */
function model_category_alias($name) {
    static $cache = [];
    $name = strtolower(trim((string)$name));
    if ($name === '') {
        return '';
    }
    if (array_key_exists($name, $cache)) {
        return $cache[$name];
    }
    $alias = '';
    try {
        $db = \qbcms\Core\Database::getInstance();
        $row = $db->fetch(
            "SELECT alias FROM " . $db->table('categories')
            . " WHERE model = ? AND status = 1 AND alias IS NOT NULL AND alias != '' ORDER BY id ASC LIMIT 1",
            [$name]
        );
        if (is_array($row) && isset($row['alias'])) {
            $alias = (string)$row['alias'];
        }
    } catch (\Exception $e) {}
    $cache[$name] = $alias;
    return $alias;
}

/**
 * 生成模型的规范访问基址（与 Router 的模型一级段/栏目别名口径一致）
 *  - 模型不可用、系统内置            -> /content/{name}（保持旧口径，交由旧路径 301 处理）
 *  - url_mode=category 且有绑定别名   -> /{栏目别名}
 *  - url_mode=prefix（默认）         -> /{url_prefix}
 * @param string $name 模型标识
 * @return string 以 / 开头
 */
function model_url_base($name) {
    $name = strtolower(preg_replace('/[^A-Za-z0-9_]/', '', (string)$name));
    if ($name === '') {
        return '/content/';
    }
    $prefix = $name;
    $mode = 'prefix';
    $usable = false;
    try {
        $registry = \qbcms\Core\ModelRegistry::instance();
        if ($registry->has($name) && !$registry->isSystem($name)) {
            $def = $registry->get($name);
            if (is_array($def) && (int)$def['status'] === 1) {
                $usable = true;
                $opts = isset($def['options']) && is_array($def['options']) ? $def['options'] : [];
                $mode = isset($opts['url_mode']) ? strtolower(trim((string)$opts['url_mode'])) : 'prefix';
                if ($mode !== 'category') {
                    $mode = 'prefix';
                }
                $p = isset($opts['url_prefix']) ? trim((string)$opts['url_prefix']) : '';
                if ($p !== '') {
                    $p = preg_replace('/[^A-Za-z0-9-]/', '', $p);
                    if ($p !== '') {
                        $prefix = $p;
                    }
                }
            }
        }
    } catch (\Throwable $e) {
        $usable = false;
    }
    if (!$usable) {
        return '/content/' . $name;
    }
    if ($mode === 'category') {
        $alias = model_category_alias($name);
        if ($alias !== '') {
            return '/' . $alias;
        }
        return '/content/' . $name;
    }
    return '/' . $prefix;
}
/**
 * 生成动态内容模型列表页链接
 *
 * URL_REWRITE 开启时按模型规范基址生成：/{url_prefix}/、/{url_prefix}/page-N
 * （url_mode=category 且已绑定栏目时使用 /{栏目别名}/）
 * 否则回退：/index.php?c=Content&a=index&name={model}&page=N
 *
 * @param string $name   模型标识
 * @param int    $page   页码（1 为首页，可省略）
 * @param array  $params 附加查询参数（如 keyword）
 * @return string
 */
function content_list_url($name, $page = 1, array $params = []) {
    $base = SITE_URL ?: '';
    $name = strtolower(preg_replace('/[^A-Za-z0-9_]/', '', (string)$name));
    $page = max(1, (int)$page);

    if (url_rewrite_enabled()) {
        $query = !empty($params) ? '?' . http_build_query($params) : '';
        $root  = model_url_base($name);
        if ($page > 1) {
            return $base . $root . '/page-' . $page . '/' . $query;
        }
        return $base . $root . '/' . $query;
    }

    $q = ['c' => 'Content', 'a' => 'index', 'name' => $name];
    if ($page > 1) {
        $q['page'] = $page;
    }
    return $base . '/index.php?' . http_build_query(array_merge($q, $params));
}
/**
 * 生成动态内容模型详情页链接
 *
 * URL_REWRITE 开启时按模型规范基址生成：/{url_prefix}/{id}.html
 * 内置单页模型 page 统一走语义化地址 /page/{别名}.html
 * （无别名回退 /index.php?c=Page&a=show&id=N，避免落到 /content/page/{id}.html）
 * 否则回退：/index.php?c=Content&a=show&name={model}&id=N
 *
 * @param string $name 模型标识
 * @param int    $id   记录 ID
 * @return string
 */
function content_url($name, $id) {
    $base = SITE_URL ?: '';
    $name = strtolower(preg_replace('/[^A-Za-z0-9_]/', '', (string)$name));
    $id   = (int)$id;

    // 内置单页模型：统一生成 /page/{别名}.html
    if ($name === 'page' && function_exists('page_url')) {
        return page_url($id);
    }

    if (url_rewrite_enabled()) {
        return $base . model_url_base($name) . '/' . $id . '.html';
    }
    return $base . '/index.php?c=Content&a=show&name=' . $name . '&id=' . $id;
}
/**
 * 获取文章的标签列表（预渲染为 HTML 链接）
 * @param int $articleId 文章 ID
 * @return string HTML 链接串（如 <a href="...">标签1</a> <a href="...">标签2</a>）
 */
function article_tags($articleId) {
    static $model = null;
    if ($model === null) {
        $model = new \model\ArticleTagModel();
    }
    $tags = $model->getTagsByArticle($articleId);
    if (empty($tags['list'])) return '';
    $html = '';
    foreach ($tags['list'] as $t) {
        $html .= '<a href="' . tag_url($t['name']) . '" class="article-tag-link">' . e($t['name']) . '</a>';
    }
    return $html;
}
/**
 * 从数据库缓存中获取栏目别名
 * @param int $id 栏目 ID
 * @return string 别名（无则空字符串）
 */
function get_category_alias($id) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            $db = \qbcms\Core\Database::getInstance();
            $rows = $db->fetchAll("SELECT id, alias FROM " . $db->table('categories') . " WHERE alias IS NOT NULL AND alias != ''");
            foreach ($rows as $row) {
                $cache[(int)$row['id']] = $row['alias'];
            }
        } catch (\Exception $e) {}
    }
    return $cache[(int)$id] ?? '';
}
/**
 * 从数据库缓存中获取文章所属栏目的别名
 * @param int $id 文章 ID
 * @return string 栏目别名（无则空字符串）
 */
function article_category_alias($id) {
    static $cache = [];
    $id = (int)$id;
    if ($id <= 0) {
        return '';
    }
    if (array_key_exists($id, $cache)) {
        return $cache[$id];
    }
    $alias = '';
    try {
        $db = \qbcms\Core\Database::getInstance();
        $row = $db->fetch(
            "SELECT c.alias AS calias FROM " . $db->table('articles') . " a"
            . " LEFT JOIN " . $db->table('categories') . " c ON c.id = a.category_id"
            . " WHERE a.id = ? LIMIT 1",
            [$id]
        );
        if (is_array($row) && isset($row['calias'])) {
            $alias = (string)$row['calias'];
        }
    } catch (\Exception $e) {}
    $cache[$id] = $alias;
    return $alias;
}
/**
 * 从数据库缓存中获取专题别名
 * @param int $id 专题 ID
 * @return string 别名（无则空字符串）
 */
function get_topic_alias($id) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            $db = \qbcms\Core\Database::getInstance();
            $rows = $db->fetchAll("SELECT id, alias FROM " . $db->table('topics') . " WHERE alias IS NOT NULL AND alias != ''");
            foreach ($rows as $row) {
                $cache[(int)$row['id']] = $row['alias'];
            }
        } catch (\Exception $e) {}
    }
    return $cache[(int)$id] ?? '';
}
/**
 * 生成后台链接
 */
function admin_url($controller = 'Dashboard', $action = 'index', $params = []) {
    $base = SITE_URL ?: '';
    if ($base !== '') {
        $url = $base . '/' . ADMIN_DIR . '/index.php?c=' . $controller . '&a=' . $action;
    } else {
        $url = './index.php?c=' . $controller . '&a=' . $action;
    }
    if (!empty($params)) {
        foreach ($params as $k => $v) {
            $url .= '&' . $k . '=' . urlencode($v);
        }
    }
    return $url;
}
/**
 * 重定向
 */
function redirect($url) {
    header('Location: ' . $url);
    exit;
}
/**
 * JSON 输出
 */
function json_output($data, $code = 200) {
    // 前置输出（Deprecated/Notice 等）会让前端 JSON 解析失败；JSON 响应一律从干净缓冲开始
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
/**
 * 构建面包屑 Schema.org JSON-LD 结构化数据
 * @param array $items 面包屑项数组，每项 ['name' => '显示名', 'url' => '链接（最后一项可为空）']
 * @return string JSON-LD script 标签 HTML
 */
function breadcrumb_schema($items) {
    if (empty($items)) return '';

    $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [],
    ];

    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https://' : 'http://';
    $baseUrl  = $protocol . ($_SERVER['HTTP_HOST'] ?? 'localhost');

    foreach ($items as $index => $item) {
        $element = [
            '@type'    => 'ListItem',
            'position' => $index + 1,
            'name'     => $item['name'],
        ];
        if (!empty($item['url'])) {
            $url = $item['url'];
            if (strpos($url, 'http') !== 0) {
                $url = $baseUrl . $url;
            }
            $element['item'] = $url;
        }
        $schema['itemListElement'][] = $element;
    }

    $json = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return '<script type="application/ld+json">' . $json . '</script>' . "\n";
}
/**
 * 安全过滤输入
 */
function input($key, $default = '', $type = 'get') {
    $source = ($type === 'get') ? $_GET : ($type === 'post' ? $_POST : $_REQUEST);
    if (!isset($source[$key])) {
        return $default;
    }
    $val = $source[$key];
    // 数组类型直接返回（如 categories[]）
    if (is_array($val)) {
        return $val;
    }
    return trim($val);
}
/**
 * 获取当前协议和主机
 */
function base_url() {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $protocol . '://' . $host;
}
/**
 * 生成会员中心 URL
 * @param string $action
 * @param array $params
 * @return string
 */
function member_url($action = 'dashboard', $params = []) {
    $base = SITE_URL ?: '';
    $url = $base . '/member/' . $action;
    if (!empty($params)) {
        $url .= '?' . http_build_query($params);
    }
    return $url;
}
/**
 * 生成留言板链接
 */
function guestbook_url() {
    $base = SITE_URL ?: '';
    if (!url_rewrite_enabled()) {
        return $base . '/index.php?c=Guestbook&a=index';
    }
    return $base . '/guestbook.html';
}
/**
 * 渲染会员中心侧边栏菜单 HTML
 * @param string $active 当前激活项：dashboard|contributions|create|profile|'' 
 * @return string
 */
function member_sidebar($active = '', $member = null) {
    // 自动获取会员数据（如果未传入且已登录）
    if ($member === null) {
        $member = member_current();
    }

$base = SITE_URL ?: '';

    // 菜单项来自声明式注册表（\qbcms\Core\MemberMenu）：
    // 按启用状态与会员权限键过滤，并按 order 排序；插件可在 member.menu 事件上追加或改写。
    // 需要新增会员中心入口时，注册一项即可，不必改动本函数。
    $items = \qbcms\Core\MemberMenu::available($member);

    // 构建用户信息卡 HTML
    $userCard = '';
    if ($member && !empty($member)) {
        $size = 72;
        if (!empty($member['avatar'])) {
            $avatarHtml = '<div class="member-avatar-img" style="width:' . $size . 'px;height:' . $size . 'px;">'
                        . '<img src="' . e($member['avatar']) . '" alt="头像" style="width:100%;height:100%;object-fit:cover;border-radius:50%;">'
                        . '</div>';
        } else {
            $letter = mb_substr($member['display_name'] ?? $member['username'] ?? '?', 0, 1);
            $colors = ['#1a73e8', '#34a853', '#fbbc04', '#ea4335', '#9334e6', '#e67c00'];
            $colorIndex = (int)($member['id'] ?? 0) % count($colors);
            $bg = $colors[$colorIndex];
            $fontSize = max(20, (int)($size * 0.4));
            $avatarHtml = '<div class="member-avatar-text" style="width:' . $size . 'px;height:' . $size . 'px;line-height:' . $size . 'px;font-size:' . $fontSize . 'px;background:' . $bg . ';">'
                        . e($letter)
                        . '</div>';
        }
        $regTimeText = !empty($member['reg_time']) ? date('Y-m-d H:i:s', (int)$member['reg_time']) : '-';
        $loginTimeText = !empty($member['login_time']) ? date('Y-m-d H:i:s', (int)$member['login_time']) : '-';
        $loginIpText = !empty($member['login_ip']) ? e($member['login_ip']) : '-';
        $loginCountText = (int)($member['login_count'] ?? 0);

        $userCard = '<div class="member-user-card">'
                  . '<div class="muser-card">'
                  . '<a href="' . member_url('profile') . '" class="muser-avatar-link" style="display:inline-block;text-decoration:none;position:relative;" title="更换头像">'
                  . '<div class="muser-avatar">' . $avatarHtml . '</div>'
                  . '<div class="muser-avatar-tip">更换头像</div></a>'
                  . '<div class="muser-name">' . e($member['display_name'] ?? $member['username']) . '</div>'
                  . '<div class="muser-info-list">'
                  . '<div class="muser-info-row"><span class="muser-info-label">注册时间：</span><span class="muser-info-value">' . $regTimeText . '</span></div>'
                  . '<div class="muser-info-row"><span class="muser-info-label">登录次数：</span><span class="muser-info-value">' . $loginCountText . '</span></div>'
                  . '<div class="muser-info-row"><span class="muser-info-label">最后登录：</span><span class="muser-info-value">' . $loginTimeText . '</span></div>'
                  . '<div class="muser-info-row"><span class="muser-info-label">登录ＩＰ：</span><span class="muser-info-value">' . $loginIpText . '</span></div>'
                  . '</div>'
                  . '</div></div>';
    }

$html = $userCard;
    $html .= '<nav class="member-nav">';
    $currentBiz = isset($_GET['biz']) ? (string)$_GET['biz'] : '';
    foreach ($items as $key => $item) {
        $isActive = ($key === $active);
        $children = (isset($item['children']) && is_array($item['children'])) ? $item['children'] : [];

        if (empty($children)) {
            $cls = $isActive ? ' class="active"' : '';
            $html .= '<a href="' . \qbcms\Core\MemberMenu::url($item) . '"' . $cls . '>' . e($item['label']) . '</a>';
            continue;
        }

        // 二级菜单：默认收拢，当前页属于该分组时自动展开；点击父项整行切换展开/收起
        $groupOpen = $isActive;
        $html .= '<div class="member-nav-group' . ($groupOpen ? ' is-open' : '') . '">';
        $html .= '<a href="' . \qbcms\Core\MemberMenu::url($item) . '"'
               . ' class="member-nav-parent' . ($isActive ? ' active' : '') . '"'
               . ' data-nav-toggle="1" aria-expanded="' . ($groupOpen ? 'true' : 'false') . '">'
               . e($item['label']) . '<span class="member-nav-caret" aria-hidden="true">▾</span></a>';
        $html .= '<div class="member-nav-sub">';
        foreach ($children as $child) {
            $childBiz    = (string)(isset($child['biz']) ? $child['biz'] : '');
            $childActive = $isActive && $currentBiz === $childBiz;
            $html .= '<a href="' . \qbcms\Core\MemberMenu::url($child) . '" class="member-nav-child' . ($childActive ? ' active' : '') . '">'
                   . e($child['label']) . '</a>';
        }
        $html .= '</div></div>';
    }
    $html .= '<a href="' . member_url('logout') . '" class="member-nav-logout">退出</a>';
    $html .= '</nav>';
    // 折叠交互：点击父项整行展开/收起（无脚本时父项仍可跳转我的业务）
    $html .= '<script>(function(){if(window.__memberNavToggleBound){return;}window.__memberNavToggleBound=1;'
           . 'document.addEventListener("click",function(ev){'
           . 'var t=ev.target&&ev.target.closest?ev.target.closest(".member-nav-parent[data-nav-toggle]"):null;'
           . 'if(!t){return;}ev.preventDefault();'
           . 'var g=t.parentNode;if(!g||!g.classList.contains("member-nav-group")){return;}'
           . 'var open=g.classList.toggle("is-open");t.setAttribute("aria-expanded",open?"true":"false");'
           . '});})();</script>';
    return $html;
}
/**
 * 获取后台管理列表的每页条数
 * 优先读取 settings 表 `pagesize_{$type}`，无配置则回退默认值
 * @param string $type 管理模块名（article/custom_tag/comment 等）
 * @return int
 */
function get_admin_pagesize($type) {
    $key = 'pagesize_' . $type;
    $val = site_config($key);
    if ($val !== '' && $val !== null) {
        $n = (int)$val;
        if ($n > 0) return $n;
    }
    // 无配置时返回通用默认值
    return 20;
}
/**
 * 获取客户端 IP（默认只信任 REMOTE_ADDR）
 * @return string
 */
function get_client_ip() {
    // M2 修复：默认只信任 REMOTE_ADDR；仅在配置可信反代后才解析 XFF
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (!empty(getenv('QBCMS_TRUSTED_PROXY')) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $xff = $_SERVER['HTTP_X_FORWARDED_FOR'];
        $ips = explode(',', $xff);
        $candidate = trim(end($ips));
        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            $ip = $candidate;
        }
    }
    return filter_var($ip, FILTER_VALIDATE_IP) ?: '0.0.0.0';
}

/**
 * 默认封面占位图 URL
 *
 * 文章未上传封面图（thumb 为空）而模板调用了封面图时，用它输出预置图，避免空 src / 破图。
 * 取图优先级：站点配置 default_image → 当前主题 images/no-image.png
 *              → 内置主题 default/images/no-image.png → 内核 static/images/no-image.png。
 * 内置主题图排在内核 static/ 之前：static/ 属升级器保护路径，在线升级的站点取不到其中的新图，
 * 而 template/ 可随升级包下发，保证升级后同样有占位图。
 * @return string
 */
function default_image_url() {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $configured = function_exists('site_config') ? trim((string)site_config('default_image', '')) : '';
    if ($configured !== '') {
        return $cached = $configured;
    }
    $tpl = function_exists('site_config') ? trim((string)site_config('template', '')) : '';
    if ($tpl === '') {
        $tpl = defined('DEFAULT_TEMPLATE') ? (string)DEFAULT_TEMPLATE : '';
    }
    $tpl = preg_replace('/[^A-Za-z0-9_\-]/', '', $tpl);
    if ($tpl !== '' && defined('TEMPLATE_PATH')) {
        $file = rtrim((string)TEMPLATE_PATH, '/\\') . '/' . $tpl . '/images/no-image.png';
        if (is_file($file)) {
            return $cached = '/template/' . $tpl . '/images/no-image.png';
        }
    }
    if (defined('TEMPLATE_PATH')) {
        $builtin = rtrim((string)TEMPLATE_PATH, '/\\') . '/default/images/no-image.png';
        if ($tpl !== 'default' && is_file($builtin)) {
            return $cached = '/template/default/images/no-image.png';
        }
    }
    return $cached = '/static/images/no-image.png';
}

/**
 * 站点 Logo 兜底图地址：站点未设置 site_logo 时用内置标识图，避免首页输出 <img src=""> 破图
 *
 * 取图顺序：当前主题 images/logo-default.png → 内置主题 default 同名图 → 内核 static/images/logo-default.png。
 * 主题图排在内核图之前：static/ 属升级器保护路径，在线升级的站点取不到其中的新图，
 * 而 template/ 可随升级包下发，保证升级后同样有兜底图。
 * @return string
 */
function logo_fallback_url() {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $tpl = function_exists('site_config') ? trim((string)site_config('template', '')) : '';
    if ($tpl === '') {
        $tpl = defined('DEFAULT_TEMPLATE') ? (string)DEFAULT_TEMPLATE : '';
    }
    $tpl = preg_replace('/[^A-Za-z0-9_\-]/', '', $tpl);
    if ($tpl !== '' && defined('TEMPLATE_PATH')) {
        $file = rtrim((string)TEMPLATE_PATH, '/\\') . '/' . $tpl . '/images/logo-default.png';
        if (is_file($file)) {
            return $cached = '/template/' . $tpl . '/images/logo-default.png';
        }
    }
    if (defined('TEMPLATE_PATH')) {
        $builtin = rtrim((string)TEMPLATE_PATH, '/\\') . '/default/images/logo-default.png';
        if ($tpl !== 'default' && is_file($builtin)) {
            return $cached = '/template/default/images/logo-default.png';
        }
    }
    return $cached = '/static/images/logo-default.png';
}