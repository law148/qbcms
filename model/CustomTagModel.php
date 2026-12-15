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
    public function getList($page = 1, $pageSize = 20, $keyword = '', $type = 'tag') {
        $where = '1=1';
        $params = [];

        // v1.11.0：Tab 化——content = 片段型（data_source=html），tag = 其余数据源
        if ($type === 'content') {
            $where .= " AND data_source = 'html'";
        } elseif ($type === 'tag') {
            $where .= " AND (data_source IS NULL OR data_source <> 'html')";
        }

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
     * 两类条目计数（Tab 徽标用）
     * @return array ['tag' => int, 'content' => int]
     */
    public function countByType() {
        $total = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM {$this->getTable()}");
        $content = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM {$this->getTable()} WHERE data_source = 'html'");
        return ['tag' => max(0, $total - $content), 'content' => $content];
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
     * 导出一条标签为可迁移结构（v1.11.0）
     *
     * 片段（html）只带内容；数据源型额外带条件、排序与数量，回灌时可直接重建，
     * 不需要调用方理解 conditions_json / order_by 的内部编码。
     *
     * @param array $tag 数据库行
     * @return array
     */
    public function exportTagRow($tag) {
        $source = (string)($tag['data_source'] ?? 'article');
        $row = [
            'tag_name'    => (string)($tag['tag_name'] ?? ''),
            'tag_desc'    => (string)($tag['tag_desc'] ?? ''),
            'data_source' => $source,
            'tpl_content' => (string)($tag['tpl_content'] ?? ''),
            'cache_time'  => max(0, (int)($tag['cache_time'] ?? 0)),
            'status'      => (int)($tag['status'] ?? 1) === 1 ? 1 : 0,
        ];
        if ($source !== 'html') {
            $conds = [];
            $items = json_decode((string)($tag['conditions_json'] ?? ''), true);
            if (is_array($items)) {
                foreach ($items as $item) {
                    if (is_array($item) && !empty($item['field']) && (string)($item['value'] ?? '') !== '') {
                        $conds[(string)$item['field']] = (string)$item['value'];
                    }
                }
            }
            $by = '';
            $dir = 'desc';
            if (!empty($tag['order_by']) && strpos((string)$tag['order_by'], ' ') !== false) {
                list($by, $dir) = explode(' ', (string)$tag['order_by'], 2);
            }
            $row['conditions'] = $conds;
            $row['order'] = ['by' => (string)$by, 'dir' => ($dir === 'asc' ? 'asc' : 'desc')];
            $row['limit'] = max(1, (int)($tag['limit_num'] ?? 10));
        }
        return $row;
    }

    /**
     * 导出全部标签（按 ID 升序）
     *
     * @return array 可直接写入导出文件的 tags 数组
     */
    public function exportAllRows($type = '') {
        // v1.11.0：Tab 化后「导出全部」按当前 Tab 过滤；$type 为空时导出全部
        $where = '1=1';
        if ($type === 'content') {
            $where = "data_source = 'html'";
        } elseif ($type === 'tag') {
            $where = "(data_source IS NULL OR data_source <> 'html')";
        }
        $rows = $this->findAll('*', $where, [], 'id ASC');
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->exportTagRow($row);
        }
        return $out;
    }

    /**
     * 导入单条标签（v1.11.0）
     *
     * @param array  $row  导出行结构（tag_name/data_source/tpl_content/...）
     * @param string $mode 冲突策略：skip 跳过 / overwrite 覆盖 / rename 重命名
     * @return array ['action' => created|updated|renamed|skipped|failed, 'name' => 实际名称, 'message' => 说明]
     */
    public function importOne($row, $mode = 'skip') {
        if (!is_array($row)) {
            return ['action' => 'failed', 'name' => '', 'message' => '条目不是对象结构'];
        }
        $name = trim((string)($row['tag_name'] ?? ''));
        if ($name === '' || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            return ['action' => 'failed', 'name' => $name, 'message' => '标识缺失或含非法字符（只允许字母/数字/下划线，1–64 位）'];
        }

        $source = (string)($row['data_source'] ?? 'article');
        $sources = self::dataSources();
        if ($source !== 'html' && !isset($sources[$source])) {
            return ['action' => 'failed', 'name' => $name, 'message' => '未知数据源：' . $source];
        }

        $existing = $this->getByName($name);
        $targetId = 0;
        $action = 'created';
        if ($existing) {
            if ($mode === 'skip') {
                return ['action' => 'skipped', 'name' => $name, 'message' => '已存在同名标签，按「跳过」处理'];
            }
            if ($mode === 'overwrite') {
                $targetId = (int)$existing['id'];
                $action = 'updated';
            } else {
                $base = $name;
                $suffix = 1;
                do {
                    $try = $base . '_imported' . ($suffix > 1 ? $suffix : '');
                    $suffix++;
                } while ($this->getByName($try));
                $name = $try;
                $action = 'renamed';
            }
        }

        // 条件字段白名单核对：不是该数据源支持的条件会在入库时被丢弃，事后在结果里说明，避免跨站迁移时静默失效
        $conds = is_array($row['conditions'] ?? null) ? $row['conditions'] : [];
        $dropped = [];
        if ($source !== 'html' && isset($sources[$source])) {
            foreach ($conds as $cf => $cv) {
                if (!in_array((string)$cf, $sources[$source]['fields'], true) && trim((string)$cv) !== '') {
                    $dropped[] = (string)$cf;
                }
            }
        }

        $order = is_array($row['order'] ?? null) ? $row['order'] : [];
        $data = [
            'tag_name'   => $name,
            'tag_desc'   => trim((string)($row['tag_desc'] ?? '')),
            'data_source' => $source,
            'conditions' => is_array($row['conditions'] ?? null) ? $row['conditions'] : [],
            'order_by'   => (string)($order['by'] ?? ''),
            'order_dir'  => (string)($order['dir'] ?? 'desc'),
            'limit_num'  => (int)($row['limit'] ?? 10),
            'tpl_content' => (string)($row['tpl_content'] ?? ''),
            'cache_time' => max(0, (int)($row['cache_time'] ?? 0)),
            'status'     => isset($row['status']) ? ((int)$row['status'] === 1 ? 1 : 0) : 1,
        ];

        if (!$this->saveTag($data, $targetId)) {
            return ['action' => 'failed', 'name' => $name, 'message' => '写入失败（可能同名冲突或字段不合法）'];
        }
        $message = $action === 'updated' ? '已覆盖同名标签' : ($action === 'renamed' ? '同名已存在，已改为新名称导入' : '已新建');
        if ($dropped) {
            $message .= '；已忽略该数据源不支持的条件字段：' . implode('、', $dropped);
        }
        return [
            'action'  => $action,
            'name'    => $name,
            'message' => $message,
        ];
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