<?php
namespace model;

use qbcms\Core\Model;

/**
 * 文章收藏模型
 * 处理文章收藏/取消收藏、收藏记录查询、收藏列表
 * 仅会员可用，受 RBAC 权限控制
 */
class ArticleFavoriteModel extends Model
{
    protected $table = 'article_favorites';

    /**
     * 获取文章的被收藏数
     */
    public function getFavoriteCount($articleId) {
        return (int)$this->count('article_id = ?', [(int)$articleId]);
    }

    /**
     * 批量获取多篇文章的收藏数
     * @param array $articleIds 文章ID数组
     * @return array [article_id => favoriteCount, ...]
     */
    public function getFavoriteCountsByArticleIds(array $articleIds) {
        if (empty($articleIds)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($articleIds), '?'));
        $sql = "SELECT article_id, COUNT(*) as cnt FROM {$this->getTable()} WHERE article_id IN ({$placeholders}) GROUP BY article_id";
        $rows = $this->db->fetchAll($sql, $articleIds);
        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['article_id']] = (int)$row['cnt'];
        }
        // 缺失的补 0
        foreach ($articleIds as $id) {
            if (!isset($result[$id])) {
                $result[$id] = 0;
            }
        }
        return $result;
    }

    /**
     * 获取会员对某文章的收藏记录
     * @return array|null
     */
    public function getMemberFavorite($articleId, $memberId) {
        return $this->find('article_id = ? AND member_id = ?', [(int)$articleId, (int)$memberId]);
    }

    /**
     * 检查会员是否已收藏某文章
     */
    public function isFavorited($articleId, $memberId) {
        return (bool)$this->getMemberFavorite((int)$articleId, (int)$memberId);
    }

    /**
     * 收藏文章
     * @return array [success, favorited, message]
     */
    public function favorite($articleId, $memberId) {
        $articleId = (int)$articleId;
        $memberId = (int)$memberId;

        if ($this->isFavorited($articleId, $memberId)) {
            return ['success' => false, 'favorited' => true, 'message' => '您已经收藏过这篇文章了'];
        }

        $this->insert([
            'article_id' => $articleId,
            'member_id' => $memberId,
            'create_time' => time(),
        ]);
        return ['success' => true, 'favorited' => true, 'message' => '收藏成功'];
    }

    /**
     * 取消收藏
     * @return array [success, favorited, message]
     */
    public function unfavorite($articleId, $memberId) {
        $record = $this->getMemberFavorite((int)$articleId, (int)$memberId);
        if (!$record) {
            return ['success' => false, 'favorited' => false, 'message' => '您尚未收藏这篇文章'];
        }
        $this->deleteById($record['id']);
        return ['success' => true, 'favorited' => false, 'message' => '已取消收藏'];
    }

    /**
     * 切换收藏状态
     * @return array [success, favorited, message, count]
     */
    public function toggleFavorite($articleId, $memberId) {
        if ($this->isFavorited((int)$articleId, (int)$memberId)) {
            $result = $this->unfavorite($articleId, $memberId);
        } else {
            $result = $this->favorite($articleId, $memberId);
        }
        $result['count'] = $this->getFavoriteCount((int)$articleId);
        return $result;
    }

    /**
     * 获取会员的收藏列表（分页）
     * @return array [list, total, page, totalPages]
     */
    public function getMemberFavorites($memberId, $page = 1, $pageSize = 15) {
        $page = max(1, (int)$page);
        $pageSize = max(1, (int)$pageSize);
        $offset = ($page - 1) * $pageSize;

        $articlesTable = $this->db->table('articles');
        $sql = "SELECT f.*, a.title as article_title, a.thumb as article_thumb, a.create_time as article_time
                FROM {$this->getTable()} f
                LEFT JOIN {$articlesTable} a ON f.article_id = a.id
                WHERE f.member_id = ?
                ORDER BY f.create_time DESC
                LIMIT {$pageSize} OFFSET {$offset}";
        $list = $this->db->fetchAll($sql, [(int)$memberId]);

        $total = (int)$this->count('member_id = ?', [(int)$memberId]);
        $totalPages = (int)ceil($total / $pageSize);

        return [
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'totalPages' => $totalPages,
        ];
    }
}
