<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 栏目管理控制器
 * 支持无限级目录树、模板选择
 */
class CategoryController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 栏目列表（树形展示）
     */
    public function index() {
        $categoryModel = $this->model('Category');
        $tree = $categoryModel->getTree(0, 0, false);

        $this->adminDisplay('category_index', [
            'tree'  => $tree,
            'admin' => $this->getAdmin(),
        ]);
    }

    /**
     * 创建栏目
     */
    public function create() {
        $categoryModel = $this->model('Category');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->store($categoryModel, 0);
        }

        $tree = $categoryModel->getTree(0, 0, false);
        $templates = $categoryModel->getTemplates();

        $this->adminDisplay('category_form', [
            'action'     => 'create',
            'category'   => [],
            'tree'       => $tree,
            'templates'  => $templates,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 编辑栏目
     */
    public function edit() {
        $categoryModel = $this->model('Category');
        $id = (int)input('id', 0, 'get');

        if ($id <= 0) {
            redirect(admin_url('Category'));
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->store($categoryModel, $id);
        }

        $category = $categoryModel->findById($id);
        if (!$category) {
            redirect(admin_url('Category'));
        }

        $tree = $categoryModel->getTree(0, 0, false);
        $templates = $categoryModel->getTemplates();

        $this->adminDisplay('category_form', [
            'action'     => 'edit',
            'category'   => $category,
            'tree'       => $tree,
            'templates'  => $templates,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 删除栏目
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Category'));
        }
        $categoryModel = $this->model('Category');
        $id = (int)input('id', 0, 'post');

        if ($id <= 0) {
            redirect(admin_url('Category'));
        }

        $category = $categoryModel->findById($id);
        $result = $categoryModel->deleteWithCheck($id);
        if ($result === true) {
            Log::record('category', 'delete', $id, $category['name'] ?? '');
            redirect(admin_url('Category') . '&deleted=1');
        } else {
            redirect(admin_url('Category') . '&error=' . urlencode($result));
        }
    }

    /**
     * 批量操作栏目
     * 支持：batch_show（批量显示）、batch_hide（批量隐藏）、batch_delete（批量删除）
     */
    public function batch() {
        // M1 修复：批量操作强制 POST，防止 CSRF
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Category'));
        }

        $categoryModel = $this->model('Category');
        $action = input('batch_action', '', 'post');
        $ids = input('ids', [], 'post');

        if (empty($action) || empty($ids) || !is_array($ids)) {
            redirect(admin_url('Category') . '&error=' . urlencode('请选择要操作的栏目'));
        }

        $validActions = ['batch_show', 'batch_hide', 'batch_delete'];
        if (!in_array($action, $validActions, true)) {
            redirect(admin_url('Category') . '&error=' . urlencode('不支持的批量操作'));
        }

        switch ($action) {
            case 'batch_show':
                $count = $categoryModel->batchUpdateVisible($ids, 1);
                redirect(admin_url('Category') . '&saved=1&batch_count=' . $count);
                break;

            case 'batch_hide':
                $count = $categoryModel->batchUpdateVisible($ids, 0);
                redirect(admin_url('Category') . '&saved=1&batch_count=' . $count);
                break;

            case 'batch_delete':
                $result = $categoryModel->batchDelete($ids);
                $successCount = count($result['success']);
                $failCount = count($result['fail']);
                if ($failCount > 0) {
                    $failMsgs = [];
                    foreach ($result['fail'] as $id => $msg) {
                        $cat = $categoryModel->findById($id);
                        $failMsgs[] = ($cat['name'] ?? "ID:$id") . "：$msg";
                    }
                    redirect(admin_url('Category') . '&error=' . urlencode("批量删除完成：成功 {$successCount} 条，失败 {$failCount} 条。失败原因：" . implode('；', $failMsgs)));
                } else {
                    redirect(admin_url('Category') . '&deleted=1&batch_count=' . $successCount);
                }
                break;
        }
    }

    /**
     * 保存栏目数据（创建或更新）
     * @param object $categoryModel
     * @param int $id 0=新建, >0=更新
     */
    private function store($categoryModel, $id) {
        $name        = input('name', '', 'post');
        $parentId    = (int)input('parent_id', 0, 'post');
        $alias       = input('alias', '', 'post');
        if (!empty($alias)) {
            $alias = preg_replace('/[^a-zA-Z0-9\-]/', '', $alias);
            $alias = trim($alias, '-');
        }
        $image       = input('image', '', 'post');
        $description = input('description', '', 'post');
        $template    = input('template', '', 'post');
        $articleTemplate = input('article_template', '', 'post');
        $sortOrder   = (int)input('sort_order', 0, 'post');
        $isVisible   = (int)input('is_visible', 0, 'post');
        $keywords    = input('keywords', '', 'post');
        $seoTitle    = input('seo_title', '', 'post');

        if (empty($name)) {
            $action = $id > 0 ? 'edit' : 'create';
            $url = $id > 0 ? admin_url('Category', $action, ['id' => $id]) : admin_url('Category', $action);
            redirect($url . '&error=' . urlencode('栏目名称不能为空'));
        }

        // 别名格式校验
        if (!empty($alias)) {
            $alias = preg_replace('/[^a-zA-Z0-9\-]/', '', $alias);
            $alias = trim($alias, '-');
        }

        // 别名唯一性校验
        if (!empty($alias) && $categoryModel->aliasExists($alias, $id)) {
            $action = $id > 0 ? 'edit' : 'create';
            $url = $id > 0 ? admin_url('Category', $action, ['id' => $id]) : admin_url('Category', $action);
            redirect($url . '&error=' . urlencode('栏目别名 "' . $alias . '" 已被使用，请更换'));
        }

        // 防止将栏目设为自己的子栏目

        // 防止将栏目设为自己的子栏目
        if ($id > 0 && $parentId == $id) {
            redirect(admin_url('Category', 'edit', ['id' => $id]) . '&error=' . urlencode('不能将栏目的父级设为自身'));
        }

        // 防止将栏目设为自己后代的子栏目（避免循环引用）
        if ($id > 0 && $parentId > 0) {
            $childIds = $categoryModel->getChildIds($id);
            if (in_array($parentId, $childIds)) {
                redirect(admin_url('Category', 'edit', ['id' => $id]) . '&error=' . urlencode('不能将栏目的父级设为其子栏目'));
            }
        }

        $data = [
            'name'             => $name,
            'parent_id'        => $parentId,
            'alias'            => $alias,
            'image'            => $image,
            'description'      => $description,
            'keywords'         => $keywords,
            'seo_title'        => $seoTitle,
            'template'         => $template,
            'article_template' => $articleTemplate,
            'sort_order'       => $sortOrder,
        ];
        if ($categoryModel->hasColumn('is_visible')) {
            $data['is_visible'] = $isVisible;
        }

        if ($id > 0) {
            $categoryModel->updateById($id, $data);
            Log::record('category', 'edit', $id, $name);

            // 静态 HTML 更新
            if (site_config('html_static_enable', '0') === '1' && site_config('html_static_auto', '0') === '1') {
                $sh = new \qbcms\Core\StaticHtml();
                $sh->refreshCategory($id);
                $sh->generateHome();
            }

            redirect(admin_url('Category') . '&saved=1');
        } else {
            $data['create_time'] = time();
            $newId = $categoryModel->insert($data);
            Log::record('category', 'add', $newId, $name);

            // 静态 HTML 更新
            if (site_config('html_static_enable', '0') === '1' && site_config('html_static_auto', '0') === '1') {
                $sh = new \qbcms\Core\StaticHtml();
                $sh->refreshCategory($newId);
                $sh->generateHome();
            }

            redirect(admin_url('Category') . '&saved=1');
        }
    }
}
