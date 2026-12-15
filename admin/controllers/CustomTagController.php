<?php
namespace adminc;

use qbcms\Core\Controller;
use model\CustomTagModel;

/**
 * 自定义标签控制器（L3）
 *
 * 管理后台自定义标签（数据源选择器 + 条件配置器 + 循环体模板），
 * 前台模板通过 {qbcms:custom name="xxx"} 引用。
 */
class CustomTagController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 列表：分页 + 关键词搜索 + 状态切换 + 删除
     */
    public function index() {
        $model = new CustomTagModel();
        $keyword = trim(input('keyword', '', 'get'));
        $page = max(1, (int)input('page', 1, 'get'));
        $pageSize = (int)input('pageSize', get_admin_pagesize('custom_tag'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('custom_tag');
        }

        $result = $model->getList($page, $pageSize, $keyword);

        // 状态切换（POST 操作，防 CSRF）
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $toggle = (int)input('toggle', 0, 'post');
            if ($toggle > 0) {
                $tag = $model->findById($toggle);
                if ($tag) {
                    $newStatus = (int)$tag['status'] === 1 ? 0 : 1;
                    $model->updateById($toggle, ['status' => $newStatus, 'update_time' => time()]);
                    // 状态变更后清除缓存，避免前台误用旧状态（缓存与状态联动）
                    $model->clearTagCache($tag['tag_name']);
                    redirect(admin_url('CustomTag', 'index', [
                        'page' => $page, 'pageSize' => $pageSize, 'keyword' => $keyword,
                    ]));
                }
            }
        }

        $this->adminDisplay('custom_tag_list', [
            'tagList'    => $result['list'],
            'total'      => $result['total'],
            'totalPages' => $result['totalPages'],
            'page'       => $result['page'],
            'pageSize'   => $result['pageSize'],
            'keyword'    => $keyword,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 新增表单
     */
public function create() {
        // v1.9.1 条目 5：两个并排入口——默认进「自定义标签」表单，type=html 进「自定义内容」表单
        if (strtolower(trim((string)input('type', '', 'get'))) === 'html') {
            $this->adminDisplay('custom_content_edit', [
                'tag'    => null,
                'isEdit' => false,
                'error'  => '',
                'admin'  => $this->getAdmin(),
            ]);
            return;
        }
        $this->adminDisplay('custom_tag_edit', [
            'tag'       => null,
            'sources'   => CustomTagModel::dataSources(),
            'isEdit'    => false,
            'error'     => '',
            'admin'     => $this->getAdmin(),
        ]);
    }

    /**
     * 编辑表单
     */
    public function edit() {
        $id = (int)input('id', 0, 'get');
        $model = new CustomTagModel();
$tag = $model->findById($id);
        if (!$tag) {
            redirect(admin_url('CustomTag', 'index'));
        }

        // 片段型记录回自己的表单：按记录自身 data_source 判型，不依赖 URL 参数
        if (($tag['data_source'] ?? '') === 'html') {
            $this->adminDisplay('custom_content_edit', [
                'tag'    => $tag,
                'isEdit' => true,
                'error'  => '',
                'admin'  => $this->getAdmin(),
            ]);
            return;
        }

        // 解析已有条件、排序，供表单回显
        $conditions = json_decode($tag['conditions_json'] ?: '', true);
        if (!is_array($conditions)) {
            $conditions = [];
        }
        $condMap = [];
        foreach ($conditions as $item) {
            if (is_array($item) && !empty($item['field'])) {
                $condMap[$item['field']] = $item['value'];
            }
        }
        $orderBy = '';
        $orderDir = 'desc';
        if (!empty($tag['order_by']) && strpos($tag['order_by'], ' ') !== false) {
            list($orderBy, $orderDir) = explode(' ', $tag['order_by'], 2);
        }

        $this->adminDisplay('custom_tag_edit', [
            'tag'       => $tag,
            'conds'     => $condMap,
            'orderBy'   => $orderBy,
            'orderDir'  => $orderDir,
            'sources'   => CustomTagModel::dataSources(),
            'isEdit'    => true,
            'error'     => '',
            'admin'     => $this->getAdmin(),
        ]);
    }

    /**
     * 保存（新增/更新）
     */
    public function store() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('CustomTag', 'index'));
        }

        $id = (int)input('id', 0, 'post');
        $model = new CustomTagModel();
        $oldName = '';

        if ($id > 0) {
            $oldTag = $model->findById($id);
            $oldName = $oldTag['tag_name'] ?? '';
        }

        $data = [
            'tag_name'    => trim(input('tag_name', '', 'post')),
            'tag_desc'    => trim(input('tag_desc', '', 'post')),
            'data_source' => input('data_source', 'article', 'post'),
            'conditions'  => (array)input('conditions', [], 'post'),
            'order_by'    => input('order_by', '', 'post'),
            'order_dir'   => input('order_dir', 'desc', 'post'),
            'limit_num'   => (int)input('limit_num', 10, 'post'),
            'tpl_content' => input('tpl_content', '', 'post'),
            'cache_time'  => (int)input('cache_time', 0, 'post'),
            'status'      => (int)input('status', 1, 'post'),
        ];

// 名称必填
        if ($data['tag_name'] === '') {
            if (($data['data_source'] ?? '') === 'html') {
                $this->adminDisplay('custom_content_edit', [
                    'tag' => [
                        'id'          => $id,
                        'tag_name'    => $data['tag_name'],
                        'tag_desc'    => $data['tag_desc'],
                        'data_source' => 'html',
                        'tpl_content' => $data['tpl_content'],
                        'cache_time'  => $data['cache_time'],
                        'status'      => $data['status'],
                    ],
                    'isEdit' => $id > 0,
                    'error'  => '内容标识不能为空',
                    'admin'  => $this->getAdmin(),
                ]);
                return;
            }
            $this->adminDisplay('custom_tag_edit', [
                'tag'       => $id > 0 ? ($model->findById($id)) : null,
                'conds'     => [],
                'orderBy'   => '',
                'orderDir'  => 'desc',
                'sources'   => CustomTagModel::dataSources(),
                'isEdit'    => $id > 0,
                'error'     => '标签名称不能为空',
                'admin'     => $this->getAdmin(),
            ]);
            return;
        }

// v1.10.1：片段内允许写系统标签，保存前先做结构校验与能力边界校验，
        // 避免语法错误在页面上表现为「空白」或「残留标签」而难以自查
        if (($data['data_source'] ?? '') === 'html') {
            $check = $this->validateFragmentContent($data['tpl_content']);
            if (!$check['valid']) {
                $this->adminDisplay('custom_content_edit', [
                    'tag' => [
                        'id'          => $id,
                        'tag_name'    => $data['tag_name'],
                        'tag_desc'    => $data['tag_desc'],
                        'data_source' => 'html',
                        'tpl_content' => $data['tpl_content'],
                        'cache_time'  => $data['cache_time'],
                        'status'      => $data['status'],
                    ],
                    'isEdit' => $id > 0,
                    'error'  => '内容语法错误：' . $check['message'],
                    'admin'  => $this->getAdmin(),
                ]);
                return;
            }
        }

        $ok = $model->saveTag($data, $id);

        if ($ok) {
            // 名称变更时清除旧缓存
            if ($id > 0 && $oldName !== '' && $oldName !== $data['tag_name']) {
                $model->clearTagCache($oldName);
            }
            $model->clearTagCache($data['tag_name']);

            // 缓存与静态页联动（v1.10.1）：片段可被任意页面引用，无法逐页定位，
            // 因此保存后统一清页面输出缓存（tpl/slider/tag）；静态化开启时清空静态产物，
            // 让全站暂时走动态渲染，管理员再按需一键重建，避免前台长期显示旧片段。
            $this->clearTplCache();
            if (function_exists('html_static_enabled') && html_static_enabled()) {
                try {
                    (new \qbcms\Core\StaticHtml())->clearAll();
                } catch (\Throwable $e) {
                    // 静态产物清理失败不应影响保存结果
                }
            }

            redirect(admin_url('CustomTag', 'index', ['saved' => 1]));
        }

        // 失败：重名或数据非法，回显错误
        $exists = $model->getByName($data['tag_name']);
$errorMsg = ($exists && (int)$exists['id'] !== $id) ? '内容标识已存在，请换一个' : '保存失败，请检查数据后重试';
        if (($data['data_source'] ?? '') === 'html') {
            $this->adminDisplay('custom_content_edit', [
                'tag' => [
                    'id'          => $id,
                    'tag_name'    => $data['tag_name'],
                    'tag_desc'    => $data['tag_desc'],
                    'data_source' => 'html',
                    'tpl_content' => $data['tpl_content'],
                    'cache_time'  => $data['cache_time'],
                    'status'      => $data['status'],
                ],
                'isEdit' => $id > 0,
                'error'  => $errorMsg,
                'admin'  => $this->getAdmin(),
            ]);
            return;
        }
        $conds = [];
        foreach ((array)$data['conditions'] as $f => $v) {
            if (trim((string)$v) !== '') {
                $conds[$f] = (string)$v;
            }
        }
        $this->adminDisplay('custom_tag_edit', [
            'tag'       => [
                'id' => $id,
                'tag_name' => $data['tag_name'],
                'tag_desc' => $data['tag_desc'],
                'data_source' => $data['data_source'],
                'limit_num' => $data['limit_num'],
                'tpl_content' => $data['tpl_content'],
                'cache_time' => $data['cache_time'],
                'status' => $data['status'],
            ],
            'conds'     => $conds,
            'orderBy'   => $data['order_by'],
            'orderDir'  => $data['order_dir'],
            'sources'   => CustomTagModel::dataSources(),
            'isEdit'    => $id > 0,
            'error'     => $errorMsg,
            'admin'     => $this->getAdmin(),
        ]);
    }

/**
     * 校验「自定义内容」片段语法（v1.10.1）
     *
     * 片段在渲染时只经过块标签解析（{qbcms:xxx}），不经过 include / {if} / {foreach}
     * 处理，这些语法写进片段只会原样露出，故在保存前直接拒绝并给出可读原因。
     *
     * @param string $content 片段内容
     * @return array ['valid'=>bool, 'message'=>string]
     */
    private function validateFragmentContent($content) {
        $content = (string)$content;

        if (preg_match('/\{include:[^}]*\}/', $content)) {
            return ['valid' => false, 'message' => '片段内不支持 {include:...}，请直接写 HTML；公共结构请放进模板文件'];
        }
        if (preg_match('/\{if[\s}]/', $content) || strpos($content, '{foreach') !== false) {
            return ['valid' => false, 'message' => '片段内不支持 {if}/{foreach}（这两个语法只在外层模板阶段解析），如需条件判断请在模板里写'];
        }

        return \qbcms\Core\TemplateTags::validate($content);
    }

    /**
     * 删除
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('CustomTag'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id > 0) {
            $model = new CustomTagModel();
            $tag = $model->findById($id);
            if ($tag) {
                $model->deleteById($id);
                $model->clearTagCache($tag['tag_name']);
            }
        }
        redirect(admin_url('CustomTag', 'index', ['deleted' => 1]));
    }
}