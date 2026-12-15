<?php
/**
 * 动态内容模型 · 前台通用标签实现
 *
 * 供 index.php 通过 View::registerTag() 注册三个块标签：
 *   {qbcms:contentlist name="auto" num="20" page="true" keyword="auto" by="time" order="desc"}
 *       ... 循环体：[field:xxx] / [field:all] ...
 *   {/qbcms:contentlist}
 *
 *   {qbcms:content name="auto" id="auto"} ... [field:all] ... {/qbcms:content}
 *
 *   {qbcms:contentlist_pagination name="auto"}   （自闭合，独立使用）
 *
 * 设计要点：
 *  - 标签回调签名固定为 ($content, $attrs, $data)，拿不到 View 实例，
 *    因此不使用 View::replaceFields()（其 HTML 白名单写死 article 字段），
 *    改为在本类内做「类型感知」的 [field:] 替换。
 *  - name="auto" 时从 $data['model']['name'] 取当前模型（由 ContentController 注入）。
 *  - 数据查询全部经 DynamicModel，表名/列名强制白名单，禁止拼接原始输入。
 */

namespace qbcms\Core;

class DynamicContentTag
{
    /** 默认每页条数（与 ContentController::PER_PAGE 保持一致） */
    const DEFAULT_NUM = 20;

    /** 单值最大展示长度上限，防止超长正文撑破列表 */
    const MAX_LENGTH = 2000;

    /** 模板层的 [field:] 白名单（与 View::replaceFields 保持一致的既有字段） */
    const NATIVE_RAW_FIELDS = ['content', 'description', 'body', 'reply', 'thumb_img', 'image_img', 'children_html'];

    // ================================================================
    // 一、标签入口
    // ================================================================

    /**
     * 幂等注册本类承载的三个前台块标签
     *
     *   {qbcms:contentlist}            -> self::list
     *   {qbcms:content}                -> self::item
     *   {qbcms:contentlist_pagination} -> self::pagination
     *
     * 为什么必须显式提供一个统一注册入口：
     *  - 这三个标签是「动态内容模型」栏目的唯一渲染标签，注册点原本只写在 index.php；
     *  - 而 StaticHtml 的静态生成发生在后台进程（admin/index.php）内，
     *    它通过 controller\ContentController 渲染前台模板，却不会经过 index.php 的注册代码；
     *  - View::parseBlockTags() 对未注册块标签走 default 分支 `return $content;`
     *    ——即剥掉包裹标签、把标签体原样输出。于是模型栏目静态页只剩一行 `[field:all]`，
     *    故障表现隐蔽且无任何报错。
     * 因此：任何「在非 index.php 进程中渲染前台模板」的入口（后台静态生成等）
     * 都必须在渲染前调用本方法；重复调用无副作用（同名标签以最后一次注册为准）。
     *
     * @return void
     */
    public static function register()
    {
View::registerTag('contentlist', [__CLASS__, 'list']);
        View::registerTag('content', [__CLASS__, 'item']);
        View::registerTag('contentlist_pagination', [__CLASS__, 'pagination']);

        // v1.9.1 条目 3 / 4：跨模型聚合 anylist 与栏目分组 catitems。
        // 挂在本方法内而非各入口单独注册：index.php、admin/index.php、StaticHtml
        // 三处都调用本方法，新增入口自动继承，避免静态页与后台预览漏注册。
        AggregateTag::register();
    }

    /**
     * {qbcms:contentlist} 块标签：动态模型列表
     */
    public static function list($content, $attrs = [], $data = [])
    {
        $ctx = self::resolveQuery($attrs, $data);
        if ($ctx === null) {
            return '';
        }
        $model  = $ctx['model'];
        $rows   = $model->findAll(
            $ctx['where'],
            $ctx['params'],
            self::resolveOrder($attrs, $model),
            $ctx['per_page'],
            ($ctx['page'] - 1) * $ctx['per_page']
        );

        $html = '';
        foreach ($rows as $row) {
            $item = self::formatRow($row, $model, $ctx['name']);
            $html .= self::renderBody($content, $item, $model);
        }
        return $html;
    }

    /**
     * {qbcms:content} 块标签：动态模型单条（详情）
     */
    public static function item($content, $attrs = [], $data = [])
    {
        $ctx = self::resolveQuery($attrs, $data, false);
        if ($ctx === null) {
            return '';
        }
        $model = $ctx['model'];

        $id = 0;
        if (isset($attrs['id']) && $attrs['id'] !== '' && strtolower((string)$attrs['id']) !== 'auto') {
            $id = (int)$attrs['id'];
        } else {
            $id = (int)self::param($data, 'id', 0);
        }
        if ($id <= 0) {
            return '';
        }

        $row = $model->find($id);
        if (!is_array($row)) {
            return '';
        }
        if ($model->hasColumn('status') && isset($row['status']) && (int)$row['status'] !== 1) {
            return '';
        }

        $item = self::formatRow($row, $model, $ctx['name']);

        // ===== 会员受限字段（模型层声明 + 栏目层启用策略，逐字段门控）=====
        // 启用条件：栏目 member_read 开启，或 member_restrict 为 on，或为 inherit 且模型声明了受限字段；
        // 放行条件：访客为已登录会员且命中栏目人群（角色白名单，空 = 任意登录会员）。
        // 未放行时仅隐藏受限字段（该字段位置输出提示），非受限字段照常展示；
        // 栏目强制启用但模型未声明受限字段时，整篇正文按受限处理。
        // 列表模式不走此处，列表、搜索、标签口径不受影响。
        $modelOptions = method_exists($model, 'options') ? $model->options() : [];
        $category     = null;
        if ($model->hasColumn('category_id')) {
            $category = ContentCapabilities::categoryRow((int)($row['category_id'] ?? 0));
        }
        if ((ContentCapabilities::categoryReadLimited($category)
                || ContentCapabilities::categoryRestrictEnabled($category, $modelOptions))
            && !ContentCapabilities::categoryAllowsVisitor($category)) {
            $restricted = ContentCapabilities::restrictedFields($modelOptions);
            $restricted = ($restricted === [])
                ? []
                : array_values(array_intersect($restricted, array_keys($item)));
            if ($restricted === []) {
                return self::restrictedTipHtml() . self::restrictedWholeBodyHtml();
            }
            return self::renderBody($content, $item, $model, $restricted);
        }

        return self::renderBody($content, $item, $model);
    }

    /**
     * 当前访客是否为已登录会员
     *
     * 核心标签类可能在没有会员模块的场景下被调用，故对辅助函数做存在性守卫。
     * @return bool
     */
    protected static function isMemberLoggedIn()
    {
        return function_exists('member_is_logged_in') ? (bool)member_is_logged_in() : false;
    }

    /**
     * 受限字段位置的登录引导（逐字段受限时替换字段值）
     * @return string
     */
    protected static function restrictedFieldHtml()
    {
        if (self::isMemberLoggedIn()) {
            // 已登录但角色不在栏目人群白名单内：给权限提示，而不是让 TA 反复去登录
            return '<span class="field-restricted" style="color:#999;">当前会员角色暂不可查看，'
                . '如需查看请联系管理员</span>';
        }
        return '<span class="field-restricted" style="color:#999;">仅登录会员可见，'
            . '<a href="/member/login">登录</a>后查看</span>';
    }

    /**
     * 整篇正文受限时的占位内容（栏目强制启用但模型未声明受限字段）
     * @return string
     */
    protected static function restrictedWholeBodyHtml()
    {
        return '<div class="body-restricted">' . self::restrictedFieldHtml() . '</div>';
    }

    /**
     * 受限内容的页面级提示（存在受限字段且访客未登录时，输出在正文之前）
     * @return string
     */
    protected static function restrictedTipHtml()
    {
        $head = '<div class="member-restricted-tip" style="margin:0 0 16px;padding:12px 16px;'
            . 'background:#fffbe6;border:1px solid #ffe58f;border-radius:4px;color:#8a6d3b;font-size:14px;">';
        if (self::isMemberLoggedIn()) {
            return $head . '部分内容仅对指定会员角色开放，当前账号暂不可查看。</div>';
        }
        return $head . '部分内容仅登录会员可见，请先 <a href="/member/login">登录</a></div>';
    }

    /**
     * {qbcms:contentlist_pagination} 自闭合标签：列表分页栏
     *
     * 独立产出 HTML，不依赖 View 实例与控制器注入；供无控制器的
     * 纯标签场景（首页区块等）与自定义模板使用。
     */
    public static function pagination($content, $attrs = [], $data = [])
    {
        $ctx = self::resolveQuery($attrs, $data);
        if ($ctx === null) {
            return '';
        }
        $total = $ctx['model']->count($ctx['where'], $ctx['params']);
        if ($total <= 0) {
            return '';
        }
        $totalPages = (int)ceil($total / $ctx['per_page']);
        if ($totalPages <= 1) {
            return '';
        }
        return self::buildPagination(
            $ctx['page'],
            $totalPages,
            $ctx['name'],
            $ctx['keyword'],
            isset($ctx['category_alias']) ? $ctx['category_alias'] : ''
        );
    }

    // ================================================================
    // 二、查询上下文解析
    // ================================================================

    /**
     * 统一解析标签参数 -> 查询上下文
     *
     * @param array $attrs            标签属性
     * @param array $data             当前 View 渲染数据
     * @param bool  $withPagination   是否解析 page（单条标签不需要）
     * @return array|null  null 表示模型不存在/停用，标签静默输出空
     */
    public static function resolveQuery($attrs, $data, $withPagination = true)
    {
        $name = self::resolveModelName($attrs, $data);
        if ($name === '') {
            return null;
        }

        $registry = ModelRegistry::instance();
        if (!$registry->has($name)) {
            return null;
        }
        $def = $registry->get($name);
        if (!is_array($def)) {
            return null;
        }
        if (isset($def['status']) && (int)$def['status'] !== 1) {
            return null; // 停用模型前台不输出
        }

        try {
            $model = DynamicModel::of($name, $registry);
        } catch (\Throwable $e) {
            return null;
        }

        // 每页条数：标签 num 优先，其次控制器注入的 per_page，最后默认值
        $perPage = self::DEFAULT_NUM;
        if (isset($attrs['num']) && (int)$attrs['num'] > 0) {
            $perPage = (int)$attrs['num'];
        } elseif ((int)self::param($data, 'per_page', 0) > 0) {
            $perPage = (int)self::param($data, 'per_page', 0);
        }
        if ($perPage < 1) {
            $perPage = self::DEFAULT_NUM;
        }
        if ($perPage > 100) {
            $perPage = 100;
        }

        // 关键词
        $keyword = '';
        if (isset($attrs['keyword']) && $attrs['keyword'] !== '' && strtolower((string)$attrs['keyword']) !== 'auto') {
            $keyword = trim((string)$attrs['keyword']);
        } elseif (isset($attrs['keyword']) && strtolower((string)$attrs['keyword']) === 'auto') {
            $keyword = trim((string)self::param($data, 'keyword', self::get('keyword', '')));
        } elseif (self::get('keyword', '') !== '') {
            $keyword = trim((string)self::get('keyword', ''));
        }

        // 页码
        $page = 1;
        if ($withPagination) {
            if (self::param($data, 'page', 0) > 0) {
                $page = (int)self::param($data, 'page', 1);
            } else {
                $page = (int)self::get('page', 1);
            }
            if ($page < 1) {
                $page = 1;
            }
        }

        // 栏目作用域有两种来源，显式属性优先：
        // ① 标签属性 cid（支持 "4"、逗号分隔多栏目，各栏目含子栏目；auto=当前栏目）；
        // ② 控制器注入的 category_id（栏目列表页只列归属该栏目的内容，保持既有行为）。
        $categoryId    = 0;
        $categoryAlias = '';
        $catIds        = [];

        $cidRaw = isset($attrs['cid']) ? trim((string)$attrs['cid']) : '';
        if ($cidRaw !== '' && $model->hasColumn('category_id')) {
            if (strtolower($cidRaw) === 'auto') {
                $cidRaw = (string)(int)self::param($data, 'category_id', 0);
            }
            $picked = [];
            foreach (explode(',', $cidRaw) as $one) {
                $one = (int)trim($one);
                if ($one > 0) {
                    $picked[$one] = $one;
                }
            }
            $picked = array_slice(array_values($picked), 0, 50);
            if (!empty($picked)) {
                $catModel = new \model\CategoryModel();
                foreach ($picked as $one) {
                    $catIds[] = $one;
                    foreach ($catModel->getChildIds($one) as $child) {
                        $catIds[] = (int)$child;
                    }
                }
                $catIds = array_values(array_unique($catIds));
            }
        }

        $scopeCat      = (int)self::param($data, 'category_id', 0);
        if (empty($catIds) && $scopeCat > 0 && $model->hasColumn('category_id')) {
            try {
                $scopeRow     = (new \model\CategoryModel())->findById($scopeCat);
                $scopeModelNm = is_array($scopeRow) && isset($scopeRow['model'])
                    ? strtolower(trim((string)$scopeRow['model'])) : '';
if (is_array($scopeRow) && $scopeModelNm === $name
                    && (!isset($scopeRow['status']) || (int)$scopeRow['status'] === 1)) {
                    $categoryId    = (int)$scopeRow['id'];
                    $categoryAlias = isset($scopeRow['alias']) ? (string)$scopeRow['alias'] : '';
                }
            } catch (\Throwable $e) {
                $categoryId    = 0;
                $categoryAlias = '';
            }
        }

        // where / params
        $where  = '1=1';
        $params = [];
        if ($model->hasColumn('status')) {
            $where .= ' AND status = 1';
        }
        if (!empty($catIds)) {
            // 全部为 int，以 ? 占位符入参，不存在字符串插值
            $placeholders = implode(',', array_fill(0, count($catIds), '?'));
$where .= " AND category_id IN ({$placeholders})";
            foreach ($catIds as $cidOne) {
                $params[] = (int)$cidOne;
            }
            // 停用栏目内容不输出；隐藏栏目只影响导航，显式指定 cid 时照常调用
            $where .= ' AND (category_id IS NULL OR category_id = 0 OR category_id IN ('
                . 'SELECT id FROM ' . Database::getInstance()->table('categories')
                . ' WHERE status = 1))';
        } elseif ($model->hasColumn('category_id')) {
// 未指定栏目时只排除停用栏目下的内容；隐藏栏目内容仍可被标签调用
            $where .= ' AND (category_id IS NULL OR category_id = 0 OR category_id IN ('
                . 'SELECT id FROM ' . Database::getInstance()->table('categories')
                . ' WHERE status = 1))';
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

        // 封面图筛选：thumb="1" 只取有图，thumb="0" 只取无图，不传/留空=不过滤。
        // 必须在 SQL 层过滤：列表先按 num 截断再渲染，模板层过滤会少于 num 条且分页总数失真。
        // 图片列取自模型 schema（内置文章 thumb，自定义模型按 type=image 字段推断），
        // 不做用户输入拼接，无注入面。
        $thumbFilter = isset($attrs['thumb']) ? strtolower(trim((string)$attrs['thumb'])) : '';
        if ($thumbFilter === 'yes' || $thumbFilter === 'true') {
            $thumbFilter = '1';
        } elseif ($thumbFilter === 'no' || $thumbFilter === 'false') {
            $thumbFilter = '0';
        }
        if ($thumbFilter === '1' || $thumbFilter === '0') {
            $imgCol = $model->hasColumn('thumb') ? 'thumb' : self::imageField($model);
            if ($imgCol !== '' && $model->hasColumn($imgCol)) {
                if ($thumbFilter === '1') {
                    $where .= " AND {$imgCol} IS NOT NULL AND TRIM({$imgCol}) <> ''";
                } else {
                    $where .= " AND ({$imgCol} IS NULL OR TRIM({$imgCol}) = '')";
                }
            }
        }

        return [
            'model'    => $model,
            'def'      => $def,
            'name'     => $name,
            'where'    => $where,
            'params'   => $params,
            'per_page' => $perPage,
            'page'     => $page,
            'keyword'  => $keyword,
            'category_id'    => $categoryId,
            'category_alias' => $categoryAlias,
            'category_ids'   => $catIds,
        ];
    }

    /**
     * 解析模型名：name="auto" 时取当前页模型
     */
    protected static function resolveModelName($attrs, $data)
    {
        $name = isset($attrs['name']) ? trim((string)$attrs['name']) : '';
        if ($name === '' || strtolower($name) === 'auto') {
            if (isset($data['model']) && is_array($data['model']) && !empty($data['model']['name'])) {
                $name = (string)$data['model']['name'];
            } elseif (isset($data['model_name'])) {
                $name = (string)$data['model_name'];
            }
        }
        $name = strtolower(trim($name));
        return preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) ? $name : '';
    }

    /**
     * 排序：by=time|id|order|update，order=desc|asc
     * 默认 sort_order DESC, id DESC（保持后台手工排序优先）
     */
    protected static function resolveOrder($attrs, $model)
    {
        $dir = (isset($attrs['order']) && strtolower((string)$attrs['order']) === 'asc') ? 'ASC' : 'DESC';
        $by  = isset($attrs['by']) ? strtolower(trim((string)$attrs['by'])) : '';

        $map = [
            'time'       => 'create_time',
            'date'       => 'create_time',
            'update'     => 'update_time',
            'update_time'=> 'update_time',
            'id'         => 'id',
            'order'      => 'sort_order',
            'sort'       => 'sort_order',
        ];
        // 列型能力（置顶 / 推荐）的排序别名由声明式能力表派生，新增列型能力无需改动此处
        foreach (ContentCapabilities::sortAliases() as $alias => $col) {
            $map[$alias] = $col;
        }

        $cols = $model->allowedColumns();
        if ($by !== '' && isset($map[$by]) && in_array($map[$by], $cols, true)) {
            return $map[$by] . ' ' . $dir;
        }

        $parts = [];
        // 默认排序：置顶优先。模型启用「置顶」且表里有 is_top 列时，先按置顶倒序，
        // 再按 sort_order / id；未启用置顶的模型顺序完全不变。
        $modelOptions = method_exists($model, 'options') ? $model->options() : [];
        if (!empty($modelOptions['feature_top']) && in_array('is_top', $cols, true)) {
            $parts[] = 'is_top DESC';
        }
        if (in_array('sort_order', $cols, true)) {
            $parts[] = 'sort_order DESC';
        }
        if (in_array('id', $cols, true)) {
            $parts[] = 'id DESC';
        }
        return implode(', ', $parts);
    }

    // ================================================================
    // 三、行数据格式化
    // ================================================================

    /**
     * 补全派生字段：url / time / date / datetime / {imageField}_img
     */
    public static function formatRow($row, $model, $name = '')
    {
        if (!is_array($row)) {
            return [];
        }
        if ($name === '') {
            $name = $model->name();
        }

        $out = $row;
        $id  = isset($row['id']) ? (int)$row['id'] : 0;
        $ts  = isset($row['create_time']) ? (int)$row['create_time'] : 0;

        $out['url'] = function_exists('content_url') ? content_url($name, $id) : '';
        $out['time']      = $ts > 0 ? format_time($ts, 'Y-m-d') : '';
        $out['date']      = $out['time'];
        $out['datetime']  = $ts > 0 ? format_time($ts, 'Y-m-d H:i:s') : '';
        $out['model_name'] = $name;

        $alt = '';
        foreach (['title', 'name', 'subject'] as $k) {
            if (!empty($row[$k])) {
                $alt = (string)$row[$k];
                break;
            }
        }

        $fields = $model->fields();
        foreach ($fields as $fname => $fdef) {
            if (!array_key_exists($fname, $row)) {
                continue;
            }
            $type = isset($fdef['type']) ? $fdef['type'] : 'text';
            if (in_array($type, ['image', 'file'], true)) {
                $val = (string)$row[$fname];
                $out[$fname . '_img'] = $val !== ''
                    ? '<img src="' . e($val) . '" alt="' . e($alt) . '">'
                    : '';
            }
            // 图集：统一派生「图项数组 JSON」供模板/脚本按图取说明；原字段值仍输出为逗号串保持兼容
            if ($type === 'images') {
                $raw = (string)$row[$fname];
                $items = [];
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $it) {
                        if (is_array($it)) {
                            $img = trim((string)($it['image'] ?? ''));
                            if ($img !== '') {
                                $items[] = ['image' => $img, 'caption' => (string)($it['caption'] ?? '')];
                            }
                        } elseif (is_scalar($it) && trim((string)$it) !== '') {
                            $items[] = ['image' => trim((string)$it), 'caption' => ''];
                        }
                    }
                } else {
                    foreach (array_filter(array_map('trim', explode(',', $raw))) as $u) {
                        $items[] = ['image' => $u, 'caption' => ''];
                    }
                }
                $out[$fname . '_json'] = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $out[$fname] = implode(',', array_map(function ($it) { return $it['image']; }, $items));
            }
        }

        // 数组值（checkbox/json）扁平化为可读文本，便于模板直接输出
        foreach ($out as $k => $v) {
            if (is_array($v)) {
                $out[$k] = implode(', ', array_map(function ($x) {
                    return is_scalar($x) ? (string)$x : '';
                }, $v));
            }
        }

        return $out;
    }

    // ================================================================
    // 四、标签体渲染（类型感知的 [field:] 替换）
    // ================================================================

    /**
     * 渲染标签体：替换 [field:xxx] 与 [field:all]
     */
    protected static function renderBody($tpl, $row, $model, array $restricted = [])
    {
        if (!is_string($tpl) || $tpl === '') {
            return '';
        }

        $rawFields = self::rawFields($model);

        // [field:all] 通用条目渲染（任意模型零模板可用）
        $tpl = preg_replace_callback('/\[field:all(?:\s+mode="(list|detail)")?\]/', function ($m) use ($row, $model, $restricted) {
            $mode = isset($m[1]) && $m[1] !== '' ? $m[1] : 'list';
            return self::genericItem($row, $model, $mode, $restricted);
        }, $tpl);

        // [field:name] / [field:name length=N]
        $body = preg_replace_callback('/\[field:(\w+)(?:\s+length=(\d+))?\]/', function ($m) use ($row, $rawFields, $restricted) {
            $field  = $m[1];
            $length = isset($m[2]) ? (int)$m[2] : 0;

            // 逐字段受限：命中受限集合时只输出登录引导，不输出字段值（模板手写字段时同样生效）
            if ($restricted !== [] && in_array($field, $restricted, true)) {
                return self::restrictedFieldHtml();
            }

            $val = array_key_exists($field, $row) ? $row[$field] : '';
            if (is_array($val)) {
                $val = implode(', ', array_map(function ($x) {
                    return is_scalar($x) ? (string)$x : '';
                }, $val));
            }
$val = (string)$val;

$isRaw = in_array($field, $rawFields, true);

            if ($length > 0 && $val !== '') {
                if ($isRaw) {
                    // 含 HTML 的字段按纯文本截断，避免截断破坏标签结构
                    $val = truncate(strip_tags($val), $length, '...');
                } else {
                    $val = truncate($val, $length, '...');
                }
            }

            // 封面图占位兜底：未上传封面图时输出预置占位图（与 View 的 [field:thumb] 行为一致）
            // （放在截取之后，避免占位图 URL 被 length 截断成无效地址）
            if ($field === 'thumb' && trim($val) === '') {
                $val = function_exists('default_image_url') ? default_image_url() : '/static/images/no-image.png';
            }

$val = strip_template_tags($val);
            // textarea 等纯文本字段转义输出并保留换行；editor 字段按白名单原样输出（入库已净化）
            return $isRaw ? $val : nl2br(e($val));
        }, $tpl);

        // 存在受限字段且访客未登录：正文前给出统一提示（字段位置另有逐字段引导）
        return ($restricted !== []) ? self::restrictedTipHtml() . $body : $body;
    }

    /**
     * 需要原样（不转义）输出的字段集合
     */
    protected static function rawFields($model)
    {
        $raw = self::NATIVE_RAW_FIELDS;
        foreach ($model->fields() as $fname => $fdef) {
            $type = isset($fdef['type']) ? $fdef['type'] : 'text';
if ($type === 'editor') {
                $raw[] = $fname;
            }
            if (in_array($type, ['image', 'file'], true)) {
                $raw[] = $fname . '_img';
            }
            if ($type === 'images') {
                $raw[] = $fname;
            }
        }
        return array_values(array_unique($raw));
    }

    // ================================================================
    // 五、通用条目渲染（[field:all] / 自定义模板兜底）
    // ================================================================

    /**
     * 零模板通用条目渲染：适配任意模型的字段集合
     *
     * list   模式：缩略图 + 标题 + 摘要 + 元信息
     * detail 模式：标题 + 全部字段的标签/值清单（富文本字段原样输出）
     */
    public static function genericItem($row, $model, $mode = 'list', array $restricted = [])
    {
        $titleField = self::titleField($model);
        $imageField = self::imageField($model);
        $url        = isset($row['url']) ? $row['url'] : '';
        $title      = $titleField !== '' && isset($row[$titleField]) ? (string)$row[$titleField] : '';
        if ($title === '') {
            $title = $model->definition()['title'] ?? $model->name();
        }

        $fields = $model->fields();

        if ($mode === 'detail') {
            $html  = '<div class="content-detail-fields">';
            $html .= '<h1 class="content-title">' . e($title) . '</h1>';
            foreach ($fields as $fname => $fdef) {
                if (!array_key_exists($fname, $row)) {
                    continue;
                }
                $type  = isset($fdef['type']) ? $fdef['type'] : 'text';
                $label = isset($fdef['label']) ? $fdef['label'] : $fname;

                // 逐字段受限：该字段只输出登录引导，不输出值
                if ($restricted !== [] && in_array($fname, $restricted, true)) {
                    $html .= '<div class="field-row field-row-restricted"><span class="field-label">' . e($label)
                        . '</span><div class="field-value">' . self::restrictedFieldHtml() . '</div></div>';
                    continue;
                }

                $val   = $row[$fname];
                if (is_array($val)) {
                    $val = implode(', ', array_map(function ($x) {
                        return is_scalar($x) ? (string)$x : '';
                    }, $val));
                }
                $val = (string)$val;

                if (in_array($type, ['editor'], true)) {
                    $html .= '<div class="field-row field-row-editor"><div class="field-value">'
                        . strip_template_tags($val) . '</div></div>';
                    continue;
                }
                if (in_array($type, ['image'], true)) {
                    $html .= '<div class="field-row"><span class="field-label">' . e($label)
                        . '</span><div class="field-value">'
                        . ($val !== '' ? '<img src="' . e($val) . '" alt="' . e($title) . '">' : '')
                        . '</div></div>';
                    continue;
                }
                if (in_array($type, ['file'], true)) {
                    $html .= '<div class="field-row"><span class="field-label">' . e($label)
                        . '</span><div class="field-value">'
                        . ($val !== '' ? '<a href="' . e($val) . '">' . e($val) . '</a>' : '')
                        . '</div></div>';
                    continue;
                }
                if (in_array($type, ['textarea'], true)) {
                    $html .= '<div class="field-row"><span class="field-label">' . e($label)
                        . '</span><div class="field-value">' . nl2br(e($val)) . '</div></div>';
                    continue;
                }
                $html .= '<div class="field-row"><span class="field-label">' . e($label)
                    . '</span><div class="field-value">' . e($val) . '</div></div>';
            }
            $html .= '</div>';
            return $html;
        }

        // list 模式
        $html  = '<div class="content-item">';
        if ($imageField !== '' && !empty($row[$imageField])) {
            $html .= '<div class="content-thumb"><a href="' . e($url) . '"><img src="'
                . e((string)$row[$imageField]) . '" alt="' . e($title) . '"></a></div>';
        }
        $html .= '<h3 class="content-title"><a href="' . e($url) . '">' . e($title) . '</a></h3>';

        // 摘要：优先 description/textarea 字段，其次 editor 字段
        $summary = '';
        foreach ($fields as $fname => $fdef) {
            if ($fname === $titleField || $fname === $imageField) {
                continue;
            }
            if (!array_key_exists($fname, $row)) {
                continue;
            }
            $type = isset($fdef['type']) ? $fdef['type'] : 'text';
            if (in_array($type, ['textarea', 'editor'], true)) {
                $val = (string)$row[$fname];
                if (trim(strip_tags($val)) !== '') {
                    $summary = '<div class="content-summary">'
                        . e(truncate(strip_tags(strip_template_tags($val)), 120, '...')) . '</div>';
                    break;
                }
            }
        }
        $html .= $summary;

        $html .= '<div class="content-meta"><span class="content-date">'
            . e(isset($row['time']) ? (string)$row['time'] : '') . '</span></div>';
        $html .= '</div>';
        return $html;
    }

    /**
     * 标题字段：title -> name -> subject
     */
    protected static function titleField($model)
    {
        $fields = $model->fields();
        foreach (['title', 'name', 'subject'] as $candidate) {
            if (isset($fields[$candidate])) {
                return $candidate;
            }
        }
        return '';
    }

    /**
     * 首个图片字段
     */
    protected static function imageField($model)
    {
        foreach ($model->fields() as $fname => $fdef) {
            if (isset($fdef['type']) && $fdef['type'] === 'image') {
                return $fname;
            }
        }
        return '';
    }

    // ================================================================
    // 六、分页
    // ================================================================

    /**
     * 生成分页 HTML（与前台既有分页风格一致）
     *
     * @param string $alias 栏目别名（非空时按 /{别名}/、/{别名}/page-N/ 生成，保持栏目作用域）
     */
    public static function buildPagination($current, $totalPages, $name, $keyword = '', $alias = '')
    {
        $current    = max(1, (int)$current);
        $totalPages = max(1, (int)$totalPages);
        $alias      = preg_replace('/[^A-Za-z0-9-]/', '', (string)$alias);

        $url = function ($page) use ($name, $keyword, $alias) {
            // 栏目作用域：分页链接回到栏目别名路径，作用域不丢失
if ($alias !== '') {
                $base = defined('SITE_URL') && SITE_URL ? SITE_URL : '';
                // 完全动态模式：栏目作用域分页回落查询串，避免残留伪静态地址
                if (function_exists('url_rewrite_enabled') && !url_rewrite_enabled()) {
                    $q = ['c' => 'Content', 'a' => 'index', 'name' => $name];
                    if ((int)$page > 1) {
                        $q['page'] = (int)$page;
                    }
                    if ($keyword !== '') {
                        $q['keyword'] = $keyword;
                    }
                    return '/index.php?' . http_build_query($q);
                }
                $link = $base . '/' . $alias . '/';
                if ((int)$page > 1) {
                    $link .= 'page-' . (int)$page . '/';
                }
                if ($keyword !== '') {
                    $link .= '?keyword=' . urlencode($keyword);
                }
                return $link;
            }
            $extra = $keyword !== '' ? ['keyword' => $keyword] : [];
            if (function_exists('content_list_url')) {
                return content_list_url($name, $page, $extra);
            }
            $q = 'c=Content&a=index&name=' . urlencode($name) . '&page=' . (int)$page;
            if ($keyword !== '') {
                $q .= '&keyword=' . urlencode($keyword);
            }
            return 'index.php?' . $q;
        };

        $html = '<div class="pagination">';
        $html .= $current > 1
            ? '<a href="' . e($url($current - 1)) . '" class="page-prev">&laquo; 上一页</a>'
            : '<span class="page-prev disabled">&laquo; 上一页</span>';

        $window = 9;
        $start  = max(1, $current - (int)floor($window / 2));
        $end    = min($totalPages, $start + $window - 1);
        $start  = max(1, $end - $window + 1);

        if ($start > 1) {
            $html .= '<a href="' . e($url(1)) . '">1</a>';
            if ($start > 2) {
                $html .= '<span class="page-gap">...</span>';
            }
        }
        for ($i = $start; $i <= $end; $i++) {
            $html .= $i === $current
                ? '<span class="page-current">' . $i . '</span>'
                : '<a href="' . e($url($i)) . '">' . $i . '</a>';
        }
        if ($end < $totalPages) {
            if ($end < $totalPages - 1) {
                $html .= '<span class="page-gap">...</span>';
            }
            $html .= '<a href="' . e($url($totalPages)) . '">' . $totalPages . '</a>';
        }

        $html .= $current < $totalPages
            ? '<a href="' . e($url($current + 1)) . '" class="page-next">下一页 &raquo;</a>'
            : '<span class="page-next disabled">下一页 &raquo;</span>';

        $html .= '</div>';
        return $html;
    }

    // ================================================================
    // 七、小工具
    // ================================================================

    /**
     * 从 $data 取参数（标签回调拿不到 Controller 的 input()）
     */
    protected static function param($data, $key, $default = null)
    {
        if (is_array($data) && array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
            return $data[$key];
        }
        return $default;
    }

    /**
     * 从 GET 取参数（标签被直接写在任意模板中时的兜底）
     */
    protected static function get($key, $default = null)
    {
        if (function_exists('input')) {
            return input($key, $default, 'get');
        }
        return isset($_GET[$key]) ? $_GET[$key] : $default;
    }
}