<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 留言设置 & 留言类别 控制器
 * - index/saveSettings：留言板页面级设置（SEO/封面图/模板）
 * - categoryList/add/edit/delete：留言类别 CRUD
 */
class GuestbookCategoryController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 留言设置主页（SEO + 封面图 + 模板，统一表单提交）
     */
    public function index() {
        $success = input('success', 0, 'get');

        $guestbookModel = $this->model('Guestbook');

// 页面级设置
        $settings = $guestbookModel->getSettings();

        // 留言板页面模板候选（只列列表类，避免把内容页模板选进留言本）
        $tplDir = TEMPLATE_PATH . '/' . site_config('template', DEFAULT_TEMPLATE);
        $templates = \scan_list_templates($tplDir, ['guestbook']);

        $this->adminDisplay('guestbook_category_index', [
            'settings'  => $settings,
            'templates' => $templates,
            'success'   => $success,
            'admin'     => $this->getAdmin(),
            'pageSettings' => [
                'image'           => (string)($settings['guestbook_image'] ?? ''),
                'seo_title'       => (string)($settings['guestbook_seo_title'] ?? ''),
                'seo_keywords'    => (string)($settings['guestbook_seo_keywords'] ?? ''),
                'seo_description' => (string)($settings['guestbook_seo_description'] ?? ''),
                'template'        => (string)($settings['guestbook_template'] ?? ''),
            ],
        ]);
    }

    /**
     * 留言类别管理（独立页面）
     */
    public function categoryList() {
        $error = input('error', '', 'get');
        $success = input('success', 0, 'get');
        $id = (int)input('id', 0, 'get');

        $guestbookModel = $this->model('Guestbook');
        $list = $guestbookModel->getCategoryList();

        // 编辑时加载当前类别
        $editItem = null;
        if ($id > 0) {
            foreach ($list as $item) {
                if ((int)$item['id'] === $id) {
                    $editItem = $item;
                    break;
                }
            }
        }

        $this->adminDisplay('guestbook_category', [
            'list'      => $list,
            'editItem'  => $editItem,
            'error'     => $error,
            'success'   => $success,
            'admin'     => $this->getAdmin(),
        ]);
    }

    /**
     * 保存留言板页面级设置
     */
    public function saveSettings() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('GuestbookCategory'));
        }

$guestbookModel = $this->model('Guestbook');
        // 只提交本页表单里真实存在的字段：SEO 与封面图已改由「栏目」维护，
        // 本页不再渲染这些输入，若照旧逐项写入空值会把已有设置清空。
        $payload = [];
        foreach (['guestbook_seo_title', 'guestbook_seo_keywords', 'guestbook_seo_description', 'guestbook_image', 'guestbook_template'] as $key) {
            if (isset($_POST[$key])) {
                $payload[$key] = input($key, '', 'post');
            }
        }
        $guestbookModel->saveSettings($payload);

        Log::record('guestbook', 'edit', 0, '留言板页面设置');

        redirect(admin_url('GuestbookCategory') . '&success=3');
    }

    /**
     * 添加类别
     */
    public function add() {
$name = trim(input('name', '', 'post'));
        $sortOrder = (int)input('sort_order', 0, 'post');
        $status = (int)input('status', 1, 'post');
        // 会员开关：仅会员可留言的分类
        $memberOnly = (int)input('member_only', 0, 'post');

        if (empty($name)) {
            redirect(admin_url('GuestbookCategory', 'categoryList', ['error' => urlencode('类别名称不能为空')]));
        }

        $guestbookModel = $this->model('Guestbook');
        $guestbookModel->addCategory([
            'name'        => $name,
            'sort_order'  => $sortOrder,
            'status'      => $status,
            'member_only' => $memberOnly,
        ]);

        redirect(admin_url('GuestbookCategory', 'categoryList') . '&success=1');
    }

    /**
     * 编辑类别
     */
    public function edit() {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('GuestbookCategory', 'categoryList'));
        }

$name = trim(input('name', '', 'post'));
        $sortOrder = (int)input('sort_order', 0, 'post');
        $status = (int)input('status', 1, 'post');
        // 会员开关：仅会员可留言的分类
        $memberOnly = (int)input('member_only', 0, 'post');

        if (empty($name)) {
            redirect(admin_url('GuestbookCategory', 'categoryList', ['error' => urlencode('类别名称不能为空')]));
        }

        $guestbookModel = $this->model('Guestbook');
        $guestbookModel->updateCategory($id, [
            'name'        => $name,
            'sort_order'  => $sortOrder,
            'status'      => $status,
            'member_only' => $memberOnly,
        ]);

        redirect(admin_url('GuestbookCategory', 'categoryList') . '&success=1');
    }

    /**
     * 删除类别（关联的留言将变为未分类）
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('GuestbookCategory'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('GuestbookCategory', 'categoryList'));
        }

        $guestbookModel = $this->model('Guestbook');
        $guestbookModel->deleteCategory($id);

        redirect(admin_url('GuestbookCategory', 'categoryList') . '&success=2');
    }

/**
     * 获取可用模板列表（递归扫描子目录）
     */
    private function getTemplates() {
        $templates = [];
        $dir = TEMPLATE_PATH . '/' . site_config('template', DEFAULT_TEMPLATE);
        if (is_dir($dir)) {
            foreach (\scan_template_files($dir) as $name) {
                $templates[] = $name . '.html';
            }
        }
        return $templates;
    }
}
