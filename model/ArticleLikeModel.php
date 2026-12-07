<?php
namespace model;

use qbcms\Core\Model;

/**
 * 文章点赞模型
 * 处理文章点赞/取消点赞、点赞记录查询、点赞数统计
 * 游客：按 IP 每天限点赞 1 次
 * 会员：可点赞/取消点赞，不受时间限制
 *
 * 多态互动：article_id 承载目标 ID，target_type 区分目标类型（article/model/topic/guestbook），
 * target_key 记录目标模型标识（仅 target_type=model 时有值）。三者共同构成一条互动的身份，
 * 缺 target_key 会导致不同自定义模型的同号记录被视作同一目标。
 */
class ArticleLikeModel extends Model
{
    protected $table = 'article_likes';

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
     * 获取目标的总点赞数（仅统计 status=1 的有效点赞）
     * @param int $articleId 目标 ID
     * @param string $targetType 目标类型（article/model/topic/guestbook）
     * @param string $targetKey 目标模型标识（仅 model 类型需要）
     */
    public function getLikeCount($articleId, $targetType = 'article', $targetKey = '') {
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        return (int)$this->count(
            'article_id = ? AND status = 1 AND ' . self::targetExpr() . ' = ? AND ' . self::targetKeyExpr() . ' = ?',
            [(int)$articleId, $targetType, $targetKey]
        );
    }

    /**
     * 获取会员对某目标的点赞记录
     * @return array|null
     */
    public function getMemberLike($articleId, $memberId, $targetType = 'article', $targetKey = '') {
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        return $this->find(
            'article_id = ? AND member_id = ? AND is_member = 1 AND ' . self::targetExpr() . ' = ? AND ' . self::targetKeyExpr() . ' = ?',
            [(int)$articleId, (int)$memberId, $targetType, $targetKey]
        );
    }

    /**
     * 获取游客（按 IP）对某目标今日是否已点赞
     * @return array|null
     */
    public function getGuestLikeToday($articleId, $ip, $targetType = 'article', $targetKey = '') {
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        $todayStart = strtotime(date('Y-m-d 00:00:00'));
        return $this->find(
            'article_id = ? AND ip = ? AND is_member = 0 AND create_time >= ? AND ' . self::targetExpr() . ' = ? AND ' . self::targetKeyExpr() . ' = ?',
            [(int)$articleId, $ip, $todayStart, $targetType, $targetKey]
        );
    }

    /**
     * 点赞
     * 会员：新增或恢复已取消的点赞（status=1）
     * 游客：当日首次点赞新增记录，否则返回已点赞
     * @return array [success, liked, message]
     */
    public function like($articleId, $memberId, $ip, $isMember, $targetType = 'article', $targetKey = '') {
        $articleId = (int)$articleId;
        $memberId = (int)$memberId;
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        $now = time();

        if ($isMember) {
            // 会员：查找现有记录
            $record = $this->getMemberLike($articleId, $memberId, $targetType, $targetKey);
            if ($record) {
                if ($record['status'] == 1) {
                    return ['success' => false, 'liked' => true, 'message' => '您已经点过赞了'];
                }
                // 恢复为点赞状态
                $this->updateById($record['id'], [
                    'status' => 1,
                    'update_time' => $now,
                    'ip' => $ip,
                ]);
                return ['success' => true, 'liked' => true, 'message' => '点赞成功'];
            }
            // 新建点赞
            $this->insert([
                'article_id' => $articleId,
                'target_type' => $targetType,
                'target_key' => $targetKey,
                'member_id' => $memberId,
                'is_member' => 1,
                'ip' => $ip,
                'status' => 1,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            return ['success' => true, 'liked' => true, 'message' => '点赞成功'];
        } else {
            // 游客：当天只能点赞一次
            $todayLike = $this->getGuestLikeToday($articleId, $ip, $targetType, $targetKey);
            if ($todayLike) {
                if ($todayLike['status'] == 1) {
                    return ['success' => false, 'liked' => true, 'message' => '今天已经点过赞了'];
                }
                // 游客恢复点赞也受当天限制（但如果当天已取消再恢复，应该允许）
                $this->updateById($todayLike['id'], [
                    'status' => 1,
                    'update_time' => $now,
                ]);
                return ['success' => true, 'liked' => true, 'message' => '点赞成功'];
            }
            $this->insert([
                'article_id' => $articleId,
                'target_type' => $targetType,
                'target_key' => $targetKey,
                'member_id' => 0,
                'is_member' => 0,
                'ip' => $ip,
                'status' => 1,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            return ['success' => true, 'liked' => true, 'message' => '点赞成功'];
        }
    }

    /**
     * 取消点赞（仅会员可用）
     * @return array [success, liked, message]
     */
    public function unlike($articleId, $memberId, $targetType = 'article', $targetKey = '') {
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        $record = $this->getMemberLike((int)$articleId, (int)$memberId, $targetType, $targetKey);
        if (!$record || $record['status'] == 0) {
            return ['success' => false, 'liked' => false, 'message' => '您尚未点赞'];
        }
        $this->updateById($record['id'], [
            'status' => 0,
            'update_time' => time(),
        ]);
        return ['success' => true, 'liked' => false, 'message' => '已取消点赞'];
    }

    /**
     * 切换点赞状态（会员用）
     * @return array [success, liked, message, count]
     */
    public function toggleLike($articleId, $memberId, $ip, $targetType = 'article', $targetKey = '') {
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        $record = $this->getMemberLike((int)$articleId, (int)$memberId, $targetType, $targetKey);
        if ($record && $record['status'] == 1) {
            $result = $this->unlike($articleId, $memberId, $targetType, $targetKey);
            $result['count'] = $this->getLikeCount($articleId, $targetType, $targetKey);
            return $result;
        }
        $result = $this->like($articleId, $memberId, $ip, true, $targetType, $targetKey);
        $result['count'] = $this->getLikeCount($articleId, $targetType, $targetKey);
        return $result;
    }

    /**
     * 获取会员的点赞列表（分页）
     * @return array [list, total, page, totalPages]
     */
    public function getMemberLikes($memberId, $page = 1, $pageSize = 15) {
        $page = max(1, (int)$page);
        $pageSize = max(1, (int)$pageSize);
        $offset = ($page - 1) * $pageSize;

        // 多态互动：不再硬过滤文章、不再 JOIN articles（模型点赞的 article_id 会与文章 ID 撞号）。
        // 目标标题 / 链接 / 图片统一交由 InteractionTarget 按 (target_type, target_key) 解析。
        $sql = "SELECT l.* FROM {$this->getTable()} l
                WHERE l.member_id = ? AND l.is_member = 1 AND l.status = 1
                ORDER BY l.create_time DESC
                LIMIT {$pageSize} OFFSET {$offset}";
        $list = $this->db->fetchAll($sql, [(int)$memberId]);

        $total = (int)$this->count('member_id = ? AND is_member = 1 AND status = 1', [(int)$memberId]);
        $totalPages = (int)ceil($total / $pageSize);

        return [
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'totalPages' => $totalPages,
        ];
    }

    /**
     * 批量获取多篇文章的点赞数
     * @param array $articleIds 文章ID数组
     * @return array [article_id => likeCount, ...]
     */
    public function getLikeCountsByArticleIds(array $articleIds, $targetType = 'article', $targetKey = '') {
        if (empty($articleIds)) {
            return [];
        }
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        $placeholders = implode(',', array_fill(0, count($articleIds), '?'));
        $sql = "SELECT article_id, COUNT(*) as cnt FROM {$this->getTable()} WHERE article_id IN ({$placeholders}) AND status = 1 AND " . self::targetExpr() . " = ? AND " . self::targetKeyExpr() . " = ? GROUP BY article_id";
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
     * 检查当前点赞状态（用于前端显示）
     * @return bool true=已点赞
     */
    public function isLiked($articleId, $memberId = 0, $ip = '', $targetType = 'article', $targetKey = '') {
        $articleId = (int)$articleId;
        $targetType = self::normalizeTarget($targetType);
        $targetKey  = self::normalizeTargetKey($targetKey);
        if ($memberId > 0) {
            $record = $this->getMemberLike($articleId, (int)$memberId, $targetType, $targetKey);
            return $record && $record['status'] == 1;
        }
        if (!empty($ip)) {
            $todayStart = strtotime(date('Y-m-d 00:00:00'));
            $record = $this->find(
                'article_id = ? AND ip = ? AND is_member = 0 AND status = 1 AND create_time >= ? AND ' . self::targetExpr() . ' = ? AND ' . self::targetKeyExpr() . ' = ?',
                [$articleId, $ip, $todayStart, $targetType, $targetKey]
            );
            return (bool)$record;
        }
        return false;
    }
}
