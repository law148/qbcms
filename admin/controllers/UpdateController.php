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
    /** 升级票据在会话中的键名 */
    const UPGRADE_TICKET_KEY = 'qbcms_upgrade_ticket';
    /** 升级票据有效期（秒）：覆盖整条逐级升级链，默认 30 分钟，每步成功自动续期 */
    const UPGRADE_TICKET_TTL = 1800;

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
        $upgradePath = $updater->computeUpgradePath();
        $ticket = $this->getUpgradeTicket();
        // 已无待升级路径时（例如升级链在旧版本控制器上收尾、未执行清理），
        // 页面加载即作废票据，避免确认状态在链路结束后继续残留
        if ($ticket !== false && empty($upgradePath)) {
            $this->clearUpgradeTicket();
            $ticket = false;
        }

        $this->adminDisplay('update/index', [
            'admin'         => $this->getAdmin(),
            'currentVersion'=> defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0',
            'checkUrl'      => $updater->getCheckUrl(),
            'checkInfo'     => $info,
            'lastCheck'     => $lastCheck ? date('Y-m-d H:i', $lastCheck) : '从未检查',
            'zipEnabled'    => class_exists('\\ZipArchive'),
            'logs'          => $logs,
            // 双入口升级：逐步路径与「直接升最新版」可行性（无版本序列时均为空/false，视图回退到单入口）
            'upgradePath'   => $upgradePath,
            'canDirect'     => $updater->canUpgradeDirect(),
            // 服务端升级锁状态：锁定中返回提示文本，否则 false。
            // 透传给视图，使页面加载时即按锁状态前置置灰升级按钮，而不是等用户点一次才被拒。
            'locked'        => $updater->isLocked(),
            // 升级票据：本次升级链已通过管理员密码确认时，刷新页面无需重复输入密码
            'passwordConfirmed' => $ticket !== false,
            'passwordConfirmedUntil' => $ticket !== false ? date('H:i', (int)$ticket['exp']) : '',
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

        // 防重复提交：升级任务进行中直接拒绝（原子锁在 Updater::acquireLock() 内，
        // 这里提前拦截并给出明确提示，避免重复点击后只看到笼统的“升级失败”）
        $locked = (new Updater())->isLocked();
        if ($locked !== false) {
            $this->json(['success' => false, 'message' => $locked, 'rollback' => '']);
        }

        // 管理员密码二次确认：防止已登录会话被越权触发升级。
        // 同一升级链内复用会话票据：链路起点（或用户主动重新填写密码）才验密，
        // 逐级升级的后续步骤、以及刷新页面后的续跑都凭票据放行，不再要求重复输入。
        $password = (string)input('password', '', 'post');
        if ($password !== '') {
            $adminModel = $this->model('Admin');
            $admin = isset($_SESSION['admin_username'])
                ? $adminModel->verifyLogin((string)$_SESSION['admin_username'], $password)
                : false;
            if (!$admin) {
                Log::record('update', 'install', $_SESSION['admin_id'] ?? 0, $_SESSION['admin_username'] ?? '', null, 'failed: 密码二次确认失败');
                $this->json(['success' => false, 'message' => '管理员密码验证失败，拒绝执行升级']);
            }
            // 验密通过：签发/续期票据供本升级链后续步骤复用
            $this->issueUpgradeTicket($admin);
        } else {
            $ticket = $this->getUpgradeTicket();
            if ($ticket === false) {
                $this->json(['success' => false, 'message' => '请输入管理员密码进行二次确认']);
            }
            // 票据只由一次真实密码校验签发，并绑定当前会话与管理员，不跨会话生效
            $admin = $ticket;
        }

        // 升级参数：优先缓存（服务器返回），允许 POST 覆盖（手动升级）
        $info = (new Updater())->getCachedInfo();
        $updater = new Updater();

        // mode 为空 = 兼容旧的单入口调用；latest / stepwise = 双入口（波次 1）
        $mode = (string)input('mode', '', 'post');
        if ($mode === 'latest' || $mode === 'stepwise') {
            $this->installByMode($updater, $admin, $mode, (string)input('target_version', '', 'post'));
            return;
        }

        $version = (string)(input('version', '', 'post') ?: (isset($info['latest_version']) ? $info['latest_version'] : ''));
        $downloadUrl = (string)(input('download_url', '', 'post') ?: (isset($info['download_url']) ? $info['download_url'] : ''));
        $packageMd5 = (string)(input('package_md5', '', 'post') ?: (isset($info['package_md5']) ? $info['package_md5'] : ''));

        // 安全校验：仅允许 https（本机调试场景允许 http localhost）
        $urlError = $this->downloadUrlError($downloadUrl);
        if ($urlError !== '') {
            $this->json(['success' => false, 'message' => $urlError]);
        }

        Log::record('update', 'install', $admin['id'], $admin['username'], null, 'running: 升级至 ' . $version);

        $result = $updater->install([
            'version'      => $version,
            'download_url' => $downloadUrl,
            'package_md5'  => $packageMd5,
        ]);

        // 升级成功后即时校准“可用升级”状态：否则更新页的升级卡片与侧栏“新版本可用”角标
        // 仍按升级前的检测缓存显示，用户必须再点一次“立即检查更新”才会消失
        if (!empty($result['success'])) {
            $result['status'] = $updater->refreshAfterUpgrade($version);
            // 单入口升级一次即完成，闭环后立即作废票据，避免凭证在链路外继续可用
            $this->clearUpgradeTicket();
        }

        $this->json($result);
    }

    /**
     * 双入口升级执行（逐级 / 直接升最新版）
     *
     * 关键约束：升级参数（目标版本、下载地址、md5）一律取自服务端版本序列缓存，
     * **不接受客户端自报**，避免被构造请求诱导下载任意地址。
     *
     * - mode=latest  ：一次性应用最新的累积升级包（要求其最小前置版本 <= 当前版本）
     * - mode=stepwise：只应用序列中「下一版」这一步，每步一次请求、每步确认；
     *                  逐级语义要求链路连续，断链时明确中止而不是硬跳。
     *
     * 返回体额外携带 mode / applied_version / remaining / done / next_version，
     * 前端据此循环推进逐级升级。
     */
    private function installByMode(Updater $updater, array $admin, $mode, $targetVersion) {
        $seq = $updater->getVersionSequence();
        if (empty($seq)) {
            Log::record('update', 'install', $admin['id'], $admin['username'], null, 'failed: 服务端未提供版本序列');
            $this->json(['success' => false, 'message' => '服务端未提供版本序列，请先点击“立即检查更新”重新获取后再试', 'rollback' => '']);
        }

        // 目标版本：显式指定优先，否则取序列中最高版本；且必须是序列里真实存在的版本
        $target = trim((string)$targetVersion);
        if ($target === '') {
            $lastSeq = end($seq);
            $target = $lastSeq['version'];
        }
        if ($updater->getVersionStep($target) === null) {
            Log::record('update', 'install', $admin['id'], $admin['username'], null, 'failed: 目标版本不在序列中 ' . $target);
            $this->json(['success' => false, 'message' => '目标版本 v' . $target . ' 不在服务端版本序列中，已拒绝', 'rollback' => '']);
        }

        $current = defined('QBCMS_VERSION') ? QBCMS_VERSION : '1.0.0';
        if (version_compare($target, $current, '<=')) {
            // 无需升级：链路即时结束，作废票据
            $this->clearUpgradeTicket();
            $this->json([
                'success'         => true,
                'message'         => '当前版本 v' . $current . ' 已不低于目标版本 v' . $target . '，无需升级',
                'mode'            => $mode,
                'applied_version' => $current,
                'remaining'       => [],
                'done'            => true,
                'noop'            => true,
                'status'          => $updater->refreshAfterUpgrade($current),
            ]);
        }

        if ($mode === 'latest') {
            if (!$updater->canUpgradeDirect($current)) {
                Log::record('update', 'install', $admin['id'], $admin['username'], null, 'failed: 直升不可达 ' . $current . '->' . $target);
                $this->json(['success' => false, 'message' => '当前版本 v' . $current . ' 无法直接升级到 v' . $target . '（该累积升级包要求不低于其最小前置版本），请改用“逐级升级”', 'rollback' => '']);
            }
            $path = $updater->computeUpgradePath($current, $target);
            if (empty($path)) {
                $this->json(['success' => false, 'message' => '无法计算从 v' . $current . ' 到 v' . $target . ' 的升级路径，已中止', 'rollback' => '']);
            }
            $step = end($path);          // 直升：一次性应用最新的累积包
            $remaining = [];
        } else {
            $path = $updater->computeUpgradePath($current, $target);
            if (empty($path)) {
                $this->json(['success' => false, 'message' => '无法从 v' . $current . ' 逐级升级到 v' . $target . '：服务端版本序列缺少可达的下一版，已中止', 'rollback' => '']);
            }
            $step = $path[0];            // 逐级：只应用序列中的下一版
            $remaining = array_slice($path, 1);
        }

        $version = $step['version'];
        $downloadUrl = $step['download_url'];
        $packageMd5 = $step['package_md5'];

        $urlError = $this->downloadUrlError($downloadUrl);
        if ($urlError !== '') {
            $this->json(['success' => false, 'message' => $urlError, 'rollback' => '']);
        }

        Log::record('update', 'install', $admin['id'], $admin['username'], null,
            ($mode === 'stepwise' ? 'stepwise ' : 'latest ') . '升级至 ' . $version);

        $result = $updater->install([
            'version'      => $version,
            'download_url' => $downloadUrl,
            'package_md5'  => $packageMd5,
        ]);

        $remainingVersions = [];
        foreach ($remaining as $r) {
            $remainingVersions[] = $r['version'];
        }
        $result['mode'] = $mode;
        $result['applied_version'] = $version;
        $result['remaining'] = $remainingVersions;
        $result['done'] = ($mode === 'latest') || empty($remainingVersions);

        if (!empty($result['success'])) {
            if (!empty($result['done'])) {
                // 到达终点才校准“可用升级”状态；中间步骤不刷新，避免把 latest 误降为中间版本
                $result['status'] = $updater->refreshAfterUpgrade($version);
                // 升级链闭环：作废票据，下一次升级必须重新输入管理员密码
                $this->clearUpgradeTicket();
            } else {
                $result['next_version'] = $remainingVersions[0];
                // 中间步骤成功：续期票据，保证跨页面刷新后的后续步骤仍免密
                $this->issueUpgradeTicket($admin);
            }
        }

        $this->json($result);
    }

    /**
     * 校验升级包下载地址：仅允许 https，本机调试场景允许 http://localhost
     * @param string $downloadUrl
     * @return string '' 表示通过；否则返回拒绝原因
     */
    private function downloadUrlError($downloadUrl) {
        $scheme = strtolower((string)parse_url($downloadUrl, PHP_URL_SCHEME));
        $host = (string)parse_url($downloadUrl, PHP_URL_HOST);
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($downloadUrl === '' || !in_array($scheme, ['http', 'https'], true)) {
            return '更新包下载地址无效';
        }
        if ($scheme === 'http' && !$isLocal) {
            return '出于安全考虑，仅允许通过 HTTPS 下载更新包';
        }
        return '';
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

    /**
     * 签发/续期升级票据
     * 只应在管理员密码校验通过后调用：逐级升级的后续步骤与刷新后页面凭此免密续跑。
     */
    private function issueUpgradeTicket(array $admin) {
        ensure_session();
        $_SESSION[self::UPGRADE_TICKET_KEY] = [
            'aid'  => (int)($admin['id'] ?? 0),
            'user' => (string)($admin['username'] ?? ''),
            'exp'  => time() + self::UPGRADE_TICKET_TTL,
        ];
    }

    /**
     * 读取有效升级票据
     * 绑定当前会话的管理员身份：换账号、会话被替换、过期都判无效并清理。
     * @return array|false 有效时返回管理员信息（供日志使用），否则 false
     */
    private function getUpgradeTicket() {
        ensure_session();
        $ticket = $_SESSION[self::UPGRADE_TICKET_KEY] ?? null;
        if (!is_array($ticket)) {
            return false;
        }
        $aid = (int)($ticket['aid'] ?? 0);
        $sessionAid = (int)($_SESSION['admin_id'] ?? 0);
        if ($aid <= 0 || $sessionAid !== $aid || (int)($ticket['exp'] ?? 0) < time()) {
            $this->clearUpgradeTicket();
            return false;
        }
        return [
            'id'       => $aid,
            'username' => (string)($ticket['user'] ?? ($_SESSION['admin_username'] ?? '')),
        ];
    }

    /**
     * 作废升级票据：升级链闭环或验证失败时调用，下一次升级必须重新验密
     */
    private function clearUpgradeTicket() {
        ensure_session();
        unset($_SESSION[self::UPGRADE_TICKET_KEY]);
    }
}