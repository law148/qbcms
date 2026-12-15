<?php
namespace model;

use qbcms\Core\Model;
use qbcms\Core\Db\BusinessSchema;
use qbcms\Core\BizRegistry;

/**
 * 支付订单模型（真实网关版）
 *
 * 定位：所有「先付费再受理」的业务共用一张订单表与一条状态机。
 *   - 下单：业务提交时按业务类型（business_type.fee_*）生成待支付订单；
 *   - 预支付：由 qbcms\Core\PaymentClient 调渠道下单，回填 prepay_id / pay_url；
 *   - 支付结果：渠道异步回调（pay_notify.php）验签后调用 confirmPaid()，幂等；
 *   - 退款：会员可申请（refund_status=待处理），管理员确认后调渠道退款，
 *           渠道成功回调或主动查询后 confirmRefund() 落定；
 *   - 复用：scene=shop 的订单不绑定业务记录，供下一版商城直接复用本模型的
 *           createOrder() / confirmPaid() / refund 链路，不必改表结构。
 *
 * 金额一律以「分」存整数；所有状态变更都用条件更新，重复回调/重复退款安全返回。
 */
class PaymentModel extends Model
{
    protected $table = 'payment_order';

    /** 支持的支付方式 => 名称 */
    const METHODS = [
        'wechat'    => '微信支付',
        'alipay'    => '支付宝',
        'aggregate' => '聚合支付',
    ];

    public static function statusLabels()
    {
        return BusinessSchema::paymentStatusLabels();
    }

    public static function statusLabel($status)
    {
        $labels = self::statusLabels();
        $status = (int)$status;
        return isset($labels[$status]) ? $labels[$status] : '未知';
    }

    public static function refundStatusLabels()
    {
        return BusinessSchema::refundStatusLabels();
    }

    public static function refundStatusLabel($status)
    {
        $labels = self::refundStatusLabels();
        $status = (int)$status;
        return isset($labels[$status]) ? $labels[$status] : '未知';
    }

    public static function methodLabel($method)
    {
        $m = (string)$method;
        return isset(self::METHODS[$m]) ? self::METHODS[$m] : ($m !== '' ? $m : '未指定');
    }

    /**
     * 分 → 元
     */
    public static function yuan($fen)
    {
        return number_format(((int)$fen) / 100, 2, '.', '');
    }

    /**
     * 元 → 分（容错：允许 ¥、空格、千分位）
     */
    public static function toFen($yuan)
    {
        $s = str_replace([',', '，', '¥', '￥', ' '], '', trim((string)$yuan));
        if ($s === '' || !is_numeric($s)) {
            return 0;
        }
        return (int)round(((float)$s) * 100);
    }

    /**
     * 已启用的支付方式（后台「支付设置」里勾选的）
     *
     * @return array<string,string> method => 名称
     */
    public static function enabledMethods()
    {
        $out = [];
        foreach (self::METHODS as $key => $label) {
            if ((string)site_config('pay_' . $key . '_enabled', '0') === '1') {
                $out[$key] = $label;
            }
        }
        return $out;
    }

    /**
     * 默认支付方式（第一个启用的；没有则空串）
     */
    public static function defaultMethod($allowed = null)
    {
        $methods = is_array($allowed) ? $allowed : self::enabledMethods();
        if (empty($methods)) {
            return '';
        }
        $keys = array_keys($methods);
        return (string)$keys[0];
    }

    /**
     * 某业务类型可用的支付方式（业务限定 ∩ 全局启用）
     *
     * @param string $bizType
     * @return array<string,string>
     */
    public static function methodsForBiz($bizType)
    {
        $enabled = self::enabledMethods();
        $def = BizRegistry::get((string)$bizType);
        $limit = ($def && isset($def['fee_methods']) && is_array($def['fee_methods'])) ? $def['fee_methods'] : [];
        if (empty($limit)) {
            return $enabled;
        }
        $out = [];
        foreach ($limit as $m) {
            $m = (string)$m;
            if (isset($enabled[$m])) {
                $out[$m] = $enabled[$m];
            }
        }
        return $out;
    }

    /**
     * 业务类型收费配置
     *
     * @param string $bizType
     * @return array ['enabled'=>bool,'amount'=>int(分),'title'=>string,'refundable'=>bool,'methods'=>array]
     */
    public static function feeConfig($bizType)
    {
        $def = BizRegistry::get((string)$bizType);
        $amount = ($def && isset($def['fee_amount'])) ? (int)$def['fee_amount'] : 0;
        $enabled = $def && !empty($def['fee_enabled']) && $amount > 0;
        $title = ($def && isset($def['fee_title']) && trim((string)$def['fee_title']) !== '')
            ? trim((string)$def['fee_title'])
            : (($def && isset($def['name']) && (string)$def['name'] !== '') ? (string)$def['name'] : '业务办理费');
        $methods = self::methodsForBiz($bizType);
        return [
            'enabled'    => $enabled && !empty($methods),
            'amount'     => $amount,
            'title'      => $title,
            'refundable' => $def && !empty($def['fee_refundable']),
            'methods'    => $methods,
        ];
    }

    /**
     * 幂等补齐支付订单表（既有站点首次下单/查看时自动建表并补列）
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
            // 建表失败时后续读写会抛错，由调用方兜底
        }
    }

    /**
     * 生成商户订单号（渠道要求 ≤32 位、仅字母数字）
     *
     * @param string $seed 业务主键（可空；带业务 ID 便于人工对账）
     */
    public static function buildOrderNo($seed = '')
    {
        $tail = (string)(int)$seed;
        $tail = $tail !== '0' ? str_pad($tail, 6, '0', STR_PAD_LEFT) : str_pad((string)mt_rand(0, 999999), 6, '0', STR_PAD_LEFT);
        return 'PAY' . date('YmdHis') . $tail . str_pad((string)mt_rand(0, 99), 2, '0', STR_PAD_LEFT);
    }

    /**
     * 生成退款单号（渠道要求 ≤64 位、仅字母数字）
     */
    public static function buildRefundNo($orderNo)
    {
        $tail = substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$orderNo), -14);
        return 'REF' . date('YmdHis') . $tail . str_pad((string)mt_rand(0, 99), 2, '0', STR_PAD_LEFT);
    }

    /**
     * 通用下单：不依赖业务记录，供业务收费与下一版商城共用
     *
     * @param array $data 必需：amount(分)、subject；可选：scene、business_id、biz_type、
     *                    member_id、pay_method、client_ip、extra(数组或 JSON)、note
     * @return array ['ok'=>bool,'order'=>array|null,'created'=>bool]
     */
    public function createOrder(array $data)
    {
        $this->ensureSchema();
        $amount = isset($data['amount']) ? (int)$data['amount'] : 0;
        $subject = isset($data['subject']) ? trim((string)$data['subject']) : '';
        if ($amount <= 0) {
            return ['ok' => false, 'order' => null, 'created' => false];
        }
        $memberId = isset($data['member_id']) ? (int)$data['member_id'] : 0;
        $extra = isset($data['extra']) ? $data['extra'] : '';
        if (is_array($extra)) {
            $extra = json_encode($extra, JSON_UNESCAPED_UNICODE);
        }
        $now = time();
        $row = [
            'order_no'    => self::buildOrderNo(isset($data['business_id']) ? (int)$data['business_id'] : 0),
            'business_id' => isset($data['business_id']) ? (int)$data['business_id'] : 0,
            'biz_type'    => isset($data['biz_type']) ? (string)$data['biz_type'] : '',
            'member_id'   => $memberId,
            'amount'      => $amount,
            'pay_method'  => isset($data['pay_method']) ? (string)$data['pay_method'] : '',
            'status'      => BusinessSchema::PAYMENT_PENDING,
            'scene'       => isset($data['scene']) && (string)$data['scene'] !== '' ? (string)$data['scene'] : 'business',
            'subject'     => mb_substr($subject, 0, 120),
            'client_ip'   => isset($data['client_ip']) ? (string)$data['client_ip'] : '',
            'channel_trade_no' => '',
            'prepay_id'   => '',
            'pay_url'     => '',
            'channel_status' => '',
            'last_query_time' => 0,
            'refund_status' => BusinessSchema::REFUND_NONE,
            'refund_no'   => '',
            'refund_amount' => 0,
            'refund_id'   => '',
            'refund_reason' => '',
            'refund_operator_id' => 0,
            'extra'       => (string)$extra,
            'note'        => '',
            'operator_id' => 0,
            'paid_time'   => 0,
            'refund_time' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ];

        for ($i = 0; $i < 3; $i++) {
            try {
                $id = (int)$this->insert($row);
            } catch (\Throwable $e) {
                $id = 0;
            }
            if ($id > 0) {
                $row['id'] = $id;
                return ['ok' => true, 'order' => $row, 'created' => true];
            }
            $row['order_no'] = self::buildOrderNo(isset($data['business_id']) ? (int)$data['business_id'] : 0);
        }
        return ['ok' => false, 'order' => null, 'created' => false];
    }

    /**
     * 为业务记录建一条待支付订单（同一业务已有未支付/已支付订单时复用）
     *
     * @param array  $business business 记录
     * @param string $method   支付方式（空 = 业务可用渠道里的第一个）
     * @return array ['ok'=>bool,'order'=>array|null,'created'=>bool]
     */
    public function createForBusiness(array $business, $method = '')
    {
        $this->ensureSchema();
        $businessId = isset($business['id']) ? (int)$business['id'] : 0;
        if ($businessId <= 0) {
            return ['ok' => false, 'order' => null, 'created' => false];
        }
        $existing = $this->find(
            'business_id = ? AND status IN (?, ?)',
            [$businessId, BusinessSchema::PAYMENT_PENDING, BusinessSchema::PAYMENT_PAID]
        );
        if ($existing) {
            return ['ok' => true, 'order' => $existing, 'created' => false];
        }

        $bizType = isset($business['biz_type']) ? (string)$business['biz_type'] : '';
        $fee = self::feeConfig($bizType);
        if (!$fee['enabled']) {
            return ['ok' => false, 'order' => null, 'created' => false];
        }
        // 渠道由会员在支付页选择（payStart 时回填）；这里留空，避免后台误按默认渠道去查询
        $method = trim((string)$method);

        return $this->createOrder([
            'amount'      => (int)$fee['amount'],
            'subject'     => (string)$fee['title'],
            'scene'       => 'business',
            'business_id' => $businessId,
            'biz_type'    => $bizType,
            'member_id'   => isset($business['member_id']) ? (int)$business['member_id'] : 0,
            'pay_method'  => $method,
            'extra'       => ['receipt_no' => $businessId],
        ]);
    }

    /**
     * 按订单号取订单
     */
    public function findByOrderNo($orderNo)
    {
        $this->ensureSchema();
        $orderNo = trim((string)$orderNo);
        if ($orderNo === '') {
            return null;
        }
        return $this->find('order_no = ?', [$orderNo]);
    }

    /**
     * 按业务记录取最近一条订单
     */
    public function findByBusiness($businessId)
    {
        $this->ensureSchema();
        $rows = $this->findAll('*', 'business_id = ?', [(int)$businessId], 'id DESC', 1, 0);
        return !empty($rows) ? $rows[0] : null;
    }

    /**
     * 按退款单号取订单（退款回调定位用）
     */
    public function findByRefundNo($refundNo)
    {
        $this->ensureSchema();
        $refundNo = trim((string)$refundNo);
        if ($refundNo === '') {
            return null;
        }
        return $this->find('refund_no = ?', [$refundNo]);
    }

    /**
     * 回填渠道下单结果（预支付标识 / 二维码链接 / 渠道状态）
     *
     * @return bool
     */
    public function attachChannel($orderNo, array $info)
    {
        $this->ensureSchema();
        $row = $this->findByOrderNo($orderNo);
        if (!$row || (int)$row['status'] !== BusinessSchema::PAYMENT_PENDING) {
            return false;
        }
        $data = ['update_time' => time()];
        if (isset($info['prepay_id'])) {
            $data['prepay_id'] = mb_substr((string)$info['prepay_id'], 0, 64);
        }
        if (isset($info['pay_url'])) {
            $data['pay_url'] = (string)$info['pay_url'];
        }
        if (isset($info['channel_status'])) {
            $data['channel_status'] = mb_substr((string)$info['channel_status'], 0, 32);
        }
        if (isset($info['pay_method']) && isset(self::METHODS[(string)$info['pay_method']])) {
            $data['pay_method'] = (string)$info['pay_method'];
        }
        $affected = $this->update($data, 'id = ? AND status = ?', [(int)$row['id'], BusinessSchema::PAYMENT_PENDING]);
        return (int)$affected > 0;
    }

    /**
     * 记录一次主动查询/同步结果（不改订单状态，只留痕）
     */
    public function touchChannelStatus($orderNo, $channelStatus, $tradeNo = '')
    {
        $this->ensureSchema();
        $row = $this->findByOrderNo($orderNo);
        if (!$row) {
            return false;
        }
        $data = ['channel_status' => mb_substr((string)$channelStatus, 0, 32), 'last_query_time' => time(), 'update_time' => time()];
        if ((string)$tradeNo !== '') {
            $data['channel_trade_no'] = mb_substr((string)$tradeNo, 0, 64);
        }
        $this->update($data, 'id = ?', [(int)$row['id']]);
        return true;
    }

    /**
     * 确认支付（幂等：只有「待支付」能被确认，重复调用安全返回）
     *
     * @param string $orderNo
     * @param string $method  渠道（空 = 保留原值）
     * @param array  $channel 渠道信息：trade_no / channel_status / prepay_id / extra
     * @return array ['ok'=>bool,'reason'=>string,'row'=>array|null]
     */
    public function confirmPaid($orderNo, $method = '', array $channel = [])
    {
        $this->ensureSchema();
        $row = $this->findByOrderNo($orderNo);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['status'] === BusinessSchema::PAYMENT_PAID) {
            return ['ok' => true, 'reason' => 'already_paid', 'row' => $row];
        }
        if ((int)$row['status'] !== BusinessSchema::PAYMENT_PENDING) {
            return ['ok' => false, 'reason' => 'not_payable', 'row' => $row];
        }

        $data = [
            'status'      => BusinessSchema::PAYMENT_PAID,
            'paid_time'   => time(),
            'update_time' => time(),
        ];
        $method = trim((string)$method);
        if ($method !== '' && isset(self::METHODS[$method])) {
            $data['pay_method'] = $method;
        }
        if (isset($channel['trade_no']) && (string)$channel['trade_no'] !== '') {
            $data['channel_trade_no'] = mb_substr((string)$channel['trade_no'], 0, 64);
        }
        if (isset($channel['channel_status']) && (string)$channel['channel_status'] !== '') {
            $data['channel_status'] = mb_substr((string)$channel['channel_status'], 0, 32);
        }
        if (isset($channel['prepay_id']) && (string)$channel['prepay_id'] !== '') {
            $data['prepay_id'] = mb_substr((string)$channel['prepay_id'], 0, 64);
        }
        if (isset($channel['extra']) && (string)$channel['extra'] !== '') {
            $data['extra'] = (string)$channel['extra'];
        }
        $affected = $this->update($data, 'id = ? AND status = ?', [(int)$row['id'], BusinessSchema::PAYMENT_PENDING]);
        $latest = $this->findById((int)$row['id']);
        if ((int)$affected < 1) {
            $reason = $latest && (int)$latest['status'] === BusinessSchema::PAYMENT_PAID ? 'already_paid' : 'concurrent_changed';
            return ['ok' => $reason === 'already_paid', 'reason' => $reason, 'row' => $latest];
        }
        return ['ok' => true, 'reason' => '', 'row' => $latest ?: $row];
    }

    /**
     * 取消未支付订单（会员主动放弃或超时）
     */
    public function cancel($orderNo, $note = '')
    {
        $this->ensureSchema();
        $row = $this->findByOrderNo($orderNo);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['status'] !== BusinessSchema::PAYMENT_PENDING) {
            return ['ok' => false, 'reason' => 'not_cancelable', 'row' => $row];
        }
        $data = [
            'status'      => BusinessSchema::PAYMENT_CANCELED,
            'update_time' => time(),
        ];
        if (trim((string)$note) !== '') {
            $data['note'] = mb_substr((string)$note, 0, 2000);
        }
        $affected = $this->update($data, 'id = ? AND status = ?', [(int)$row['id'], BusinessSchema::PAYMENT_PENDING]);
        if ((int)$affected < 1) {
            return ['ok' => false, 'reason' => 'concurrent_changed', 'row' => $this->findById((int)$row['id'])];
        }
        return ['ok' => true, 'reason' => '', 'row' => $this->findById((int)$row['id'])];
    }

    /**
     * 会员提交退款申请（不改支付状态，仅置「退款申请待处理」）
     *
     * 允许在「未退款」「上次退款失败」「上次申请被驳回」之后重新申请；
     * 已申请、退款中、已退款时幂等返回相应原因，由调用方给出提示。
     */
    public function requestRefund($orderNo, $reason)
    {
        $this->ensureSchema();
        $row = $this->findByOrderNo($orderNo);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['status'] !== BusinessSchema::PAYMENT_PAID) {
            return ['ok' => false, 'reason' => 'not_paid', 'row' => $row];
        }
        $cur = (int)$row['refund_status'];
        if ($cur === BusinessSchema::REFUND_SUCCESS) {
            return ['ok' => true, 'reason' => 'already_refunded', 'row' => $row];
        }
        if ($cur === BusinessSchema::REFUND_PROCESSING) {
            return ['ok' => true, 'reason' => 'already_processing', 'row' => $row];
        }
        if ($cur === BusinessSchema::REFUND_REQUESTED) {
            return ['ok' => true, 'reason' => 'already_requested', 'row' => $row];
        }
        $now  = time();
        $data = [
            'refund_status'       => BusinessSchema::REFUND_REQUESTED,
            'refund_reason'       => mb_substr(trim((string)$reason), 0, 2000),
            'refund_request_time' => $now,
            'refund_auditor_id'   => 0,
            'refund_audit_time'   => 0,
            'refund_reject_reason' => '',
            'update_time'         => $now,
        ];
        $affected = $this->update($data, 'id = ? AND status = ? AND refund_status IN (?, ?)', [
            (int)$row['id'], BusinessSchema::PAYMENT_PAID, BusinessSchema::REFUND_NONE, BusinessSchema::REFUND_FAILED,
        ]);
        return [
            'ok' => (int)$affected > 0,
            'reason' => (int)$affected > 0 ? '' : 'concurrent_changed',
            'row' => $this->findById((int)$row['id']),
        ];
    }

    /**
     * 会员撤回退款申请（仅「待处理」可撤回，回到未退款）
     *
     * @param string $orderNo
     * @param int    $memberId 传入时校验订单归属（会员端调用）
     */
    public function cancelRefundRequest($orderNo, $memberId = 0)
    {
        $this->ensureSchema();
        $row = $this->findByOrderNo($orderNo);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ($memberId > 0 && (int)$row['member_id'] !== (int)$memberId) {
            return ['ok' => false, 'reason' => 'forbidden', 'row' => $row];
        }
        if ((int)$row['status'] !== BusinessSchema::PAYMENT_PAID) {
            return ['ok' => false, 'reason' => 'not_paid', 'row' => $row];
        }
        if ((int)$row['refund_status'] !== BusinessSchema::REFUND_REQUESTED) {
            return ['ok' => false, 'reason' => 'not_requested', 'row' => $row];
        }
        $now = time();
        $affected = $this->update([
            'refund_status'        => BusinessSchema::REFUND_NONE,
            'refund_request_time'  => 0,
            'refund_reject_reason' => '',
            'update_time'          => $now,
        ], 'id = ? AND status = ? AND refund_status = ?', [
            (int)$row['id'], BusinessSchema::PAYMENT_PAID, BusinessSchema::REFUND_REQUESTED,
        ]);
        return [
            'ok' => (int)$affected > 0,
            'reason' => (int)$affected > 0 ? '' : 'concurrent_changed',
            'row' => $this->findById((int)$row['id']),
        ];
    }

    /**
     * 管理员发起在线退款：登记退款单号并置「退款中」（条件更新，避免重复发起）
     *
     * 同时记录审批人/审批时间；会员申请理由保留在 refund_reason，管理员填的原因写 note。
     */
    public function beginRefund($orderNo, $operatorId = 0, $reason = '')
    {
        $this->ensureSchema();
        $row = $this->findByOrderNo($orderNo);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['status'] === BusinessSchema::PAYMENT_REFUNDED) {
            return ['ok' => true, 'reason' => 'already_refunded', 'row' => $row];
        }
        if ((int)$row['status'] !== BusinessSchema::PAYMENT_PAID) {
            return ['ok' => false, 'reason' => 'not_paid', 'row' => $row];
        }
        if ((int)$row['refund_status'] === BusinessSchema::REFUND_PROCESSING) {
            return ['ok' => true, 'reason' => 'already_processing', 'row' => $row];
        }
        $now      = time();
        $refundNo = (string)$row['refund_no'] !== '' ? (string)$row['refund_no'] : self::buildRefundNo((string)$row['order_no']);
        $reason   = trim((string)$reason);
        $data = [
            'refund_status'        => BusinessSchema::REFUND_PROCESSING,
            'refund_no'            => $refundNo,
            'refund_amount'        => (int)$row['amount'],
            'refund_operator_id'   => (int)$operatorId,
            'refund_auditor_id'    => (int)$operatorId,
            'refund_audit_time'    => $now,
            'refund_reject_reason' => '',
            'update_time'          => $now,
        ];
        // 会员没填过理由（管理员直接退款）时才把管理员原因写进 refund_reason
        if (trim((string)$row['refund_reason']) === '' && $reason !== '') {
            $data['refund_reason'] = mb_substr($reason, 0, 2000);
        } elseif ($reason !== '') {
            $data['note'] = mb_substr($reason, 0, 2000);
        }
        $affected = $this->update($data, 'id = ? AND status = ? AND refund_status IN (?, ?, ?)', [
            (int)$row['id'], BusinessSchema::PAYMENT_PAID,
            BusinessSchema::REFUND_NONE, BusinessSchema::REFUND_FAILED, BusinessSchema::REFUND_REQUESTED,
        ]);
        if ((int)$affected < 1) {
            $latest = $this->findById((int)$row['id']);
            $reason2 = $latest && (int)$latest['refund_status'] === BusinessSchema::REFUND_PROCESSING
                ? 'already_processing' : 'concurrent_changed';
            return ['ok' => $reason2 === 'already_processing', 'reason' => $reason2, 'row' => $latest];
        }
        $fresh = $this->findById((int)$row['id']);
        return ['ok' => true, 'reason' => '', 'row' => $fresh ?: $row, 'refund_no' => $refundNo];
    }

    /**
     * 驳回退款申请：回到「未退款」，记录驳回原因与审批人，会员可重新申请
     *
     * 只允许驳回「已申请」或「退款失败」的订单；退款中必须先查渠道结果，不能直接驳回。
     */
    public function rejectRefund($orderNo, $operatorId = 0, $reason = '')
    {
        $this->ensureSchema();
        $row = $this->findByOrderNo($orderNo);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['status'] !== BusinessSchema::PAYMENT_PAID) {
            return ['ok' => false, 'reason' => 'not_paid', 'row' => $row];
        }
        $cur = (int)$row['refund_status'];
        if (!in_array($cur, [BusinessSchema::REFUND_REQUESTED, BusinessSchema::REFUND_FAILED], true)) {
            return ['ok' => false, 'reason' => $cur === BusinessSchema::REFUND_PROCESSING ? 'refund_processing' : 'not_requested', 'row' => $row];
        }
        $reason = trim((string)$reason);
        if ($reason === '') {
            return ['ok' => false, 'reason' => 'reason_required', 'row' => $row];
        }
        $now = time();
        $affected = $this->update([
            'refund_status'        => BusinessSchema::REFUND_NONE,
            'refund_reject_reason' => mb_substr($reason, 0, 2000),
            'refund_auditor_id'    => (int)$operatorId,
            'refund_audit_time'    => $now,
            'note'                 => mb_substr('驳回退款申请：' . $reason, 0, 2000),
            'update_time'          => $now,
        ], 'id = ? AND status = ? AND refund_status IN (?, ?)', [
            (int)$row['id'], BusinessSchema::PAYMENT_PAID,
            BusinessSchema::REFUND_REQUESTED, BusinessSchema::REFUND_FAILED,
        ]);
        return [
            'ok' => (int)$affected > 0,
            'reason' => (int)$affected > 0 ? '' : 'concurrent_changed',
            'row' => $this->findById((int)$row['id']),
        ];
    }

    /**
     * 退款成功落定：订单 → 已退款，退款状态 → 已退款（幂等）
     */
    public function confirmRefund($orderNo, $refundId = '', $amountFen = null, $note = '')
    {
        $this->ensureSchema();
        $row = $this->findByOrderNo($orderNo);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['status'] === BusinessSchema::PAYMENT_REFUNDED) {
            return ['ok' => true, 'reason' => 'already_refunded', 'row' => $row];
        }
        if ((int)$row['status'] !== BusinessSchema::PAYMENT_PAID) {
            return ['ok' => false, 'reason' => 'not_paid', 'row' => $row];
        }
        // 金额强校验：未传视为全额退款（取订单金额），传了就必须与订单金额严格相等；
        // 只支持全额退款，避免任意已支付订单被落定为「已退款」。
        $orderAmount = (int)$row['amount'];
        $refundAmount = $amountFen === null ? $orderAmount : (int)$amountFen;
        if ($refundAmount !== $orderAmount) {
            return ['ok' => false, 'reason' => 'amount_mismatch', 'row' => $row];
        }
        $data = [
            'status'        => BusinessSchema::PAYMENT_REFUNDED,
            'refund_status' => BusinessSchema::REFUND_SUCCESS,
            'refund_time'   => time(),
            'update_time'   => time(),
            'refund_amount' => $refundAmount,
        ];
        if ((string)$refundId !== '') {
            $data['refund_id'] = mb_substr((string)$refundId, 0, 64);
        }
        if (trim((string)$note) !== '') {
            $data['note'] = mb_substr((string)$note, 0, 2000);
        }
        $affected = $this->update($data, 'id = ? AND status = ?', [(int)$row['id'], BusinessSchema::PAYMENT_PAID]);
        $latest = $this->findById((int)$row['id']);
        if ((int)$affected < 1) {
            $reason = $latest && (int)$latest['status'] === BusinessSchema::PAYMENT_REFUNDED ? 'already_refunded' : 'concurrent_changed';
            return ['ok' => $reason === 'already_refunded', 'reason' => $reason, 'row' => $latest];
        }
        return ['ok' => true, 'reason' => '', 'row' => $latest ?: $row];
    }

    /**
     * 退款失败：保留下次可重试（只改退款状态，不动支付状态）
     */
    public function failRefund($orderNo, $reason)
    {
        $this->ensureSchema();
        $row = $this->findByOrderNo($orderNo);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['status'] !== BusinessSchema::PAYMENT_PAID) {
            return ['ok' => false, 'reason' => 'not_paid', 'row' => $row];
        }
        // 退款失败原因写 note，不覆盖会员填写的申请理由
        $this->update([
            'refund_status' => BusinessSchema::REFUND_FAILED,
            'note'          => mb_substr('退款失败：' . trim((string)$reason), 0, 2000),
            'refund_audit_time' => time(),
            'update_time'   => time(),
        ], 'id = ?', [(int)$row['id']]);
        return ['ok' => true, 'reason' => '', 'row' => $this->findById((int)$row['id'])];
    }

    /**
     * 线下退款登记（渠道不可用时的兜底）：订单直接置为已退款
     *
     * @return array ['ok'=>bool,'reason'=>string,'row'=>array|null]
     */
    public function refund($id, $operatorId = 0, $note = '')
    {
        $this->ensureSchema();
        $row = $this->findById((int)$id);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['status'] === BusinessSchema::PAYMENT_REFUNDED) {
            return ['ok' => true, 'reason' => 'already_refunded', 'row' => $row];
        }
        if ((int)$row['status'] !== BusinessSchema::PAYMENT_PAID) {
            return ['ok' => false, 'reason' => 'not_paid', 'row' => $row];
        }
        $data = [
            'status'        => BusinessSchema::PAYMENT_REFUNDED,
            'refund_status' => BusinessSchema::REFUND_SUCCESS,
            'refund_time'   => time(),
            'operator_id'   => (int)$operatorId,
            'update_time'   => time(),
        ];
        $note = trim((string)$note);
        if ($note !== '') {
            $data['note'] = mb_substr($note, 0, 2000);
            $data['refund_reason'] = mb_substr($note, 0, 2000);
        }
        $affected = $this->update($data, 'id = ? AND status = ?', [(int)$row['id'], BusinessSchema::PAYMENT_PAID]);
        if ((int)$affected < 1) {
            $latest = $this->findById((int)$row['id']);
            $reason = $latest && (int)$latest['status'] === BusinessSchema::PAYMENT_REFUNDED ? 'already_refunded' : 'concurrent_changed';
            return ['ok' => $reason === 'already_refunded', 'reason' => $reason, 'row' => $latest];
        }
        return ['ok' => true, 'reason' => '', 'row' => $this->findById((int)$row['id'])];
    }
}