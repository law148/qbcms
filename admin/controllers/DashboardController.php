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
    }

    /**
     * 控制台首页
     */
    public function index() {
        $articleModel = $this->model('Article');
        $catModel = $this->model('Category');

        $articleCount = $articleModel->count();
        $categoryCount = $catModel->count();
        $publishedCount = $articleModel->count('status = 1');

        // ---- 待办统计（按权限取数，避免无效查询） ----
        $pendingComment = 0;
        $pendingGuestbook = 0;
        $pendingContribution = 0;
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
            'todayMember'         => $todayMember,
            'canComment'          => $this->hasPermission('comment'),
            'canGuestbook'        => $this->hasPermission('guestbook'),
            'canContribution'     => $this->hasPermission('contribution'),
            'canMember'           => $this->hasPermission('member'),
            'updateNotice'        => $updateNotice,
            'installExists'       => $installExists,
            'installPath'         => $installPath,
            'admin'               => $this->getAdmin(),
        ]);
    }
}