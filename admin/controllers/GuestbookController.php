<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 留言管理控制器
 * 列表查看、审核、删除
 */
class GuestbookController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 留言列表（分页）
     */
    public function index() {
        $guestbookModel = $this->model('Guestbook');

        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('guestbook'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('guestbook');
        }

        // 筛选条件
        $catId      = (int)input('cat_id', 0, 'get');
        $replyStatus = input('reply_status', '', 'get'); // all, replied, unreplied
        $status     = (int)input('status', -1, 'get');   // -1=全部, 0=待审核, 1=已通过

        $result = $guestbookModel->getAdminList($page, $pageSize, $catId, $replyStatus, $status);
        $categories = $guestbookModel->getCategoryList();

        // 构建类别映射方便显示
        $catMap = [];
        foreach ($categories as $cat) {
            $catMap[(int)$cat['id']] = $cat['name'];
        }

        $this->adminDisplay('guestbook_index', [
            'list'         => $result['list'],
            'total'        => $result['total'],
            'totalPages'   => $result['totalPages'],
            'page'         => $result['page'],
            'pageSize'     => $result['pageSize'],
            'catId'        => $catId,
            'replyStatus'  => $replyStatus,
            'categories'   => $categories,
            'catMap'       => $catMap,
            'status'       => $status,
            'admin'        => $this->getAdmin(),
        ]);
    }

    /**
     * 批量删除留言
     */
    public function batchDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Guestbook'));
        }

        $idsStr = input('ids', '', 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Guestbook') . '&error=' . urlencode('未选择任何留言'));
        }

        $guestbookModel = $this->model('Guestbook');
        $recycleModel = $this->model('Recycle');
        $admin = $this->getAdmin();
        $count = 0;

        foreach ($ids as $id) {
            $entry = $guestbookModel->findById($id);
            if ($entry) {
                $recycleModel->recycle('guestbook', $entry, $admin['id'], $admin['username']);
                $guestbookModel->deleteById($id);
                Log::record('guestbook', 'delete', $id, mb_substr($entry['content'] ?? '', 0, 50));
                $count++;
            }
}

        // 静态化：留言列表变更后刷新留言板静态页
        \qbcms\Core\StaticHtml::trigger('guestbook', null, 'delete');
        $this->clearTplCache();

        redirect(admin_url('Guestbook') . '&deleted=' . $count);
    }

    /**
     * 批量修改留言状态
     */
    public function batchStatus() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Guestbook'));
        }

        $idsStr = input('ids', '', 'post');
        $status = (int)input('status', 1, 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Guestbook') . '&error=' . urlencode('未选择任何留言'));
        }

        $guestbookModel = $this->model('Guestbook');
        foreach ($ids as $id) {
            $guestbookModel->updateById($id, ['status' => $status]);
            Log::record('guestbook', 'audit', $id, '状态改为 ' . $status);
}

        // 静态化：审核结果影响展示内容，刷新留言板静态页
        \qbcms\Core\StaticHtml::trigger('guestbook', null, 'publish');
        $this->clearTplCache();

        redirect(admin_url('Guestbook') . ($status == 1 ? '&approved=' : '&unapproved=') . count($ids));
    }

    /**
     * 审核通过
     */
    public function approve() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Guestbook'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Guestbook'));
        }

        $guestbookModel = $this->model('Guestbook');
$guestbookModel->updateById($id, ['status' => 1]);
        Log::record('guestbook', 'audit', $id, '审核通过');

        \qbcms\Core\StaticHtml::trigger('guestbook', null, 'publish');
        $this->clearTplCache();

        redirect(admin_url('Guestbook') . '&approved=1');
    }

    /**
     * 取消审核（隐藏）
     */
    public function unapprove() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Guestbook'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Guestbook'));
        }

        $guestbookModel = $this->model('Guestbook');
$guestbookModel->updateById($id, ['status' => 0]);
        Log::record('guestbook', 'audit', $id, '取消审核');

        \qbcms\Core\StaticHtml::trigger('guestbook', null, 'publish');
        $this->clearTplCache();

        redirect(admin_url('Guestbook') . '&unapproved=1');
    }

    /**
     * 回复留言
     */
    public function reply() {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Guestbook'));
        }

        $reply = input('reply', '', 'post');
        $safeReply = mb_substr(clean_html($reply), 0, 2000);
        if (empty($safeReply)) {
            redirect(admin_url('Guestbook') . '&error=' . urlencode('回复内容不能为空'));
        }

$guestbookModel = $this->model('Guestbook');
        $admin = $this->getAdmin();

        // reply_time 语义为「首次回复时间」，作为回复时效的判定基准：仅首次回复时写入，此后修改不再改动；
        // 「最后修改时间」由 reply_update_time 单独记录，每次保存都刷新，两者互不覆盖。
        $row = $guestbookModel->findById($id);
        $now = time();
        $data = [
            'reply'             => $safeReply,
            'reply_update_time' => $now,
            'reply_admin'       => $admin['username'] ?? '管理员',
        ];
        if (empty($row['reply_time'])) {
            $data['reply_time'] = $now;
        }

        $guestbookModel->updateById($id, $data);

Log::record('guestbook', 'edit', $id, '回复留言');

        \qbcms\Core\StaticHtml::trigger('guestbook', null, 'edit');
        $this->clearTplCache();

        redirect(admin_url('Guestbook') . '&replied=1');
    }

    /**
     * 删除留言（先存入回收站再删除）
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Guestbook'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Guestbook'));
        }

        $guestbookModel = $this->model('Guestbook');

        // 先保存到回收站
        $entry = $guestbookModel->findById($id);
        if ($entry) {
            $recycleModel = $this->model('Recycle');
            $admin = $this->getAdmin();
            $recycleModel->recycle('guestbook', $entry, $admin['id'], $admin['username']);
        }

        $guestbookModel->deleteById($id);
        Log::record('guestbook', 'delete', $id, mb_substr($entry['content'] ?? '', 0, 50));
        redirect(admin_url('Guestbook') . '&deleted=1');
    }
}
