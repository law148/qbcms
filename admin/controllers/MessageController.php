<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Db\BusinessSchema;
use model\MessageModel;

/**
 * 站内消息管理
 *
 * 定位：站内信过去只写不查，会员能看到、管理员看不到。这里补一个统一入口：
 *   - 列表：按会员、类型、已读、时间范围、关键词筛选，分页查看；
 *   - 详情：行内展开查看全文；
 *   - 批量：删除、标记已读/未读；
 *   - 广播：按会员等级群发，或给指定会员单独发一条（见 broadcast 动作）。
 *
 * 权限键：message
 */
class MessageController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
        $this->ensureSchema();
    }

    private function ensureSchema()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            BusinessSchema::ensure(new \qbcms\Core\Db\DDL());
        } catch (\Throwable $e) {
            // 建表/补列失败时列表退化为空，不阻断页面
        }
    }

    private function requirePerm()
    {
        if (!$this->hasPermission('message')) {
            redirect(admin_url('Dashboard'));
            return false;
        }
        return true;
    }

    /**
     * 列表
     */
    public function index()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $f = [
            'q'         => trim((string)input('q', '', 'get')),
            'type'      => trim((string)input('type', '', 'get')),
            'is_read'   => trim((string)input('is_read', '', 'get')),
            'member_id' => (int)input('member_id', 0, 'get'),
            'from'      => trim((string)input('from', '', 'get')),
            'to'        => trim((string)input('to', '', 'get')),
            'batch_id'  => trim((string)input('batch_id', '', 'get')),
        ];
        $page = max(1, (int)input('page', 1, 'get'));
        $per  = 30;

        $model = new MessageModel();
        $total = $model->countForAdmin($f);
        $pages = max(1, (int)ceil($total / $per));
        if ($page > $pages) {
            $page = $pages;
        }
        $rows = $model->listForAdmin($f, $per, ($page - 1) * $per);

        $memberMap = [];
        try {
            foreach ($this->db->fetchAll('SELECT id, username, display_name FROM ' . $this->db->table('members')) as $m) {
                $memberMap[(int)$m['id']] = trim((string)$m['display_name']) !== ''
                    ? (string)$m['display_name'] . '（' . (string)$m['username'] . '）'
                    : (string)$m['username'];
            }
        } catch (\Throwable $e) {
            $memberMap = [];
        }

        $roleMap = [];
        try {
            foreach ($this->db->fetchAll('SELECT id, name FROM ' . $this->db->table('member_roles')) as $r) {
                $roleMap[(int)$r['id']] = (string)$r['name'];
            }
        } catch (\Throwable $e) {
            $roleMap = [];
        }

        $this->adminDisplay('message_index', [
            'rows'      => $rows,
            'total'     => $total,
            'pages'     => $pages,
            'page'      => $page,
            'f'         => $f,
            'stats'     => $model->adminStats(),
            'memberMap' => $memberMap,
            'roleMap'   => $roleMap,
            'typeMap'   => ['business' => '业务通知', 'system' => '系统通知', 'broadcast' => '广播'],
            'admin'     => $this->getAdmin(),
        ]);
    }

    /**
     * 批量删除
     */
    public function delete()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (!$this->isPost()) {
            redirect(admin_url('Message'));
            return;
        }
        $ids = $this->postIds();
        if (empty($ids)) {
            redirect(admin_url('Message') . '&error=' . urlencode('请先勾选要删除的消息'));
            return;
        }
        $done  = (new MessageModel())->deleteByIds($ids);
        $batch = trim((string)input('batch_id', '', 'post'));
        if ($batch !== '') {
            redirect(admin_url('Message') . '&deleted=' . (int)$done . '&batch_id=' . urlencode($batch));
            return;
        }
        redirect(admin_url('Message') . '&deleted=' . (int)$done);
    }

    /**
     * 批量标记已读 / 未读
     */
    public function mark()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (!$this->isPost()) {
            redirect(admin_url('Message'));
            return;
        }
        $ids  = $this->postIds();
        $read = (string)input('read', '1', 'post') === '0' ? 0 : 1;
        if (empty($ids)) {
            redirect(admin_url('Message') . '&error=' . urlencode('请先勾选消息'));
            return;
        }
        $done = (new MessageModel())->markReadByIds($ids, $read);
        redirect(admin_url('Message') . '&marked=' . (int)$done . '&read=' . $read);
    }

/**
     * 发送站内消息（GET 表单 / POST 发送）
     *
     * 支持两种目标：按会员等级群发（role_id=0 表示全部会员）、或指定单个会员。
     * 广播写 type=broadcast + 统一 batch_id，单人通知写 type=system。
     */
    public function broadcast()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $roles = [];
        try {
            $roles = $this->db->fetchAll('SELECT id, name FROM ' . $this->db->table('member_roles') . ' ORDER BY id ASC');
        } catch (\Throwable $e) {
            $roles = [];
        }

        if (!$this->isPost()) {
            $this->adminDisplay('message_broadcast', [
                'roles' => $roles,
                'admin' => $this->getAdmin(),
            ]);
            return;
        }

        $target   = (string)input('target', 'role', 'post') === 'member' ? 'member' : 'role';
        $roleId   = (int)input('role_id', 0, 'post');
        $memberId = (int)input('member_id', 0, 'post');
        $title    = trim((string)input('title', '', 'post'));
        $content  = trim((string)input('content', '', 'post'));

        if ($title === '' || $content === '') {
            redirect(admin_url('Message', 'broadcast') . '&error=' . urlencode('标题和内容都不能为空'));
            return;
        }
        if ($target === 'member' && $memberId <= 0) {
            redirect(admin_url('Message', 'broadcast') . '&error=' . urlencode('请填写要接收消息的会员 ID'));
            return;
        }

        $ids = $this->resolveTargetMembers($target, $roleId, $memberId);
        if (empty($ids)) {
            $msg = $target === 'member'
                ? '没有找到该会员（可能不存在或已被禁用）'
                : '所选等级下没有启用状态的会员';
            redirect(admin_url('Message', 'broadcast') . '&error=' . urlencode($msg));
            return;
        }

        $type   = $target === 'member' ? 'system' : 'broadcast';
        $sender = $this->adminId();
        $res    = (new MessageModel())->sendToMembers($ids, $title, $content, $sender, $type);
        try {
            \qbcms\Core\Log::record(
                'message',
                $type === 'system' ? 'notify_one' : 'broadcast',
                0,
                $title,
                [
                    'count'     => (int)$res['sent'],
                    'batch_id'  => (string)$res['batch_id'],
                    'role_id'   => $roleId,
                    'member_id' => $memberId,
                ]
            );
        } catch (\Throwable $e) {
        }

        if ((int)$res['sent'] <= 0) {
            redirect(admin_url('Message', 'broadcast') . '&error=' . urlencode('发送失败：没有写入任何消息'));
            return;
        }
        redirect(admin_url('Message') . '&sent=' . (int)$res['sent'] . '&batch=' . urlencode((string)$res['batch_id']));
    }

    /**
     * 预览接收人数（GET JSON）：发送前先让管理员确认影响范围
     */
    public function broadcastPreview()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $ids = $this->resolveTargetMembers(
            (string)input('target', 'role', 'get') === 'member' ? 'member' : 'role',
            (int)input('role_id', 0, 'get'),
            (int)input('member_id', 0, 'get')
        );
        $this->json(['success' => true, 'count' => count($ids)]);
    }

    /**
     * 按目标解析会员 ID（仅启用状态）
     *
     * @param string $target   role / member
     * @param int    $roleId   0 表示全部会员
     * @param int    $memberId 指定会员
     * @return array
     */
    private function resolveTargetMembers($target, $roleId, $memberId)
    {
        $ids = [];
        try {
            if ($target === 'member') {
                if ($memberId > 0) {
                    $row = $this->db->fetch(
                        'SELECT id FROM ' . $this->db->table('members') . ' WHERE id = ? AND status = 1',
                        [(int)$memberId]
                    );
                    if ($row) {
                        $ids[] = (int)$row['id'];
                    }
                }
                return $ids;
            }
            $sql    = 'SELECT id FROM ' . $this->db->table('members') . ' WHERE status = 1';
            $params = [];
            if ($roleId > 0) {
                $sql .= ' AND role_id = ?';
                $params[] = (int)$roleId;
            }
            foreach ($this->db->fetchAll($sql, $params) as $r) {
                $ids[] = (int)$r['id'];
            }
        } catch (\Throwable $e) {
            $ids = [];
        }
        return $ids;
    }

    /**
     * 当前管理员 ID
     */
    private function adminId()
    {
        $admin = $this->getAdmin();
        return is_array($admin) && isset($admin['id']) ? (int)$admin['id'] : 0;
    }

    /**
     * 取 POST 里的 id / ids[]
     */
    private function postIds()
    {
        $out = [];
        if (isset($_POST['ids']) && is_array($_POST['ids'])) {
            $out = $_POST['ids'];
        } elseif (isset($_POST['id'])) {
            $out = [$_POST['id']];
        }
        return array_values(array_filter(array_map('intval', $out), function ($v) { return $v > 0; }));
    }

    private function isPost()
    {
        return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    }
}