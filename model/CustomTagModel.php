<?php
namespace model;

use qbcms\Core\Model;

/**
 * 自定义标签模型（L3）
 *
 * 安全设计：不开放任意 SQL，采用「数据源选择器 + 条件配置器 + 循环体模板」三段式。
 * - data_source 限定为内置数据源白名单
 * - conditions_json 中的字段、运算符、取值均按白名单校验后映射为内置标签属性
 * - tpl_content 为普通 HTML 循环体，仅支持 [field:xxx] 占位符
 */
class CustomTagModel extends Model
{
    protected $table = 'custom_tags';

    /**
     * 数据源白名单定义
     * key => [
     *   label  前台显示名称
     *   tag    映射的内置标签名
     *   fields 允许配置的属性字段
     *   orders 允许的排序项（by 字段 => 显示名）
     * ]
     */
    public static function dataSources() {
        return [
            'article' => [
                'label'  => '文章列表',
                'tag'    => 'arclist',
                'fields' => ['cid', 'tid', 'num', 'type', 'by', 'order', 'thumb'],
                'orders' => ['time' => '发布时间', 'hits' => '点击量', 'id' => 'ID', 'sort_order' => '排序值'],
            ],
            'category' => [
                'label'  => '栏目列表',
                'tag'    => 'catlist',
                'fields' => ['pid', 'num'],
                'orders' => ['sort_order' => '排序值', 'id' => 'ID'],
            ],
            'link' => [
                'label'  => '友情链接',
                'tag'    => 'linklist',
                'fields' => ['gid', 'num'],
                'orders' => ['sort_order' => '排序值', 'id' => 'ID'],
            ],
            'slider' => [
                'label'  => '轮播图',
                'tag'    => 'slider',
                'fields' => ['name', 'id'],
                'orders' => [],
            ],
            'topic' => [
                'label'  => '专题列表',
                'tag'    => 'topiclist',
                'fields' => ['num', 'by', 'order'],
                'orders' => ['sort' => '排序值', 'id' => 'ID', 'time' => '创建时间'],
            ],
            'content' => [
                'label'  => '模型内容列表',
                'tag'    => 'contentlist',
                'fields' => ['name', 'num', 'by', 'order', 'thumb'],
                'orders' => [
                    'time'      => '发布时间',
                    'id'        => 'ID',
                    'order'     => '排序值',
                    'top'       => '置顶优先',
                    'recommend' => '推荐优先',
                ],
                'descs'  => [
                    'name' => '模型标识（如 product、job；留空 = 当前页模型上下文）',
                ],
            ],
            // v1.9.1 条目 5：内容片段——不绑定数据源，后台存一段 HTML/模板片段，模板一行调用。
            // fields / orders 故意为空：片段型不参与条件筛选与排序，避免表单出现无意义项。
            'html' => [
                'label'  => '内容片段',
                'tag'    => '',
                'fields' => [],
                'orders' => [],
                'descs'  => [],
            ],
        ];
    }

    /**
     * 获取列表（分页 + 关键词搜索）
     */
    public function getList($page = 1, $pageSize = 20, $keyword = '') {
        $where = '1=1';
        $params = [];

        if (!empty($keyword)) {
            $where .= " AND (tag_name LIKE ? OR tag_desc LIKE ?)";
            $keywordLike = "%{$keyword}%";
            $params[] = $keywordLike;
            $params[] = $keywordLike;
        }

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$this->getTable()} WHERE {$where}",
            $params
        );

        $offset = ($page - 1) * $pageSize;
        $list = $this->db->fetchAll(
            "SELECT * FROM {$this->getTable()} WHERE {$where} ORDER BY id DESC LIMIT {$offset}, {$pageSize}",
            $params
        );

        $totalPages = $pageSize > 0 ? ceil($total / $pageSize) : 1;

        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }

    /**
     * 前台取用标签（仅启用）
     */
    public function getPublicTag($name) {
        return $this->find('tag_name = ? AND status = 1', [$name]);
    }

    /**
     * 按标签名查询（不分状态，后台编辑用）
     */
    public function getByName($name) {
        return $this->find('tag_name = ?', [$name]);
    }

    /**
     * 保存标签
     */
    public function saveTag($data, $id = 0) {
        $source = $data['data_source'] ?? 'article';
        $sources = self::dataSources();
        if (!isset($sources[$source])) {
            $source = 'article';
        }

        $tagName = trim($data['tag_name'] ?? '');
        if ($tagName === '') {
            return false;
        }

        // 唯一性校验：同一名称不允许并发建两条
        $exists = $this->find('tag_name = ? AND id <> ?', [$tagName, (int)$id]);
        if ($exists) {
            return false;
        }

        // 内容片段（html）不绑定数据源：清空条件与排序，数量固定 1，避免前台误用
        $isHtml = ($source === 'html');

        $save = [
            'tag_name'        => $tagName,
            'tag_desc'        => trim($data['tag_desc'] ?? ''),
            'data_source'     => $source,
            'conditions_json' => $isHtml ? '' : self::encodeConditions($source, $data['conditions'] ?? []),
            'order_by'        => $isHtml ? '' : self::normalizeOrder($source, $data['order_by'] ?? '', $data['order_dir'] ?? 'desc'),
            'limit_num'       => $isHtml ? 1 : max(1, (int)($data['limit_num'] ?? 10)),
            'tpl_content'     => trim($data['tpl_content'] ?? ''),
            'cache_time'      => max(0, (int)($data['cache_time'] ?? 0)),
            'status'          => isset($data['status']) ? (int)$data['status'] : 1,
            'update_time'     => time(),
        ];

        if ($id > 0) {
            return $this->updateById($id, $save);
        }
        $save['create_time'] = time();
        try {
            return $this->insert($save);
        } catch (\PDOException $e) {
            // 并发写入命中唯一约束时兜底
            return false;
        }
    }

    /**
     * 将表单条件配置编码为 JSON（白名单校验）
     * 输入：['field1' => 'value1', 'field2' => 'value2', ...]
     * 输出：JSON 数组 [['field' => ..., 'value' => ...], ...]
     */
    public static function encodeConditions($source, $conditions) {
        $sources = self::dataSources();
        $def = $sources[$source] ?? null;
        if (!$def || !is_array($conditions) || empty($conditions)) {
            return '';
        }

        $items = [];
        foreach ($conditions as $field => $value) {
            if (!in_array($field, $def['fields'], true)) {
                continue; // 非白名单字段一律丢弃
            }
            $value = trim((string)$value);
            if ($value === '') {
                continue;
            }
            $items[] = ['field' => $field, 'value' => $value];
        }
        return json_encode($items, JSON_UNESCAPED_UNICODE);
    }

    /**
     * 将排序配置规范化为 "字段 方向"
     */
    public static function normalizeOrder($source, $field, $dir) {
        $sources = self::dataSources();
        $def = $sources[$source] ?? null;
        $field = trim((string)$field);
        if (!$def || !isset($def['orders'][$field])) {
            return '';
        }
        $dir = (strtolower($dir) === 'asc') ? 'asc' : 'desc';
        return "{$field} {$dir}";
    }

    /**
     * 解析 conditions_json 为白名单校验后的属性数组
     * 输出形如 ['cid' => '1', 'num' => '10']，供内置标签解析使用
     */
    public static function decodeConditions($dataSource, $conditionsJson) {
        $sources = self::dataSources();
        $def = $sources[$dataSource] ?? null;
        if (!$def) {
            return [];
        }

        // auto 字段（使用方接管为当前上下文，属合法值）
        $autoFields = ['cid', 'tid', 'pid'];

        $attrs = [];
        $items = json_decode($conditionsJson ?: '', true);
        if (!is_array($items)) {
            return [];
        }
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $field = $item['field'] ?? '';
            $value = (string)($item['value'] ?? '');
            if (!in_array($field, $def['fields'], true)) {
                continue;
            }
            if ($value === '') {
                continue;
            }
            if (in_array($field, $autoFields, true) && $value === 'auto') {
                $attrs[$field] = 'auto';
            } elseif ($field === 'cid') {
                // cid 支持逗号分隔多栏目（如 "1,2,3"）：仅保留正整数、去重后按逗号回传
                $list = [];
                foreach (explode(',', $value) as $one) {
                    $one = (int)trim($one);
                    if ($one > 0) {
                        $list[] = $one;
                    }
                }
                $list = array_values(array_unique($list));
                if ($list) {
                    $attrs[$field] = implode(',', $list);
                }
            } elseif (in_array($field, ['tid', 'pid', 'gid', 'num', 'type', 'id'], true)) {
                $attrs[$field] = (string)(int)$value;
            } else {
                $attrs[$field] = $value;
            }
        }
        return $attrs;
    }

    /**
     * 由标签记录构建最终属性（合并条件、排序、数量）
     */
    public static function buildAttrs($tag) {
        // 内容片段不映射任何内置标签，无属性可构建
        if (($tag['data_source'] ?? '') === 'html') {
            return [];
        }
        $sources = self::dataSources();
        $def = $sources[$tag['data_source']] ?? null;
        if (!$def) {
            return [];
        }

        $attrs = self::decodeConditions($tag['data_source'], $tag['conditions_json'] ?? '');

        // 排序：order_by = "field dir" -> by/order
        if (!empty($tag['order_by']) && strpos($tag['order_by'], ' ') !== false) {
            list($by, $dir) = explode(' ', $tag['order_by'], 2);
            if (isset($def['orders'][$by])) {
                $attrs['by'] = $by;
                $attrs['order'] = ($dir === 'asc') ? 'asc' : 'desc';
            }
        }

        // 数量：limit_num 兜底（num 未配置时生效）
        if (empty($attrs['num']) && (int)$tag['limit_num'] > 0) {
            $attrs['num'] = (string)(int)$tag['limit_num'];
        }
        return $attrs;
    }

    /**
     * 删除标签缓存文件
     * 文件名规则必须与 View::parseCustomTag() 保持一致：md5('custom_' . $name) . '.html'
     */
    public function clearTagCache($name) {
        $file = CACHE_PATH . '/tag/' . md5('custom_' . $name) . '.html';
        if (is_file($file)) {
            @unlink($file);
        }
    }
}