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
            'tree'          => $tree,
            'contentCounts' => $this->contentCounts($tree),
            'modelTitles'   => $this->modelTitles(),
            'admin'         => $this->getAdmin(),
        ]);
    }

    /**
     * 栏目别名建议：按栏目名称生成拼音首字母（表单自动填充用，只读接口）
     * GET admin/index.php?c=Category&a=slug&name=关于我们
     */
    public function slug() {
        header('Content-Type: application/json; charset=utf-8');
        if (!$this->hasPermission('category')) {
            http_response_code(403);
            echo json_encode(['alias' => '']);
            return;
        }
        $name  = trim((string)input('name', '', 'get'));
        $alias = function_exists('pinyin_initials') ? pinyin_initials($name) : '';
        echo json_encode(['alias' => $alias], JSON_UNESCAPED_UNICODE);
    }

    /**
     * 按栏目统计内容数：article → articles 表；自定义模型 → 其数据表按 category_id 计数；
     * 无 category_id 列的内容表（如专题/单页）→ 按整表内容数统计
     * @param array $tree 栏目树
     * @return array catId => int
     */
    private function contentCounts(array $tree) {
        $db = \qbcms\Core\Database::getInstance();
        $registry = \qbcms\Core\ModelRegistry::instance();
        $counts = [];
        $customTables = [];   // 模型名 => ['table'=>表名,'by_cat'=>bool] 或 null（表不可用）

        foreach ($tree as $cat) {
            $catId = (int)$cat['id'];
            $catModel = strtolower(trim((string)($cat['model'] ?? 'article')));
            if ($catModel === '' || $catModel === 'article') {
                $counts[$catId] = $db->count('articles', 'category_id = ?', [$catId]);
                continue;
            }
            if (!array_key_exists($catModel, $customTables)) {
                $customTables[$catModel] = $this->probeContentTable($db, $registry, $catModel);
            }
            $probe = $customTables[$catModel];
            if ($probe === null) {
                $counts[$catId] = 0;
            } elseif (!empty($probe['by_cat'])) {
                $counts[$catId] = $db->count($probe['table'], 'category_id = ?', [$catId]);
            } else {
                // 无 category_id 列：按整表内容数统计
                $counts[$catId] = $db->count($probe['table']);
            }
        }
        return $counts;
    }

    /**
     * 探测模型内容表：返回 ['table'=>不含前缀表名,'by_cat'=>是否含 category_id]；表不可用返回 null
     * @param \qbcms\Core\Database $db
     * @param \qbcms\Core\ModelRegistry $registry
     * @param string $model
     * @return array|null
     */
    private function probeContentTable($db, $registry, $model) {
        $table = $registry->table($model);
        if ($table === null || $table === '') {
            return null;
        }
        try {
            $db->fetch('SELECT category_id FROM ' . $db->table($table) . ' LIMIT 1', []);
            return ['table' => (string)$table, 'by_cat' => true];
        } catch (\Throwable $e) {
            // 无 category_id 列：确认表可查询后按整表统计
            try {
                $db->fetch('SELECT 1 FROM ' . $db->table($table) . ' LIMIT 1', []);
                return ['table' => (string)$table, 'by_cat' => false];
            } catch (\Throwable $e2) {
                return null;
            }
        }
    }

    /**
     * 模型标识 => 模型名称 映射（栏目列表「模型」列展示用）
     * 取全部已注册模型（含停用），名称缺失时回落为模型标识。
     * @return array
     */
    private function modelTitles() {
        $registry = \qbcms\Core\ModelRegistry::instance();
        $titles = [];
        foreach ($registry->all() as $name => $def) {
            $name = strtolower(trim((string)$name));
            if ($name === '') {
                continue;
            }
            $titles[$name] = (isset($def['title']) && $def['title'] !== '') ? (string)$def['title'] : $name;
        }
        if (!isset($titles['article'])) {
            $titles['article'] = '文章';
        }
        // 留言不是注册模型，但可作为栏目类型（导航入口指向留言本）
        if (!isset($titles['guestbook'])) {
            $titles['guestbook'] = '留言';
        }
        return $titles;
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
        $categoryModel->ensureTopicColumn();
        $categoryModel->ensurePageColumn();
        $categoryModel->ensureLinkColumns();

        $this->adminDisplay('category_form', [
            'action'      => 'create',
            'topics'      => $this->topicOptions(0),
            'currentTopicId' => 0,
            'pages'       => $this->pageOptions(0),
            'currentPageId' => 0,
            'category'    => [],
            'tree'        => $tree,
            'templates'   => $templates,
            'templateGroups' => $categoryModel->getTemplatesGrouped('article'),
            'hasContent'  => false,
            'moveTargets' => [],
'models'      => $this->modelOptions(),
            'memberRoles' => $this->memberRoleOptions(),
            'accessSummary' => [],
            'boundPage'   => null,
            'admin'       => $this->getAdmin(),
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

        $categoryModel->ensureTopicColumn();
        $categoryModel->ensurePageColumn();
        $categoryModel->ensureLinkColumns();
        $category = $categoryModel->findById($id);
        if (!$category) {
            redirect(admin_url('Category'));
        }

        $tree = $categoryModel->getTree(0, 0, false);
        $templates = $categoryModel->getTemplates();
        $boundModel = strtolower(trim((string)($category['model'] ?? 'article')));
        if ($boundModel === '') { $boundModel = 'article'; }
        $hasContent = $this->categoryContentCount($id, $boundModel) > 0;
        $moveTargets = [];
        foreach ($tree as $node) {
            if ((int)$node['id'] === $id) {
                continue;
            }
            $nodeModel = strtolower(trim((string)($node['model'] ?? 'article')));
            if ($nodeModel === '') { $nodeModel = 'article'; }
            if ($nodeModel === $boundModel) {
                $moveTargets[] = $node;
            }
        }

// 单页模型栏目：取已绑定的单页，供表单内嵌「单页内容」区回填
        $boundPage = null;
        if ($boundModel === 'page') {
            $pageModel = $this->model('Page');
            $pageModel->ensureCategoryColumn();
            $boundPage = $pageModel->findByCategory($id);
        }

        $this->adminDisplay('category_form', [
            'action'      => 'edit',
            'category'    => $category,
            'tree'        => $tree,
            'templates'   => $templates,
            'templateGroups' => $categoryModel->getTemplatesGrouped($boundModel),
            'hasContent'  => $hasContent,
            'moveTargets' => $moveTargets,
            'models'      => $this->modelOptions(),
            'memberRoles' => $this->memberRoleOptions(),
            'accessSummary' => $this->accessSummary($category),
            'boundPage'   => $boundPage,
            'topics'      => $this->topicOptions((int)($category['topic_id'] ?? 0)),
            'currentTopicId' => (int)($category['topic_id'] ?? 0),
            'pages'       => $this->pageOptions((int)($category['page_id'] ?? 0)),
            'currentPageId' => (int)($category['page_id'] ?? 0),
            'admin'       => $this->getAdmin(),
        ]);
    }

    /**
     * 栏目「当前生效」摘要（只读展示，供栏目表单页头使用）
     *
     * 与前台判定同源：全部取 ContentCapabilities 的现有函数，不重复实现任何规则，
     * 因此摘要展示的结论与实际生效判定一致。仅编辑态调用——新建态尚无已保存状态，
     * 任何静态推算都会随表单改动而过期，故不展示。
     *
     * @param array $category 栏目数据行
     * @return array [['label'=>string,'value'=>string,'state'=>'ok'|'limited'|'off'], ...]
     */
    private function accessSummary(array $category) {
        $cap  = '\qbcms\Core\ContentCapabilities';
        $name = (string)($category['model'] ?? 'article');

        $roleMap = [];
        foreach ($this->memberRoleOptions() as $roleRow) {
            $roleMap[(int)$roleRow['id']] = (string)$roleRow['name'];
        }
        $roleNames = [];
        foreach ((array)$cap::categoryRoles($category) as $rid) {
            $rid = (int)$rid;
            if ($rid > 0) {
                $roleNames[] = isset($roleMap[$rid]) ? $roleMap[$rid] : ('角色 #' . $rid);
            }
        }

        $out = [];

        $visible = ((int)($category['is_visible'] ?? 1)) === 1;
        $out[] = [
            'label' => '前台导航',
            'value' => $visible ? '显示' : '隐藏（仍可直链访问）',
            'state' => $visible ? 'ok' : 'off',
        ];

        if ($name === 'article') {
            $limited = $cap::categoryReadLimited($category);
            $out[] = [
                'label' => '正文',
                'value' => $limited
                    ? ($roleNames ? ('仅指定角色可读：' . implode('、', $roleNames)) : '仅登录会员可读')
                    : '公开（游客可读）',
                'state' => $limited ? 'limited' : 'ok',
            ];
            return $out;
        }

        $modelDef  = null;
        $modelOpts = [];
        try {
            $modelDef = \qbcms\Core\ModelRegistry::instance()->get($name);
        } catch (\Throwable $e) {
            $modelDef = null;
        }
        if (is_array($modelDef)) {
            $modelOpts = (isset($modelDef['options']) && is_array($modelDef['options'])) ? $modelDef['options'] : [];
        }

        // 系统内置模型（单页 / 专题）不走字段级可见性，仅展示栏目可见性
        if (is_array($modelDef) && !empty($modelDef['is_system'])) {
            return $out;
        }

        $fieldLabels = [];
        if (is_array($modelDef) && isset($modelDef['fields']) && is_array($modelDef['fields'])) {
            foreach ($modelDef['fields'] as $fName => $fDef) {
                $fLabel = (isset($fDef['label']) && $fDef['label'] !== '') ? (string)$fDef['label'] : (string)$fName;
                $fieldLabels[(string)$fName] = $fLabel;
            }
        }

        if (!$cap::categoryRestrictEnabled($category, $modelOpts)) {
            $out[] = ['label' => '字段', 'value' => '不隐藏（游客可见全部字段）', 'state' => 'ok'];
        } else {
            $fields = $cap::restrictedFields($modelOpts);
            if (empty($fields)) {
                $out[] = ['label' => '正文', 'value' => '整篇需登录后查看', 'state' => 'limited'];
            } else {
                $labels = [];
                foreach ($fields as $f) {
                    $labels[] = isset($fieldLabels[(string)$f]) ? $fieldLabels[(string)$f] : (string)$f;
                }
                $out[] = ['label' => '字段', 'value' => '未登录时隐藏：' . implode('、', $labels), 'state' => 'limited'];
            }
        }

        // 角色白名单只在「字段级可见性」启用时才作用于自定义模型内容
        // （栏目「仅会员可读全文」只对文章模型生效，文章分支已提前返回）；
        // 无实际作用时不写入「当前生效」摘要，避免栏目曾勾选过角色、后又取消限制时
        // 仍显示「角色：仅限 XX」造成误读。
        if ($roleNames && $cap::categoryRestrictEnabled($category, $modelOpts)) {
            $out[] = ['label' => '角色', 'value' => '仅限 ' . implode('、', $roleNames), 'state' => 'limited'];
        }

        if (!$cap::enabled($modelOpts, 'feature_comment')) {
            $out[] = ['label' => '评论', 'value' => '已关闭', 'state' => 'off'];
        } else {
            $aud = $cap::audience($modelOpts, 'feature_comment');
            if ($aud === $cap::AUDIENCE_ROLE) {
                $audRoles = [];
                foreach ((array)$cap::audienceRoles($modelOpts, 'feature_comment') as $rid) {
                    $rid = (int)$rid;
                    if ($rid > 0) {
                        $audRoles[] = isset($roleMap[$rid]) ? $roleMap[$rid] : ('角色 #' . $rid);
                    }
                }
                $audText = $audRoles ? ('仅指定角色可评论：' . implode('、', $audRoles)) : '仅登录会员可评论';
            } elseif ($aud === $cap::AUDIENCE_MEMBER) {
                $audText = '仅登录会员可评论';
            } else {
                $audText = '游客可评论';
            }
            $out[] = ['label' => '评论', 'value' => $audText, 'state' => 'ok'];
        }

        return $out;
    }

    /**
     * 会员角色下拉数据（供栏目人群白名单使用）
     * @return array [['id'=>int,'name'=>string], ...]
     */
    private function memberRoleOptions() {
        try {
            $roles = (new \model\MemberRoleModel())->getAllRoles();
        } catch (\Throwable $e) {
            $roles = [];
        }
        $out = [];
        foreach ((array)$roles as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            $out[] = ['id' => (int)$row['id'], 'name' => (string)($row['name'] ?? ('角色 #' . (int)$row['id']))];
        }
        return $out;
    }

    /**
     * 删除栏目
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Category'));
        }
        if (!$this->hasPermission('category')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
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

            // 解除单页绑定：单页保留为未归类单页，可继续在「单页管理」维护
            $this->unbindPages($id);

            // 静态 HTML 清理：栏目已出库，清除自身静态文件（含别名目录）并刷新首页
            \qbcms\Core\StaticHtml::trigger('category', [
                'id'    => $id,
                'alias' => (string)($category['alias'] ?? ''),
            ], 'delete');

            redirect(admin_url('Category') . '&deleted=1');
        } else {
            redirect(admin_url('Category') . '&error=' . urlencode($result));
        }
    }

    /**
     * 批量操作栏目
     * 支持：batch_show（批量加入导航）、batch_hide（批量移出导航）、
     *       batch_enable（批量启用）、batch_disable（批量停用）、batch_delete（批量删除）
     */
    public function batch() {
        // M1 修复：批量操作强制 POST，防止 CSRF
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Category'));
        }
        if (!$this->hasPermission('category')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $categoryModel = $this->model('Category');
        $action = input('batch_action', '', 'post');
        $ids = input('ids', [], 'post');

        if (empty($action) || empty($ids) || !is_array($ids)) {
            redirect(admin_url('Category') . '&error=' . urlencode('请选择要操作的栏目'));
        }

        $validActions = ['batch_show', 'batch_hide', 'batch_enable', 'batch_disable', 'batch_delete'];
        if (!in_array($action, $validActions, true)) {
            redirect(admin_url('Category') . '&error=' . urlencode('不支持的批量操作'));
        }

        switch ($action) {
            case 'batch_show':
                $count = $categoryModel->batchUpdateVisible($ids, 1);
                $this->refreshStaticAfterBatch($categoryModel, $ids, 'edit');
                redirect(admin_url('Category') . '&saved=1&batch_count=' . $count);
                break;

            case 'batch_hide':
                $count = $categoryModel->batchUpdateVisible($ids, 0);
                $this->refreshStaticAfterBatch($categoryModel, $ids, 'edit');
                redirect(admin_url('Category') . '&saved=1&batch_count=' . $count);
                break;

            case 'batch_enable':
                $count = $categoryModel->batchUpdateStatus($ids, 1);
                $this->refreshStaticAfterBatch($categoryModel, $ids, 'edit');
                redirect(admin_url('Category') . '&saved=1&batch_count=' . $count);
                break;

            case 'batch_disable':
                $count = $categoryModel->batchUpdateStatus($ids, 0);
                $this->refreshStaticAfterBatch($categoryModel, $ids, 'edit');
                redirect(admin_url('Category') . '&saved=1&batch_count=' . $count);
                break;

            case 'batch_delete':
                // 静态清理需在删除前取出各栏目别名（删除后行已不存在，无法定位旧静态文件）
                $aliasMap = $this->collectAliases($categoryModel, $ids);
                $result = $categoryModel->batchDelete($ids);
                $successCount = count($result['success']);
                $failCount = count($result['fail']);

// 逐条清理已成功删除栏目的静态文件，并解除单页绑定（单页保留）
                foreach ($result['success'] as $deletedId) {
                    $this->unbindPages((int)$deletedId);
                    \qbcms\Core\StaticHtml::trigger('category', [
                        'id'    => (int)$deletedId,
                        'alias' => (string)($aliasMap[(int)$deletedId] ?? ''),
                    ], 'delete');
                }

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
     * 单条切换栏目开关
     * POST: id / field=status|is_visible / value（可选，缺省取反）
     * status 控制栏目能不能用（停用=前台 404）；is_visible 只控制是否进前台导航
     */
    public function toggle() {
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Category'));
        }
        if (!$this->hasPermission('category')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $id    = (int)input('id', 0, 'post');
        $field = (string)input('field', '', 'post');
        if ($id <= 0 || !in_array($field, ['status', 'is_visible'], true)) {
            redirect(admin_url('Category') . '&error=' . urlencode('切换参数无效'));
        }
        $categoryModel = $this->model('Category');
        $category = $categoryModel->findById($id);
        if (!is_array($category)) {
            redirect(admin_url('Category') . '&error=' . urlencode('栏目不存在'));
        }
        if (!$categoryModel->hasColumn($field)) {
            redirect(admin_url('Category') . '&error=' . urlencode('当前数据库缺少该字段'));
        }
        $current  = (int)($category[$field] ?? 1) === 1 ? 1 : 0;
        $valueRaw = (string)input('value', '', 'post');
        $next     = $valueRaw === '' ? ($current === 1 ? 0 : 1) : ((int)$valueRaw === 1 ? 1 : 0);
        if ($next !== $current) {
            $categoryModel->updateById($id, [$field => $next]);
            try {
                Log::record('category', 'toggle', $id, (string)($category['name'] ?? ''));
            } catch (\Throwable $e) {
            }
            \qbcms\Core\StaticHtml::trigger('category', [
                'id'    => $id,
                'alias' => (string)($category['alias'] ?? ''),
            ], 'edit');
        }
        redirect(admin_url('Category') . '&saved=1');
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
        $status      = (int)input('status', 1, 'post') === 1 ? 1 : 0;
        $isVisible   = (int)input('is_visible', 0, 'post');
        $memberRead  = (int)input('member_read', 0, 'post');
        $memberPost  = (int)input('member_post', 0, 'post');
        // 栏目人群角色白名单（多选）与受限字段策略（inherit/on/off）
        $memberRolesRaw = (isset($_POST['member_roles']) && is_array($_POST['member_roles'])) ? $_POST['member_roles'] : [];
        $memberRoles    = [];
        foreach ($memberRolesRaw as $rid) {
            $rid = (int)$rid;
            if ($rid > 0 && !in_array($rid, $memberRoles, true)) {
                $memberRoles[] = $rid;
            }
        }
        $memberRestrict = strtolower(trim((string)input('member_restrict', 'inherit', 'post')));
        if (!in_array($memberRestrict, ['inherit', 'on', 'off'], true)) {
            $memberRestrict = 'inherit';
        }
        $keywords    = input('keywords', '', 'post');
        $seoTitle    = input('seo_title', '', 'post');

// 栏目绑定的内容模型：白名单校验，非法/未注册/已停用一律回退文章模型
        $model = strtolower(trim((string)input('model', 'article', 'post')));
        if ($model === '' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $model) || !$this->isUsableModel($model)) {
            $model = 'article';
        }

        // 入口型模型（专题/单页/留言/友链）只承载一个固定页面，强制为顶级栏目：
        // 前端不显示「添加子栏」，后端在此兜底，防止手工构造 POST 绕过
        if (in_array($model, ['page', 'topic', 'guestbook', 'link'], true)) {
            $parentId = 0;
        }

        // 单页模型：模板设置只有一个「单页模板」，统一写入 template 字段；详情模板不再适用
        if ($model === 'page') {
            $template = input('page_template', '', 'post');
            $articleTemplate = '';
        }

        // 单页模型：可绑定已有单页（page_id>0），此时栏目只作入口，不再承载内容
        $pageBindId = (int)input('page_id', 0, 'post');
        if ($model !== 'page') {
            $pageBindId = 0;
        } elseif ($pageBindId > 0) {
            $pageExists = false;
            try {
                $pageRow = $this->model('Page')->findById($pageBindId);
                $pageExists = is_array($pageRow) && (int)($pageRow['id'] ?? 0) === $pageBindId;
            } catch (\Throwable $e) {
                $pageExists = false;
            }
            if (!$pageExists) {
                $pageBindId = 0;
            }
        }

        // 留言模型：栏目只作导航入口，模板不参与渲染，清空模板字段避免存入无效值
        if ($model === 'guestbook') {
            $template = '';
            $articleTemplate = '';
        }

        // 友链模型：栏目只承载 /link/ 展示页，模板由 ListController 固定为 link/list，
        // 清空模板字段，避免用户在表单里选到不匹配的模板
        if ($model === 'link') {
            $template = '';
            $articleTemplate = '';
        }

        // 专题模型：栏目可关联一个已启用的专题，导航链接据此指向 /topic/{专题别名}/
        $topicId = (int)input('topic_id', 0, 'post');
        if ($model !== 'topic') {
            // 换绑离开专题模型时清空关联，避免残留值影响其它模型
            $topicId = 0;
        } elseif ($topicId > 0) {
            $topicOk = false;
            try {
                $topicRow = $this->model('Topic')->findById($topicId);
                $topicOk = is_array($topicRow) && (int)($topicRow['status'] ?? 0) === 1;
            } catch (\Throwable $e) {
                $topicOk = false;
            }
            if (!$topicOk) {
                $topicId = 0;
            }
        }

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
        // 别名与系统保留字 / 模型 URL 前缀的冲突守卫（放行别名 == 本栏目所绑模型前缀）
        if (!empty($alias)) {
            $this->assertAliasAvailable($alias, $model, $id);
        }

        // 模板治理：只允许当前主题下真实存在的模板文件；失效值保留原值并提示，不静默清空
        $catOld = $id > 0 ? $categoryModel->findById($id) : null;
        $allowedTemplates = array_values($categoryModel->getTemplates());
        $tplWarn = [];
        $tplChecks = [
            ['field' => 'template', 'label' => ($model === 'page' ? '单页模板' : '列表模板'), 'value' => (string)$template],
            ['field' => 'article_template', 'label' => '详情模板', 'value' => (string)$articleTemplate],
        ];
        foreach ($tplChecks as $idx => $check) {
            $tplVal = trim((string)$check['value']);
            if ($tplVal === '' || in_array($tplVal, $allowedTemplates, true)) {
                continue;
            }
            $oldVal = is_array($catOld) ? (string)($catOld[$check['field']] ?? '') : '';
            $tplChecks[$idx]['value'] = $oldVal;
            $tplWarn[] = $check['label'] . '「' . $tplVal . '」在当前主题中不存在，已保留原值';
        }
        $template = (string)$tplChecks[0]['value'];
        $articleTemplate = (string)$tplChecks[1]['value'];

        // 换绑守卫：栏目已有内容时禁止直接改绑模型，先迁移或清空
        if ($id > 0 && is_array($catOld)) {
            $oldModel = strtolower(trim((string)($catOld['model'] ?? 'article')));
            if ($oldModel === '') {
                $oldModel = 'article';
            }
            if ($oldModel !== $model) {
                $contentCount = $this->categoryContentCount($id, $oldModel);
                if ($contentCount > 0) {
                    redirect(admin_url('Category', 'edit', ['id' => $id]) . '&error=' . urlencode(
                        '该栏目还有 ' . $contentCount . ' 条「' . $oldModel . '」内容，不能直接换绑模型。'
                        . '请先用「迁移内容」把内容转到同模型栏目，或清空内容后再换绑。'
                    ));
                    return;
                }
            }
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
        if ($categoryModel->hasColumn('status')) {
            $data['status'] = $status;
        }
        if ($categoryModel->hasColumn('is_visible')) {
            $data['is_visible'] = $isVisible;
        }
        // 栏目关联专题（仅专题模型使用）
        if ($categoryModel->hasColumn('topic_id')) {
            $data['topic_id'] = (int)$topicId;
        }
        // 栏目绑定单页（仅单页模型使用；0=新建单页）
        if ($categoryModel->hasColumn('page_id')) {
            $data['page_id'] = $model === 'page' ? (int)$pageBindId : 0;
        }
// 栏目级「仅会员可读」：老库缺列时静默跳过，由 ModelSchema::ensure() 自愈补列
        if ($categoryModel->hasColumn('member_read')) {
            $data['member_read'] = $memberRead;
        }
        // 栏目级「允许会员投稿」：与模型级投稿开关共同决定会员端入口
        if ($categoryModel->hasColumn('member_post')) {
            $data['member_post'] = $memberPost;
        }
        // 栏目人群角色白名单（逗号分隔角色 ID；空 = 任意登录会员）
        if ($categoryModel->hasColumn('member_roles')) {
            $data['member_roles'] = implode(',', $memberRoles);
        }
        // 栏目受限字段策略（inherit / on / off）
        if ($categoryModel->hasColumn('member_restrict')) {
            $data['member_restrict'] = $memberRestrict;
        }
        if ($categoryModel->hasColumn('model')) {
            $data['model'] = $model;
        }

        // 通用转向：读取并按类型校验；入口型栏目（专题/留言/已绑定单页）自身已有目标，不参与
        $linkType = strtolower(trim((string)input('link_type', 'default', 'post')));
        $linkUrlRaw = trim((string)input('link_url', '', 'post'));
        $linkTarget = (int)input('link_target', 0, 'post') === 1 ? 1 : 0;
        $linkWarn = '';
        if (!in_array($linkType, ['default', 'category', 'content', 'external', 'file', 'mail'], true)) {
            $linkType = 'default';
        }
        if ($model === 'topic' || $model === 'guestbook' || ($model === 'page' && $pageBindId > 0)) {
            $linkType = 'default';
            $linkUrlRaw = '';
        }
        $linkUrl = '';
        if ($linkType !== 'default') {
            $linkOk = false;
            try {
                if ($linkType === 'category') {
                    $cid = (int)$linkUrlRaw;
                    $linkOk = $cid > 0 && $cid !== (int)$id && is_array($categoryModel->findById($cid));
                } elseif ($linkType === 'content') {
                    $pid = (int)$linkUrlRaw;
                    $linkOk = $pid > 0 && is_array($this->model('Page')->findById($pid));
                } elseif ($linkType === 'external') {
                    $linkOk = (bool)preg_match('#^https?://#i', $linkUrlRaw);
                } elseif ($linkType === 'file') {
                    $linkOk = ($linkUrlRaw !== '' && (strpos($linkUrlRaw, '/') === 0 || strpos($linkUrlRaw, 'uploads/') === 0));
                } elseif ($linkType === 'mail') {
                    $linkOk = (bool)filter_var($linkUrlRaw, FILTER_VALIDATE_EMAIL);
                }
            } catch (\Throwable $e) {
                $linkOk = false;
            }
            if ($linkOk) {
                $linkUrl = $linkUrlRaw;
            } else {
                $linkWarn = '链接设置「' . $linkUrlRaw . '」无效，已回退为默认行为';
                $linkType = 'default';
            }
        }
        if ($linkType !== 'external' && $linkType !== 'file') {
            $linkTarget = 0;
        }
        if ($categoryModel->hasColumn('link_type')) {
            $data['link_type'] = $linkType;
            $data['link_url'] = $linkUrl;
            $data['link_target'] = $linkTarget;
        }

        // 联动提醒：栏目开了投稿但模型没开 → 会员端不会出现入口，保存后给出提示
        $warnList = $tplWarn;
        if ($linkWarn !== '') {
            $warnList[] = $linkWarn;
        }
        if ($memberPost === 1) {
            try {
                if (!\qbcms\Core\ModelRegistry::instance()->allowsMemberPost($model)) {
                    $warnList[] = '该栏目已允许会员投稿，但模型「' . $model . '」的「允许前台投稿」尚未开启，会员端暂不会出现该栏目，请到内容模型里一并开启。';
                }
            } catch (\Throwable $e) {
            }
        }
        // 别名与本栏目所绑模型访问前缀相同时（如 download/、product/、case/）：
        // 前台路由按「栏目别名优先」进入栏目模板，这里明确告知，避免误以为是模型直达页。
        if ($alias !== '' && $model !== '' && $model !== 'article') {
            try {
                $def = \qbcms\Core\ModelRegistry::instance()->get($model);
                if (is_array($def)) {
                    $opts = isset($def['options']) && is_array($def['options']) ? $def['options'] : [];
                    $mode = isset($opts['url_mode']) ? strtolower(trim((string)$opts['url_mode'])) : 'prefix';
                    $prefix = isset($opts['url_prefix']) ? strtolower(trim((string)$opts['url_prefix'])) : '';
                    if ($prefix === '') {
                        $prefix = strtolower($model);
                    }
                    if ($mode !== 'category' && $prefix !== '' && $prefix === strtolower($alias)) {
                        $warnList[] = '栏目别名与模型「' . $model . '」的访问前缀相同，前台优先按栏目模板展示（/' . $alias . '/ 进入本栏目），模型直达列表请用 /content/' . $model . '/。';
                    }
                }
            } catch (\Throwable $e) {
            }
        }
        $postWarn = empty($warnList) ? '' : '&warn=' . urlencode(implode('；', $warnList));

        if ($id > 0) {
            // 取改名前的别名，供静态刷新清理旧别名目录
            $before   = $categoryModel->findById($id);
            $oldAlias = is_array($before) ? (string)($before['alias'] ?? '') : '';

$categoryModel->updateById($id, $data);
            Log::record('category', 'edit', $id, $name);

            // 单页模型栏目：绑定已有单页时只记录绑定，不创建/覆盖内容；
            // 栏目已配置转向时，内容不再参与渲染，跳过单页同步避免产生无意义的页面
            if ($linkType !== 'default') {
                $pageWarn = [];
            } elseif ($model === 'page' && $pageBindId > 0) {
                $this->detachAutoPage($id);
                $pageWarn = [];
            } else {
                $pageWarn = $this->syncBoundPage($id, $model, $data, $status);
            }
            if (!empty($pageWarn)) {
                $warnList = array_merge($warnList, $pageWarn);
                $postWarn = '&warn=' . urlencode(implode('；', $warnList));
            }

            // 静态 HTML 更新：按动作增量刷新本栏目（含旧别名目录清理与首页刷新），
            // 开关判定与缓存失效统一由 StaticHtml::trigger() 承载
            \qbcms\Core\StaticHtml::trigger('category', [
                'id'        => $id,
                'alias'     => $alias,
                'old_alias' => $oldAlias,
            ], 'edit');

            // 有联动提醒时回到编辑页展示提示，避免提示在列表页无处显示
            $backUrl = $postWarn !== ''
                ? admin_url('Category', 'edit', ['id' => $id]) . '&saved=1' . $postWarn
                : admin_url('Category') . '&saved=1';
            redirect($backUrl);
        } else {
$data['create_time'] = time();
            $newId = $categoryModel->insert($data);
            Log::record('category', 'add', $newId, $name);

            // 单页模型栏目：绑定已有单页时只记录绑定；未绑定则建栏目同时建一篇单页
            // 已配置转向时不生成单页，避免建出永远不会被访问的页面
            if ($linkType !== 'default') {
                $pageWarn = [];
            } elseif ($model === 'page' && $pageBindId > 0) {
                $pageWarn = [];
            } else {
                $pageWarn = $this->syncBoundPage((int)$newId, $model, $data, $status);
            }
            if (!empty($pageWarn)) {
                $warnList = array_merge($warnList, $pageWarn);
                $postWarn = '&warn=' . urlencode(implode('；', $warnList));
            }

            // 静态 HTML 更新：新增栏目后生成其静态页
            \qbcms\Core\StaticHtml::trigger('category', [
                'id'    => (int)$newId,
                'alias' => $alias,
            ], 'publish');

            $backUrl = $postWarn !== ''
                ? admin_url('Category', 'edit', ['id' => (int)$newId]) . '&saved=1' . $postWarn
                : admin_url('Category') . '&saved=1';
            redirect($backUrl);
        }
    }

/**
     * 解除本栏目原先自动创建的单页绑定（改为绑定已有单页时调用，单页本身保留）
     * @param int $catId
     * @return void
     */
    private function detachAutoPage($catId) {
        $catId = (int)$catId;
        if ($catId <= 0) {
            return;
        }
        try {
            $this->model('Page')->unbindCategory($catId);
        } catch (\Throwable $e) {
        }
    }

    /**
     * 解除单页与栏目的绑定（栏目删除时调用，单页本身保留）
     * @param int $catId
     * @return void
     */
    private function unbindPages($catId) {
        $catId = (int)$catId;
        if ($catId <= 0) {
            return;
        }
        try {
            $pageModel = $this->model('Page');
            $pageModel->unbindCategory($catId);
        } catch (\Throwable $e) {
        }
    }

    /**
     * 同步栏目绑定的单页（单页模型栏目 ↔ 单页一对一）
     *
     * 绑定 page 模型时：按表单里的「单页内容」创建或更新一篇单页，并绑定到本栏目；
     * 栏目改绑其它模型时：解除原绑定，单页保留为未归类单页（可在「单页管理」继续维护）。
     *
     * @param int    $catId     栏目 ID
     * @param string $model     栏目绑定的模型
     * @param array  $catData   栏目表单数据（名称/别名/图片/SEO 同时作为单页信息，避免重复填写）
     * @param int    $catStatus 栏目显示状态（单页状态跟随）
     * @return array 提示语列表
     */
    private function syncBoundPage($catId, $model, array $catData, $catStatus) {
        $catId = (int)$catId;
        if ($catId <= 0) {
            return [];
        }
        $pageModel = $this->model('Page');
        if (!$pageModel->ensureCategoryColumn()) {
            return ['pages 表缺少 category_id 列，单页未能绑定到栏目'];
        }

        $bound = $pageModel->findByCategory($catId);

        if ($model !== 'page') {
            if ($bound) {
                $pageModel->unbindCategory($catId);
                return ['栏目已改绑为「' . $model . '」，原单页「' . (string)($bound['name'] ?? '') . '」已保留为未归类单页'];
            }
            return [];
        }

        $warn = [];

        $catName   = (string)($catData['name'] ?? '');
        $catAlias  = (string)($catData['alias'] ?? '');
        $catImage  = (string)($catData['image'] ?? '');
        $catSeo    = (string)($catData['seo_title'] ?? '');
        $catKw     = (string)($catData['keywords'] ?? '');
        $catDesc   = (string)($catData['description'] ?? '');

        // 单页的标题/别名/封面/SEO 默认取栏目同名字段（单页模型下「栏目即页面」）；
        // 显式的 page_* 字段仍可覆盖，兼容接口或批量写入场景
        $pageName     = trim((string)input('page_name', '', 'post'));
        $pageAlias    = trim((string)input('page_alias', '', 'post'));
        $pageContent  = (string)input('page_content', '', 'post');
        $pageImage    = trim((string)input('page_image', '', 'post'));
        $pageSeoTitle = trim((string)input('page_seo_title', '', 'post'));
        $pageKeywords = trim((string)input('page_keywords', '', 'post'));
        $pageDesc     = trim((string)input('page_description', '', 'post'));

        if ($pageName === '') {
            $pageName = $catName !== '' ? $catName : '未命名单页';
        }
        if ($pageImage === '') {
            $pageImage = $catImage;
        }
        if ($pageSeoTitle === '') {
            $pageSeoTitle = $catSeo;
        }
        if ($pageKeywords === '') {
            $pageKeywords = $catKw;
        }
        if ($pageDesc === '') {
            $pageDesc = $catDesc;
        }

        $pageAlias = preg_replace('/[^a-zA-Z0-9\-]/', '', $pageAlias);
        $pageAlias = trim((string)$pageAlias, '-');
        if ($pageAlias === '') {
            $pageAlias = preg_replace('/[^a-zA-Z0-9\-]/', '', $catAlias);
            $pageAlias = trim((string)$pageAlias, '-');
        }
        if ($pageAlias === '') {
            $pageAlias = 'page-' . $catId;
        }

        $excludeId = $bound ? (int)$bound['id'] : 0;
        if ($pageModel->aliasExists($pageAlias, $excludeId)) {
            $warn[] = '单页别名「' . $pageAlias . '」已被其它单页占用，已自动改用 page-' . $catId;
            $pageAlias = 'page-' . $catId;
            if ($pageModel->aliasExists($pageAlias, $excludeId)) {
                $pageAlias .= '-' . time();
            }
        }

        $data = [
            'name'        => $pageName,
            'alias'       => $pageAlias,
            'keywords'    => $pageKeywords,
            'seo_title'   => $pageSeoTitle,
            'description' => $pageDesc,
            'image'       => $pageImage,
            'content'     => $pageContent,
            // 单页状态跟随栏目显示状态，避免栏目可见而单页被隐藏
            'status'      => (int)$catStatus === 1 ? 1 : 0,
            'category_id' => $catId,
        ];

        if ($bound) {
            // 模板沿用单页自身设置；前台渲染时以栏目模板优先
            $pageModel->edit((int)$bound['id'], $data);
        } else {
            $data['template'] = 'about.html';
            $pageModel->add($data);
        }

        return $warn;
    }

    /**
     * 栏目别名冲突守卫：不得与系统保留地址、其它模型的 URL 前缀冲突
     * 放行「别名 == 本栏目所绑定模型的前缀」的绑定情形
     * @param string $alias 栏目别名
     * @param string $model 本栏目绑定的内容模型
     * @param int    $id    栏目 ID（编辑时用于提示回跳）
     */
    private function assertAliasAvailable($alias, $model, $id) {
        $alias = strtolower(trim((string)$alias));
        if ($alias === '') {
            return;
        }
        $editUrl = $id > 0 ? admin_url('Category', 'edit', ['id' => $id]) : admin_url('Category', 'create');
        if (in_array($alias, \qbcms\Core\Manifest::RESERVED_SEGMENTS, true)) {
            redirect($editUrl . '&error=' . urlencode('栏目别名 "' . $alias . '" 与系统保留地址冲突，请更换'));
        }
        $model = strtolower(trim((string)$model));
        $registry = \qbcms\Core\ModelRegistry::instance();
        $models = $registry->all(true);
        foreach ($models as $mname => $mdef) {
            $mname = strtolower(trim((string)$mname));
            if ($mname === '' || !empty($mdef['is_system'])) {
                continue;
            }
            $opts = isset($mdef['options']) && is_array($mdef['options']) ? $mdef['options'] : [];
            $mode = isset($opts['url_mode']) ? strtolower(trim((string)$opts['url_mode'])) : 'prefix';
            if ($mode === 'category') {
                continue;
            }
            $prefix = isset($opts['url_prefix']) ? strtolower(trim((string)$opts['url_prefix'])) : '';
            if ($prefix === '') {
                $prefix = $mname;
            }
            if ($prefix !== '' && $prefix === $alias && $mname !== $model) {
                $title = (isset($mdef['title']) && $mdef['title'] !== '') ? (string)$mdef['title'] : $mname;
                redirect($editUrl . '&error=' . urlencode('栏目别名 "' . $alias . '" 已被内容模型「' . $title . '」用作访问前缀，请更换'));
            }
        }
    }

    /**
     * 统计栏目在某模型下的内容条数（换绑守卫与迁移入口共用）
     */
    private function categoryContentCount($id, $model) {
        $id = (int)$id;
$model = strtolower(trim((string)$model));
        if ($id <= 0 || $model === '') {
            return 0;
        }
        // 单页模型栏目：绑定的一篇单页不算「列表内容」，不参与换绑/删除守卫
        if ($model === 'page') {
            return 0;
        }
        try {
            if ($model === 'article') {
                return (int)$this->db->count('articles', 'category_id = ?', [$id]);
            }
            $dm = \qbcms\Core\DynamicModel::of($model);
            if (!$dm || !in_array('category_id', $dm->allowedColumns(), true)) {
                return 0;
            }
            return (int)$this->db->fetchColumn(
                'SELECT COUNT(*) FROM ' . $dm->fullTable() . ' WHERE category_id = ?',
                [$id]
            );
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 迁移栏目内容：把源栏目的内容整体转到同模型的另一个栏目，可选合并（转完删除源栏目）
     * 强制 POST；两个栏目必须绑定同一模型。
     */
    public function moveContent() {
        if (PHP_SAPI !== 'cli' && (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')) {
            redirect(admin_url('Category'));
        }
        if (!$this->hasPermission('category')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        $categoryModel = $this->model('Category');
        $srcId = (int)input('source_id', 0, 'post');
        $dstId = (int)input('target_id', 0, 'post');
        $merge = ((int)input('merge', 0, 'post') === 1);
        $src = $categoryModel->findById($srcId);
        $dst = $categoryModel->findById($dstId);
        if (!$src || !$dst || $srcId === $dstId) {
            redirect(admin_url('Category') . '&error=' . urlencode('请选择有效的源栏目与目标栏目'));
            return;
        }
        $srcModel = strtolower(trim((string)($src['model'] ?? 'article')));
        $dstModel = strtolower(trim((string)($dst['model'] ?? 'article')));
        if ($srcModel === '') { $srcModel = 'article'; }
        if ($dstModel === '') { $dstModel = 'article'; }
        if ($srcModel !== $dstModel) {
            redirect(admin_url('Category', 'edit', ['id' => $srcId]) . '&error=' . urlencode('两个栏目绑定的模型不同，不能迁移内容'));
            return;
        }
        $count = $this->categoryContentCount($srcId, $srcModel);
        try {
            if ($srcModel === 'article') {
                $this->db->query('UPDATE ' . $this->db->table('articles') . ' SET category_id = ? WHERE category_id = ?', [$dstId, $srcId]);
            } else {
                $dm = \qbcms\Core\DynamicModel::of($srcModel);
                if (!$dm) {
                    throw new \RuntimeException('模型不可用');
                }
                $this->db->query('UPDATE ' . $dm->fullTable() . ' SET category_id = ? WHERE category_id = ?', [$dstId, $srcId]);
            }
        } catch (\Throwable $e) {
            redirect(admin_url('Category', 'edit', ['id' => $srcId]) . '&error=' . urlencode('迁移失败：' . $e->getMessage()));
            return;
        }
        Log::record('category', 'move_content', $srcId, '栏目 ' . $src['name'] . ' 内容迁移到 ' . $dst['name']);
        if ($merge) {
            $del = $categoryModel->deleteWithCheck($srcId);
            if ($del !== true) {
                redirect(admin_url('Category') . '&error=' . urlencode('内容已迁移，但源栏目未能删除：' . (string)$del));
                return;
            }
        }
        \qbcms\Core\StaticHtml::trigger('category', ['id' => $dstId, 'alias' => (string)($dst['alias'] ?? '')], 'edit');
        redirect(admin_url('Category') . '&saved=1&batch_count=' . (int)$count);
    }

/**
     * 批量取栏目别名映射（静态清理需在删除前定位旧文件）
     * @param object $categoryModel
     * @param array  $ids
     * @return array catId => alias
     */
    private function collectAliases($categoryModel, array $ids) {
        $map = [];
        foreach ($ids as $rawId) {
            $catId = (int)$rawId;
            if ($catId <= 0) {
                continue;
            }
            $row = $categoryModel->findById($catId);
            $map[$catId] = is_array($row) ? (string)($row['alias'] ?? '') : '';
        }
        return $map;
    }

    /**
     * 批量操作后按栏目逐条刷新静态产物（显示/隐藏等可见性变更）
     * @param object $categoryModel
     * @param array  $ids    被操作的栏目 ID
     * @param string $action publish|edit
     * @return void
     */
    private function refreshStaticAfterBatch($categoryModel, array $ids, $action = 'edit') {
        $aliasMap = $this->collectAliases($categoryModel, $ids);
        foreach ($aliasMap as $catId => $alias) {
            \qbcms\Core\StaticHtml::trigger('category', [
                'id'    => $catId,
                'alias' => $alias,
            ], $action);
        }
    }

    /**
     * 可绑定的内容模型列表（栏目表单下拉数据源）
     * 仅取处于启用状态的已注册模型；列表/详情默认模板按「模型显式配置优先，
     * 否则派生 {model}_list / {model}_detail」生成，供表单内联动脚本使用。
     * @return array
     */
    private function modelOptions() {
        $registry = \qbcms\Core\ModelRegistry::instance();
        $models = $registry->all(true);

        $options = [];
        foreach ($models as $name => $def) {
            $name = strtolower(trim((string)$name));
            if ($name === '') {
                continue;
            }
            $conf = isset($def['options']) && is_array($def['options']) ? $def['options'] : [];
            $listTpl = (isset($conf['list_template']) && $conf['list_template'] !== '')
                ? (string)$conf['list_template'] : $name . '_list';
            $detailTpl = (isset($conf['detail_template']) && $conf['detail_template'] !== '')
                ? (string)$conf['detail_template'] : $name . '_detail';
            $options[] = [
                'name'            => $name,
                'title'           => (isset($def['title']) && $def['title'] !== '') ? (string)$def['title'] : $name,
                'is_system'       => !empty($def['is_system']),
                'list_template'   => $listTpl,
                'detail_template' => $detailTpl,
            ];
        }

        // 留言：非注册模型，作为栏目类型供导航指向留言本
        if (!in_array('guestbook', array_column($options, 'name'), true)) {
            $options[] = [
                'name'            => 'guestbook',
                'title'           => '留言',
                'is_system'       => true,
                'list_template'   => 'guestbook',
                'detail_template' => 'guestbook',
            ];
        }

        // 友链：同样是非注册模型，作为栏目类型供导航指向 /link/ 展示页；
        // 链接本身在「友情链接」管理里维护，栏目只承载入口与静态化
        if (!in_array('link', array_column($options, 'name'), true)) {
            $options[] = [
                'name'            => 'link',
                'title'           => '友情链接',
                'is_system'       => true,
                'list_template'   => 'link/list',
                'detail_template' => 'link/list',
            ];
        }

        // 兜底：注册表异常时保证文章模型始终可选，避免下拉为空
        if (!in_array('article', array_column($options, 'name'), true)) {
            array_unshift($options, [
                'name'            => 'article',
                'title'           => '文章',
                'is_system'       => true,
                'list_template'   => 'article_list',
                'detail_template' => 'article_detail',
            ]);
        }

        // 分组：「功能页面」与「内容模型」分开呈现——
        // 单页/专题/留言/友情链接不是装内容的容器，而是一个固定页面，混在同一列表里最容易让用户选错。
        $pageTypes = ['page', 'topic', 'guestbook', 'link'];
        foreach ($options as $idx => $opt) {
            $options[$idx]['group'] = in_array($opt['name'], $pageTypes, true) ? 'page' : 'content';
        }

        // 内容模型在前、功能页面在后；组内内置模型在前，其余按名称升序，位置稳定可预期
        usort($options, function ($a, $b) {
            if ($a['group'] !== $b['group']) {
                return $a['group'] === 'content' ? -1 : 1;
            }
            if ($a['is_system'] !== $b['is_system']) {
                return $a['is_system'] ? -1 : 1;
            }
            return strcmp($a['name'], $b['name']);
        });

        return $options;
    }

    /**
     * 可关联的专题列表（供「专题」模型栏目选择，启用的在前，已选中的停用专题也会保留）
     * @param int $currentId 编辑时当前栏目已关联的专题 ID
     * @return array [['id'=>int,'title'=>string,'alias'=>string,'status'=>int], ...]
     */
    private function pageOptions($currentId = 0) {
        $currentId = (int)$currentId;
        $out = [];
        try {
            $pageModel = $this->model('Page');
            $rows = $pageModel->getAll();
        } catch (\Throwable $e) {
            return $out;
        }
        foreach ((array)$rows as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            $status = (int)($row['status'] ?? 0);
            if ($status !== 1 && (int)$row['id'] !== $currentId) {
                continue;
            }
            $out[] = [
                'id'     => (int)$row['id'],
                'name'   => (string)($row['name'] ?? ('单页 #' . (int)$row['id'])),
                'alias'  => (string)($row['alias'] ?? ''),
                'status' => $status,
            ];
        }
        return $out;
    }

    private function topicOptions($currentId = 0) {
        $currentId = (int)$currentId;
        $out = [];
        try {
            $topicModel = $this->model('Topic');
            $rows = $topicModel->getAll();
        } catch (\Throwable $e) {
            return $out;
        }
        foreach ((array)$rows as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            $status = (int)($row['status'] ?? 0);
            if ($status !== 1 && (int)$row['id'] !== $currentId) {
                continue;
            }
            $out[] = [
                'id'     => (int)$row['id'],
                'title'  => (string)($row['title'] ?? ('专题 #' . (int)$row['id'])),
                'alias'  => (string)($row['alias'] ?? ''),
                'status' => $status,
            ];
        }
        return $out;
    }

    /**
     * 模型是否可用于绑定：已注册且状态为启用
     * @param string $model
     * @return bool
     */
    private function isUsableModel($model) {
        $model = strtolower(trim((string)$model));
        if ($model === '') {
            return false;
        }
        // 留言/友链：不是内容模型，但允许作为栏目类型（栏目只作入口，
        // 链接分别指向留言本与友情链接展示页，内容各自在留言管理 / 友情链接管理里维护）
        if ($model === 'guestbook' || $model === 'link') {
            return true;
        }
        $def = \qbcms\Core\ModelRegistry::instance()->get($model);
        return $def !== null && (int)$def['status'] === 1;
    }
}
