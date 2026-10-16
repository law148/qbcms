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
    if (defined('URL_REWRITE') && URL_REWRITE) {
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
    $base = SITE_URL ?: '';

    // 如果传入数组，直接使用其中的 alias
    if (is_array($id)) {
        if (!empty($id['alias'])) {
            return $base . '/' . $id['alias'] . '/';
        }
        $id = (int)($id['id'] ?? 0);
    } else {
        $id = (int)$id;
    }

    // 尝试从缓存中查找别名
    $alias = get_category_alias($id);
    if (!empty($alias)) {
        return $base . '/' . $alias . '/';
    }

    return $base . '/list-' . $id . '.html';
}
/**
 * 生成文章链接
 */
function article_url($id) {
    $base = SITE_URL ?: '';
    return $base . '/article-' . $id . '.html';
}
/**
 * 生成单页链接
 * 如果单页有 alias 则生成语义化 URL /page/alias/，否则回退到 /index.php?c=Page&a=show&id=N
 * @param int|array $id 单页 ID 或单页数组（含 id 和 alias）
 * @return string
 */
function page_url($id) {
    $base = SITE_URL ?: '';

    // 如果传入数组，直接使用其中的 alias
    if (is_array($id)) {
        if (!empty($id['alias'])) {
            return $base . '/page/' . $id['alias'] . '/';
        }
        $id = (int)($id['id'] ?? 0);
    } else {
        $id = (int)$id;
    }

    // 尝试从缓存中查找别名
    $alias = get_page_alias($id);
    if (!empty($alias)) {
        return $base . '/page/' . $alias . '/';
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

    // 如果传入数组，直接使用其中的 alias
    if (is_array($id)) {
        if (!empty($id['alias'])) {
            return $base . '/topic/' . $id['alias'] . '/';
        }
        $id = (int)($id['id'] ?? 0);
    } else {
        $id = (int)$id;
    }

    // 尝试从缓存中查找别名
    $alias = get_topic_alias($id);
    if (!empty($alias)) {
        return $base . '/topic/' . $alias . '/';
    }

    return $base . '/index.php?c=Topic&a=show&id=' . $id;
}
/**
 * 生成专题列表页链接
 */
function topic_list_url() {
    $base = SITE_URL ?: '';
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
    return $base . '/tag/' . rawurlencode($name) . '/';
}
/**
 * 生成标签云页面链接
 */
function tag_cloud_url() {
    $base = SITE_URL ?: '';
    return $base . '/tag/';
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
    $items = [
        'dashboard'     => ['url' => member_url('dashboard'), 'label' => '仪表板'],
        'contributions' => ['url' => $base . '/contribution/list', 'label' => '我的投稿'],
        'create'        => ['url' => $base . '/contribution/create', 'label' => '我要投稿'],
        'myComments'    => ['url' => member_url('myComments'), 'label' => '我的评论'],
        'myGuestbook'   => ['url' => member_url('myGuestbook'), 'label' => '我的留言'],
        'myFavorites'   => ['url' => member_url('myFavorites'), 'label' => '我的收藏'],
        'myLikes'       => ['url' => member_url('myLikes'), 'label' => '我的点赞'],
        'profile'       => ['url' => member_url('profile'), 'label' => '修改资料'],
    ];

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
    foreach ($items as $key => $item) {
        $cls = ($key === $active) ? ' class="active"' : '';
        $html .= '<a href="' . $item['url'] . '"' . $cls . '>' . e($item['label']) . '</a>';
    }
    $html .= '<a href="' . member_url('logout') . '" class="member-nav-logout">退出</a>';
    $html .= '</nav>';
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