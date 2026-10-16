<?php
namespace model;

use qbcms\Core\Model;

/**
 * 友情链接分组模型
 */
class LinkGroupModel extends Model
{
    protected $table = 'link_groups';

    /**
     * 获取所有分组（按排序）
     */
    public function getAll($statusOnly = false) {
        $where = $statusOnly ? 'status = 1' : '1=1';
        return $this->db->fetchAll("SELECT * FROM {$this->getTable()} WHERE {$where} ORDER BY sort_order ASC, id ASC");
    }

    /**
     * 获取分组列表（简单kv）
     */
    public function getList() {
        return $this->getAll();
    }

    /**
     * 保存分组
     */
    public function save($data, $id = 0) {
        $save = [
            'name' => trim($data['name'] ?? ''),
            'sort_order' => (int)($data['sort_order'] ?? 0),
            'status' => isset($data['status']) ? (int)$data['status'] : 1,
        ];
        if ($id > 0) {
            return $this->updateById($id, $save);
        }
        $save['create_time'] = time();
        return $this->insert($save);
    }
}
