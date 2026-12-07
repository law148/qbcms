<?php
namespace model;

use qbcms\Core\Model;

/**
 * 留言模型
 * 管理站点留言板
 */
class GuestbookModel extends Model
{
    protected $table = 'guestbook';

    /**
     * 前台留言列表（仅显示已审核，过滤私密留言）
     * @param int $page 当前页
     * @param int $pageSize 每页条数
     * @param int $memberId 当前会员ID（0=游客），用于显示其自己的私密留言
     * @return array [list, total, totalPages, page]
     */
    public function getList($page = 1, $pageSize = 10, $memberId = 0, $categoryId = 0) {
        $where = 'g.status = 1';
        $params = [];

        // 私密留言过滤：游客只显示公开的；会员显示公开+自己的私密
        if ($memberId > 0) {
            $where .= ' AND (is_private = 0 OR (is_private = 1 AND member_id = ?))';
            $params[] = $memberId;
        } else {
            $where .= ' AND is_private = 0';
        }

        // 按分类筛选
        if ($categoryId > 0) {
            $where .= ' AND g.category_id = ?';
            $params[] = $categoryId;
        }

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM " . $this->getTable() . " g WHERE {$where}",
            $params
        );

        $offset = ($page - 1) * $pageSize;
        $table = $this->getTable();
        $memTable = $this->db->table('members');
        $catTable = $this->db->table('guestbook_category');
        $sql = "SELECT g.*,
                       m.username AS member_username, m.display_name AS member_display_name, m.avatar AS member_avatar,
                       c.name AS category_name
                FROM {$table} g
                LEFT JOIN {$memTable} m ON g.member_id = m.id
                LEFT JOIN {$catTable} c ON g.category_id = c.id
                WHERE {$where}
                ORDER BY g.id DESC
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

    /**
     * 添加留言
     * @param array $data [name, email, phone, content, ip, is_private]
     * @return int 新插入的 ID
     */
    public function add($data) {
        $data['create_time'] = time();
        // 根据后台设置决定是否需审核
        $audit = site_config('guestbook_audit', '0');
        $data['status'] = ($audit === '1' || $audit === 1) ? 0 : 1;
        return $this->insert($data);
    }

    /**
     * L3 修复：统计某 IP 当日已提交的留言数（防脚本批量刷留言）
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
     * 后台留言列表（支持筛选）
     * @param int $page 当前页
     * @param int $pageSize 每页条数
     * @param int $catId 类别筛选 (0=全部)
     * @param string $replyStatus 回复状态筛选 (all|replied|unreplied)
     * @param int $status 审核状态筛选 (-1=全部, 0=待审核, 1=已通过)
     * @return array [list, total, totalPages, page]
     */
    public function getAdminList($page = 1, $pageSize = 15, $catId = 0, $replyStatus = '', $status = -1) {
        $table = $this->db->table('guestbook');
        $memTable = $this->db->table('members');

        $where = '1=1';
        $params = [];

        if ($catId > 0) {
            $where .= ' AND category_id = :cat_id';
            $params[':cat_id'] = $catId;
        }

        if ($replyStatus === 'replied') {
            $where .= " AND reply IS NOT NULL AND reply != ''";
        } elseif ($replyStatus === 'unreplied') {
            $where .= " AND (reply IS NULL OR reply = '')";
        }

        if ($status >= 0) {
            $where .= ' AND g.status = :g_status';
            $params[':g_status'] = (int)$status;
        }

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} g WHERE {$where}",
            $params
        );

        $offset = ($page - 1) * $pageSize;
        $sql = "SELECT g.*, m.username AS member_username, m.display_name AS member_display_name
                FROM {$table} g
                LEFT JOIN {$memTable} m ON g.member_id = m.id
                WHERE {$where}
                ORDER BY g.id DESC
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

    // ==================== 留言类别管理 ====================

    /**
     * 获取所有留言类别（按排序值升序）
     * @return array
     */
    public function getCategoryList() {
        $table = $this->db->table('guestbook_category');
        return $this->db->fetchAll("SELECT * FROM {$table} ORDER BY sort_order ASC, id ASC");
    }

    /**
     * 获取启用的留言类别列表
     * @return array
     */
    public function getActiveCategories() {
        $table = $this->db->table('guestbook_category');
        return $this->db->fetchAll("SELECT * FROM {$table} WHERE status = 1 ORDER BY sort_order ASC, id ASC");
    }

    /**
     * 读取单个类别（含会员开关）
     * @param int $id
     * @return array|null
     */
    public function findCategory($id) {
        $id = (int)$id;
        if ($id <= 0) {
            return null;
        }
        $table = $this->db->table('guestbook_category');
        $row = $this->db->fetch("SELECT * FROM {$table} WHERE id = ?", [$id]);
        return is_array($row) ? $row : null;
    }

    /**
     * 检测留言分类表字段是否存在（兼容旧版本数据库未升级的场景）
     * @param string $name
     * @return bool
     */
    private function hasCategoryColumn($name) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            return false;
        }
        try {
            $this->db->fetch("SELECT {$name} FROM " . $this->db->table('guestbook_category') . " LIMIT 1", []);
            return true;
        } catch (\PDOException $e) {
            return false;
        }
    }

    /**
     * 添加类别
     * @param array $data
     * @return int
     */
    public function addCategory($data) {
        $insert = [
            'name'        => trim($data['name'] ?? ''),
            'sort_order'  => (int)($data['sort_order'] ?? 0),
            'status'      => isset($data['status']) ? (int)$data['status'] : 1,
        ];
        // 会员开关：旧库缺列时静默跳过，由结构自愈补齐后再生效
        if ($this->hasCategoryColumn('member_only')) {
            $insert['member_only'] = !empty($data['member_only']) ? 1 : 0;
        }
        return $this->db->insert('guestbook_category', $insert);
    }

    /**
     * 更新类别
     * @param int $id
     * @param array $data
     * @return bool
     */
    public function updateCategory($id, $data) {
        $update = [
            'name'        => trim($data['name'] ?? ''),
            'sort_order'  => (int)($data['sort_order'] ?? 0),
            'status'      => isset($data['status']) ? (int)$data['status'] : 1,
        ];
        // 会员开关：旧库缺列时静默跳过，由结构自愈补齐后再生效
        if ($this->hasCategoryColumn('member_only')) {
            $update['member_only'] = !empty($data['member_only']) ? 1 : 0;
        }
        return $this->db->update('guestbook_category', $update, 'id = ?', [(int)$id]);
    }

    /**
     * 删除类别（关联留言设为 category_id=0）
     * @param int $id
     * @return bool
     */
    public function deleteCategory($id) {
        $id = (int)$id;
        $catTable = $this->db->table('guestbook_category');
        $gbTable  = $this->db->table('guestbook');

        // 将关联留言归为未分类
        $this->db->query("UPDATE {$gbTable} SET category_id = 0 WHERE category_id = :cid", [':cid' => $id]);
        // 删除类别
        return $this->db->query("DELETE FROM {$catTable} WHERE id = :id", [':id' => $id]);
    }

    /**
     * 留言板页面级设置键名
     */
    private static $settingKeys = [
        'guestbook_seo_title',
        'guestbook_seo_keywords',
        'guestbook_seo_description',
        'guestbook_image',
        'guestbook_template',
    ];

    /**
     * 获取留言板页面级设置
     * @return array [key => value]
     */
    public function getSettings() {
        $result = [];
        foreach (self::$settingKeys as $key) {
            $result[$key] = site_config($key, '');
        }
        return $result;
    }

    /**
     * 保存留言板页面级设置
     * @param array $data [key => value]
     */
    public function saveSettings($data) {
        foreach (self::$settingKeys as $key) {
            // 未出现在入参里的键保持原值：留言板 SEO/封面图已改由「栏目」维护，
            // 设置页只提交模板时，不应把已有值写成空串。
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $value = $data[$key] ?? '';
            $existing = $this->db->fetch(
                "SELECT name FROM " . $this->db->table('settings') . " WHERE name = ?",
                [$key]
            );
            if ($existing) {
                $this->db->update('settings', ['value' => $value], 'name = ?', [$key]);
            } else {
                $this->db->insert('settings', ['name' => $key, 'value' => $value]);
            }
        }
        // 清除 site_config() 静态缓存
        clear_site_config();
    }
}
