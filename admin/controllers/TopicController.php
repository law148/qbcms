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

        $this->adminDisplay('topic_list', [
            'topics' => $topics,
            'admin'  => $this->getAdmin(),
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
        } else {
            $newId = $topicModel->add($data);
            Log::record('topic', 'add', $newId, $title);
        }
        redirect(admin_url('Topic') . '&saved=1');
    }
}
