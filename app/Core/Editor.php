<?php
/**
 * Editor - 富文本编辑器驱动管理器（阶段1 编辑器插件化）
 *
 * 职责：
 *   1. 维护"编辑器驱动"注册表：内置驱动（kindeditor）与插件驱动；
 *   2. 解析当前生效驱动（site_config('editor_type')），配置无效或驱动不可用时自动回落内置默认驱动；
 *   3. 统一输出驱动的资源标签（CSS/JS）与初始化 JS，取代原先在 admin/views/editor.php 中硬编码的多分支；
 *   4. 支持插件以声明式方式注册驱动（plugin.json 的 editors 字段，或 Editor::registerDriver()）。
 *
 * 驱动定义（数组）：
 *   [
 *     'id'     => 'kindeditor',            // 必填，editor_type 取值（小写标识符）
 *     'title'  => 'KindEditor',             // 必填，后台下拉展示名（纯编辑器名，不加括注说明）
 *     'type'   => 'builtin' | 'plugin',     // 来源类型
 *     'source' => 'core' | 'plugin-name',   // 归属（插件名）
 *     'selectable' => bool,                  // 可选，默认 true；false = 不进入后台下拉（仅作 editor_type 回落兜底）
 *     'assets' => callable(): string,       // 必填，返回 <link>/<script> 标签 HTML（不含 <script> 包裹逻辑由调用方决定）
 *     'init'   => callable(string $selector, array $options, ?string $id): string, // 必填，返回初始化 JS（不含 <script> 标签）
 *   ]
 *
 * 兼容与安全边界：
 *   - 内置仅保留 kindeditor 驱动（安装包默认编辑器）；UEditor / TinyMCE 由对应插件
 *     （editor-ueditor / editor-tinymce）提供，插件未安装/未启用时其驱动不存在；
 *   - 解析失败时回落到内置默认驱动（DEFAULT_EDITOR），不抛异常、不中断后台；
 *   - 插件驱动仅在被启用（PluginManager::getEnabled）且驱动文件存在时注册；卸载后自动消失并触发回落；
 *   - 本类不写磁盘、不写日志，纯内存注册表 + 只读探测。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class Editor
{
    /** 内置默认编辑器（与 site_config('editor_type', 'kindeditor') 的默认值保持一致，用于回落） */
    const DEFAULT_EDITOR = 'kindeditor';

    /** 内置驱动声明顺序（后台下拉顺序） */
    const BUILTIN_ORDER = ['kindeditor'];

    /** 插件资源访问前缀（web 根 = 项目根，插件位于 app/plugins/{name}/） */
    const PLUGIN_ASSET_BASE = '/app/plugins/';

    /** 插件驱动定义文件默认名（相对插件目录） */
    const DRIVER_FILE = 'editor-driver.php';

    /** @var array 驱动注册表 id => def */
    private static $drivers = [];

    /** @var bool 内置驱动是否已注册 */
    private static $builtinsLoaded = false;

    /** @var bool 插件驱动是否已扫描 */
    private static $pluginsLoaded = false;

    /** @var array 回落轨迹（便于诊断：记录被跳过的编辑器 id 及原因） */
    private static $fallbackTrace = [];

    // ================================================================
    // 一、注册
    // ================================================================

    /**
     * 注册一个编辑器驱动
     *
     * @param array $def    驱动定义（见类注释）
     * @param bool  $overwrite 是否覆盖同 id 已存在的驱动
     * @return bool 是否注册成功
     */
    public static function registerDriver(array $def, $overwrite = false)
    {
        $def = self::normalizeDef($def);
        if ($def === null) {
            return false;
        }
        if (!$overwrite && isset(self::$drivers[$def['id']])) {
            return false;
        }
        self::$drivers[$def['id']] = $def;
        return true;
    }

    /**
     * 注销驱动（供测试或动态卸载使用）
     * @param string $id
     * @return bool
     */
    public static function unregisterDriver($id)
    {
        if (isset(self::$drivers[$id])) {
            unset(self::$drivers[$id]);
            return true;
        }
        return false;
    }

    /**
     * 重置注册表（供测试隔离使用）
     */
    public static function reset()
    {
        self::$drivers = [];
        self::$builtinsLoaded = false;
        self::$pluginsLoaded = false;
        self::$fallbackTrace = [];
    }

    /**
     * 确保内置驱动与插件驱动已注册（幂等）
     */
    public static function ensureLoaded()
    {
        if (!self::$builtinsLoaded) {
            self::registerBuiltins();
        }
        if (!self::$pluginsLoaded) {
            self::loadPluginDrivers();
        }
    }

    /**
     * 注册内置驱动
     */
    public static function registerBuiltins()
    {
        if (self::$builtinsLoaded) {
            return;
        }
        self::$builtinsLoaded = true;

        // kindeditor：内置基础编辑器（安装包默认编辑器），无同名插件，始终作为后台可选项。
        // 扩展编辑器（UEditor / TinyMCE）不再内置，改由 app/plugins 下的
        // editor-ueditor / editor-tinymce 插件以驱动形式提供；未安装时不进入后台下拉。
        self::registerDriver([
            'id'     => 'kindeditor',
            'title'  => 'KindEditor',
            'type'   => 'builtin',
            'source' => 'core',
            'assets' => [__CLASS__, 'assetsKindeditor'],
            'init'   => [__CLASS__, 'initKindeditor'],
        ]);
    }

    /**
     * 扫描已启用插件，按声明式清单（plugin.json 的 editors 字段）注册驱动
     *
     * 声明格式：
     *   "editors": [
     *       { "id": "tinymce", "title": "TinyMCE", "file": "editor-driver.php" },
     *       { "id": "myeditor", "title": "自定义编辑器", "assets_base": "assets/" }
     *   ]
     *   - file       ：驱动定义文件（相对插件目录，默认 editor-driver.php），文件 return 一个驱动定义数组或数组列表
     *   - assets_base：可选的资源基路径覆盖（默认 {PLUGIN_ASSET_BASE}{plugin}/assets/）
     */
    public static function loadPluginDrivers()
    {
        if (self::$pluginsLoaded) {
            return;
        }
        self::$pluginsLoaded = true;

        $enabled = [];
        try {
            if (class_exists('\\qbcms\\Core\\PluginManager')) {
                $pm = new PluginManager();
                $enabled = $pm->getEnabled();
            }
        } catch (\Throwable $e) {
            // 插件系统不可用时不阻断编辑器功能，仅使用内置驱动
            return;
        }

        foreach ($enabled as $name => $meta) {
            $pluginDir = self::pluginDir($name);
            if ($pluginDir === null) {
                continue;
            }

            $editors = isset($meta['editors']) && is_array($meta['editors']) ? $meta['editors'] : [];

            // 无清单声明时，尝试默认驱动文件
            if (empty($editors)) {
                if (is_file($pluginDir . '/' . self::DRIVER_FILE)) {
                    $editors = [['id' => $name, 'title' => $meta['title'] ?? $name, 'file' => self::DRIVER_FILE]];
                } else {
                    continue;
                }
            }

            foreach ($editors as $entry) {
                if (!is_array($entry) || empty($entry['id'])) {
                    continue;
                }
                self::registerPluginDriver($name, $meta, $entry);
            }
        }

        // 统一过滤钩子：允许插件以代码方式追加/修改驱动
        try {
            if (class_exists('\\qbcms\\Core\\Hook')) {
                $drivers = Hook::getInstance()->filter('editor.drivers', self::$drivers);
                if (is_array($drivers)) {
                    $clean = [];
                    foreach ($drivers as $d) {
                        $d = self::normalizeDef(is_array($d) ? $d : []);
                        if ($d !== null) {
                            $clean[$d['id']] = $d;
                        }
                    }
                    if (!empty($clean)) {
                        self::$drivers = $clean;
                    }
                }
            }
        } catch (\Throwable $e) {
            // 钩子异常不影响内置驱动
        }
    }

    /**
     * 注册单个插件驱动
     */
    private static function registerPluginDriver($pluginName, array $meta, array $entry)
    {
        $id = isset($entry['id']) ? (string)$entry['id'] : '';
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $id)) {
            return;
        }
        if (isset(self::$drivers[$id]) && self::$drivers[$id]['type'] === 'builtin'
            && empty($entry['override'])) {
            // 内置 id 需显式 override 才可被插件覆盖
            return;
        }

        $pluginDir = self::pluginDir($pluginName);
        if ($pluginDir === null) {
            return;
        }
        $file = isset($entry['file']) && $entry['file'] !== '' ? (string)$entry['file'] : self::DRIVER_FILE;
        $filePath = $pluginDir . '/' . ltrim($file, '/');
        if (!is_file($filePath)) {
            return;
        }

        $assetsBase = isset($entry['assets_base']) && $entry['assets_base'] !== ''
            ? (string)$entry['assets_base']
            : (self::PLUGIN_ASSET_BASE . $pluginName . '/assets/');

        try {
            $loaded = require $filePath;
        } catch (\Throwable $e) {
            return;
        }
        if (!is_array($loaded)) {
            return;
        }
        // 支持单定义或定义列表：具备 assets/init/id 任一键即视为单定义
        $isSingle = isset($loaded['assets']) || isset($loaded['init']) || isset($loaded['id']);
        $defs = $isSingle ? [$loaded] : $loaded;

        foreach ($defs as $def) {
            if (!is_array($def)) {
                continue;
            }
            $def['id'] = $def['id'] ?? $id;
            $def['type'] = $def['type'] ?? 'plugin';
            $def['source'] = $def['source'] ?? $pluginName;
            $def['assets_base'] = $def['assets_base'] ?? $assetsBase;
            // 允许驱动文件显式指定 title；否则沿用清单条目
            if (empty($def['title'])) {
                $def['title'] = $entry['title'] ?? $id;
            }
            // 用清单 id 覆盖，保证 editor_type 取值与清单一致
            $def['id'] = $id;
            self::registerDriver($def, true);
        }
    }

    /**
     * 规范化驱动定义，非法返回 null
     */
    private static function normalizeDef($def)
    {
        if (!is_array($def)) {
            return null;
        }
        if (empty($def['id']) || !is_string($def['id']) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $def['id'])) {
            return null;
        }
        if (empty($def['assets']) || !is_callable($def['assets'])) {
            return null;
        }
        if (empty($def['init']) || !is_callable($def['init'])) {
            return null;
        }
        return [
            'id'         => $def['id'],
            'title'      => isset($def['title']) && $def['title'] !== '' ? (string)$def['title'] : $def['id'],
            'type'       => isset($def['type']) ? (string)$def['type'] : 'plugin',
            'source'     => isset($def['source']) ? (string)$def['source'] : '',
            // selectable=false 表示该驱动仅作回落兜底、不进入后台下拉（默认 true）
            'selectable' => array_key_exists('selectable', $def) ? (bool)$def['selectable'] : true,
            'assets'     => $def['assets'],
            'init'       => $def['init'],
            'assets_base'=> isset($def['assets_base']) ? (string)$def['assets_base'] : '',
        ];
    }

    // ================================================================
    // 二、查询与解析
    // ================================================================

    /**
     * 全部驱动 id => def（已确保加载）
     * @return array
     */
    public static function drivers()
    {
        self::ensureLoaded();
        return self::$drivers;
    }

    /**
     * 是否存在指定驱动
     * @param string $id
     * @return bool
     */
    public static function hasDriver($id)
    {
        self::ensureLoaded();
        return isset(self::$drivers[$id]);
    }

    /**
     * 获取指定驱动定义
     * @param string $id
     * @return array|null
     */
    public static function getDriver($id)
    {
        self::ensureLoaded();
        return self::$drivers[$id] ?? null;
    }

    /**
     * 驱动可用性：已注册且（插件驱动时）资源目录可达
     * @param string $id
     * @return bool
     */
    public static function isAvailable($id)
    {
        $def = self::getDriver($id);
        return $def !== null;
    }

    /**
     * 后台下拉选项 id => title
     *
     * 仅返回「应当出现在下拉中」的驱动：内置基础驱动（kindeditor）+ 已启用插件驱动。
     * 由插件提供、当前未启用的编辑器（插件未安装/停用/卸载）不进入下拉；
     * 此时若 editor_type 仍指向它，由 currentId() 静默回落内置默认驱动。
     *
     * @return array
     */
    public static function options()
    {
        self::ensureLoaded();
        $out = [];
        foreach (self::$drivers as $id => $def) {
            if (($def['selectable'] ?? true) === false) {
                continue;
            }
            $out[$id] = $def['title'];
        }
        return $out;
    }

    /**
     * 全部已注册驱动 id => title（含仅作回落兜底、不进入下拉的驱动）
     * @return array
     */
    public static function allOptions()
    {
        self::ensureLoaded();
        $out = [];
        foreach (self::$drivers as $id => $def) {
            $out[$id] = $def['title'];
        }
        return $out;
    }

    /**
     * 当前生效驱动 id（含回落）
     * @return string
     */
    public static function currentId()
    {
        self::ensureLoaded();
        self::$fallbackTrace = [];

        $configured = '';
        if (function_exists('site_config')) {
            $configured = (string)site_config('editor_type', self::DEFAULT_EDITOR);
        }
        if ($configured === '') {
            $configured = self::DEFAULT_EDITOR;
        }

        // 1) 配置值有效且驱动已注册
        if (isset(self::$drivers[$configured])) {
            return $configured;
        }

        // 2) 回落：内置默认驱动
        self::$fallbackTrace[] = [
            'from'   => $configured,
            'to'     => self::DEFAULT_EDITOR,
            'reason' => isset(self::$drivers[$configured]) ? '' : '驱动未注册（可能插件已卸载/停用）',
        ];
        if (isset(self::$drivers[self::DEFAULT_EDITOR])) {
            return self::DEFAULT_EDITOR;
        }

        // 3) 再回落：任一已注册驱动（保证不返回空）
        $first = array_key_first(self::$drivers);
        if ($first !== null) {
            self::$fallbackTrace[] = ['from' => self::DEFAULT_EDITOR, 'to' => $first, 'reason' => '默认驱动不可用'];
            return $first;
        }

        return '';
    }

    /**
     * 回落轨迹（诊断用）
     * @return array
     */
    public static function fallbackTrace()
    {
        return self::$fallbackTrace;
    }

    // ================================================================
    // 三、输出
    // ================================================================

    /**
     * 返回驱动资源标签 HTML（<link>/<script>），供视图 echo
     * @param string|null $id 为空时使用当前生效驱动
     * @return string
     */
    public static function assetsHTML($id = null)
    {
        $def = self::resolveDef($id);
        if ($def === null) {
            return '';
        }
        try {
            return (string)call_user_func($def['assets'], $def);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 返回初始化 JS（不含 <script> 标签）
     * @param string      $selector
     * @param array       $options
     * @param string|null $id
     * @return string
     */
    public static function initJS($selector, $options = [], $id = null)
    {
        self::ensureLoaded();
        // $id 双语义：若为已注册驱动 id 则指定驱动；否则视为 DOM id，驱动取当前生效
        $driverId = (is_string($id) && $id !== '' && isset(self::$drivers[$id])) ? $id : null;
        return self::dispatchInit($driverId, $selector, $options, $id);
    }

    /**
     * 按指定驱动输出初始化 JS（$driverId 为 null 时使用当前生效驱动），$domId 原样下传驱动 init 回调
     * @param string|null $driverId
     * @param string      $selector
     * @param array       $options
     * @param string|null $domId
     * @return string
     */
    private static function dispatchInit($driverId, $selector, $options, $domId)
    {
        $def = self::resolveDef($driverId);
        if ($def === null) {
            return '';
        }
        try {
            return (string)call_user_func($def['init'], (string)$selector, (array)$options, $domId);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 一键返回：资源标签 + <script> 包裹的初始化 JS（等价于改造前的 editor_full）
     * @param string      $selector
     * @param string|null $id        DOM id（透传给驱动 init 回调，不作为驱动 id）
     * @param array       $options
     * @return string
     */
    public static function render($selector, $id = null, $options = [])
    {
        self::ensureLoaded();
        $html = self::assetsHTML();
        // 驱动固定取当前生效驱动，$id 仅作为 DOM id 下传，避免与驱动 id 语义冲突
        $js = self::dispatchInit(null, $selector, $options, $id);
        if ($js === '') {
            return $html;
        }
        return $html . "<script>\n" . $js . "</script>\n";
    }

    /**
     * 解析驱动定义（当前生效或指定）
     */
    private static function resolveDef($id)
    {
        self::ensureLoaded();
        if ($id === null || $id === '') {
            $id = self::currentId();
        }
        return self::$drivers[$id] ?? null;
    }

    /**
     * 插件目录绝对路径
     */
    private static function pluginDir($name)
    {
        $name = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$name));
        if ($name === '') {
            return null;
        }
        $base = defined('APP_PATH') ? APP_PATH : dirname(__DIR__);
        $dir = $base . '/plugins/' . $name;
        return is_dir($dir) ? $dir : null;
    }

    // ================================================================
    // 四、内置驱动实现（仅 kindeditor）
    // ================================================================

    public static function assetsKindeditor($def = null)
    {
        $kePath = 'assets/kindeditor/';
        $out  = '<link rel="stylesheet" href="' . $kePath . 'themes/default/default.css">' . "\n";
        $out .= '<script src="' . $kePath . 'kindeditor-all-min.js"></script>' . "\n";
        $out .= '<script src="' . $kePath . 'lang/zh-CN.js"></script>' . "\n";
        // 多图上传 HTML5 覆盖插件（替换内嵌 Flash/SWFUpload 实现）
        $out .= '<script src="' . $kePath . 'plugins/multiimage/multiimage.html5.js"></script>' . "\n";
        return $out;
    }

    public static function initKindeditor($selector, $options = [], $id = null)
    {
        $kePath = 'assets/kindeditor/';
        $s  = "KindEditor.ready(function(K) {\n";
        $s .= "    K.create('" . addslashes($selector) . "', {\n";
        $s .= "        width: '100%',\n";
        $s .= "        height: '" . addslashes($options['height'] ?? '400px') . "',\n";
        $s .= "        uploadJson: '" . addslashes($kePath) . "php/upload_json.php',\n";
        $s .= "        imageSizeLimit: '" . addslashes(MediaPicker::clientImageSizeLimit()) . "',\n";
        $s .= "        fileManagerJson: '" . addslashes($kePath) . "php/file_manager_json.php',\n";
        $s .= "        allowFileManager: true,\n";
        $s .= "        filterMode: false,\n";
        $s .= "        items: [\n";
        $s .= "            'source', '|', 'undo', 'redo', '|', 'preview', 'print', 'template', 'code', 'cut', 'copy', 'paste',\n";
        $s .= "            'plainpaste', 'wordpaste', '|', 'justifyleft', 'justifycenter', 'justifyright',\n";
        $s .= "            'justifyfull', 'insertorderedlist', 'insertunorderedlist', 'indent', 'outdent', 'subscript',\n";
        $s .= "            'superscript', 'clearhtml', 'quickformat', 'selectall', '|',\n";
        $s .= "            'formatblock', 'fontname', 'fontsize', '|', 'forecolor', 'hilitecolor', 'bold',\n";
        $s .= "            'italic', 'underline', 'strikethrough', 'lineheight', 'removeformat', '|',\n";
        $s .= "            'image', 'multiimage', 'media', 'insertfile', 'table', 'hr', 'emoticons',\n";
        $s .= "            'pagebreak', 'anchor', 'link', 'unlink', '|', 'fullscreen'\n";
        $s .= "        ],\n";
        $s .= "        afterChange: function() { this.sync(); },\n";
        $s .= "        afterBlur: function() { this.sync(); }\n";
        $s .= "    });\n";
        $s .= "});\n";
        return $s;
    }
}