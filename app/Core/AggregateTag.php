<?php
/**
 * 动态内容模型 · 跨模型聚合与栏目分组标签（v1.9.1 条目 3 / 4）
 *
 *   {qbcms:anylist models="article,product,case" num="10" by="time" order="desc" cid="1,4" thumb="1"}
 *       ... 循环体：[field:title] [field:url] [field:time] [field:model_name] [field:catname] ...
 *   {/qbcms:anylist}
 *
 *   {qbcms:catitems cid="1,4,7" num="5"}
 *       <div class="cat-block">
 *         <h3>[field:cat_name]</h3>
 *         <ul>[field:items]</ul>
 *       </div>
 *       {qbcms:catitem}<li><a href="[field:url]">[field:title]</a></li>{/qbcms:catitem}
 *   {/qbcms:catitems}
 *
 * 设计要点（与 DynamicContentTag 保持一致）：
 *  - 标签回调签名固定为 ($content, $attrs, $data)，拿不到 View 实例；
 *    复用父类的 renderBody() 做类型感知的 [field:] 替换、formatRow() 补派生字段。
 *  - 表名/列名全部来自 ModelRegistry / DDL 反射（白名单），禁止拼接原始输入；
 *    LIMIT / OFFSET 一律 int 化，模型名经 `/^[a-z][a-z0-9_]{0,63}$/` 校验。
 *  - 入口型模型（page / topic / link / guestbook）无列表语义，聚合与分组一律跳过，
 *    不输出入口链接、不占条数（用户 2026-12-07 22:29 拍板）。
 *  - 块标签不支持嵌套，catitems 在自身内部完成「栏目循环 + 内容循环」两层渲染，
 *    子块 {qbcms:catitem} 提供单条模板。
 */
namespace qbcms\Core;

class AggregateTag extends DynamicContentTag
{
    /** 入口型模型：无列表语义，聚合/分组时跳过 */
    const ENTRY_MODELS = array('page', 'topic', 'link', 'guestbook');

    /** 单次聚合的模型数量上限 */
    const MAX_MODELS = 12;

    /** 条数上限（对齐 contentlist 的 100 口径，取更保守的 50） */
    const MAX_NUM = 50;

    /** catitems 栏目数量上限 */
    const MAX_CIDS = 20;

    /** catitems 条目插入点占位（子块 {qbcms:catitem} 所在位置） */
    const ITEMS_TOKEN = '<!--qbcms-items-->';

    /** @var array 栏目名缓存 */
    private static $catNameCache = array();

    /**
     * 幂等注册两个聚合标签（由 DynamicContentTag::register() 调用，
     * 从而自动覆盖 index.php / admin/index.php / StaticHtml 三处注册入口）
     */
    public static function register()
    {
        View::registerTag('anylist', array(__CLASS__, 'anylist'));
        View::registerTag('catitems', array(__CLASS__, 'catitems'));
    }

    // ================================================================
    // 一、跨模型聚合 {qbcms:anylist}
    // ================================================================

    /**
     * {qbcms:anylist} 块标签：跨模型聚合，按统一时间序输出
     *
     * 参数：
     *   models  必填，模型标识逗号列表；all = 全部已启用模型（入口型自动跳过）
     *   cid     可选，栏目 id 逗号列表（含子栏目），auto = 当前栏目
     *   num     总数，默认 10，上限 50
     *   by      time|update|id|order（默认 time）
     *   order   desc|asc（默认 desc）
     *   page    true = 按 num 分页（读取 ?page=N）
     *   thumb   1 / 0，只取有/无封面图
     */
    public static function anylist($content, $attrs = array(), $data = array())
    {
        if (!is_string($content) || trim($content) === '') {
            return '';
        }
        $names = self::aggregateModels($attrs);
        if ($names === array()) {
            return '';
        }

        $num    = self::intAttr($attrs, 'num', 10, 1, self::MAX_NUM);
        $by     = isset($attrs['by']) ? strtolower(trim((string)$attrs['by'])) : 'time';
        $dir    = (isset($attrs['order']) && strtolower((string)$attrs['order']) === 'asc') ? 'ASC' : 'DESC';
        $thumb  = isset($attrs['thumb']) ? strtolower(trim((string)$attrs['thumb'])) : '';
        $cidIds = self::categoryIds($attrs, $data);

        $paged  = isset($attrs['page']) && strtolower((string)$attrs['page']) === 'true';
        $page   = $paged ? max(1, (int)self::get('page', 1)) : 1;
        $offset = ($page - 1) * $num;

        $params = array();
        $subs   = array();
        // 自定义字段并集：UNION 各段按同一列序投影，缺失列以 NULL 补齐，
        // 保证跨模型时 price / sku / salary 等模型字段在 [field:xxx] 里可用且不错位。
        $extraCols = self::aggregateFieldColumns($names);
        foreach ($names as $name) {
            $sub = self::aggregateSubQuery($name, $cidIds, $thumb, $extraCols, $params);
            if ($sub !== '') {
                $subs[] = $sub;
            }
        }
        if ($subs === array()) {
            return '';
        }

        $orderCol = self::aggregateSortColumn($by);
        $sql = 'SELECT * FROM (' . implode(' UNION ALL ', $subs) . ') t'
            . ' ORDER BY t.' . $orderCol . ' ' . $dir . ', t.id DESC'
            . ' LIMIT ' . (int)$num . ' OFFSET ' . (int)$offset;

        try {
            $rows = Database::getInstance()->fetchAll($sql, $params);
        } catch (\Throwable $e) {
            return '';
        }
        if (!is_array($rows) || $rows === array()) {
            return '';
        }

        $html = '';
        foreach ($rows as $row) {
            $name = isset($row['model_name']) ? strtolower(trim((string)$row['model_name'])) : '';
            if ($name === '' || !ModelRegistry::instance()->has($name)) {
                continue;
            }
            try {
                $model = DynamicModel::of($name);
            } catch (\Throwable $e) {
                continue;
            }
            $item = self::formatRow($row, $model, $name);
            $cid  = isset($row['category_id']) ? (int)$row['category_id'] : 0;
            $item['cid']     = $cid;
            $item['catname'] = self::catName($cid);
            $item['url']     = self::contentItemUrl($name, $item);
            $html .= self::renderBody($content, $item, $model);
        }
        return $html;
    }

    /**
     * 参与模型的字段并集（仅取真实存在的列，去掉公共投影列，最多 60 个）
     *
     * @param string[] $names
     * @return string[]
     */
    private static function aggregateFieldColumns(array $names)
    {
        $reserved = array(
            'id', 'title', 'create_time', 'update_time', 'category_id',
            'status', 'thumb', 'sort_order', 'is_top', 'model_name',
        );
        $registry = ModelRegistry::instance();
        $out = array();
        foreach ($names as $name) {
            try {
                $model = DynamicModel::of($name, $registry);
            } catch (\Throwable $e) {
                continue;
            }
            foreach (array_keys($model->fields()) as $fname) {
                if (in_array($fname, $reserved, true) || isset($out[$fname])) {
                    continue;
                }
                if ($model->hasColumn($fname)) {
                    $out[$fname] = $fname;
                }
            }
        }
        return array_slice(array_values($out), 0, 60);
    }

    /**
     * 构造单个模型的聚合子查询（UNION ALL 的一段）
     *
     * 只投影公共列，缺失列以 NULL 补齐，保证各段列数一致；
     * 列名取自 DDL 反射结果（actualColumns），不含用户输入。
     *
     * @param string $name    模型标识（已校验）
     * @param array  $cidIds  栏目 id 列表（空 = 不限栏目）
     * @param string $thumb   "1" / "0" / ''
     * @param array  $extraCols 参与模型的字段并集（各段同序投影，缺失补 NULL）
     * @param array  $params  占位符参数（按引用累积）
     * @return string
     */
    private static function aggregateSubQuery($name, array $cidIds, $thumb, array $extraCols, array &$params)
    {
        $registry = ModelRegistry::instance();
        if (!$registry->has($name)) {
            return '';
        }
        $def = $registry->get($name);
        if (!is_array($def) || (isset($def['status']) && (int)$def['status'] !== 1)) {
            return '';
        }
        try {
            $model = DynamicModel::of($name, $registry);
        } catch (\Throwable $e) {
            return '';
        }
        $cols = $model->actualColumns();
        if (empty($cols)) {
            return '';
        }

        $table = $model->fullTable();
        $pick = function ($candidates) use ($cols) {
            foreach ($candidates as $c) {
                if ($c !== '' && in_array($c, $cols, true)) {
                    return $c;
                }
            }
            return '';
        };

        $titleCol = $pick(array('title', 'name', 'subject'));
        $thumbCol = $pick(array('thumb', self::imageField($model)));
        $catCol   = $pick(array('category_id'));

        $sel = array();
        $sel[] = in_array('id', $cols, true) ? 'id AS id' : 'NULL AS id';
        $sel[] = $titleCol !== '' ? $titleCol . ' AS title' : 'NULL AS title';
        $sel[] = $pick(array('create_time')) !== '' ? 'create_time AS create_time' : 'NULL AS create_time';
        $sel[] = $pick(array('update_time')) !== '' ? 'update_time AS update_time' : 'NULL AS update_time';
        $sel[] = $catCol !== '' ? $catCol . ' AS category_id' : 'NULL AS category_id';
        $sel[] = $pick(array('status')) !== '' ? 'status AS status' : '1 AS status';
        $sel[] = $thumbCol !== '' ? $thumbCol . ' AS thumb' : 'NULL AS thumb';
        $sel[] = $pick(array('sort_order')) !== '' ? 'sort_order AS sort_order' : '0 AS sort_order';
        $sel[] = $pick(array('is_top')) !== '' ? 'is_top AS is_top' : '0 AS is_top';
        $sel[] = "'" . $name . "' AS model_name";

        // 自定义字段并集投影：本模型有该列则取列值，否则 NULL（保持列序一致）
        foreach ($extraCols as $col) {
            $sel[] = in_array($col, $cols, true) ? $col . ' AS ' . $col : 'NULL AS ' . $col;
        }

        $where = array();
        if (in_array('status', $cols, true)) {
            $where[] = 'status = 1';
        }
        if ($catCol !== '') {
            if ($cidIds !== array()) {
                $ph = implode(',', array_fill(0, count($cidIds), '?'));
                $where[] = $catCol . ' IN (' . $ph . ')';
                foreach ($cidIds as $one) {
                    $params[] = (int)$one;
                }
            }
            // 停用栏目的内容不输出；隐藏栏目只影响导航，聚合照常可调
            $where[] = '(' . $catCol . ' IS NULL OR ' . $catCol . ' = 0 OR ' . $catCol . ' IN (SELECT id FROM '
                . Database::getInstance()->table('categories') . ' WHERE status = 1))';
        }
        if (($thumb === '1' || $thumb === '0') && $thumbCol !== '') {
            if ($thumb === '1') {
                $where[] = $thumbCol . " IS NOT NULL AND TRIM(" . $thumbCol . ") <> ''";
            } else {
                $where[] = '(' . $thumbCol . ' IS NULL OR TRIM(' . $thumbCol . ") = '')";
            }
        }
        // 未登录访客不输出会员专属文章（与 arclist / 搜索口径一致）
        if (in_array('member_only', $cols, true)
            && (!function_exists('member_is_logged_in') || !member_is_logged_in())) {
            $where[] = 'member_only = 0';
        }

        $whereSql = $where === array() ? '1=1' : implode(' AND ', $where);
        return 'SELECT ' . implode(', ', $sel) . ' FROM ' . $table . ' WHERE ' . $whereSql;
    }

    /**
     * 聚合排序字段（外层别名，必须在投影列内）
     */
    private static function aggregateSortColumn($by)
    {
        $map = array(
            'time'        => 'create_time',
            'date'        => 'create_time',
            'update'      => 'update_time',
            'update_time' => 'update_time',
            'id'          => 'id',
            'order'       => 'sort_order',
            'sort'        => 'sort_order',
        );
        return isset($map[$by]) ? $map[$by] : 'create_time';
    }

    /**
     * 解析 models 参数：逗号列表或 all；过滤入口型模型、不存在与停用模型
     *
     * @return string[]
     */
    private static function aggregateModels($attrs)
    {
        $raw = isset($attrs['models']) ? strtolower(trim((string)$attrs['models'])) : '';
        if ($raw === '') {
            return array();
        }
        $registry = ModelRegistry::instance();
        $list = ($raw === 'all') ? $registry->names(true) : array_map('trim', explode(',', $raw));

        $out = array();
        foreach ($list as $one) {
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $one)) {
                continue;
            }
            if (in_array($one, self::ENTRY_MODELS, true)) {
                continue;
            }
            if (!$registry->has($one)) {
                continue;
            }
            $def = $registry->get($one);
            if ((int)(isset($def['status']) ? $def['status'] : 1) !== 1) {
                continue;
            }
            $out[$one] = $one;
        }
        return array_slice(array_values($out), 0, self::MAX_MODELS);
    }

    /**
     * 解析 cid 参数为栏目 id 列表（含子栏目展开；auto = 当前栏目，最多 50 个）
     */
    private static function categoryIds($attrs, $data)
    {
        $raw = isset($attrs['cid']) ? trim((string)$attrs['cid']) : '';
        if ($raw === '') {
            return array();
        }
        if (strtolower($raw) === 'auto') {
            $raw = (string)(int)self::param($data, 'category_id', 0);
        }
        $picked = array();
        foreach (explode(',', $raw) as $one) {
            $one = (int)trim($one);
            if ($one > 0) {
                $picked[$one] = $one;
            }
        }
        $picked = array_slice(array_values($picked), 0, 50);
        if ($picked === array()) {
            return array();
        }
        $catModel = new \model\CategoryModel();
        $ids = array();
        foreach ($picked as $one) {
            $ids[] = $one;
            foreach ($catModel->getChildIds($one) as $child) {
                $ids[] = (int)$child;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * 栏目名（带进程内缓存；0 / 不存在返回空串）
     */
    private static function catName($cid)
    {
        $cid = (int)$cid;
        if ($cid <= 0) {
            return '';
        }
        if (!array_key_exists($cid, self::$catNameCache)) {
            $name = '';
            try {
                $row = (new \model\CategoryModel())->findById($cid);
                if (is_array($row) && isset($row['name'])) {
                    $name = (string)$row['name'];
                }
            } catch (\Throwable $e) {
                $name = '';
            }
            self::$catNameCache[$cid] = $name;
        }
        return self::$catNameCache[$cid];
    }

    /**
     * 条目规范地址
     *
     * 内置文章模型的详情地址走栏目别名（arclist 口径：/{栏目别名}/{id}.html），
     * content_url('article', …) 生成的是模型前缀地址，两者会形成双入口，故这里校正；
     * 自定义模型沿用 content_url 的模型前缀地址（与 contentlist 一致）。
     */
    private static function contentItemUrl($name, array $item)
    {
        $id = isset($item['id']) ? (int)$item['id'] : 0;
        $fallback = isset($item['url']) ? (string)$item['url'] : '';
        if ($id <= 0) {
            return $fallback;
        }
        if ($name === 'article' && function_exists('article_url')) {
            return article_url($id);
        }
        if ($fallback !== '') {
            return $fallback;
        }
        return function_exists('content_url') ? content_url($name, $id) : '';
    }

    // ================================================================
    // 二、栏目分组各 N 条 {qbcms:catitems}
    // ================================================================

    /**
     * {qbcms:catitems} 块标签：按 cid 顺序逐栏目输出，每栏目 num 条
     *
     * 参数：
     *   cid           必填，栏目 id 逗号列表（上限 20）
     *   num           每栏目条数（默认 5，上限 50；区别于 anylist 的“总数”）
     *   with_children 1（默认）= 含子栏目；0 = 仅本栏目
     *   by / order    与 arclist 对齐
     *   models        可选，限定参与模型（逗号列表）
     *
     * 块体两种写法：
     *   1) 带子块 {qbcms:catitem}...{/qbcms:catitem}：块体是栏目组模板，
     *      可用 [field:items]（该栏目全部条目）、[field:cat_id/cat_name/cat_url/cat_model/cat_count]；
     *   2) 不带子块：块体即单条模板，栏目信息以 [field:cat_name] 等随每条重复输出。
     *
     * 跳过规则：停用栏目、入口型模型栏目、模型不存在/停用、无内容的栏目一律不输出；
     * 跳过项不占条数、不影响其他栏目。
     */
    public static function catitems($content, $attrs = array(), $data = array())
    {
        if (!is_string($content) || trim($content) === '') {
            return '';
        }
        $cids = self::catitemsCids($attrs);
        if ($cids === array()) {
            return '';
        }

        $num = self::intAttr($attrs, 'num', 5, 1, self::MAX_NUM);
        $withChildren = !(isset($attrs['with_children'])
            && in_array(strtolower(trim((string)$attrs['with_children'])), array('0', 'false', 'no'), true));

        $onlyModels = array();
        if (isset($attrs['models']) && trim((string)$attrs['models']) !== '') {
            $onlyModels = self::aggregateModels(array('models' => $attrs['models']));
            if ($onlyModels === array()) {
                return '';
            }
        }

        // 拆分「栏目组模板」与「单条模板」：
        // 有 {qbcms:catitem} 子块时，子块位置即条目插入点（占位符替换，避免与模板里
        // 用户自己写的 [field:items] 重复展开导致条目输出两遍）。
        $itemTpl  = '';
        $groupTpl = $content;
        if (preg_match('/\{qbcms:catitem\}(.*?)\{\/qbcms:catitem\}/s', $content, $m)) {
            $itemTpl  = $m[1];
            $groupTpl = str_replace($m[0], self::ITEMS_TOKEN, $content);
        } else {
            $itemTpl = $content;
        }

        $sortAttrs = array(
            'by'    => isset($attrs['by']) ? $attrs['by'] : '',
            'order' => isset($attrs['order']) ? $attrs['order'] : '',
        );

        $catModel = new \model\CategoryModel();
        $html = '';

        foreach ($cids as $cid) {
            $cat = $catModel->findById($cid);
            if (!is_array($cat)) {
                continue;
            }
            if (isset($cat['status']) && (int)$cat['status'] !== 1) {
                continue; // 停用栏目：不输出
            }
            $mname = strtolower(trim(isset($cat['model']) ? (string)$cat['model'] : ''));
            if ($mname === '' || in_array($mname, self::ENTRY_MODELS, true)) {
                continue; // 入口型栏目：无列表语义，直接跳过、不占条数
            }
            if ($onlyModels !== array() && !in_array($mname, $onlyModels, true)) {
                continue;
            }

            // 复用 contentlist 的查询上下文（栏目状态、关键词、排序白名单、模型白名单一致）
            $ctxAttrs = array('name' => $mname, 'num' => (string)$num);
            if ($withChildren) {
                $ctxAttrs['cid'] = (string)$cid;
            }
            $ctx = self::resolveQuery($ctxAttrs, $data, false);
            if ($ctx === null) {
                continue; // 模型不存在/停用
            }
            $model  = $ctx['model'];
            $where  = $ctx['where'];
            $params = $ctx['params'];
            if (!$withChildren) {
                $where .= ' AND category_id = ?';
                $params[] = (int)$cid;
            }

            try {
                $rows = $model->findAll($where, $params, self::resolveOrder($sortAttrs, $model), $num, 0);
            } catch (\Throwable $e) {
                continue;
            }
            if (!is_array($rows) || $rows === array()) {
                continue; // 无内容的栏目不输出空壳
            }

            $catUrl = function_exists('category_url') ? category_url($cat) : '';
            $items  = '';
            foreach ($rows as $row) {
                $item = self::formatRow($row, $model, $mname);
                $item['cat_id']   = (int)$cid;
                $item['cat_name'] = (string)$cat['name'];
                $item['cat_url']  = $catUrl;
                $item['catname']  = (string)$cat['name'];
                $item['url']      = self::contentItemUrl($mname, $item);
                $items .= self::renderBody($itemTpl, $item, $model);
            }

            if ($itemTpl === $content) {
                // 无子块：块体即单条模板，直接拼接（每个条目都携带 cat_*）
                $html .= $items;
                continue;
            }

            $group = $groupTpl;
            if (strpos($group, '[field:items]') !== false) {
                // 组模板显式写了 [field:items]：以其为插入点，子块位置不再重复展开
                $group = str_replace('[field:items]', $items, $group);
                $group = str_replace(self::ITEMS_TOKEN, '', $group);
            } elseif (strpos($group, self::ITEMS_TOKEN) !== false) {
                // 子块 {qbcms:catitem} 所在位置即条目插入点（推荐写法：把子块放进目标容器）
                $group = str_replace(self::ITEMS_TOKEN, $items, $group);
            } else {
                $group .= $items;
            }
            $group = str_replace(
                array('[field:cat_id]', '[field:cat_name]', '[field:cat_url]', '[field:cat_model]', '[field:cat_count]'),
                array((string)$cid, e((string)$cat['name']), e($catUrl), e($mname), (string)count($rows)),
                $group
            );
            // 组模板只提供栏目级字段，未命中项清空，避免裸标签输出
            $group = preg_replace('/\[field:[^\]]*\]/', '', $group);
            $html .= $group;
        }

        return $html;
    }

    /**
     * 解析 catitems 的 cid 列表（必填，去重，上限 MAX_CIDS）
     *
     * @return int[]
     */
    private static function catitemsCids($attrs)
    {
        $raw = isset($attrs['cid']) ? trim((string)$attrs['cid']) : '';
        if ($raw === '') {
            return array();
        }
        $out = array();
        foreach (explode(',', $raw) as $one) {
            $one = (int)trim($one);
            if ($one > 0) {
                $out[$one] = $one;
            }
        }
        return array_slice(array_values($out), 0, self::MAX_CIDS);
    }

    /**
     * 读取正数属性并夹取上下限
     */
    private static function intAttr($attrs, $key, $default, $min, $max)
    {
        $val = isset($attrs[$key]) ? (int)$attrs[$key] : 0;
        if ($val <= 0) {
            $val = $default;
        }
        return max($min, min($max, $val));
    }
}