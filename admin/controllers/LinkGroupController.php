<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 友情链接分组管理控制器
 */
class LinkGroupController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 分组列表
     */
    public function index() {
        $groupModel = $this->model('LinkGroup');
        $groups = $groupModel->getAll();

        $this->adminDisplay('link_group_index', [
            'groups' => $groups,
            'admin'  => $this->getAdmin(),
        ]);
    }

    /**
     * 添加/编辑分组表单
     */
    public function create() {
        $this->form(0);
    }

    public function edit() {
        $id = (int)input('id', 0, 'get');
        $this->form($id);
    }

    private function form($id) {
        $groupModel = $this->model('LinkGroup');
        $group = $id > 0 ? $groupModel->findById($id) : [];

        $this->adminDisplay('link_group_form', [
            'group'  => $group,
            'isEdit' => $id > 0,
            'admin'  => $this->getAdmin(),
        ]);
    }

    /**
     * 保存分组
     */
    public function save() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('LinkGroup'));
        }

        $id = (int)input('id', 0, 'post');
        $data = [
            'name'       => input('name', '', 'post'),
            'sort_order' => (int)input('sort_order', 0, 'post'),
            'status'     => (int)input('status', 1, 'post'),
        ];

        $groupModel = $this->model('LinkGroup');
        $groupModel->save($data, $id);

        redirect(admin_url('LinkGroup', 'index', ['saved' => 1]));
    }

    /**
     * 删除分组
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('LinkGroup'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id > 0) {
            $groupModel = $this->model('LinkGroup');
            $groupModel->deleteById($id);
            // 将该分组下链接移入默认分组（group_id=0）
            $linkModel = $this->model('Link');
            $linkModel->moveToGroup($id, 0);
        }
        redirect(admin_url('LinkGroup', 'index', ['deleted' => 1]));
    }
}
