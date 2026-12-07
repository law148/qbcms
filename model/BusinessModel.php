<?php
namespace model;

use qbcms\Core\Model;
use qbcms\Core\Db\BusinessSchema;

/**
 * 通用业务记录模型
 *
 * 所有「会员提交了一件事」都落在这一张表：业务类型由 biz_type 区分，
 * 字段内容以 JSON 快照存于 payload；流转由本模型的状态机统一校验。
 */
class BusinessModel extends Model
{
    protected $table = 'business';

    /**
     * 允许的状态流转
     * 0 待处理 → 1 处理中 / 2 已完成 / 3 已拒绝 / 4 已取消
     * 1 处理中 → 2 已完成 / 3 已拒绝 / 4 已取消
     * 3 已拒绝 → 1 处理中（可重新受理）
     * 4 已取消 → 0 待处理（会员撤回后修改并重新提交，重新进入待审队列）
     * 2 已完成 为终态
     */
    const TRANSITIONS = [
        0 => [1, 2, 3, 4],
        1 => [2, 3, 4],
        2 => [],
        3 => [1],
        4 => [0],
        // 5 待支付：付款成功 → 0 待处理（进入受理队列并占名额）；放弃/超时 → 4 已取消
        5 => [0, 4],
    ];

    /** 会员可自行取消的状态 */
    const MEMBER_CANCELABLE = [0, 1];

    /** 会员可修改并重新提交的状态（撤回后即「已取消」） */
    const MEMBER_RESUBMITABLE = [4];

    /**
     * 状态是否可流转
     */
    public static function canTransition($from, $to)
    {
        $from = (int)$from;
        $to   = (int)$to;
        if (!in_array($to, BusinessSchema::statuses(), true)) {
            return false;
        }
        if (!isset(self::TRANSITIONS[$from])) {
            return false;
        }
        return in_array($to, self::TRANSITIONS[$from], true);
    }

    public static function statusLabel($status)
    {
        $labels = BusinessSchema::statusLabels();
        $status = (int)$status;
        return isset($labels[$status]) ? $labels[$status] : '未知';
    }

    /**
     * 受理编号（会员回执用，也供后台展示与导出）
     *
     * 由「受理日期 + 自增 ID」构成，稳定可读、无需新增列：
     *   YW20261109-000016
     * 同一记录在列表、详情、回执、导出中保持一致。
     *
     * @param array $row business 记录（需含 id；create_time 缺失时按当天）
     * @return string 记录无效时返回空串
     */
    public static function receiptNo(array $row)
    {
        $id = isset($row['id']) ? (int)$row['id'] : 0;
        if ($id <= 0) {
            return '';
        }
        $ts = isset($row['create_time']) ? (int)$row['create_time'] : 0;
        $date = $ts > 0 ? date('Ymd', $ts) : date('Ymd');
        return 'YW' . $date . '-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * 创建一条业务记录
     *
     * @param array $data biz_type/title/member_id 必填；model/target_id/form_id/payload 可选
     * @return int 新记录 ID；参数不合法时返回 0
     */
    public function create(array $data)
    {
        $bizType = isset($data['biz_type']) ? trim((string)$data['biz_type']) : '';
        if ($bizType === '' || !preg_match('/^[a-z0-9_]{1,32}$/', $bizType)) {
            return 0;
        }

        $payload = isset($data['payload']) ? $data['payload'] : [];
        if (is_array($payload)) {
            $payload = json_encode($payload, JSON_UNESCAPED_UNICODE);
        }
        if (!is_string($payload)) {
            $payload = '';
        }

        $now = time();
        $row = [
            'biz_type'    => $bizType,
            'model'       => isset($data['model']) ? (string)$data['model'] : '',
            'target_id'   => isset($data['target_id']) ? (int)$data['target_id'] : 0,
            'form_id'     => isset($data['form_id']) ? (int)$data['form_id'] : 0,
            'member_id'   => isset($data['member_id']) ? (int)$data['member_id'] : 0,
            'title'       => isset($data['title']) ? mb_substr((string)$data['title'], 0, 255) : '',
            'payload'     => $payload,
            'status'      => BusinessSchema::STATUS_PENDING,
            'admin_note'  => '',
            'handler_id'  => 0,
            'create_time' => $now,
            'update_time' => $now,
        ];

        $id = $this->insert($row);
        return (int)$id;
    }

    /**
     * 按 ID 取记录
     */
    public function getById($id)
    {
        return $this->findById((int)$id);
    }

    /**
     * 级联删除一条业务记录及其未结算的从属记录
     *
     * 用于「刚受理、尚未成立」的回撤场景（名额复核失败、收费下单失败）：
     * 交易记录在收费之前创建，只删业务表会留下 business_id 指向空记录的孤儿交易；
     * 待支付订单同理。窗口内一并清理，已收款交易与已支付订单保留（有资金流水，不能删）。
     *
     * @param int $id
     * @return bool
     * @throws \Throwable 事务内任一步失败时回滚并抛出
     */
    public function deleteCascade($id)
    {
        $id = (int)$id;
        if ($id <= 0) {
            return false;
        }
        $pdo = $this->db->getPdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            // 未收款的交易随业务撤回；已收款/已退款的交易保留
            $this->db->delete(
                BusinessSchema::TABLE_BUSINESS_TRADE,
                'business_id = ? AND pay_status = ?',
                [$id, BusinessSchema::PAY_PENDING]
            );
            // 待支付订单随业务撤回；已支付/已退款订单保留
            $this->db->delete(
                BusinessSchema::TABLE_PAYMENT_ORDER,
                'business_id = ? AND status = ?',
                [$id, BusinessSchema::PAYMENT_PENDING]
            );
            $this->db->delete($this->table, 'id = ?', [$id]);
            if ($ownTransaction) {
                $pdo->commit();
            }
            return true;
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * 取属于指定会员的记录（越权防护：始终带 member_id 条件）
     */    /**
     * 取属于指定会员的记录（越权防护：始终带 member_id 条件）
     */
    public function findForMember($id, $memberId)
    {
        return $this->find('id = ? AND member_id = ?', [(int)$id, (int)$memberId]);
    }

    /**
     * 会员的业务列表（可指定业务类型）
     */
    public function listForMember($memberId, $bizType = '', $limit = 50, $offset = 0)
    {
        $where = 'member_id = ?';
        $params = [(int)$memberId];
        if ($bizType !== '') {
            $where .= ' AND biz_type = ?';
            $params[] = $bizType;
        }
        return $this->findAll('*', $where, $params, 'id DESC', (int)$limit, (int)$offset);
    }

    /**
     * 会员在办数量（未完结）
     */
    /**
     * 待处理业务数（status=0，即进入受理队列的记录）
     * 控制台待办卡片与侧边栏角标共用同一口径
     * @param string $bizType 可选业务类型过滤
     * @return int
     */
    public function countPending($bizType = '')
    {
        $where  = 'status = 0';
        $params = [];
        $bizType = trim((string)$bizType);
        if ($bizType !== '') {
            $where   .= ' AND biz_type = ?';
            $params[] = $bizType;
        }
        return (int)$this->count($where, $params);
    }

    public function countOpenForMember($memberId, $bizType = '')
    {
        $where = 'member_id = ? AND status IN (0, 1)';
        $params = [(int)$memberId];
        if ($bizType !== '') {
            $where .= ' AND biz_type = ?';
            $params[] = $bizType;
        }
        return (int)$this->count($where, $params);
    }

    /**
     * 指派给某位管理员、且尚未办结的业务数（待处理 + 处理中）
     *
     * 用于被指派人登录后的待办提示：侧边栏角标、控制台卡片、工作台提示条。
     *
     * @param int    $adminId 管理员 ID
     * @param string $bizType 业务类型（空为全部）
     * @return int
     */
    public function countMineOpen($adminId, $bizType = '')
    {
        $adminId = (int)$adminId;
        if ($adminId <= 0) {
            return 0;
        }
        $where  = 'handler_id = ? AND status IN (0, 1)';
        $params = [$adminId];
        $bizType = trim((string)$bizType);
        if ($bizType !== '') {
            $where   .= ' AND biz_type = ?';
            $params[] = $bizType;
        }
        return (int)$this->count($where, $params);
    }

    /**
     * 后台业务工作台列表（按类型/状态/处理人筛选）
     */
    public function listForAdmin(array $filters = [], $limit = 20, $offset = 0)
    {
        $where = '1=1';
        $params = [];
        if (!empty($filters['biz_type'])) {
            $where .= ' AND biz_type = ?';
            $params[] = (string)$filters['biz_type'];
        }
        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $where .= ' AND status = ?';
            $params[] = (int)$filters['status'];
        }
        if (!empty($filters['handler_id'])) {
            $where .= ' AND handler_id = ?';
            $params[] = (int)$filters['handler_id'];
        }
        return $this->findAll('*', $where, $params, 'id DESC', (int)$limit, (int)$offset);
    }

    /**
     * 状态流转（统一入口：先校验再更新，并写处理人/处理意见）
     *
     * 并发安全：更新以「读取到的原状态」为条件（类 CAS）。两个管理员同时点同一动作时，
     * 只有一条能真正改到状态，另一条因行数不匹配返回 concurrent_changed，不会重复流转/重复通知。
     *
     * @param array|null $lock 认领审核占位时的锁值；传入时额外要求 audit_lock 仍持有该值，并在流转后释放
     * @return array ['ok'=>bool,'reason'=>string,'row'=>array|null]
     */
    public function transition($id, $to, $handlerId = 0, $adminNote = null, $event = 'transition', $lock = null)
    {
        $row = $this->getById($id);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        $from = (int)$row['status'];
        $to   = (int)$to;
        if ($from === $to) {
            return ['ok' => false, 'reason' => 'same_status', 'row' => $row];
        }
        if (!self::canTransition($from, $to)) {
            return ['ok' => false, 'reason' => 'invalid_transition', 'row' => $row];
        }

        $data = ['status' => $to, 'update_time' => time()];
        if ($handlerId > 0) {
            $data['handler_id'] = (int)$handlerId;
        }
        if ($adminNote !== null) {
            $data['admin_note'] = mb_substr((string)$adminNote, 0, 2000);
        }

        $where  = 'id = ? AND status = ?';
        $params = [(int)$id, $from];
        if ($lock !== null) {
            // 审核占位：锁值必须仍是本次认领的那个，流转后释放
            $where .= ' AND audit_lock = ?';
            $params[] = (int)$lock;
            $data['audit_lock'] = 0;
        }

        $affected = $this->update($data, $where, $params);
        if ((int)$affected < 1) {
            // 期间被他人改过（已办结/已撤回/已换处理人）：按最新记录返回真实原因
            $latest = $this->getById($id) ?: $row;
            $latestStatus = (int)$latest['status'];
            $reason = $latestStatus === $to ? 'same_status' : 'concurrent_changed';
            return ['ok' => false, 'reason' => $reason, 'row' => $latest];
        }

        // 留痕：处理意见写入日志表，admin_note 后续被覆盖也不丢历史
        $this->writeLog($id, isset($row['biz_type']) ? (string)$row['biz_type'] : '', $from, $to,
            (int)$handlerId, $adminNote === null ? '' : (string)$adminNote, (string)$event);

        // 交易联动：业务进入拒绝/取消时作废待收款，恢复受理时重新生效（失败不影响状态流转）
        try {
            (new \model\TradeModel())->syncForBusinessStatus($id, $to);
        } catch (\Throwable $e) {
            // 交易表缺失或状态不允许迁移时忽略
        }

        $row['status'] = $to;
        return ['ok' => true, 'reason' => '', 'row' => $row];
    }

    /**
     * 认领「审核通过」占位（条件更新，只有一条请求能抢到）
     *
     * @param int $id
     * @param int $ttl 锁超时秒数；异常中断遗留的锁超过该时长后可被重新认领
     * @return array ['ok'=>bool,'reason'=>string,'lock'=>int,'row'=>array|null]
     *               reason: not_found / invalid_transition（当前状态不允许通过）/ busy（别人正在审核）
     */
    public function claimAudit($id, $ttl = 300)
    {
        $id   = (int)$id;
        $now  = time();
        $lock = $now;

        $row = $this->getById($id);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'lock' => 0, 'row' => null];
        }
        $from = (int)$row['status'];
        if ($from === BusinessSchema::STATUS_DONE) {
            return ['ok' => false, 'reason' => 'same_status', 'lock' => 0, 'row' => $row];
        }
        if (!self::canTransition($from, BusinessSchema::STATUS_DONE)) {
            return ['ok' => false, 'reason' => 'invalid_transition', 'lock' => 0, 'row' => $row];
        }

        // 条件更新：状态仍是与读取一致，且锁空闲或已超时
        $affected = $this->update(
            ['audit_lock' => $lock, 'update_time' => $now],
            'id = ? AND status = ? AND (audit_lock = 0 OR audit_lock < ?)',
            [$id, $from, $now - (int)$ttl]
        );
        if ((int)$affected < 1) {
            $latest = $this->getById($id) ?: $row;
            $latestStatus = (int)$latest['status'];
            $reason = $latestStatus === BusinessSchema::STATUS_DONE ? 'same_status'
                    : (!self::canTransition($latestStatus, BusinessSchema::STATUS_DONE) ? 'invalid_transition' : 'busy');
            return ['ok' => false, 'reason' => $reason, 'lock' => 0, 'row' => $latest];
        }
        return ['ok' => true, 'reason' => '', 'lock' => $lock, 'row' => $row];
    }

    /**
     * 释放审核占位锁（写内容失败等场景）
     */
    public function releaseAudit($id, $lock)
    {
        try {
            return $this->update(['audit_lock' => 0], 'id = ? AND audit_lock = ?', [(int)$id, (int)$lock]);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 记录「审核失败」留痕（状态不变，历史可追溯）
     *
     * @return void
     */
    public function logApproveFailure($id, $reason, $handlerId = 0)
    {
        $row = $this->getById((int)$id);
        if (!$row) {
            return;
        }
        $status = (int)$row['status'];
        $this->writeLog((int)$id, isset($row['biz_type']) ? (string)$row['biz_type'] : '', $status, $status,
            (int)$handlerId, '审核通过失败：' . (string)$reason, 'approve_failed');
    }

    /**
     * 置为「待支付」（需先付款才受理的业务，下单后调用）
     *
     * 条件更新：只有「待处理」能进入待支付，重复调用安全失败；
     * 待支付不占名额（BizGate 名额口径只统计 0/1/2）。
     *
     * @return array ['ok'=>bool,'reason'=>string,'row'=>array|null]
     */
    public function markUnpaid($id, $note = '待支付费用')
    {
        $row = $this->getById((int)$id);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        $from = (int)$row['status'];
        if ($from === BusinessSchema::STATUS_UNPAID) {
            return ['ok' => true, 'reason' => 'already_unpaid', 'row' => $row];
        }
        if ($from !== BusinessSchema::STATUS_PENDING) {
            return ['ok' => false, 'reason' => 'invalid_state', 'row' => $row];
        }
        $affected = $this->update(
            ['status' => BusinessSchema::STATUS_UNPAID, 'update_time' => time()],
            'id = ? AND status = ?',
            [(int)$id, BusinessSchema::STATUS_PENDING]
        );
        if ((int)$affected < 1) {
            return ['ok' => false, 'reason' => 'concurrent_changed', 'row' => $this->getById((int)$id)];
        }
        $this->writeLog((int)$id, isset($row['biz_type']) ? (string)$row['biz_type'] : '',
            $from, BusinessSchema::STATUS_UNPAID, 0, (string)$note, 'pending_payment');
        $row['status'] = BusinessSchema::STATUS_UNPAID;
        return ['ok' => true, 'reason' => '', 'row' => $row];
    }

    /**
     * 补充资料留痕（状态不变，单独记一条 supplement 事件）
     *
     * @param int    $id
     * @param string $note
     * @return void
     */
    public function logSupplement($id, $note)
    {
        $row = $this->getById((int)$id);
        if (!$row) {
            return;
        }
        $status = (int)$row['status'];
        $this->writeLog((int)$id, isset($row['biz_type']) ? (string)$row['biz_type'] : '', $status, $status, 0, (string)$note, 'supplement');
    }

    /**
     * 写入业务流转日志（表缺失时静默跳过，不影响业务本身）
     *
     * @param int    $id
     * @param string $bizType
     * @param int    $from
     * @param int    $to
     * @param int    $handlerId
     * @param string $note
     * @param string $event
     * @return void
     */
    private function writeLog($id, $bizType, $from, $to, $handlerId, $note, $event)
    {
        static $ensured = false;
        if (!$ensured) {
            $ensured = true;
            try {
                BusinessSchema::ensure(new \qbcms\Core\Db\DDL());
            } catch (\Throwable $e) {
                // 表存在或不可用时忽略
            }
        }
        try {
            $this->db->insert(BusinessSchema::TABLE_BUSINESS_LOG, [
                'business_id' => (int)$id,
                'biz_type'    => mb_substr((string)$bizType, 0, 32),
                'from_status' => (int)$from,
                'to_status'   => (int)$to,
                'handler_id'  => (int)$handlerId,
                'note'        => mb_substr((string)$note, 0, 2000),
                'event'       => mb_substr((string)$event, 0, 20),
                'create_time' => time(),
            ]);
        } catch (\Throwable $e) {
            // 日志失败不影响业务
        }
    }

    /**
     * 会员撤回自己的业务（仅待处理 / 处理中可撤回）
     */
    public function cancelByMember($id, $memberId)
    {
        $row = $this->findForMember($id, $memberId);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if (!in_array((int)$row['status'], self::MEMBER_CANCELABLE, true)) {
            return ['ok' => false, 'reason' => 'not_cancelable', 'row' => $row];
        }
        return $this->transition($id, BusinessSchema::STATUS_CANCELED, 0, '会员撤回', 'cancel');
    }

    /**
     * 会员撤回后「修改并重新提交」
     *
     * 回写字段快照与标题，状态由「已取消」回到「待处理」，重新进入后台待审队列。
     * 仅撤回（已取消）状态的记录可重提，其他状态一律拒绝。
     *
     * @return array ['ok'=>bool,'reason'=>string,'row'=>array|null]
     */
    public function resubmitByMember($id, $memberId, array $payload, $title = '')
    {
        $row = $this->findForMember($id, $memberId);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if (!in_array((int)$row['status'], self::MEMBER_RESUBMITABLE, true)
            || !self::canTransition((int)$row['status'], BusinessSchema::STATUS_PENDING)) {
            return ['ok' => false, 'reason' => 'not_resubmitable', 'row' => $row];
        }
        $encoded = json_encode(array_values($payload), JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded) || $encoded === '') {
            return ['ok' => false, 'reason' => 'bad_payload', 'row' => $row];
        }
        $this->updateById($id, [
            'payload'     => $encoded,
            'title'       => mb_substr((string)$title, 0, 255),
            'status'      => BusinessSchema::STATUS_PENDING,
            'handler_id'  => 0,
            'admin_note'  => '',
            'update_time' => time(),
        ]);
        $this->writeLog($id, isset($row['biz_type']) ? (string)$row['biz_type'] : '',
            BusinessSchema::STATUS_CANCELED, BusinessSchema::STATUS_PENDING, 0,
            '会员修改并重新提交', 'resubmit');

        $row['status'] = BusinessSchema::STATUS_PENDING;
        return ['ok' => true, 'reason' => '', 'row' => $row];
    }

    /**
     * 申请产品信息（后台详情、会员端详情、受理回执共用口径）
     *
     * 业务通过 model + target_id 关联到产品/内容；未关联或产品已删除时返回空标题，
     * 由调用方决定占位文案（如「未指定」）。
     *
     * @param array $row 业务行（含 model / target_id）
     * @return array ['title' => string, 'url' => string]
     */
    public static function targetInfo(array $row)
    {
        $title = '';
        $url   = '';
        $model = isset($row['model']) ? strtolower(trim((string)$row['model'])) : '';
        $id    = isset($row['target_id']) ? (int)$row['target_id'] : 0;
        if ($model === '' || $id <= 0) {
            return ['title' => '', 'url' => ''];
        }
        try {
            $dm     = new \qbcms\Core\DynamicModel($model);
            $target = $dm->find($id);
            if (is_array($target)) {
                $title = trim((string)(isset($target['title']) ? $target['title'] : ''));
                if ($title !== '' && function_exists('content_url')) {
                    $url = (string)content_url($model, $id);
                }
            }
        } catch (\Throwable $e) {
            $title = '';
            $url   = '';
        }
        return ['title' => $title, 'url' => $url];
    }

    /**
     * 解析 payload 为数组（与表单快照同构：{name,label,value}）
     */
    public static function decodePayload($payload)
    {
        if (is_array($payload)) {
            return $payload;
        }
        $data = json_decode((string)$payload, true);
        return is_array($data) ? $data : [];
    }
}