<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * tags管理控制器
 * 提供tags的列表、创建、编辑、合并、删除及自动补全接口
 */
class TagController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * ajaxSearch 不需要 tag 权限，任何登录管理员都可调用（文章编辑页自动补全用）
     */
    protected function checkAdminPermission() {
        $action = input('a', 'index', 'get');
        if ($action === 'ajaxSearch') {
            return;
        }
        parent::checkAdminPermission();
    }

    /**
     * tags列表（分页，含关联数）
     */
    public function index() {
        $tagModel = $this->model('Tag');

        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('tag'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('tag');
        }

        $result = $tagModel->getAdminList($page, $pageSize);
        // 合并面板需要全量 tags（不受分页限制）
        $allTags = $tagModel->getAll('count DESC, id DESC');
        $templates = $this->getTagTemplates();
        $globalTemplate = $tagModel->getGlobalTemplate();

        $this->adminDisplay('tag_list', [
            'tags'            => $result['list'],
            'total'           => $result['total'],
            'totalPages'      => $result['totalPages'],
            'page'            => $result['page'],
            'pageSize'        => $result['pageSize'],
            'allTags'         => $allTags,
            'templates'       => $templates,
            'globalTemplate'  => $globalTemplate,
            'admin'           => $this->getAdmin(),
        ]);
    }

    /**
     * 新建tags
     */
    public function create() {
        $tagModel = $this->model('Tag');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $name = trim(input('name', '', 'post'));
            if (empty($name)) {
                redirect(admin_url('Tag', 'create') . '&error=' . urlencode('tags名称不能为空'));
            }
            $tag = $tagModel->findOrCreateByName($name);
            if (!$tag) {
                redirect(admin_url('Tag', 'create') . '&error=' . urlencode('tags创建失败'));
            }
            Log::record('tag', 'add', (int)$tag['id'], $tag['name']);
            redirect(admin_url('Tag') . '&saved=1');
        }

        $this->adminDisplay('tag_form', [
            'action'     => 'create',
            'tag'        => [],
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 编辑tags（重命名）
     */
    public function edit() {
        $tagModel = $this->model('Tag');
        $id = (int)input('id', 0, 'get');

        if ($id <= 0) {
            redirect(admin_url('Tag'));
        }

        $tag = $tagModel->findById($id);
        if (!$tag) {
            redirect(admin_url('Tag'));
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $newName = trim(input('name', '', 'post'));
            if (empty($newName)) {
                redirect(admin_url('Tag', 'edit', ['id' => $id]) . '&error=' . urlencode('tags名称不能为空'));
            }
            $oldName = $tag['name'];
            $data = [
                'name' => $newName,
            ];
            $result = $tagModel->edit($id, $data);
            if (!$result) {
                redirect(admin_url('Tag', 'edit', ['id' => $id]) . '&error=' . urlencode('tags名称已被使用或保存失败'));
            }
            Log::record('tag', 'edit', $id, $newName, ['old_name' => $oldName]);
            redirect(admin_url('Tag') . '&saved=1');
        }

        $this->adminDisplay('tag_form', [
            'action'     => 'edit',
            'tag'        => $tag,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 设置全局tags列表页模板（对所有tags生效）
     */
    public function setGlobalTemplate() {
        $tagModel = $this->model('Tag');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Tag'));
        }

        $template = input('global_template', '', 'post');
        $result = $tagModel->setGlobalTemplate($template);
        if (!$result) {
            redirect(admin_url('Tag') . '&error=' . urlencode('全局模板保存失败'));
        }

        Log::record('tag', 'edit', 0, '全局模板设置', ['template' => $template ?: '默认(tag_list.html)']);
        redirect(admin_url('Tag') . '&saved=1');
    }

/**
     * 标签云页模板候选（只列列表类，避免把详情模板选进标签云）
     */
    private function getTagCloudTemplates() {
        $dir = TEMPLATE_PATH . '/' . site_config('template', DEFAULT_TEMPLATE);
        return \scan_list_templates($dir, ['tag_cloud']);
    }

    /**
     * 标签云页设置（/tag/ 的封面图、SEO 与模板）
     *
     * 单个标签的文章列表模板仍在标签编辑页维护，这里只管标签云聚合页。
     */
    public function settings() {
        if (!$this->hasPermission('tag')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $this->adminDisplay('tag_settings', [
            'pageSettings' => [
                'image'           => (string)site_config('tag_cloud_image', ''),
                'seo_title'       => (string)site_config('tag_cloud_seo_title', ''),
                'seo_keywords'    => (string)site_config('tag_cloud_seo_keywords', ''),
                'seo_description' => (string)site_config('tag_cloud_seo_description', ''),
                'template'        => (string)site_config('tag_cloud_template', ''),
            ],
            'templates' => $this->getTagCloudTemplates(),
        ]);
    }

    /**
     * 保存标签云页设置
     */
    public function saveSettings() {
        if (!$this->hasPermission('tag')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Tag'));
        }
        save_site_configs([
            'tag_cloud_image'           => input('tag_cloud_image', '', 'post'),
            'tag_cloud_seo_title'       => input('tag_cloud_seo_title', '', 'post'),
            'tag_cloud_seo_keywords'    => input('tag_cloud_seo_keywords', '', 'post'),
            'tag_cloud_seo_description' => input('tag_cloud_seo_description', '', 'post'),
            'tag_cloud_template'        => input('tag_cloud_template', '', 'post'),
        ]);
        Log::record('tag', 'edit', 0, '标签云页设置');
        redirect(admin_url('Tag', 'settings') . '&saved=1');
    }

    /**
     * 获取可选的tags列表页模板（递归扫描子目录）
     */
    private function getTagTemplates() {
        $templates = [];
        $dir = TEMPLATE_PATH . '/' . site_config('template', DEFAULT_TEMPLATE);
        if (is_dir($dir)) {
            foreach (\scan_template_files($dir) as $name) {
                $templates[$name] = $name;
            }
        }
        return $templates;
    }

    /**
     * 合并tags
     * 将源tags合并到目标tags，删除源tags，保留文章关联
     */
    public function merge() {
        $tagModel = $this->model('Tag');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Tag'));
        }

        $sourceId = (int)input('source_id', 0, 'post');
        $targetId = (int)input('target_id', 0, 'post');

        if ($sourceId <= 0 || $targetId <= 0 || $sourceId === $targetId) {
            redirect(admin_url('Tag') . '&error=' . urlencode('请选择两个不同的tags进行合并'));
        }

        $source = $tagModel->findById($sourceId);
        $target = $tagModel->findById($targetId);

        if (!$source || !$target) {
            redirect(admin_url('Tag') . '&error=' . urlencode('tags不存在'));
        }

        $result = $tagModel->merge($sourceId, $targetId);
        if (!$result) {
            redirect(admin_url('Tag') . '&error=' . urlencode('合并失败'));
        }

        Log::record('tag', 'merge', $targetId, $target['name'], [
            'deleted_id'   => $sourceId,
            'deleted_name' => $source['name'],
            'merged_count' => $result['merged_count'] ?? 0,
        ]);

        redirect(admin_url('Tag') . '&saved=1');
    }

    /**
     * 批量删除tags（仅删除关联，不删除文章）
     */
    public function batchDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Tag'));
        }

        $idsStr = input('ids', '', 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Tag') . '&error=' . urlencode('未选择任何tags'));
        }

        $tagModel = $this->model('Tag');
        $articleTagModel = $this->model('ArticleTag');
        $count = 0;

        foreach ($ids as $id) {
            $tag = $tagModel->findById($id);
            if (!$tag) continue;

            // 先删除所有关联
            $articleTagModel->delete('tag_id = ?', [$id]);
            // 再删除tags本身
            $tagModel->deleteById($id);

            Log::record('tag', 'delete', $id, $tag['name']);
            $count++;
        }

        redirect(admin_url('Tag') . '&deleted=' . $count);
    }

    /**
     * 删除tags（仅删除关联，不删除文章）
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Tag'));
        }
        $tagModel = $this->model('Tag');
        $articleTagModel = $this->model('ArticleTag');
        $id = (int)input('id', 0, 'post');

        if ($id <= 0) {
            redirect(admin_url('Tag'));
        }

        $tag = $tagModel->findById($id);
        if (!$tag) {
            redirect(admin_url('Tag'));
        }

        // 先删除所有关联
        $articleTagModel->delete('tag_id = ?', [$id]);

        // 再删除tags本身
        $tagModel->deleteById($id);

        Log::record('tag', 'delete', $id, $tag['name']);
        redirect(admin_url('Tag') . '&deleted=1');
    }

    /**
     * AJAX 自动补全：返回匹配的tags列表（JSON）
     */
    public function ajaxSearch() {
        $keyword = trim(input('q', '', 'get'));
        $tagModel = $this->model('Tag');
        $tags = $tagModel->search($keyword, 20);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($tags);
        exit;
    }
}
