<?php
namespace qbcms\Core;

use qbcms\Core\Database;

/**
 * 模型基类
 * 封装常用的数据库 CRUD 操作
 * 
 * 使用方式（子类）：
 *   class ArticleModel extends Model {
 *       protected $table = 'articles';
 *   }
 *   $articles = (new ArticleModel())->findAll('*', 'id DESC', 10);
 */
class Model
{
    protected $table = '';
    protected $db;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    /**
     * 获取完整表名（含前缀）
     */
    protected function getTable() {
        return $this->db->table($this->table);
    }

    /**
     * 校验 SQL 字段/排序标识符安全（防注入）
     * 只允许字母、数字、下划线、逗号、空格、*、点号
     * @param string $value 待校验值
     * @param string $context 上下文说明（用于报错）
     * @return bool
     * @throws \Exception
     */
    private function validateSqlIdentifier($value, $context = '') {
        if (empty($value)) {
            return true;
        }
        if (!preg_match('/^[a-zA-Z0-9_*\s\.,]+$/', $value)) {
            throw new \Exception('非法 SQL ' . $context . '，包含危险字符：' . substr($value, 0, 50));
        }
        return true;
    }

    /**
     * 查询多行
     * @param string $fields 查询字段，默认 *
     * @param string $where 条件（不含 WHERE 关键字），如 "status = ?"
     * @param array $params 条件参数
     * @param string $order 排序，如 "id DESC"
     * @param int $limit 限制条数，0 表示不限制
     * @param int $offset 偏移量
     * @return array
     */
    public function findAll($fields = '*', $where = '1=1', $params = [], $order = '', $limit = 0, $offset = 0) {
        $this->validateSqlIdentifier($fields, '字段列表');
        $this->validateSqlIdentifier($order, '排序');
        $sql = "SELECT {$fields} FROM " . $this->getTable() . " WHERE {$where}";
        if (!empty($order)) {
            $sql .= " ORDER BY {$order}";
        }
        if ($limit > 0) {
            $sql .= " LIMIT {$offset}, {$limit}";
        }
        return $this->db->fetchAll($sql, $params);
    }

    /**
     * 查询单行
     */
    public function find($where, $params = [], $fields = '*') {
        $this->validateSqlIdentifier($fields, '字段列表');
        $sql = "SELECT {$fields} FROM " . $this->getTable() . " WHERE {$where} LIMIT 1";
        return $this->db->fetch($sql, $params);
    }

    /**
     * 按 ID 查询
     */
    public function findById($id, $fields = '*') {
        return $this->find('id = ?', [$id], $fields);
    }

    /**
     * 插入
     */
    public function insert($data) {
        return $this->db->insert($this->table, $data);
    }

    /**
     * 更新
     */
    public function update($data, $where, $params = []) {
        return $this->db->update($this->table, $data, $where, $params);
    }

    /**
     * 按 ID 更新
     */
    public function updateById($id, $data) {
        return $this->db->update($this->table, $data, 'id = ?', [$id]);
    }

    /**
     * 删除
     */
    public function delete($where, $params = []) {
        return $this->db->delete($this->table, $where, $params);
    }

    /**
     * 按 ID 删除
     */
    public function deleteById($id) {
        return $this->db->delete($this->table, 'id = ?', [$id]);
    }

    /**
     * 统计
     */
    public function count($where = '1=1', $params = []) {
        return $this->db->count($this->table, $where, $params);
    }
}
