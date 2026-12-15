<?php
/**
 * 前台 · 动态内容模型通用控制器
 *
 * 一条控制器承担全部动态模型的「列表页 + 详情页」，模型由 URL 中的 name 决定：
 *   /{url_prefix}/                  -> index()   列表（模型 url_mode=prefix，独立前缀直达）
 *   /{url_prefix}/page-N            -> index()   列表第 N 页
 *   /{url_prefix}/{id}.html         -> show()    详情
 *   /{栏目别名}/                     -> index()   列表（模型 url_mode=category，由栏目承载）
 *   /{栏目别名}/{id}.html            -> show()    详情
 *   index.php?c=Content&a=index&name={model}&page=N
 *   index.php?c=Content&a=show&name={model}&id=N
 *
 * 兼容：旧路径 /content/{model}/、/content/{model}/{id}.html 由 Router 301 到上述规范地址。
 *
 * 模型定义全部来自 ModelRegistry（后台新建的模型天然可用）；
 * 数据读写全部经 DynamicModel，表名/列名强制白名单。
 * 模板候选顺序：模型 options.list_template/detail_template -> {name}_list/{name}_detail
 *               -> content_list/content_detail（本包内置的通用模板）。
 */

namespace controller;

use qbcms\Core\ContentCapabilities;
use qbcms\Core\Controller;
use qbcms\Core\ModelRegistry;
use qbcms\Core\DynamicModel;
use qbcms\Core\DynamicContentTag;

class ContentController extends Controller
{
    /** 默认每页条数（与 DynamicContentTag::DEFAULT_NUM 保持一致） */
    const PER_PAGE = 20;

    /**
     * 栏目层传入的列表页模板覆盖
     * 由 ListController 在「栏目绑定自定义模型」分派时设置；
     * 仅在文件真实存在时生效，否则按常规候选顺序回退。
     * @var string|null
     */
    public static $templateOverride = null;

    /**
     * 列表页
     */
    public function index()
    {
        $resolved = $this->resolveModel();
        $model    = $resolved['model'];
        $def      = $resolved['def'];
        $name     = $resolved['name'];

        $perPage = $this->resolvePerPage($def);
        $keyword = trim((string)input('keyword', '', 'get'));
        $page    = (int)input('page', 1, 'get');
        if ($page < 1) {
            $page = 1;
        }

        // 栏目作用域：由栏目别名路由或栏目列表分派传入（跨模型/不存在时退化为 0）
        $requestedCatId = (int)input('category_id', 0, 'get');
        $scope      = $this->resolveCategoryScope($requestedCatId, $name, $model);
        $scopeId    = $scope['id'];
        $scopeName  = $scope['name'];
        $scopeAlias = $scope['alias'];
        if ($requestedCatId > 0 && $scopeId <= 0) {
            // 栏目不存在、已停用/隐藏、或绑定模型不匹配：直接 404，避免退化后泄露内容
            $this->show404();
        }

        $where  = '1=1';
        $params = [];
        if ($model->hasColumn('status')) {
            $where .= ' AND status = 1';
        }
// 停用栏目（status=0）下的内容不混入列表；隐藏栏目只影响导航，内容照常可用
        if ($model->hasColumn('category_id')) {
            $catTable = $this->db->table('categories');
            $where .= ' AND (category_id IS NULL OR category_id = 0 OR category_id IN ('
                . 'SELECT id FROM ' . $catTable . ' WHERE status = 1))';
        }
        if ($scopeId > 0) {
            $where .= ' AND category_id = ?';
            $params[] = $scopeId;
        }
        if ($keyword !== '') {
            $searchable = $model->searchableFields();
            if (!empty($searchable)) {
                $likes = [];
                foreach ($searchable as $col) {
                    $likes[]  = $col . ' LIKE ?';
                    $params[] = '%' . $keyword . '%';
                }
                $where .= ' AND (' . implode(' OR ', $likes) . ')';
            }
        }

        $result = $model->paginate($page, $perPage, $where, $params, $this->resolveOrder($def));

        $crumbName  = $scopeId > 0 ? $scopeName : (string)$def['title'];
        $breadcrumb = '<a href="/">首页</a> &raquo; <span>' . e($crumbName) . '</span>';
        $schema     = function_exists('breadcrumb_schema') ? breadcrumb_schema([
            ['name' => '首页', 'url' => '/'],
            ['name' => $crumbName, 'url' => ''],
        ]) : '';

        $pagination = DynamicContentTag::buildPagination($page, $result['totalPages'], $name, $keyword, $scopeAlias);

$template = $this->resolveTemplate($def, 'list');

        // 栏目信息：列表页 page-header 使用栏目封面与栏目介绍（与详情页口径一致）
        $categoryRow = $scopeId > 0 ? ContentCapabilities::categoryRow($scopeId) : null;

        $this->display($template, [
            'model'          => $def,
            'model_name'     => $name,
            'items'          => $result['list'],
            'total'          => $result['total'],
            'page'           => $page,
            'per_page'       => $perPage,
            'total_pages'    => $result['totalPages'],
            'keyword'        => $keyword,
            'pagination'     => $pagination,
            'category'       => $categoryRow,
            'category_id'    => $scopeId,
            'category_name'  => $scopeName,
            'category_alias' => $scopeAlias,
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => $schema,
        ]);
    }

    /**
     * 详情页
     */
    public function show()
    {
        $resolved = $this->resolveModel();
        $model    = $resolved['model'];
        $def      = $resolved['def'];
        $name     = $resolved['name'];

        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            $this->show404();
        }

        $row = $model->find($id);
        if (!is_array($row)) {
            $this->show404();
        }
        if ($model->hasColumn('status') && isset($row['status']) && (int)$row['status'] !== 1) {
            $this->show404();
        }
// 内容所属栏目停用时，模型直达详情不可见（不依赖 URL 是否带 category_id）；隐藏栏目不受影响
        if ($model->hasColumn('category_id') && (int)($row['category_id'] ?? 0) > 0) {
            $catRow = $this->db->fetch(
                'SELECT id, status FROM ' . $this->db->table('categories') . ' WHERE id = ?',
                [(int)$row['category_id']]
            );
            if (!$catRow
                || (isset($catRow['status']) && (int)$catRow['status'] !== 1)) {
                $this->show404();
            }
        }

        // 栏目作用域：由 /{栏目别名}/{id}.html 传入；内容已归属其它栏目时按越权处理
        $requestedCatId = (int)input('category_id', 0, 'get');
        $scope      = $this->resolveCategoryScope($requestedCatId, $name, $model);
        $scopeId    = $scope['id'];
        $scopeName  = $scope['name'];
        $scopeAlias = $scope['alias'];
        if ($requestedCatId > 0 && $scopeId <= 0) {
            $this->show404();
        }
        if ($scopeId > 0 && isset($row['category_id'])
            && (int)$row['category_id'] > 0 && (int)$row['category_id'] !== $scopeId) {
            $this->show404();
        }

        $item  = DynamicContentTag::formatRow($row, $model, $name);
        $title = '';
        foreach (['title', 'name', 'subject'] as $k) {
            if (!empty($item[$k])) {
                $title = (string)$item[$k];
                break;
            }
        }
        if ($title === '') {
            $title = $def['title'];
        }

        // ===== 会员受限字段（模型层声明 + 栏目层启用策略，与文章详情同口径）=====
        // 启用条件：栏目 member_restrict 为 on，或为 inherit 且模型声明了受限字段；
        // 放行条件：访客为已登录会员且命中栏目人群（角色白名单，空 = 任意登录会员）。
        // 未放行时物理清空受限字段，确保内容不出现在 HTML 源码中；模板据标志显示登录引导。
        // 列表、搜索、标签、站点地图照常展示标题与摘要（与文章口径一致）。
        $capOptions  = (isset($def['options']) && is_array($def['options'])) ? $def['options'] : [];
        $capCategory = null;
        if ($model->hasColumn('category_id')) {
            $capCategory = ContentCapabilities::categoryRow((int)($row['category_id'] ?? 0));
        }
        if (!is_array($capCategory) && $scopeId > 0) {
            $capCategory = ContentCapabilities::categoryRow($scopeId);
        }
        // 与文章口径一致：栏目「仅会员可读」开关（member_read）与受限字段策略，二者任一成立即受限
        $memberRestricted = (ContentCapabilities::categoryReadLimited($capCategory)
            || ContentCapabilities::categoryRestrictEnabled($capCategory, $capOptions))
            && !ContentCapabilities::categoryAllowsVisitor($capCategory);
        $restrictedFields = [];
        if ($memberRestricted) {
            $restrictedFields = ContentCapabilities::restrictedFields($capOptions);
            // 模型未声明受限字段但栏目开启会员限制时，按「整篇内容受限」处理（$restrictedFields 保持空数组）
            $declaredFields   = $restrictedFields;
            $restrictedFields = array_values(array_intersect($declaredFields, array_keys($item)));
            $itemFields       = ($restrictedFields === []) ? array_keys($item) : $restrictedFields;
            foreach ($itemFields as $fieldName) {
                $item[$fieldName] = '';
            }
            // 标题本身受限时以占位文案兜底，避免页面标题与面包屑泄露
            if (in_array('title', $itemFields, true)) {
                $title = '会员专属内容';
            }
        }
$restrictedTipHtml = '<div class="member-tip"><p>本内容仅向指定会员开放：请先 '
            . '<a href="/member/login">登录</a>；若已登录仍无法查看，说明当前账号角色不在允许范围内，请联系管理员。</p></div>';

        // ===== 多线路下载地址（主地址 + 备用线路合并成一张线路面板）=====
        // 模板引擎不支持 {if}/{foreach}，此处把多行字段预渲染成 HTML 片段，
        // 模板只用 {raw:item.download_links_html} 一行；受限字段已在上方清空，故受限时不输出。
        // min_items=2：只有一个下载入口时不输出面板，由详情页「立即下载」按钮承担，
        // 避免只有一个地址时还出现「共 1 条线路」的空架势。
        $item['download_links_html'] = '';
        if (!empty($item['download_links']) && function_exists('download_links_html')) {
            $item['download_links_html'] = download_links_html((string)$item['download_links'], [
                'title'     => '下载线路',
                'main_url'  => trim((string)($item['file_url'] ?? '')),
                'main_name' => '主线路',
                'min_items' => 2,
            ]);
        }

        $statusCond = $model->hasColumn('status') ? ' AND status = 1' : '';
        // 栏目作用域下：上/下一篇限定同栏目
        $scopeCond   = '';
        $scopeParams = [];
        if ($scopeId > 0 && $model->hasColumn('category_id')) {
            $scopeCond   = ' AND category_id = ?';
            $scopeParams = [$scopeId];
        }

        $prev = null;
        $rows = $model->findAll('id < ?' . $statusCond . $scopeCond, array_merge([$id], $scopeParams), 'id DESC', 1, 0);
        if (!empty($rows)) {
            $prev = $rows[0];
        }
        $next = null;
        $rows = $model->findAll('id > ?' . $statusCond . $scopeCond, array_merge([$id], $scopeParams), 'id ASC', 1, 0);
        if (!empty($rows)) {
            $next = $rows[0];
        }

        $prevTitle = $this->rowTitle($prev, $model);
        $nextTitle = $this->rowTitle($next, $model);

        $crumbName = $scopeId > 0 ? $scopeName : (string)$def['title'];
        $crumbUrl  = $scopeId > 0
            ? (function_exists('list_url') ? list_url(['id' => $scopeId, 'alias' => $scopeAlias]) : '')
            : (function_exists('content_list_url') ? content_list_url($name) : '/content/' . $name);
        $breadcrumb = '<a href="/">首页</a> &raquo; <a href="' . e($crumbUrl)
            . '">' . e($crumbName) . '</a> &raquo; <span>' . e($title) . '</span>';
        $schema = function_exists('breadcrumb_schema') ? breadcrumb_schema([
            ['name' => '首页', 'url' => '/'],
            ['name' => $crumbName, 'url' => $crumbUrl],
            ['name' => $title, 'url' => ''],
        ]) : '';

        $template = $this->resolveTemplate($def, 'detail');

        // 整篇受限（模型未声明受限字段，栏目却开启了会员限制）：改用统一受限页，
        // 避免下载/案例/招聘等专用模板在字段被清空后渲染出空壳内容区。
        if ($memberRestricted && $restrictedFields === []) {
            $template = 'member_only';
        }

        // ===== 评论门控（模型能力：允许评论 + 主体维度）=====
        // 能力表把开关与主体维度收敛到模型层；模板引擎的条件求值只接受顶层标量
        // （View::evalVarExpr 的正则为 ^\$标识符$，不支持点号路径），故此处预计算为标量注入。
        // $capOptions 已在上方会员受限判定处计算，此处复用，避免重复解析模型 options
        $commentEnabled    = ContentCapabilities::enabled($capOptions, 'feature_comment');
        $isStaticGenerate  = !empty($_GET['_static_generate']);
        // 主体维度统一判据（游客与会员均可 / 仅登录会员 / 仅指定角色）。
        // 静态页对访客一视同仁：渲染骨架表单，由受理端按会话拦截；
        // 动态页按当前会话精确判断，不满足主体条件时显示提示而不是提交表单。
        $commentCanPost    = $commentEnabled
            && (ContentCapabilities::audienceAllows($capOptions, 'feature_comment') || $isStaticGenerate);

        // ===== 评论表单身份预填（与文章详情 renderCommentForm 同口径）=====
        // 已登录会员自动填入昵称与邮箱（受理端本就以会话信息为准，故预填后置只读以防误改）；
        // 游客留空可自由填写；静态生成按游客骨架构建（与文章详情静态页行为一致）。
        // 逐字段判定只读：只有确实取到值才锁定，避免历史会话缺少昵称/邮箱时
        // 出现「只读且为空」的输入框（那会导致评论无法提交）。
        $currentMember   = member_is_logged_in() ? member_current() : null;
        $commentAuthor   = $currentMember ? (string)($currentMember['display_name'] ?: $currentMember['username']) : '';
        $commentEmail    = ($currentMember && !empty($currentMember['email'])) ? (string)$currentMember['email'] : '';
        $commentAuthorReadonly = ($commentAuthor !== '') ? 1 : 0;
$commentEmailReadonly  = ($commentEmail !== '') ? 1 : 0;

        // 栏目信息：详情页 page-header 使用栏目封面与栏目介绍，而不是内容自身的图片与标题
        $categoryRow = null;
        $catIdForHeader = (int)$scopeId;
        if ($catIdForHeader <= 0 && is_array($item) && !empty($item['category_id'])) {
            // 模型规范地址（/{url_prefix}/{id}.html）没有栏目作用域时，按内容归属栏目补齐
            $catIdForHeader = (int)$item['category_id'];
        }
        if ($catIdForHeader > 0) {
            $categoryRow = $this->db->fetch(
                'SELECT * FROM ' . $this->db->table('categories') . ' WHERE id = ? LIMIT 1',
                [$catIdForHeader]
            );
        }

        $this->display($template, [
            'category'       => $categoryRow,
            'model'          => $def,
            'model_name'     => $name,
            'id'             => $id,
            'item'           => $item,
            'title'          => $title,
            'member_restricted'   => $memberRestricted ? 1 : 0,
            'restricted_tip_html' => $restrictedTipHtml,
            'prev_url'       => !empty($prev) && function_exists('content_url') ? content_url($name, (int)$prev['id']) : '',
            'prev_title'     => $prevTitle,
            'next_url'       => !empty($next) && function_exists('content_url') ? content_url($name, (int)$next['id']) : '',
            'next_title'     => $nextTitle,
            'captcha_comment'   => (string)site_config('captcha_comment', '0'),
            'comment_enabled'   => $commentEnabled,
            'comment_can_post'  => $commentCanPost,
            'comment_author' => $commentAuthor,
            'comment_email' => $commentEmail,
            'comment_author_readonly' => $commentAuthorReadonly,
            'comment_email_readonly' => $commentEmailReadonly,
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => $schema,
        ]);
    }

    // ================================================================
    // 内部
    // ================================================================

    /**
     * 解析并校验 URL 中的模型名
     */
    protected function resolveModel()
    {
        $name = strtolower(trim((string)input('name', '', 'get')));
        if ($name === '' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name)) {
            $this->show404();
        }

        $registry = ModelRegistry::instance();
        if (!$registry->has($name)) {
            $this->show404();
        }
        $def = $registry->get($name);
        if (!is_array($def) || (int)$def['status'] !== 1) {
            $this->show404();
        }

        try {
            $model = DynamicModel::of($name, $registry);
        } catch (\Throwable $e) {
            $this->show404();
        }

        return ['model' => $model, 'def' => $def, 'name' => $name];
    }

    /**
     * 解析栏目作用域
     *
     * 仅当「栏目存在 + 栏目绑定模型与当前模型一致 + 内容表含 category_id 列」三者同时成立
     * 时才返回有效作用域；其余情形一律退化为 0（不加栏目条件，保持既有行为）。
     *
     * @param int          $categoryId URL 传入的栏目 id
     * @param string       $name       当前模型标识
     * @param DynamicModel $model      当前模型实例
     * @return array ['id' => int, 'name' => string, 'alias' => string]
     */
    protected function resolveCategoryScope($categoryId, $name, $model)
    {
        $empty = ['id' => 0, 'name' => '', 'alias' => ''];
        $categoryId = (int)$categoryId;
        if ($categoryId <= 0 || !$model->hasColumn('category_id')) {
            return $empty;
        }
        try {
            $catRow = $this->model('Category')->findById($categoryId);
        } catch (\Throwable $e) {
            return $empty;
        }
        if (!is_array($catRow)) {
            return $empty;
        }
        $catModel = isset($catRow['model']) ? strtolower(trim((string)$catRow['model'])) : '';
        if ($catModel !== strtolower((string)$name)) {
            return $empty;
        }
        if (isset($catRow['status']) && (int)$catRow['status'] !== 1) {
            return $empty;
        }
return [
            'id'    => (int)$catRow['id'],
            'name'  => isset($catRow['name']) ? (string)$catRow['name'] : '',
            'alias' => isset($catRow['alias']) ? (string)$catRow['alias'] : '',
        ];
    }

    /**
     * 每页条数：模型 options.per_page（1~100）优先，否则默认 20
     */
    protected function resolvePerPage($def)
    {
        $perPage = self::PER_PAGE;
        if (!empty($def['options']['per_page'])) {
            $val = (int)$def['options']['per_page'];
            if ($val >= 1 && $val <= 100) {
                $perPage = $val;
            }
        }
        return $perPage;
    }

    /**
     * 列表排序：模型 options.list_order 优先，否则 sort_order DESC, id DESC
     */
    protected function resolveOrder($def)
    {
        if (!empty($def['options']['list_order'])) {
            return (string)$def['options']['list_order'];
        }
        return 'sort_order DESC, id DESC';
    }

    /**
     * 模板候选探测（View::render 无候选回退，故此处自查文件存在性）
     * 顺序：options 指定 -> {name}_list/{name}_detail -> content_list/content_detail
     */
    protected function resolveTemplate($def, $kind)
    {
        $opts = isset($def['options']) && is_array($def['options']) ? $def['options'] : [];

        $candidates = [];
        if ($kind === 'list') {
            // 栏目模板优先级最高（栏目绑定模型后仍可指定自己的列表页模板）
            if (self::$templateOverride !== null && self::$templateOverride !== '') {
                $candidates[] = (string)self::$templateOverride;
            }
            if (!empty($opts['list_template'])) {
                $candidates[] = (string)$opts['list_template'];
            }
            $candidates[] = $def['name'] . '_list';
            $candidates[] = 'content_list';
        } else {
            if (!empty($opts['detail_template'])) {
                $candidates[] = (string)$opts['detail_template'];
            }
            $candidates[] = $def['name'] . '_detail';
            $candidates[] = 'content_detail';
        }

        $theme = (string)site_config('template', 'default');
        $base  = defined('TEMPLATE_PATH') ? TEMPLATE_PATH : dirname(__DIR__) . '/template';

        foreach ($candidates as $tpl) {
            if (!preg_match('#^[A-Za-z0-9_/]+$#', $tpl)) {
                continue; // 只接受安全标识，拒绝路径穿越
            }
            if (file_exists($base . '/' . $theme . '/' . $tpl . '.html')) {
                return $tpl;
            }
            if (file_exists($base . '/default/' . $tpl . '.html')) {
                return $tpl;
            }
        }

        return $kind === 'list' ? 'content_list' : 'content_detail';
    }

    /**
     * 取行的标题（上/下一篇链接文案）
     */
    protected function rowTitle($row, $model)
    {
        if (!is_array($row)) {
            return '';
        }
        foreach (['title', 'name', 'subject'] as $k) {
            if (!empty($row[$k])) {
                return (string)$row[$k];
            }
        }
        return '';
    }
}