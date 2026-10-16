<?php
namespace model;

use qbcms\Core\Model;

/**
 * 文章-标签关联模型
 * 管理文章与标签的多对多关系
 */
class ArticleTagModel extends Model
{
    protected $table = 'article_tags';

    /**
     * 为文章设置标签（先清除旧关联，再建立新关联）
     * @param int   $articleId
     * @param array $tagNames  标签名称数组
     * @return array 实际关联的标签 ID 列表
     */
    public function setTagsForArticle($articleId, $tagNames) {
        $articleId = (int)$articleId;
        if ($articleId <= 0) return [];

        // 1. 清除旧关联
        $this->delete('article_id = ?', [$articleId]);

        // 2. 去重并过滤空标签
        $tagNames = array_unique(array_filter(array_map('trim', $tagNames)));
        if (empty($tagNames)) {
            return [];
        }

        // 3. 获取或创建标签，建立新关联
        $tagModel = new TagModel();
        $tagIds   = [];

        foreach ($tagNames as $name) {
            $tag = $tagModel->findOrCreateByName($name);
            if (!$tag) continue;
            $tagIds[] = (int)$tag['id'];
        }

        // 4. 批量插入关联（去重避免 SQL 冲突）
        $tagIds = array_unique($tagIds);
        foreach ($tagIds as $tid) {
            try {
                $this->insert([
                    'article_id' => $articleId,
                    'tag_id'     => $tid,
                ]);
            } catch (\Exception $e) {
                // 忽略重复关联
            }
        }

        // 5. 更新所有涉及标签的计数
        foreach ($tagIds as $tid) {
            $tagModel->updateCount($tid);
        }

        return $tagIds;
    }

    /**
     * 获取文章的所有标签
     * @return array ['list' => [], 'ids' => [], 'names' => []]
     */
    public function getTagsByArticle($articleId) {
        $articleId = (int)$articleId;
        if ($articleId <= 0) return ['list' => [], 'ids' => [], 'names' => []];

        $tagTable   = $this->db->table('tags');
        $assocTable = $this->getTable();

        $sql = "SELECT t.* FROM {$tagTable} t
                INNER JOIN {$assocTable} at ON t.id = at.tag_id
                WHERE at.article_id = ?
                ORDER BY t.count DESC, t.id ASC";

        $list = $this->db->fetchAll($sql, [$articleId]);
        $ids   = array_column($list, 'id');
        $names = array_column($list, 'name');

        return ['list' => $list, 'ids' => $ids, 'names' => $names];
    }

    /**
     * 获取文章的标签名称列表（逗号分隔用）
     */
    public function getTagNamesByArticle($articleId) {
        $result = $this->getTagsByArticle($articleId);
        return $result['names'];
    }

    /**
     * 删除文章的所有标签关联
     */
    public function deleteByArticle($articleId) {
        return $this->delete('article_id = ?', [(int)$articleId]);
    }

    /**
     * 获取与当前文章共享标签最多的相关文章
     * @param int   $articleId  排除自身
     * @param int   $limit      返回条数
     * @return array
     */
    public function getRelatedArticles($articleId, $limit = 6) {
        $articleId = (int)$articleId;
        if ($articleId <= 0) return [];

        $articleTable = $this->db->table('articles');
        $assocTable   = $this->getTable();
        $catTable     = $this->db->table('categories');

        // 获取当前文章的标签 ID
        $tagIds = $this->db->fetchAll(
            "SELECT tag_id FROM {$assocTable} WHERE article_id = ?",
            [$articleId]
        );
        if (empty($tagIds)) return [];

        $tagIdList = array_column($tagIds, 'tag_id');
        $placeholders = implode(',', array_fill(0, count($tagIdList), '?'));

        $sql = "SELECT a.*, c.name as category_name, COUNT(DISTINCT at.tag_id) AS shared_count
                FROM {$articleTable} a
                INNER JOIN {$assocTable} at ON a.id = at.article_id
                LEFT JOIN {$catTable} c ON a.category_id = c.id
                WHERE a.id != ?
                  AND a.status = 1
                  AND at.tag_id IN ({$placeholders})
                GROUP BY a.id
                HAVING shared_count > 0
                ORDER BY shared_count DESC, a.id DESC
                LIMIT {$limit}";

        $params = array_merge([$articleId], $tagIdList);
        return $this->db->fetchAll($sql, $params);
    }
}
