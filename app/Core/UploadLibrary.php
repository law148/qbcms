<?php
/**
 * UploadLibrary — 文件库（后台「从文件库选择」）可见性策略的唯一来源
 *
 * 背景与目标
 * ----------
 * 改造前，文件库端点（admin/assets/kindeditor/php/file_manager_json.php）会把 uploads/ 下
 * 所有图片（会员头像、投稿配图、相册图片等）无差别返回给任何已登录的管理员 / 会员，
 * 既暴露了会员私有内容，也让「私密相册」形同虚设。本类把「哪些目录、哪些文件、对谁可见」
 * 收敛为一份可复用的策略，供端点与前端选择器共用，避免各处各写一套判定。
 *
 * 可见性模型
 * ----------
 * 1) 目录分类（按相对 uploads/ 的首段）：
 *      content  站点内容图（根目录散图、YYYY/MM/DD 日期目录及自定义子目录）
 *      image    系统形象图（站点 Logo、二维码、水印等，uploads/image/）
 *      album    相册图片（uploads/album/… ，公开性由相册插件声明）
 *      member   会员上传（uploads/member/{会员ID}/… ，私有）
 *      avatar   会员头像（uploads/avatar/{会员ID}/… ，私有）
 * 2) 场景（scope）→ 可见分类：
 *      content（默认，内容配图）→ content + image + album(仅公开相册)
 *      album                    → album（相册管理语境，含私密）
 *      member                   → member
 *      avatar                   → avatar
 *      all（浏览全部）           → 全部（且要求具备 upload_manage 权限）
 * 3) 会员（非管理员）不按 scope 取值，库根直接重映射到 member/{会员ID}/（见 memberRoot()），
 *    因此会员只能看到、也只能取到本人上传。
 *
 * 插件声明
 * --------
 * 插件可在自身 plugin.json 中声明上传目录与公开性，例如相册插件：
 *      "upload_dirs": [ { "prefix": "album/", "visibility": "album",
 *                         "provider": "LibraryVisibility" } ]
 * 核心据此加载 <插件目录>/<provider>.php 并调用其 visiblePaths()：
 *    - 返回数组：该前缀下「可见」的相对路径集合（其余同前缀文件视为不可见）；
 *    - 返回 null：不作限定（表缺失等情况回落，保持既有行为，避免误伤）。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

final class UploadLibrary
{
    /** 目录分类 */
    const C_CONTENT = 'content';
    const C_IMAGE   = 'image';
    const C_ALBUM   = 'album';
    const C_MEMBER  = 'member';
    const C_AVATAR  = 'avatar';

    /** 场景 */
    const SCOPE_CONTENT = 'content';
    const SCOPE_ALBUM   = 'album';
    const SCOPE_MEMBER  = 'member';
    const SCOPE_AVATAR  = 'avatar';
    const SCOPE_ALL     = 'all';

    /** 全部合法场景 */
    const SCOPES = [
        self::SCOPE_CONTENT,
        self::SCOPE_ALBUM,
        self::SCOPE_MEMBER,
        self::SCOPE_AVATAR,
        self::SCOPE_ALL,
    ];

    /** @var array|null 插件声明的可见性提供者：prefix => 类名 */
    private static $providers = null;

    // ================================================================
    // 一、基础
    // ================================================================

    /**
     * uploads 目录绝对路径（不含末尾斜杠）
     * @return string
     */
    public static function uploadRoot()
    {
        $root = defined('ROOT_PATH')
            ? (string)ROOT_PATH
            : dirname(dirname(__DIR__));
        return str_replace('\\', '/', rtrim($root, '/')) . '/uploads';
    }

    /**
     * 归一化相对路径（统一斜杠、去掉首尾斜杠）
     * @param string $rel
     * @return string
     */
    public static function normalize($rel)
    {
        return trim(str_replace('\\', '/', (string)$rel), '/');
    }

    /**
     * 目录分类：取相对 uploads/ 的首段
     * @param string $rel
     * @return string C_*
     */
    public static function classify($rel)
    {
        $rel = self::normalize($rel);
        if ($rel === '') {
            return self::C_CONTENT;
        }
        $parts = explode('/', $rel);
        switch (strtolower($parts[0])) {
            case 'avatar':
                return self::C_AVATAR;
            case 'member':
                return self::C_MEMBER;
            case 'album':
                return self::C_ALBUM;
            case 'image':
                return self::C_IMAGE;
            default:
                return self::C_CONTENT;
        }
    }

    /**
     * 会员归属 ID：member/{ID}/… 与 avatar/{ID}/… 返回对应 ID，否则 0
     * @param string $rel
     * @return int
     */
    public static function ownerIdOf($rel)
    {
        $parts = explode('/', self::normalize($rel));
        if (count($parts) >= 2
            && in_array($parts[0], ['member', 'avatar'], true)
            && ctype_digit($parts[1])) {
            return (int)$parts[1];
        }
        return 0;
    }

    // ================================================================
    // 二、会话判定
    // ================================================================

    /**
     * @param array $session
     * @return bool
     */
    public static function isAdmin(array $session)
    {
        return !empty($session['admin_id']);
    }

    /**
     * 会员 ID（管理员视角恒为 0，避免误按会员范围收窄）
     * @param array $session
     * @return int
     */
    public static function memberIdOf(array $session)
    {
        if (self::isAdmin($session)) {
            return 0;
        }
        return isset($session['member_id']) ? (int)$session['member_id'] : 0;
    }

    /**
     * 是否具备「浏览全部」能力：管理员且具备上传管理权限（超管以 * 通配）。
     * 权限尚未载入会话（null）时按登录态放行，与端点既有口径保持一致。
     * @param array $session
     * @return bool
     */
    public static function canBrowseAll(array $session)
    {
        if (!self::isAdmin($session)) {
            return false;
        }
        $perms = isset($session['admin_permissions']) ? $session['admin_permissions'] : null;
        if (!is_array($perms)) {
            return true;
        }
        return in_array('*', $perms, true) || in_array('upload_manage', $perms, true);
    }

    // ================================================================
    // 三、上下文与范围
    // ================================================================

    /**
     * 构建可见性上下文
     *
     * @param array  $session 会话（可只填 admin_id / admin_permissions / member_id 有效字段）
     * @param string $scope   场景（非法值回落 content）
     * @param int    $albumId 可选：相册 ID（scope=album 时用于限定具体相册语境）
     * @return array
     */
    public static function context(array $session, $scope = self::SCOPE_CONTENT, $albumId = 0)
    {
        $scope = strtolower(trim((string)$scope));
        if (!in_array($scope, self::SCOPES, true)) {
            $scope = self::SCOPE_CONTENT;
        }

        $isAdmin = self::isAdmin($session);
        $mid     = isset($session['member_id']) ? (int)$session['member_id'] : 0;

        // 显式声明「会员场景」（scope=member）：即便同一会话另有管理员身份
        //（同一浏览器既登录后台又登录会员），也按会员本人语境处理——
        // 会员中心的上传与文件库都应归属本人，而不是落到站点级目录 / 展示全部会员文件。
        if ($scope === self::SCOPE_MEMBER && $mid > 0) {
            $isAdmin = false;
        }

        if (!$isAdmin) {
            // 会员：范围恒为「本人」，由端点把库根重映射到 member/{ID}/
            $scope = self::SCOPE_MEMBER;
        } elseif ($scope === self::SCOPE_ALL && !self::canBrowseAll($session)) {
            // 无「浏览全部」权限：回落到内容范围，避免越权
            $scope = self::SCOPE_CONTENT;
        }

        return [
            'actor'     => $isAdmin ? 'admin' : ($mid > 0 ? 'member' : 'guest'),
            'member_id' => $isAdmin ? 0 : $mid,
            'scope'     => $scope,
            'album_id'  => (int)$albumId,
            'classes'   => self::scopeClasses($scope),
        ];
    }

    /**
     * 场景 → 可见目录分类
     * @param string $scope
     * @return array
     */
    public static function scopeClasses($scope)
    {
        switch ($scope) {
            case self::SCOPE_ALBUM:
                return [self::C_ALBUM];
            case self::SCOPE_MEMBER:
                return [self::C_MEMBER];
            case self::SCOPE_AVATAR:
                return [self::C_AVATAR];
            case self::SCOPE_ALL:
                return [self::C_CONTENT, self::C_IMAGE, self::C_ALBUM, self::C_MEMBER, self::C_AVATAR];
            case self::SCOPE_CONTENT:
            default:
                return [self::C_CONTENT, self::C_IMAGE, self::C_ALBUM];
        }
    }

    /**
     * 会员的库根（相对 uploads/）；非会员返回 ''
     * @param array $ctx
     * @return string
     */
    public static function memberRoot(array $ctx)
    {
        if (isset($ctx['actor']) && $ctx['actor'] === 'member' && !empty($ctx['member_id'])) {
            return 'member/' . (int)$ctx['member_id'];
        }
        return '';
    }

    // ================================================================
    // 四、可见性判定
    // ================================================================

    /**
     * 单个文件（相对 uploads/ 的路径）是否对当前上下文可见
     * @param string $rel
     * @param array  $ctx
     * @return bool
     */
    public static function isVisible($rel, array $ctx)
    {
        $rel = self::normalize($rel);
        if ($rel === '') {
            return false;
        }
        $cls   = self::classify($rel);
        $actor = isset($ctx['actor']) ? $ctx['actor'] : 'guest';

        if ($actor === 'guest') {
            return false;
        }
        if ($actor === 'member') {
            $mid = isset($ctx['member_id']) ? (int)$ctx['member_id'] : 0;
            if ($mid <= 0) {
                return false;
            }
            if ($cls !== self::C_MEMBER && $cls !== self::C_AVATAR) {
                return false;
            }
            return self::ownerIdOf($rel) === $mid;
        }

        // 管理员：按场景分类过滤
        $classes = isset($ctx['classes']) ? $ctx['classes'] : [];
        if (!in_array($cls, $classes, true)) {
            return false;
        }
        if ($cls === self::C_ALBUM) {
            return self::albumVisible($rel, $ctx);
        }
        return true;
    }

    /**
     * 目录（相对 uploads/ 的路径，末尾可带 /）是否可进入 / 可列出
     * @param string $rel
     * @param array  $ctx
     * @return bool
     */
    public static function isDirVisible($rel, array $ctx)
    {
        $rel = self::normalize($rel);
        if ($rel === '') {
            return true;
        }
        $actor = isset($ctx['actor']) ? $ctx['actor'] : 'guest';
        if ($actor === 'guest') {
            return false;
        }
        $cls = self::classify($rel);

        if ($actor === 'member') {
            $mid = isset($ctx['member_id']) ? (int)$ctx['member_id'] : 0;
            $parts = explode('/', $rel);
            // 会员：仅允许进入本人 member/{ID}/ 之下（库根重映射后通常不会出现该分支）
            return $mid > 0
                && $parts[0] === 'member'
                && isset($parts[1]) && ctype_digit($parts[1]) && (int)$parts[1] === $mid;
        }

        $classes = isset($ctx['classes']) ? $ctx['classes'] : [];
        return in_array($cls, $classes, true);
    }

    /**
     * 过滤一组相对路径（保持顺序）
     * @param array $rels
     * @param array $ctx
     * @return array
     */
    public static function filter(array $rels, array $ctx)
    {
        $out = [];
        foreach ($rels as $rel) {
            if (self::isVisible($rel, $ctx)) {
                $out[] = $rel;
            }
        }
        return $out;
    }

    // ================================================================
    // 五、相册公开性（插件声明）
    // ================================================================

    /**
     * 相册图片是否可见：内容范围下仅「公开相册」的图片可见；
     * 相册管理语境（scope=album）下不作此限定。
     * @param string $rel
     * @param array  $ctx
     * @return bool
     */
    private static function albumVisible($rel, array $ctx)
    {
        if (isset($ctx['scope']) && $ctx['scope'] === self::SCOPE_ALBUM) {
            return true;
        }
        $paths = self::providerVisiblePaths('album');
        if ($paths === null) {
            // 无插件声明（如相册插件未安装）：保持既有行为，不额外收窄
            return true;
        }
        return isset($paths[self::normalize($rel)]);
    }

    /**
     * 取某前缀下的「可见相对路径」集合
     * @param string $prefix 相对 uploads/ 的前缀（如 album）
     * @return array|null 返回 null 表示不作限定
     */
    public static function providerVisiblePaths($prefix)
    {
        $prefix = self::normalize($prefix);
        $providers = self::providers();
        $key = $prefix . '/';
        if (!isset($providers[$key])) {
            return null;
        }
        $class = $providers[$key];
        try {
            if (!class_exists($class) || !method_exists($class, 'visiblePaths')) {
                return null;
            }
            $res = call_user_func([$class, 'visiblePaths']);
        } catch (\Throwable $e) {
            return null;
        }
        if ($res === null) {
            return null;
        }
        $set = [];
        foreach ((array)$res as $p) {
            $p = self::normalize($p);
            if ($p !== '') {
                $set[$p] = true;
            }
        }
        return $set;
    }

    /**
     * 扫描插件声明：各插件目录下 plugin.json 的 upload_dirs[] → 可见性提供者
     * @return array prefix（含末尾 /） => 类名
     */
    public static function providers()
    {
        if (self::$providers !== null) {
            return self::$providers;
        }
        self::$providers = [];
        $base = dirname(__DIR__) . '/plugins';
        $files = glob($base . '/*/plugin.json');
        if (!is_array($files)) {
            return self::$providers;
        }
        foreach ($files as $jsonFile) {
            $raw = @file_get_contents($jsonFile);
            if ($raw === false) {
                continue;
            }
            $meta = json_decode($raw, true);
            if (!is_array($meta) || empty($meta['upload_dirs']) || !is_array($meta['upload_dirs'])) {
                continue;
            }
            $pluginDir = dirname($jsonFile);
            $namespace = 'qbcms\\Plugin\\' . self::studly(basename($pluginDir));
            foreach ($meta['upload_dirs'] as $entry) {
                if (!is_array($entry) || empty($entry['prefix']) || empty($entry['provider'])) {
                    continue;
                }
                $providerName = self::studly(pathinfo((string)$entry['provider'], PATHINFO_FILENAME));
                $providerFile = $pluginDir . '/' . $providerName . '.php';
                if (!is_file($providerFile)) {
                    continue;
                }
                require_once $providerFile;
                $class = $namespace . '\\' . $providerName;
                if (class_exists($class)) {
                    self::$providers[self::normalize($entry['prefix']) . '/'] = $class;
                }
            }
        }
        return self::$providers;
    }

    /**
     * 目录名 / 文件名词转驼峰（editor-tinymce → EditorTinymce），与 PluginManager 约定一致
     * @param string $name
     * @return string
     */
    public static function studly($name)
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', (string)$name)));
    }
}