<?php
namespace model;

use qbcms\Core\Model;

/**
 * 文章收藏模型
 * 处理文章收藏/取消收藏、收藏记录查询、收藏列表
 * 仅会员可用，受 RBAC 权限控制
 *
 * 多态互动：article_id 承载目标 ID，target_type 区分目标类型（article/model/topic/guestbook），
 * target_key 记录目标模型标识（仅 target_type=model 时有值）。三者共同构成一条互动的身份，
 * 缺 target_key 会导致不同自定义模型的同号记录被视作同一目标（唯一索引亦须同步扩列）。
 */
class ArticleFavoriteModel extends Model
{
    protected $table = 'article_favorites';

    /**
     * 多态互动：目标类型归一化表达式（空串视同 article，兼容未回填的旧行）
     * @param string $alias 表别名（空串表示当前表）
     * @return string
     */
    public static function targetExpr($alias = '') {
        $col = $alias !== '' ? $alias . '.target_type' : 'target_type';
        return "COALESCE(NULLIF({$col}, ''), 'article')";
    }

    /**
     * 归一化目标类型（空串回落 article）
     */
    protected static function normalizeTarget($targetType) {
        $targetType = trim((string)$targetType);
        return $targetType !== '' ? $targetType : 'article';
    }

    /**
     * 归一化目标模型标识
     *
     * 仅自定义模型目标有值；非法值（含空串）一律按空串处理，空串同时代表
     * 「非模型目标」与「引入本列之前的历史行（无法解析）」，两者都按不匹配处理。
     *
     * @param mixed $targetKey 模型标识
     * @return string
     */
    protected static function normalizeTargetKey($targetKey) {
        $targetKey = strtolower(trim((string)$targetKey));
        if ($targetKey === '' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $targetKey)) {
            return '';
        }
        return $targetKey;
    }

    /**
     * 目标模型标识列表达式（与 targetExpr 配套，比较符与占位符由调用方拼接）
     * @param string $alias 表别名
     * @return string
     */
    protected static function targetKeyExpr($alias = '') {
        return $alias !== '' ? $alias . '.target_key' : 'target_key';
    }

    /**
     * 获取目标的被收藏数
     */
    public function getFavoriteCount($articleId, $targetType = 'article', $targetKey = '') {
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        return (int)$this->count(
            'article_id = ? AND ' . self::targetExpr() . ' = ? AND ' . self::targetKeyExpr() . ' = ?',
            [(int)$articleId, $targetType, $targetKey]
        );
    }

    /**
     * 批量获取多个目标的收藏数
     * @param array $articleIds 目标ID数组
     * @return array [article_id => favoriteCount, ...]
     */
    public function getFavoriteCountsByArticleIds(array $articleIds, $targetType = 'article', $targetKey = '') {
        if (empty($articleIds)) {
            return [];
        }
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        $placeholders = implode(',', array_fill(0, count($articleIds), '?'));
        $sql = "SELECT article_id, COUNT(*) as cnt FROM {$this->getTable()} WHERE article_id IN ({$placeholders}) AND " . self::targetExpr() . " = ? AND " . self::targetKeyExpr() . " = ? GROUP BY article_id";
        $params = array_merge(array_values($articleIds), [$targetType, $targetKey]);
        $rows = $this->db->fetchAll($sql, $params);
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
    public function getMemberFavorite($articleId, $memberId, $targetType = 'article', $targetKey = '') {
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        return $this->find(
            'article_id = ? AND member_id = ? AND ' . self::targetExpr() . ' = ? AND ' . self::targetKeyExpr() . ' = ?',
            [(int)$articleId, (int)$memberId, $targetType, $targetKey]
        );
    }

    /**
     * 检查会员是否已收藏某目标
     */
    public function isFavorited($articleId, $memberId, $targetType = 'article', $targetKey = '') {
        return (bool)$this->getMemberFavorite((int)$articleId, (int)$memberId, $targetType, $targetKey);
    }

    /**
     * 收藏目标
     * @return array [success, favorited, message]
     */
    public function favorite($articleId, $memberId, $targetType = 'article', $targetKey = '') {
        $articleId = (int)$articleId;
        $memberId = (int)$memberId;
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);

        if ($this->isFavorited($articleId, $memberId, $targetType, $targetKey)) {
            return ['success' => false, 'favorited' => true, 'message' => '您已经收藏过这篇文章了'];
        }

        $this->insert([
            'article_id' => $articleId,
            'target_type' => $targetType,
            'target_key' => $targetKey,
            'member_id' => $memberId,
            'create_time' => time(),
        ]);
        return ['success' => true, 'favorited' => true, 'message' => '收藏成功'];
    }

    /**
     * 取消收藏
     * @return array [success, favorited, message]
     */
    public function unfavorite($articleId, $memberId, $targetType = 'article', $targetKey = '') {
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        $record = $this->getMemberFavorite((int)$articleId, (int)$memberId, $targetType, $targetKey);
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
    public function toggleFavorite($articleId, $memberId, $targetType = 'article', $targetKey = '') {
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        if ($this->isFavorited((int)$articleId, (int)$memberId, $targetType, $targetKey)) {
            $result = $this->unfavorite($articleId, $memberId, $targetType, $targetKey);
        } else {
            $result = $this->favorite($articleId, $memberId, $targetType, $targetKey);
        }
        $result['count'] = $this->getFavoriteCount((int)$articleId, $targetType, $targetKey);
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

        // 多态互动：不再硬过滤文章、不再 JOIN articles。
        // 收藏记录可能指向自定义模型目标（article_id 会与文章 ID 撞号），
        // 标题 / 链接 / 图片统一交由 InteractionTarget 按 (target_type, target_key) 解析；
        // 无法归属的历史行与已删除目标由解析端降级为占位文案。
        $sql = "SELECT f.* FROM {$this->getTable()} f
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
