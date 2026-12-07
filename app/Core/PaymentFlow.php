<?php
/**
 * PaymentFlow - 支付结果与退款结果的统一落定
 *
 * 为什么需要它：支付结果有四个入口——渠道异步回调（pay_notify.php）、
 * 前台轮询查询（BusinessController::payStatus）、后台主动同步（PaymentController::query）、
 * 测试环境的模拟支付。四个入口必须走同一段落定逻辑，否则很容易出现
 * “回调到了但业务没推进”“退款了但名额没释放”这类不一致。
 *
 * 职责边界：
 *   - 只做「订单状态 + 业务状态 + 通知」的联动，不调渠道接口；
 *   - 全部使用条件更新与幂等判断，重复调用安全；
 *   - scene=business 的订单才联动业务记录；scene=shop 等其它场景只落订单状态，
 *     由后续商城模块自行处理履约。
 *
 * @package qbcms\Core
 */

namespace qbcms\Core;

use qbcms\Core\Db\BusinessSchema;

class PaymentFlow
{
    /**
     * 支付成功落定
     *
     * @param string $orderNo 商户订单号
     * @param string $method  渠道（wechat/alipay/aggregate，可空）
     * @param array  $channel ['trade_no','channel_status','prepay_id']
     * @return array ['ok'=>bool,'first'=>bool,'reason'=>string,'order'=>array|null,'biz'=>array|null]
     */
    public static function settle($orderNo, $method = '', array $channel = [])
    {
        $payModel = new \model\PaymentModel();
        $before = $payModel->findByOrderNo($orderNo);
        if (!$before) {
            return ['ok' => false, 'first' => false, 'reason' => 'not_found', 'order' => null, 'biz' => null];
        }
        $res = $payModel->confirmPaid($orderNo, $method, $channel);
        if (empty($res['ok'])) {
            return ['ok' => false, 'first' => false, 'reason' => (string)$res['reason'], 'order' => $res['row'], 'biz' => null];
        }
        $alreadyPaid = (string)$res['reason'] === 'already_paid';

        $biz = null;
        // 业务办理场景：付款成功才把「待支付(5)」推进到「待处理(0)」，此时才占名额
        if (!$alreadyPaid && (string)$before['scene'] === 'business' && (int)$before['business_id'] > 0) {
            try {
                $bizModel = new \model\BusinessModel();
                $row = $bizModel->getById((int)$before['business_id']);
                if ($row && (int)$row['status'] === BusinessSchema::STATUS_UNPAID) {
                    $tr = $bizModel->transition(
                        (int)$row['id'],
                        BusinessSchema::STATUS_PENDING,
                        0,
                        '费用已支付（' . \model\PaymentModel::methodLabel($method) . '）',
                        'payment'
                    );
                    if (!empty($tr['ok'])) {
                        $biz = $bizModel->getById((int)$row['id']) ?: $row;
                        try {
                            $notifier = new BusinessNotifier();
                            $notifier->notifyCreated($biz, null);
                            $notifier->notifyAdminNew($biz);
                        } catch (\Throwable $e) {
                            // 通知失败不影响支付落定
                        }
                    }
                }
            } catch (\Throwable $e) {
                // 业务推进失败时订单仍记为已支付，避免“钱到了账没记”；由后台人工核对
                try {
                    Log::record('payment', 'settle_biz_failed', (int)$before['business_id'], '支付已确认但业务推进失败：' . $e->getMessage());
                } catch (\Throwable $e2) {
                }
            }
        }

        if (!$alreadyPaid) {
            try {
                Log::record(
                    'payment',
                    'paid',
                    (int)$before['id'],
                    '订单 ' . $orderNo . ' 支付成功（' . \model\PaymentModel::methodLabel($method) . '），金额 ' . \model\PaymentModel::yuan((int)$before['amount']) . ' 元'
                );
            } catch (\Throwable $e) {
            }
        }

        return [
            'ok'    => true,
            'first' => !$alreadyPaid,
            'reason' => $alreadyPaid ? 'already_paid' : '',
            'order' => $payModel->findByOrderNo($orderNo),
            'biz'   => $biz,
        ];
    }

    /**
     * 退款成功落定
     *
     * 业务收费退款后默认把业务置为「已取消」，释放名额（与后台手动退款口径一致）；
     * 商城等 scene!=business 的订单只落订单状态。
     *
     * @param string $orderNo
     * @param string $refundId 渠道退款单号
     * @param int|null $amountFen
     * @param string $note
     * @return array ['ok'=>bool,'first'=>bool,'reason'=>string,'order'=>array|null]
     */
    public static function refundSettled($orderNo, $refundId = '', $amountFen = null, $note = '')
    {
        $payModel = new \model\PaymentModel();
        $before = $payModel->findByOrderNo($orderNo);
        if (!$before) {
            return ['ok' => false, 'first' => false, 'reason' => 'not_found', 'order' => null];
        }
        $res = $payModel->confirmRefund($orderNo, $refundId, $amountFen, $note);
        if (empty($res['ok'])) {
            return ['ok' => false, 'first' => false, 'reason' => (string)$res['reason'], 'order' => $res['row']];
        }
        $already = (string)$res['reason'] === 'already_refunded';

        if (!$already && (string)$before['scene'] === 'business' && (int)$before['business_id'] > 0) {
            try {
                $bizModel = new \model\BusinessModel();
                $row = $bizModel->getById((int)$before['business_id']);
                if ($row && in_array((int)$row['status'], [BusinessSchema::STATUS_PENDING, BusinessSchema::STATUS_PROCESSING, BusinessSchema::STATUS_UNPAID], true)) {
                    $bizModel->transition(
                        (int)$row['id'],
                        BusinessSchema::STATUS_CANCELED,
                        0,
                        '费用已退还，业务取消',
                        'refund'
                    );
                }
                $fresh = $bizModel->getById((int)$before['business_id']);
                if ($fresh && (int)$fresh['member_id'] > 0) {
                    try {
                        $msg = new \model\MessageModel();
                        $msg->notify(
                            (int)$fresh['member_id'],
                            (int)$fresh['id'],
                            (string)$fresh['biz_type'],
                            '费用已退还',
                            '您的「' . (string)$fresh['title'] . '」费用 ¥' . \model\PaymentModel::yuan((int)$before['amount']) . ' 已退还，业务已取消。'
                        );
                    } catch (\Throwable $e) {
                        // 站内信失败不影响退款落定
                    }
                }
            } catch (\Throwable $e) {
                try {
                    Log::record('payment', 'refund_biz_failed', (int)$before['business_id'], '退款已成功但业务取消失败：' . $e->getMessage());
                } catch (\Throwable $e2) {
                }
            }
        }

        if (!$already) {
            try {
                Log::record(
                    'payment',
                    'refund',
                    (int)$before['id'],
                    '订单 ' . $orderNo . ' 退款成功，金额 ' . \model\PaymentModel::yuan((int)$before['amount']) . ' 元'
                );
            } catch (\Throwable $e) {
            }
        }

        return ['ok' => true, 'first' => !$already, 'reason' => $already ? 'already_refunded' : '', 'order' => $payModel->findByOrderNo($orderNo)];
    }

/**
     * 会员提交退款申请（统一入口：落库 + 日志 + 站内信回执）
     *
     * @param string $orderNo
     * @param string $reason
     * @param int    $memberId 传入时校验归属
     * @return array
     */
    public static function requestRefund($orderNo, $reason, $memberId = 0)
    {
        $payModel = new \model\PaymentModel();
        $row = $payModel->findByOrderNo($orderNo);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ($memberId > 0 && (int)$row['member_id'] !== (int)$memberId) {
            return ['ok' => false, 'reason' => 'forbidden', 'row' => $row];
        }
        $res = $payModel->requestRefund($orderNo, $reason);
        // 只有首次申请才写日志/发回执，重复申请保持幂等
        if (!empty($res['ok']) && (string)$res['reason'] === '') {
            try {
                Log::record('payment', 'refund_request', (int)$row['id'], '会员提交退款申请：' . mb_substr(trim((string)$reason), 0, 200));
            } catch (\Throwable $e) {
            }
            self::notifyMember(
                (int)$row['member_id'],
                (int)$row['business_id'],
                (string)$row['biz_type'],
                '退款申请已提交',
                '您的退款申请已提交，工作人员核对后会发起退款；退款到账后业务将取消、名额释放。'
            );
        }
        return $res;
    }

    /**
     * 驳回退款申请（统一入口：落库 + 日志 + 站内信告知原因）
     *
     * @param string $orderNo
     * @param int    $operatorId
     * @param string $reason
     * @return array
     */
    public static function rejectRefundRequest($orderNo, $operatorId = 0, $reason = '')
    {
        $payModel = new \model\PaymentModel();
        $row = $payModel->findByOrderNo($orderNo);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        $res = $payModel->rejectRefund($orderNo, $operatorId, $reason);
        if (!empty($res['ok'])) {
            try {
                Log::record('payment', 'refund_rejected', (int)$row['id'], '驳回退款申请：' . mb_substr(trim((string)$reason), 0, 200));
            } catch (\Throwable $e) {
            }
            self::notifyMember(
                (int)$row['member_id'],
                (int)$row['business_id'],
                (string)$row['biz_type'],
                '退款申请未通过',
                '您的退款申请未通过。原因：' . trim((string)$reason) . '。如仍有疑问，请联系工作人员。'
            );
        }
        return $res;
    }

    /**
     * 给订单对应会员发站内信（无会员/无业务记录时静默跳过）
     */
    private static function notifyMember($memberId, $businessId, $bizType, $title, $content)
    {
        if ($memberId <= 0) {
            return;
        }
        try {
            $msg = new \model\MessageModel();
            $msg->notify((int)$memberId, (int)$businessId, (string)$bizType, (string)$title, (string)$content);
        } catch (\Throwable $e) {
            // 站内信失败不影响主流程
        }
    }
}
