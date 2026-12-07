<?php
namespace model;

use qbcms\Core\Model;

/**
 * 评论模型
 * 管理文章评论
 */
class CommentModel extends Model
{
    protected $table = 'comments';

    /**
     * 多态互动：目标类型归一化表达式（空串视同 article，兼容未回填的旧行）
     * @param string $alias 表别名
     * @return string
     */
    public static function targetExpr($alias = 'c') {
        return "COALESCE(NULLIF({$alias}.target_type, ''), 'article')";
    }

    /**
     * 获取目标的已审核评论（article_id 列在多态改造后承载通用目标 ID）
     * @param int $articleId 目标 ID
     * @param int $limit  条数
     * @param string $targetType 目标类型（article/model/topic/guestbook）
     * @return array
     */
    public function getByArticle($articleId, $limit = 50, $targetType = 'article') {
        $articleId = (int)$articleId;
        $targetType = $targetType !== '' ? (string)$targetType : 'article';
        $table = $this->getTable();
        $memTable = $this->db->table('members');
        $expr = self::targetExpr('c');
        $sql = "SELECT c.*, m.username AS member_username, m.display_name AS member_display_name, m.avatar AS member_avatar
                FROM {$table} c
                LEFT JOIN {$memTable} m ON c.member_id = m.id
                WHERE c.article_id = ? AND c.status = 1 AND {$expr} = ?
                ORDER BY c.id DESC
                LIMIT {$limit}";
        return $this->db->fetchAll($sql, [$articleId, $targetType]);
    }

    /**
     * 渲染评论列表 HTML（供前台模板与 ApiController 共用）
     * @param array $comments 评论行（来自 getByArticle）
     * @return string
     */
    public static function renderListHtml($comments) {
        if (empty($comments)) {
            return '<p class="no-comments">暂无评论，快来发表第一条评论吧！</p>';
        }
        $html = '<ul class="comment-list">';
        foreach ($comments as $cm) {
            $time = format_time($cm['create_time'], 'Y-m-d H:i');
            // 会员昵称和头像
            $authorName = !empty($cm['member_display_name']) ? $cm['member_display_name'] : $cm['author'];
            $html .= '<li class="comment-item">';
            if (!empty($cm['member_avatar'])) {
                $html .= '<div class="comment-avatar"><img src="' . e($cm['member_avatar']) . '" alt="' . e($authorName) . '" style="width:100%;height:100%;object-fit:cover;border-radius:50%;"></div>';
            } else {
                $html .= '<div class="comment-avatar">' . e(mb_substr($authorName, 0, 1)) . '</div>';
            }
            $html .= '<div class="comment-body">';
            $html .= '<div class="comment-meta">';
            $html .= '<span class="comment-author">' . e($authorName) . '</span>';
            $html .= '<span class="comment-time">' . e($time) . '</span>';
            $html .= '</div>';
            $html .= '<div class="comment-content">' . e(strip_template_tags($cm['content'])) . '</div>';
            // 管理员回复（与留言板回复呈现保持一致；无回复时不渲染）
            if (!empty($cm['reply'])) {
                $replyAdmin = !empty($cm['reply_admin']) ? $cm['reply_admin'] : '管理员';
                $replyTime = !empty($cm['reply_time']) ? format_time($cm['reply_time'], 'Y-m-d H:i') : '';
                $replyEdited = !empty($cm['reply_time']) && !empty($cm['reply_update_time'])
                    && (int)$cm['reply_update_time'] > (int)$cm['reply_time'];
                $html .= '<div class="comment-reply">';
                $html .= '<div class="comment-reply-header">';
                $html .= '<span class="comment-reply-author">' . e($replyAdmin) . ' 回复</span>';
                if ($replyTime !== '') {
                    $html .= '<span class="comment-reply-time">' . e($replyTime);
                    if ($replyEdited) {
                        $html .= '（最后修改 ' . e(format_time($cm['reply_update_time'], 'Y-m-d H:i')) . '）';
                    }
                    $html .= '</span>';
                }
                $html .= '</div>';
                $html .= '<div class="comment-reply-content">' . e(strip_template_tags($cm['reply'])) . '</div>';
                $html .= '</div>';
            }
            $html .= '</div>';
            $html .= '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    /**
     * 添加评论
     * @param array $data [article_id, author, email, content, ip]
     * @return int 新插入的 ID
     */
    public function addComment($data) {
        $data['create_time'] = time();
        // 多态互动：写入目标类型（缺省 article，保持零回归）
        if (empty($data['target_type'])) {
            $data['target_type'] = 'article';
        }
        // 目标模型标识：仅在目标类型为 model 时有值，缺省与历史行一律为空串（不可解析）
        if (!isset($data['target_key'])) {
            $data['target_key'] = '';
        }
        // 根据后台设置决定是否需审核
        $audit = site_config('comment_audit', '0');
        $data['status'] = ($audit === '1' || $audit === 1) ? 0 : 1;
        return $this->insert($data);
    }

    /**
     * L3 修复：统计某 IP 当日已提交的评论数（防脚本批量刷评论）
     * @param string $ip 客户端 IP
     * @return int
     */
    public function todayCountByIp($ip) {
        $table = $this->getTable();
        $dayStart = strtotime(date('Y-m-d 00:00:00'));
        return (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} WHERE ip = ? AND create_time >= ?",
            [$ip, $dayStart]
        );
    }

    /**
     * 后台评论列表（含文章标题）
     * @param int $page 当前页
     * @param int $pageSize 每页条数
     * @param int $status 状态筛选：-1=全部, 0=待审核, 1=已通过
     * @return array [list, total, totalPages, page]
     */
    public function getAdminList($page = 1, $pageSize = 15, $status = -1) {
        $table = $this->db->table('comments');
        $memTable = $this->db->table('members');

        $where = '1=1';
        $params = [];

        if ($status >= 0) {
            $where .= ' AND c.status = ?';
            $params[] = (int)$status;
        }

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} c WHERE {$where}",
            $params
        );

        $offset = ($page - 1) * $pageSize;
        // 不再联表取文章标题：评论目标既可能是文章、也可能是自定义模型内容
        // （article_id 承载通用目标 ID，target_type / target_key 区分归属），
        // 标题与所属模型统一由 InteractionTarget 解析，避免模型评论被当成「文章已删除」。
        $sql = "SELECT c.*, m.username AS member_username, m.display_name AS member_display_name
                FROM {$table} c
                LEFT JOIN {$memTable} m ON c.member_id = m.id
                WHERE {$where}
                ORDER BY c.id DESC
                LIMIT {$offset}, {$pageSize}";

        $list = $this->db->fetchAll($sql, $params);
        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;

        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }
}
