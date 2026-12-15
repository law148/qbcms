<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 专题管理控制器
 */
class TopicController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 专题列表
     */
public function index() {
        $topicModel = $this->model('Topic');
        $topics = $topicModel->getAll();

        // 一次分组统计各专题文章数（列表不再逐行 count）
        $articleCounts = [];
        try {
            $db = \qbcms\Core\Database::getInstance();
            $rows = $db->fetchAll(
                'SELECT topic_id, COUNT(*) AS cnt FROM ' . $db->table('articles')
                . ' WHERE topic_id > 0 GROUP BY topic_id'
            );
            foreach ($rows as $row) {
                $articleCounts[(int)$row['topic_id']] = (int)$row['cnt'];
            }
        } catch (\Throwable $e) {
            $articleCounts = [];
        }

        $this->adminDisplay('topic_list', [
            'topics'        => $topics,
            'articleCounts' => $articleCounts,
            'admin'         => $this->getAdmin(),
        ]);
    }

    /**
     * 新增专题
     */
    public function create() {
        $topicModel = $this->model('Topic');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->store($topicModel, 0);
        }

        $templates = $this->getTopicTemplates();

        $this->adminDisplay('topic_form', [
            'action'     => 'create',
            'topic'      => [],
            'templates'  => $templates,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 编辑专题
     */
    public function edit() {
        $topicModel = $this->model('Topic');
        $id = (int)input('id', 0, 'get');

        if ($id <= 0) {
            redirect(admin_url('Topic'));
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->store($topicModel, $id);
        }

        $topic = $topicModel->findById($id);
        if (!$topic) {
            redirect(admin_url('Topic'));
        }

        $templates = $this->getTopicTemplates();

        $this->adminDisplay('topic_form', [
            'action'     => 'edit',
            'topic'      => $topic,
            'templates'  => $templates,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 删除专题
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Topic'));
        }
        $topicModel = $this->model('Topic');
        $id = (int)input('id', 0, 'post');

        if ($id <= 0) {
            redirect(admin_url('Topic'));
        }

$topic = $topicModel->findById($id);
        $result = $topicModel->deleteWithCheck($id);
        if ($result === true) {
            Log::record('topic', 'delete', $id, $topic['title'] ?? '');

            // 静态化：专题记录已出库，传入别名以定位待删除的静态文件
            \qbcms\Core\StaticHtml::trigger('topic', ['id' => $id, 'alias' => $topic['alias'] ?? ''], 'delete');
            $this->clearTplCache();

            redirect(admin_url('Topic') . '&deleted=1');
        } else {
            redirect(admin_url('Topic') . '&error=' . urlencode($result));
        }
    }

/**
     * 获取可选的专题模板列表（递归扫描子目录）
     */
    private function getTopicTemplates() {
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
     * 专题列表页模板候选（只列列表类，避免把详情模板选进聚合页）
     */
    private function getTopicListTemplates() {
        $dir = TEMPLATE_PATH . '/' . site_config('template', DEFAULT_TEMPLATE);
        return \scan_list_templates($dir, ['topic_list']);
    }

    /**
     * 专题列表页设置（/topic/ 的封面图、SEO 与模板）
     *
     * 单个专题的封面与模板仍在该专题编辑页维护，这里只管聚合页本身。
     */
    public function settings() {
        if (!$this->hasPermission('topic')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $this->adminDisplay('topic_settings', [
            'pageSettings' => [
                'image'           => (string)site_config('topic_list_image', ''),
                'seo_title'       => (string)site_config('topic_list_seo_title', ''),
                'seo_keywords'    => (string)site_config('topic_list_seo_keywords', ''),
                'seo_description' => (string)site_config('topic_list_seo_description', ''),
                'template'        => (string)site_config('topic_list_template', ''),
            ],
            'templates' => $this->getTopicListTemplates(),
        ]);
    }

    /**
     * 保存专题列表页设置
     */
    public function saveSettings() {
        if (!$this->hasPermission('topic')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Topic'));
        }
        save_site_configs([
            'topic_list_image'           => input('topic_list_image', '', 'post'),
            'topic_list_seo_title'       => input('topic_list_seo_title', '', 'post'),
            'topic_list_seo_keywords'    => input('topic_list_seo_keywords', '', 'post'),
            'topic_list_seo_description' => input('topic_list_seo_description', '', 'post'),
            'topic_list_template'        => input('topic_list_template', '', 'post'),
        ]);
        Log::record('topic', 'edit', 0, '专题列表页设置');
        try {
            \qbcms\Core\StaticHtml::trigger('topic', 0, 'edit');
        } catch (\Throwable $e) {
            // 静态刷新失败不影响设置保存
        }
        redirect(admin_url('Topic', 'settings') . '&saved=1');
    }

    /**
     * 保存专题数据（创建或更新）
     */
    private function store($topicModel, $id) {
        $title       = input('title', '', 'post');
        $alias       = input('alias', '', 'post');
        $description = input('description', '', 'post');
        $image       = input('image', '', 'post');
        $template    = input('template', '', 'post');
        $sort        = (int)input('sort', 0, 'post');
        $status      = (int)input('status', 1, 'post');

        if (empty($title)) {
            $action = $id > 0 ? 'edit' : 'create';
            $url = $id > 0 ? admin_url('Topic', $action, ['id' => $id]) : admin_url('Topic', $action);
            redirect($url . '&error=' . urlencode('专题标题不能为空'));
        }

        // 别名格式校验：只允许字母、数字、短横线
        if (!empty($alias)) {
            $alias = preg_replace('/[^a-zA-Z0-9\-]/', '', $alias);
            $alias = trim($alias, '-');
        }

        // 别名唯一性校验
        if (!empty($alias) && $topicModel->aliasExists($alias, $id)) {
            $action = $id > 0 ? 'edit' : 'create';
            $url = $id > 0 ? admin_url('Topic', $action, ['id' => $id]) : admin_url('Topic', $action);
            redirect($url . '&error=' . urlencode('专题别名 "' . $alias . '" 已被使用，请更换'));
        }

        $data = [
            'title'       => $title,
            'alias'       => $alias,
            'keywords'    => input('keywords', '', 'post'),
            'seo_title'   => input('seo_title', '', 'post'),
            'description' => $description,
            'image'       => $image,
            'template'    => $template,
            'sort'        => $sort,
            'status'      => $status,
        ];

if ($id > 0) {
            $topicModel->edit($id, $data);
            Log::record('topic', 'edit', $id, $title);
            $savedId = $id;
        } else {
            $newId = $topicModel->add($data);
            Log::record('topic', 'add', $newId, $title);
            $savedId = (int)$newId;
        }

        // 静态化：重新生成专题详情与专题列表
        \qbcms\Core\StaticHtml::trigger('topic', $savedId, $id > 0 ? 'edit' : 'publish');
        $this->clearTplCache();

        redirect(admin_url('Topic') . '&saved=1');
    }
}
