<?php
/**
 * 插件管理后台控制器
 * 路由：admin.php?c=Plugin&a=index
 *
 * 后台消息传递方式：redirect(admin_url('Plugin', 'index') . '&success=' . urlencode($msg))
 */
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\PluginManager;

class PluginController extends Controller
{
    /** @var PluginManager */
    private $manager;

    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
        $this->manager = new PluginManager();
    }

    /**
     * 应用中心首页
     * Tab：installed / available / upload
     */
    public function index()
    {
        if (!$this->hasPermission('plugin')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限访问应用中心'));
        }

        $tab = input('tab', 'list', 'get');
        $plugins = [];

        if ($tab === 'list' || $tab === 'installed' || $tab === 'available') {
            // 获取已安装插件
            $installedPlugins = $this->manager->getInstalled();

            if ($tab === 'list') {
                // 插件列表：展示全部（已安装 + 可安装）
                $allPlugins = $this->manager->scan();
                $plugins = [];

                // 先添加已安装的
                foreach ($installedPlugins as $name => $meta) {
                    $meta['installed'] = true;
                    $plugins[$name] = $meta;
                }

                // 再添加未安装的
                foreach ($allPlugins as $name => $meta) {
                    if (!isset($plugins[$name])) {
                        $meta['installed'] = false;
                        $meta['enabled'] = false;
                        $plugins[$name] = $meta;
                    }
                }
            } elseif ($tab === 'installed') {
                $plugins = $installedPlugins;
            } else { // available
                $allPlugins = $this->manager->scan();
                foreach ($allPlugins as $name => $meta) {
                    if (!isset($installedPlugins[$name])) {
                        $meta['installed'] = false;
                        $meta['enabled'] = false;
                        $plugins[$name] = $meta;
                    }
                }
            }
        }

        $this->adminDisplay('plugin/index', [
            'tab'     => $tab,
            'plugins' => $plugins,
            'admin'   => $this->getAdmin(),
            'success' => input('success', '', 'get'),
            'error'   => input('error', '', 'get'),
        ]);
    }

    /**
     * 安装插件
     */
    public function install()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限安装插件'));
        }

        // M3 修复：状态变更统一 POST + CSRF 校验
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }

        $name = input('name', '', 'post');
        if (empty($name)) {
            redirect(admin_url('Plugin', 'index', ['tab' => 'available']) . '&error=' . urlencode('插件名称不能为空'));
        }

        $result = $this->manager->install($name);
        if ($result['success']) {
            redirect(admin_url('Plugin', 'index', ['tab' => 'installed']) . '&success=' . urlencode($result['message']));
        } else {
            redirect(admin_url('Plugin', 'index', ['tab' => 'available']) . '&error=' . urlencode($result['message']));
        }
    }

    /**
     * 启用插件
     */
    public function enable()
    {
        if (!$this->hasPermission('plugin.enable')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限启用插件'));
        }

        // M3 修复：状态变更统一 POST + CSRF 校验
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }

        $name = input('name', '', 'post');
        if (empty($name)) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('插件名称不能为空'));
        }

        $result = $this->manager->enable($name);
        redirect(admin_url('Plugin', 'index') . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
    }

    /**
     * 停用插件
     */
    public function disable()
    {
        if (!$this->hasPermission('plugin.disable')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限停用插件'));
        }

        // M3 修复：状态变更统一 POST + CSRF 校验
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }

        $name = input('name', '', 'post');
        if (empty($name)) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('插件名称不能为空'));
        }

        $result = $this->manager->disable($name);
        redirect(admin_url('Plugin', 'index') . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
    }

    /**
     * 卸载插件
     */
    public function uninstall()
    {
        if (!$this->hasPermission('plugin.uninstall')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限卸载插件'));
        }

        // POST 提交：执行卸载（需 CSRF 校验）
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $name = input('name', '', 'post');
            $keep = input('keep', '0', 'post');

            if (empty($name)) {
                redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('插件名称不能为空'));
            }

            // CSRF 校验（依赖 inject_csrf_js 自动注入的 _token）
            if (!csrf_verify()) {
                redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
            }

            $result = $this->manager->uninstall($name, $keep === '1');
            redirect(admin_url('Plugin', 'index') . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
        }

        // GET 请求：展示二次确认页面
        $name = input('name', '', 'get');
        $keep = input('keep', '0', 'get');

        if (empty($name)) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('插件名称不能为空'));
        }

        $meta = $this->manager->get($name);
        $this->adminDisplay('plugin/uninstall', [
            'plugin' => $meta,
            'keep'   => $keep,
            'admin'  => $this->getAdmin(),
        ]);
    }

    /**
     * 升级插件
     */
    public function upgrade()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限升级插件'));
        }

        // M3 修复：状态变更统一 POST + CSRF 校验
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }

        $name = input('name', '', 'post');
        if (empty($name)) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('插件名称不能为空'));
        }

        $result = $this->manager->upgrade($name);
        redirect(admin_url('Plugin', 'index') . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
    }

    /**
     * 上传 ZIP 安装
     */
    public function upload()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限上传安装插件'));
        }

        if (!isset($_FILES['plugin_zip'])) {
            redirect(admin_url('Plugin', 'index', ['tab' => 'upload']) . '&error=' . urlencode('请选择插件 ZIP 包'));
        }

        $file = $_FILES['plugin_zip'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            redirect(admin_url('Plugin', 'index', ['tab' => 'upload']) . '&error=' . urlencode('文件上传失败 (code: ' . $file['error'] . ')'));
        }

        if (!class_exists('ZipArchive')) {
            redirect(admin_url('Plugin', 'index', ['tab' => 'upload']) . '&error=' . urlencode('服务器未安装 ZipArchive 扩展'));
        }

        // 临时目录
        $tmpDir = sys_get_temp_dir() . '/qbcms_plugin_' . uniqid();
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }

        $zipPath = $tmpDir . '/' . $file['name'];
        move_uploaded_file($file['tmp_name'], $zipPath);

        $result = $this->manager->installFromZip($zipPath);

        // 清理临时文件
        if (is_file($zipPath)) {
            @unlink($zipPath);
        }
        if (is_dir($tmpDir)) {
            @rmdir($tmpDir);
        }

        if ($result['success']) {
            redirect(admin_url('Plugin', 'index', ['tab' => 'installed']) . '&success=' . urlencode($result['message']));
        } else {
            redirect(admin_url('Plugin', 'index', ['tab' => 'upload']) . '&error=' . urlencode($result['message']));
        }
    }

    /**
     * 配置插件
     */
    public function config()
    {
        if (!$this->hasPermission('plugin.config')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限配置插件'));
        }

        $name = input('name', '', 'get');
        $meta = $this->manager->get($name);

        if (!$meta || !$meta['installed']) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('插件不存在或未安装'));
        }

        $this->adminDisplay('plugin/config', [
            'plugin'  => $meta,
            'admin'   => $this->getAdmin(),
        ]);
    }
}
