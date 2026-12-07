<?php
/**
 * DynamicModel - 字段驱动的动态内容模型（通用 CRUD）
 *
 * 职责：
 *   1. 依据 ModelRegistry 中注册的模型定义，对任意动态表做增删改查，
 *      无需为每个内容类型编写专用模型类。
 *   2. 表名与列名一律取自注册中心（白名单），任何原始输入都不直接进入 SQL；
 *      排序字段、查询条件字段都先与实际表列求交集，非法字段被丢弃或拒绝。
 *   3. 写入时按字段类型做值转换（int/bool/decimal/checkbox/json…），
 *      读取时把 json / checkbox 列解码为数组，供前台标签与后台表单直接使用。
 *   4. 自动维护 create_time / update_time（仅当表中存在对应列）。
 *
 * 依赖：qbcms\Core\ModelRegistry（模型定义与列白名单）、qbcms\Core\Database（执行）。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class DynamicModel
{
    /**
     * 模型特性列（列型能力：置顶 / 推荐）：自定义内容表启用「模型特性开关」后由 DDL 补列，
     * 未补列时通过与实际列的 intersection 自动失效，安全无副作用。
     *
     * 列名一律由声明式能力表派生（ContentCapabilities），新增列型能力只需在能力表加一行，
     * 无需再改动本类，避免多处硬编码导致漏改。
     *
     * @return string[]
     */
    public static function featureColumns()
    {
        return ContentCapabilities::columnNames();
    }

    /** @var ModelRegistry */
    private $registry;

    /** @var array 归一化后的模型定义 */
    private $definition;

    /** @var string 模型名 */
    private $name;

    /** @var string 表名（不含前缀） */
    private $table;

    /** @var string[] 列白名单（字段集 ∪ 基础列，再与实际表列求交集） */
    private $allowedColumns = null;

    /**
     * @param string             $name     模型名
     * @param ModelRegistry|null $registry 注册中心；为空时取全局单例
     * @throws \RuntimeException 模型未定义
     */
    public function __construct($name, $registry = null)
    {
        $this->registry = $registry ?: ModelRegistry::instance();
        $name = strtolower(trim((string)$name));
        $def = $this->registry->get($name);
        if ($def === null) {
            throw new \RuntimeException('未定义的动态模型: ' . $name);
        }
        $this->name = $def['name'];
        $this->table = $def['table'];
        $this->definition = $def;
    }

    /**
     * 按模型名构造（语法糖）
     * @param string             $name
     * @param ModelRegistry|null $registry
     * @return DynamicModel
     */
    public static function of($name, $registry = null)
    {
        return new self($name, $registry);
    }

    // ================================================================
    // 一、元信息
    // ================================================================

    /** @return string */
    public function name()
    {
        return $this->name;
    }

    /** @return string 不含前缀的表名 */
    public function table()
    {
        return $this->table;
    }

    /** @return string 含前缀的表名 */
    public function fullTable()
    {
        return $this->registry->db()->table($this->table);
    }

    /** @return array name => 字段定义 */
    public function fields()
    {
        return $this->definition['fields'];
    }

    /** @return array|null */
    public function field($field)
    {
        return isset($this->definition['fields'][$field]) ? $this->definition['fields'][$field] : null;
    }

    /** @return array */
    public function options()
    {
        return $this->definition['options'];
    }

    /** @return bool */
    public function isSystem()
    {
        return !empty($this->definition['is_system']);
    }

    /** @return array */
    public function definition()
    {
        return $this->definition;
    }

    /** @return string[] 实际表列 */
    public function actualColumns()
    {
        return $this->registry->columnsOf($this->table);
    }

    /**
     * 可安全用于 ORDER BY / WHERE 的列白名单
     * 规则：字段集 ∪ 基础列，再与实际表列求交集，杜绝拼到不存在的列与注入。
     * @return string[]
     */
    public function allowedColumns()
    {
        if ($this->allowedColumns === null) {
            $actual = $this->actualColumns();
            $candidate = array_merge(
                array_keys($this->fields()),
                ModelRegistry::BASE_COLUMNS,
                [\qbcms\Core\Db\ModelSchema::CONTENT_CATEGORY_COLUMN],
self::featureColumns()
            );
            $this->allowedColumns = array_values(array_intersect($actual, $candidate));
        }
        return $this->allowedColumns;
    }

    /**
     * 可写列（插入 / 更新白名单）
     * @param bool $includeTimestamps 是否包含 create_time / update_time
     * @param bool $forUpdate         更新时排除 id
     * @return string[]
     */
    public function writableColumns($includeTimestamps = true, $forUpdate = true)
    {
        $candidate = array_keys($this->fields());
        if ($includeTimestamps) {
            $candidate[] = 'create_time';
            $candidate[] = 'update_time';
        }
        $candidate[] = 'status';
        $candidate[] = 'sort_order';
        $candidate[] = \qbcms\Core\Db\ModelSchema::CONTENT_CATEGORY_COLUMN;
        foreach (self::featureColumns() as $fc) {
            $candidate[] = $fc;
        }
        $candidate = array_unique($candidate);
        $cols = array_values(array_intersect($this->actualColumns(), $candidate));
        if ($forUpdate) {
            $cols = array_values(array_diff($cols, ['id']));
        }
        return $cols;
    }

    /** @return bool */
    public function hasColumn($column)
    {
        return in_array($column, $this->actualColumns(), true);
    }

    /** @return string[] 可搜索字段名 */
    public function searchableFields()
    {
        $out = [];
        foreach ($this->fields() as $fname => $def) {
            if (!empty($def['searchable']) && $this->hasColumn($fname)) {
                $out[] = $fname;
            }
        }
        return $out;
    }

    // ================================================================
    // 二、排序与条件（白名单抽取，禁止原始输入拼接）
    // ================================================================

    /**
     * 归一化 ORDER BY 片段：逐项校验「列名 [+ 方向]」，不在白名单的项一律丢弃。
     *
     * @param string|array $order
     * @param string       $default 全部非法时的兜底排序
     * @return string 归一化后的排序片段（可能为空串）
     */
    public function normalizeOrder($order, $default = 'id DESC')
    {
        if (is_array($order)) {
            $order = implode(', ', $order);
        }
        $order = (string)$order;
        $allowed = $this->allowedColumns();
        $items = [];

        foreach (explode(',', $order) as $piece) {
            $piece = trim($piece);
            if ($piece === '') {
                continue;
            }
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(?:\s+(ASC|DESC))?$/i', $piece, $m)) {
                continue; // 含函数、括号、注释等一律丢弃
            }
            $col = $m[1];
            if (!in_array($col, $allowed, true)) {
                continue; // 非白名单列丢弃
            }
            $dir = isset($m[2]) && $m[2] !== '' ? strtoupper($m[2]) : 'ASC';
            $items[] = $col . ' ' . $dir;
        }

        if (empty($items) && $default !== '') {
            return $this->normalizeOrder($default, '');
        }
        return implode(', ', $items);
    }

    /**
     * 由关联数组构造参数化条件（列名走白名单，值走占位符）
     *
     * @param array  $conditions col => value；值为数组时生成 IN (...)
     * @param string $logic      AND | OR
     * @return array [sql, params]
     * @throws \InvalidArgumentException 含非白名单列
     */
    public function condition(array $conditions, $logic = 'AND')
    {
        $logic = strtoupper($logic) === 'OR' ? ' OR ' : ' AND ';
        $allowed = $this->allowedColumns();
        $parts = [];
        $params = [];

        foreach ($conditions as $col => $value) {
            $col = (string)$col;
            if (!in_array($col, $allowed, true)) {
                throw new \InvalidArgumentException('非法查询列: ' . $col);
            }
            if (is_array($value)) {
                if (empty($value)) {
                    $parts[] = '1 = 0';
                    continue;
                }
                $ph = implode(', ', array_fill(0, count($value), '?'));
                $parts[] = $col . ' IN (' . $ph . ')';
                foreach ($value as $v) {
                    $params[] = $v;
                }
            } elseif ($value === null) {
                $parts[] = $col . ' IS NULL';
            } else {
                $parts[] = $col . ' = ?';
                $params[] = $value;
            }
        }

        return [empty($parts) ? '1=1' : implode($logic, $parts), $params];
    }

    // ================================================================
    // 三、查询
    // ================================================================

    /**
     * 按主键取单行
     * @param int $id
     * @return array|null
     */
    public function find($id)
    {
        return $this->findOne('id = ?', [(int)$id]);
    }

    /**
     * 取单行（条件已参数化）
     * @param string $where 不含 WHERE 关键字
     * @param array  $params
     * @return array|null
     */
    public function findOne($where, array $params = [])
    {
        $sql = 'SELECT * FROM ' . $this->fullTable() . ' WHERE ' . ($where !== '' ? $where : '1=1') . ' LIMIT 1';
        $row = $this->registry->db()->fetch($sql, $params);
        return $row === false || $row === null ? null : $this->hydrateRow($row);
    }

    /**
     * 查询多行
     * @param string       $where
     * @param array        $params
     * @param string|array $order
     * @param int          $limit
     * @param int          $offset
     * @return array
     */
    public function findAll($where = '1=1', array $params = [], $order = '', $limit = 0, $offset = 0)
    {
        $sql = 'SELECT * FROM ' . $this->fullTable();
        if ($where !== '' && $where !== null) {
            $sql .= ' WHERE ' . $where;
        }
        $orderSql = $this->normalizeOrder($order);
        if ($orderSql !== '') {
            $sql .= ' ORDER BY ' . $orderSql;
        }
        $limit = (int)$limit;
        if ($limit > 0) {
            $sql .= ' LIMIT ' . max(0, (int)$offset) . ', ' . $limit;
        }
        $rows = $this->registry->db()->fetchAll($sql, $params);
        return array_map([$this, 'hydrateRow'], $rows);
    }

    /**
     * 统计
     * @param string $where
     * @param array  $params
     * @return int
     */
    public function count($where = '1=1', array $params = [])
    {
        $sql = 'SELECT COUNT(*) FROM ' . $this->fullTable();
        if ($where !== '' && $where !== null) {
            $sql .= ' WHERE ' . $where;
        }
        return (int)$this->registry->db()->fetchColumn($sql, $params);
    }

    /**
     * 分页查询
     * @param int    $page
     * @param int    $perPage
     * @param string $where
     * @param array  $params
     * @param string|array $order
     * @return array ['list','total','page','perPage','totalPages']
     */
    public function paginate($page = 1, $perPage = 15, $where = '1=1', array $params = [], $order = '')
    {
        $page = max(1, (int)$page);
        $perPage = max(1, (int)$perPage);
        $total = $this->count($where, $params);
        $offset = ($page - 1) * $perPage;
        $list = $this->findAll($where, $params, $order, $perPage, $offset);
        return [
            'list'       => $list,
            'total'      => $total,
            'page'       => $page,
            'perPage'    => $perPage,
            'totalPages' => (int)ceil($total / $perPage),
        ];
    }

    /**
     * 关键词搜索（仅覆盖可搜索字段，参数化 LIKE）
     * @param string $keyword
     * @param string $where
     * @param array  $params
     * @param string|array $order
     * @param int    $limit
     * @param int    $offset
     * @return array
     */
    public function search($keyword, $where = '1=1', array $params = [], $order = '', $limit = 0, $offset = 0)
    {
        $keyword = (string)$keyword;
        $searchable = $this->searchableFields();
        if ($keyword === '' || empty($searchable)) {
            return [];
        }
        $like = [];
        $likeParams = [];
        foreach ($searchable as $col) {
            $like[] = $col . ' LIKE ?';
            $likeParams[] = '%' . $keyword . '%';
        }
        $clause = '(' . implode(' OR ', $like) . ')';
        $combined = ($where !== '' && $where !== null && $where !== '1=1') ? '(' . $where . ') AND ' . $clause : $clause;
        return $this->findAll($combined, array_merge($params, $likeParams), $order, $limit, $offset);
    }

    // ================================================================
    // 四、写入
    // ================================================================

    /**
     * 新增
     * @param array $data
     * @return int 新记录主键
     * @throws \InvalidArgumentException 无有效字段
     */
    public function insert(array $data)
    {
        $row = $this->filterData($data, false);
        if (empty($row)) {
            throw new \InvalidArgumentException('无有效字段可写入（模型 ' . $this->name . '）');
        }
        $now = time();
        if ($this->hasColumn('create_time') && !array_key_exists('create_time', $row)) {
            $row['create_time'] = $now;
        }
        if ($this->hasColumn('update_time') && !array_key_exists('update_time', $row)) {
            $row['update_time'] = $now;
        }
        return (int)$this->registry->db()->insert($this->table, $row);
    }

    /**
     * 更新
     * @param int   $id
     * @param array $data
     * @return int 影响行数
     * @throws \InvalidArgumentException 无有效字段
     */
    public function update($id, array $data)
    {
        $row = $this->filterData($data, true);
        if (empty($row)) {
            throw new \InvalidArgumentException('无有效字段可更新（模型 ' . $this->name . '）');
        }
        if ($this->hasColumn('update_time')) {
            $row['update_time'] = time();
        }
        return (int)$this->registry->db()->update($this->table, $row, 'id = ?', [(int)$id]);
    }

    /**
     * 删除
     * @param int $id
     * @return int 影响行数
     */
    public function delete($id)
    {
        return (int)$this->registry->db()->delete($this->table, 'id = ?', [(int)$id]);
    }

    /**
     * 按白名单过滤并转换写入数据：未知键一律丢弃。
     * @param array $data
     * @param bool  $forUpdate
     * @return array
     */
    public function filterData(array $data, $forUpdate = false)
    {
        $writable = $this->writableColumns(true, $forUpdate);
        $out = [];
        foreach ($data as $key => $value) {
            $key = (string)$key;
            if (!in_array($key, $writable, true)) {
                continue; // 非白名单键丢弃
            }
            $def = $this->field($key);
            if ($def === null && $key === \qbcms\Core\Db\ModelSchema::CONTENT_CATEGORY_COLUMN) {
                // 栏目归属列为引擎维护列，按整型写入
                $def = ['type' => 'int'];
            }
            $type = $def === null ? 'text' : $def['type'];
            $out[$key] = $this->castValue($type, $value);
            // 入库净化（单点覆盖所有写入方）：editor 走 HTML 白名单，textarea 去标签，防存储型 XSS
            if (in_array($type, ['editor', 'textarea'], true)) {
                $out[$key] = function_exists('sanitize_model_field')
                    ? sanitize_model_field($type, $out[$key])
                    : $out[$key];
            }
        }
        return $out;
    }

    /**
     * 按字段类型转换写入值
     * @param string $type
     * @param mixed  $value
     * @return mixed
     */
    public function castValue($type, $value)
    {
        switch ($type) {
            case 'int':
            case 'bigint':
                return (int)$value;
            case 'bool':
                return $value ? 1 : 0;
            case 'decimal':
                if ($value === null || $value === '') {
                    return null;
                }
                return is_numeric($value) ? (string)$value : (string)(float)$value;
            case 'checkbox':
            case 'json':
                if (is_array($value)) {
                    return json_encode($value, JSON_UNESCAPED_UNICODE);
                }
                if (is_string($value)) {
                    if ($value === '') {
                        return $type === 'json' ? '{}' : '[]';
                    }
                    $decoded = json_decode($value, true);
                    if (is_array($decoded)) {
                        return $value; // 已是合法 JSON 文本
                    }
                    $items = array_values(array_filter(array_map('trim', explode(',', $value)), function ($v) {
                        return $v !== '';
                    }));
                    return json_encode($items, JSON_UNESCAPED_UNICODE);
                }
                return $type === 'json' ? '{}' : '[]';
            default:
                if ($value === null) {
                    return null;
                }
                if (is_bool($value)) {
                    return $value ? '1' : '0';
                }
                if (is_array($value)) {
                    return json_encode($value, JSON_UNESCAPED_UNICODE);
                }
                return (string)$value;
        }
    }

    /**
     * 读取后处理：json / checkbox 解码为数组，整型列转 int，其余原样保留。
     * @param array $row
     * @return array
     */
    public function hydrateRow(array $row)
    {
        foreach ($this->fields() as $fname => $def) {
            if (!array_key_exists($fname, $row)) {
                continue;
            }
            $type = $def['type'];
            if ($type === 'checkbox' || $type === 'json') {
                $v = $row[$fname];
                if (is_string($v) && $v !== '') {
                    $decoded = json_decode($v, true);
                    $row[$fname] = is_array($decoded) ? $decoded : [];
                } elseif (!is_array($v)) {
                    $row[$fname] = [];
                }
            } elseif (in_array($type, ['int', 'bigint', 'bool'], true)) {
                $row[$fname] = (int)$row[$fname];
            }
        }
        if (array_key_exists(\qbcms\Core\Db\ModelSchema::CONTENT_CATEGORY_COLUMN, $row)) {
            $row[\qbcms\Core\Db\ModelSchema::CONTENT_CATEGORY_COLUMN] = (int)$row[\qbcms\Core\Db\ModelSchema::CONTENT_CATEGORY_COLUMN];
        }
        return $row;
    }
}