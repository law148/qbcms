<?php
/**
 * MemberMenu - 会员中心侧边栏菜单的声明式注册表
 *
 * 定位：会员中心入口过去写死在 member_sidebar() 的数组里，新增入口必须改函数；
 * 本类把入口登记为声明式数据（键名、显示名、链接、所需会员权限键、排序、是否启用），
 * 渲染方只按注册表输出，扩展方通过 register() 或 member.menu 事件追加即可。
 *
 * 约定：
 *   - url 支持两种写法：'member:{action}'（/member/{action}）与 'path:/xxx'（站点根下路径）；
 *   - permission 为空串表示「仅需登录」，其余与会员角色权限键保持一致
 *     （dashboard / profile / contribution / comment / guestbook / favorite）；
 *   - order 决定渲染顺序（数值小在前），同序按声明先后稳定排列。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class MemberMenu
{
    /** @var array 运行时追加的菜单项（key => 定义） */
    private static $registered = [];

    /**
     * 内置菜单项（声明式）
     *
     * 顺序与历史上的硬编码数组完全一致，标签与链接也保持不变（零回归）。
     *
     * @return array key => 定义
     */
    public static function builtin()
    {
        return [
            'dashboard' => [
                'key' => 'dashboard', 'label' => '仪表板', 'url' => 'member:dashboard',
                'permission' => 'dashboard', 'order' => 10, 'enabled' => true,
            ],
            'myBusiness' => [
                // 会员办事中心（B2）：通用业务记录入口，登录即可访问（业务差异由数据呈现，不写死在菜单）
                'key' => 'myBusiness', 'label' => '我的业务', 'url' => 'member:myBusiness',
                'permission' => '', 'order' => 15, 'enabled' => true,
            ],
            'myMessages' => [
                'key' => 'myMessages', 'label' => '我的消息', 'url' => 'member:myMessages',
                'permission' => '', 'order' => 16, 'enabled' => true,
            ],
            'myApplications' => [
                // 已收口到「我的业务」的应聘分类，左侧不再单独占位；
                // 页面本身保留（/member/myApplications 仍可直达），入口由 myBusiness?biz=apply 提供。
                'key' => 'myApplications', 'label' => '我的应聘', 'url' => 'member:myApplications',
                'permission' => 'apply', 'order' => 17, 'enabled' => false, 'biz' => 'apply',
            ],
            'contributions' => [
                // 投稿入口保持独立：投稿有独立的数据口径（业务记录 + 已落库文章合并），不再并入「我的业务」分类。
                'key' => 'contributions', 'label' => '我的文章投稿', 'url' => 'path:/contribution/list',
                'permission' => 'contribution', 'order' => 20, 'enabled' => true,
            ],
            'create' => [
                // 投稿入口保持独立。
                'key' => 'create', 'label' => '我要投稿', 'url' => 'path:/contribution/create',
                'permission' => 'contribution', 'order' => 30, 'enabled' => true,
            ],
            'myComments' => [
                'key' => 'myComments', 'label' => '我的评论', 'url' => 'member:myComments',
                'permission' => 'comment', 'order' => 40, 'enabled' => true,
            ],
            'myGuestbook' => [
                'key' => 'myGuestbook', 'label' => '我的留言', 'url' => 'member:myGuestbook',
                'permission' => 'guestbook', 'order' => 50, 'enabled' => true,
            ],
            'myFavorites' => [
                'key' => 'myFavorites', 'label' => '我的收藏', 'url' => 'member:myFavorites',
                'permission' => 'favorite', 'order' => 60, 'enabled' => true,
            ],
            'myLikes' => [
                // 点赞没有独立的角色权限键，登录会员即可访问（与前台点赞按钮的口径一致）
                'key' => 'myLikes', 'label' => '我的点赞', 'url' => 'member:myLikes',
                'permission' => '', 'order' => 70, 'enabled' => true,
            ],
            'profile' => [
                'key' => 'profile', 'label' => '修改资料', 'url' => 'member:profile',
                'permission' => 'profile', 'order' => 80, 'enabled' => true,
            ],
        ];
    }

    /**
     * 全部菜单项（内置 + 运行时注册）
     * @return array
     */
    public static function all()
    {
        $items = array_merge(self::builtin(), self::$registered);

        // 业务化入口（B0）：由 BizRegistry 注册表驱动，不在代码里写死业务分支。
        // 只纳入「已启用且声明了 route」的业务类型；权限由 available() 统一过滤，避免入口隐形。
        // 与既有入口链接重复时跳过，防止出现同名重复菜单项。
        if (class_exists('\qbcms\Core\BizRegistry')) {
            try {
                foreach (\qbcms\Core\BizRegistry::enabled() as $bizKey => $def) {
                    $route = (string)$def['route'];
                    if ($route === '') {
                        continue;
                    }
                    $menuKey = 'biz_' . $bizKey;
                    if (isset($items[$menuKey])) {
                        continue;
                    }
                    $duplicated = false;
                    foreach ($items as $item) {
                        if ((string)(isset($item['url']) ? $item['url'] : '') === $route) {
                            $duplicated = true;
                            break;
                        }
                    }
                    if ($duplicated) {
                        continue;
                    }
                    $items[$menuKey] = [
                        'label'      => (string)$def['name'] !== '' ? (string)$def['name'] : $bizKey,
                        'url'        => $route,
                        'permission' => (string)$def['perm'],
                        'order'      => 60,
                        'enabled'    => true,
                        'biz'        => $bizKey,
                    ];
                }
            } catch (\Throwable $e) {
                // 注册表异常不得影响菜单渲染
            }
        }

        return $items;
    }

    /**
     * 「我的业务」二级菜单子项：按可办理的业务类型生成
     *
     * 只纳入通过 BizGate 判定（启用 + 栏目可见 + 有权限 + 表单就绪）的类型；
     * 投稿（contribute）保持独立入口，不作为业务子项。
     *
     * @param array|null $member 会员数据（用于取权限键）
     * @return array<int,array>
     */
    public static function businessChildren($member = null)
    {
        if (!class_exists('\qbcms\Core\BizGate')) {
            return [];
        }
        $perms = (is_array($member) && isset($member['permissions']) && is_array($member['permissions']))
            ? $member['permissions']
            : \qbcms\Core\BizGate::currentPerms();

        try {
            $types = \qbcms\Core\BizGate::visible($perms);
        } catch (\Throwable $e) {
            return [];
        }

        $children = [
            // 展开后的第一项：回到「我的业务」全部业务（不带分类）
            [
                'key'   => 'biz_all',
                'label' => '全部业务',
                'url'   => 'member:myBusiness',
                'biz'   => '',
            ],
        ];
        foreach ($types as $key => $def) {
            if ((string)$key === 'contribute') {
                continue;
            }
            $children[] = [
                'key'   => 'biz_' . $key,
                'label' => (string)$def['name'] !== '' ? (string)$def['name'] : (string)$key,
                'url'   => 'member:myBusiness?biz=' . rawurlencode((string)$key),
                'biz'   => (string)$key,
            ];
        }
        return $children;
    }

    /**
     * 运行时注册菜单项（插件或站内扩展使用）
     *
     * @param string $key 菜单键名（小写字母开头）
     * @param array  $def [label, url, permission, order, enabled]
     * @return bool 是否注册成功
     */
    public static function register($key, array $def)
    {
        $key = trim((string)$key);
        // 键名沿用内置项的大小写风格（如 myFavorites），首字母小写、允许后续大写与下划线
        if ($key === '' || !preg_match('/^[a-z][a-zA-Z0-9_]{0,31}$/', $key)) {
            return false;
        }
        $def['key']        = $key;
        $def['label']      = (string)(isset($def['label']) ? $def['label'] : $key);
        $def['url']        = (string)(isset($def['url']) ? $def['url'] : 'member:' . $key);
        $def['permission'] = (string)(isset($def['permission']) ? $def['permission'] : '');
        $def['order']      = (int)(isset($def['order']) ? $def['order'] : 100);
        $def['enabled']    = array_key_exists('enabled', $def) ? (bool)$def['enabled'] : true;
        self::$registered[$key] = $def;
        return true;
    }

    /**
     * 移除已注册或内置的菜单项
     * @param string $key
     * @return bool
     */
    public static function remove($key)
    {
        $key = (string)$key;
        unset(self::$registered[$key]);
        // 内置项改为停用（保留声明，便于后续恢复与预览）
        $builtin = self::builtin();
        if (isset($builtin[$key])) {
            $builtin[$key]['enabled'] = false;
            self::$registered[$key] = $builtin[$key];
        }
        return true;
    }

    /**
     * 解析菜单项链接
     * @param array $def 菜单项定义
     * @return string
     */
    public static function url(array $def)
    {
        $url = (string)(isset($def['url']) ? $def['url'] : '');
        if (strpos($url, 'member:') === 0) {
            $rest  = substr($url, strlen('member:'));
            $qpos  = strpos($rest, '?');
            $action = $qpos === false ? $rest : substr($rest, 0, $qpos);
            $query  = $qpos === false ? '' : substr($rest, $qpos);
            $base   = function_exists('member_url') ? member_url($action) : '/member/' . $action;
            return $base . $query;
        }
        if (strpos($url, 'path:') === 0) {
            $base = defined('SITE_URL') ? (string)SITE_URL : '';
            return $base . substr($url, strlen('path:'));
        }
        return $url;
    }

    /**
     * 当前访客是否拥有指定会员权限（空权限键表示仅需登录）
     * @param string $permission
     * @return bool
     */
    public static function allowed($permission)
    {
        $permission = (string)$permission;
        if ($permission === '') {
            return function_exists('member_is_logged_in') ? (bool)member_is_logged_in() : true;
        }
        return function_exists('member_has_permission') ? (bool)member_has_permission($permission) : false;
    }

    /**
     * 可渲染的菜单项（按启用状态与权限过滤，并按 order 稳定排序）
     *
     * 扩展点：插件可在 member.menu 过滤器上改写或追加菜单项。
     * 过滤器参数：($items, $member)。
     *
     * @param array|null $member 会员数据行（可为 null）
     * @return array key => 定义
     */
    public static function available($member = null)
    {
        $items = self::all();

        if (class_exists('\qbcms\Core\Hook')) {
            try {
                $items = Hook::getInstance()->filter('member.menu', $items, $member);
            } catch (\Throwable $e) {
                // 扩展异常不得影响菜单渲染
            }
        }

        $out = [];
        $seq = 0;
        foreach ((array)$items as $key => $def) {
            $seq++;
            if (!is_array($def)) {
                continue;
            }
            $enabled = array_key_exists('enabled', $def) ? (bool)$def['enabled'] : true;
            if (!$enabled) {
                continue;
            }
            $permission = (string)(isset($def['permission']) ? $def['permission'] : '');
            if (!self::allowed($permission)) {
                continue;
            }

            // 业务化入口：除权限外还须通过 BizGate 三层判定
            // （启用开关 → 栏目已发布可见 → 角色有权限），与页面准入共用同一判定，避免「入口藏了但地址能进」
            if (!empty($def['biz']) && class_exists('\qbcms\Core\BizGate')) {
                $perms = (is_array($member) && isset($member['permissions']) && is_array($member['permissions']))
                    ? $member['permissions']
                    : \qbcms\Core\BizGate::currentPerms();
                try {
                    if (!\qbcms\Core\BizGate::canEnter($perms, (string)$def['biz'])) {
                        continue;
                    }
                } catch (\Throwable $e) {
                    continue;
                }
            }
            $def['key']   = (string)(isset($def['key']) ? $def['key'] : $key);
            $def['order'] = (int)(isset($def['order']) ? $def['order'] : 100);
            $def['_seq']  = $seq;
            $out[$def['key']] = $def;
        }

        uasort($out, function ($a, $b) {
            if ($a['order'] !== $b['order']) {
                return ($a['order'] < $b['order']) ? -1 : 1;
            }
            return ($a['_seq'] < $b['_seq']) ? -1 : (($a['_seq'] > $b['_seq']) ? 1 : 0);
        });

        // 「我的业务」二级菜单：按可办理的业务类型生成子项（投稿保持独立入口，不并入）
        if (isset($out['myBusiness'])) {
            $children = self::businessChildren($member);
            if (!empty($children)) {
                $out['myBusiness']['children'] = $children;
            }
        }

        return $out;
    }
}