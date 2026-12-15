<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 后台控制台控制器
 * 登录后的首页，显示概览信息与快捷待办卡片
 */
class DashboardController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
        // v1.11.0：索引自愈——存量站点升级后即使不进「内容模型」页，控制台首访也会补齐文章/业务索引
        try {
            (new \qbcms\Core\Db\ModelStore($this->db))->ensureCoreIndexes();
            // v1.11.0：上传类型默认值迁移（旧默认 → 新默认，含 mp3 / zip / rar）
            \qbcms\Core\Db\SettingsMigration::ensureUploadTypes();
            // v1.11.0：日志留存落地——按 log_retention_days 每日最多清理一次（无计划任务也执行）
            \qbcms\Core\Log::runDailyCleanup();
        } catch (\Throwable $e) {
            // 忽略：索引补齐 / 设置迁移失败不影响控制台
        }
    }

    /**
     * 控制台首页
     */
    public function index() {
        // 主动检查更新（默认 24 小时降频；失败静默，不影响控制台渲染），
        // 使侧边栏版本号旁能在有新版本时展示“新”标记
        if ($this->hasPermission('update')) {
            try {
                (new \qbcms\Core\Updater())->check(false);
            } catch (\Throwable $e) {
                // 忽略：更新检测失败不阻断控制台
            }
        }

        $articleModel = $this->model('Article');
        $catModel = $this->model('Category');

        $articleCount = $articleModel->count();
        $categoryCount = $catModel->count();
        $publishedCount = $articleModel->count('status = 1');

        // ---- 待办统计（按权限取数，避免无效查询） ----
        $pendingComment = 0;
        $pendingGuestbook = 0;
        $pendingContribution = 0;
        $pendingBusiness = 0;
        $myAssignedBusiness = 0;
        $todayMember = 0;

        if ($this->hasPermission('comment')) {
            $commentModel = $this->model('Comment');
            $pendingComment = $commentModel->count('status = 0');
        }
        if ($this->hasPermission('guestbook')) {
            $guestbookModel = $this->model('Guestbook');
            $pendingGuestbook = $guestbookModel->count('status = 0');
        }
        if ($this->hasPermission('contribution')) {
            $pendingContribution = $articleModel->count('member_id > 0 AND status = 0');
        }
        if ($this->hasPermission('business')) {
            // 业务工作台待处理：进入受理队列但尚未接单的记录
            $pendingBusiness = $this->model('Business')->countPending();
            // 指派给我、尚未办结：被指派人登录后第一屏即可见
            $meAdmin = $this->getAdmin();
            $myAssignedBusiness = $this->model('Business')->countMineOpen((int)(isset($meAdmin['id']) ? $meAdmin['id'] : 0));
        }
        if ($this->hasPermission('member')) {
            $memberModel = $this->model('Member');
            $todayStart = strtotime('today');
            $todayMember = $memberModel->count('reg_time >= ?', [$todayStart]);
        }

        // ---- 安装目录安全检查（install 目录及安装脚本仍在时，提示管理员删除） ----
        $installPath = defined('INSTALL_PATH') ? INSTALL_PATH : ROOT_PATH . '/install';
        $installPath = str_replace('/', '\\', $installPath);
        $installExists = is_dir($installPath) && file_exists($installPath . '/index.php');

        $updateNotice = '';

        $this->adminDisplay('dashboard', [
            'articleCount'        => $articleCount,
            'categoryCount'       => $categoryCount,
            'publishedCount'      => $publishedCount,
            'pendingComment'      => $pendingComment,
            'pendingGuestbook'    => $pendingGuestbook,
            'pendingContribution' => $pendingContribution,
            'pendingBusiness'     => $pendingBusiness,
            'myAssignedBusiness'  => $myAssignedBusiness,
            'todayMember'         => $todayMember,
            'canComment'          => $this->hasPermission('comment'),
            'canGuestbook'        => $this->hasPermission('guestbook'),
            'canBusiness'         => $this->hasPermission('business'),
            'canContribution'     => $this->hasPermission('contribution'),
            'canMember'           => $this->hasPermission('member'),
            'updateNotice'        => $updateNotice,
            'installExists'       => $installExists,
            'installPath'         => $installPath,
            'admin'               => $this->getAdmin(),
        ]);
    }
}