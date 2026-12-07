<?php
/**
 * Plugin 基类
 * 所有插件的主类必须继承此类
 *
 * 子类命名空间约定：\qbcms\Plugin\{CamelCaseName}\Plugin
 * 文件位置：app/plugins/{name}/Plugin.php
 */
namespace qbcms\Core;

abstract class Plugin
{
    /** @var string 插件目录名 */
    protected $name = '';

    /** @var array 插件元数据 */
    protected $meta = [];

    /** @var array 配置项 */
    protected $config = [];

    /**
     * 获取插件元数据（从 plugin.json）
     * @return array
     */
    public function getMeta()
    {
        if (empty($this->meta)) {
            $jsonFile = $this->getPluginDir() . '/plugin.json';
            if (is_file($jsonFile)) {
                $this->meta = json_decode(file_get_contents($jsonFile), true) ?: [];
            }
        }
        return $this->meta;
    }

    /**
     * 获取插件目录
     */
    protected function getPluginDir()
    {
        return APP_PATH . '/plugins/' . $this->getName();
    }

    /**
     * 获取插件名称
     */
    public function getName()
    {
        if (empty($this->name)) {
            $class = get_class($this);
            $parts = explode('\\', $class);
            // 从命名空间推断插件名
            $this->name = $this->snakeCase(end($parts));
        }
        return $this->name;
    }

    /**
     * 驼峰转下划线
     */
    private function snakeCase($str)
    {
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $str));
    }

    /**
     * 获取配置项
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public function config($key = null, $default = null)
    {
        if (empty($this->config)) {
            $this->loadConfig();
        }
        if ($key === null) {
            return $this->config;
        }
        return $this->config[$key] ?? $default;
    }

    /**
     * 设置配置项
     */
    public function setConfig($key, $value)
    {
        if (empty($this->config)) {
            $this->loadConfig();
        }
        $this->config[$key] = $value;
        $this->saveConfig();
    }

    /**
     * 从数据库加载配置
     */
    private function loadConfig()
    {
        $db = Database::getInstance();
        $table = $db->table('plugins');
        $row = $db->fetch("SELECT config FROM {$table} WHERE name = ?", [$this->getName()]);
        $this->config = $row && $row['config'] ? json_decode($row['config'], true) : [];
    }

    /**
     * 保存配置到数据库
     */
    private function saveConfig()
    {
        $db = Database::getInstance();
        $table = $db->table('plugins');
        $db->exec(
            "UPDATE {$table} SET config = ? WHERE name = ?",
            [json_encode($this->config, JSON_UNESCAPED_UNICODE), $this->getName()]
        );
    }

    // ============================================================
    // 生命周期钩子（子类按需重写）
    // ============================================================

    /**
     * 安装时调用（数据库表已创建后）
     */
    public function install()
    {
        // 默认空实现
    }

    /**
     * 卸载时调用（删表之前）
     * @param bool $keepData 是否保留数据
     */
    public function uninstall($keepData = false)
    {
        // 默认空实现
    }

    /**
     * 启用时调用
     */
    public function enable()
    {
        // 默认空实现
    }

    /**
     * 停用时调用
     */
    public function disable()
    {
        // 默认空实现
    }

    /**
     * 升级时调用
     * @param string $oldVersion 旧版本
     * @param string $newVersion 新版本
     */
    public function upgrade($oldVersion, $newVersion)
    {
        // 默认空实现
    }

    /**
     * 系统启动时调用（boot 阶段）
     */
    public function boot()
    {
        // 默认空实现
    }

    // ============================================================
    // 可选扩展接口（子类按需实现）
    // ============================================================

    /**
     * 返回后台菜单配置
     *
     * 系统统一把这些菜单挂到左侧「应用中心 → 官方应用」分组内，不再为每个插件生成一级菜单；
     * 「官方应用」固定为分组首项，插件菜单按启用顺序追加在其后。控制器名与权限键保持原样。
     * 格式：[['title' => '产品列表', 'controller' => 'Product', 'action' => 'index', 'perm' => 'plugin.x.list', 'icon' => 'icon-list']]
     * @return array
     */
    public function adminMenus()
    {
        return [];
    }

    /**
     * 返回前台路由配置
     * 格式：[['pattern' => '/product/([0-9]+)', 'controller' => 'Product', 'action' => 'detail']]
     * @return array
     */
    public function routes()
    {
        return [];
    }

    /**
     * 返回模型定义（用于字段自定义）
     * 格式：['product' => ['title' => ['type' => 'text', 'label' => '名称']]]
     * @return array
     */
    public function getModels()
    {
        return [];
    }

    /**
     * 返回模板标签定义
     * 格式：['product' => ['class' => 'ProductTag', 'method' => 'parse']]
     * @return array
     */
    public function getTemplateTags()
    {
        return [];
    }
}
