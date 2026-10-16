<?php
namespace model;

use qbcms\Core\Model;

/**
 * 回收站模型
 * 保存被删除的记录，支持恢复和彻底删除
 */
class RecycleModel extends Model
{
    protected $table = 'recycle_bin';

    /**
     * 类型 → 原始表名映射
     */
    private static $tableMap = [
        'article'   => 'articles',
        'comment'   => 'comments',
        'guestbook' => 'guestbook',
    ];

    /**
     * 类型 → 显示名称
     */
    public static $typeLabels = [
        'article'   => '文章',
        'comment'   => '评论',
        'guestbook' => '留言',
    ];

    /**
     * 将记录存入回收站
     * @param string $type       记录类型（article/comment/guestbook）
     * @param array  $record     完整记录数据
     * @param int    $adminId    操作管理员 ID
     * @param string $adminName  操作管理员名称
     */
    public function recycle($type, $record, $adminId, $adminName) {
        // 根据类型提取标题
        switch ($type) {
            case 'article':
                $title = $record['title'] ?? ('文章 #' . ($record['id'] ?? 0));
                break;
            case 'comment':
                $content = $record['content'] ?? '';
                $title = mb_substr($content, 0, 50);
                if (empty(trim($title))) $title = '评论 #' . ($record['id'] ?? 0);
                break;
            case 'guestbook':
                $name = $record['author'] ?? ($record['name'] ?? '');
                $content = $record['content'] ?? '';
                $title = trim($name . ' - ' . mb_substr($content, 0, 30));
                if (empty($title)) $title = '留言 #' . ($record['id'] ?? 0);
                break;
            default:
                $title = $record['title'] ?? ($record['name'] ?? ('#' . ($record['id'] ?? 0)));
        }

        $this->insert([
            'type'        => $type,
            'original_id' => (int)($record['id'] ?? 0),
            'title'       => $title,
            'data'        => json_encode($record, JSON_UNESCAPED_UNICODE),
            'admin_id'    => (int)$adminId,
            'admin_name'  => $adminName,
            'delete_time' => time(),
        ]);
    }

    /**
     * 回收站列表（分页 + 类型筛选）
     */
    public function getList($page = 1, $pageSize = 15, $typeFilter = '') {
        $where = '1=1';
        $params = [];
        if (!empty($typeFilter) && isset(self::$tableMap[$typeFilter])) {
            $where = 'type = ?';
            $params = [$typeFilter];
        }

        $total = $this->count($where, $params);
        $offset = ($page - 1) * $pageSize;
        $list = $this->findAll('*', $where, $params, 'delete_time DESC', $pageSize, $offset);

        return [
            'list'       => $list,
            'total'      => $total,
            'page'       => $page,
            'pageSize'   => $pageSize,
            'totalPages' => $total > 0 ? (int)ceil($total / $pageSize) : 1,
        ];
    }

    /**
     * 恢复记录到原表
     * @param int $id 回收站记录 ID
     * @return array ['success' => bool, 'message' => string, 'new_id' => int|null]
     */
    public function restore($id) {
        $record = $this->findById($id);
        if (!$record) {
            return ['success' => false, 'message' => '回收站记录不存在'];
        }

        $data = json_decode($record['data'], true);
        if (!is_array($data)) {
            return ['success' => false, 'message' => '记录数据损坏，无法恢复'];
        }

        $type = $record['type'];
        if (!isset(self::$tableMap[$type])) {
            return ['success' => false, 'message' => '未知记录类型'];
        }

        $tableName = self::$tableMap[$type];
        $originalId = (int)$record['original_id'];

        // 尝试用原 ID 恢复
        $newId = null;
        try {
            $newId = $this->db->insert($tableName, $data);
        } catch (\Exception $e) {
            // 原 ID 已被占用，去掉 id 字段重新插入
            unset($data['id']);
            try {
                $newId = $this->db->insert($tableName, $data);
            } catch (\Exception $e2) {
                return ['success' => false, 'message' => '恢复失败：' . $e2->getMessage()];
            }
        }

        // 从回收站删除
        $this->deleteById($id);

        return ['success' => true, 'message' => '已恢复', 'new_id' => $newId];
    }

    /**
     * 彻底删除（仅从回收站清除，原表数据已不存在）
     */
    public function destroy($id) {
        return $this->deleteById($id);
    }

    /**
     * 清空回收站
     */
    public function clearAll() {
        return $this->delete('1=1');
    }

    /**
     * 获取类型标签
     */
    public static function getTypeLabel($type) {
        return self::$typeLabels[$type] ?? $type;
    }

    /**
     * 获取所有类型列表
     */
    public static function getTypes() {
        return array_keys(self::$tableMap);
    }
}
