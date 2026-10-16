<?php
namespace model;

use qbcms\Core\Model;

/**
 * 专题模型
 */
class TopicModel extends Model
{
    protected $table = 'topics';

    /**
     * 检查别名是否已存在（排除指定 ID，用于编辑时）
     */
    public function aliasExists($alias, $excludeId = 0) {
        if (empty($alias)) return false;
        $db = $this->db;
        if ($excludeId > 0) {
            $count = $db->fetchColumn(
                "SELECT COUNT(*) FROM " . $db->table('topics') . " WHERE alias = ? AND id != ?",
                [$alias, (int)$excludeId]
            );
        } else {
            $count = $db->fetchColumn(
                "SELECT COUNT(*) FROM " . $db->table('topics') . " WHERE alias = ?",
                [$alias]
            );
        }
        return $count > 0;
    }

    /**
     * 获取所有专题列表
     */
    public function getAll($status = null) {
        if ($status !== null) {
            return $this->findAll('*', 'status = ?', [$status], 'sort ASC, id DESC');
        }
        return $this->findAll('*', '1=1', [], 'sort ASC, id DESC');
    }

    /**
     * 获取启用的专题列表
     */
    public function getActiveList() {
        return $this->findAll('*', 'status = 1', [], 'sort ASC, id DESC');
    }

    /**
     * 按 ID 获取专题详情
     */
    public function findById($id, $fields = '*') {
        return parent::findById($id, $fields);
    }

    /**
     * 新增专题
     */
    public function add($data) {
        $fields = ['title', 'alias', 'keywords', 'description', 'image', 'template', 'sort', 'status'];
        $insert = [];
        foreach ($fields as $f) {
            $insert[$f] = $data[$f] ?? '';
        }
        if (isset($data['sort'])) {
            $insert['sort'] = (int)$data['sort'];
        }
        if (isset($data['status'])) {
            $insert['status'] = (int)$data['status'];
        }
        $insert['create_time'] = time();
        $insert['update_time'] = time();
        return $this->insert($insert);
    }

    /**
     * 编辑专题
     */
    public function edit($id, $data) {
        $fields = ['title', 'alias', 'keywords', 'description', 'image', 'template', 'sort', 'status'];
        $update = [];
        foreach ($fields as $f) {
            if (isset($data[$f])) {
                $update[$f] = $data[$f];
            }
        }
        if (isset($update['sort'])) {
            $update['sort'] = (int)$update['sort'];
        }
        if (isset($update['status'])) {
            $update['status'] = (int)$update['status'];
        }
        $update['update_time'] = time();
        return $this->updateById($id, $update);
    }

    /**
     * 删除专题（先检查是否有文章）
     */
    public function deleteWithCheck($id) {
        $db = $this->db;
        $artTable = $db->table('articles');
        $count = $db->fetchColumn("SELECT COUNT(*) FROM {$artTable} WHERE topic_id = ?", [(int)$id]);
        if ($count > 0) {
            return '该专题下还有文章，请先移动或删除文章';
        }
        $this->deleteById($id);
        return true;
    }
}
