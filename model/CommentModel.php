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
     * 获取文章的已审核评论
     * @param int $articleId 文章 ID
     * @param int $limit  条数
     * @return array
     */
    public function getByArticle($articleId, $limit = 50) {
        $articleId = (int)$articleId;
        $table = $this->getTable();
        $memTable = $this->db->table('members');
        $sql = "SELECT c.*, m.username AS member_username, m.display_name AS member_display_name, m.avatar AS member_avatar
                FROM {$table} c
                LEFT JOIN {$memTable} m ON c.member_id = m.id
                WHERE c.article_id = ? AND c.status = 1
                ORDER BY c.id DESC
                LIMIT {$limit}";
        return $this->db->fetchAll($sql, [$articleId]);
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
        $artTable = $this->db->table('articles');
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
        $sql = "SELECT c.*, a.title AS article_title, m.username AS member_username, m.display_name AS member_display_name
                FROM {$table} c
                LEFT JOIN {$artTable} a ON c.article_id = a.id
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
