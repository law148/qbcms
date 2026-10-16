<?php
namespace model;

use qbcms\Core\Model;

/**
 * 标签模型
 * 管理标签的增删改查、计数更新与合并
 */
class TagModel extends Model
{
    protected $table = 'tags';

    /**
     * 获取所有标签（按使用数量降序）
     */
    public function getAll($order = 'count DESC, id DESC', $limit = 0) {
        return $this->findAll('*', '1=1', [], $order, $limit);
    }

    /**
     * 后台 tags 列表（分页）
     * @return array ['list' => [], 'total' => int, 'totalPages' => int, 'page' => int, 'pageSize' => int]
     */
    public function getAdminList($page = 1, $pageSize = 20) {
        $table = $this->getTable();
        $total = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM {$table}");
        $offset = ($page - 1) * $pageSize;
        $list = $this->db->fetchAll(
            "SELECT * FROM {$table} ORDER BY count DESC, id DESC LIMIT {$offset}, {$pageSize}"
        );
        $totalPages = max(1, (int)ceil($total / $pageSize));
        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }

    /**
     * 搜索标签（用于自动补全）
     */
    public function search($keyword, $limit = 20) {
        $table = $this->getTable();
        $sql = "SELECT id, name, count FROM {$table} WHERE name LIKE ? ORDER BY count DESC LIMIT {$limit}";
        return $this->db->fetchAll($sql, [$keyword . '%']);
    }

    /**
     * 按名称查找标签（不存在则自动创建）
     * @param string $name   标签名
     * @param string $template  模板名，传 null 时自动使用全局模板
     * @return array|false [id, name, count]
     */
    public function findOrCreateByName($name, $template = null) {
        $name = trim($name);
        if (empty($name)) return false;
        $tag = $this->find('name = ?', [$name], '*');
        if ($tag) return $tag;
        if ($template === null) {
            $template = $this->getGlobalTemplate();
        }
        $id = $this->insert([
            'name'        => $name,
            'count'       => 0,
            'template'    => $template,
            'create_time' => time(),
            'update_time' => time(),
        ]);
        return $this->findById($id);
    }

    /**
     * 获取全局标签列表页模板（取第一个非空 template 值）
     * @return string
     */
    public function getGlobalTemplate() {
        $row = $this->find("template != ''", [], 'template');
        return $row ? ($row['template'] ?? '') : '';
    }

    /**
     * 设置全局标签列表页模板（更新所有标签的 template 字段）
     * @param string $template  模板文件名（不含 .html），空字符串表示使用默认
     * @return bool
     */
    public function setGlobalTemplate($template) {
        $table = $this->getTable();
        $sql = "UPDATE {$table} SET template = ?, update_time = ?";
        return $this->db->query($sql, [$template, time()]);
    }

    /**
     * 根据名称查找标签
     */
    public function findByName($name) {
        return $this->find('name = ?', [trim($name)], '*');
    }

    /**
     * 更新标签使用数量
     */
    public function updateCount($tagId) {
        $assocTable = $this->db->table('article_tags');
        $count = $this->db->fetchColumn("SELECT COUNT(*) FROM {$assocTable} WHERE tag_id = ?", [$tagId]);
        return $this->updateById($tagId, ['count' => (int)$count]);
    }

    /**
     * 编辑标签（支持模板设置）
     */
    public function edit($id, $data) {
        $fields = ['name', 'template', 'count'];
        $update = [];
        foreach ($fields as $f) {
            if (isset($data[$f])) {
                $update[$f] = $data[$f];
            }
        }
        if (isset($update['count'])) {
            $update['count'] = (int)$update['count'];
        }
        $update['update_time'] = time();
        return $this->updateById($id, $update);
    }

    /**
     * 重命名标签
     */
    public function rename($id, $newName) {
        $newName = trim($newName);
        if (empty($newName)) return false;
        // 检查名称是否冲突
        $existing = $this->find('name = ? AND id != ?', [$newName, $id], 'id');
        if ($existing) return false;
        return $this->updateById($id, ['name' => $newName]);
    }

    /**
     * 合并标签（将 sourceId 的关联全部移到 targetId，然后删除 source）
     * @return array|false ['deleted_id' => int, 'merged_count' => int] or false
     */
    public function merge($sourceId, $targetId) {
        $sourceId = (int)$sourceId;
        $targetId = (int)$targetId;
        if ($sourceId <= 0 || $targetId <= 0 || $sourceId === $targetId) {
            return false;
        }

        $source = $this->findById($sourceId);
        $target = $this->findById($targetId);
        if (!$source || !$target) return false;

        $assocTable = $this->db->table('article_tags');

        // 1. 找出 source 关联的文章 ID
        $articleIds = $this->db->fetchAll("SELECT article_id FROM {$assocTable} WHERE tag_id = ?", [$sourceId]);
        $mergedCount = count($articleIds);

        if ($mergedCount === 0) {
            // 没有关联，直接删除源标签
            $this->deleteById($sourceId);
            return ['deleted_id' => $sourceId, 'merged_count' => 0];
        }

        // 2. 将 source 的关联转移到 target（跳过已存在的关联）
        foreach ($articleIds as $row) {
            $exists = $this->db->fetchColumn(
                "SELECT 1 FROM {$assocTable} WHERE article_id = ? AND tag_id = ?",
                [$row['article_id'], $targetId]
            );
            if (!$exists) {
                $this->db->query("INSERT INTO {$assocTable} (article_id, tag_id) VALUES (?, ?)", [
                    $row['article_id'], $targetId
                ]);
            }
        }

        // 3. 删除 source 的关联
        $this->db->query("DELETE FROM {$assocTable} WHERE tag_id = ?", [$sourceId]);

        // 4. 更新两个标签的计数
        $this->updateCount($targetId);
        $this->deleteById($sourceId);

        return ['deleted_id' => $sourceId, 'merged_count' => $mergedCount];
    }

    /**
     * 获取标签关联的文章数量（用于列表展示）
     */
    public function getArticleCount($tagId) {
        $assocTable = $this->db->table('article_tags');
        return (int)$this->db->fetchColumn("SELECT COUNT(*) FROM {$assocTable} WHERE tag_id = ?", [$tagId]);
    }

    /**
     * 获取标签下的文章列表（分页）
     * @return array ['list' => [], 'total' => int, 'totalPages' => int]
     */
    public function getArticles($tagId, $page = 1, $pageSize = 15) {
        $articleTable = $this->db->table('articles');
        $assocTable   = $this->db->table('article_tags');
        $catTable     = $this->db->table('categories');

        $where = "a.status = 1 AND at.tag_id = ?";
        $params = [$tagId];

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$articleTable} a
             INNER JOIN {$assocTable} at ON a.id = at.article_id
             WHERE {$where}",
            $params
        );

        $offset = ($page - 1) * $pageSize;
        $sql = "SELECT a.*, c.name as category_name
                FROM {$articleTable} a
                INNER JOIN {$assocTable} at ON a.id = at.article_id
                LEFT JOIN {$catTable} c ON a.category_id = c.id
                WHERE {$where}
                ORDER BY a.id DESC
                LIMIT {$offset}, {$pageSize}";
        $list = $this->db->fetchAll($sql, $params);
        $totalPages = max(1, (int)ceil($total / $pageSize));

        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }
}
