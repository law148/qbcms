<?php
namespace model;

use qbcms\Core\Model;

/**
 * 友情链接模型
 */
class LinkModel extends Model
{
    protected $table = 'links';

    /**
     * 获取链接列表（带分组名）
     * @param int $page 页码
     * @param int $pageSize 每页数量
     * @param int $groupId 分组筛选，0=全部
     * @param int $status 状态筛选，-1=全部，0=待审核，1=已通过
     * @param string $keyword 关键词搜索
     * @return array [list, total, totalPages]
     */
    public function getList($page = 1, $pageSize = 20, $groupId = 0, $status = -1, $keyword = '') {
        $where = '1=1';
        $params = [];

        if ($groupId > 0) {
            $where .= ' AND l.group_id = ?';
            $params[] = $groupId;
        }
        if ($status >= 0) {
            $where .= ' AND l.status = ?';
            $params[] = $status;
        }
        if (!empty($keyword)) {
            $where .= " AND (l.name LIKE ? OR l.url LIKE ?)";
            $params[] = "%{$keyword}%";
            $params[] = "%{$keyword}%";
        }

        $table = $this->getTable();
        $groupTable = $this->db->table('link_groups');

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} l WHERE {$where}",
            $params
        );

        $offset = ($page - 1) * $pageSize;
        $sql = "SELECT l.*, g.name as group_name
                FROM {$table} l
                LEFT JOIN {$groupTable} g ON l.group_id = g.id
                WHERE {$where}
                ORDER BY l.sort_order ASC, l.id ASC
                LIMIT {$offset}, {$pageSize}";

        $list = $this->db->fetchAll($sql, $params);
        $totalPages = $pageSize > 0 ? ceil($total / $pageSize) : 1;

        return [
            'list' => $list,
            'total' => $total,
            'totalPages' => $totalPages,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * 获取前台展示的链接（仅已通过审核）
     * @param int $groupId 分组ID，0=全部
     * @return array
     */
    public function getPublicLinks($groupId = 0) {
        $where = 'status = 1';
        $params = [];
        if ($groupId > 0) {
            $where .= ' AND group_id = ?';
            $params[] = $groupId;
        }
        $table = $this->getTable();
        return $this->db->fetchAll(
            "SELECT * FROM {$table} WHERE {$where} ORDER BY sort_order ASC, id ASC",
            $params
        );
    }

    /**
     * 检查同一IP 24小时内是否已提交
     */
    public function checkIpSubmit($ip) {
        $dayStart = strtotime(date('Y-m-d 00:00:00'));
        $table = $this->getTable();
        $count = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} WHERE ip = ? AND create_time >= ?",
            [$ip, $dayStart]
        );
        return $count > 0;
    }

    /**
     * 保存链接
     */
    public function save($data, $id = 0) {
        $save = [
            'group_id'    => (int)($data['group_id'] ?? 0),
            'name'        => trim($data['name'] ?? ''),
            'url'         => trim($data['url'] ?? ''),
            'logo'        => trim($data['logo'] ?? ''),
            'description' => trim($data['description'] ?? ''),
            'email'       => trim($data['email'] ?? ''),
            'type'        => isset($data['type']) ? (int)$data['type'] : 0,
            'sort_order'  => (int)($data['sort_order'] ?? 0),
        ];
        if (isset($data['status'])) {
            $save['status'] = (int)$data['status'];
        }
        if ($id > 0) {
            return $this->updateById($id, $save);
        }
        $save['ip'] = $data['ip'] ?? '';
        $save['create_time'] = time();
        return $this->insert($save);
    }

    /**
     * 批量更新状态
     * @param array $ids ID数组
     * @param int $status 目标状态
     */
    public function batchUpdateStatus(array $ids, $status) {
        if (empty($ids)) return 0;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->query(
            "UPDATE {$this->getTable()} SET status = ? WHERE id IN ({$placeholders})",
            array_merge([(int)$status], $ids)
        );
        return $stmt->rowCount();
    }

    /**
     * 批量删除
     */
    public function batchDelete(array $ids) {
        if (empty($ids)) return 0;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->query(
            "DELETE FROM {$this->getTable()} WHERE id IN ({$placeholders})",
            $ids
        );
        return $stmt->rowCount();
    }

    /**
     * 拖拽排序保存
     * @param array $orders [id => sort_order, ...]
     */
    public function saveSortOrders(array $orders) {
        if (empty($orders)) return;
        $table = $this->getTable();
        foreach ($orders as $id => $sort) {
            $this->db->query(
                "UPDATE {$table} SET sort_order = ? WHERE id = ?",
                [(int)$sort, (int)$id]
            );
        }
    }

    /**
     * 将某分组下的链接移到另一分组
     */
    public function moveToGroup($oldGroupId, $newGroupId) {
        $stmt = $this->db->query(
            "UPDATE {$this->getTable()} SET group_id = ? WHERE group_id = ?",
            [(int)$newGroupId, (int)$oldGroupId]
        );
        return $stmt->rowCount();
    }
}
