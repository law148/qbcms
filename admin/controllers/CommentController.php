<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 评论管理控制器
 * 列表查看、审核、删除
 */
class CommentController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 评论列表（分页）
     */
    public function index() {
        $commentModel = $this->model('Comment');

        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('comment'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('comment');
        }

        // 状态筛选：-1=全部, 0=待审核, 1=已通过
        $status = (int)input('status', -1, 'get');

        $result = $commentModel->getAdminList($page, $pageSize, $status);

        $this->adminDisplay('comment_index', [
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
     * 批量删除评论
     */
    public function batchDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Comment'));
        }

        $idsStr = input('ids', '', 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Comment') . '&error=' . urlencode('未选择任何评论'));
        }

        $commentModel = $this->model('Comment');
        $recycleModel = $this->model('Recycle');
        $admin = $this->getAdmin();
        $count = 0;

        foreach ($ids as $id) {
            $comment = $commentModel->findById($id);
            if ($comment) {
                $recycleModel->recycle('comment', $comment, $admin['id'], $admin['username']);
                $commentModel->deleteById($id);
                Log::record('comment', 'delete', $id, mb_substr($comment['content'] ?? '', 0, 50));
                $count++;
            }
        }

        redirect(admin_url('Comment') . '&deleted=' . $count);
    }

    /**
     * 批量修改评论状态
     */
    public function batchStatus() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Comment'));
        }

        $idsStr = input('ids', '', 'post');
        $status = (int)input('status', 1, 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Comment') . '&error=' . urlencode('未选择任何评论'));
        }

        $commentModel = $this->model('Comment');
        foreach ($ids as $id) {
            $commentModel->updateById($id, ['status' => $status]);
            Log::record('comment', 'audit', $id, '状态改为 ' . $status);
        }

        redirect(admin_url('Comment') . ($status == 1 ? '&approved=' : '&unapproved=') . count($ids));
    }

    /**
     * 审核通过
     */
    public function approve() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Comment'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Comment'));
        }

        $commentModel = $this->model('Comment');
        $commentModel->updateById($id, ['status' => 1]);
        Log::record('comment', 'audit', $id, '审核通过');
        redirect(admin_url('Comment') . '&approved=1');
    }

    /**
     * 取消审核（隐藏）
     */
    public function unapprove() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Comment'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Comment'));
        }

        $commentModel = $this->model('Comment');
        $commentModel->updateById($id, ['status' => 0]);
        Log::record('comment', 'audit', $id, '取消审核');
        redirect(admin_url('Comment') . '&unapproved=1');
    }

    /**
     * 删除评论（先存入回收站再删除）
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Comment'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Comment'));
        }

        $commentModel = $this->model('Comment');

        // 先保存到回收站
        $comment = $commentModel->findById($id);
        if ($comment) {
            $recycleModel = $this->model('Recycle');
            $admin = $this->getAdmin();
            $recycleModel->recycle('comment', $comment, $admin['id'], $admin['username']);
        }

        $commentModel->deleteById($id);
        Log::record('comment', 'delete', $id, mb_substr($comment['content'] ?? '', 0, 50));
        redirect(admin_url('Comment') . '&deleted=1');
    }
}
