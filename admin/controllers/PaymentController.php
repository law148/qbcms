<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Db\BusinessSchema;
use qbcms\Core\BizRegistry;
use qbcms\Core\PaymentClient;
use qbcms\Core\PaymentFlow;
use model\PaymentModel;
use model\BusinessModel;

/**
 * 支付订单（真实网关版后台）
 *
 * 定位：集中查看所有「先付费」订单，并对已支付订单发起真实退款、主动查询支付/退款结果。
 *   - 列表：订单号、业务、会员、金额、渠道、支付状态、退款状态、渠道单号；
 *   - 在线退款：先置「退款中」再调渠道退款接口，成功即落「已退款」并取消业务、释放名额；
 *   - 手动登记：渠道不可用或线下退款时使用，直接置已退款（留说明）；
 *   - 查询：调渠道查询订单状态，成功则补记账（回调丢失时的兜底）；
 *   - 关闭：关闭渠道订单并把本地订单置为已取消，业务取消。
 *
 * 权限键：payment
 */
class PaymentController extends Controller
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
            // 建表失败时列表退化为空，不阻断页面
        }
    }

    private function requirePerm()
    {
        if (!$this->hasPermission('payment')) {
            redirect(admin_url('Dashboard'));
            return false;
        }
        return true;
    }

    private function table()
    {
        return $this->db->table(BusinessSchema::TABLE_PAYMENT_ORDER);
    }

    /**
     * 列表
     */
    public function index()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $status       = trim((string)input('status', '', 'get'));
        $refundStatus = trim((string)input('refund_status', '', 'get'));
        $q            = trim((string)input('q', '', 'get'));
        $page         = max(1, (int)input('page', 1, 'get'));
        $per          = 30;

        $where  = '1=1';
        $params = [];
        if ($status !== '' && is_numeric($status)) {
            $where .= ' AND o.status = ?';
            $params[] = (int)$status;
        }
        if ($refundStatus !== '' && is_numeric($refundStatus)) {
            $where .= ' AND o.refund_status = ?';
            $params[] = (int)$refundStatus;
        }
        if ($q !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
            $where .= ' AND (o.order_no LIKE ? OR o.channel_trade_no LIKE ? OR o.refund_no LIKE ?'
                . ' OR o.subject LIKE ? OR b.title LIKE ? OR m.username LIKE ? OR m.display_name LIKE ?)';
            for ($i = 0; $i < 7; $i++) {
                $params[] = $like;
            }
        }

        $from = ' FROM ' . $this->table() . ' o'
            . ' LEFT JOIN ' . $this->db->table(BusinessSchema::TABLE_BUSINESS) . ' b ON b.id = o.business_id'
            . ' LEFT JOIN ' . $this->db->table('members') . ' m ON m.id = o.member_id';

        $total = 0;
        try {
            $row = $this->db->fetch('SELECT COUNT(*) AS c' . $from . ' WHERE ' . $where, $params);
            $total = $row ? (int)$row['c'] : 0;
        } catch (\Throwable $e) {
            $total = 0;
        }
        $pages = max(1, (int)ceil($total / $per));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $per;

        $rows = [];
        try {
            $rows = $this->db->fetchAll(
                'SELECT o.*, b.title AS biz_title, b.member_id AS biz_member, b.status AS biz_status,'
                . ' m.username AS member_username, m.display_name AS member_name'
                . $from . ' WHERE ' . $where . ' ORDER BY o.id DESC LIMIT ' . (int)$per . ' OFFSET ' . (int)$offset,
                $params
            );
        } catch (\Throwable $e) {
            $rows = [];
        }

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

        // 汇总（单位：分）
        $totals = ['pending' => 0, 'paid' => 0, 'refunded' => 0, 'count' => 0, 'refund_pending' => 0];
        try {
            foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS c, SUM(amount) AS s FROM ' . $this->table() . ' GROUP BY status') as $g) {
                $ps = (int)$g['status'];
                $sum = (int)$g['s'];
                $totals['count'] += (int)$g['c'];
                if ($ps === BusinessSchema::PAYMENT_PENDING) {
                    $totals['pending'] += $sum;
                } elseif ($ps === BusinessSchema::PAYMENT_PAID) {
                    $totals['paid'] += $sum;
                } elseif ($ps === BusinessSchema::PAYMENT_REFUNDED) {
                    $totals['refunded'] += $sum;
                }
            }
            $rp = $this->db->fetch(
                'SELECT COUNT(*) AS c FROM ' . $this->table() . ' WHERE refund_status = ?',
                [BusinessSchema::REFUND_REQUESTED]
            );
            $totals['refund_pending'] = $rp ? (int)$rp['c'] : 0;
        } catch (\Throwable $e) {
            // 汇总失败不影响列表
        }

        $bizMap = [];
        try {
            $bizMap = BizRegistry::all();
        } catch (\Throwable $e) {
            $bizMap = [];
        }

        $this->adminDisplay('payment_index', [
            'rows'       => $rows,
            'memberMap'  => $memberMap,
            'totals'     => $totals,
            'bizMap'     => $bizMap,
            'status'     => $status,
            'refundStatus' => $refundStatus,
            'q'          => $q,
            'page'       => $page,
            'pages'      => $pages,
            'total'      => $total,
            'statusMap'  => BusinessSchema::paymentStatusLabels(),
            'refundStatusMap' => BusinessSchema::refundStatusLabels(),
            'methods'    => PaymentModel::METHODS,
            'bizStatusMap' => BusinessSchema::statusLabels(),
            'enabledMethods' => PaymentModel::enabledMethods(),
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 在线退款（POST）：调渠道退款接口
     */
    public function refundOnline()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (!$this->isPost()) {
            redirect(admin_url('Payment'));
            return;
        }
        $id     = (int)input('id', 0, 'post');
        $reason = trim((string)input('reason', '', 'post'));
        if (mb_strlen($reason) < 2) {
            $this->back('退款原因至少 2 个字');
            return;
        }
        $payModel = new PaymentModel();
        $order    = $id > 0 ? $payModel->findById($id) : null;
        if (!$order) {
            $this->back('订单不存在');
            return;
        }
        $channel = (string)$order['pay_method'];
        if (!isset(PaymentModel::METHODS[$channel])) {
            $this->back('该订单未记录支付渠道，无法在线退款；请改用「手动登记」');
            return;
        }
        if (!isset(PaymentModel::enabledMethods()[$channel])) {
            $this->back('渠道「' . PaymentModel::methodLabel($channel) . '」当前未启用，请先在支付设置启用或改用手动登记');
            return;
        }

        $begin = $payModel->beginRefund((string)$order['order_no'], $this->adminId(), $reason);
        if (empty($begin['ok'])) {
            $map = [
                'not_paid'            => '该订单未支付，不能退款',
                'already_refunded'    => '该订单已退款',
                'already_processing'  => '该订单已在退款中，请稍后用「退款查询」同步结果',
                'concurrent_changed'  => '订单刚被其他管理员处理，请刷新后重试',
                'not_found'           => '订单不存在',
            ];
            $this->back(isset($map[$begin['reason']]) ? $map[$begin['reason']] : (string)$begin['reason']);
            return;
        }
        $fresh    = isset($begin['row']) && is_array($begin['row']) ? $begin['row'] : $order;
        $refundNo = isset($begin['refund_no']) ? (string)$begin['refund_no'] : (string)$fresh['refund_no'];

        $r = PaymentClient::refund($channel, $fresh, $refundNo, $reason);
        if (empty($r['ok'])) {
            $payModel->failRefund((string)$order['order_no'], $r['message'] . '（' . $r['code'] . '）');
            $this->back('渠道退款失败：' . $r['message'] . '（' . $r['code'] . '）');
            return;
        }
        $channelStatus = strtoupper((string)$r['status']);
        $refundId      = (string)$r['refund_id'];
        if ($refundId !== '') {
            $payModel->update(['refund_id' => mb_substr($refundId, 0, 64)], 'id = ?', [(int)$order['id']]);
        }
        if (in_array($channelStatus, ['SUCCESS', 'REFUNDED', 'FINISHED', 'PROCESSING'], true)) {
            if ($channelStatus === 'PROCESSING') {
                // 渠道受理但未出结果：保持「退款中」，等回调或人工查询
                $this->back('渠道已受理退款，结果待确认；稍后用「退款查询」同步', false);
                return;
            }
            $settle = PaymentFlow::refundSettled((string)$order['order_no'], $refundId, (int)$order['amount'], '在线退款：' . $reason);
            if (empty($settle['ok'])) {
                $this->back('渠道已退款，但本地落定失败：' . (string)$settle['reason']);
                return;
            }
            redirect(admin_url('Payment') . '&refunded=1');
            return;
        }
        $payModel->failRefund((string)$order['order_no'], '渠道返回退款状态：' . $channelStatus);
        $this->back('渠道退款未成功，状态：' . $channelStatus);
    }

    /**
     * 手动登记退款（POST）：渠道不可用或线下退款时使用
     */
    public function refund()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (!$this->isPost()) {
            redirect(admin_url('Payment'));
            return;
        }
        $id   = (int)input('id', 0, 'post');
        $note = trim((string)input('note', '', 'post'));
        if ($note === '') {
            $this->back('手动登记退款需要填写说明（原因 / 退款方式 / 退款流水号）');
            return;
        }
        $payModel = new PaymentModel();
        $order    = $id > 0 ? $payModel->findById($id) : null;
        if (!$order) {
            $this->back('订单不存在');
            return;
        }
        $res = $payModel->refund($id, $this->adminId(), $note);
        if (empty($res['ok'])) {
            $map = [
                'not_found'          => '订单不存在',
                'not_paid'           => '该订单未支付，不能退款',
                'concurrent_changed' => '订单刚被其他管理员处理，请刷新后重试',
            ];
            $reason = (string)$res['reason'];
            $this->back(isset($map[$reason]) ? $map[$reason] : $reason);
            return;
        }
        // 退款后把业务置为「已取消」：名额释放，会员可重新投递
        $bizId = (int)$order['business_id'];
        if ($bizId > 0) {
            $bizModel = new BusinessModel();
            $bizRow   = $bizModel->getById($bizId);
            if ($bizRow && in_array((int)$bizRow['status'], [0, 1, 5], true)) {
                $bizModel->transition($bizId, BusinessSchema::STATUS_CANCELED, $this->adminId(), '费用已退还（手动登记），业务取消', 'refund');
            }
        }
        $already = (string)$res['reason'] === 'already_refunded' ? '&already=1' : '';
        redirect(admin_url('Payment') . '&refunded=1' . $already);
    }

    /**
     * 主动查询支付结果（POST）：回调丢失时的兜底
     */
    public function query()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (!$this->isPost()) {
            redirect(admin_url('Payment'));
            return;
        }
        $id = (int)input('id', 0, 'post');
        $payModel = new PaymentModel();
        $order = $id > 0 ? $payModel->findById($id) : null;
        if (!$order) {
            $this->back('订单不存在');
            return;
        }
        $channel = (string)$order['pay_method'];
        if ($channel === '') {
            $this->back('会员尚未选择支付渠道（或仍在支付页未发起），无法查询；请让对方重新打开支付页选择渠道', false);
            return;
        }
        if (!isset(PaymentModel::METHODS[$channel])) {
            $this->back('该订单记录的支付渠道无法识别，无法查询');
            return;
        }
        $r = PaymentClient::query($channel, $order);
        if (empty($r['ok'])) {
            $this->back('渠道查询失败：' . $r['message'] . '（' . $r['code'] . '）');
            return;
        }
        $payModel->touchChannelStatus((string)$order['order_no'], (string)$r['status'], (string)$r['trade_no']);
        if ((string)$r['status'] === 'SUCCESS') {
            $paidFen = (int)$r['amount'];
            if ($paidFen !== (int)$order['amount']) {
                $this->back('渠道已支付但金额不一致（订单 ' . (int)$order['amount'] . ' 分，渠道 ' . $paidFen . ' 分），请人工核对');
                return;
            }
            $settle = PaymentFlow::settle((string)$order['order_no'], $channel, [
                'trade_no' => (string)$r['trade_no'],
                'channel_status' => 'SUCCESS',
            ]);
            if (empty($settle['ok'])) {
                $this->back('渠道已支付，但本地落定失败：' . (string)$settle['reason']);
                return;
            }
            redirect(admin_url('Payment') . '&synced=1&state=SUCCESS');
            return;
        }
        // 渠道已关单：本地仍待支付时同步取消，避免一直挂在「待支付」并占着统计
        if ((string)$r['status'] === 'CLOSED' && (int)$order['status'] === BusinessSchema::PAYMENT_PENDING) {
            $payModel->cancel((string)$order['order_no'], '渠道订单已关闭（主动查询同步）');
            $this->cancelUnpaidBiz($order, '支付超时/渠道关单，业务取消');
            redirect(admin_url('Payment') . '&synced=1&state=CLOSED&closed=1');
            return;
        }
        redirect(admin_url('Payment') . '&synced=1&state=' . urlencode((string)$r['status']));
    }

    /**
     * 驳回会员退款申请（POST）：记录原因并通知会员，订单回到「未退款」
     */
    public function refundReject()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (!$this->isPost()) {
            redirect(admin_url('Payment'));
            return;
        }
        $id     = (int)input('id', 0, 'post');
        $reason = trim((string)input('reason', '', 'post'));
        if (mb_strlen($reason) < 2) {
            $this->back('驳回原因至少 2 个字（会员会看到该原因）');
            return;
        }
        $payModel = new PaymentModel();
        $order    = $id > 0 ? $payModel->findById($id) : null;
        if (!$order) {
            $this->back('订单不存在');
            return;
        }
        $res = PaymentFlow::rejectRefundRequest((string)$order['order_no'], $this->adminId(), $reason);
        if (empty($res['ok'])) {
            $map = [
                'not_paid'           => '该订单未支付，没有可驳回的退款申请',
                'not_requested'      => '当前没有待处理的退款申请',
                'refund_processing'  => '该订单正在退款中，需先用「退款查询」确认渠道结果，不能直接驳回',
                'reason_required'    => '驳回原因不能为空',
                'concurrent_changed' => '订单刚被其他管理员处理，请刷新后重试',
                'not_found'          => '订单不存在',
            ];
            $code = (string)$res['reason'];
            $this->back(isset($map[$code]) ? $map[$code] : $code);
            return;
        }
        redirect(admin_url('Payment') . '&rejected=1');
    }

    /**
     * 查询退款结果（POST）：退款中/退款失败时同步渠道状态
     */
    public function refundQuery()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (!$this->isPost()) {
            redirect(admin_url('Payment'));
            return;
        }
        $id = (int)input('id', 0, 'post');
        $payModel = new PaymentModel();
        $order = $id > 0 ? $payModel->findById($id) : null;
        if (!$order) {
            $this->back('订单不存在');
            return;
        }
        $channel = (string)$order['pay_method'];
        if (!isset(PaymentModel::METHODS[$channel])) {
            $this->back('该订单未记录支付渠道，无法查询退款');
            return;
        }
        if (trim((string)$order['refund_no']) === '') {
            $this->back('该订单还没有发起退款，没有退款单可查询', false);
            return;
        }
        $r = PaymentClient::queryRefund($channel, $order);
        if (empty($r['ok'])) {
            $this->back('退款查询失败：' . $r['message'] . '（' . $r['code'] . '）');
            return;
        }
        $payModel->touchChannelStatus((string)$order['order_no'], (string)$r['status'], (string)$order['channel_trade_no']);
        if ((string)$r['status'] === 'SUCCESS') {
            $settle = PaymentFlow::refundSettled((string)$order['order_no'], (string)$r['refund_id'], (int)$order['amount'], '退款查询同步');
            if (empty($settle['ok'])) {
                $this->back('渠道已退款，但本地落定失败：' . (string)$settle['reason']);
                return;
            }
            redirect(admin_url('Payment') . '&refunded=1');
            return;
        }
        if ((string)$r['status'] === 'NOT_FOUND') {
            $this->back('渠道无此退款单：可能尚未提交成功或单号不匹配；请核对后重新发起退款，或用手动登记兜底', false);
            return;
        }
        if ((string)$r['status'] === 'FAILED') {
            $payModel->failRefund((string)$order['order_no'], '渠道退款状态：' . (string)$r['raw_status']);
            $this->back('渠道退款失败，状态：' . (string)$r['raw_status']);
            return;
        }
        $this->back('渠道退款处理中，状态：' . (string)$r['raw_status'], false);
    }

    /**
     * 关闭未支付订单（POST）：关闭渠道订单 + 本地取消 + 业务取消
     */
    public function close()
    {
        if (!$this->requirePerm()) {
            return;
        }
        if (!$this->isPost()) {
            redirect(admin_url('Payment'));
            return;
        }
        $id = (int)input('id', 0, 'post');
        $payModel = new PaymentModel();
        $order = $id > 0 ? $payModel->findById($id) : null;
        if (!$order) {
            $this->back('订单不存在');
            return;
        }
        if ((int)$order['status'] !== BusinessSchema::PAYMENT_PENDING) {
            $this->back('只有待支付订单可以关闭');
            return;
        }
        $channel = (string)$order['pay_method'];
        if (isset(PaymentModel::METHODS[$channel]) && isset(PaymentModel::enabledMethods()[$channel])) {
            // 关闭渠道订单失败不阻断本地关单（渠道可能已过期）
            PaymentClient::close($channel, $order);
        }
        $res = $payModel->cancel((string)$order['order_no'], '管理员关闭未支付订单');
        if (empty($res['ok'])) {
            $this->back('关闭失败：' . (string)$res['reason']);
            return;
        }
        $bizId = (int)$order['business_id'];
        if ($bizId > 0) {
            $bizModel = new BusinessModel();
            $bizRow   = $bizModel->getById($bizId);
            if ($bizRow && (int)$bizRow['status'] === BusinessSchema::STATUS_UNPAID) {
                $bizModel->transition($bizId, BusinessSchema::STATUS_CANCELED, $this->adminId(), '未支付，订单已关闭', 'cancel');
            }
        }
        redirect(admin_url('Payment') . '&closed=1');
    }

    /**
     * 渠道关单/本地取消后，把仍处于「待支付」的业务一并取消
     */
    private function cancelUnpaidBiz(array $order, $note = '')
    {
        $bizId = (int)$order['business_id'];
        if ($bizId <= 0) {
            return;
        }
        $bizModel = new BusinessModel();
        $bizRow   = $bizModel->getById($bizId);
        if ($bizRow && (int)$bizRow['status'] === BusinessSchema::STATUS_UNPAID) {
            $bizModel->transition($bizId, BusinessSchema::STATUS_CANCELED, $this->adminId(), $note !== '' ? $note : '未支付，业务取消', 'cancel');
        }
    }

    private function isPost()
    {
        return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    }

    /**
     * 回到列表并带错误信息（$error=false 表示这是提示而非失败）
     */
    private function back($message, $error = true)
    {
        $key = $error ? 'error' : 'notice';
        redirect(admin_url('Payment') . '&' . $key . '=' . urlencode((string)$message));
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