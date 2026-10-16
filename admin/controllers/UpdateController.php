<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;
use qbcms\Core\Updater;

/**
 * 系统更新控制器
 * 提供：系统更新首页、手动检查更新、执行在线升级、更新源配置
 * 权限键：update（基类 checkAdminPermission 自动拦截 + 方法级显式校验双重防护）
 */
class UpdateController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 系统更新首页（现状 + 检测结果 + 升级日志）
     */
    public function index() {
        if (!$this->hasPermission('update')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $updater = new Updater();
        $logs = Updater::getRecentLogs(20);
        // 兼容旧数据：日志中的字段可能为空，但结构保持一致
        $info = $updater->getCachedInfo();
        $lastCheck = (int)$updater->getCachedCheckTime();

        $this->adminDisplay('update/index', [
            'admin'         => $this->getAdmin(),
            'currentVersion'=> defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0',
            'checkUrl'      => $updater->getCheckUrl(),
            'checkInfo'     => $info,
            'lastCheck'     => $lastCheck ? date('Y-m-d H:i', $lastCheck) : '从未检查',
            'zipEnabled'    => class_exists('\\ZipArchive'),
            'logs'          => $logs,
        ]);
    }

    /**
     * 手动检查更新（AJAX）—— 强制刷新
     */
    public function check() {
        $this->guardWrite('update');
        $updater = new Updater();
        $result = $updater->check(true);
        $this->json($result);
    }

    /**
     * 执行在线升级（AJAX）—— 需管理员密码二次确认
     * POST: password 管理员登录密码
     * 升级包信息优先取自更新服务器缓存（update_latest_info），
     * 仅在缓存缺失时允许 POST 手动指定 version/download_url/package_md5。
     */
    public function install() {
        $this->guardWrite('update');

        // 管理员密码二次确认：防止已登录会话被越权触发升级
        $password = (string)input('password', '', 'post');
        if ($password === '') {
            $this->json(['success' => false, 'message' => '请输入管理员密码进行二次确认']);
        }
        $adminModel = $this->model('Admin');
        $admin = isset($_SESSION['admin_username'])
            ? $adminModel->verifyLogin((string)$_SESSION['admin_username'], $password)
            : false;
        if (!$admin) {
            Log::record('update', 'install', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '', null, 'failed: 密码二次确认失败');
            $this->json(['success' => false, 'message' => '管理员密码验证失败，拒绝执行升级']);
        }

        // 升级参数：优先缓存（服务器返回），允许 POST 覆盖（手动升级）
        $info = (new Updater())->getCachedInfo();
        $version = (string)(input('version', '', 'post') ?: (isset($info['latest_version']) ? $info['latest_version'] : ''));
        $downloadUrl = (string)(input('download_url', '', 'post') ?: (isset($info['download_url']) ? $info['download_url'] : ''));
        $packageMd5 = (string)(input('package_md5', '', 'post') ?: (isset($info['package_md5']) ? $info['package_md5'] : ''));

        // 安全校验：仅允许 https（本机调试场景允许 http localhost）
        $scheme = strtolower((string)parse_url($downloadUrl, PHP_URL_SCHEME));
        $host = (string)parse_url($downloadUrl, PHP_URL_HOST);
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($downloadUrl === '' || !in_array($scheme, ['http', 'https'], true)) {
            $this->json(['success' => false, 'message' => '更新包下载地址无效']);
        }
        if ($scheme === 'http' && !$isLocal) {
            $this->json(['success' => false, 'message' => '出于安全考虑，仅允许通过 HTTPS 下载更新包']);
        }

        Log::record('update', 'install', $admin['id'], $admin['username'], null, 'running: 升级至 ' . $version);

        $updater = new Updater();
        $result = $updater->install([
            'version'      => $version,
            'download_url' => $downloadUrl,
            'package_md5'  => $packageMd5,
        ]);
        $this->json($result);
    }

    /**
     * 保存更新服务器地址（AJAX）
     */
    public function saveSource() {
        $this->guardWrite('update');
        $url = (string)input('url', '', 'post');
        $updater = new Updater();
        if (!$updater->setCheckUrl($url)) {
            $this->json(['success' => false, 'message' => '更新服务器地址格式无效（仅支持 http/https）']);
        }
        Log::record('update', 'source', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '', ['url' => $url], 'success');
        $this->json(['success' => true, 'message' => '更新服务器地址已保存']);
    }

    /**
     * 写操作统一守卫：方法级权限校验（基类已按控制器拦截，这里双保险）
     */
    private function guardWrite($permKey) {
        if (!$this->hasPermission($permKey)) {
            $this->json(['success' => false, 'message' => '无权限执行该操作'], 403);
        }
    }
}