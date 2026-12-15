<?php
/**
 * ThemeManager - QBCMS 主题分发（应用中心 · 主题安装 / 卸载）
 *
 * 职责：
 *   1. 扫描 template/ 下的主题目录，读出 theme.json 元数据与启用状态
 *   2. 主题 ZIP 安装前校验：单根目录、theme.json 必填字段与 name 一致、禁止 .php 等可执行文件、
 *      Zip Slip 路径过滤，并按 theme.sign 验签（主题包签名通道）
 *   3. 安装：解压至 template/{name}，安装成功**不自动启用**（启用入口仍在「系统设置 → 主题」）
 *   4. 卸载：仅允许卸载带 theme.json 的主题，当前启用主题与内置 default 主题受保护
 *   5. 主题白名单：复用 data/plugin_hashes.json 的 themes 段，不影响既有插件条目
 *
 * 说明：本类不新建数据表，不写任何数据库结构；安装记录即 template/ 下的主题目录本身。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\Crypto;
use qbcms\Core\PluginManager;

class ThemeManager
{
    /** 站点可写白名单文件（与插件共用，新增 themes 段） */
    const WHITELIST_FILE = '/data/plugin_hashes.json';

    /** 白名单中主题段的键名 */
    const WHITELIST_KEY = 'themes';

    /** 内置主题（不可通过应用中心卸载） */
    const BUILTIN_THEMES = ['default'];

    /** 主题包内禁止出现的可执行/覆盖型文件扩展名 */
    const FORBIDDEN_EXTS = ['php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar', 'pht'];

    /** 主题包内禁止出现的文件名（服务器配置覆盖） */
    const FORBIDDEN_FILES = ['.htaccess', '.user.ini', 'web.config'];

    /** @var string 站点根目录 */
    private $root;

    /** @var string 主题目录 */
    private $templateDir;

    /** @var string 安装临时目录 */
    private $workDir;

    public function __construct()
    {
        $this->root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 2);
        $this->templateDir = defined('TEMPLATE_PATH')
            ? TEMPLATE_PATH
            : $this->root . DIRECTORY_SEPARATOR . 'template';
        $cache = (defined('CACHE_PATH') && CACHE_PATH !== '') ? CACHE_PATH : $this->root . DIRECTORY_SEPARATOR . 'cache';
        $this->workDir = rtrim($cache, '/\\') . DIRECTORY_SEPARATOR . 'theme_install';
    }

    /* ================================================================
     * 一、主题列表
     * ================================================================ */

    /**
     * 扫描全部主题
     *
     * 返回结构（按目录名排序）：
     *   name/title/version/parent/has_manifest/installed/current/builtin/screenshot/supports
     *
     * @return array
     */
    public function getThemes()
    {
        $out = [];
        if (!is_dir($this->templateDir)) {
            return $out;
        }
        $current = (string)site_config('template', 'default');
        $items = @scandir($this->templateDir);
        if ($items === false) {
            return $out;
        }
        foreach ($items as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $dir = $this->templateDir . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($dir) || !preg_match('/^[A-Za-z0-9_-]+$/', $entry)) {
                continue;
            }
            $meta = $this->readThemeMeta($dir);
            $out[] = [
                'name'         => $entry,
                'title'        => $meta !== null && !empty($meta['title']) ? (string)$meta['title'] : $entry,
                'version'      => $meta !== null && !empty($meta['version']) ? (string)$meta['version'] : '',
                'author'       => $meta !== null && !empty($meta['author']) ? (string)$meta['author'] : '',
                'parent'       => $meta !== null && !empty($meta['parent']) ? (string)$meta['parent'] : '',
                'has_manifest' => $meta !== null,
                'installed'    => true,
                'current'      => ($entry === $current),
                'builtin'      => in_array($entry, self::BUILTIN_THEMES, true),
                'screenshot'   => $meta !== null ? $this->screenshotRel($entry, $meta) : '',
                'supports'     => $meta !== null && !empty($meta['supports']) && is_array($meta['supports'])
                    ? $meta['supports'] : [],
            ];
        }
        usort($out, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });
        return $out;
    }

    /**
     * 读取主题目录下的 theme.json（无清单或解析失败返回 null）
     *
     * @param string $dir 主题目录绝对路径
     * @return array|null
     */
    private function readThemeMeta($dir)
    {
        $file = $dir . DIRECTORY_SEPARATOR . 'theme.json';
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string)@file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /**
     * 预览图相对路径（相对站点根，供视图拼 URL）
     */
    private function screenshotRel($name, array $meta)
    {
        $shot = isset($meta['screenshot']) ? trim((string)$meta['screenshot']) : '';
        if ($shot === '' || strpos($shot, '..') !== false || preg_match('#^[A-Za-z]:#', $shot)) {
            return '';
        }
        $file = $this->templateDir . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . str_replace('\\', '/', $shot);
        if (!is_file($file)) {
            return '';
        }
        return 'template/' . $name . '/' . str_replace('\\', '/', $shot);
    }

    /* ================================================================
     * 二、主题白名单（复用 data/plugin_hashes.json 的 themes 段）
     * ================================================================ */

    /**
     * 站点白名单文件绝对路径
     * @return string
     */
    public static function whitelistPath()
    {
        return (defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 2)) . self::WHITELIST_FILE;
    }

    /**
     * 读取站点白名单原始结构（保持插件条目原样）
     * @return array
     */
    private static function readWhitelistFile()
    {
        $path = self::whitelistPath();
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode((string)@file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    /**
     * 写入站点白名单（整文件保持原有键值，仅增删 themes 段）
     * @param array $data
     * @return bool
     */
    private static function writeWhitelistFile(array $data)
    {
        $path = self::whitelistPath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return false;
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return @file_put_contents($path, $json . "\n") !== false;
    }

    /**
     * 主题白名单（name => zip sha256）
     * @return array
     */
    public static function getWhitelist()
    {
        $all = self::readWhitelistFile();
        if (!isset($all[self::WHITELIST_KEY]) || !is_array($all[self::WHITELIST_KEY])) {
            return [];
        }
        $out = [];
        foreach ($all[self::WHITELIST_KEY] as $name => $hash) {
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string)$name) && is_string($hash)) {
                $out[(string)$name] = strtolower(trim($hash));
            }
        }
        return $out;
    }

    /**
     * 登记主题 ZIP 哈希到白名单 themes 段（官方发布流程/在线通道使用）
     *
     * @param string $themeName 主题目录名
     * @param string $zipPath   主题 ZIP 绝对路径
     * @return array ['success'=>bool,'message'=>string]
     */
    public static function addToWhitelist($themeName, $zipPath)
    {
        $themeName = (string)$themeName;
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $themeName)) {
            return ['success' => false, 'message' => '主题名不合法'];
        }
        if (!is_file($zipPath)) {
            return ['success' => false, 'message' => 'ZIP 文件不存在'];
        }
        $all = self::readWhitelistFile();
        if (!isset($all[self::WHITELIST_KEY]) || !is_array($all[self::WHITELIST_KEY])) {
            $all[self::WHITELIST_KEY] = [];
        }
        $all[self::WHITELIST_KEY][$themeName] = Crypto::hashFile($zipPath);
        if (!self::writeWhitelistFile($all)) {
            return ['success' => false, 'message' => '白名单写入失败'];
        }
        return ['success' => true, 'message' => "已登记主题 {$themeName} 到白名单 themes 段"];
    }

    /**
     * 从白名单 themes 段移除主题
     *
     * @param string $themeName
     * @return array ['success'=>bool,'message'=>string]
     */
    public static function removeFromWhitelist($themeName)
    {
        $themeName = (string)$themeName;
        $all = self::readWhitelistFile();
        if (!isset($all[self::WHITELIST_KEY][$themeName])) {
            return ['success' => false, 'message' => "白名单 themes 段中不存在 {$themeName}"];
        }
        unset($all[self::WHITELIST_KEY][$themeName]);
        // 主题条目清空后移除 themes 段，避免白名单文件残留空对象
        if (empty($all[self::WHITELIST_KEY])) {
            unset($all[self::WHITELIST_KEY]);
        }
        if (!self::writeWhitelistFile($all)) {
            return ['success' => false, 'message' => '白名单写入失败'];
        }
        return ['success' => true, 'message' => "已从白名单 themes 段移除 {$themeName}"];
    }

    /* ================================================================
     * 三、ZIP 包校验
     * ================================================================ */

    /**
     * 校验主题 ZIP 包（不落盘）
     *
     * 校验项：ZipArchive 可用 → 单根目录 → theme.json 必填字段 → 根目录与 name 一致 →
     *         路径穿越过滤 → 禁止 .php 等可执行文件 → 主题签名 → 白名单/开发者模式放行
     *
     * @param string $zipPath
     * @return array {
     *   success:bool, message:string, rootDir:string, meta:array, zipHash:string,
     *   files:array, inWhitelist:bool, signatureState:string
     * }
     */
    public function inspectZip($zipPath)
    {
        $fail = function ($msg) {
            return [
                'success'        => false,
                'message'        => $msg,
                'rootDir'        => '',
                'meta'           => [],
                'zipHash'        => '',
                'files'          => [],
                'inWhitelist'    => false,
                'signatureState' => 'none',
            ];
        };

        if (!class_exists('\\ZipArchive')) {
            return $fail('服务器未安装 ZipArchive 扩展，无法解压');
        }
        if (!is_file($zipPath)) {
            return $fail('ZIP 文件不存在');
        }

        $zip = new \ZipArchive();
        $openResult = $zip->open($zipPath);
        if ($openResult !== true) {
            return $fail("ZIP 文件打开失败 (code: {$openResult})");
        }

        // 单根目录
        $firstItem = $zip->getNameIndex(0);
        if ($firstItem === false || strpos((string)$firstItem, '/') === false) {
            $zip->close();
            return $fail('ZIP 包格式不正确：缺少根目录文件夹');
        }
        $rootDir = explode('/', (string)$firstItem)[0];
        if ($rootDir === '' || $rootDir[0] === '.' || !preg_match('/^[A-Za-z0-9_-]+$/', $rootDir)) {
            $zip->close();
            return $fail('ZIP 包根目录名称无效（仅允许字母、数字、下划线、连字符）');
        }

        // theme.json
        $jsonIndex = $zip->locateName($rootDir . '/theme.json');
        if ($jsonIndex === false) {
            $zip->close();
            return $fail('主题包缺少 theme.json');
        }
        $themeJson = (string)$zip->getFromIndex($jsonIndex);
        $meta = json_decode($themeJson, true);
        if (!is_array($meta)) {
            $zip->close();
            return $fail('theme.json 解析失败');
        }
        foreach (['name', 'title', 'version'] as $field) {
            if (!isset($meta[$field]) || trim((string)$meta[$field]) === '') {
                $zip->close();
                return $fail("theme.json 缺少必填字段 {$field}");
            }
        }
        if ((string)$meta['name'] !== $rootDir) {
            $zip->close();
            return $fail("ZIP 根目录名 {$rootDir} 与 theme.json 的 name 不一致");
        }
        if (!preg_match('/^\d+\.\d+\.\d+$/', (string)$meta['version'])) {
            $zip->close();
            return $fail('theme.json 的 version 必须是语义化版本号（如 1.0.0）');
        }
        if (isset($meta['parent']) && (string)$meta['parent'] !== ''
            && !preg_match('/^[A-Za-z0-9_-]+$/', (string)$meta['parent'])) {
            $zip->close();
            return $fail('theme.json 的 parent 不是合法的主题名');
        }

        // 条目校验 + 文件指纹
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            // 路径穿越
            if (strpos($name, '\\') !== false || strpos($name, '..') !== false
                || preg_match('#(^|/)\.\.(/|$)#', $name) || preg_match('#^[A-Za-z]:#', $name)) {
                $zip->close();
                return $fail("ZIP 包含非法路径条目：{$name}");
            }
            if (substr($name, -1) === '/') {
                continue; // 目录条目
            }
            $rel = substr($name, strlen($rootDir) + 1);
            if ($rel === '' || $rel === false) {
                $zip->close();
                return $fail("ZIP 条目不在主题根目录内：{$name}");
            }
            $base = strtolower(basename($rel));
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (in_array($ext, self::FORBIDDEN_EXTS, true)) {
                $zip->close();
                return $fail("主题包禁止包含可执行文件：{$rel}（主题只能包含 .html/.css/.js/图片/字体等静态资源）");
            }
            if (in_array($base, self::FORBIDDEN_FILES, true)) {
                $zip->close();
                return $fail("主题包禁止包含配置文件：{$rel}");
            }
            if ($rel === 'theme.sign') {
                continue; // 签名文件本身不参与文件清单
            }
            $files[$rel] = hash('sha256', (string)$zip->getFromIndex($i));
        }

        // 签名
        $zipHash = Crypto::hashFile($zipPath);
        $signatureState = 'none';
        $signIndex = $zip->locateName($rootDir . '/theme.sign');
        if ($signIndex !== false) {
            $pubKeyPath = PluginManager::publicKeyPath();
            if (!is_file($pubKeyPath)) {
                $signatureState = 'unconfigured';
            } else {
                $ok = Crypto::verifyThemePackage(
                    $themeJson,
                    $files,
                    (string)$zip->getFromIndex($signIndex),
                    (string)file_get_contents($pubKeyPath)
                );
                $signatureState = $ok ? 'valid' : 'invalid';
            }
        }
        $zip->close();

        if ($signatureState === 'invalid') {
            return $fail('主题签名验证失败，可能已被篡改，禁止安装');
        }

        $whitelist = self::getWhitelist();
        $inWhitelist = isset($whitelist[$rootDir]) && hash_equals((string)$whitelist[$rootDir], (string)$zipHash);

        $devMode = PluginManager::isDeveloperMode();

        if ($signatureState === 'unconfigured' && !$devMode) {
            return $fail('签名环境未配置（缺少公钥文件），禁止通过 ZIP 安装主题');
        }
        if (!$inWhitelist && $signatureState !== 'valid' && !$devMode) {
            return $fail('主题未通过安全校验（不在白名单 themes 段且缺少有效签名），禁止安装；如为本地开发主题，请开启开发者模式后重试');
        }

        return [
            'success'        => true,
            'message'        => 'OK',
            'rootDir'        => $rootDir,
            'meta'           => $meta,
            'zipHash'        => $zipHash,
            'files'          => $files,
            'inWhitelist'    => $inWhitelist,
            'signatureState' => $signatureState,
        ];
    }

    /* ================================================================
     * 四、安装 / 卸载
     * ================================================================ */

    /**
     * 从 ZIP 安装主题（安装后不自动启用）
     *
     * @param string $zipPath
     * @return array ['success'=>bool,'message'=>string]
     */
    public function installFromZip($zipPath, $allowUpgrade = false)
    {
        $check = $this->inspectZip($zipPath);
        if (!$check['success']) {
            return ['success' => false, 'message' => $check['message']];
        }

        $name = (string)$check['meta']['name'];
        $target = $this->templateDir . DIRECTORY_SEPARATOR . $name;
        $backup = '';
        if (is_dir($target)) {
            if (!$allowUpgrade) {
                return ['success' => false, 'message' => "主题 {$name} 已存在，请先卸载旧版本"];
            }
            // 升级：先把旧目录移到备份目录，失败可原样还原
            $backup = $this->backupThemeDir($name);
            if ($backup === '') {
                return ['success' => false, 'message' => '旧主题备份失败，已中止升级'];
            }
        }

        if (!is_dir($this->workDir) && !@mkdir($this->workDir, 0775, true)) {
            return ['success' => false, 'message' => '安装临时目录创建失败'];
        }
        $tmpDir = $this->workDir . DIRECTORY_SEPARATOR . $name . '_' . substr(md5(uniqid('', true)), 0, 8);
        if (!@mkdir($tmpDir, 0775, true)) {
            return ['success' => false, 'message' => '安装临时目录创建失败'];
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true || !$zip->extractTo($tmpDir)) {
            if ($zip instanceof \ZipArchive) {
                $zip->close();
            }
            $this->removeDirectory($tmpDir);
            return ['success' => false, 'message' => '主题解压失败'];
        }
        $zip->close();

        $sourceDir = $tmpDir . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($sourceDir)) {
            $this->removeDirectory($tmpDir);
            return ['success' => false, 'message' => '解压后未找到主题根目录'];
        }

        if (!is_dir($this->templateDir) && !@mkdir($this->templateDir, 0775, true)) {
            $this->removeDirectory($tmpDir);
            return ['success' => false, 'message' => '主题目录创建失败'];
        }

        $moved = @rename($sourceDir, $target);
        if (!$moved) {
            // 跨盘或权限场景回退为递归复制
            $moved = $this->copyDirectory($sourceDir, $target);
        }
        $this->removeDirectory($tmpDir);

        if (!$moved) {
            if ($backup !== '') {
                @rename($backup, $target) || $this->copyDirectory($backup, $target);
            }
            return ['success' => false, 'message' => '主题文件落盘失败' . ($backup !== '' ? '，已还原旧版本' : '')];
        }

        return [
            'success' => true,
            'message' => "主题 {$name} v{$check['meta']['version']} " . ($allowUpgrade ? '升级成功' : '安装成功（未自动启用）')
                . '，启用请到「系统设置 → 主题」或应用中心主题列表点「启用」',
        ];
    }

    /**
     * 从 ZIP 升级主题（备份后覆盖，失败还原）
     *
     * @param string $zipPath
     * @return array ['success'=>bool,'message'=>string]
     */
    public function upgradeFromZip($zipPath)
    {
        return $this->installFromZip($zipPath, true);
    }

    /**
     * 把主题目录移入 data/backup/themes（返回备份路径，失败返回空串）
     */
    private function backupThemeDir($name)
    {
        $dir = $this->templateDir . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($dir)) {
            return '';
        }
        $backupRoot = $this->root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'backup'
            . DIRECTORY_SEPARATOR . 'themes';
        if (!is_dir($backupRoot) && !@mkdir($backupRoot, 0775, true)) {
            return '';
        }
        $backup = $backupRoot . DIRECTORY_SEPARATOR . $name . '_upgrade_' . date('YmdHis');
        if (@rename($dir, $backup)) {
            return $backup;
        }
        if ($this->copyDirectory($dir, $backup)) {
            $this->removeDirectory($dir);
            return $backup;
        }
        return '';
    }

    /* ================================================================
     * 五、主题配置项（theme.json settings）
     * ================================================================ */

    /**
     * 读取指定主题的 theme.json（无清单返回 null）
     */
    public function getThemeMeta($name)
    {
        $name = (string)$name;
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            return null;
        }
        return $this->readThemeMeta($this->templateDir . DIRECTORY_SEPARATOR . $name);
    }

    /**
     * 主题配置项 schema（theme.json 的 settings 数组，逐项规范化）
     *
     * 每项支持：key/label/type(text|textarea|select|checkbox|color|number)/default/options/description
     */
    public function getSettingsSchema($name)
    {
        $meta = $this->getThemeMeta($name);
        if ($meta === null || empty($meta['settings']) || !is_array($meta['settings'])) {
            return [];
        }
        $out = [];
        foreach ($meta['settings'] as $item) {
            if (!is_array($item) || empty($item['key'])) {
                continue;
            }
            $key = (string)$item['key'];
            if (!preg_match('/^[a-z][a-z0-9_]{0,47}$/', $key)) {
                continue;
            }
            $type = isset($item['type']) ? strtolower((string)$item['type']) : 'text';
            if (!in_array($type, ['text', 'textarea', 'select', 'checkbox', 'color', 'number'], true)) {
                $type = 'text';
            }
            $options = [];
            if ($type === 'select' && !empty($item['options']) && is_array($item['options'])) {
                foreach ($item['options'] as $ok => $ov) {
                    $options[(string)$ok] = (string)$ov;
                }
            }
            $out[] = [
                'key'         => $key,
                'label'       => isset($item['label']) ? (string)$item['label'] : $key,
                'type'        => $type,
                'default'     => isset($item['default']) ? $item['default'] : '',
                'options'     => $options,
                'description' => isset($item['description']) ? (string)$item['description'] : '',
            ];
        }
        return $out;
    }

    /**
     * 主题配置值（默认值 ⊕ 站点已保存值）
     *
     * 存储位置：settings 表 theme_settings_{name}，值为 JSON；不改数据库结构。
     */
    public function getSettingsValues($name)
    {
        $values = [];
        foreach ($this->getSettingsSchema($name) as $field) {
            $values[$field['key']] = $field['default'];
        }
        $stored = $this->readStoredSettings($name);
        foreach ($stored as $k => $v) {
            if (array_key_exists($k, $values)) {
                $values[$k] = $v;
            }
        }
        return $values;
    }

    /**
     * 保存主题配置值（仅接受 schema 中声明的键）
     *
     * @param string $name
     * @param array  $input
     * @return array ['success'=>bool,'message'=>string]
     */
    public function saveSettings($name, array $input)
    {
        $schema = $this->getSettingsSchema($name);
        if ($schema === []) {
            return ['success' => false, 'message' => '该主题没有可配置项'];
        }
        $values = [];
        foreach ($schema as $field) {
            $key = $field['key'];
            if ($field['type'] === 'checkbox') {
                $values[$key] = !empty($input[$key]) ? 1 : 0;
            } else {
                $values[$key] = isset($input[$key]) ? (string)$input[$key] : (string)$field['default'];
            }
        }
        try {
            $settings = new \model\SettingsModel();
            $settings->set($this->settingsKey($name), json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => '保存失败：' . $e->getMessage()];
        }
        return ['success' => true, 'message' => "主题 {$name} 的配置已保存"];
    }

    /**
     * 读取站点已保存的主题配置（JSON）
     */
    private function readStoredSettings($name)
    {
        try {
            $settings = new \model\SettingsModel();
            $raw = (string)$settings->get($this->settingsKey($name), '');
        } catch (\Throwable $e) {
            return [];
        }
        if ($raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private function settingsKey($name)
    {
        return 'theme_settings_' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$name);
    }

    /**
     * 当前启用主题的配置值（供前台注入）
     */
    public static function currentSettings()
    {
        $name = (string)site_config('template', 'default');
        $mgr = new self();
        return $mgr->getSettingsValues($name);
    }

    /**
     * 卸载主题
     *
     * 保护：当前启用主题、内置 default、非应用中心安装（无 theme.json）的主题不可卸载。
     * 目录不直接删除，而是移入 data/backup/themes/{name}_{时间}，便于回滚。
     *
     * @param string $name 主题目录名
     * @return array ['success'=>bool,'message'=>string,'backup'=>string]
     */
    public function uninstall($name)
    {
        $name = (string)$name;
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            return ['success' => false, 'message' => '主题名不合法', 'backup' => ''];
        }
        if (in_array($name, self::BUILTIN_THEMES, true)) {
            return ['success' => false, 'message' => '内置主题不可卸载', 'backup' => ''];
        }
        $current = (string)site_config('template', 'default');
        if ($name === $current) {
            return ['success' => false, 'message' => '当前启用的主题不可卸载，请先在「系统设置 → 主题」切换到其他主题', 'backup' => ''];
        }

        $dir = $this->templateDir . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($dir)) {
            return ['success' => false, 'message' => "主题 {$name} 不存在", 'backup' => ''];
        }
        if (!is_file($dir . DIRECTORY_SEPARATOR . 'theme.json')) {
            return ['success' => false, 'message' => "主题 {$name} 无 theme.json，非应用中心安装，请手动处理", 'backup' => ''];
        }

        $backupDir = $this->root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'backup'
            . DIRECTORY_SEPARATOR . 'themes';
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0775, true)) {
            return ['success' => false, 'message' => '备份目录创建失败', 'backup' => ''];
        }
        $backup = $backupDir . DIRECTORY_SEPARATOR . $name . '_' . date('YmdHis');

        $moved = @rename($dir, $backup);
        if (!$moved) {
            $moved = $this->copyDirectory($dir, $backup);
            if ($moved) {
                $this->removeDirectory($dir);
            }
        }
        if (!$moved) {
            return ['success' => false, 'message' => '主题目录移出失败（可能被占用或权限不足）', 'backup' => ''];
        }

        return ['success' => true, 'message' => "主题 {$name} 已卸载，目录已备份到 data/backup/themes/", 'backup' => $backup];
    }

    /* ================================================================
     * 五、目录工具
     * ================================================================ */

    /**
     * 递归复制目录
     */
    private function copyDirectory($src, $dst)
    {
        if (!is_dir($src)) {
            return false;
        }
        if (!is_dir($dst) && !@mkdir($dst, 0775, true)) {
            return false;
        }
        $items = @scandir($src);
        if ($items === false) {
            return false;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $s = $src . DIRECTORY_SEPARATOR . $item;
            $d = $dst . DIRECTORY_SEPARATOR . $item;
            if (is_dir($s)) {
                if (!$this->copyDirectory($s, $d)) {
                    return false;
                }
            } elseif (!@copy($s, $d)) {
                return false;
            }
        }
        return true;
    }

    /**
     * 递归删除目录
     */
    private function removeDirectory($dir)
    {
        if (!is_dir($dir)) {
            return true;
        }
        $items = @scandir($dir);
        if ($items === false) {
            return false;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        return @rmdir($dir);
    }
}