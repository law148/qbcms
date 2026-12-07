<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\BizRegistry;
use qbcms\Core\Db\BusinessSchema;
use model\TradeModel;

/**
 * 交易记录（P3 最小交易骨架后台）
 *
 * 定位：交易型业务受理后产生的「待收款」交易，在这里由管理员人工确认收款、必要时登记退款。
 *   - 列表：按收款状态 / 业务类型筛选，显示受理编号、标题、会员、金额、时间；
 *   - 确认收款：待收款 → 已收款（条件更新，重复点击安全返回）；
 *   - 登记退款：已收款 → 已退款（需填退款说明，便于对账）。
 *
 * 边界：不接第三方支付，不做在线退款通道；不自动改变业务状态（业务办结仍由业务工作台决定）。
 *
 * 权限键：business_trade
 */
class BusinessTradeController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
        $this->ensureSchema();
    }

    /**
     * 幂等补齐交易表（既有站点升级后首次进入本页时建表）
     */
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
            // 建表失败时后续查询会回退为空列表，不阻断页面
        }
    }

    private function requirePerm()
    {
        if (!$this->hasPermission('business_trade')) {
            redirect(admin_url('Dashboard'));
            return false;
        }
        return true;
    }

    private function tradeTable()
    {
        return $this->db->table(BusinessSchema::TABLE_BUSINESS_TRADE);
    }

    /**
     * 列表
     */
    public function index()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $status  = trim((string)input('pay_status', '', 'get'));
        $bizType = trim((string)input('biz_type', '', 'get'));

        $where  = '1=1';
        $params = [];
        if ($status !== '' && is_numeric($status)) {
            $where .= ' AND t.pay_status = ?';
            $params[] = (int)$status;
        }
        if ($bizType !== '') {
            $where .= ' AND t.biz_type = ?';
            $params[] = $bizType;
        }

        $rows = [];
        try {
            $rows = $this->db->fetchAll(
                'SELECT t.*, b.title AS biz_title, b.member_id AS biz_member, b.create_time AS biz_time'
                . ' FROM ' . $this->tradeTable() . ' t'
                . ' LEFT JOIN ' . $this->db->table(BusinessSchema::TABLE_BUSINESS) . ' b ON b.id = t.business_id'
                . ' WHERE ' . $where . ' ORDER BY t.id DESC LIMIT 300',
                $params
            );
        } catch (\Throwable $e) {
            $rows = [];
        }

        // 会员账号（列表里显示成人名，避免只看 ID）
        $memberMap = [];
        try {
            foreach ($this->db->fetchAll(
                'SELECT id, username, display_name FROM ' . $this->db->table('members')
            ) as $m) {
                $memberMap[(int)$m['id']] = trim((string)$m['display_name']) !== ''
                    ? (string)$m['display_name'] . '（' . (string)$m['username'] . '）'
                    : (string)$m['username'];
            }
        } catch (\Throwable $e) {
            $memberMap = [];
        }

        // 汇总（按收款状态合计，单位：分）
        $totals = ['pending' => 0, 'paid' => 0, 'refunded' => 0, 'count' => 0, 'pending_count' => 0];
        try {
            foreach ($this->db->fetchAll(
                'SELECT pay_status, COUNT(*) AS c, SUM(amount) AS s FROM ' . $this->tradeTable() . ' GROUP BY pay_status'
            ) as $g) {
                $ps = (int)$g['pay_status'];
                $sum = (int)$g['s'];
                $totals['count'] += (int)$g['c'];
                if ($ps === BusinessSchema::PAY_PENDING) {
                    $totals['pending'] = $sum;
                    $totals['pending_count'] = (int)$g['c'];
                } elseif ($ps === BusinessSchema::PAY_PAID) {
                    $totals['paid'] = $sum;
                } elseif ($ps === BusinessSchema::PAY_REFUNDED) {
                    $totals['refunded'] = $sum;
                }
            }
        } catch (\Throwable $e) {
            // 汇总失败不影响列表
        }

        $bizMap = [];
        try {
            $bizMap = BizRegistry::all();
        } catch (\Throwable $e) {
            $bizMap = [];
        }

        $this->adminDisplay('business_trade_index', [
            'rows'      => $rows,
            'memberMap' => $memberMap,
            'totals'    => $totals,
            'bizMap'    => $bizMap,
            'payStatus' => $status,
            'bizType'   => $bizType,
            'payLabels' => BusinessSchema::payStatusLabels(),
            'admin'     => $this->getAdmin(),
        ]);
    }

    /**
     * 确认收款（POST）
     */
    public function confirm()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('BusinessTrade'));
            return;
        }
        $id   = (int)input('id', 0, 'post');
        $note = (string)input('note', '', 'post');
        $res  = (new TradeModel())->confirmPaid($id, $this->adminId(), $note);
        if (!empty($res['ok'])) {
            $flag = (isset($res['reason']) && $res['reason'] === 'already_paid') ? '&already=1' : '';
            redirect(admin_url('BusinessTrade') . '&paid=1' . $flag);
            return;
        }
        redirect(admin_url('BusinessTrade') . '&error=' . urlencode($this->reasonText((string)$res['reason'])));
    }

    /**
     * 修改应收金额（POST，仅待收款可改）
     *
     * 金额按「元」录入、按「分」入库；已收款/已退款后锁定，避免账实不符。
     */
    public function amount()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('BusinessTrade'));
            return;
        }
        $id   = (int)input('id', 0, 'post');
        $yuan = trim((string)input('amount', '', 'post'));
        $note = trim((string)input('note', '', 'post'));
        $fen  = TradeModel::toFen($yuan);
        if ($fen <= 0) {
            redirect(admin_url('BusinessTrade') . '&error=' . urlencode('应收金额需为大于 0 的数字（单位：元）'));
            return;
        }
        if ($fen > 1000000000) {
            redirect(admin_url('BusinessTrade') . '&error=' . urlencode('应收金额超出合理范围（上限 1000 万元）'));
            return;
        }
        $res = (new TradeModel())->setAmount($id, $fen, $this->adminId(), $note);
        if (!empty($res['ok'])) {
            $flag = (isset($res['reason']) && $res['reason'] === 'unchanged') ? '&unchanged=1' : '';
            redirect(admin_url('BusinessTrade') . '&amount_updated=1' . $flag);
            return;
        }
        redirect(admin_url('BusinessTrade') . '&error=' . urlencode($this->reasonText((string)$res['reason'])));
    }

    /**
     * 作废应收（POST）：待收款 → 已作废
     *
     * 用于业务已被拒绝/取消、但交易仍挂着待收款的情形（自动同步失败或历史遗留）。
     */
    public function voidAmount()
    {
        $this->changePayStatusAction('void');
    }

    /**
     * 恢复应收（POST）：已作废 → 待收款
     *
     * 用于业务被重新受理/重提，需要重新收取费用的情形。
     */
    public function restoreAmount()
    {
        $this->changePayStatusAction('restore');
    }

    /**
     * 收款状态切换（共用：作废 / 恢复待收款）
     */
    private function changePayStatusAction($mode)
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('BusinessTrade'));
            return;
        }
        $id   = (int)input('id', 0, 'post');
        $note = trim((string)input('note', '', 'post'));
        $model = new TradeModel();
        $res = ($mode === 'void')
            ? $model->void($id, $this->adminId(), $note)
            : $model->restore($id, $this->adminId(), $note);
        if (!empty($res['ok'])) {
            redirect(admin_url('BusinessTrade') . '&pay_changed=1');
            return;
        }
        $map = [
            'not_found'          => '交易记录不存在',
            'status_locked'      => '当前收款状态不允许该操作',
            'locked'             => '当前收款状态不允许该操作',
            'concurrent_changed' => '记录刚被其他管理员处理，请刷新后重试',
        ];
        $reason = (isset($res['reason']) && isset($map[$res['reason']])) ? $map[$res['reason']] : '操作失败';
        redirect(admin_url('BusinessTrade') . '&error=' . urlencode($reason));
    }

    /**
     * 登记退款（POST）
     */
    public function refund()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('BusinessTrade'));
            return;
        }
        $id   = (int)input('id', 0, 'post');
        $note = trim((string)input('note', '', 'post'));
        if ($note === '') {
            redirect(admin_url('BusinessTrade') . '&error=' . urlencode('退款需要填写说明（原因 / 退款方式 / 退款流水号）'));
            return;
        }
        $res = (new TradeModel())->refund($id, $this->adminId(), $note);
        if (!empty($res['ok'])) {
            $flag = (isset($res['reason']) && $res['reason'] === 'already_refunded') ? '&already=1' : '';
            redirect(admin_url('BusinessTrade') . '&refunded=1' . $flag);
            return;
        }
        redirect(admin_url('BusinessTrade') . '&error=' . urlencode($this->reasonText((string)$res['reason'])));
    }

    /**
     * 收款操作失败原因 → 管理员可读文案
     */
    private function reasonText($reason)
    {
        $map = [
            'not_found'          => '交易记录不存在',
            'not_paid'           => '该交易尚未收款，不能登记退款',
            'refunded'           => '该交易已退款，不能再次确认收款',
            'concurrent_changed' => '记录刚被其他管理员处理，请刷新后重试',
            'amount_locked'      => '该交易已收款或已退款，不能再改应收金额',
            'amount_invalid'     => '应收金额无效（需大于 0）',
        ];
        $reason = trim((string)$reason);
        return isset($map[$reason]) ? $map[$reason] : ($reason !== '' ? $reason : '未知错误');
    }

    /**
     * 当前管理员 ID
     */
    private function adminId()
    {
        $admin = $this->getAdmin();
        return is_array($admin) && isset($admin['id']) ? (int)$admin['id'] : 0;
    }
}