<?php
namespace model;

use qbcms\Core\Model;

/**
 * 文章点赞模型
 * 处理文章点赞/取消点赞、点赞记录查询、点赞数统计
 * 游客：按 IP 每天限点赞 1 次
 * 会员：可点赞/取消点赞，不受时间限制
 */
class ArticleLikeModel extends Model
{
    protected $table = 'article_likes';

    /**
     * 获取文章的总点赞数（仅统计 status=1 的有效点赞）
     */
    public function getLikeCount($articleId) {
        return (int)$this->count('article_id = ? AND status = 1', [(int)$articleId]);
    }

    /**
     * 获取会员对某文章的点赞记录
     * @return array|null
     */
    public function getMemberLike($articleId, $memberId) {
        return $this->find('article_id = ? AND member_id = ? AND is_member = 1', [(int)$articleId, (int)$memberId]);
    }

    /**
     * 获取游客（按 IP）对某文章今日是否已点赞
     * @return array|null
     */
    public function getGuestLikeToday($articleId, $ip) {
        $todayStart = strtotime(date('Y-m-d 00:00:00'));
        return $this->find(
            'article_id = ? AND ip = ? AND is_member = 0 AND create_time >= ?',
            [(int)$articleId, $ip, $todayStart]
        );
    }

    /**
     * 点赞
     * 会员：新增或恢复已取消的点赞（status=1）
     * 游客：当日首次点赞新增记录，否则返回已点赞
     * @return array [success, liked, message]
     */
    public function like($articleId, $memberId, $ip, $isMember) {
        $articleId = (int)$articleId;
        $memberId = (int)$memberId;
        $now = time();

        if ($isMember) {
            // 会员：查找现有记录
            $record = $this->getMemberLike($articleId, $memberId);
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
            $todayLike = $this->getGuestLikeToday($articleId, $ip);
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
    public function unlike($articleId, $memberId) {
        $record = $this->getMemberLike((int)$articleId, (int)$memberId);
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
    public function toggleLike($articleId, $memberId, $ip) {
        $record = $this->getMemberLike((int)$articleId, (int)$memberId);
        if ($record && $record['status'] == 1) {
            $result = $this->unlike($articleId, $memberId);
            $result['count'] = $this->getLikeCount($articleId);
            return $result;
        }
        $result = $this->like($articleId, $memberId, $ip, true);
        $result['count'] = $this->getLikeCount($articleId);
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

        $articlesTable = $this->db->table('articles');
        $sql = "SELECT l.*, a.title as article_title, a.id as article_id
                FROM {$this->getTable()} l
                LEFT JOIN {$articlesTable} a ON l.article_id = a.id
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
    public function getLikeCountsByArticleIds(array $articleIds) {
        if (empty($articleIds)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($articleIds), '?'));
        $sql = "SELECT article_id, COUNT(*) as cnt FROM {$this->getTable()} WHERE article_id IN ({$placeholders}) AND status = 1 GROUP BY article_id";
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
     * 检查当前点赞状态（用于前端显示）
     * @return bool true=已点赞
     */
    public function isLiked($articleId, $memberId = 0, $ip = '') {
        $articleId = (int)$articleId;
        if ($memberId > 0) {
            $record = $this->getMemberLike($articleId, (int)$memberId);
            return $record && $record['status'] == 1;
        }
        if (!empty($ip)) {
            $todayStart = strtotime(date('Y-m-d 00:00:00'));
            $record = $this->find(
                'article_id = ? AND ip = ? AND is_member = 0 AND status = 1 AND create_time >= ?',
                [$articleId, $ip, $todayStart]
            );
            return (bool)$record;
        }
        return false;
    }
}
