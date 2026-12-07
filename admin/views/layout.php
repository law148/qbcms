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

// 精确权限判定：只认通配符 '*' 与完全相等的权限键，不做子键→父键继承。
// 用于「内容模型」定义入口——仅持有 content_model_{某模型} 子键的管理员
// 只应看到该模型的内容管理入口，不应看到模型（定义）管理入口。
$hasPermExact = function($permKey) use ($adminPerms) {
    return in_array('*', $adminPerms) || in_array($permKey, $adminPerms);
};

// 菜单项命中判定：控制器名 + 动作名 +（可选）params 逐项相等
// 说明：动态内容模型的管理入口共用 ContentModel 控制器（action=content），仅靠控制器名无法区分
//       具体模型，故当菜单项声明 params 时，必须与当前查询串逐项相等才算命中，
//       避免进入 A 模型内容列表时 B 模型菜单项也被高亮。
$isMenuItemActive = function($item) use ($currentController, $currentAction) {
    if (empty($item['controller'])) return false;
    if (strcasecmp($currentController, $item['controller']) !== 0) return false;
    if ($currentAction !== strtolower($item['action'] ?? 'index')) return false;
    if (!empty($item['params']) && is_array($item['params'])) {
        foreach ($item['params'] as $pk => $pv) {
            if ((string)input($pk, '', 'get') !== (string)$pv) return false;
        }
    }
    return true;
};

// 顶部缓存按钮：统计缓存文件数量、大小、最近文件
// 统一走 Controller::getTplCacheStats()，与“清除缓存”接口回传的统计口径一致，
// 便于清除后就地刷新状态而不必刷新整页。
$cacheStats = \qbcms\Core\Controller::getTplCacheStats(5);
$cacheBtnLabel = $hasPerm('cache') ? '清除缓存' : '查看缓存';
$cacheBtnTitle = $hasPerm('cache') ? '清除缓存' : '查看缓存（无操作权限）';

// 两级菜单定义（按业务逻辑分组）
$menu = [
    ['name' => '控制台', 'controller' => 'Dashboard', 'perm' => 'dashboard', 'icon' => '&#8962;'],
    [
        'name' => '系统设置', 'icon' => '&#9881;',
        'children' => [
            ['name' => '网站设置', 'controller' => 'Settings', 'perm' => 'settings', 'icon' => '&#9881;'],
            // 低频的运维/开发/维护类工具统一收进「更多工具」聚合页：功能一个都没删，
            // 入口与权限判定保持原样，只是不再平铺占满侧栏（清单见 ToolsController::entries()）。
            ['name' => '更多工具', 'controller' => 'Tools', 'perm' => '', 'icon' => '&#128295;'],
        ],
    ],
    [
        'name' => '内容中心', 'icon' => '&#128221;',
        'children' => [
            ['name' => '内容模型', 'controller' => 'ContentModel', 'perm' => 'content_model', 'perm_exact' => true, 'icon' => '&#128230;'],
            ['name' => '栏目管理', 'controller' => 'Category', 'perm' => 'category', 'icon' => '&#128193;'],
            ['name' => '文章管理', 'controller' => 'Article', 'perm' => 'article', 'icon' => '&#128221;'],
            // 自定义内容模型的内容管理统一由「栏目管理」进入（栏目绑定模型），此处不再平铺模型菜单。
            ['name' => '专题管理', 'controller' => 'Topic', 'perm' => 'topic', 'icon' => '&#9733;'],
            ['name' => '单页管理', 'controller' => 'Page', 'perm' => 'page', 'icon' => '&#128196;'],
            ['name' => 'tags管理', 'controller' => 'Tag', 'perm' => 'tag', 'icon' => '&#127991;'],
            ['name' => '回收站', 'controller' => 'Recycle', 'perm' => 'recycle', 'icon' => '&#128465;'],
        ],
    ],
    [
        'name' => '会员互动', 'icon' => '&#128172;',
        'children' => [
            ['name' => '会员管理', 'controller' => 'Member', 'perm' => 'member', 'icon' => '&#128100;'],
            ['name' => '会员角色', 'controller' => 'MemberRole', 'perm' => 'member_role', 'icon' => '&#128101;'],
            ['name' => '评论管理', 'controller' => 'Comment', 'perm' => 'comment', 'icon' => '&#128172;'],
            // 站内消息管理：查看/清理业务通知与广播，发送站内通知
            ['name' => '消息管理', 'controller' => 'Message', 'perm' => 'message', 'icon' => '&#128232;'],
            ['name' => '留言管理', 'controller' => 'Guestbook', 'perm' => 'guestbook', 'icon' => '&#9993;'],
            // 留言设置（封面图/SEO/模板）已并入「留言管理」页右上角「设置」，不占左侧菜单
            ['name' => '留言类别', 'controller' => 'GuestbookCategory', 'action' => 'categoryList', 'perm' => 'guestbook_category', 'icon' => '&#128202;'],
            // 会员投稿审核：内容归属会员互动（与评论、留言同属会员内容治理），权限键不变
            ['name' => '投稿审核', 'controller' => 'Contribution', 'perm' => 'contribution', 'icon' => '&#9998;'],
        ],
    ],
    [
        'name' => '业务中心', 'icon' => '&#128188;',
        'children' => [
            // B1 业务化：会员提交的业务集中办理（待处理 / 处理中 / 通过 / 拒绝）
            // 侧边栏宽度有限：菜单名取短名（分组已是「业务中心」），页面标题仍为「业务工作台」
            ['name' => '业务办理', 'controller' => 'Business', 'perm' => 'business', 'icon' => '&#128203;'],
            // D15 附件汇总：全站业务资料（申请材料 + 环节资料）集中归档查看与下载
            ['name' => '附件汇总', 'controller' => 'Attachment', 'perm' => 'attachment', 'icon' => '&#128206;'],
            // B2+B3 业务配置：业务类型（真源）与表单定义合并为一个入口；
            // 表单管理路由保留（/admin BusinessForm），从配置页内直达，避免同一能力两个并列菜单。
            ['name' => '业务配置', 'controller' => 'BusinessType', 'perm' => 'business_type', 'icon' => '&#128209;'],
            // D19 办理环节：按业务类型配置环节（顺序/名称/材料/退回/通知/启停），业务受理时按此生成进度
            ['name' => '办理环节', 'controller' => 'StageDef', 'perm' => 'stage_def', 'icon' => '&#128260;'],
            // P3 交易最小骨架：交易型业务的收款登记（人工确认，不接第三方支付）
            ['name' => '交易记录', 'controller' => 'BusinessTrade', 'perm' => 'business_trade', 'icon' => '&#128179;'],
            // 支付订单：按业务类型配置「先付费才受理」的订单，核对到账、发起退款与查询渠道结果
            ['name' => '支付订单', 'controller' => 'Payment', 'perm' => 'payment', 'icon' => '&#129534;'],
        ],
    ],
    [
        'name' => '站点展示', 'icon' => '&#127910;',
        'children' => [
            ['name' => '轮播图管理', 'controller' => 'Slider', 'perm' => 'slider', 'icon' => '&#127910;'],
            ['name' => '友情链接', 'controller' => 'Link', 'perm' => 'link', 'icon' => '&#128279;'],
            ['name' => '链接分组', 'controller' => 'LinkGroup', 'perm' => 'link_group', 'icon' => '&#128194;'],
            // 静态 HTML：站点对外呈现的静态产物与站点地图，归「站点展示」（权限键 static_html 不变）
            ['name' => '静态 HTML', 'controller' => 'StaticHtml', 'perm' => 'static_html', 'icon' => '&#128196;'],
        ],
    ],
    [
        'name' => '管理权限', 'icon' => '&#128737;',
        'children' => [
            ['name' => '管理员账号', 'controller' => 'AdminAccount', 'perm' => 'admin_account', 'icon' => '&#128737;'],
            ['name' => '管理角色', 'controller' => 'AdminRole', 'perm' => 'admin_role', 'icon' => '&#128279;'],
            ['name' => '权限点管理', 'controller' => 'Permission', 'perm' => 'permission_defs', 'icon' => '&#128273;'],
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
    [
        // 应用中心：一级分组，固定放在最下；「官方应用」为首项并指向原应用中心，
        // 插件产生的后台菜单统一追加到该分组内「官方应用」之后。
        'name' => '应用中心', 'icon' => '&#128230;',
        'children' => [
            ['name' => '官方应用', 'controller' => 'Plugin', 'perm' => 'plugin', 'icon' => '&#128230;'],
        ],
    ],
];

// ===== 统计分析入口（官网版专有）=====
// 标准版 / 公共版不含统计模块（admin/controllers/StatsController.php、admin/views/stats/，
// 由 release.py 的 OFFICIAL_ONLY_* 剔除），故按「模块实际存在」决定是否展示该菜单项：
// 官网版保留入口，公共版不出现。插入到「应用中心」之前，保持「应用中心」仍为侧栏最末一项。
if (defined('UPDATE_STATS_ENABLED') && UPDATE_STATS_ENABLED
    && is_file(dirname(__DIR__) . '/controllers/StatsController.php')) {
    $statsMenuItem = ['name' => '统计分析', 'controller' => 'Stats', 'perm' => 'stats', 'icon' => '&#128200;'];
    $pluginMenuAt = null;
    foreach ($menu as $mi => $mg) {
        // 应用中心现为一级分组，按组名定位；兼容旧结构（独立项 controller=Plugin）
        $isAppCenter = (isset($mg['name']) && (string)$mg['name'] === '应用中心')
            || (empty($mg['children']) && !empty($mg['controller'])
                && strcasecmp($mg['controller'], 'Plugin') === 0);
        if ($isAppCenter) {
            $pluginMenuAt = $mi;
            break;
        }
    }
    if ($pluginMenuAt === null) {
        $menu[] = $statsMenuItem;
    } else {
        array_splice($menu, $pluginMenuAt, 0, [$statsMenuItem]);
    }
    unset($statsMenuItem, $pluginMenuAt, $mi, $mg);
}

// ===== 动态追加：已被栏目绑定的自定义模型，生成「{模型名}管理」入口 =====
// 说明：动态内容模型是「栏目的属性」——入口随「栏目绑定」自动出现，随模型停用或删除自动消失，
//       故不写死在静态 $menu 中，而在运行时从 ModelRegistry 读取后插入「内容中心」分组内、紧接「文章管理」之后。
//       仅列出实际被栏目引用的自定义模型（is_system=false 且 status=1）：
//       建了模型但尚无任何栏目绑定时不生成入口；模型定义入口仍保留在「内容模型」。
//       每个模型只保留一项「{模型名}管理」，新增内容的入口收在各管理页右上角，菜单不再平铺「新增XX」。
try {
    // 1) 收集被栏目引用的模型标识（只读查询；旧库无 model 列时视为无绑定）
    $boundModels = [];
    try {
        $menuDb = \qbcms\Core\Database::getInstance();
        $menuRows = $menuDb->fetchAll('SELECT DISTINCT model FROM ' . $menuDb->table('categories'));
        foreach ($menuRows as $menuRow) {
            $boundName = isset($menuRow['model']) ? strtolower(trim((string)$menuRow['model'])) : '';
            if ($boundName !== '') {
                $boundModels[$boundName] = true;
            }
        }
    } catch (\Throwable $e) {
        $boundModels = [];
    }

    // 2) 生成菜单项：只保留「已被栏目绑定」的自定义模型
    $modelItems = [];
    if (!empty($boundModels)) {
        foreach (\qbcms\Core\ModelRegistry::instance()->all(true) as $mName => $mDef) {
            if (!empty($mDef['is_system'])) {
                continue; // 内置模型（文章/单页/专题）由各自的专用页面管理
            }
            if (empty($boundModels[$mName])) {
                continue; // 未被任何栏目绑定的模型不生成入口
            }
            $mTitle = (isset($mDef['title']) && $mDef['title'] !== '') ? $mDef['title'] : $mName;
            $modelItems[] = [
                'name'        => $mTitle . '管理',
                'controller'  => 'ContentModel',
                'action'      => 'content',
                'perm'        => 'content_model_' . $mName,
                'perm_parent' => 'content_model',
                // 自定义模型的内容管理用「拼图」图标：与「内容模型」定义入口（&#128230; 包箱）区分开
                'icon'        => '&#129513;',
                'params'      => ['name' => $mName],
            ];
        }
    }

    // 3) 定位「内容中心」分组：以内置项「内容模型」为锚点，不依赖分组下标
    if (!empty($modelItems)) {
        $anchorIndex = null;
        foreach ($menu as $gi => $g) {
            if (!isset($g['children'])) {
                continue;
            }
            foreach ($g['children'] as $child) {
                if (is_array($child) && !empty($child['controller'])
                    && strcasecmp($child['controller'], 'ContentModel') === 0) {
                    $anchorIndex = $gi;
                    break 2;
                }
            }
        }
        if ($anchorIndex === null) {
            // 兜底：内容中心分组被裁剪时新建一组承载模型入口
            $menu[] = ['name' => '内容中心', 'icon' => '&#128221;', 'children' => $modelItems];
        } else {
            // 插入点：紧接「文章管理」（Article 列表项）之后；找不到时退到「栏目管理」之后，再不行追加到末尾
            $insertAt = null;
            foreach ($menu[$anchorIndex]['children'] as $ci => $child) {
                if (!is_array($child) || empty($child['controller'])) {
                    continue;
                }
                if (strcasecmp($child['controller'], 'Article') === 0
                    && (empty($child['action']) || strcasecmp($child['action'], 'index') === 0)) {
                    $insertAt = $ci + 1;
                    break;
                }
            }
            if ($insertAt === null) {
                foreach ($menu[$anchorIndex]['children'] as $ci => $child) {
                    if (is_array($child) && !empty($child['controller'])
                        && strcasecmp($child['controller'], 'Category') === 0) {
                        $insertAt = $ci + 1;
                        break;
                    }
                }
            }
            if ($insertAt === null) {
                $insertAt = count($menu[$anchorIndex]['children']);
            }
            array_splice($menu[$anchorIndex]['children'], $insertAt, 0, $modelItems);
        }
    }
} catch (\Throwable $e) {
    error_log('[QBCMS Menu] dynamic models failed: ' . $e->getMessage());
}

// 清理 children 中可能存在的 null 项（如 UPDATE_STATS_ENABLED 关闭时产生的占位）
foreach ($menu as &$group) {
    if (isset($group['children'])) {
        $group['children'] = array_values(array_filter($group['children']));
    }
}
unset($group);

// 按权限过滤：先过滤二级项，空的一级自动隐藏
$menu = array_filter(array_map(function($group) use ($hasPerm, $hasPermExact) {
    if (isset($group['children'])) {
        $group['children'] = array_values(array_filter($group['children'], function($item) use ($hasPerm, $hasPermExact) {
            // perm 为空 = 无需权限（如「更多工具」聚合页：页面内逐项按权限显示可用性）
            if (!isset($item['perm']) || $item['perm'] === '') {
                return true;
            }
            // 精确匹配项（如「内容模型」定义入口）：只认父键本身，不被模型子键继承
            if (!empty($item['perm_exact'])) {
                return $hasPermExact($item['perm']);
            }
            // 带父键的项（如「{模型名}管理」）：持自身子键或父键均可见
            if (!empty($item['perm_parent'])) {
                return $hasPerm($item['perm']) || $hasPermExact($item['perm_parent']);
            }
            return $hasPerm($item['perm']);
        }));
        return empty($group['children']) ? null : $group;
    }
    if (!isset($group['perm']) || $group['perm'] === '') {
        return $group;
    }
    return $hasPerm($group['perm']) ? $group : null;
}, $menu));
// ===== 合并已启用插件的菜单 =====
// 插件菜单统一挂到「应用中心 → 官方应用」下，不再为每个插件单独生成一级分组：
// 官方应用始终是分组的首项，插件菜单按启用顺序追加在其后；插件内部控制器与权限键保持不变。
// 插件启用状态以数据库 plugins.enabled 为准（PluginManager::getAdminMenus），
// 菜单声明来自各插件 Plugin::adminMenus() 的结构化配置（title/controller/action/perm/icon）。
try {
    $pluginManager = new \qbcms\Core\PluginManager();
    $pluginMenus = $pluginManager->getAdminMenus();

    // 定位应用中心分组；前面的权限过滤可能已移除该分组，此时按需重建
    $appCenterIndex = null;
    foreach ($menu as $mi => $mg) {
        if (!isset($mg['name']) || (string)$mg['name'] !== '应用中心') {
            continue;
        }
        if (!isset($mg['children'])) {
            // 兼容旧结构：应用中心仍是独立的 Plugin 入口，就地转为分组
            $menu[$mi] = [
                'name'     => '应用中心',
                'icon'     => $mg['icon'] ?? '&#128230;',
                'children' => [
                    ['name' => '官方应用', 'controller' => 'Plugin', 'perm' => 'plugin', 'icon' => '&#128230;'],
                ],
            ];
        }
        $appCenterIndex = $mi;
        break;
    }

    foreach ($pluginMenus as $pluginName => $pluginGroup) {
        $children = [];
        foreach (($pluginGroup['items'] ?? []) as $pluginItem) {
            $perm = $pluginItem['perm'] ?? ($pluginName . '_admin');
            if (!$hasPerm($perm)) {
                continue;
            }
            $children[] = [
                'name'       => $pluginItem['title'] ?? $pluginItem['name'] ?? '菜单',
                'controller' => $pluginItem['controller'] ?? ucfirst($pluginName),
                'action'     => $pluginItem['action'] ?? 'index',
                'perm'       => $perm,
                'icon'       => $pluginItem['icon'] ?? '&#128248;',
            ];
        }
        // 权限过滤后无菜单项则该插件不产生入口
        if (empty($children)) {
            continue;
        }
        if ($appCenterIndex === null) {
            $menu[] = [
                'name'     => '应用中心',
                'icon'     => '&#128230;',
                'children' => [],
            ];
            $appCenterIndex = count($menu) - 1;
        }
        foreach ($children as $child) {
            $menu[$appCenterIndex]['children'][] = $child;
        }
    }
} catch (\Throwable $e) {
    error_log('[QBCMS Menu] plugin menus failed: ' . $e->getMessage());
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

// 控制台作为默认落地页时，只展开「控制台」分组；内容中心等分组由用户点击后展开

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
    // 优先命中「带 params 且精确匹配」的动态模型项（如「产品管理」），
    // 未命中时回退到原有「控制器名匹配」（如「内容模型」在模型编辑/新建时）
    $matchedItem = null;
    foreach ($group['children'] as $item) {
        if (!is_array($item) || empty($item['controller'])) {
            continue;
        }
        if (strcasecmp($currentController, $item['controller']) !== 0) {
            continue;
        }
        if (!empty($item['params'])) {
            // 动态模型项必须精确命中，避免用「产品管理」描述无关页面
            if ($isMenuItemActive($item)) {
                $matchedItem = $item;
                break;
            }
            continue;
        }
        if ($matchedItem === null) {
            $matchedItem = $item; // 回退候选，继续向后寻找精确命中项
        }
    }
    if ($matchedItem !== null) {
        $breadcrumb[$group['name']] = 'javascript:void(0);';
        $breadcrumb[$matchedItem['name']] = admin_url($matchedItem['controller'], $matchedItem['action'] ?? 'index', $matchedItem['params'] ?? []);
        break;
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
            <?php
            // 待处理退款申请计数：有申请时在「支付订单」旁显示红点，提醒管理员处理
            $payRefundBadge = 0;
            try {
                $__payDb  = \qbcms\Core\Database::getInstance();
                $__payRow = $__payDb->fetch('SELECT COUNT(*) AS c FROM ' . $__payDb->table('payment_order') . ' WHERE refund_status = 4');
                $payRefundBadge = $__payRow ? (int)$__payRow['c'] : 0;
            } catch (\Throwable $e) {
                $payRefundBadge = 0;
            }

            // 待处理业务计数：仅当当前管理员能看到「业务工作台」时统计，避免无权限也查库
            $hasBusinessMenu    = false;
            $pendingBusinessBadge = 0;
            $myBusinessBadge      = 0;
            foreach ($menu as $__g) {
                if (!isset($__g['children'])) {
                    if (isset($__g['controller']) && strcasecmp((string)$__g['controller'], 'Business') === 0) {
                        $hasBusinessMenu = true;
                        break;
                    }
                    continue;
                }
                foreach ($__g['children'] as $__it) {
                    if (is_array($__it) && isset($__it['controller']) && strcasecmp((string)$__it['controller'], 'Business') === 0) {
                        $hasBusinessMenu = true;
                        break 2;
                    }
                }
            }
            if ($hasBusinessMenu) {
                try {
                    $__bizDb  = \qbcms\Core\Database::getInstance();
                    $__bizRow = $__bizDb->fetch('SELECT COUNT(*) AS c FROM ' . $__bizDb->table('business') . ' WHERE status = 0');
                    $pendingBusinessBadge = $__bizRow ? (int)$__bizRow['c'] : 0;
                    // 指派给当前管理员的未办结业务：登录后侧边栏直接可见自己的待办
                    $__myId = isset($admin['id']) ? (int)$admin['id'] : 0;
                    if ($__myId > 0) {
                        $__myRow = $__bizDb->fetch(
                            'SELECT COUNT(*) AS c FROM ' . $__bizDb->table('business')
                            . ' WHERE status IN (0, 1) AND handler_id = ?',
                            [$__myId]
                        );
                        $myBusinessBadge = $__myRow ? (int)$__myRow['c'] : 0;
                    }
                } catch (\Throwable $e) {
                    $pendingBusinessBadge = 0;
                    $myBusinessBadge = 0;
                }
            }
            // 侧边栏位置有限，只放一个数字：优先显示「指派给我的」，没有指派时回退全局待处理
            $businessBadge     = $myBusinessBadge > 0 ? $myBusinessBadge : $pendingBusinessBadge;
            $businessBadgeMine = $myBusinessBadge > 0;
            ?>
            <?php foreach ($menu as $idx => $group): ?>
                <?php if (!isset($group['children'])): ?>
                    <!-- 独立项（控制台） -->
                    <a href="<?php echo admin_url($group['controller'], $group['action'] ?? 'index', $group['params'] ?? []); ?>"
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
                            <a href="<?php echo admin_url($item['controller'], $item['action'] ?? 'index', $item['params'] ?? []); ?>"
                               class="menu-item <?php echo $isMenuItemActive($item) ? 'active' : ''; ?>">
                                <span class="icon"><?php echo $item['icon']; ?></span>
                                <span class="menu-label"><?php echo e($item['name']); ?></span>
                                <?php if (($item['controller'] ?? '') === 'Payment' && $payRefundBadge > 0): ?>
                                <span style="margin-left:6px;background:#fee2e2;color:#b91c1c;border-radius:9px;padding:0 6px;font-size:11px;line-height:16px;"><?php echo (int)$payRefundBadge; ?></span>
                                <?php endif; ?>
                                <?php if (($item['controller'] ?? '') === 'Business' && $businessBadge > 0): ?>
                                <span class="menu-badge<?php echo $businessBadgeMine ? ' menu-badge-mine' : ''; ?>"
                                      title="<?php echo $businessBadgeMine ? '指派给我、尚未办结 ' . (int)$businessBadge . ' 条' : '待处理 ' . (int)$businessBadge . ' 条'; ?>"><?php echo (int)$businessBadge; ?></span>
                                <?php endif; ?>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <div class="sidebar-footer">
            <span class="version">QBCMS v<?php echo defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0'; ?></span>
            <?php
            // 新版本提示：读取缓存的检测结果（不联网），有更新时在版本号旁显示红色“新”标记
            $hasNewVersion = false;
            $newVersionNo  = '';
            if ($hasPerm('update')) {
                try {
                    $cachedUpdateInfo = (new \qbcms\Core\Updater())->getCachedInfo();
                    if (!empty($cachedUpdateInfo['has_update'])) {
                        $hasNewVersion = true;
                        $newVersionNo  = isset($cachedUpdateInfo['latest_version']) ? (string)$cachedUpdateInfo['latest_version'] : '';
                    }
                } catch (\Throwable $e) {
                    $hasNewVersion = false;
                }
            }
            if ($hasNewVersion): ?>
            <a class="version-new" href="<?php echo admin_url('Update', 'index'); ?>" title="发现新版本 v<?php echo e($newVersionNo); ?>，点击查看">新</a>
            <?php endif; ?>
        </div>
    </div>

    <!-- ===== 主区域 ===== -->
    <div class="admin-main" id="adminMain">

        <?php
        // P0 安全告警：调试模式或模拟支付误开时，在所有后台页面顶部提示
        $__p0Warns = [];
        if (defined('DEBUG_MODE') && DEBUG_MODE) {
            $__p0Warns[] = 'DEBUG_MODE 已开启，错误详情可能暴露给访客';
        }
        if ((string)site_config('pay_sandbox', '0') === '1') {
            $__p0Warns[] = '模拟支付 pay_sandbox 已开启，用户可自行标记订单已支付';
        }
        ?>
        <?php if (!empty($__p0Warns)): ?>
        <div style="margin:12px 18px 0;padding:10px 14px;border:1px solid #f5c2c7;background:#fdf2f2;color:#842029;border-radius:8px;font-size:13px;">
            安全提示：<?php echo e(implode('；', $__p0Warns)); ?>。请尽快在系统设置中关闭。
        </div>
        <?php endif; ?>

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
                        <div style="font-size:13px;color:#555;margin-bottom:4px;font-weight:500;">缓存状态</div>
                        <div id="cacheStatsLine" style="font-size:12px;color:#888;margin-bottom:8px;"><?php echo (int)$cacheStats['count']; ?> 个文件 / <?php echo e($cacheStats['size']); ?></div>
                        <div id="cacheFileList" style="max-height:120px;overflow-y:auto;margin-bottom:10px;border-top:1px solid #eee;padding-top:6px;<?php echo empty($cacheStats['files']) ? 'display:none;' : ''; ?>">
                            <?php foreach ($cacheStats['files'] as $cf): ?>
                            <div style="font-size:11px;color:#666;line-height:1.6;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="<?php echo e($cf['name']); ?>">
                                <?php echo e($cf['name']); ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($hasPerm('cache')): ?>
                        <button type="button" class="btn btn-primary" onclick="clearTplCacheQuick()" id="cacheQuickBtn" style="font-size:12px;padding:5px 12px;width:100%;">立即清除</button>
                        <?php else: ?>
                        <div style="font-size:11px;color:#999;text-align:center;padding:4px 0;">无权限清除缓存</div>
                        <?php endif; ?>
                        <span id="cacheQuickMsg" style="font-size:12px;color:#888;margin-top:6px;display:block;text-align:center;"></span>
                    </div>
                </span>
                <?php
                // 顶栏显示名：昵称优先、空回退用户名；老会话没有昵称时回查一次，保证改了昵称立即生效
                $__meDisplay = admin_display_name($admin, '管理员');
                if (!empty($admin['id'])) {
                    try {
                        $__meRow = (new \model\AdminModel())->getById((int)$admin['id']);
                        if (is_array($__meRow)) {
                            $__meDisplay = admin_display_name($__meRow, $__meDisplay);
                        }
                    } catch (\Throwable $e) {
                        // 查询失败按会话显示名展示
                    }
                }
                ?>
                <a class="user-name" href="<?php echo admin_url('AdminProfile', 'index'); ?>" title="<?php echo e('个人信息 · 用户名：' . ($admin['username'] ?? '')); ?>" style="text-decoration:none;"><?php echo e($__meDisplay); ?></a>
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
        // 重新打开时清空上一次的清除结果、恢复按钮，避免残留过期提示被误当成当前状态
        if (!show) {
            var msg = document.getElementById('cacheQuickMsg');
            if (msg) msg.textContent = '';
            var btn = document.getElementById('cacheQuickBtn');
            if (btn) btn.disabled = false;
        }
    });
    document.addEventListener('click', function() {
        menu.style.display = 'none';
    });
    menu.addEventListener('click', function(e) {
        e.stopPropagation();
    });
})();

/** HTML 转义（缓存文件名来自模板解析结果，渲染前统一转义） */
function cacheEsc(s) {
    return String(s === null || s === undefined ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

/** 就地把下拉里的缓存状态刷新为接口回传的实时统计 */
function renderCacheStats(stats) {
    if (!stats) return;
    var line = document.getElementById('cacheStatsLine');
    if (line) {
        line.textContent = (parseInt(stats.count, 10) || 0) + ' 个文件 / ' + (stats.size || '0 B');
    }
    var list = document.getElementById('cacheFileList');
    if (list) {
        var files = stats.files || [];
        if (files.length) {
            var html = '';
            for (var i = 0; i < files.length; i++) {
                var name = files[i] && files[i].name ? files[i].name : '';
                html += '<div style="font-size:11px;color:#666;line-height:1.6;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="' + cacheEsc(name) + '">' + cacheEsc(name) + '</div>';
            }
            list.innerHTML = html;
            list.style.display = '';
        } else {
            list.innerHTML = '';
            list.style.display = 'none';
        }
    }
}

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
                    if (res.success) {
                        // 清除后立即用接口回传的实时统计刷新状态（当前剩余文件数与体积）
                        renderCacheStats(res.stats);
                        msg.textContent = '已清除 ' + res.cleared + ' 个文件'
                            + (res.stats ? '（当前 ' + (parseInt(res.stats.count, 10) || 0) + ' 个文件 / ' + (res.stats.size || '0 B') + '）' : '');
                    } else {
                        msg.textContent = '清除失败';
                    }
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
