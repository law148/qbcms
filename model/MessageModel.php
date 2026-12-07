<?php
namespace model;

use qbcms\Core\Model;

/**
 * 站内信模型
 *
 * 会员侧唯一的反馈入口：业务状态变更、系统通知都写这一张表。
 * 所有读取都带 member_id 条件，避免越权。
 */
class MessageModel extends Model
{
    protected $table = 'message';

    /**
     * 推送一条站内信
     *
     * @param int    $memberId
     * @param int    $businessId 关联业务记录 ID，0 表示与具体业务无关
     * @param string $bizType    业务类型（便于按业务过滤/跳转）
     * @param string $title
     * @param string $content
     * @return int 新消息 ID；member_id 非法时返回 0
     */
    public function notify($memberId, $businessId, $bizType, $title, $content, $type = 'business', $senderId = 0, $batchId = '')
    {
        $memberId = (int)$memberId;
        if ($memberId <= 0) {
            return 0;
        }
        $type = in_array($type, ['business', 'system', 'broadcast'], true) ? $type : 'system';
        $id = $this->insert([
            'member_id'   => $memberId,
            'biz_type'    => mb_substr((string)$bizType, 0, 32),
            'business_id' => (int)$businessId,
            'title'       => mb_substr((string)$title, 0, 255),
            'content'     => (string)$content,
            'type'        => $type,
            'sender_id'   => (int)$senderId,
            'batch_id'    => mb_substr((string)$batchId, 0, 32),
            'is_read'     => 0,
            'create_time' => time(),
        ]);
        return (int)$id;
    }

    /**
     * 会员的站内信列表
     */
    public function listForMember($memberId, $onlyUnread = false, $limit = 50, $offset = 0)
    {
        $where = 'member_id = ?';
        $params = [(int)$memberId];
        if ($onlyUnread) {
            $where .= ' AND is_read = 0';
        }
        return $this->findAll('*', $where, $params, 'id DESC', (int)$limit, (int)$offset);
    }

    /**
     * 未读数
     */
    public function unreadCount($memberId)
    {
        return (int)$this->count('member_id = ? AND is_read = 0', [(int)$memberId]);
    }

    /**
     * 标记已读（仅限本人的消息）
     */
    public function markRead($id, $memberId)
    {
        return $this->update(
            ['is_read' => 1],
            'id = ? AND member_id = ?',
            [(int)$id, (int)$memberId]
        );
    }

    /**
     * 全部标记已读
     */
    public function markAllRead($memberId)
    {
        return $this->update(['is_read' => 1], 'member_id = ? AND is_read = 0', [(int)$memberId]);
    }

// ================================================================
    // 后台消息管理（列表 / 筛选 / 批量操作 / 广播）
    // ================================================================

    /**
     * 组装后台筛选条件
     *
     * @param array $f q/type/is_read/member_id/from/to/batch_id
     * @param array $params 出参：绑定参数
     * @return string WHERE 子句（不含 WHERE）
     */
    private function adminWhere(array $f, array &$params)
    {
        $where = '1=1';
        $q = trim((string)(isset($f['q']) ? $f['q'] : ''));
        if ($q !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
            $where .= ' AND (m.title LIKE ? OR m.content LIKE ? OR u.username LIKE ? OR u.display_name LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $type = (string)(isset($f['type']) ? $f['type'] : '');
        if (in_array($type, ['business', 'system', 'broadcast'], true)) {
            $where .= ' AND m.type = ?';
            $params[] = $type;
        }
        $read = (string)(isset($f['is_read']) ? $f['is_read'] : '');
        if ($read === '0' || $read === '1') {
            $where .= ' AND m.is_read = ?';
            $params[] = (int)$read;
        }
        $mid = (int)(isset($f['member_id']) ? $f['member_id'] : 0);
        if ($mid > 0) {
            $where .= ' AND m.member_id = ?';
            $params[] = $mid;
        }
        $from = trim((string)(isset($f['from']) ? $f['from'] : ''));
        if ($from !== '') {
            $ts = strtotime($from . ' 00:00:00');
            if ($ts !== false) {
                $where .= ' AND m.create_time >= ?';
                $params[] = (int)$ts;
            }
        }
        $to = trim((string)(isset($f['to']) ? $f['to'] : ''));
        if ($to !== '') {
            $ts = strtotime($to . ' 23:59:59');
            if ($ts !== false) {
                $where .= ' AND m.create_time <= ?';
                $params[] = (int)$ts;
            }
        }
        $batch = trim((string)(isset($f['batch_id']) ? $f['batch_id'] : ''));
        if ($batch !== '') {
            $where .= ' AND m.batch_id = ?';
            $params[] = $batch;
        }
        return $where;
    }

    /**
     * 后台消息列表（带会员账号与角色）
     */
    public function listForAdmin(array $f, $limit = 30, $offset = 0)
    {
        $params = [];
        $where = $this->adminWhere($f, $params);
        $sql = 'SELECT m.*, u.username, u.display_name, u.role_id'
            . ' FROM ' . $this->getTable() . ' m'
            . ' LEFT JOIN ' . $this->db->table('members') . ' u ON u.id = m.member_id'
            . ' WHERE ' . $where . ' ORDER BY m.id DESC'
            . ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
        try {
            return $this->db->fetchAll($sql, $params);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 后台消息总数
     */
    public function countForAdmin(array $f)
    {
        $params = [];
        $where = $this->adminWhere($f, $params);
        $sql = 'SELECT COUNT(*) AS c FROM ' . $this->getTable() . ' m'
            . ' LEFT JOIN ' . $this->db->table('members') . ' u ON u.id = m.member_id'
            . ' WHERE ' . $where;
        try {
            $row = $this->db->fetch($sql, $params);
            return $row ? (int)$row['c'] : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 汇总：总数 / 未读 / 各类型数量
     */
    public function adminStats()
    {
        $out = ['total' => 0, 'unread' => 0, 'business' => 0, 'system' => 0, 'broadcast' => 0];
        try {
            $row = $this->db->fetch('SELECT COUNT(*) AS total, SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread FROM ' . $this->getTable());
            if ($row) {
                $out['total'] = (int)$row['total'];
                $out['unread'] = (int)$row['unread'];
            }
            foreach ($this->db->fetchAll('SELECT type, COUNT(*) AS c FROM ' . $this->getTable() . ' GROUP BY type') as $r) {
                $t = (string)$r['type'];
                if (isset($out[$t])) {
                    $out[$t] = (int)$r['c'];
                }
            }
        } catch (\Throwable $e) {
            // 表缺失时返回空汇总
        }
        return $out;
    }

    /**
     * 按 ID 批量删除
     */
    public function deleteByIds(array $ids)
    {
        $ids = array_values(array_filter(array_map('intval', $ids), function ($v) { return $v > 0; }));
        if (empty($ids)) {
            return 0;
        }
        $done = 0;
        foreach (array_chunk($ids, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $done += (int)$this->db->exec('DELETE FROM ' . $this->getTable() . ' WHERE id IN (' . $ph . ')', $chunk);
        }
        return $done;
    }

    /**
     * 按 ID 批量标记已读/未读
     */
    public function markReadByIds(array $ids, $read = 1)
    {
        $ids = array_values(array_filter(array_map('intval', $ids), function ($v) { return $v > 0; }));
        if (empty($ids)) {
            return 0;
        }
        $done = 0;
        foreach (array_chunk($ids, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $params = array_merge([(int)$read], $chunk);
            $done += (int)$this->db->exec('UPDATE ' . $this->getTable() . ' SET is_read = ? WHERE id IN (' . $ph . ')', $params);
        }
        return $done;
    }

    /**
     * 广播/单人通知：给一批会员各写一条消息
     *
     * @param array  $memberIds
     * @param string $title
     * @param string $content
     * @param int    $senderId 发送管理员
     * @param string $type     broadcast 或 system
     * @param string $batchId  批次号（广播时统一）
     * @return array ['sent'=>int,'batch_id'=>string]
     */
    public function sendToMembers(array $memberIds, $title, $content, $senderId = 0, $type = 'broadcast', $batchId = '')
    {
        $memberIds = array_values(array_unique(array_filter(array_map('intval', $memberIds), function ($v) { return $v > 0; })));
        if (empty($memberIds)) {
            return ['sent' => 0, 'batch_id' => ''];
        }
        $type = in_array($type, ['broadcast', 'system'], true) ? $type : 'broadcast';
        $batchId = $batchId !== '' ? $batchId : (string)(time() . mt_rand(1000, 9999));
        $sent = 0;
        $now = time();
        foreach ($memberIds as $mid) {
            // 逐条写入：单条失败不影响其余会员，返回值只统计成功条数
            try {
                $this->insert([
                    'member_id'   => (int)$mid,
                    'biz_type'    => $type === 'broadcast' ? 'broadcast' : 'system',
                    'business_id' => 0,
                    'title'       => mb_substr((string)$title, 0, 255),
                    'content'     => (string)$content,
                    'type'        => $type,
                    'sender_id'   => (int)$senderId,
                    'batch_id'    => mb_substr((string)$batchId, 0, 32),
                    'is_read'     => 0,
                    'create_time' => $now,
                ]);
                $sent++;
            } catch (\Throwable $e) {
                // 跳过失败条目
            }
        }
        return ['sent' => $sent, 'batch_id' => (string)$batchId];
    }
}
