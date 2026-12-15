<?php
/**
 * PluginManager - QBCMS 插件管理器 (v1.2.0)
 *
 * 职责：
 * 1. 扫描 app/plugins/ 目录，读取各插件的 plugin.json 元数据
 * 2. 安装（执行 SQL + 注册钩子）
 * 3. 启用 / 停用（控制钩子注册/注销）
 * 4. 卸载（执行 uninstall.sql + 清数据）
 * 5. 依赖检测、版本兼容性检查
 * 6. 插件 ZIP 包安装（上传 → 解压 → 安装）
 *
 * 插件目录结构（app/plugins/{name}/）：
 *   plugin.json          → 元数据
 *   Plugin.php           → 主类（install/uninstall/enable/disable 钩子）
 *   install.sql          → 建表+初始数据（双库兼容）
 *   uninstall.sql        → 删表+清配置
 *   controllers/         → 后台控制器
 *   models/              → 数据模型
 *   views/               → 后台视图
 *   templates/           → 前台模板片段
 *   assets/              → CSS/JS/图片
 *   hooks.php            → 钩子注册文件（可选）
 */
namespace qbcms\Core;

use qbcms\Core\Database;
use qbcms\Core\Hook;
use model\AdminRoleModel;

class PluginManager
{
    /** @var string 插件根目录 */
    private $pluginDir;

    /** @var string 插件表名 */
    private $table;

    /** @var Database */
    private $db;

    /** @var Hook */
    private $hook;

    /** @var array 已缓存的插件元数据 [name => data] */
    private $pluginsCache = null;

    /** @var array 已启用的插件实例 [name => Plugin实例] */
    private $instances = [];

    /** @var bool 是否已确保插件表存在（避免每次请求重复建表） */
    private static $tableEnsured = false;

    /** @var array 插件模板标签类实例缓存 [类名 => 实例]，避免同一请求内重复 new */
    private static $pluginTagInstances = [];

    // ============================================================
    // 分发签名通道常量（阶段0）
    // ============================================================

    /** 官方公钥路径（相对 ROOT_PATH），随系统分发 */
    const PUBLIC_KEY_FILE = '/app/Core/Keys/plugin_public.pem';

    /** 哈希白名单文件路径（相对 ROOT_PATH），官方发布包预置 */
    const WHITELIST_FILE = '/data/plugin_hashes.json';

    /**
     * 内置官方白名单基线（相对 ROOT_PATH），随代码分发
     *
     * 因为 data/ 属发布包排除目录，升级包无法携带 data/plugin_hashes.json，
     * 故官方插件包的哈希必须随代码分发，才能保证任何站点升级后官方插件 ZIP 可安装。
     * 运行时白名单 = 内置基线 ⊕ 站点白名单文件（后者覆盖前者）。
     */
    const BASELINE_WHITELIST_FILE = '/app/Core/Keys/plugin_hashes.json';

    /** 开发者模式标记文件（相对 ROOT_PATH），用于安装前/CLI 兜底 */
    const DEV_MODE_LOCK = '/data/plugin_dev_mode.lock';

    /** 开发者模式在 settings 表中的键名 */
    const DEV_MODE_SETTING = 'plugin_dev_mode';

    /**
     * 构造函数
     */
    public function __construct()
    {
        $this->pluginDir = APP_PATH . '/plugins';
        $this->db = Database::getInstance();
        $this->table = $this->db->table('plugins');
        $this->hook = Hook::getInstance();
        // 已安装站点不重跑安装程序，插件表在运行时自动保证存在
        $this->ensureTable();
    }

    /**
     * 确保插件系统表存在（SQLite/MySQL 双语法）
     * 基于 DB_TYPE 自动选择建表语句
     * @return void
     */
    private function ensureTable()
    {
        if (self::$tableEnsured) {
            return;
        }
        self::$tableEnsured = true;

        $dbType = defined('DB_TYPE') ? DB_TYPE : 'sqlite';
        if ($dbType === 'mysql') {
            $sql = "CREATE TABLE IF NOT EXISTS {$this->table} (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(64) NOT NULL,
                version VARCHAR(20) NOT NULL DEFAULT '1.0.0',
                enabled TINYINT NOT NULL DEFAULT 0,
                installed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                config TEXT,
                UNIQUE KEY name (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        } else {
            $sql = "CREATE TABLE IF NOT EXISTS {$this->table} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name VARCHAR(64) NOT NULL,
                version VARCHAR(20) NOT NULL DEFAULT '1.0.0',
                enabled INTEGER NOT NULL DEFAULT 0,
                installed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                config TEXT,
                UNIQUE(name)
            )";
        }

        try {
            $this->db->exec($sql);
        } catch (\Exception $e) {
            error_log('[QBCMS Plugin] ensureTable failed: ' . $e->getMessage());
        }
    }

    // ============================================================
    // 一、扫描与读取
    // ============================================================

    /**
     * 扫描插件目录，返回所有可用插件的元数据
     * @return array [name => metaData]
     */
    public function scan()
    {
        if ($this->pluginsCache !== null) {
            return $this->pluginsCache;
        }

        $plugins = [];
        if (!is_dir($this->pluginDir)) {
            return $plugins;
        }

        $dirs = glob($this->pluginDir . '/*', GLOB_ONLYDIR);
        if ($dirs === false) {
            return $plugins;
        }

        foreach ($dirs as $dir) {
            $name = basename($dir);
            // 跳过系统目录和隐藏目录
            if ($name === '' || $name[0] === '.' || $name === 'PluginManager.php') {
                continue;
            }

            $jsonFile = $dir . '/plugin.json';
            if (!is_file($jsonFile)) {
                continue;
            }

            $meta = $this->readMeta($jsonFile);
            if ($meta === null) {
                continue;
            }

            // 目录名与 plugin.json 的 name 必须一致
            if (($meta['name'] ?? '') !== $name) {
                continue;
            }

            $plugins[$name] = $meta;
        }

        $this->pluginsCache = $plugins;
        return $plugins;
    }

    /**
     * 读取单个插件的 plugin.json
     *
     * C1：元数据校验统一收敛到 Manifest（plugin.json 规范的唯一定义源），
     * 读取前必须通过 Manifest::validate() 才返回，避免绕过校验读取元数据；
     * 采用「宽进严出」——合法插件（含既有三个内置插件）行为不变，非法元数据一律拒绝。
     */
    private function readMeta($jsonFile)
    {
        $content = @file_get_contents($jsonFile);
        if ($content === false) {
            return null;
        }

        $meta = json_decode($content, true);
        if (!is_array($meta)) {
            return null;
        }

        $manifestClass = '\\qbcms\\Core\\Manifest';

        // Manifest 未注册自动加载时按文件路径兜底引入
        if (!class_exists($manifestClass)) {
            $manifestFile = __DIR__ . DIRECTORY_SEPARATOR . 'Manifest.php';
            if (is_file($manifestFile)) {
                require_once $manifestFile;
            }
        }

        // 统一走 Manifest 校验：通过则采用其规范化结果（补齐可选字段默认值），
        // 不通过则视为非法元数据，该插件不参与加载。
        if (class_exists($manifestClass)) {
            $result = \qbcms\Core\Manifest::load($jsonFile, \qbcms\Core\Manifest::TYPE_PLUGIN);
            if (empty($result['valid'])) {
                return null;
            }
            $normalized = (isset($result['normalized']) && is_array($result['normalized']))
                ? $result['normalized']
                : [];
            // 规范化结果优先，同时保留 Manifest 未覆盖的扩展字段
            return $normalized + $meta;
        }

        // Manifest 组件缺失时的最小兜底校验（保持既有行为，不阻断插件加载）
        $required = ['name', 'title', 'version'];
        foreach ($required as $field) {
            if (empty($meta[$field])) {
                return null;
            }
        }

        $meta += [
            'type'        => 'plugin',
            'description' => '',
            'author'      => '',
            'requires'    => [],
            'hooks'       => [],
            'tables'      => [],
            'has_config'  => false,
        ];

        return $meta;
    }

    /**
     * 获取单个插件元数据（含数据库状态）
     */
    public function get($name)
    {
        $meta = $this->scan()[$name] ?? null;
        if ($meta === null) {
            return null;
        }

        // 合并数据库中的安装状态
        $dbRecord = $this->db->fetch(
            "SELECT * FROM {$this->table} WHERE name = ?",
            [$name]
        );

        if ($dbRecord) {
            $meta['installed'] = true;
            $meta['enabled'] = (int)$dbRecord['enabled'] === 1;
            $meta['installed_version'] = $dbRecord['version'];
            $meta['installed_at'] = $dbRecord['installed_at'];
            $meta['config'] = $dbRecord['config'] ? json_decode($dbRecord['config'], true) : [];
        } else {
            $meta['installed'] = false;
            $meta['enabled'] = false;
            $meta['installed_version'] = null;
            $meta['installed_at'] = null;
            $meta['config'] = [];
        }

        return $meta;
    }

    /**
     * 获取已安装的插件列表
     */
    public function getInstalled()
    {
        $rows = $this->db->fetchAll("SELECT * FROM {$this->table} ORDER BY name ASC");
        $result = [];
        $all = $this->scan();

        foreach ($rows as $row) {
            $name = $row['name'];
            $meta = $all[$name] ?? null;
            if ($meta) {
                $meta['installed'] = true;
                $meta['enabled'] = (int)$row['enabled'] === 1;
                $meta['installed_version'] = $row['version'];
                $meta['installed_at'] = $row['installed_at'];
                $meta['config'] = $row['config'] ? json_decode($row['config'], true) : [];
                $result[$name] = $meta;
            }
        }

        return $result;
    }

    /**
     * 获取已启用的插件列表
     */
    public function getEnabled()
    {
        $installed = $this->getInstalled();
        return array_filter($installed, function ($plugin) {
            return $plugin['enabled'] === true;
        });
    }

    /**
     * 核心升级完成后的插件对齐（B1）
     *
     * 核心升级包会整树覆盖 app/plugins/ 下的内置插件资源（文件级 replace），这会让磁盘上的
     * 插件版本高于插件表里记录的已装版本（version 列未随之更新），插件的权限节点也可能与
     * 新代码声明不一致。本方法做三件事：
     *   1. 失效插件元数据缓存并重扫目录，保证后续读取拿到磁盘最新元数据；
     *   2. 对已安装且已启用的插件重放权限节点同步（与安装路径一致）；
     *   3. 汇总「磁盘版本 > 已装版本」的插件，提示用户在插件页逐一手动升级。
     *
     * 注意：本方法不主动执行插件 upgrade()（其中可能含数据迁移），是否升级由用户在
     * 插件管理页显式确认，避免核心升级过程中被动的、不可预期的数据变更。
     *
     * @return array {
     *     scanned:int,  扫描到的插件数量（磁盘上含 plugin.json 的目录）
     *     installed:int,已安装插件数量
     *     enabled:int,  已启用插件数量
     *     resynced:int, 成功重放权限同步的已启用插件数量
     *     need_upgrade:array, [name => ['installed_version'=>string, 'disk_version'=>string]]
     *     errors:array, 同步过程中的错误信息（非致命）
     * }
     */
    public function syncAfterCoreUpgrade()
    {
        // 1. 失效缓存并重扫（核心升级可能新增/覆盖/移除插件目录内容）
        $this->pluginsCache = null;
        $all = $this->scan();

        $summary = [
            'scanned'      => count($all),
            'installed'    => 0,
            'enabled'      => 0,
            'resynced'     => 0,
            'need_upgrade' => [],
            'errors'       => [],
        ];

        $installed = $this->getInstalled();
        $summary['installed'] = count($installed);

        foreach ($installed as $name => $meta) {
            $diskVer = isset($meta['version']) ? (string)$meta['version'] : '';
            $instVer = isset($meta['installed_version']) ? (string)$meta['installed_version'] : '';

            // 3. 汇总待升级（磁盘版本高于已装版本），不区分启用状态
            if ($diskVer !== '' && $instVer !== '' && version_compare($diskVer, $instVer, '>')) {
                $summary['need_upgrade'][$name] = [
                    'installed_version' => $instVer,
                    'disk_version'      => $diskVer,
                ];
            }

            if (empty($meta['enabled'])) {
                continue;
            }
            $summary['enabled']++;

            // 2. 重放权限节点同步（syncPluginPermissions 内部已 try/catch 兜底）
            try {
                $this->syncPluginPermissions($name, $meta);
                $summary['resynced']++;
            } catch (\Throwable $e) {
                $summary['errors'][] = $name . ': ' . $e->getMessage();
            }
        }

        return $summary;
    }

    // ============================================================
    // 二、安装
    // ============================================================

    /**
     * 安装插件
     * @param string $name 插件目录名
     * @return array ['success' => bool, 'message' => string]
     */
    public function install($name)
    {
        $meta = $this->get($name);
        if ($meta === null) {
            return ['success' => false, 'message' => "插件 {$name} 不存在或 plugin.json 无效"];
        }

        if ($meta['installed']) {
            return ['success' => false, 'message' => "插件 {$name} 已安装"];
        }

        // 依赖检测
        $deps = $this->checkDependencies($meta);
        if (!$deps['success']) {
            return ['success' => false, 'message' => $deps['message']];
        }

        // 版本兼容性检测
        $compat = $this->checkCompatibility($meta);
        if (!$compat['success']) {
            return ['success' => false, 'message' => $compat['message']];
        }

        $pluginDir = $this->pluginDir . '/' . $name;

        // 执行 install.sql
        $sqlResult = $this->runSqlFile($pluginDir . '/install.sql');
        if (!$sqlResult['success']) {
            return ['success' => false, 'message' => "SQL 执行失败: " . $sqlResult['message']];
        }

        // 调用 Plugin.php 的 install 方法（如有）
        $pluginClass = $this->getPluginClass($name);
        if ($pluginClass && method_exists($pluginClass, 'install')) {
            try {
                $pluginClass->install();
            } catch (\Exception $e) {
                return ['success' => false, 'message' => "插件安装钩子失败: " . $e->getMessage()];
            }
        }

        // 写入数据库记录
        $this->db->exec(
            "INSERT INTO {$this->table} (name, version, enabled, installed_at, config) VALUES (?, ?, ?, ?, ?)",
            [
                $name,
                $meta['version'],
                0, // 默认停用，需手动启用
                date('Y-m-d H:i:s'),
                '{}'
            ]
        );

        // 自动注册插件声明的权限节点到 RBAC
        $this->syncPluginPermissions($name, $meta);

        return ['success' => true, 'message' => "插件 {$name} v{$meta['version']} 安装成功，请前往启用"];
    }

    // ============================================================
    // 三、启用 / 停用
    // ============================================================

    /**
     * 启用插件
     */
    public function enable($name)
    {
        $meta = $this->get($name);
        if ($meta === null) {
            return ['success' => false, 'message' => "插件 {$name} 不存在"];
        }
        if (!$meta['installed']) {
            return ['success' => false, 'message' => "插件 {$name} 未安装"];
        }
        if ($meta['enabled']) {
            return ['success' => false, 'message' => "插件 {$name} 已是启用状态"];
        }

        // 依赖检测（启用时再次检查，防止依赖插件被卸载）
        $deps = $this->checkDependencies($meta);
        if (!$deps['success']) {
            return ['success' => false, 'message' => $deps['message']];
        }

        $pluginDir = $this->pluginDir . '/' . $name;

        // 1. 注册钩子（hooks.php）
        $hooksFile = $pluginDir . '/hooks.php';
        if (is_file($hooksFile)) {
            require_once $hooksFile;
        }

        // 2. 调用 Plugin.php 的 enable 方法
        $pluginClass = $this->getPluginClass($name);
        if ($pluginClass && method_exists($pluginClass, 'enable')) {
            try {
                $pluginClass->enable();
            } catch (\Exception $e) {
                return ['success' => false, 'message' => "启用钩子失败: " . $e->getMessage()];
            }
        }

        // 3. 更新数据库状态
        $this->db->exec(
            "UPDATE {$this->table} SET enabled = 1 WHERE name = ?",
            [$name]
        );

        // 4. 缓存实例
        $this->instances[$name] = $pluginClass;

        // 5. 触发系统事件
        $this->hook->trigger('plugin.enabled', $name, $meta);

        // 清空缓存
        $this->pluginsCache = null;

        return ['success' => true, 'message' => "插件 {$name} 已启用"];
    }

    /**
     * 停用插件
     */
    public function disable($name)
    {
        $meta = $this->get($name);
        if ($meta === null) {
            return ['success' => false, 'message' => "插件 {$name} 不存在"];
        }
        if (!$meta['installed']) {
            return ['success' => false, 'message' => "插件 {$name} 未安装"];
        }
        if (!$meta['enabled']) {
            return ['success' => false, 'message' => "插件 {$name} 已是停用状态"];
        }

        // 检查是否有其他已启用的插件依赖此插件
        $dependents = $this->getDependents($name);
        if (!empty($dependents)) {
            $names = implode(', ', array_column($dependents, 'title'));
            return ['success' => false, 'message' => "以下插件依赖 {$name}，请先停用: {$names}"];
        }

        $pluginClass = $this->getPluginClass($name);
        if ($pluginClass && method_exists($pluginClass, 'disable')) {
            try {
                $pluginClass->disable();
            } catch (\Exception $e) {
                return ['success' => false, 'message' => "停用钩子失败: " . $e->getMessage()];
            }
        }

        // 注销该插件注册的所有钩子（通过 hooks.php 注册的）
        // 注意：这里只能注销通过 PluginManager 注册的钩子，
        // 如果是 Plugin.php 的 enable 中手动注册的，需要在 disable 中手动注销
        // 按前缀整批移除，兼容 `plugin.{name}.*` 通配约定（removeAll 精确匹配会空操作）
        $this->hook->removeByPrefix('plugin.' . $name . '.');

        // 更新数据库
        $this->db->exec(
            "UPDATE {$this->table} SET enabled = 0 WHERE name = ?",
            [$name]
        );

        unset($this->instances[$name]);

        $this->hook->trigger('plugin.disabled', $name, $meta);
        $this->pluginsCache = null;

        return ['success' => true, 'message' => "插件 {$name} 已停用"];
    }

    // ============================================================
    // 四、卸载
    // ============================================================

    /**
     * 卸载插件（可选保留数据）
     * @param string $name 插件名
     * @param bool $keepData 是否保留数据（默认 false，彻底删除）
     */
    public function uninstall($name, $keepData = false)
    {
        $meta = $this->get($name);
        if ($meta === null) {
            return ['success' => false, 'message' => "插件 {$name} 不存在"];
        }
        if (!$meta['installed']) {
            return ['success' => false, 'message' => "插件 {$name} 未安装"];
        }

        // 必须先停用
        if ($meta['enabled']) {
            $result = $this->disable($name);
            if (!$result['success']) {
                return $result;
            }
        }

        // 检查依赖
        $dependents = $this->getDependents($name);
        if (!empty($dependents)) {
            $names = implode(', ', array_column($dependents, 'title'));
            return ['success' => false, 'message' => "以下插件依赖 {$name}，请先卸载: {$names}"];
        }

        $pluginDir = $this->pluginDir . '/' . $name;

        // 调用 uninstall 钩子
        $pluginClass = $this->getPluginClass($name);
        if ($pluginClass && method_exists($pluginClass, 'uninstall')) {
            try {
                $pluginClass->uninstall($keepData);
            } catch (\Exception $e) {
                return ['success' => false, 'message' => "卸载钩子失败: " . $e->getMessage()];
            }
        }

        // 执行 uninstall.sql（如不要求保留数据）
        if (!$keepData) {
            $sqlResult = $this->runSqlFile($pluginDir . '/uninstall.sql');
            if (!$sqlResult['success']) {
                return ['success' => false, 'message' => "SQL 清理失败: " . $sqlResult['message']];
            }
        }

        // 兜底注销该插件注册的全部钩子（未启用时 disable() 不会被调用）
        $this->hook->removeByPrefix('plugin.' . $name . '.');

        // 清理该插件在 RBAC 中注册的权限节点
        $this->clearPluginPermissions($name);

        // 删除数据库记录
        $this->db->exec(
            "DELETE FROM {$this->table} WHERE name = ?",
            [$name]
        );

        $this->hook->trigger('plugin.uninstalled', $name, $meta);
        $this->pluginsCache = null;

        return ['success' => true, 'message' => "插件 {$name} 已卸载" . ($keepData ? "（数据已保留）" : "")];
    }

    // ============================================================
    // 五、升级
    // ============================================================

    /**
     * 判断插件是否存在可用升级（磁盘版本 > 已安装版本）
     *
     * @param array $meta get()/getInstalled()/scan() 返回的插件元数据
     * @return bool
     */
    public function hasUpgrade(array $meta)
    {
        if (empty($meta['installed'])) {
            return false;
        }

        $installedVer = $meta['installed_version'] ?? null;
        $diskVer = $meta['version'] ?? null;

        if ($installedVer === null || $installedVer === '' || $diskVer === null || $diskVer === '') {
            return false;
        }

        return version_compare((string)$diskVer, (string)$installedVer, '>');
    }

    /**
     * 升级插件（更新版本）
     *
     * 升级可靠性保障（A2）：
     *   1. 升级前将插件目录整体备份到 data/backup/plugin_upgrade_{name}_{ts}/，
     *      备份失败即中止升级，避免"改了文件却无法还原"；
     *   2. 升级过程（升级钩子 → 迁移 SQL → 版本号更新）包在单个数据库事务内，
     *      任一环节失败即回滚数据库；
     *   3. 失败时同步从备份还原插件目录，保证文件系统与数据库一致回退；
     *   4. 成功后同步插件声明的权限节点到 RBAC（与安装路径保持一致）。
     *
     * 版本化迁移（A3）：
     *   升级时优先执行 migrations/{version}.sql —— 仅执行版本号处于
     *   (已装版本, 磁盘版本] 区间内的脚本，并按版本号升序逐级应用，
     *   使跨多版本升级也能按序补齐每一步结构/数据变更；
     *   migrations 目录缺失时回退到既有的 upgrade.sql（向后兼容）。
     */
    public function upgrade($name)
    {
        $meta = $this->get($name);
        if ($meta === null) {
            return ['success' => false, 'message' => "插件 {$name} 不存在"];
        }
        if (!$meta['installed']) {
            return ['success' => false, 'message' => "插件 {$name} 未安装"];
        }

        $oldVersion = $meta['installed_version'];
        $newVersion = $meta['version'];

        if (version_compare($newVersion, $oldVersion, '<=')) {
            return ['success' => false, 'message' => "当前版本 {$oldVersion} 已是最新，无需升级"];
        }

        $pluginDir = $this->pluginDir . '/' . $name;

        // 升级前备份插件目录（失败即中止）
        $backupDir = $this->backupPluginDir($name, $pluginDir);
        if ($backupDir === null) {
            return ['success' => false, 'message' => "插件 {$name} 升级前备份失败，已中止升级"];
        }

        try {
            $this->applyUpgrade($name, $oldVersion, $newVersion, $meta);
        } catch (\Throwable $e) {
            // 从备份还原插件目录（数据库回滚在 applyUpgrade 内部完成）
            $this->restorePluginDir($pluginDir, $backupDir);
            $this->pluginsCache = null;

            return ['success' => false, 'message' => "插件 {$name} 升级失败，已回滚: " . $e->getMessage()];
        }

        $this->pluginsCache = null;

        return ['success' => true, 'message' => "插件 {$name} 已从 v{$oldVersion} 升级至 v{$newVersion}"];
    }

    /**
     * 升级核心：升级钩子 + 版本化迁移 + 版本号写入 + 权限同步
     *
     * 由 upgrade()（磁盘目录升级）与 upgradeFromZip()（ZIP 包升级 / 在线升级）共用，
     * 保证两条升级路径的迁移与事务语义完全一致。文件替换、目录备份与失败还原由调用方负责。
     *
     * @param string $name       插件名
     * @param string $oldVersion 已安装版本
     * @param string $newVersion 目标版本
     * @param array  $meta       插件元数据（供权限同步使用）
     * @return void
     * @throws \Throwable 任一环节失败时抛出，并由调用方回滚文件系统
     */
    private function applyUpgrade($name, $oldVersion, $newVersion, array $meta)
    {
        $pluginDir = $this->pluginDir . '/' . $name;
        $pluginClass = $this->getPluginClass($name);

        // 开启事务（若调用方已有事务则复用，不自行提交/回滚）
        $pdo = null;
        $ownTransaction = false;
        try {
            $pdo = $this->db->getPdo();
            if ($pdo instanceof \PDO && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $ownTransaction = true;
            }
        } catch (\Throwable $e) {
            $pdo = null;
            $ownTransaction = false;
        }

        try {
            // 1) 调用 upgrade 钩子
            if ($pluginClass && method_exists($pluginClass, 'upgrade')) {
                $pluginClass->upgrade($oldVersion, $newVersion);
            }

            // 2) 执行版本化迁移（migrations/{version}.sql，按版本升序逐级应用）
            $migrations = $this->collectUpgradeMigrations($pluginDir, $oldVersion, $newVersion);
            foreach ($migrations as $migration) {
                $sqlResult = $this->runSqlFile($migration['file']);
                if (!$sqlResult['success']) {
                    throw new \Exception("迁移脚本 {$migration['version']} 执行失败: " . $sqlResult['message']);
                }
            }

            // 2b) 兼容既有 upgrade.sql（如有；用于尚未迁移到 migrations 目录的插件）
            $upgradeFile = $pluginDir . '/upgrade.sql';
            if (is_file($upgradeFile)) {
                $sqlResult = $this->runSqlFile($upgradeFile);
                if (!$sqlResult['success']) {
                    throw new \Exception("升级 SQL 执行失败: " . $sqlResult['message']);
                }
            }

            // 3) 更新版本号
            $this->db->exec(
                "UPDATE {$this->table} SET version = ? WHERE name = ?",
                [$newVersion, $name]
            );

            if ($ownTransaction && $pdo instanceof \PDO && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            // 回滚数据库
            if ($ownTransaction && $pdo instanceof \PDO && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (\Throwable $ignore) {
                    // 忽略回滚异常，文件系统由调用方还原
                }
            }
            throw $e;
        }

        // 4) 升级成功后同步权限节点到 RBAC
        $this->syncPluginPermissions($name, $meta);
    }

    /**
     * 从 ZIP 包升级已安装插件（ZIP / 在线升级共用）
     *
     * 与 installFromZip 共用同一套安全门禁（inspectZip：结构 / 白名单哈希 / 官方签名 /
     * 开发者模式），在线来源同样不降低校验强度。升级过程：
     *   1. 校验包并解析版本，要求「包内版本 > 已装版本」，否则视为无需升级；
     *   2. 升级前把当前插件目录整体备份到 data/backup/plugin_upgrade_{name}_{ts}/，
     *      备份失败即中止，避免「改了文件却无法还原」；
     *   3. 用包内容替换插件目录，随后执行 applyUpgrade（迁移 + 版本号，事务化）；
     *   4. 任一环节失败即从备份还原插件目录，保证文件系统与数据库一致回退。
     *
     * @param string $zipPath 插件 ZIP 包绝对路径
     * @return array ['success' => bool, 'message' => string]
     */
    public function upgradeFromZip($zipPath)
    {
        $inspect = $this->inspectZip($zipPath);
        if (empty($inspect['success'])) {
            return ['success' => false, 'message' => $inspect['message']];
        }
        $name = $inspect['rootDir'];

        $meta = $this->get($name);
        if ($meta === null) {
            return ['success' => false, 'message' => "插件 {$name} 不存在"];
        }
        if (!$meta['installed']) {
            return ['success' => false, 'message' => "插件 {$name} 未安装，请使用在线安装"];
        }

        $oldVersion = (string)$meta['installed_version'];
        $newVersion = isset($inspect['meta']['version']) ? (string)$inspect['meta']['version'] : '';
        if ($newVersion === '' || !version_compare($newVersion, $oldVersion, '>')) {
            $shown = ($newVersion === '') ? '未知' : $newVersion;
            return ['success' => false, 'message' => "当前版本 {$oldVersion} 已是最新（包内 {$shown}），无需升级"];
        }

        $pluginDir = $this->pluginDir . '/' . $name;

        // 1) 升级前备份当前插件目录（失败即中止）
        $backupDir = $this->backupPluginDir($name, $pluginDir);
        if ($backupDir === null) {
            return ['success' => false, 'message' => "插件 {$name} 升级前备份失败，已中止升级"];
        }

        // 2) 用新包替换插件目录
        try {
            if (is_dir($pluginDir)) {
                self::removeDirectory($pluginDir);
            }
            $zip = new \ZipArchive();
            if ($zip->open($zipPath) !== true) {
                throw new \RuntimeException('ZIP 文件打开失败');
            }
            if (!$zip->extractTo($this->pluginDir)) {
                $zip->close();
                throw new \RuntimeException('ZIP 解压失败');
            }
            $zip->close();
            if (!is_dir($pluginDir)) {
                throw new \RuntimeException('解压后未生成插件目录：' . $name);
            }
            $this->pluginsCache = null;

            // 3) 执行升级核心（迁移 + 版本号 + 权限同步）
            $this->applyUpgrade($name, $oldVersion, $newVersion, $meta);
        } catch (\Throwable $e) {
            // 从备份还原插件目录（数据库回滚在 applyUpgrade 内部完成）
            $this->restorePluginDir($pluginDir, $backupDir);
            $this->pluginsCache = null;

            return ['success' => false, 'message' => "插件 {$name} 升级失败，已回滚: " . $e->getMessage()];
        }

        $this->pluginsCache = null;

        return ['success' => true, 'message' => "插件 {$name} 已从 v{$oldVersion} 升级至 v{$newVersion}"];
    }

    /**
     * 升级前备份插件目录
     *
     * @param string $name      插件名
     * @param string $pluginDir 插件目录绝对路径
     * @return string|null 备份目录绝对路径；失败返回 null
     */
    private function backupPluginDir($name, $pluginDir)
    {
        if (!is_dir($pluginDir)) {
            return null;
        }

        $base = $this->backupRootPath();
        $stamp = date('YmdHis');
        $backupDir = $base . '/plugin_upgrade_' . $name . '_' . $stamp;

        // 同一秒内重复备份时追加序号，避免覆盖既有备份
        $seq = 1;
        while (is_dir($backupDir)) {
            $backupDir = $base . '/plugin_upgrade_' . $name . '_' . $stamp . '_' . $seq;
            $seq++;
        }

        if (!self::copyDirectory($pluginDir, $backupDir)) {
            return null;
        }

        return $backupDir;
    }

    /**
     * 从备份还原插件目录（先清空当前目录，再整体回填）
     *
     * @param string $pluginDir 插件目录绝对路径
     * @param string $backupDir 备份目录绝对路径
     * @return bool
     */
    private function restorePluginDir($pluginDir, $backupDir)
    {
        if (!is_dir($backupDir)) {
            return false;
        }

        if (is_dir($pluginDir)) {
            self::removeDirectory($pluginDir);
        }

        return self::copyDirectory($backupDir, $pluginDir);
    }

    /**
     * 插件升级备份根目录（data/backup）
     *
     * @return string
     */
    private function backupRootPath()
    {
        $root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 2);
        $base = $root . '/data/backup';
        if (!is_dir($base)) {
            @mkdir($base, 0755, true);
        }
        return $base;
    }

    // ============================================================
    // 六、依赖与兼容性检测
    // ============================================================

    /**
     * 检测插件依赖是否满足
     */
    public function checkDependencies(array $meta)
    {
        $requires = $meta['requires'] ?? [];
        if (empty($requires)) {
            return ['success' => true, 'message' => '无依赖'];
        }

        // 检查 QBCMS 核心版本
        if (isset($requires['qbcms'])) {
            if (!version_compare(QBCMS_VERSION, $requires['qbcms'], '>=')) {
                return [
                    'success' => false,
                    'message' => "需要 QBCMS >= {$requires['qbcms']}，当前 " . QBCMS_VERSION
                ];
            }
        }

        // 检查其他插件依赖
        $installed = $this->getInstalled();
        foreach ($requires as $depName => $depVersion) {
            if ($depName === 'qbcms') {
                continue;
            }

            if (!isset($installed[$depName])) {
                return [
                    'success' => false,
                    'message' => "依赖插件 {$depName} 未安装"
                ];
            }

            if (!empty($depVersion) && !version_compare($installed[$depName]['version'], $depVersion, '>=')) {
                return [
                    'success' => false,
                    'message' => "依赖插件 {$depName} 需要 >= {$depVersion}，当前 v{$installed[$depName]['version']}"
                ];
            }

            if (!$installed[$depName]['enabled']) {
                return [
                    'success' => false,
                    'message' => "依赖插件 {$depName} 已安装但未启用"
                ];
            }
        }

        return ['success' => true, 'message' => '依赖满足'];
    }

    /**
     * 检查版本兼容性
     */
    public function checkCompatibility(array $meta)
    {
        $requires = $meta['requires'] ?? [];
        $qbcmsVer = $requires['qbcms'] ?? '0.0.0';

        if (!version_compare(QBCMS_VERSION, $qbcmsVer, '>=')) {
            return [
                'success' => false,
                'message' => "插件要求 QBCMS >= {$qbcmsVer}，当前 " . QBCMS_VERSION
            ];
        }

        return ['success' => true, 'message' => '兼容'];
    }

    /**
     * 获取依赖某插件的所有已安装插件
     */
    public function getDependents($name)
    {
        $installed = $this->getInstalled();
        $dependents = [];

        foreach ($installed as $pluginName => $plugin) {
            if ($pluginName === $name) {
                continue;
            }
            $requires = $plugin['requires'] ?? [];
            if (isset($requires[$name])) {
                $dependents[$pluginName] = $plugin;
            }
        }

        return $dependents;
    }

    // ============================================================
    // 七、ZIP 包安装
    // ============================================================

    /**
     * 从 ZIP 文件安装插件
     * @param string $zipPath ZIP 文件绝对路径
     * @return array ['success' => bool, 'message' => string]
     */
    public function installFromZip($zipPath)
    {
        // 结构 + 安全门禁统一由 inspectZip 收口（与 upgradeFromZip 完全一致）
        $inspect = $this->inspectZip($zipPath);
        if (empty($inspect['success'])) {
            return ['success' => false, 'message' => $inspect['message']];
        }
        $rootDir = $inspect['rootDir'];

        // 解压到插件目录
        $extractDir = $this->pluginDir;
        if (!is_dir($extractDir)) {
            @mkdir($extractDir, 0755, true);
        }

        // 检查目标目录是否已存在
        $targetDir = $extractDir . '/' . $rootDir;
        if (is_dir($targetDir)) {
            return ['success' => false, 'message' => "插件 {$rootDir} 已存在，请先卸载旧版本"];
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['success' => false, 'message' => 'ZIP 文件打开失败'];
        }
        $zip->extractTo($extractDir);
        $zip->close();

        // 解压后目录结构发生变化，清空扫描缓存，确保 install() 能读到新插件
        $this->pluginsCache = null;

        // 执行安装
        return $this->install($rootDir);
    }

    /**
     * 校验插件 ZIP 包的结构与安全，并解析包内元数据（installFromZip / upgradeFromZip 共用）
     *
     * 统一收口四道门禁，保证「ZIP 安装」与「ZIP 升级（含在线）」两条链路的校验强度完全一致，
     * 不因升级路径或在线来源而放宽：
     *   1. 结构：单根目录、根目录名与 plugin.json 的 name 一致、含 plugin.json、
     *      拒绝 Zip Slip / 盘符 / 反斜杠等非法条目；
     *   2. 白名单哈希：zip 的 sha256 命中官方内置基线或站点可写白名单；
     *   3. 官方签名：plugin.sign 用内置公钥验签；
     *   4. 开发者模式：以上均不满足时的本地放行开关（默认关闭）。
     *
     * @param string $zipPath ZIP 文件绝对路径
     * @return array {
     *     success:bool, message:string, rootDir:string, meta:array,
     *     zipHash:string, inWhitelist:bool, signatureState:string
     * }
     */
    private function inspectZip($zipPath)
    {
        $fail = function ($msg) {
            return [
                'success'        => false,
                'message'        => $msg,
                'rootDir'        => '',
                'meta'           => [],
                'zipHash'        => '',
                'inWhitelist'    => false,
                'signatureState' => 'none',
            ];
        };

        if (!class_exists('ZipArchive')) {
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

        // 检查 ZIP 根目录是否只有一个文件夹（标准插件包格式）
        $firstItem = $zip->getNameIndex(0);
        if ($firstItem === false || strpos((string)$firstItem, '/') === false) {
            $zip->close();
            return $fail('ZIP 包格式不正确：缺少根目录文件夹');
        }

        $rootDir = explode('/', (string)$firstItem)[0];
        if ($rootDir === '' || $rootDir[0] === '.') {
            $zip->close();
            return $fail('ZIP 包根目录名称无效');
        }

        // 检查 plugin.json 是否存在，并解析元数据
        $jsonIndex = $zip->locateName($rootDir . '/plugin.json');
        if ($jsonIndex === false) {
            $zip->close();
            return $fail('ZIP 包中缺少 plugin.json');
        }
        $pluginJsonContent = (string)$zip->getFromIndex($jsonIndex);
        $meta = json_decode($pluginJsonContent, true);
        if (!is_array($meta)) {
            $zip->close();
            return $fail('ZIP 包中的 plugin.json 解析失败');
        }
        // 根目录名必须与清单 name 一致（与 scan() 的加载约定一致）
        if ((isset($meta['name']) ? (string)$meta['name'] : '') !== $rootDir) {
            $zip->close();
            return $fail("ZIP 根目录名 {$rootDir} 与 plugin.json 的 name 不一致");
        }

        // M4 修复：校验所有 ZIP 条目路径，防止 Zip Slip（路径穿越）
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (strpos($name, '\\') !== false || strpos($name, '..') !== false
                || preg_match('#(^|/)\.\.(/|$)#', $name) || preg_match('#^[A-Za-z]:#', $name)) {
                $zip->close();
                return $fail("ZIP 包含非法路径条目：{$name}");
            }
        }

        // ===== 分发签名通道校验（阶段0：白名单哈希 / 官方签名 / 开发者模式）=====
        $zipHash = Crypto::hashFile($zipPath);

        // P5-1：哈希白名单校验（官方发布包预置 data/plugin_hashes.json，不接受运行时自动信任）
        $whitelist = self::getWhitelist();
        $inWhitelist = isset($whitelist[$rootDir])
            && hash_equals((string)$whitelist[$rootDir], (string)$zipHash);

        // P5-2：官方签名校验（plugin.sign + 内置公钥验证）
        //   状态：none（未提供签名）/ valid（验签通过）/ invalid（验签失败）/ unconfigured（签名存在但环境未配置公钥）
        $signatureState = 'none';
        $signIndex = $zip->locateName($rootDir . '/plugin.sign');
        if ($signIndex !== false) {
            $pluginPhp = $zip->getFromName($rootDir . '/Plugin.php');
            if ($pluginPhp === false) {
                $zip->close();
                return $fail('签名校验失败：Plugin.php 无法读取');
            }
            $pubKeyPath = self::publicKeyPath();
            if (!is_file($pubKeyPath)) {
                $signatureState = 'unconfigured';
            } else {
                $ok = Crypto::verifyPluginPackage(
                    $pluginJsonContent,
                    $pluginPhp,
                    (string)$zip->getFromIndex($signIndex),
                    (string)file_get_contents($pubKeyPath)
                );
                $signatureState = $ok ? 'valid' : 'invalid';
            }
        }
        $zip->close();

        // 提供了签名但验签失败 → 任何模式下一律拒绝（防止被篡改的包冒充官方）
        if ($signatureState === 'invalid') {
            return $fail('插件签名验证失败，可能已被篡改，禁止安装');
        }

        // 开发者模式开关（本地/离线手动安装；默认关闭）
        $devMode = self::isDeveloperMode();

        // 声明了签名但环境未配置公钥 → 仅开发者模式可放行
        if ($signatureState === 'unconfigured' && !$devMode) {
            return $fail('签名环境未配置（缺少公钥文件），禁止通过 ZIP 安装插件；请通过官方插件市场安装，或在开发者模式下由管理员本地安装');
        }

        // 白名单哈希与有效签名至少满足其一；否则仅开发者模式可放行
        if (!$inWhitelist && $signatureState !== 'valid' && !$devMode) {
            return $fail('插件未通过安全校验（不在官方白名单且缺少有效签名），禁止 ZIP 安装；如为本地开发插件，请开启开发者模式后重试');
        }

        return [
            'success'        => true,
            'message'        => 'OK',
            'rootDir'        => $rootDir,
            'meta'           => $meta,
            'zipHash'        => $zipHash,
            'inWhitelist'    => $inWhitelist,
            'signatureState' => $signatureState,
        ];
    }

    /**
     * 从本地目录安装插件（开发者模式专用）
     *
     * 用途：插件开发/离线分发场景下，管理员将插件目录放在服务器任意位置，
     *       由本方法复制到 app/plugins/{name} 并执行安装。
     *       非开发者模式下直接拒绝，避免绕过 ZIP 分发签名通道。
     *
     * @param string $sourceDir 源插件目录绝对路径（须含 plugin.json）
     * @return array ['success' => bool, 'message' => string]
     */
    public function installFromDirectory($sourceDir)
    {
        if (!self::isDeveloperMode()) {
            return ['success' => false, 'message' => '本地目录安装仅允许在开发者模式下使用'];
        }

        $sourceDir = rtrim((string)$sourceDir, '/\\');
        if ($sourceDir === '' || !is_dir($sourceDir)) {
            return ['success' => false, 'message' => '源目录不存在'];
        }

        $jsonFile = $sourceDir . '/plugin.json';
        if (!is_file($jsonFile)) {
            return ['success' => false, 'message' => '源目录缺少 plugin.json'];
        }

        $meta = json_decode((string)@file_get_contents($jsonFile), true);
        if (!is_array($meta) || empty($meta['name'])) {
            return ['success' => false, 'message' => 'plugin.json 无效或缺少 name'];
        }

        $name = (string)$meta['name'];
        if (!preg_match('/^[a-z][a-z0-9_-]{0,47}$/', $name)) {
            return ['success' => false, 'message' => "插件名不合法（仅允许小写字母、数字、下划线、连字符，且以字母开头）：{$name}"];
        }

        $targetDir = $this->pluginDir . '/' . $name;
        if (is_dir($targetDir)) {
            return ['success' => false, 'message' => "插件 {$name} 已存在，请先卸载旧版本"];
        }

        if (!is_dir($this->pluginDir) && !@mkdir($this->pluginDir, 0755, true)) {
            return ['success' => false, 'message' => '插件目录创建失败'];
        }

        if (!self::copyDirectory($sourceDir, $targetDir)) {
            return ['success' => false, 'message' => '复制插件文件失败'];
        }

        $this->pluginsCache = null;
        return $this->install($name);
    }

    // ============================================================
    // 七之二、分发签名通道：密钥 / 白名单 / 开发者模式
    // ============================================================

    /**
     * 官方公钥文件绝对路径
     */
    public static function publicKeyPath()
    {
        return ROOT_PATH . self::PUBLIC_KEY_FILE;
    }

    /**
     * 哈希白名单文件绝对路径（站点可写，官方发布流程/开发模式下维护）
     */
    public static function whitelistPath()
    {
        return ROOT_PATH . self::WHITELIST_FILE;
    }

    /**
     * 内置官方白名单基线文件绝对路径（随代码分发，只读）
     */
    public static function baselineWhitelistPath()
    {
        return ROOT_PATH . self::BASELINE_WHITELIST_FILE;
    }

    /**
     * 开发者模式标记文件绝对路径
     */
    public static function devModeLockPath()
    {
        return ROOT_PATH . self::DEV_MODE_LOCK;
    }

    /**
     * 是否启用开发者模式
     *
     * 优先级：config.php 常量 PLUGIN_DEV_MODE > settings 表 plugin_dev_mode > 标记文件
     * 默认关闭；关闭时 ZIP 安装必须通过白名单哈希或官方签名。
     *
     * @return bool
     */
    public static function isDeveloperMode()
    {
        if (defined('PLUGIN_DEV_MODE')) {
            return (bool)PLUGIN_DEV_MODE;
        }

        if (is_file(self::devModeLockPath())) {
            return true;
        }

        if (function_exists('site_config')) {
            $val = site_config(self::DEV_MODE_SETTING, '0');
            if (in_array(strtolower((string)$val), ['1', 'true', 'on', 'yes'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 开关开发者模式
     *
     * 同时更新 settings 表（数据库可用时）与标记文件（安装前/CLI 兜底）。
     *
     * @param bool $enabled
     * @return bool
     */
    public static function setDeveloperMode($enabled)
    {
        $enabled = (bool)$enabled;

        // 1) settings 表（数据库可用时）
        try {
            if (class_exists('\\model\\SettingsModel')) {
                $m = new \model\SettingsModel();
                $m->set(self::DEV_MODE_SETTING, $enabled ? '1' : '0');
            }
        } catch (\Exception $e) {
            // 数据库未就绪时忽略，标记文件仍生效
        } catch (\Error $e) {
            // 类不存在/自动加载失败时忽略
        }

        // 2) 标记文件（兜底）
        $lock = self::devModeLockPath();
        if ($enabled) {
            $dir = dirname($lock);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            @file_put_contents($lock, date('c') . "\n");
        } elseif (is_file($lock)) {
            @unlink($lock);
        }

        return true;
    }

    /**
     * 解析单个白名单文件
     *
     * @param string $path
     * @return array
     */
    private static function readWhitelistFile($path)
    {
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode((string)@file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    /**
     * 写入单个白名单文件
     *
     * @param string $path
     * @param array  $data
     * @return bool
     */
    private static function writeWhitelistFile($path, array $data)
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return @file_put_contents($path, $json . "\n") !== false;
    }

    /**
     * 读取生效的哈希白名单
     * 结构：{ "插件目录名": "zip 文件 sha256", ... }
     *
     * 生效白名单 = 内置官方基线（随代码分发） ⊕ 站点白名单文件（覆盖同名项）。
     * data/ 属发布包排除目录，升级包无法携带 data/plugin_hashes.json，
     * 故官方插件哈希由代码基线兜底，保证任何站点升级后官方插件 ZIP 可安装。
     *
     * @return array
     */
    public static function getWhitelist()
    {
        return array_merge(
            self::readWhitelistFile(self::baselineWhitelistPath()),
            self::readWhitelistFile(self::whitelistPath())
        );
    }

    /**
     * 读取站点白名单文件内容（不含内置基线）
     *
     * @return array
     */
    public static function getSiteWhitelist()
    {
        return self::readWhitelistFile(self::whitelistPath());
    }

    /**
     * 将一个插件 ZIP 的哈希登记进白名单（仅官方发布流程使用）
     *
     * @param string $pluginName 插件目录名
     * @param string $zipPath    插件 ZIP 绝对路径
     * @return array ['success' => bool, 'message' => string]
     */
    public static function addToWhitelist($pluginName, $zipPath)
    {
        $pluginName = (string)$pluginName;
        if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_\-]{0,63}$/', $pluginName)) {
            return ['success' => false, 'message' => '插件名不合法'];
        }
        if (!is_file($zipPath)) {
            return ['success' => false, 'message' => 'ZIP 文件不存在'];
        }

        $whitelist = self::getSiteWhitelist();
        $whitelist[$pluginName] = Crypto::hashFile($zipPath);

        if (!self::writeWhitelistFile(self::whitelistPath(), $whitelist)) {
            return ['success' => false, 'message' => '白名单写入失败'];
        }

        return ['success' => true, 'message' => "已登记 {$pluginName} 到白名单"];
    }

    /**
     * 从白名单移除一个插件
     *
     * @param string $pluginName
     * @return array ['success' => bool, 'message' => string]
     */
    public static function removeFromWhitelist($pluginName)
    {
        $whitelist = self::getSiteWhitelist();
        if (!isset($whitelist[$pluginName])) {
            $baseline = self::readWhitelistFile(self::baselineWhitelistPath());
            if (isset($baseline[$pluginName])) {
                return ['success' => false, 'message' => "{$pluginName} 为内置官方白名单项，不可移除"];
            }
            return ['success' => false, 'message' => "白名单中不存在 {$pluginName}"];
        }
        unset($whitelist[$pluginName]);

        if (!self::writeWhitelistFile(self::whitelistPath(), $whitelist)) {
            return ['success' => false, 'message' => '白名单写入失败'];
        }

        return ['success' => true, 'message' => "已从白名单移除 {$pluginName}"];
    }

    /**
     * 递归复制目录
     *
     * @param string $src
     * @param string $dst
     * @return bool
     */
    private static function copyDirectory($src, $dst)
    {
        if (!is_dir($src)) {
            return false;
        }
        if (!is_dir($dst) && !@mkdir($dst, 0755, true)) {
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
            $s = $src . '/' . $item;
            $d = $dst . '/' . $item;
            if (is_dir($s)) {
                if (!self::copyDirectory($s, $d)) {
                    return false;
                }
            } else {
                if (!@copy($s, $d)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * 递归删除目录（用于升级失败时从备份回滚）
     *
     * @param string $dir
     * @return bool
     */
    private static function removeDirectory($dir)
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
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        return @rmdir($dir);
    }

    // ============================================================
    // 八、工具方法
    // ============================================================

    /**
     * 获取插件主类实例
     */
    private function getPluginClass($name)
    {
        if (isset($this->instances[$name])) {
            return $this->instances[$name];
        }

        $pluginFile = $this->pluginDir . '/' . $name . '/Plugin.php';
        if (!is_file($pluginFile)) {
            return null;
        }

        require_once $pluginFile;

        $className = '\\qbcms\\Plugin\\' . $this->camelCase($name) . '\\Plugin';
        if (!class_exists($className)) {
            // 兼容旧命名方式
            $className = '\\qbcms\\Plugin\\' . $this->camelCase($name);
        }

        if (!class_exists($className)) {
            return null;
        }

        $instance = new $className();
        $this->instances[$name] = $instance;
        return $instance;
    }

    /**
     * 执行 SQL 文件（支持多语句，自动适配 SQLite/MySQL）
     *
     * 约定：
     *   install.sql          → 默认（SQLite 语法）
     *   install.mysql.sql      → MySQL 专用（如存在则优先使用）
     *   uninstall.sql        → 默认
     *   uninstall.mysql.sql  → MySQL 专用
     *   upgrade.sql          → 默认
     *   upgrade.mysql.sql    → MySQL 专用
     *
     * 语句切分与执行保证：
     *   1. 逐字符扫描切分语句，正确忽略 `--`、`#` 行注释与 `/* ... *\/` 块注释，
     *      不在字符串（'…' / "…"）、标识符（`…`）内部或注释内部错误断句；
     *      字符串内的 `;`、注释里的 `;` 均不会被当作语句分隔符；
     *      MySQL 版本条件注释 `/*! … *\/` 内容按可执行 SQL 原样保留。
     *   2. 全部语句在单个事务内执行：任一语句失败即整体回滚（本方法自行开启的事务），
     *      避免出现"建了表又插了一半数据"的半成品状态。
     *      注意：MySQL 的 DDL（CREATE/ALTER/DROP TABLE 等）会触发隐式提交，
     *      此类语句无法被事务回滚，属数据库层限制；数据类语句（INSERT/UPDATE 等）仍受事务保护。
     */
    private function runSqlFile($sqlFile)
    {
        $dbType = defined('DB_TYPE') ? DB_TYPE : 'sqlite';

        // 尝试数据库专用的 SQL 文件
        $dbSpecificFile = preg_replace('/\.sql$/', '.' . $dbType . '.sql', $sqlFile);
        if (is_file($dbSpecificFile)) {
            $sqlFile = $dbSpecificFile;
        }

        if (!is_file($sqlFile)) {
            return ['success' => true, 'message' => 'SQL 文件不存在，跳过'];
        }

        $sql = @file_get_contents($sqlFile);
        if ($sql === false) {
            return ['success' => false, 'message' => '无法读取 SQL 文件'];
        }

        if (trim($sql) === '') {
            return ['success' => true, 'message' => 'SQL 文件为空，跳过'];
        }

        // 替换表前缀占位符 {PREFIX} → 实际前缀
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : 'qbcms_';
        $sql = str_replace('{PREFIX}', $prefix, $sql);

        $statements = $this->splitSqlStatements($sql);
        if (empty($statements)) {
            return ['success' => true, 'message' => 'SQL 文件无可执行语句，跳过'];
        }

        try {
            $pdo = $this->db->getPdo();
            // 若调用方已开启事务，则复用外部事务，不自行提交/回滚
            $ownTransaction = !$pdo->inTransaction();
            if ($ownTransaction) {
                $pdo->beginTransaction();
            }

            try {
                foreach ($statements as $stmt) {
                    $this->db->exec($stmt);
                }
                // MySQL 的 DDL（CREATE / ALTER / DROP 等）会隐式提交事务，PHP 8.x 下
                // inTransaction() 随之变为 false；仅在事务仍活动时提交，避免把
                // 「There is no active transaction」误判为 SQL 执行失败。
                if ($ownTransaction && $pdo->inTransaction()) {
                    $pdo->commit();
                }
            } catch (\Throwable $e) {
                if ($ownTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            return ['success' => true, 'message' => 'SQL 执行成功'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * 收集插件升级过程中需要执行的版本化迁移脚本
     *
     * 约定：迁移脚本位于插件目录的 migrations/ 子目录，文件名即目标版本号：
     *   migrations/1.1.0.sql         → 从任意 < 1.1.0 版本升级到 1.1.0 时执行
     *   migrations/1.1.0.mysql.sql   → 上述脚本的 MySQL 专用版本（存在则优先）
     *
     * 选择规则：
     *   1. 仅纳入版本号满足 version_compare(v, $oldVersion, '>')
     *      且 version_compare(v, $newVersion, '<=') 的脚本；
     *   2. 结果按版本号升序排序，保证逐级、顺序执行；
     *   3. 数据库专用变体（如 .mysql.sql）仅在当前 DB_TYPE 匹配时纳入，
     *      且当同名基脚本（1.1.0.sql）存在时以基脚本为准（由 runSqlFile 自动切换）。
     *
     * @param string $pluginDir  插件目录绝对路径
     * @param string $oldVersion 已安装版本
     * @param string $newVersion 磁盘（目标）版本
     * @return array<int,array{version:string,file:string}> 升序迁移列表
     */
    private function collectUpgradeMigrations($pluginDir, $oldVersion, $newVersion)
    {
        $migrationsDir = $pluginDir . '/migrations';
        if (!is_dir($migrationsDir)) {
            return [];
        }

        $items = @scandir($migrationsDir);
        if ($items === false) {
            return [];
        }

        $dbType = strtolower(defined('DB_TYPE') ? (string)DB_TYPE : 'sqlite');
        $dbTypes = ['mysql', 'mariadb', 'sqlite', 'sqlite3', 'pgsql'];

        // version => ['base' => 基脚本路径|null, 'variant' => 专用脚本路径|null]
        $found = [];

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $migrationsDir . '/' . $item;
            if (!is_file($path) || strtolower(substr($item, -4)) !== '.sql') {
                continue;
            }

            // 去掉 .sql 后缀，剥离尾部的数据库类型段，得到版本号
            $segments = explode('.', substr($item, 0, -4));
            $variantType = null;
            if (count($segments) > 1 && in_array(strtolower(end($segments)), $dbTypes, true)) {
                $variantType = strtolower(array_pop($segments));
            }
            $version = implode('.', $segments);

            // 版本号必须为纯数字点分格式
            if (!preg_match('/^[0-9]+(\.[0-9]+)*$/', $version)) {
                continue;
            }

            if (!isset($found[$version])) {
                $found[$version] = ['base' => null, 'variant' => null];
            }

            if ($variantType === null) {
                $found[$version]['base'] = $path;
            } elseif ($variantType === $dbType) {
                $found[$version]['variant'] = $path;
            }
        }

        $selected = [];
        foreach ($found as $version => $entry) {
            // 基脚本优先；仅存在匹配当前库类型的专用脚本时退而使用它
            $file = $entry['base'] !== null ? $entry['base'] : $entry['variant'];
            if ($file === null) {
                continue;
            }
            if (!version_compare($version, $oldVersion, '>')) {
                continue;
            }
            if (!version_compare($version, $newVersion, '<=')) {
                continue;
            }
            $selected[] = ['version' => (string)$version, 'file' => $file];
        }

        usort($selected, function ($a, $b) {
            return version_compare($a['version'], $b['version']);
        });

        return $selected;
    }

    /**
     * 将 SQL 脚本按语句可靠切分
     *
     * 逐字符扫描，识别并跳过：
     *   - `-- ` 行注释（MySQL 要求 `--` 后跟空白，此处遵循该约定）
     *   - `#` 行注释
     *   - `/* ... *\/` 块注释
     *   - `'...'` 单引号字符串（支持 `''` 双写与 `\'` 反斜杠转义）
     *   - `"..."` 双引号字符串（支持 `""` 双写与 `\"` 反斜杠转义）
     *   - `` `...` `` 反引号标识符
     *   - `/*! ... *\/` MySQL 版本条件注释（内容视为可执行 SQL 原样保留）
     * 只有处于上述结构之外的分号才作为语句分隔符。
     *
     * @param  string $sql 已完成 {PREFIX} 替换的 SQL 文本
     * @return array<int,string> 去除注释与首尾空白后的非空语句列表
     */
    public static function splitSqlStatements($sql)
    {
        $statements = [];
        $buffer = '';
        $len = strlen($sql);
        $i = 0;

        $inSingle = false;      // '...'
        $inDouble = false;      // "..."
        $inBacktick = false;    // `...`
        $inLineComment = false; // -- 或 #
        $inBlockComment = false;// /* ... */
        $inExecComment = false; // /*! ... */（内容保留）

        while ($i < $len) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';
            $after = ($i + 2 < $len) ? $sql[$i + 2] : '';

            // 行注释：跳到行尾
            if ($inLineComment) {
                if ($ch === "\n" || $ch === "\r") {
                    $inLineComment = false;
                    $buffer .= $ch;
                }
                $i++;
                continue;
            }

            // 块注释：整段丢弃（含换行，避免残留空白拼接两条语句）
            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i += 2;
                    continue;
                }
                if ($ch === "\n" || $ch === "\r") {
                    $buffer .= $ch;
                }
                $i++;
                continue;
            }

            // 单引号字符串
            if ($inSingle) {
                $buffer .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $buffer .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === "'") {
                    if ($next === "'") {
                        $buffer .= $next;
                        $i += 2;
                        continue;
                    }
                    $inSingle = false;
                }
                $i++;
                continue;
            }

            // 双引号字符串
            if ($inDouble) {
                $buffer .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $buffer .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === '"') {
                    if ($next === '"') {
                        $buffer .= $next;
                        $i += 2;
                        continue;
                    }
                    $inDouble = false;
                }
                $i++;
                continue;
            }

            // 反引号标识符
            if ($inBacktick) {
                $buffer .= $ch;
                if ($ch === '`') {
                    $inBacktick = false;
                }
                $i++;
                continue;
            }

            // 可执行版本注释 /*! ... */：内容原样保留（含内部分号，不切分）
            if ($inExecComment) {
                if ($ch === '*' && $next === '/') {
                    $inExecComment = false;
                    $buffer .= '*/';
                    $i += 2;
                    continue;
                }
                $buffer .= $ch;
                $i++;
                continue;
            }

            // 顶层：进入各类结构
            if ($ch === "'") {
                $inSingle = true;
                $buffer .= $ch;
                $i++;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $buffer .= $ch;
                $i++;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                $buffer .= $ch;
                $i++;
                continue;
            }
            if ($ch === '-' && $next === '-') {
                // MySQL 约定：`--` 后需跟空白或行尾才构成注释
                if ($after === '' || $after === ' ' || $after === "\t" || $after === "\n" || $after === "\r") {
                    $inLineComment = true;
                    $i += 2;
                    continue;
                }
            }
            if ($ch === '#') {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                if ($after === '!') {
                    $inExecComment = true;
                    $buffer .= '/*!';
                    $i += 3;
                    continue;
                }
                $inBlockComment = true;
                $i += 2;
                continue;
            }
            if ($ch === ';') {
                $stmt = trim($buffer);
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buffer = '';
                $i++;
                continue;
            }

            $buffer .= $ch;
            $i++;
        }

        $tail = trim($buffer);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }

    /**
     * 下划线转驼峰（用于类名）
     */
    private function camelCase($name)
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $name)));
    }

    // ============================================================
    // 九、RBAC 权限节点同步
    // ============================================================

    /**
     * 同步插件声明的权限节点到 RBAC
     * @param string $name 插件名
     * @param array  $meta plugin.json 元数据
     */
    private function syncPluginPermissions($name, array $meta)
    {
        $perms = $meta['permissions'] ?? [];
        if (empty($perms) || !is_array($perms)) {
            return;
        }
        try {
            $roleModel = new AdminRoleModel();
            $roleModel->registerPluginPermissions($name, $perms);
        } catch (\Exception $e) {
            error_log("[QBCMS Plugin] syncPluginPermissions failed for {$name}: " . $e->getMessage());
        }
    }

    /**
     * 卸载时清理该插件在 RBAC 中注册的权限节点
     * @param string $name 插件名
     */
    private function clearPluginPermissions($name)
    {
        try {
            $roleModel = new AdminRoleModel();
            $roleModel->unregisterPluginPermissions($name);
        } catch (\Exception $e) {
            error_log("[QBCMS Plugin] clearPluginPermissions failed for {$name}: " . $e->getMessage());
        }
    }

    // ============================================================
    // 十、系统初始化钩子（框架启动时调用）
    // ============================================================

    /**
     * 系统启动时自动加载所有已启用插件的钩子
     * 在框架初始化完成后调用一次
     */
    public function boot()
    {
        $enabled = $this->getEnabled();
        foreach ($enabled as $name => $meta) {
            $pluginDir = $this->pluginDir . '/' . $name;

            // 加载 hooks.php
            $hooksFile = $pluginDir . '/hooks.php';
            if (is_file($hooksFile)) {
                require_once $hooksFile;
            }

            // 初始化 Plugin 类
            $pluginClass = $this->getPluginClass($name);
            if ($pluginClass && method_exists($pluginClass, 'boot')) {
                try {
                    $pluginClass->boot();
                } catch (\Exception $e) {
                    // 记录日志但不中断系统
                    error_log("[QBCMS Plugin] {$name} boot failed: " . $e->getMessage());
                }
            }

            // 收取插件声明的模型与模板标签（动态内容模型断点兑现）
            if ($pluginClass) {
                try {
                    self::registerPluginExtensions($name, $pluginClass);
                } catch (\Throwable $e) {
                    // 单个插件的扩展声明异常不中断其它插件与系统启动
                    error_log("[QBCMS Plugin] {$name} extensions failed: " . $e->getMessage());
                }
            }
        }
    }

    // ============================================================
    // 十一、插件声明的模型与模板标签接入（动态内容模型 / 字段引擎）
    // ============================================================

    /**
     * 收取插件声明的模型与模板标签
     *
     * 兑现 Plugin::getModels() / Plugin::getTemplateTags() 两个此前无消费点的断点：
     *   - 模型：交给 ModelRegistry 以运行期来源登记，之后即可用 DynamicModel 读写；
     *   - 标签：通过 View::registerTag() 注册回调，回调转发到插件声明的标签类方法，
     *           并把标签定义同步登记到 ModelRegistry（供标签手册/生成器消费）。
     *
     * 设计为静态方法：PluginManager 构造函数会连库并 ensureTable()，
     * 静态化后验证台可在不构造 PluginManager 的前提下直接驱动本方法。
     *
     * 容错原则：任一插件声明非法只记日志并跳过，绝不中断系统启动。
     *
     * @param  string $name        插件目录名
     * @param  object $pluginClass 插件主类实例
     * @return array{models:array<int,string>,tags:array<int,string>} 已成功登记的名称
     */
    public static function registerPluginExtensions($name, $pluginClass)
    {
        $registered = ['models' => [], 'tags' => []];

        if (!is_object($pluginClass)) {
            return $registered;
        }

        // ---- 1. 模型定义 ----
        if (method_exists($pluginClass, 'getModels')) {
            $models = null;
            try {
                $models = $pluginClass->getModels();
            } catch (\Throwable $e) {
                error_log("[QBCMS Plugin] {$name} getModels failed: " . $e->getMessage());
            }

            if (is_array($models)) {
                $registry = ModelRegistry::instance();
                foreach ($models as $modelName => $modelDef) {
                    if (!is_array($modelDef)) {
                        continue;
                    }
                    $def = self::normalizePluginModelDef((string)$name, (string)$modelName, $modelDef);
                    try {
                        if ($registry->register($def, ModelRegistry::SOURCE_RUNTIME)) {
                            $registered['models'][] = $def['name'];
                        }
                    } catch (\InvalidArgumentException $e) {
                        error_log("[QBCMS Plugin] {$name} model '{$modelName}' rejected: " . $e->getMessage());
                    } catch (\Throwable $e) {
                        error_log("[QBCMS Plugin] {$name} model '{$modelName}' failed: " . $e->getMessage());
                    }
                }
            }
        }

        // ---- 2. 模板标签定义 ----
        if (method_exists($pluginClass, 'getTemplateTags')) {
            $tags = null;
            try {
                $tags = $pluginClass->getTemplateTags();
            } catch (\Throwable $e) {
                error_log("[QBCMS Plugin] {$name} getTemplateTags failed: " . $e->getMessage());
            }

            if (is_array($tags)) {
                foreach ($tags as $tagName => $tagDef) {
                    if (!is_array($tagDef)) {
                        continue;
                    }
                    try {
                        if (self::registerPluginTemplateTag((string)$name, (string)$tagName, $tagDef)) {
                            $registered['tags'][] = (string)$tagName;
                        }
                    } catch (\Throwable $e) {
                        error_log("[QBCMS Plugin] {$name} tag '{$tagName}' failed: " . $e->getMessage());
                    }
                }
            }
        }

        return $registered;
    }

    /**
     * 归一化插件模型定义
     *
     * 兼容两种声明形态：
     *   a) 完整定义：含 fields 键（数组），可自带 name/title/table/description 等；
     *   b) 字段映射：直接给出「字段名 => 字段定义」，此时以模型键作为 name/table/title。
     *
     * 统一补齐：is_system=false（插件模型非系统内置）、options.managed_by=plugin:{插件名}，
     * 便于后台识别模型来源并限制结构性改动。
     *
     * @param  string $pluginName 插件目录名
     * @param  string $modelName  模型键名
     * @param  array  $def        插件给出的定义
     * @return array
     */
    private static function normalizePluginModelDef($pluginName, $modelName, array $def)
    {
        $name = strtolower(trim($modelName));

        if (isset($def['fields']) && is_array($def['fields'])) {
            $out = $def;
            if (!isset($out['name']) || $out['name'] === '') {
                $out['name'] = $name;
            }
            if (!isset($out['table']) || $out['table'] === '') {
                $out['table'] = $out['name'];
            }
            if (!isset($out['title']) || $out['title'] === '') {
                $out['title'] = $out['name'];
            }
        } else {
            $out = [
                'name'   => $name,
                'title'  => $name,
                'table'  => $name,
                'fields' => $def,
            ];
        }

        $out['is_system'] = false;
        if (!isset($out['options']) || !is_array($out['options'])) {
            $out['options'] = [];
        }
        $out['options']['managed_by'] = 'plugin:' . $pluginName;

        return $out;
    }

    /**
     * 注册单个插件模板标签
     *
     * @param  string $pluginName 插件目录名
     * @param  string $tag        标签名（不含 qbcms: 前缀）
     * @param  array  $def        ['class'=>'XxxTag','method'=>'parse','meta'=>[...]]
     * @return bool 是否注册成功
     */
    private static function registerPluginTemplateTag($pluginName, $tag, array $def)
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $tag)) {
            error_log("[QBCMS Plugin] {$pluginName} tag name invalid: {$tag}");
            return false;
        }

        if (empty($def['class'])) {
            error_log("[QBCMS Plugin] {$pluginName} tag '{$tag}' missing class");
            return false;
        }

        $fqcn = self::resolvePluginTagClass($pluginName, (string)$def['class']);
        if ($fqcn === null) {
            error_log("[QBCMS Plugin] {$pluginName} tag '{$tag}' class not found: " . (string)$def['class']);
            return false;
        }

        $method = isset($def['method']) && $def['method'] !== '' ? (string)$def['method'] : 'parse';

        // View 层可能未加载（如纯 CLI/安装场景），此时只登记元数据不注册回调
        if (!class_exists('\\qbcms\\Core\\View')) {
            error_log("[QBCMS Plugin] {$pluginName} tag '{$tag}' skipped: View unavailable");
            return false;
        }

        $fq = '\\' . $fqcn;
        View::registerTag($tag, function ($content, $attrs, $data) use ($fq, $method) {
            if (!isset(self::$pluginTagInstances[$fq])) {
                self::$pluginTagInstances[$fq] = new $fq();
            }
            $handler = self::$pluginTagInstances[$fq];
            if (!method_exists($handler, $method)) {
                return $content;
            }
            $output = $handler->{$method}($content, $attrs, $data);
            return is_string($output) ? $output : $content;
        });

        // 元数据（标签手册数据源）
        if (isset($def['meta']) && is_array($def['meta'])) {
            View::registerTagMeta($tag, $def['meta']);
        }

        // 同步登记到模型注册中心（供后续统一消费/生成）
        ModelRegistry::instance()->registerTemplateTag($tag, $def, ModelRegistry::SOURCE_RUNTIME);

        return true;
    }

    /**
     * 解析插件标签类
     *
     * 依次尝试：
     *   1. \qbcms\Plugin\{Camel}\{Class}
     *   2. \qbcms\Plugin\{Camel}\Tags\{Class}
     *   3. \qbcms\Plugin\{Camel}\tag\{Class}
     *   4. 裸类名 / 自带命名空间（以 \ 开头时直接判定）
     * 前三种均未命中时，交给 PluginClassLoader 定位文件后再次判定。
     *
     * @param  string $pluginName 插件目录名
     * @param  string $class      插件声明的类名
     * @return string|null 命中返回去前导反斜杠的完整类名；未命中返回 null
     */
    private static function resolvePluginTagClass($pluginName, $class)
    {
        $class = trim($class);
        if ($class === '') {
            return null;
        }

        // 已带命名空间：直接判定
        if ($class[0] === '\\') {
            return class_exists($class) ? ltrim($class, '\\') : null;
        }

        $camel = self::pluginCamelName($pluginName);
        $candidates = [
            '\\qbcms\\Plugin\\' . $camel . '\\' . $class,
            '\\qbcms\\Plugin\\' . $camel . '\\Tags\\' . $class,
            '\\qbcms\\Plugin\\' . $camel . '\\tag\\' . $class,
            '\\' . $class,
        ];

        foreach ($candidates as $candidate) {
            if (class_exists($candidate)) {
                return ltrim($candidate, '\\');
            }
        }

        // 兜底：由插件类解析器定位文件，加载后再判定一次
        $file = PluginClassLoader::resolve('qbcms/Plugin/' . $camel . '/' . $class);
        if ($file !== null) {
            require_once $file;
            foreach ($candidates as $candidate) {
                if (class_exists($candidate)) {
                    return ltrim($candidate, '\\');
                }
            }
        }

        return null;
    }

    /**
     * 插件目录名转驼峰类名片段（editor_tinymce → EditorTinymce）
     *
     * @param  string $name
     * @return string
     */
    private static function pluginCamelName($name)
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', (string)$name)));
    }

    /**
     * 获取插件后台菜单（供后台菜单系统调用）
     */
    public function getAdminMenus()
    {
        $enabled = $this->getEnabled();
        $menus = [];

        foreach ($enabled as $name => $meta) {
            $pluginClass = $this->getPluginClass($name);
            if ($pluginClass && method_exists($pluginClass, 'adminMenus')) {
                $pluginMenus = $pluginClass->adminMenus();
                if (is_array($pluginMenus)) {
                    $menus[$name] = [
                        'title' => $meta['title'],
                        'icon'  => $meta['icon'] ?? '&#128248;',
                        'items' => $pluginMenus
                    ];
                }
            }
        }

        return $menus;
    }

    /**
     * 获取插件前台路由（供路由系统调用）
     */
    public function getRoutes()
    {
        $enabled = $this->getEnabled();
        $routes = [];

        foreach ($enabled as $name => $meta) {
            $pluginClass = $this->getPluginClass($name);
            if ($pluginClass && method_exists($pluginClass, 'routes')) {
                $pluginRoutes = $pluginClass->routes();
                if (is_array($pluginRoutes)) {
                    foreach ($pluginRoutes as $route) {
                        if (!is_array($route)) {
                            continue;
                        }
                        // 附加插件目录名，供 Router 定位插件控制器
                        $route['plugin'] = $name;
                        $routes[] = $route;
                    }
                }
            }
        }

        return $routes;
    }
}
