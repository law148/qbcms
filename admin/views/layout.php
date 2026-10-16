<?php
/**
 * 后台布局模板（两级菜单版）
 *
 * 接收变量：
 * @var string $content  主内容（已渲染的视图 HTML）
 * @var array  $site      网站配置
 * @var array  $admin     当前管理员信息
 */

// 当前控制器名和动作，用于菜单高亮
$currentController = ucfirst(strtolower(input('c', 'Dashboard', 'get')));
$currentAction     = strtolower(input('a', 'index', 'get'));

// 当前管理员权限
$adminPerms = $admin['permissions'] ?? ['*'];
$hasPerm = function($permKey) use ($adminPerms) {
    if (in_array('*', $adminPerms)) return true;
    if (in_array($permKey, $adminPerms)) return true;
    foreach ($adminPerms as $p) {
        if (strpos($p, $permKey . '_') === 0) {
            return true;
        }
    }
    return false;
};

// 顶部缓存按钮：统计缓存文件数量、大小、最近文件
$cacheStats = ['count' => 0, 'size' => '0 B', 'files' => []];
$cacheDir = (defined('CACHE_PATH') ? CACHE_PATH : __DIR__ . '/../../cache') . '/tpl';
if (is_dir($cacheDir)) {
    $raw = glob($cacheDir . '/*.html');
    if ($raw) {
        $totalSize = 0;
        $fileList = [];
        foreach ($raw as $f) {
            if (!is_file($f)) continue;
            $size = filesize($f);
            $totalSize += $size;
            $fileList[] = ['name' => basename($f), 'size' => $size, 'mtime' => filemtime($f)];
        }
        usort($fileList, function($a, $b) { return $b['mtime'] - $a['mtime']; });
        $cacheStats['count'] = count($fileList);
        $cacheStats['files'] = array_slice($fileList, 0, 5);
        // 格式化大小
        if ($totalSize >= 1073741824) {
            $cacheStats['size'] = round($totalSize / 1073741824, 2) . ' GB';
        } elseif ($totalSize >= 1048576) {
            $cacheStats['size'] = round($totalSize / 1048576, 2) . ' MB';
        } elseif ($totalSize >= 1024) {
            $cacheStats['size'] = round($totalSize / 1024, 2) . ' KB';
        } else {
            $cacheStats['size'] = $totalSize . ' B';
        }
    }
}
$cacheBtnLabel = $hasPerm('cache') ? '清除缓存' : '查看缓存';
$cacheBtnTitle = $hasPerm('cache') ? '清除缓存' : '查看缓存（无操作权限）';

// 两级菜单定义（按业务逻辑分组）
$menu = [
    ['name' => '控制台', 'controller' => 'Dashboard', 'perm' => 'dashboard', 'icon' => '&#8962;'],
    [
        'name' => '系统工具', 'icon' => '&#9881;',
        'children' => [
            ['name' => '网站设置', 'controller' => 'Settings', 'perm' => 'settings', 'icon' => '&#9881;'],
            ['name' => '日志管理', 'controller' => 'Log', 'perm' => 'log', 'icon' => '&#128203;'],
            ['name' => 'Hook调试', 'controller' => 'Hook', 'perm' => 'hook', 'icon' => '&#9889;'],
            ['name' => '数据库备份', 'controller' => 'DatabaseBackup', 'perm' => 'database_backup', 'icon' => '&#128190;'],
            ['name' => '静态 HTML', 'controller' => 'StaticHtml', 'perm' => 'static_html', 'icon' => '&#128196;'],

            ['name' => '上传管理',   'controller' => 'Upload', 'perm' => 'upload_manage', 'icon' => '&#128194;'],
            ['name' => '应用中心',   'controller' => 'Plugin', 'perm' => 'plugin', 'icon' => '&#128230;'],
            ['name' => '系统更新',   'controller' => 'Update', 'perm' => 'update', 'icon' => '&#128260;'],
            // 统计分析仅官方后台启用（UPDATE_STATS_ENABLED=true），不进入公共升级包
            (defined('UPDATE_STATS_ENABLED') && UPDATE_STATS_ENABLED)
                ? ['name' => '统计分析', 'controller' => 'Stats', 'perm' => 'stats', 'icon' => '&#128200;']
                : null,
        ],
    ],
    [
        'name' => '内容中心', 'icon' => '&#128221;',
        'children' => [
            ['name' => '栏目管理', 'controller' => 'Category', 'perm' => 'category', 'icon' => '&#128193;'],
            ['name' => '发表文章', 'controller' => 'Article', 'action' => 'create', 'perm' => 'article', 'icon' => '&#128226;'],
            ['name' => '文章管理', 'controller' => 'Article', 'perm' => 'article', 'icon' => '&#128221;'],
            ['name' => '专题管理', 'controller' => 'Topic', 'perm' => 'topic', 'icon' => '&#9733;'],
            ['name' => '单页管理', 'controller' => 'Page', 'perm' => 'page', 'icon' => '&#128196;'],
            ['name' => 'tags管理', 'controller' => 'Tag', 'perm' => 'tag', 'icon' => '&#127991;'],
            ['name' => '投稿审核', 'controller' => 'Contribution', 'perm' => 'contribution', 'icon' => '&#9998;'],
            ['name' => '回收站', 'controller' => 'Recycle', 'perm' => 'recycle', 'icon' => '&#128465;'],
        ],
    ],
    [
        'name' => '会员互动', 'icon' => '&#128172;',
        'children' => [
            ['name' => '会员管理', 'controller' => 'Member', 'perm' => 'member', 'icon' => '&#128100;'],
            ['name' => '会员角色', 'controller' => 'MemberRole', 'perm' => 'member_role', 'icon' => '&#128101;'],
            ['name' => '评论管理', 'controller' => 'Comment', 'perm' => 'comment', 'icon' => '&#128172;'],
            ['name' => '留言管理', 'controller' => 'Guestbook', 'perm' => 'guestbook', 'icon' => '&#9993;'],
            ['name' => '留言设置', 'controller' => 'GuestbookCategory', 'action' => 'index', 'perm' => 'guestbook_category', 'icon' => '&#128230;'],
            ['name' => '留言类别', 'controller' => 'GuestbookCategory', 'action' => 'categoryList', 'perm' => 'guestbook_category', 'icon' => '&#128202;'],
        ],
    ],
    [
        'name' => '站点展示', 'icon' => '&#127910;',
        'children' => [
            ['name' => '轮播图管理', 'controller' => 'Slider', 'perm' => 'slider', 'icon' => '&#127910;'],
            ['name' => '友情链接', 'controller' => 'Link', 'perm' => 'link', 'icon' => '&#128279;'],
            ['name' => '链接分组', 'controller' => 'LinkGroup', 'perm' => 'link_group', 'icon' => '&#128194;'],
        ],
    ],
    [
        'name' => '管理权限', 'icon' => '&#128737;',
        'children' => [
            ['name' => '管理员账号', 'controller' => 'AdminAccount', 'perm' => 'admin_account', 'icon' => '&#128737;'],
            ['name' => '管理角色', 'controller' => 'AdminRole', 'perm' => 'admin_role', 'icon' => '&#128279;'],
        ],
    ],
    [
        'name' => '模板标签', 'icon' => '&#128218;',
        'children' => [
            ['name' => '标签手册', 'controller' => 'TagGuide', 'perm' => 'tag_guide', 'icon' => '&#128214;'],
            ['name' => '标签生成器', 'controller' => 'TagGenerator', 'perm' => 'tag_generator', 'icon' => '&#128269;'],
            ['name' => '自定义标签', 'controller' => 'CustomTag', 'perm' => 'custom_tag', 'icon' => '&#128219;'],
            ['name' => '模板编辑',   'controller' => 'Template', 'perm' => 'template_edit', 'icon' => '&#128209;'],
        ],
    ],
];

// 清理 children 中可能存在的 null 项（如 UPDATE_STATS_ENABLED 关闭时产生的占位）
foreach ($menu as &$group) {
    if (isset($group['children'])) {
        $group['children'] = array_values(array_filter($group['children']));
    }
}
unset($group);

// 按权限过滤：先过滤二级项，空的一级自动隐藏
$menu = array_filter(array_map(function($group) use ($hasPerm) {
    if (isset($group['children'])) {
        $group['children'] = array_values(array_filter($group['children'], function($item) use ($hasPerm) {
            return $hasPerm($item['perm']);
        }));
        return empty($group['children']) ? null : $group;
    }
    return $hasPerm($group['perm']) ? $group : null;
}, $menu));
// ===== 合并已启用插件的菜单 =====
// 插件在 enable() 时写入 app/plugins/{name}/enabled.flag，disable() 时删除
$pluginDir = dirname(dirname(__DIR__)) . '/app/plugins';
if (is_dir($pluginDir)) {
    foreach (glob($pluginDir . '/*/enabled.flag') as $flag) {
        $name = basename(dirname($flag));
        $jsonFile = dirname($flag) . '/plugin.json';
        $meta = is_file($jsonFile) ? json_decode(file_get_contents($jsonFile), true) : [];
        $title = $meta['title'] ?? $name;
        $pm = $meta['admin_menus'] ?? [];
        $children = [];
        foreach ($pm as $item) {
            $children[] = [
                'name'       => $item['title'] ?? $item['name'] ?? '菜单',
                'controller' => $item['controller'] ?? ucfirst($name),
                'action'     => $item['action'] ?? 'index',
                'perm'       => $item['perm'] ?? $name . '_admin',
                'icon'       => $item['icon'] ?? '&#128248;',
            ];
        }
        // 未在 plugin.json 声明 admin_menus 时走默认子菜单
        if (empty($children)) {
            $children[] = ['name' => '列表', 'controller' => ucfirst($name), 'perm' => $name . '_admin', 'icon' => '&#128196;'];
        }
        $menu[] = [
            'name'     => $title,
            'icon'     => $meta['icon'] ?? '&#128248;',
            'children' => $children,
        ];
    }
}

$menu = array_values(array_filter($menu));

// 判断当前激活的组索引（按控制器名匹配，同一控制器的所有操作均在同一菜单组下）
$activeGroupIndex = -1;
foreach ($menu as $idx => $group) {
    if (!isset($group['children'])) {
        // 单页面直接匹配控制器
        if (strcasecmp($currentController, $group['controller']) === 0) {
            $activeGroupIndex = $idx;
        }
    } else {
        // 有子菜单：控制器名相同即视为同一组
        foreach ($group['children'] as $item) {
            if (!is_array($item) || empty($item['controller'])) continue;
            if (strcasecmp($currentController, $item['controller']) === 0) {
                $activeGroupIndex = $idx;
                break 2;
            }
        }
    }
}

// 默认展开内容中心组（登录后显示控制台时）
// 注意：menu 顺序调整后，内容中心索引为 2（0=控制台, 1=系统工具, 2=内容中心）
if ($currentController === 'Dashboard' && $activeGroupIndex === 0) {
    $activeGroupIndex = 2;
}

$siteName = $site['site_name'] ?? 'qbcms';

// 生成面包屑导航
$breadcrumb = ['控制台' => admin_url('Dashboard')];
foreach ($menu as $group) {
    if (!isset($group['children'])) {
        if (strcasecmp($currentController, $group['controller']) === 0) {
            $breadcrumb[$group['name']] = admin_url($group['controller'], $group['action'] ?? 'index');
            break;
        }
        continue;
    }
    foreach ($group['children'] as $item) {
        if (strcasecmp($currentController, $item['controller']) === 0) {
            $breadcrumb[$group['name']] = 'javascript:void(0);';
            $breadcrumb[$item['name']] = admin_url($item['controller'], $item['action'] ?? 'index');
            break 2;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo e($siteName); ?> 管理后台</title>
<link rel="stylesheet" href="assets/admin.css">
</head>
<body>
<div class="admin-layout" id="adminLayout">

    <!-- 移动端侧边栏遮罩层 -->
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <!-- ===== 侧边栏 ===== -->
    <div class="admin-sidebar" id="adminSidebar">
        <div class="brand">
            <a href="<?php echo admin_url('Dashboard'); ?>"><?php echo e($siteName); ?></a>
        </div>
        <div class="menu">
            <?php foreach ($menu as $idx => $group): ?>
                <?php if (!isset($group['children'])): ?>
                    <!-- 独立项（控制台） -->
                    <a href="<?php echo admin_url($group['controller'], $group['action'] ?? 'index'); ?>"
                       class="menu-group single <?php echo (strcasecmp($currentController, $group['controller']) === 0) ? 'active-group' : ''; ?>">
                        <span class="icon"><?php echo $group['icon']; ?></span>
                        <?php echo e($group['name']); ?>
                    </a>
                <?php else: ?>
                    <!-- 有子菜单的组 -->
                    <div class="menu-group <?php echo $idx === $activeGroupIndex ? 'expanded' : ''; ?>">
                        <div class="group-header" onclick="toggleMenuGroup(this)">
                            <span class="icon"><?php echo $group['icon']; ?></span>
                            <span class="group-title"><?php echo e($group['name']); ?></span>
                            <span class="group-arrow">▼</span>
                        </div>
                        <div class="group-items">
                            <?php foreach ($group['children'] as $item): ?>
                            <a href="<?php echo admin_url($item['controller'], $item['action'] ?? 'index'); ?>"
                               class="menu-item <?php echo (strcasecmp($currentController, $item['controller']) === 0 && $currentAction === strtolower($item['action'] ?? 'index')) ? 'active' : ''; ?>">
                                <span class="icon"><?php echo $item['icon']; ?></span>
                                <?php echo e($item['name']); ?>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <div class="sidebar-footer">
            <span class="version">QBCMS v<?php echo defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'; ?></span>
        </div>
    </div>

    <!-- ===== 主区域 ===== -->
    <div class="admin-main" id="adminMain">

        <!-- 顶栏 -->
        <div class="admin-topbar">
            <button class="sidebar-toggle" id="sidebarToggle" onclick="toggleSidebar()" aria-label="展开/收起菜单">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor">
                    <path d="M3 6h18M3 12h18M3 18h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                </svg>
            </button>
            <div class="breadcrumb">
                <?php
                $bcCount = count($breadcrumb);
                $bcIdx = 0;
                foreach ($breadcrumb as $name => $url):
                    $bcIdx++;
                    if ($bcIdx === $bcCount): ?>
                        <span class="breadcrumb-current"><?php echo e($name); ?></span>
                    <?php else: ?>
                        <a href="<?php echo $url; ?>"><?php echo e($name); ?></a>
                        <span class="breadcrumb-sep">/</span>
                    <?php endif;
                endforeach; ?>
            </div>
            <div class="user-info">
                <span class="cache-icon-wrap btn-topbar btn-topbar-cache" style="position:relative;cursor:pointer;" id="cacheDropdown" title="<?php echo e($cacheBtnTitle); ?>">
                    <?php echo e($cacheBtnLabel); ?>
                    <div class="cache-dropdown" id="cacheDropdownMenu" style="display:none;position:absolute;right:0;top:100%;margin-top:8px;background:#fff;border:1px solid #ddd;border-radius:8px;padding:12px 16px;box-shadow:0 4px 12px rgba(0,0,0,.1);min-width:220px;z-index:1000;text-align:left;">
                        <div style="font-size:13px;color:#555;margin-bottom:4px;font-weight:500;">模板缓存状态</div>
                        <div style="font-size:12px;color:#888;margin-bottom:8px;"><?php echo (int)$cacheStats['count']; ?> 个文件 / <?php echo e($cacheStats['size']); ?></div>
                        <?php if (!empty($cacheStats['files'])): ?>
                        <div style="max-height:120px;overflow-y:auto;margin-bottom:10px;border-top:1px solid #eee;padding-top:6px;">
                            <?php foreach ($cacheStats['files'] as $cf): ?>
                            <div style="font-size:11px;color:#666;line-height:1.6;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="<?php echo e($cf['name']); ?>">
                                <?php echo e($cf['name']); ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($hasPerm('cache')): ?>
                        <button type="button" class="btn btn-primary" onclick="clearTplCacheQuick()" id="cacheQuickBtn" style="font-size:12px;padding:5px 12px;width:100%;">立即清除</button>
                        <?php else: ?>
                        <div style="font-size:11px;color:#999;text-align:center;padding:4px 0;">无权限清除缓存</div>
                        <?php endif; ?>
                        <span id="cacheQuickMsg" style="font-size:12px;color:#888;margin-top:6px;display:block;text-align:center;"></span>
                    </div>
                </span>
                <span class="user-name"><?php echo e($admin['username'] ?? '管理员'); ?></span>
                <a href="<?php echo admin_url('Login', 'logout'); ?>" class="btn-topbar btn-topbar-logout">退出</a>
                <a href="<?php echo base_url(); ?>/" target="_blank" class="btn-topbar btn-topbar-primary">查看前台</a>
            </div>
        </div>

        <!-- 内容区 -->
        <div class="admin-content">
            <?php echo $content; ?>
        </div>

    </div>

</div>

<script>
// M1 修复：删除/清空/恢复/彻底删除类链接统一转为 POST 提交（防 CSRF）
// 捕获阶段事件委托拦截所有指向 delete/clear/clearAll/restore/destroy 动作的 <a>：
//   1) e.preventDefault() 阻止原生 GET 导航（服务端各 delete 动作要求 POST）；
//   2) 接管原生 onclick confirm：以原文案弹窗一次，用户取消则不提交（并恢复 onclick 供下次点击）；
//   3) 构造表单：action 保留完整 href（含 c/a 路由参数），id 等同时放 POST body，
//      _token 仅 POST 附加（注意 form.method 读取值恒为小写 'post'，不能与 'POST' 全等比较）。
(function() {
    var POST_ACTIONS = { 'delete': 1, 'clear': 1, 'clearAll': 1, 'restore': 1, 'destroy': 1 };
    document.addEventListener('click', function(e) {
        var el = e.target && e.target.closest ? e.target.closest('a') : null;
        if (!el) return;
        var href = el.getAttribute('href') || '';
        var m = href.match(/[?&]a=([^&]+)/);
        if (!m) return;
        var action = decodeURIComponent(m[1]);
        if (!POST_ACTIONS[action]) return;
        // 阻止原生导航（GET）
        e.preventDefault();
        // 接管原生 onclick confirm：抑制目标阶段重复弹窗，用原文案自行确认
        var nativeOnclick = el.getAttribute('onclick');
        if (nativeOnclick !== null) {
            var msgMatch = nativeOnclick.match(/confirm\(\s*['"]([^'"]*)['"]\s*\)/);
            var msg = msgMatch ? msgMatch[1] : '确定执行该操作吗？';
            el.onclick = function() { return true; }; // 覆盖内联 handler，避免目标阶段再次弹窗
            el.removeAttribute('onclick');
            if (!window.confirm(msg)) {
                // 用户取消：恢复原生 onclick，下次点击仍会有确认
                el.setAttribute('onclick', nativeOnclick);
                el.onclick = new Function('event', nativeOnclick);
                return;
            }
        }
        // data-method="GET" 的链接保持原生导航（无 body，无需表单）
        if ((el.getAttribute('data-method') || '').toUpperCase() === 'GET') {
            window.location.href = href;
            return;
        }
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = href; // 保留完整查询串（c/a/id），保证服务端路由正确
        form.style.display = 'none';
        // 查询参数转为隐藏域：c/a 已在 action 中无需再传，id 等以 POST body 传递
        var qs = href.indexOf('?') >= 0 ? href.split('?')[1] : '';
        qs.split('&').forEach(function(pair) {
            if (!pair) return;
            var kv = pair.split('=');
            var k = decodeURIComponent(kv[0]);
            if (k === 'c' || k === 'a') return;
            var inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = k;
            inp.value = decodeURIComponent(kv[1] || '');
            form.appendChild(inp);
        });
        // POST 时附加 CSRF token（点击发生时 QBCMS_CSRF 已注入完成）
        if (typeof window.QBCMS_CSRF !== 'undefined') {
            var inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = '_token';
            inp.value = window.QBCMS_CSRF;
            form.appendChild(inp);
        }
        document.body.appendChild(form);
        form.submit();
    }, true); // 捕获阶段：在元素 onclick 之前执行，便于统一接管确认流程
})();
function toggleSidebar() {
    var layout = document.getElementById('adminLayout');
    layout.classList.toggle('sidebar-open');
}
function toggleMenuGroup(el) {
    var group = el.parentElement;
    var willExpand = !group.classList.contains('expanded');
    // 手风琴：收起所有一级菜单
    document.querySelectorAll('.menu-group.expanded').forEach(function(g) {
        g.classList.remove('expanded');
    });
    // 若原未展开则展开当前，否则保持收起（即点击已展开的一级会收起它）
    if (willExpand) {
        group.classList.add('expanded');
    }
}
// 缓存清除下拉
(function() {
    var wrap = document.getElementById('cacheDropdown');
    var menu = document.getElementById('cacheDropdownMenu');
    if (!wrap || !menu) return;
    wrap.addEventListener('click', function(e) {
        e.stopPropagation();
        var show = menu.style.display === 'block';
        menu.style.display = show ? 'none' : 'block';
    });
    document.addEventListener('click', function() {
        menu.style.display = 'none';
    });
    menu.addEventListener('click', function(e) {
        e.stopPropagation();
    });
})();

function clearTplCacheQuick() {
    var btn = document.getElementById('cacheQuickBtn');
    var msg = document.getElementById('cacheQuickMsg');
    if (btn.disabled) return;
    btn.disabled = true;
    msg.textContent = '清除中…';
    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("Settings", "clearCache"); ?>', true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            btn.disabled = false;
            if (xhr.status === 200) {
                try {
                    var res = JSON.parse(xhr.responseText);
                    msg.textContent = res.success ? ('已清除 ' + res.cleared + ' 个文件') : '清除失败';
                } catch (e) {
                    msg.textContent = '响应异常';
                }
            } else if (xhr.status === 401 || xhr.status === 403) {
                msg.textContent = '未登录或无权限';
            } else {
                msg.textContent = '请求失败 (' + xhr.status + ')';
            }
            setTimeout(function() {
                document.getElementById('cacheDropdownMenu').style.display = 'none';
            }, 1500);
        }
    };
    xhr.send();
}

// 点击子菜单或独立项后，移动端自动收起侧边栏
document.querySelectorAll('.menu-item, .menu-group.single').forEach(function(item) {
    item.addEventListener('click', function() {
        if (window.innerWidth <= 768) {
            document.getElementById('adminLayout').classList.remove('sidebar-open');
        }
    });
});
</script>
</body>
</html>