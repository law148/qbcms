<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 单页管理控制器
 * 单页独立存在，无层级关系，用 alias 作为前台 URL 标识
 */
class PageController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 单页列表
     */
    public function index() {
        $pageModel = $this->model('Page');
        $pages = $pageModel->getAll();

        $this->adminDisplay('page_list', [
            'pages' => $pages,
            'admin' => $this->getAdmin(),
        ]);
    }

    /**
     * 新增单页
     */
    public function create() {
        $pageModel = $this->model('Page');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->store($pageModel, 0);
        }

        $templates = $pageModel->getTemplates();

        $this->adminDisplay('page_form', [
            'action'     => 'create',
            'page'       => [],
            'templates'  => $templates,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 编辑单页
     */
    public function edit() {
        $pageModel = $this->model('Page');
        $id = (int)input('id', 0, 'get');

        if ($id <= 0) {
            redirect(admin_url('Page'));
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->store($pageModel, $id);
        }

        $page = $pageModel->findById($id);
        if (!$page) {
            redirect(admin_url('Page'));
        }

        $templates = $pageModel->getTemplates();

        $this->adminDisplay('page_form', [
            'action'     => 'edit',
            'page'       => $page,
            'templates'  => $templates,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 删除单页
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Page'));
        }
        $pageModel = $this->model('Page');
        $id = (int)input('id', 0, 'post');

        if ($id <= 0) {
            redirect(admin_url('Page'));
        }

$page = $pageModel->findById($id);
        $pageModel->deleteWithCheck($id);
        Log::record('page', 'delete', $id, $page['name'] ?? '');

        // 静态化：单页记录已出库，传入别名以定位待删除的静态文件
        \qbcms\Core\StaticHtml::trigger('page', ['id' => $id, 'alias' => $page['alias'] ?? ''], 'delete');
        $this->clearTplCache();

        redirect(admin_url('Page') . '&deleted=1');
    }

    /**
     * 保存单页数据（创建或更新）
     */
    private function store($pageModel, $id) {
        $name     = input('name', '', 'post');
        $alias    = input('alias', '', 'post');
        $content  = input('content', '', 'post');
        $template = input('template', '', 'post');
        $status   = (int)input('status', 1, 'post');

        if (empty($name)) {
            $action = $id > 0 ? 'edit' : 'create';
            $url = $id > 0 ? admin_url('Page', $action, ['id' => $id]) : admin_url('Page', $action);
            redirect($url . '&error=' . urlencode('单页名称不能为空'));
        }

        // 别名格式校验：只允许字母、数字、短横线
        if (!empty($alias)) {
            $alias = preg_replace('/[^a-zA-Z0-9\-]/', '', $alias);
            $alias = trim($alias, '-');
        }

        // 别名唯一性校验
        if (empty($alias)) {
            $action = $id > 0 ? 'edit' : 'create';
            $url = $id > 0 ? admin_url('Page', $action, ['id' => $id]) : admin_url('Page', $action);
            redirect($url . '&error=' . urlencode('单页别名不能为空，且只能使用字母、数字和短横线'));
        }
        if ($pageModel->aliasExists($alias, $id)) {
            $action = $id > 0 ? 'edit' : 'create';
            $url = $id > 0 ? admin_url('Page', $action, ['id' => $id]) : admin_url('Page', $action);
            redirect($url . '&error=' . urlencode('单页别名 "' . $alias . '" 已被使用，请更换'));
        }

        $data = [
            'name'        => $name,
            'alias'       => $alias,
            'keywords'    => input('keywords', '', 'post'),
            'seo_title'   => input('seo_title', '', 'post'),
            'description' => input('description', '', 'post'),
            'image'       => input('image', '', 'post'),
            'content'     => $content,
            'template'    => $template,
            'status'      => $status,
        ];

if ($id > 0) {
            $pageModel->edit($id, $data);
            Log::record('page', 'edit', $id, $name);
            $savedId = $id;
        } else {
            $newId = $pageModel->add($data);
            Log::record('page', 'add', $newId, $name);
            $savedId = (int)$newId;
        }

        // 静态化：重新生成该单页（草稿状态由 generatePage 内部按 status=1 过滤）
        \qbcms\Core\StaticHtml::trigger('page', $savedId, $id > 0 ? 'edit' : 'publish');
        $this->clearTplCache();

        redirect(admin_url('Page') . '&saved=1');
    }
}
