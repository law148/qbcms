<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 友情链接管理控制器
 */
class LinkController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 链接列表（分页 + 分组筛选 + 关键词搜索）
     */
    public function index() {
        $linkModel = $this->model('Link');
        $groupModel = $this->model('LinkGroup');

        $page = (int)input('page', 1, 'get');
        $groupId = (int)input('gid', 0, 'get');
        $status = input('status', -1, 'get');
        $status = is_numeric($status) ? (int)$status : -1;
        $keyword = input('keyword', '', 'get');

        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('link'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('link');
        }

        $result = $linkModel->getList($page, $pageSize, $groupId, $status, $keyword);
        $groups = $groupModel->getAll();

        $this->adminDisplay('link_index', [
            'list'       => $result['list'],
            'total'      => $result['total'],
            'totalPages' => $result['totalPages'],
            'page'       => $result['page'],
            'pageSize'   => $result['pageSize'],
            'groupId'    => $groupId,
            'status'     => $status,
            'keyword'    => $keyword,
            'groups'     => $groups,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 添加/编辑链接表单
     */
    public function create() {
        $this->form(0);
    }

    public function edit() {
        $id = (int)input('id', 0, 'get');
        $this->form($id);
    }

    private function form($id) {
        $linkModel = $this->model('Link');
        $groupModel = $this->model('LinkGroup');

        $link = $id > 0 ? $linkModel->findById($id) : [];
        $groups = $groupModel->getAll();

        $this->adminDisplay('link_form', [
            'link'     => $link,
            'groups'   => $groups,
            'isEdit'   => $id > 0,
            'admin'    => $this->getAdmin(),
        ]);
    }

    /**
     * 保存链接（新增/编辑）
     */
    public function save() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Link'));
        }

        $id = (int)input('id', 0, 'post');
        $data = [
            'group_id'    => (int)input('group_id', 0, 'post'),
            'name'        => input('name', '', 'post'),
            'url'         => input('url', '', 'post'),
            'logo'        => input('logo', '', 'post'),
            'description' => input('description', '', 'post'),
            'email'       => input('email', '', 'post'),
            'type'        => (int)input('type', 0, 'post'),
            'sort_order'  => (int)input('sort_order', 0, 'post'),
            'status'      => (int)input('status', 0, 'post'),
        ];

        $linkModel = $this->model('Link');
        $linkModel->save($data, $id);

        redirect(admin_url('Link', 'index', ['saved' => 1]));
    }

    /**
     * 删除链接
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Link'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id > 0) {
            $linkModel = $this->model('Link');
            $linkModel->deleteById($id);
        }
        redirect(admin_url('Link', 'index', ['deleted' => 1]));
    }

    /**
     * 批量操作（审核/禁用/删除）
     */
    public function batch() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Link'));
        }

        $ids = input('ids', [], 'post');
        $action = input('action', '', 'post');

        if (!is_array($ids) || empty($ids)) {
            redirect(admin_url('Link', 'index', ['error' => '未选择任何链接']));
        }

        $ids = array_map('intval', $ids);
        $linkModel = $this->model('Link');

        switch ($action) {
            case 'approve':
                $linkModel->batchUpdateStatus($ids, 1);
                break;
            case 'disable':
                $linkModel->batchUpdateStatus($ids, 0);
                break;
            case 'delete':
                $linkModel->batchDelete($ids);
                break;
        }

        redirect(admin_url('Link', 'index', ['saved' => 1]));
    }

    /**
     * 拖拽排序保存（AJAX）
     */
    public function sort() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            json_output(['success' => false, 'message' => '非法请求']);
        }

        $orders = input('orders', [], 'post');
        if (empty($orders) || !is_array($orders)) {
            json_output(['success' => false, 'message' => '无排序数据']);
        }

        $linkModel = $this->model('Link');
        $linkModel->saveSortOrders($orders);

        json_output(['success' => true, 'message' => '排序已保存']);
    }
}
