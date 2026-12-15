<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 投稿审核管理控制器
 * 查看/审核/编辑/删除会员投稿
 */
class ContributionController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 投稿列表（分页 + 状态筛选）
     */
    public function index() {
        $articleModel = $this->model('Article');

        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('contribution'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('contribution');
        }

        // 状态筛选：-1=全部, 0=待审核, 1=已发布
        $status = (int)input('status', -1, 'get');

        $result = $articleModel->getContributions($page, $pageSize, $status);

        $this->adminDisplay('contribution_index', [
            'list'       => $result['list'],
            'total'      => $result['total'],
            'totalPages' => $result['totalPages'],
            'page'       => $result['page'],
            'pageSize'   => $result['pageSize'],
            'status'     => $status,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 审核通过（发布）
     */
    public function approve() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Contribution'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Contribution'));
        }

        $articleModel = $this->model('Article');
        $articleModel->updateById($id, ['status' => 1, 'publish_time' => time()]);
        redirect(admin_url('Contribution') . '&approved=1');
    }

    /**
     * 取消审核（隐藏）
     */
    public function unapprove() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Contribution'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Contribution'));
        }

        $articleModel = $this->model('Article');
        $articleModel->updateById($id, ['status' => 0]);
        redirect(admin_url('Contribution') . '&unapproved=1');
    }

    /**
     * 编辑投稿（跳转到文章编辑页）
     */
    public function edit() {
        $id = (int)input('id', 0, 'get');
        redirect(admin_url('Article', 'edit', ['id' => $id]));
    }

    /**
     * 删除投稿
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Contribution'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Contribution'));
        }

        $articleModel = $this->model('Article');
        $articleModel->deleteById($id);
        redirect(admin_url('Contribution') . '&deleted=1');
    }
}
