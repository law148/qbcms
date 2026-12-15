<?php
namespace model;

use qbcms\Core\Model;

/**
 * 文章模型
 */
class ArticleModel extends Model
{
    protected $table = 'articles';

    /**
* 获取文章列表（带栏目名）
     * @param int $page 当前页
     * @param int $pageSize 每页条数
     * @param int $cid 栏目筛选
     * @param string $keyword 标题关键词（SQL 层模糊匹配，避免分页后过滤漏掉非首页数据）
     * @param int $topicId 专题筛选（0 = 全部专题）
     * @return array [list, total, totalPages]
     */
    public function getListWithCategory($page = 1, $pageSize = 15, $cid = 0, $keyword = '', $topicId = 0) {
        $where = '1=1';
        $params = [];

        if ($cid > 0) {
            $catModel = new CategoryModel();
            $childIds = $catModel->getChildIds($cid);
            $ids = array_merge([$cid], $childIds);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $where .= " AND a.category_id IN ({$placeholders})";
            $params = $ids;
        }

if ($keyword !== '' && $keyword !== null) {
            $where .= " AND a.title LIKE ?";
            $params[] = '%' . $keyword . '%';
        }

        // 专题筛选：专题管理页「专题文章」入口按专题查看/管理文章
        if ((int)$topicId > 0) {
            $where .= " AND a.topic_id = ?";
            $params[] = (int)$topicId;
        }

        $table = $this->db->table('articles');
        $catTable = $this->db->table('categories');
        $topicTable = $this->db->table('topics');

        $sql = "SELECT a.*, c.name as category_name, t.title as topic_title
                FROM {$table} a 
                LEFT JOIN {$catTable} c ON a.category_id = c.id 
                LEFT JOIN {$topicTable} t ON a.topic_id = t.id
                WHERE {$where} 
                ORDER BY a.is_top DESC, a.sort_order ASC, a.id DESC";

        $total = $this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} a WHERE {$where}",
            $params
        );

        $offset = ($page - 1) * $pageSize;
        $sql .= " LIMIT {$offset}, {$pageSize}";

        $list = $this->db->fetchAll($sql, $params);
        $totalPages = ceil($total / $pageSize);

        return [
            'list' => $list,
            'total' => $total,
            'totalPages' => $totalPages,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * 获取会员投稿列表（带栏目名和会员名）
     * @param int $page 当前页
     * @param int $pageSize 每页条数
     * @param int $status 状态筛选：-1=全部, 0=待审核, 1=已发布
     * @return array
     */
    public function getContributions($page = 1, $pageSize = 15, $status = -1) {
        $table = $this->db->table('articles');
        $catTable = $this->db->table('categories');
        $memTable = $this->db->table('members');

        $where = 'a.member_id > 0';
        $params = [];

        if ($status >= 0) {
            $where .= ' AND a.status = ?';
            $params[] = (int)$status;
        }

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} a WHERE {$where}",
            $params
        );

        $offset = ($page - 1) * $pageSize;
        $sql = "SELECT a.*, c.name AS category_name, m.username AS member_username, m.display_name AS member_display_name
                FROM {$table} a
                LEFT JOIN {$catTable} c ON a.category_id = c.id
                LEFT JOIN {$memTable} m ON a.member_id = m.id
                WHERE {$where}
                ORDER BY a.is_top DESC, a.sort_order ASC, a.id DESC
                LIMIT {$offset}, {$pageSize}";

        $list = $this->db->fetchAll($sql, $params);
        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;

        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }

/**
     * 增加浏览量
     */
    public function incrementHits($id) {
        $this->db->query(
            "UPDATE " . $this->db->table('articles') . " SET hits = hits + 1 WHERE id = ?",
            [$id]
        );
    }

    /**
     * 批量获取浏览量（只读，不递增）
     * @param array $ids 文章 ID 列表
     * @return array [['id'=>int,'hits'=>int], ...]
     */
    public function getHitsBatch($ids) {
        $ids = array_values(array_filter(array_map('intval', (array)$ids)));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->fetchAll(
            "SELECT id, hits FROM " . $this->db->table('articles') . " WHERE id IN ({$placeholders})",
            $ids
        );
        $result = [];
        foreach ($rows as $row) {
            $result[] = ['id' => (int)$row['id'], 'hits' => (int)$row['hits']];
        }
        return $result;
    }

    /**
     * 获取上一篇文章
     */
    public function getPrev($id, $cid = 0) {
        $where = 'id < ? AND status = 1';
        $params = [$id];
        if ($cid > 0) {
            $where .= ' AND category_id = ?';
            $params[] = $cid;
        }
        return $this->find($where, $params, 'id, title');
    }

    /**
     * 获取下一篇文章
     */
    public function getNext($id, $cid = 0) {
        $where = 'id > ? AND status = 1';
        $params = [$id];
        if ($cid > 0) {
            $where .= ' AND category_id = ?';
            $params[] = $cid;
        }
        return $this->find($where, $params, 'id, title');
    }
}
