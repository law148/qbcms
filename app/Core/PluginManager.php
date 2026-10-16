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

        // 必填字段校验
        $required = ['name', 'title', 'version'];
        foreach ($required as $field) {
            if (empty($meta[$field])) {
                return null;
            }
        }

        // 默认值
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
        $this->hook->removeAll('plugin.' . $name . '.*');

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
     * 升级插件（更新版本）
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
        $pluginClass = $this->getPluginClass($name);

        // 调用 upgrade 钩子
        if ($pluginClass && method_exists($pluginClass, 'upgrade')) {
            try {
                $pluginClass->upgrade($oldVersion, $newVersion);
            } catch (\Exception $e) {
                return ['success' => false, 'message' => "升级钩子失败: " . $e->getMessage()];
            }
        }

        // 执行 upgrade.sql（如有）
        $upgradeFile = $pluginDir . '/upgrade.sql';
        if (is_file($upgradeFile)) {
            $sqlResult = $this->runSqlFile($upgradeFile);
            if (!$sqlResult['success']) {
                return ['success' => false, 'message' => "升级 SQL 执行失败: " . $sqlResult['message']];
            }
        }

        // 更新版本号
        $this->db->exec(
            "UPDATE {$this->table} SET version = ? WHERE name = ?",
            [$newVersion, $name]
        );

        $this->pluginsCache = null;

        return ['success' => true, 'message' => "插件 {$name} 已从 v{$oldVersion} 升级至 v{$newVersion}"];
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
        if (!class_exists('ZipArchive')) {
            return ['success' => false, 'message' => '服务器未安装 ZipArchive 扩展，无法解压'];
        }

        if (!is_file($zipPath)) {
            return ['success' => false, 'message' => 'ZIP 文件不存在'];
        }

        $zip = new \ZipArchive();
        $openResult = $zip->open($zipPath);
        if ($openResult !== true) {
            return ['success' => false, 'message' => "ZIP 文件打开失败 (code: {$openResult})"];
        }

        // 检查 ZIP 根目录是否只有一个文件夹（标准插件包格式）
        $firstItem = $zip->getNameIndex(0);
        if (strpos($firstItem, '/') === false) {
            $zip->close();
            return ['success' => false, 'message' => 'ZIP 包格式不正确：缺少根目录文件夹'];
        }

        $rootDir = explode('/', $firstItem)[0];
        if ($rootDir === '' || $rootDir[0] === '.') {
            $zip->close();
            return ['success' => false, 'message' => 'ZIP 包根目录名称无效'];
        }

        // 检查 plugin.json 是否存在
        $jsonIndex = $zip->locateName($rootDir . '/plugin.json');
        if ($jsonIndex === false) {
            $zip->close();
            return ['success' => false, 'message' => 'ZIP 包中缺少 plugin.json'];
        }

        // M4 修复：校验所有 ZIP 条目路径，防止 Zip Slip（路径穿越）
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (strpos($name, '\\') !== false || strpos($name, '..') !== false
                || preg_match('#(^|/)\.\.(/|$)#', $name) || preg_match('#^[A-Za-z]:#', $name)) {
                $zip->close();
                return ['success' => false, 'message' => "ZIP 包含非法路径条目：{$name}"];
            }
        }

        // P5-1：哈希白名单校验（官方发布包预置 data/plugin_hashes.json，不接受运行时自动信任）
        $zipHash = hash_file('sha256', $zipPath);
        $whitelistPath = ROOT_PATH . '/data/plugin_hashes.json';
        $inWhitelist = false;
        if (file_exists($whitelistPath)) {
            $whitelist = json_decode(file_get_contents($whitelistPath), true) ?: [];
            if (isset($whitelist[$rootDir]) && $whitelist[$rootDir] === $zipHash) {
                $inWhitelist = true;
            }
        }

        // P5-2：官方签名校验（plugin.sign + 公钥验证）
        // M3 修复：签名强制化——未配置公钥环境时拒绝 ZIP 安装，不再"无签名即跳过"
        $signatureValid = false;
        $signIndex = $zip->locateName($rootDir . '/plugin.sign');
        if ($signIndex !== false) {
            $signature = base64_decode($zip->getFromIndex($signIndex));
            $pluginJson = $zip->getFromName($rootDir . '/plugin.json');
            $pluginPhp  = $zip->getFromName($rootDir . '/Plugin.php');
            if ($pluginJson === false || $pluginPhp === false) {
                $zip->close();
                return ['success' => false, 'message' => '签名校验失败：plugin.json 或 Plugin.php 无法读取'];
            }
            $data = hash('sha256', $pluginJson . $pluginPhp);
            $pubKeyPath = ROOT_PATH . '/app/Core/Keys/plugin_public.pem';
            if (!file_exists($pubKeyPath)) {
                $zip->close();
                return ['success' => false, 'message' => '签名环境未配置（缺少公钥文件），禁止通过 ZIP 安装插件；请通过官方插件市场安装或由管理员手动复制'];
            }
            $pubKey = file_get_contents($pubKeyPath);
            if (openssl_verify($data, $signature, $pubKey, 'SHA256') !== 1) {
                $zip->close();
                return ['success' => false, 'message' => '插件签名验证失败，可能已被篡改。'];
            }
            $signatureValid = true;
        }

        // M3 修复：白名单哈希与有效签名至少满足其一，否则拒绝安装
        if (!$inWhitelist && !$signatureValid) {
            $zip->close();
            return ['success' => false, 'message' => '插件未通过安全校验（不在官方白名单且缺少有效签名），禁止 ZIP 安装'];
        }

        // 解压到插件目录
        $extractDir = $this->pluginDir;
        if (!is_dir($extractDir)) {
            @mkdir($extractDir, 0755, true);
        }

        // 检查目标目录是否已存在
        $targetDir = $extractDir . '/' . $rootDir;
        if (is_dir($targetDir)) {
            $zip->close();
            return ['success' => false, 'message' => "插件 {$rootDir} 已存在，请先卸载旧版本"];
        }

        $zip->extractTo($extractDir);
        $zip->close();

        // 执行安装
        return $this->install($rootDir);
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

        try {
            // 替换表前缀占位符 {PREFIX} → 实际前缀
            $prefix = defined('DB_PREFIX') ? DB_PREFIX : 'qbcms_';
            $sql = str_replace('{PREFIX}', $prefix, $sql);

            // 分号分割多语句（简单处理，不支持含分号的字符串）
            $statements = array_filter(array_map('trim', explode(';', $sql)));
            foreach ($statements as $stmt) {
                if ($stmt === '') {
                    continue;
                }
                $this->db->exec($stmt);
            }
            return ['success' => true, 'message' => 'SQL 执行成功'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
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
        }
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
                    $routes = array_merge($routes, $pluginRoutes);
                }
            }
        }

        return $routes;
    }
}
