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
use qbcms\Core\PluginChannel;
use qbcms\Core\ThemeManager;
use qbcms\Core\ThemeChannel;
use qbcms\Core\Log;
use model\SettingsModel;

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

        // 两级导航：type = plugin | theme（一级入口），tab = list | installed | market | upload（二级）
        $type = (string)input('type', '', 'get');
        $tab  = (string)input('tab', 'list', 'get');
        // 兼容历史扁平入口：?tab=themes 一律视为「主题 → 列表」
        if ($tab === 'themes') {
            $tab = 'list';
            if ($type === '') {
                $type = 'theme';
            }
        }
        if ($type !== 'theme') {
            $type = 'plugin';
        }
        if (!in_array($tab, ['list', 'installed', 'market', 'upload'], true)) {
            $tab = 'list';
        }

        $channel = new PluginChannel();
        $installed = $this->manager->getInstalled();
        $disk = $this->manager->scan();

        // 远端清单：读缓存，不在此处联网（联网由「立即检查」显式触发，避免每次进页面都拉外网）
        $remote = [];
        $remoteChecked = false;
        try {
            $remote = $channel->getRemotePlugins();
            $remoteChecked = $channel->getCachedCheckTime() > 0;
        } catch (\Throwable $e) {
            // 远端不可用/未配置时，列表回退为纯本地视图
            $remote = [];
        }

        // 三方合并：远端清单 + 已安装 + 本地磁盘 → 可安装 / 可升级 / 已最新 标注
        $plugins = PluginChannel::mergeStatus($remote, $installed, $disk);

        // 第三方插件的作者以市场投稿记录为准，避免安装包清单作者与投稿会员两套口径。
        if (class_exists('\\plugin\\market\\core\\MarketSubmission')) {
            foreach ($plugins as $pluginName => &$pluginRow) {
                if (!empty($pluginRow['official'])) {
                    continue;
                }
                try {
                    $submission = \plugin\market\core\MarketSubmission::submissionFor('plugin', (string)$pluginName);
                    if ($submission) {
                        $pluginRow['author'] = \plugin\market\core\MarketSubmission::displayAuthor(
                            $submission,
                            (string)($pluginRow['author'] ?? '')
                        );
                    }
                } catch (\Throwable $e) {
                    // 投稿记录不可用时保留清单作者，不影响应用中心
                }
            }
            unset($pluginRow);
        }

        // Tab 过滤：list（全部）/ installed（已安装）/ market（远端可安装或可升级）
        if ($tab === 'installed') {
            $plugins = array_filter($plugins, function ($p) {
                return !empty($p['installed']);
            });
        } elseif ($tab === 'market') {
            $plugins = array_filter($plugins, function ($p) {
                return in_array($p['remote_status'], ['installable', 'upgradable'], true);
            });
        }

        // 其余标记：沿用既有 has_upgrade（磁盘版本 > 已安装版本）语义，已由 mergeStatus 计算
        $checkTime = $channel->getCachedCheckTime();

        // 主题分发：模板目录扫描 + 当前启用主题（安装/卸载在「主题」Tab，启用仍在系统设置）
        $themeManager = new ThemeManager();
        $localThemes = $themeManager->getThemes();
        // 「已安装」= 带 theme.json 的主题（即经应用中心安装的），与「列表」区分
        $themeInstalled = array_values(array_filter($localThemes, function ($t) {
            return !empty($t['has_manifest']);
        }));

        // 主题在线通道：读缓存清单并与本地合并，标注可安装 / 可升级
        $themeChannel = new ThemeChannel();
        $themeRemote = [];
        try {
            $themeRemote = $themeChannel->getRemoteThemes();
        } catch (\Throwable $e) {
            $themeRemote = [];
        }
        $themes = ThemeChannel::mergeStatus($themeRemote, $localThemes);
        // 标注哪些主题带可配置项（theme.json settings），用于列表「配置」按钮
        foreach ($themes as &$themeRow) {
            $themeRow['has_settings'] = ($themeManager->getSettingsSchema($themeRow['name']) !== []);
        }
        unset($themeRow);
        $themeCheckTime = $themeChannel->getCachedCheckTime();

        $this->adminDisplay('plugin/index', [
            'tab'     => $tab,
            'plugins' => $plugins,
            'type'    => $type,
            'themes'  => $themes,
            'themeRemoteCount'   => count($themeRemote),
            'themeLastCheck'     => $themeCheckTime > 0 ? date('Y-m-d H:i', $themeCheckTime) : '从未检查',
            'themeChannelConfigured' => $themeChannel->isConfigured(),
            'themeInstalled' => $themeInstalled,
            'currentTheme' => (string)site_config('template', 'default'),
            'themeWhitelistCount' => count(ThemeManager::getWhitelist()),
            'admin'   => $this->getAdmin(),
            'success' => input('success', '', 'get'),
            'error'   => input('error', '', 'get'),
            // 分发通道状态：开发者模式开关 + 官方白名单条目数
            'devMode'       => PluginManager::isDeveloperMode(),
            'devModeByConst'=> defined('PLUGIN_DEV_MODE'),
            'whitelistCount'=> count(PluginManager::getWhitelist()),
            // 在线通道状态：接口地址 / 是否启用 / 上次检查 / 远端插件数 / zip 扩展
            'sourceUrl'         => $channel->getSourceUrl(),
            'defaultSource'     => PluginChannel::DEFAULT_SOURCE_URL,
            'channelConfigured' => $channel->isConfigured(),
            'remoteChecked'     => $remoteChecked,
            'lastCheck'         => $checkTime > 0 ? date('Y-m-d H:i', $checkTime) : '从未检查',
            'remoteCount'       => count($remote),
            'zipEnabled'        => class_exists('\\ZipArchive'),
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
     * 开关开发者模式（分发通道 · 阶段0 欠账收口）
     *
     * 用途：本地/离线手工安装插件（无官方白名单哈希、无有效签名的 ZIP，或本地目录安装）。
     * 约束：仅 POST + CSRF；需 plugin.install 权限；开启/关闭均在插件列表页二次确认。
     * 说明：config.php 定义 PLUGIN_DEV_MODE 常量时，界面开关不可覆盖常量，仅作展示。
     */
    public function devMode()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限开关开发者模式'));
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }

        if (defined('PLUGIN_DEV_MODE')) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('config.php 已定义 PLUGIN_DEV_MODE 常量，界面开关不生效，请改为修改配置文件'));
        }

        $enable = input('enable', '0', 'post') === '1';
        PluginManager::setDeveloperMode($enable);

        $msg = $enable
            ? '已开启开发者模式：允许安装未登记白名单且无有效签名的插件 ZIP，请在安装完成后及时关闭'
            : '已关闭开发者模式：ZIP 安装恢复为“官方白名单哈希 / 有效签名”双通道校验';
        redirect(admin_url('Plugin', 'index') . '&success=' . urlencode($msg));
    }

    /**
     * 保存插件接口地址（AJAX）
     *
     * 语义：留空即关闭在线通道（仅本地安装）。校验与核心更新源一致（仅 http/https）。
     * 与 Update::saveSource 同风格：权限守卫 + 记操作日志，不改动插件数据。
     */
    public function saveSource()
    {
        if (!$this->hasPermission('plugin.install')) {
            $this->json(['success' => false, 'message' => '无权限配置插件接口'], 403);
        }

        $url = (string)input('url', '', 'post');
        $channel = new PluginChannel();
        if (!$channel->setSourceUrl($url)) {
            $this->json(['success' => false, 'message' => '插件接口地址格式无效（仅支持 http/https）']);
        }

        Log::record('plugin', 'source', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '', ['url' => $url], 'success');

        $this->json([
            'success' => true,
            'message' => ($url === '') ? '已保存：接口地址留空，已关闭在线通道（仅本地安装）' : '插件接口地址已保存',
        ]);
    }

    /**
     * 立即检查远端插件清单（AJAX，强制刷新）
     *
     * 与 Update::check 同口径：仅校验权限、不要求 CSRF（只读刷新 + 写检测缓存）。
     */
    public function checkRemote()
    {
        if (!$this->hasPermission('plugin')) {
            $this->json(['success' => false, 'message' => '无权限执行该操作'], 403);
        }

        $channel = new PluginChannel();
        if (!$channel->isConfigured()) {
            $this->json(['success' => false, 'message' => '在线通道已关闭（接口地址为空），当前仅支持本地安装']);
        }

        $result = $channel->check(true);
        if (empty($result['success'])) {
            $this->json(['success' => false, 'message' => $result['message']]);
        }

        Log::record('plugin', 'check', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '', null, 'success: ' . $result['message']);

        $this->json(['success' => true, 'message' => $result['message']]);
    }

    /**
     * 合并检查：一次同时刷新插件与主题的远端清单（应用中心顶部按钮）
     *
     * 两条通道各自保留节流缓存与强制刷新语义；任一路失败不影响另一路结果，
     * 返回分通道状态供前端展示「远端插件 N / 远端主题 M」。
     */
    public function checkAllRemote()
    {
        if (!$this->hasPermission('plugin')) {
            $this->json(['success' => false, 'message' => '无权限执行该操作'], 403);
        }

        $plugin = ['success' => false, 'message' => '', 'count' => 0];
        $theme  = ['success' => false, 'message' => '', 'count' => 0];

        try {
            $pc = new PluginChannel();
            if (!$pc->isConfigured()) {
                $plugin['message'] = '插件通道未启用';
            } else {
                $res = $pc->check(true);
                $plugin['success'] = !empty($res['success']);
                $plugin['message'] = (string)$res['message'];
                if ($plugin['success']) {
                    $plugin['count'] = count($pc->normalizeRemote($res['data']));
                }
            }
        } catch (\Throwable $e) {
            $plugin['message'] = '插件检查异常：' . $e->getMessage();
        }

        try {
            $tc = new ThemeChannel();
            if (!$tc->isConfigured()) {
                $theme['message'] = '主题通道未启用';
            } else {
                $res = $tc->check(true);
                $theme['success'] = !empty($res['success']);
                $theme['message'] = (string)$res['message'];
                if ($theme['success']) {
                    $theme['count'] = count(ThemeChannel::normalizeRemote($res['data']));
                }
            }
        } catch (\Throwable $e) {
            $theme['message'] = '主题检查异常：' . $e->getMessage();
        }

        $parts = [];
        $parts[] = '插件：' . ($plugin['success'] ? ($plugin['count'] . ' 个可用') : $plugin['message']);
        $parts[] = '主题：' . ($theme['success'] ? ($theme['count'] . ' 个可用') : $theme['message']);
        $message = implode(' ｜ ', $parts);

        Log::record('plugin', 'check_all', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '', null, $message);

        $this->json([
            'success' => ($plugin['success'] || $theme['success']),
            'message' => $message,
            'plugin'  => $plugin,
            'theme'   => $theme,
        ]);
    }

    /**
     * 在线安装插件（下载 → 校验 → 走既有 ZIP 安装链路）
     */
    public function installOnline()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限在线安装插件'));
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index', ['tab' => 'market']) . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }

        $name = input('name', '', 'post');
        $version = input('version', '', 'post');
        if (empty($name)) {
            redirect(admin_url('Plugin', 'index', ['tab' => 'market']) . '&error=' . urlencode('插件名称不能为空'));
        }

        $channel = new PluginChannel();
        $result = $channel->installOnline($name, $version);

        Log::record('plugin', 'install_online', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '',
            ['name' => $name, 'version' => $version], ($result['success'] ? 'success' : 'failed') . ': ' . $result['message']);

        $targetTab = $result['success'] ? 'installed' : 'market';
        redirect(admin_url('Plugin', 'index', ['tab' => $targetTab]) . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
    }

    /**
     * 远端升级插件（下载 → 校验 → 走既有 ZIP 升级链路：备份/事务/失败还原）
     */
    public function upgradeOnline()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限在线升级插件'));
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }

        $name = input('name', '', 'post');
        $version = input('version', '', 'post');
        if (empty($name)) {
            redirect(admin_url('Plugin', 'index') . '&error=' . urlencode('插件名称不能为空'));
        }

        $channel = new PluginChannel();
        $result = $channel->upgradeOnline($name, $version);

        Log::record('plugin', 'upgrade_online', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '',
            ['name' => $name, 'version' => $version], ($result['success'] ? 'success' : 'failed') . ': ' . $result['message']);

        redirect(admin_url('Plugin', 'index') . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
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

    /**
     * 上传 ZIP 安装主题（应用中心 · 主题分发）
     *
     * 与插件上传同构：权限守卫 + POST/CSRF + ZipArchive 前置检查；
     * 安装成功后**不自动启用**，主题启用入口仍在「系统设置 → 主题」。
     */
    public function uploadTheme()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限上传安装主题'));
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'upload']) . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }

        if (!isset($_FILES['theme_zip'])) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'upload']) . '&error=' . urlencode('请选择主题 ZIP 包'));
        }

        $file = $_FILES['theme_zip'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'upload']) . '&error=' . urlencode('文件上传失败 (code: ' . $file['error'] . ')'));
        }

        if (!class_exists('ZipArchive')) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'upload']) . '&error=' . urlencode('服务器未安装 ZipArchive 扩展'));
        }

        $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'zip') {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'upload']) . '&error=' . urlencode('主题包必须是 .zip 文件'));
        }

        $tmpDir = sys_get_temp_dir() . '/qbcms_theme_' . uniqid();
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }
        $zipPath = $tmpDir . '/theme.zip';
        if (!move_uploaded_file($file['tmp_name'], $zipPath)) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'upload']) . '&error=' . urlencode('临时文件写入失败'));
        }

        $themeManager = new ThemeManager();
        $result = $themeManager->installFromZip($zipPath);

        if (is_file($zipPath)) {
            @unlink($zipPath);
        }
        if (is_dir($tmpDir)) {
            @rmdir($tmpDir);
        }

        Log::record('plugin', 'theme_install', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '',
            ['name' => (string)$file['name']], ($result['success'] ? 'success' : 'failed') . ': ' . $result['message']);

        $backTab = $result['success'] ? 'list' : 'upload';
        redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => $backTab])
            . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
    }

    /**
     * 卸载主题（应用中心 · 主题分发）
     *
     * 保护当前启用主题与内置主题；目录移入 data/backup/themes/ 便于回滚。
     */
    public function uninstallTheme()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限卸载主题'));
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']) . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }

        $name = input('name', '', 'post');
        if ($name === '') {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']) . '&error=' . urlencode('主题名不能为空'));
        }

        $themeManager = new ThemeManager();
        $result = $themeManager->uninstall($name);

        Log::record('plugin', 'theme_uninstall', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '',
            ['name' => $name], ($result['success'] ? 'success' : 'failed') . ': ' . $result['message']);

        redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list'])
            . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
    }

    /**
     * 启用主题（应用中心 · 直接切换当前主题）
     *
     * 与「系统设置 → 主题」写同一个 settings.template 键；切换后前台立即使用新主题。
     * 不涉及数据库结构变更。
     */
    public function themeEnable()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限启用主题'));
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']) . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }

        $name = (string)input('name', '', 'post');
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']) . '&error=' . urlencode('主题名不合法'));
        }

        $themeDir = (defined('TEMPLATE_PATH') ? TEMPLATE_PATH : ROOT_PATH . '/template') . '/' . $name;
        if (!is_dir($themeDir)) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']) . '&error=' . urlencode("主题 {$name} 不存在"));
        }

        $settings = new SettingsModel();
        $settings->set('template', $name);

        Log::record('plugin', 'theme_enable', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '',
            ['name' => $name], 'success');

        redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list'])
            . '&success=' . urlencode("已启用主题 {$name}，前台将使用该主题"));
    }

    /**
     * 立即检查远端主题清单（AJAX，强制刷新）
     */
    public function checkThemeRemote()
    {
        if (!$this->hasPermission('plugin')) {
            $this->json(['success' => false, 'message' => '无权限执行该操作'], 403);
        }
        $channel = new ThemeChannel();
        $result = $channel->check(true);
        if (empty($result['success'])) {
            $this->json(['success' => false, 'message' => $result['message']]);
        }
        $themes = ThemeChannel::normalizeRemote($result['data']);
        $this->json([
            'success' => true,
            'message' => $result['message'],
            'count'   => count($themes),
        ]);
    }

    /**
     * 在线安装主题（下载校验 → 白名单 → ZIP 安装；不自动启用）
     */
    public function installThemeOnline()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限在线安装主题'));
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']) . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }
        $name = (string)input('name', '', 'post');
        $version = (string)input('version', '', 'post');
        if ($name === '') {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']) . '&error=' . urlencode('主题名不能为空'));
        }
        $channel = new ThemeChannel();
        $result = $channel->installOnline($name, $version);
        Log::record('plugin', 'theme_install_online', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '',
            ['name' => $name, 'version' => $version], ($result['success'] ? 'success' : 'failed') . ': ' . $result['message']);
        redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list'])
            . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
    }

    /**
     * 在线升级主题（下载校验 → 白名单 → 备份后覆盖，失败回滚）
     */
    public function upgradeThemeOnline()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限在线升级主题'));
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify()) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']) . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
        }
        $name = (string)input('name', '', 'post');
        $version = (string)input('version', '', 'post');
        if ($name === '') {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']) . '&error=' . urlencode('主题名不能为空'));
        }
        $channel = new ThemeChannel();
        $result = $channel->upgradeOnline($name, $version);
        Log::record('plugin', 'theme_upgrade_online', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '',
            ['name' => $name, 'version' => $version], ($result['success'] ? 'success' : 'failed') . ': ' . $result['message']);
        redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list'])
            . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
    }

    /**
     * 主题配置项（theme.json settings）：GET 展示表单，POST 保存
     */
    public function themeConfig()
    {
        if (!$this->hasPermission('plugin.install')) {
            redirect(admin_url('Dashboard', 'index') . '&error=' . urlencode('无权限配置主题'));
        }
        $name = (string)input('name', '', 'get');
        if ($name === '') {
            $name = (string)input('name', '', 'post');
        }
        $themeManager = new ThemeManager();
        $schema = $themeManager->getSettingsSchema($name);
        if ($schema === []) {
            redirect(admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'list']) . '&error=' . urlencode('该主题没有可配置项'));
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!csrf_verify()) {
                redirect(admin_url('Plugin', 'themeConfig', ['name' => $name]) . '&error=' . urlencode('安全校验失败，请刷新页面重试'));
            }
            $input = isset($_POST['settings']) && is_array($_POST['settings']) ? $_POST['settings'] : [];
            $result = $themeManager->saveSettings($name, $input);
            Log::record('plugin', 'theme_config', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '',
                ['name' => $name], ($result['success'] ? 'success' : 'failed') . ': ' . $result['message']);
            redirect(admin_url('Plugin', 'themeConfig', ['name' => $name])
                . ($result['success'] ? '&success=' : '&error=') . urlencode($result['message']));
        }

        $meta = $themeManager->getThemeMeta($name);
        $this->adminDisplay('plugin/theme_config', [
            'themeName' => $name,
            'themeMeta' => $meta,
            'schema'    => $schema,
            'values'    => $themeManager->getSettingsValues($name),
            'success'   => input('success', '', 'get'),
            'error'     => input('error', '', 'get'),
            'admin'     => $this->getAdmin(),
        ]);
    }
}
